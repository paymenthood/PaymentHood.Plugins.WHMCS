<?php
use WHMCS\Database\Capsule;

if (!defined("WHMCS")) {
    die("This file cannot be accessed directly");
}

/**
 * Connects this WHMCS to a PaymentHood project, and stores and removes that connection.
 *
 * The protocol is the same in every PaymentHood plugin. An admin starts a connect, which makes a state and a code
 * verifier and keeps them, as the pending connect, in that admin's WHMCS session for 15 minutes. The admin chooses a
 * project on PaymentHood's console, which sends the browser back with the project id and a code that lives a minute.
 * The code is traded for a key of each of the project's two apps in a server-to-server call that also shows the
 * verifier, so a code that was not made for this shop's own connect gets nothing.
 *
 * A connect asks for keys of PaymentHood's merchant API ("ph_..."), each of a shop of its app, and subscribes each shop to
 * its payment events. Every call goes to the merchant API: the code's exchange, the subscriptions and a key's retirement.
 *
 * Only the admin addon module (paymenthoodconnect.php, beside this file) loads this class. The gateway module, the
 * gateway callback, get-payment-profiles.php and the hooks never do, so no page a visitor can open is able to start a
 * connect, complete one or change the stored connection.
 */
class PaymentHoodConnection
{
    /** Session key of the pending connect. */
    const PENDING_SESSION_KEY = 'paymenthood_pending_connect';

    /**
     * Session key of the warnings kept for the admin: keys and shops' events a connect or a disconnect could not confirm
     * retired or stopped, or left as they were.
     */
    const WARNINGS_SESSION_KEY = 'paymenthood_retirement_warnings';

    /**
     * How long a warning is kept, and shown with a result that has warnings, in seconds. A later request merges its own
     * into those waiting and erases none: a Disconnect sent twice finds no keys the second time, and its page must still
     * show the first one's.
     */
    const WARNINGS_TTL_SECONDS = 3600;

    /**
     * Seconds each call that ends a shop's events or retires a key may take, and each read of a subscription before its
     * end: the six of a disconnect stay within a host's limits.
     */
    const RETIRE_TIMEOUT = 10;
    const SUBSCRIPTION_READ_TIMEOUT = 5;

    /** How long a started connect may take, in seconds. */
    const PENDING_TTL_SECONDS = 900;

    /**
     * The settings that are the stored connection. They are written together when a connect succeeds and removed
     * together at a disconnect. None of them is a field of the gateway's settings form, so WHMCS never prints one.
     */
    const CONNECTION_SETTINGS = [
        'projectId',
        'projectName',
        'LiveAppId',
        'LiveAppToken',
        'LiveShopId',
        'LiveWebhookSigningSecret',
        'SandboxAppId',
        'SandboxAppToken',
        'SandboxShopId',
        'SandboxWebhookSigningSecret',
        'webhookToken',
    ];

    /** The connect's protocol (apiVersion), which the console's connect page and the code's exchange both check. */
    const API_VERSION = 3;

    // ── The values of a connect (pure, no I/O) ──────────────────────────

    public static function base64UrlEncode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /** The code challenge of a verifier: the SHA-256 of its ASCII bytes, in base64url without padding. */
    public static function codeChallenge(string $codeVerifier): string
    {
        return self::base64UrlEncode(hash('sha256', $codeVerifier, true));
    }

    /**
     * A new pending connect: the state (32 random bytes, hex) and the code verifier (32 random bytes, base64url), the
     * admin who started it and the time.
     *
     * @return array{state: string, codeVerifier: string, adminId: int, createdAt: int}
     */
    public static function newPendingConnect(int $adminId, int $now, ?string $host = null): array
    {
        return [
            'state' => bin2hex(random_bytes(32)),
            'codeVerifier' => self::base64UrlEncode(random_bytes(32)),
            'adminId' => $adminId,
            'createdAt' => $now,
            'host' => $host,
        ];
    }

    /**
     * Whether what the session holds is a pending connect that this admin may complete now.
     *
     * @param mixed $pending What readPendingConnect() gave.
     * @return string 'ok', 'missing' (nothing usable is waiting), 'other_admin' or 'expired'
     */
    public static function checkPendingConnect($pending, int $adminId, int $now): string
    {
        if (!is_array($pending)
            || !isset($pending['state'], $pending['codeVerifier'], $pending['adminId'], $pending['createdAt'])
            || !is_string($pending['state']) || preg_match('/\A[0-9a-f]{64}\z/', $pending['state']) !== 1
            || !is_string($pending['codeVerifier']) || preg_match('/\A[A-Za-z0-9_-]{43}\z/', $pending['codeVerifier']) !== 1
            || !is_int($pending['adminId']) || !is_int($pending['createdAt'])) {
            return 'missing';
        }

        if ($adminId <= 0 || $pending['adminId'] !== $adminId) {
            return 'other_admin';
        }

        $age = $now - $pending['createdAt'];
        if ($age < 0 || $age > self::PENDING_TTL_SECONDS) {
            return 'expired';
        }

        return 'ok';
    }

    /** @param mixed $value */
    public static function isProjectId($value): bool
    {
        return is_string($value)
            && preg_match('/\A[0-9a-fA-F]{8}-([0-9a-fA-F]{4}-){3}[0-9a-fA-F]{12}\z/', $value) === 1;
    }

    /**
     * Whether a value can be sent as a bearer token: printable ASCII with no space in it. An app's key travels in an
     * Authorization header, where a line break would add a header of the sender's choice; the console's code is taken in
     * the same form.
     *
     * @param mixed $value
     */
    public static function isBearerToken($value): bool
    {
        return is_string($value) && preg_match('/\A[\x21-\x7E]{1,8192}\z/', $value) === 1;
    }

    /**
     * Whether a value can be an app id. App ids are put into the path of API addresses as they are, so only what needs
     * no escaping there is taken.
     *
     * @param mixed $value
     */
    public static function isAppId($value): bool
    {
        return is_string($value) && preg_match('/\A[A-Za-z0-9._~-]{1,128}\z/', $value) === 1;
    }

    /**
     * The address PaymentHood's console sends the admin back to: this addon's page in the WHMCS admin area, with the
     * state in its query. It is built from WHMCS's configured System URL and admin folder, never from a request
     * header, and it is https except on the computer itself (localhost, 127.0.0.1), where a shop is being built.
     *
     * @param mixed $systemUrl WHMCS's System URL.
     * @return string|null Null when the System URL, the admin folder or the state cannot make a web address.
     */
    public static function buildReturnUrl($systemUrl, string $adminFolder, string $state): ?string
    {
        $parts = is_string($systemUrl) ? parse_url(trim($systemUrl)) : false;
        if (!is_array($parts) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) $parts['host']);
        $path = isset($parts['path']) ? rtrim((string) $parts['path'], '/') : '';
        if (($scheme !== 'http' && $scheme !== 'https')
            || preg_match('/\A[a-z0-9.-]+\z/', $host) !== 1
            || preg_match('/\A[\x21-\x7E]*\z/', $path) !== 1
            || !self::isAdminFolderName($adminFolder)
            || preg_match('/\A[0-9a-f]{64}\z/', $state) !== 1) {
            return null;
        }

        // A port is kept unless it is the usual one of the scheme the System URL names.
        $port = isset($parts['port']) ? (int) $parts['port'] : 0;
        if ($port === ($scheme === 'https' ? 443 : 80)) {
            $port = 0;
        }

        if ($host !== 'localhost' && $host !== '127.0.0.1') {
            $scheme = 'https';
        }

        return $scheme . '://' . $host . ($port > 0 ? ':' . $port : '') . $path . '/' . $adminFolder
            . '/addonmodules.php?module=' . PaymentHoodHandler::CONNECT_ADDON_MODULE
            . '&paymenthood_action=callback&paymenthood_state=' . $state;
    }

    /**
     * The address on PaymentHood's console where the admin chooses the project, and the shop, for keys of the merchant API;
     * with the store's currency, in which the connect adds the Test provider to the sandbox app where no gateway takes it, so
     * a test order works at once in any currency. A code that is no three letters is not sent.
     */
    public static function buildConsoleConnectUrl(string $returnUrl, string $codeChallenge, string $currency = ''): string
    {
        $currency = strtoupper(trim($currency));

        return PaymentHoodHandler::paymenthood_ConsoleUrl() . '/connect?returnUrl=' . rawurlencode($returnUrl)
            . '&codeChallenge=' . rawurlencode($codeChallenge) . '&apiVersion=' . self::API_VERSION
            . (preg_match('/\A[A-Z]{3}\z/', $currency) === 1 ? '&currency=' . $currency : '');
    }

    /** WHMCS's default currency (tblcurrencies.default), its code as stored; '' where there is none or it can't be read. */
    public static function defaultCurrency(): string
    {
        try {
            $code = Capsule::table('tblcurrencies')->where('default', 1)->value('code');
        } catch (\Throwable $e) {
            return '';
        }

        return is_string($code) ? trim($code) : '';
    }

    /** @param mixed $value */
    public static function isAdminFolderName($value): bool
    {
        return is_string($value) && preg_match('/\A[A-Za-z0-9_-][A-Za-z0-9._-]{0,63}\z/', $value) === 1;
    }

    /**
     * The connection in a 200 answer of POST /v1/projects/{projectId}/connections, or null when the answer is not
     * complete. A complete answer names the project that was asked for and holds exactly one live and one sandbox app,
     * each with an app id and a key. Nothing is taken from an answer that is not complete, so the apps of two projects
     * can never end up stored side by side.
     *
     * Each key (apiKey) is a shop's key of the merchant API ("ph_..."), with the shop it is of, whose events it subscribes,
     * and the secret that shop signs them with.
     *
     * @param mixed $answer The decoded JSON of the answer.
     * @return array{projectId: string, projectName: string, live: array{appId: string, token: string, shopId: string, signingSecret: string}, sandbox: array{appId: string, token: string, shopId: string, signingSecret: string}}|null
     */
    public static function parseConnection($answer, string $projectId): ?array
    {
        if (!is_array($answer)) {
            return null;
        }

        $answerProjectId = self::readField($answer, 'projectId');
        if (!self::isProjectId($answerProjectId) || strcasecmp($answerProjectId, $projectId) !== 0) {
            return null;
        }

        $apps = self::readField($answer, 'apps');
        if (!is_array($apps)) {
            return null;
        }

        $found = ['live' => null, 'sandbox' => null];
        foreach ($apps as $app) {
            if (!is_array($app)) {
                return null;
            }

            $isSandbox = self::readField($app, 'isSandbox');
            $appId = self::readField($app, 'appId');
            $token = self::readField($app, 'apiKey');
            if (!is_bool($isSandbox) || !self::isAppId($appId) || !self::isBearerToken($token)) {
                return null;
            }

            // A second live app, or a second sandbox app, is not an answer this plugin knows how to store.
            $kind = $isSandbox ? 'sandbox' : 'live';
            if ($found[$kind] !== null) {
                return null;
            }

            // A key is its shop's: its shop's events are subscribed by the shop's id, and are signed with its secret,
            // without which no event is taken.
            $shopId = self::readField($app, 'shopId');
            $shopId = self::isProjectId($shopId) ? strtolower($shopId) : '';
            $signingSecret = self::readField($app, 'webhookSigningSecret');
            $signingSecret = is_string($signingSecret) ? trim($signingSecret) : '';
            // A live key for the live app, a sandbox key for the sandbox app, each with more than its prefix.
            $prefix = $isSandbox ? 'ph_sandbox_' : 'ph_live_';
            if (strncmp($token, $prefix, strlen($prefix)) !== 0 || strlen($token) <= strlen($prefix) || $shopId === ''
                || $signingSecret === '') {
                return null;
            }

            $found[$kind] = [
                'appId' => $appId,
                'token' => $token,
                'shopId' => $shopId,
                'signingSecret' => $signingSecret,
            ];
        }

        if ($found['live'] === null || $found['sandbox'] === null || $found['live']['appId'] === $found['sandbox']['appId']) {
            return null;
        }

        $projectName = self::readField($answer, 'projectName');

        return [
            'projectId' => strtolower($answerProjectId),
            'projectName' => is_string($projectName) ? trim($projectName) : '',
            'live' => $found['live'],
            'sandbox' => $found['sandbox'],
        ];
    }

    /**
     * Why a connect was refused, as the notice to show: the code ran out or is no PaymentHood's (401), was not made for
     * this connect or is of another project (403), the project is closed (400, the problem's code projectClosed), or
     * anything else.
     */
    public static function failureNotice(int $httpCode, string $body): string
    {
        if ($httpCode === 401) {
            return 'code_expired';
        }
        if ($httpCode === 403) {
            return 'code_refused';
        }

        $problem = PaymentHoodMerchantApi::problem(['status' => $httpCode, 'json' => json_decode($body, true)]);
        if ($httpCode === 400 && $problem['code'] === 'projectClosed') {
            return 'project_closed';
        }

        return 'connect_failed';
    }

    /**
     * Whether the stored webhook token may go on being used. One token is shared by a project's two apps and by
     * nothing else: a connect to the project that is already connected keeps it (its apps know it already), and a
     * connect to any other project gets a new one, so that no project's apps are sent the token of another's.
     *
     * @param mixed $storedProjectId
     * @param mixed $storedWebhookToken
     */
    public static function canKeepWebhookToken($storedProjectId, $storedWebhookToken, string $projectId): bool
    {
        return is_string($storedProjectId) && is_string($storedWebhookToken)
            && trim($storedWebhookToken) !== ''
            && strcasecmp(trim($storedProjectId), $projectId) === 0;
    }

    /**
     * A field of an API answer, matched by name ignoring case (the API may send projectId or ProjectId).
     *
     * @return mixed Null when the field is absent.
     */
    private static function readField(array $data, string $name)
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && strcasecmp($key, $name) === 0) {
                return $value;
            }
        }

        return null;
    }

    // ── The admin and the pending connect (WHMCS session) ───────────────

    /**
     * The id of the admin who is signed in to the WHMCS admin area, or 0. WHMCS's CurrentUser (8.0 and later) is
     * asked first; the admin session's own 'adminid' is what older code reads.
     */
    public static function currentAdminId(): int
    {
        if (class_exists('WHMCS\\Authentication\\CurrentUser')) {
            try {
                $admin = (new \WHMCS\Authentication\CurrentUser())->admin();
                if ($admin && (int) $admin->id > 0) {
                    return (int) $admin->id;
                }
            } catch (\Throwable $e) {
                // the session below still says who is signed in
            }
        }

        return isset($_SESSION['adminid']) ? (int) $_SESSION['adminid'] : 0;
    }

    /**
     * The folder of the WHMCS admin area (WHMCS lets it be renamed), for the address the console sends the admin back
     * to. WHMCS's own setting is asked first; the folder of the admin page that is running is the same thing, read
     * from the server's file path and not from anything the browser sent.
     */
    public static function adminFolderName(): string
    {
        $folder = '';
        try {
            if (class_exists('App') && is_callable(['App', 'get_admin_folder_name'])) {
                $folder = (string) \App::get_admin_folder_name();
            }
        } catch (\Throwable $e) {
            $folder = '';
        }

        if (!self::isAdminFolderName($folder) && !empty($_SERVER['SCRIPT_FILENAME'])) {
            $folder = basename(dirname((string) $_SERVER['SCRIPT_FILENAME']));
        }

        return self::isAdminFolderName($folder) ? $folder : 'admin';
    }

    public static function hasSession(): bool
    {
        return session_status() === PHP_SESSION_ACTIVE;
    }

    /** @return mixed What the admin's session holds as the pending connect; null when nothing. */
    public static function readPendingConnect()
    {
        return isset($_SESSION[self::PENDING_SESSION_KEY]) ? $_SESSION[self::PENDING_SESSION_KEY] : null;
    }

    /**
     * Keeps the pending connect in the admin's WHMCS session: on the server, where only the server reads it. There is
     * one at a time, so a new start replaces an older one.
     */
    public static function savePendingConnect(array $pending): bool
    {
        if (!self::hasSession()) {
            return false;
        }

        $_SESSION[self::PENDING_SESSION_KEY] = $pending;
        return true;
    }

    /**
     * Removes the pending connect from the admin's session.
     *
     * @param bool $writeNow Write the session at once, not when the request ends. A callback uses the pending connect
     *                       up before it calls PaymentHood, and it must stay used up when that request dies halfway.
     */
    public static function removePendingConnect(bool $writeNow = false): void
    {
        unset($_SESSION[self::PENDING_SESSION_KEY]);

        if ($writeNow && self::hasSession()) {
            session_write_close();
            // Opened again, under the same id, for whatever WHMCS still keeps in it during this request.
            if (!headers_sent()) {
                @session_start();
            }
        }
    }

    /**
     * Keeps, in the admin's session, the warnings a connect or a disconnect found, merged into those still waiting:
     * none is erased by a later request, and each is kept for WARNINGS_TTL_SECONDS. The address only says that there
     * are warnings, so a link somebody made up can never name an app to warn of.
     *
     * @param array<int, array{warning: string, app: string, appId: string, shopId: string}> $found What retireKeys() gave.
     */
    public static function keepWarnings(array $found, int $now): void
    {
        $kept = [];
        foreach (array_merge(self::waitingWarnings($now), $found) as $warning) {
            $entry = ['warning' => $warning['warning'], 'app' => $warning['app'], 'appId' => $warning['appId'],
                'shopId' => $warning['shopId'], 'reason' => (string) ($warning['reason'] ?? ''),
                'address' => (string) ($warning['address'] ?? ''), 'during' => (string) ($warning['during'] ?? '')];
            // The same warning found again is kept once, at the time it was last found.
            $kept[implode('|', $entry)] = $entry + ['at' => $warning['at'] ?? $now];
        }

        if ($kept === []) {
            unset($_SESSION[self::WARNINGS_SESSION_KEY]);
            return;
        }

        $_SESSION[self::WARNINGS_SESSION_KEY] = array_values($kept);
    }

    /**
     * The warnings kept for the admin and not past their time; none for anything else the session holds.
     *
     * @return array<int, array{warning: string, app: string, appId: string, shopId: string, reason: string, address: string,
     *     during: string, at: int}> reason, address and during: of a key and events left ('left'), '' for the others.
     */
    public static function waitingWarnings(int $now): array
    {
        $stored = $_SESSION[self::WARNINGS_SESSION_KEY] ?? null;
        $waiting = [];
        foreach (is_array($stored) ? $stored : [] as $warning) {
            if (is_array($warning) && in_array($warning['warning'] ?? null, ['key', 'events', 'left'], true)
                && in_array($warning['app'] ?? null, ['live', 'sandbox'], true)
                && is_string($warning['appId'] ?? null) && is_string($warning['shopId'] ?? null) && is_int($warning['at'] ?? null)
                && is_string($warning['reason'] ?? '') && is_string($warning['address'] ?? '') && is_string($warning['during'] ?? '')
                && $now - $warning['at'] >= 0 && $now - $warning['at'] <= self::WARNINGS_TTL_SECONDS) {
                $waiting[] = ['warning' => $warning['warning'], 'app' => $warning['app'], 'appId' => $warning['appId'],
                    'shopId' => $warning['shopId'], 'reason' => $warning['reason'] ?? '', 'address' => $warning['address'] ?? '',
                    'during' => $warning['during'] ?? '', 'at' => $warning['at']];
            }
        }

        return $waiting;
    }

    // ── The call to PaymentHood ─────────────────────────────────────────

    /**
     * Trades the console's code for the connection, server to server, on the merchant API: POST
     * /v1/projects/{projectId}/connections with the code, the verifier and the protocol in its body, and no key, as the
     * code is its own proof. Nothing of it is logged here: the code, the verifier and the answer (which holds the apps'
     * keys) must never reach a log.
     *
     * @param callable|null $send Replaces the HTTP call in the plain-PHP checks (tests/connect-check.php).
     * @return array{httpCode: int, body: string, error: string}
     */
    public static function requestConnection(string $projectId, string $authorizationCode, string $codeVerifier, ?callable $send = null): array
    {
        $path = PaymentHoodMerchantApi::ROOT . '/projects/' . rawurlencode($projectId) . '/connections';

        return self::send($send, 'POST', PaymentHoodMerchantApi::baseUrl() . $path, [
            'Content-Type: application/json',
            'Accept: application/json',
        ], (string) json_encode([
            'authorizationCode' => $authorizationCode,
            'codeVerifier' => $codeVerifier,
            'apiVersion' => self::API_VERSION,
        ]));
    }

    /**
     * Subscribes an app's shop to its payment events, with that app's key and its webhooks.manage scope: the callback's
     * address, and the webhook token as the Bearer token PaymentHood sends with each event (PUT
     * /v1/apps/{appId}/event-subscription, the key's own shop's).
     *
     * @param string $shopId The key's shop, as the log names it.
     * @param callable|null $send Replaces the HTTP call in the plain-PHP checks.
     */
    public static function subscribeEvents(string $appId, string $shopId, string $appKey, string $webhookToken, ?callable $send = null): bool
    {
        $url = PaymentHoodMerchantApi::baseUrl() . PaymentHoodMerchantApi::appRoute($appId, ['event-subscription']);
        $eventsAddress = self::eventsAddress();
        $payload = [
            'url' => (string) $eventsAddress,
            'authorizationHeaderScheme' => 'Bearer',
            'authorizationHeaderParameter' => $webhookToken,
        ];

        $reply = $eventsAddress === null
            ? ['httpCode' => 0, 'body' => '', 'error' => 'WHMCS has no System URL to send events to.']
            : self::send($send, 'PUT', $url, [
                'Authorization: Bearer ' . $appKey,
                'Content-Type: application/json',
                'Accept: application/json',
            ], (string) json_encode($payload, JSON_UNESCAPED_SLASHES));

        $success = $reply['httpCode'] >= 200 && $reply['httpCode'] < 300;
        $result = [
            'httpCode' => $reply['httpCode'],
            'success' => $success,
            'curlError' => $reply['error'],
        ];

        // A failed reply says why. The subscription PaymentHood answers holds the token masked; it is blanked anyway.
        if (!$success && $reply['body'] !== '') {
            $result['responseBody'] = substr(PaymentHoodHandler::redactSecrets($reply['body']), 0, 2000);
        }

        // An app refused as inactive is marked so, as any call's refusal marks it.
        PaymentHoodMerchantApi::noteAppActivity($appId, 'PUT', ['status' => $reply['httpCode'], 'json' => json_decode($reply['body'], true)]);

        // The webhook token is a credential, so it is kept out of the log.
        $payload['authorizationHeaderParameter'] = '[redacted]';
        PaymentHoodHandler::safeLogModuleCall('gateway_event_subscription_completed', [
            'appId' => $appId,
            'shopId' => $shopId,
            'url' => $url,
            'payload' => $payload,
        ], $result);

        return $success;
    }

    /**
     * The host the admin's request came to, as the browser named it: "shop.example.com", with ":8443" where it named a
     * port other than 80 or 443, from a proxy's X-Forwarded-Host where one gives it, else the Host header; null where the
     * request names none (a command line, the cron), or names none in the form of a host.
     */
    public static function requestHost(array $server): ?string
    {
        foreach (['HTTP_X_FORWARDED_HOST', 'HTTP_HOST'] as $header) {
            $value = isset($server[$header]) && is_string($server[$header]) ? trim(explode(',', $server[$header])[0]) : '';
            if ($value !== '') {
                return self::hostKey($value);
            }
        }

        return null;
    }

    /** The host WHMCS's System URL names, as requestHost() writes a host; null where WHMCS has no System URL of a host. */
    public static function systemHost(): ?string
    {
        $systemUrl = PaymentHoodHandler::getSystemUrl();
        $parts = $systemUrl !== null ? parse_url($systemUrl) : false;
        if (!is_array($parts) || !isset($parts['host'])) {
            return null;
        }

        return self::hostKey($parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : ''));
    }

    /** A host and its port as compared: in lower case, no port where it is 80 or 443; null for text that is no such host. */
    private static function hostKey(string $host): ?string
    {
        if (preg_match('~\A([a-z0-9.-]+|\[[0-9a-f:.]+\])(?::(\d{1,5}))?\z~i', $host, $match) !== 1) {
            return null;
        }

        $port = ($match[2] ?? '') === '' ? null : (int) $match[2];

        return strtolower($match[1]) . ($port === null || $port === 80 || $port === 443 ? '' : ':' . $port);
    }

    /** This installation's events address, the gateway callback under WHMCS's System URL; null where WHMCS has none. */
    public static function eventsAddress(): ?string
    {
        $systemUrl = PaymentHoodHandler::getSystemUrl();

        return $systemUrl === null ? null : rtrim((string) $systemUrl, '/') . '/modules/gateways/callback/paymenthood.php';
    }

    /**
     * Whether an events address PaymentHood gives back is this one, by the rule every PaymentHood plugin compares a
     * callback's address by: the scheme and the host in any case, a port written as the scheme's default (443 of https,
     * 80 of http) the same as none, and the rest (the path and the query) exactly as written, nothing decoded, so %2F is
     * no /. http and https are two addresses, and so is another installation under the same host.
     */
    public static function isSameEventsAddress(string $address, string $own): bool
    {
        $key = self::addressKey($address);

        return $key !== null && $key === self::addressKey($own);
    }

    /** An http or https address as isSameEventsAddress() compares it; null for anything else, one with a login among them. */
    private static function addressKey(string $address): ?string
    {
        if (preg_match('~\A(https?)://([^/?#@:]+|\[[^\]/?#@]+\])(?::(\d*))?([/?#].*)?\z~i', $address, $match) !== 1) {
            return null;
        }

        $scheme = strtolower($match[1]);
        $port = ($match[3] ?? '') === '' ? null : (int) $match[3];
        $isDefaultPort = $port === null || $port === ($scheme === 'https' ? 443 : 80);

        return $scheme . '://' . strtolower($match[2]) . ($isDefaultPort ? '' : ':' . $port) . ($match[4] ?? '');
    }

    /**
     * The app id, the key and the shop id the store holds of each app, '' where it holds none, read from the database
     * itself: the snapshot a disconnect makes all its calls with, and what a connect reads, with no call between, before
     * its own answer replaces it.
     *
     * @return array{live: array{appId: string, key: string, shopId: string}, sandbox: array{appId: string, key: string, shopId: string}}
     * @throws \Throwable When the database refuses: a snapshot that read nothing would retire nothing and clear all.
     */
    public static function heldApps(): array
    {
        $held = [];
        foreach (['live' => 'Live', 'sandbox' => 'Sandbox'] as $app => $prefix) {
            $held[$app] = [
                'appId' => trim((string) self::readSetting($prefix . 'AppId')),
                'key' => trim((string) self::readSetting($prefix . 'AppToken')),
                'shopId' => trim((string) self::readSetting($prefix . 'ShopId')),
            ];
        }

        return $held;
    }

    /** Whether a snapshot holds a shop's key, which a disconnect retires, in either slot. */
    public static function holdsKeys(array $held): bool
    {
        foreach ($held as $app) {
            if (self::keyMode($app['key'] ?? '') !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * A shop key's mode, from its own prefix whatever slot it sits in; null for anything else (a token of PaymentHood's
     * earlier API).
     */
    public static function keyMode(string $key): ?string
    {
        foreach (['live' => 'ph_live_', 'sandbox' => 'ph_sandbox_'] as $mode => $prefix) {
            if (strncmp($key, $prefix, strlen($prefix)) === 0 && strlen($key) > strlen($prefix) && self::isBearerToken($key)) {
                return $mode;
            }
        }

        return null;
    }

    /**
     * Ends each held app's shop's event subscription and has the app's key retire itself at PaymentHood, the live slot's,
     * then the sandbox slot's, so that a key the store no longer holds is no key at PaymentHood either, and no event is
     * sent on to a callback that now refuses it: at a disconnect, and at a connect for the keys its connection replaces,
     * before the new shops are subscribed.
     *
     * A copy of the store (a staging site made from its database) holds the store's own keys, and another store may have
     * taken the shop, so whose the shop's events are decides, read first with the key (readSubscription()): posted to this
     * site, the subscription is ended and the key retired; posted to another site's address, neither is touched, as that
     * site pays with the same key; with no subscription, the key is retired; a key refused (401) works no more, so there is
     * nothing to retire; and where the read does not say, neither is touched. This site is the one the System URL names
     * only where the admin's request came to its host: a copy carries the store's System URL too, so one reached at
     * another host, or at none known, touches neither. What is left is told in one sentence; the connection here is
     * cleared all the same, by the caller.
     *
     * Every key's form and mode is read before any call: a shop's key is retired whatever slot it sits in, named by its own
     * mode, under its slot's app id (one with no app id is not sent: the merchant API names the app in the path), and a
     * token kept by a connection of a version before 1.5.0 is never sent. Each step gets a line in the module log, with
     * the app id, the status and a reason of this plugin's own, never anything of an answer.
     *
     * @param array $held What heldApps() gave.
     * @param string|null $requestHost The host the admin's request came to (requestHost()): the disconnect's, or the one that
     *                                 started the connect; null where none is known.
     * @param array|null $replacedBy At a connect, the connection that replaces the held one (parseConnection()): a shop it
     *                               subscribes again is not ended, as its new subscription replaces the old one and an
     *                               end would drop the events in between, and a key it stores is never retired.
     * @param callable|null $send Replaces the HTTP calls in the plain-PHP checks.
     * @return array<int, array> What the admin is told, each app named by its key's mode: a shop's events not confirmed
     *         stopped ('events'), a key not confirmed retired ('key'), and a key and events left as they were ('left', with
     *         its reason, the other site's address where that is why, and the action, disconnect or connect).
     */
    public static function retireKeys(int $adminId, array $held, ?string $requestHost, ?array $replacedBy = null,
        ?callable $send = null): array
    {
        // The log says which action retired the keys: disconnect_key_retirement, connect_key_retirement, and so on.
        $during = $replacedBy === null ? 'disconnect' : 'connect';
        $endAction = $during . '_event_subscription_end';
        $keyAction = $during . '_key_retirement';

        // Whether this site is the one WHMCS's System URL names: a copy made from the store's database names the store's.
        $systemHost = self::systemHost();
        if ($systemHost === null) {
            $site = 'no_system_url';
        } elseif ($requestHost === null) {
            $site = 'no_request_host';
        } else {
            $site = $requestHost === $systemHost ? 'same' : 'another_host';
        }

        $keys = [];
        foreach (['live', 'sandbox'] as $slot) {
            $appId = $held[$slot]['appId'] ?? '';
            $key = $held[$slot]['key'] ?? '';
            if ($appId === '' && $key === '') {
                continue;
            }

            $mode = self::keyMode($key);
            $request = ['adminId' => $adminId, 'app' => $mode ?? $slot, 'appId' => $appId, 'shopId' => $held[$slot]['shopId'] ?? ''];
            if ($mode === null) {
                PaymentHoodHandler::safeLogModuleCall($keyAction, $request, ['result' => 'not_sent', 'reason' => 'outdated_key']);
                continue;
            }

            $keys[] = ['request' => $request, 'key' => $key, 'replacement' => $replacedBy[$mode] ?? null];
        }

        $warnings = [];
        foreach ($keys as $step) {
            $request = $step['request'];
            $new = $step['replacement'];
            // The warning's link goes to the shop's page where both ids are of the form PaymentHood gives them.
            $warning = [
                'app' => $request['app'],
                'appId' => self::isAppId($request['appId']) ? $request['appId'] : '',
                'shopId' => self::isProjectId($request['shopId']) ? $request['shopId'] : '',
            ];
            $isSameShop = $new !== null && strcasecmp($new['appId'], $request['appId']) === 0
                && strcasecmp($new['shopId'], $request['shopId']) === 0;
            $isKeyKept = $new !== null && $new['token'] === $step['key'];

            // A key the new connection holds, of a shop it subscribes again: nothing of it is ended or retired.
            if ($isSameShop && $isKeyKept) {
                PaymentHoodHandler::safeLogModuleCall($endAction, $request, ['result' => 'not_sent', 'reason' => 'same_shop']);
                PaymentHoodHandler::safeLogModuleCall($keyAction, $request, ['result' => 'not_sent', 'reason' => 'key_kept']);
                continue;
            }

            $whose = self::isAppId($request['appId'])
                ? self::readSubscription($request['appId'], $step['key'], $send)
                : ['state' => 'no_app_id', 'httpCode' => 0, 'address' => ''];
            // Only the site the System URL names ends this site's events and retires a key: a copy holds both of the store's.
            if (($whose['state'] === 'own' || $whose['state'] === 'none') && $site !== 'same') {
                $whose = ['state' => $site, 'httpCode' => $whose['httpCode'], 'address' => $site === 'another_host' ? (string) $requestHost : ''];
            }

            if ($whose['state'] !== 'own' && $whose['state'] !== 'none') {
                $line = ['result' => 'not_sent'] + ($whose['state'] === 'unread' ? ['httpCode' => $whose['httpCode']] : []) + ['reason' => [
                    'refused' => 'key_refused',
                    'another' => 'another_address',
                    'unread' => 'subscription_not_read',
                    'another_host' => 'another_host',
                    'no_request_host' => 'no_request_host',
                    'no_system_url' => 'no_system_url',
                    'no_app_id' => 'no_app_id',
                ][$whose['state']]];
                PaymentHoodHandler::safeLogModuleCall($endAction, $request, $line);
                PaymentHoodHandler::safeLogModuleCall($keyAction, $request, $line);
                // A refused key works no more: there is nothing left to tell of.
                if ($whose['state'] !== 'refused') {
                    $warnings[] = ['warning' => 'left', 'reason' => $line['reason'], 'address' => $whose['address'], 'during' => $during]
                        + $warning;
                }
                continue;
            }

            // Ended while the key can still end it, and whatever comes of it the key is retired after.
            if ($whose['state'] === 'none') {
                PaymentHoodHandler::safeLogModuleCall($endAction, $request, ['result' => 'not_sent', 'reason' => 'no_subscription']);
            } elseif ($isSameShop) {
                PaymentHoodHandler::safeLogModuleCall($endAction, $request, ['result' => 'not_sent', 'reason' => 'same_shop']);
            } elseif (!self::endSubscription($endAction, $request, $step['key'], $send)) {
                $warnings[] = ['warning' => 'events'] + $warning;
            }

            if ($isKeyKept) {
                PaymentHoodHandler::safeLogModuleCall($keyAction, $request, ['result' => 'not_sent', 'reason' => 'key_kept']);
                continue;
            }

            $httpCode = self::retireKey($request['appId'], $step['key'], $send);
            if ($httpCode === 204) {
                PaymentHoodHandler::safeLogModuleCall($keyAction, $request, ['result' => 'retired', 'httpCode' => $httpCode]);
                continue;
            }

            PaymentHoodHandler::safeLogModuleCall($keyAction, $request,
                ['result' => 'not_retired', 'httpCode' => $httpCode, 'reason' => self::failureReason($httpCode)]);
            $warnings[] = ['warning' => 'key'] + $warning;
        }

        return $warnings;
    }

    /**
     * Retires a shop's key at PaymentHood with the key itself, under its app's id: DELETE /v1/apps/{appId}/key.
     * PaymentHood answers 204 for a key it retired now or before, and only that counts: anything else, no answer among
     * them, leaves the store unable to tell, as a lost answer may follow a key retired.
     *
     * @param callable|null $send Replaces the HTTP call in the plain-PHP checks.
     * @return int PaymentHood's status; 0 where it did not answer.
     */
    public static function retireKey(string $appId, string $key, ?callable $send = null): int
    {
        return self::send($send, 'DELETE', PaymentHoodMerchantApi::baseUrl() . PaymentHoodMerchantApi::appRoute($appId, ['key']), [
            'Authorization: Bearer ' . $key,
            'Accept: application/json',
        ], '', self::RETIRE_TIMEOUT)['httpCode'];
    }

    /**
     * Whose a shop's events are, read with its key before anything of it is ended or retired: GET
     * /v1/apps/{appId}/event-subscription, the key's own shop's, 5 seconds at most. own: they are posted to this site
     * (isSameEventsAddress()); another: to another site's address, given; none: the shop has no subscription; refused: the
     * key is refused (401), as it works no more; no_system_url: they are posted somewhere, and WHMCS has no System URL to
     * tell this site's address by; unread: no answer says (none, a timeout, a 5xx or another status, or an answer that is
     * no subscription).
     *
     * @param callable|null $send Replaces the HTTP call in the plain-PHP checks.
     * @return array{state: string, httpCode: int, address: string}
     */
    private static function readSubscription(string $appId, string $key, ?callable $send): array
    {
        $reply = self::send($send, 'GET', PaymentHoodMerchantApi::baseUrl() . PaymentHoodMerchantApi::appRoute($appId, ['event-subscription']), [
            'Authorization: Bearer ' . $key,
            'Accept: application/json',
        ], '', self::SUBSCRIPTION_READ_TIMEOUT);
        $read = ['state' => 'unread', 'httpCode' => $reply['httpCode'], 'address' => ''];
        if ($reply['httpCode'] === 401) {
            return ['state' => 'refused'] + $read;
        }

        $subscription = $reply['httpCode'] === 200 ? json_decode($reply['body'], true) : null;
        $address = is_array($subscription) ? ($subscription['url'] ?? null) : null;
        if (!is_array($subscription) || !array_key_exists('url', $subscription) || ($address !== null && !is_string($address))) {
            return $read;
        }

        if ($address === null || trim($address) === '') {
            return ['state' => 'none'] + $read;
        }

        $own = self::eventsAddress();
        if ($own === null) {
            return ['state' => 'no_system_url'] + $read;
        }

        return self::isSameEventsAddress($address, $own)
            ? ['state' => 'own'] + $read
            : ['state' => 'another', 'address' => substr($address, 0, 500)] + $read;
    }

    /**
     * Ends a shop's event subscription that posts to this site, with its key, as subscribeEvents() made it, with no
     * address: PUT /v1/apps/{appId}/event-subscription with {"url":null}, the key's own shop's. Only a 200 confirms it.
     *
     * @param string $action The module log's action for it.
     * @param array{adminId: int, app: string, appId: string, shopId: string} $request The app, as its log line names it.
     * @param callable|null $send Replaces the HTTP call in the plain-PHP checks.
     */
    private static function endSubscription(string $action, array $request, string $key, ?callable $send): bool
    {
        $url = PaymentHoodMerchantApi::baseUrl() . PaymentHoodMerchantApi::appRoute($request['appId'], ['event-subscription']);
        $httpCode = self::send($send, 'PUT', $url, [
            'Authorization: Bearer ' . $key,
            'Content-Type: application/json',
            'Accept: application/json',
        ], (string) json_encode(['url' => null]), self::RETIRE_TIMEOUT)['httpCode'];

        $ended = $httpCode === 200;
        PaymentHoodHandler::safeLogModuleCall($action, $request, $ended
            ? ['result' => 'ended', 'httpCode' => $httpCode]
            : ['result' => 'not_ended', 'httpCode' => $httpCode, 'reason' => self::failureReason($httpCode)]);

        return $ended;
    }

    /**
     * How the page names another site's events address: its host, as the admin knows a site by, or the whole address
     * where the host is this site's own (another installation under it).
     */
    public static function addressShown(string $address): string
    {
        $host = parse_url($address, PHP_URL_HOST);
        $own = parse_url((string) self::eventsAddress(), PHP_URL_HOST);

        return is_string($host) && $host !== '' && strcasecmp($host, is_string($own) ? $own : '') !== 0 ? strtolower($host) : $address;
    }

    /**
     * Why a call did not do what it was for, in this plugin's own words: nothing of PaymentHood's answer, nor of the
     * transport's error, reaches the log, as either may quote what was sent.
     */
    private static function failureReason(int $httpCode): string
    {
        if ($httpCode === 0) {
            return 'unreachable';
        }

        return $httpCode === 401 || $httpCode === 403 ? 'refused' : 'unexpected_status';
    }

    /**
     * @return array{httpCode: int, body: string, error: string}
     */
    private static function send(?callable $send, string $method, string $url, array $headers, string $body,
        int $timeout = PaymentHoodMerchantApi::TIMEOUT): array
    {
        $reply = $send !== null
            ? $send($method, $url, $headers, $body, $timeout)
            : self::sendWithCurl($method, $url, $headers, $body, $timeout);

        return [
            'httpCode' => isset($reply['httpCode']) ? (int) $reply['httpCode'] : 0,
            'body' => isset($reply['body']) && is_string($reply['body']) ? $reply['body'] : '',
            'error' => isset($reply['error']) ? (string) $reply['error'] : '',
        ];
    }

    /**
     * What cURL is given for a call: no redirect followed, as each call carries a key or a code, and its time limit
     * (connecting takes at most PaymentHoodMerchantApi's 10 seconds of it). A call without a body sends none, where cURL
     * would send an empty form.
     */
    public static function curlOptions(string $method, array $headers, string $body, int $timeout = PaymentHoodMerchantApi::TIMEOUT): array
    {
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => min(PaymentHoodMerchantApi::CONNECT_TIMEOUT, $timeout),
            CURLOPT_TIMEOUT => $timeout,
        ];
        if ($body !== '') {
            $options[CURLOPT_POSTFIELDS] = $body;
        }

        return $options;
    }

    private static function sendWithCurl(string $method, string $url, array $headers, string $body, int $timeout): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, self::curlOptions($method, $headers, $body, $timeout));
        $response = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        return [
            'httpCode' => $httpCode,
            'body' => is_string($response) ? $response : '',
            'error' => $error,
        ];
    }

    // ── The stored connection (tblpaymentgateways) ──────────────────────

    /**
     * Stores a connection: the project, both apps with their keys, shops and signing secrets, and the webhook token, in
     * one database transaction, so that all of it is stored or none of it. The answers kept of the apps' ways to pay
     * (PaymentHoodHandler::checkoutOffer()) go with the keys that read them.
     *
     * Two things are decided here, from what was stored before:
     * - the webhook token is kept only for the project that is already connected (see canKeepWebhookToken());
     * - sandbox mode is switched on only at a shop's very first connect, the default a shop always started with. A
     *   shop that was connected before keeps the mode it has.
     *
     * @param array $connection What parseConnection() gave.
     * @return array{webhookToken: string, webhookTokenIsNew: bool, firstConnect: bool}
     * @throws \Throwable When the database refuses; the transaction is undone and what was stored before stays. Its
     *                    message may quote what was being written, keys included, so a caller must not log or show it.
     */
    public static function storeConnection(array $connection): array
    {
        return Capsule::connection()->transaction(function () use ($connection) {
            // A shop that was ever connected has an 'activated' row: a disconnect sets it to 0 and leaves it there.
            $firstConnect = self::readSetting('activated') === null;

            $storedWebhookToken = self::readSetting('webhookToken');
            $keepWebhookToken = self::canKeepWebhookToken(
                self::readSetting('projectId'),
                $storedWebhookToken,
                $connection['projectId']
            );
            $webhookToken = $keepWebhookToken ? trim((string) $storedWebhookToken) : bin2hex(random_bytes(32));

            $settings = [
                'projectId' => $connection['projectId'],
                'projectName' => $connection['projectName'],
                'LiveAppId' => $connection['live']['appId'],
                'LiveAppToken' => $connection['live']['token'],
                'LiveShopId' => $connection['live']['shopId'],
                'LiveWebhookSigningSecret' => $connection['live']['signingSecret'],
                'SandboxAppId' => $connection['sandbox']['appId'],
                'SandboxAppToken' => $connection['sandbox']['token'],
                'SandboxShopId' => $connection['sandbox']['shopId'],
                'SandboxWebhookSigningSecret' => $connection['sandbox']['signingSecret'],
                'webhookToken' => $webhookToken,
            ];

            // The old connection goes whole before the new one comes, and the shop counts as connected only when all
            // of it is there. A transaction makes this one step; on tables without transactions (MyISAM) a write that
            // fails halfway then leaves the shop disconnected, never with one project's app beside another's.
            if (!$firstConnect) {
                self::writeSetting('activated', '0');
            }
            self::deleteConnectionSettings();
            // What was kept of the apps' ways to pay was read with the keys this connection replaces.
            self::deleteSetting(PaymentHoodHandler::CHECKOUT_OFFER_SETTING);
            foreach ($settings as $setting => $value) {
                self::writeSetting($setting, $value);
            }
            if ($firstConnect) {
                self::writeSetting('IsSandboxActivated', 'on');
            }
            self::writeSetting('activated', '1');

            return [
                'webhookToken' => $webhookToken,
                'webhookTokenIsNew' => !$keepWebhookToken,
                'firstConnect' => $firstConnect,
            ];
        });
    }

    /**
     * Removes the stored connection: the project's id and name, both app ids, both keys, both shop ids, both signing
     * secrets and the webhook token, in one database transaction. The gateway then takes no payments until a new
     * connect. The sandbox setting stays as it is.
     *
     * @param array|null $snapshot What heldApps() gave when the disconnect began: the connection is removed only while
     *                             it is still that one (its app ids and keys, read again here from the database). A
     *                             connect stored since then is an admin's newer connection, and it stays.
     * @return bool Whether it was removed; false where a newer connection was kept.
     * @throws \Throwable When the database refuses; the transaction is undone.
     */
    public static function clearConnection(?array $snapshot = null): bool
    {
        return Capsule::connection()->transaction(function () use ($snapshot) {
            if ($snapshot !== null) {
                $now = self::heldApps();
                foreach (['live', 'sandbox'] as $app) {
                    if ($now[$app]['appId'] !== ($snapshot[$app]['appId'] ?? '') || $now[$app]['key'] !== ($snapshot[$app]['key'] ?? '')) {
                        return false;
                    }
                }
            }

            // Only a shop that was connected has the row; making it here would pass a never-connected shop off as one
            // at its first connect.
            if (self::readSetting('activated') !== null) {
                self::writeSetting('activated', '0');
            }
            self::deleteConnectionSettings();

            return true;
        });
    }

    private static function deleteConnectionSettings(): void
    {
        foreach (self::CONNECTION_SETTINGS as $setting) {
            self::deleteSetting($setting);
        }
    }

    private static function deleteSetting(string $setting): void
    {
        Capsule::table('tblpaymentgateways')
            ->where('gateway', PaymentHoodHandler::PAYMENTHOOD_GATEWAY)
            ->whereRaw('LOWER(setting) = ?', [strtolower($setting)])
            ->delete();
    }

    /** A gateway setting's stored value, or null when there is no such row. A database error is not hidden. */
    private static function readSetting(string $setting): ?string
    {
        $row = Capsule::table('tblpaymentgateways')
            ->where('gateway', PaymentHoodHandler::PAYMENTHOOD_GATEWAY)
            ->whereRaw('LOWER(setting) = ?', [strtolower($setting)])
            ->orderBy('id', 'desc')
            ->first();

        return $row === null ? null : (string) $row->value;
    }

    /**
     * Writes one gateway setting: its newest row is updated, older duplicates of it go, a missing one is added. Unlike
     * PaymentHoodHandler::saveGatewaySetting() it lets a database error out, which is what undoes the transaction it
     * is part of.
     */
    private static function writeSetting(string $setting, string $value): void
    {
        $rows = Capsule::table('tblpaymentgateways')
            ->where('gateway', PaymentHoodHandler::PAYMENTHOOD_GATEWAY)
            ->whereRaw('LOWER(setting) = ?', [strtolower($setting)])
            ->orderBy('id', 'desc')
            ->get();

        $keepId = null;
        foreach ($rows as $row) {
            if ($keepId === null) {
                $keepId = $row->id;
            } else {
                Capsule::table('tblpaymentgateways')->where('id', $row->id)->delete();
            }
        }

        if ($keepId !== null) {
            Capsule::table('tblpaymentgateways')->where('id', $keepId)->update(['value' => $value]);
            return;
        }

        Capsule::table('tblpaymentgateways')->insert([
            'gateway' => PaymentHoodHandler::PAYMENTHOOD_GATEWAY,
            'setting' => $setting,
            'value' => $value,
        ]);
    }

    /**
     * Creates the invoice custom fields the gateway keeps PaymentHood's provider, app id and payment id in, where
     * they are missing, as an activation always did.
     */
    public static function createInvoiceCustomFields(): void
    {
        try {
            $now = date('Y-m-d H:i:s');

            $fields = [
                [
                    'fieldname' => 'paymenthood_provider',
                    'description' => 'PaymentHood Payment Provider',
                ],
                [
                    'fieldname' => 'paymenthood_app_id',
                    'description' => 'PaymentHood App ID',
                ],
                [
                    'fieldname' => 'paymenthood_payment_id',
                    'description' => 'PaymentHood Payment ID',
                ],
            ];

            foreach ($fields as $field) {
                $fieldName = $field['fieldname'];
                $exists = Capsule::table('tblcustomfields')
                    ->where('type', 'invoice')
                    ->where('fieldname', $fieldName)
                    ->exists();

                if ($exists) {
                    continue;
                }

                Capsule::table('tblcustomfields')->insert([
                    'type' => 'invoice',
                    'fieldname' => $fieldName,
                    'fieldtype' => 'text',
                    'description' => $field['description'],
                    'fieldoptions' => '',
                    'regexpr' => '',
                    'adminonly' => 'on',
                    'required' => '',
                    'showorder' => 'on',
                    'showinvoice' => '',
                    'sortorder' => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                PaymentHoodHandler::safeLogModuleCall('gateway_custom_field_created', [
                    'fieldname' => $fieldName,
                ], []);
            }
        } catch (\Throwable $e) {
            PaymentHoodHandler::safeLogModuleCall('gateway_custom_field_error', [], [
                'error' => $e->getMessage()
            ]);
        }
    }
}
