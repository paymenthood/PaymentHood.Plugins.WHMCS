<?php
use WHMCS\Database\Capsule;

if (!defined("WHMCS")) {
    die("This file cannot be accessed directly");
}

/**
 * Connects this WHMCS to a PaymentHood license, and stores and removes that connection.
 *
 * The protocol is the same in every PaymentHood plugin. An admin starts a connect, which makes a state and a code
 * verifier and keeps them, as the pending connect, in that admin's WHMCS session for 15 minutes. The admin chooses a
 * license on PaymentHood's console, which sends the browser back with the license id and a code that lives a minute.
 * The code is traded for a key of each of the license's two apps in a server-to-server call that also shows the
 * verifier, so a code that was not made for this shop's own connect gets nothing.
 *
 * Only the admin addon module (paymenthoodconnect.php, beside this file) loads this class. The gateway module, the
 * gateway callback, get-payment-profiles.php and the hooks never do, so no page a visitor can open is able to start a
 * connect, complete one or change the stored connection.
 */
class PaymentHoodConnection
{
    /** Session key of the pending connect. */
    const PENDING_SESSION_KEY = 'paymenthood_pending_connect';

    /** How long a started connect may take, in seconds. */
    const PENDING_TTL_SECONDS = 900;

    /**
     * The settings that are the stored connection. They are written together when a connect succeeds and removed
     * together at a disconnect. None of them is a field of the gateway's settings form, so WHMCS never prints one.
     */
    const CONNECTION_SETTINGS = [
        'licenseId',
        'licenseName',
        'LiveAppId',
        'LiveAppToken',
        'LiveWebhookSigningSecret',
        'SandboxAppId',
        'SandboxAppToken',
        'SandboxWebhookSigningSecret',
        'webhookToken',
    ];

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
    public static function newPendingConnect(int $adminId, int $now): array
    {
        return [
            'state' => bin2hex(random_bytes(32)),
            'codeVerifier' => self::base64UrlEncode(random_bytes(32)),
            'adminId' => $adminId,
            'createdAt' => $now,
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
    public static function isLicenseId($value): bool
    {
        return is_string($value)
            && preg_match('/\A[0-9a-fA-F]{8}-([0-9a-fA-F]{4}-){3}[0-9a-fA-F]{12}\z/', $value) === 1;
    }

    /**
     * Whether a value can be sent as a bearer token: printable ASCII with no space in it. The console's code and an
     * app's key both travel in an Authorization header, where a line break would add a header of the sender's choice.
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

    /** The address on PaymentHood's console where the admin chooses the license. */
    public static function buildConsoleConnectUrl(string $returnUrl, string $codeChallenge): string
    {
        return PaymentHoodHandler::paymenthood_ConsoleUrl() . '/connect?returnUrl=' . rawurlencode($returnUrl)
            . '&codeChallenge=' . rawurlencode($codeChallenge);
    }

    /** @param mixed $value */
    public static function isAdminFolderName($value): bool
    {
        return is_string($value) && preg_match('/\A[A-Za-z0-9_-][A-Za-z0-9._-]{0,63}\z/', $value) === 1;
    }

    /**
     * The connection in a 200 answer of POST /api/licenses/{licenseId}/connections, or null when the answer is not
     * complete. A complete answer names the license that was asked for and holds exactly one live and one sandbox app,
     * each with an app id and a key. Nothing is taken from an answer that is not complete, so the apps of two licenses
     * can never end up stored side by side.
     *
     * @param mixed $answer The decoded JSON of the answer.
     * @return array{licenseId: string, licenseName: string, live: array{appId: string, token: string, signingSecret: string}, sandbox: array{appId: string, token: string, signingSecret: string}}|null
     */
    public static function parseConnection($answer, string $licenseId): ?array
    {
        if (!is_array($answer)) {
            return null;
        }

        $answerLicenseId = self::readField($answer, 'licenseId');
        if (!self::isLicenseId($answerLicenseId) || strcasecmp($answerLicenseId, $licenseId) !== 0) {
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
            $token = self::readField($app, 'authorizationCode');
            if (!is_bool($isSandbox) || !self::isAppId($appId) || !self::isBearerToken($token)) {
                return null;
            }

            // A second live app, or a second sandbox app, is not an answer this plugin knows how to store.
            $kind = $isSandbox ? 'sandbox' : 'live';
            if ($found[$kind] !== null) {
                return null;
            }

            // An app that sends no signing secret has signing off: '' is stored, and its webhooks are then checked
            // by the bearer token alone.
            $signingSecret = self::readField($app, 'webhookSigningSecret');
            $found[$kind] = [
                'appId' => $appId,
                'token' => $token,
                'signingSecret' => is_string($signingSecret) ? trim($signingSecret) : '',
            ];
        }

        if ($found['live'] === null || $found['sandbox'] === null || $found['live']['appId'] === $found['sandbox']['appId']) {
            return null;
        }

        $licenseName = self::readField($answer, 'licenseName');

        return [
            'licenseId' => strtolower($answerLicenseId),
            'licenseName' => is_string($licenseName) ? trim($licenseName) : '',
            'live' => $found['live'],
            'sandbox' => $found['sandbox'],
        ];
    }

    /**
     * Why a connect was refused, as the notice to show: the code ran out (401), was not made for this connect or is of
     * another license (403), the license is closed (400 with a LicenseClosedException), or anything else.
     */
    public static function failureNotice(int $httpCode, string $body): string
    {
        if ($httpCode === 401) {
            return 'code_expired';
        }
        if ($httpCode === 403) {
            return 'code_refused';
        }
        if ($httpCode === 400 && stripos($body, 'LicenseClosedException') !== false) {
            return 'license_closed';
        }

        return 'connect_failed';
    }

    /**
     * Whether the stored webhook token may go on being used. One token is shared by a license's two apps and by
     * nothing else: a connect to the license that is already connected keeps it (its apps know it already), and a
     * connect to any other license gets a new one, so that no license's apps are sent the token of another's.
     *
     * @param mixed $storedLicenseId
     * @param mixed $storedWebhookToken
     */
    public static function canKeepWebhookToken($storedLicenseId, $storedWebhookToken, string $licenseId): bool
    {
        return is_string($storedLicenseId) && is_string($storedWebhookToken)
            && trim($storedWebhookToken) !== ''
            && strcasecmp(trim($storedLicenseId), $licenseId) === 0;
    }

    /**
     * A field of an API answer, matched by name ignoring case (the API may send licenseId or LicenseId).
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

    // ── The call to PaymentHood ─────────────────────────────────────────

    /**
     * Trades the console's code for the connection, server to server. Nothing of it is logged here: the code, the
     * verifier and the answer (which holds the apps' keys) must never reach a log.
     *
     * @param callable|null $send Replaces the HTTP call in the plain-PHP checks (tests/connect-check.php).
     * @return array{httpCode: int, body: string, error: string}
     */
    public static function requestConnection(string $licenseId, string $authorizationCode, string $codeVerifier, ?callable $send = null): array
    {
        $url = PaymentHoodHandler::paymenthood_getPaymentAppBaseUrl() . '/licenses/' . rawurlencode($licenseId) . '/connections';

        return self::send($send, 'POST', $url, [
            'Authorization: Bearer ' . $authorizationCode,
            'Content-Type: application/json',
            'Accept: application/json',
        ], (string) json_encode(['codeVerifier' => $codeVerifier]));
    }

    /**
     * Tells an app which bearer token to send with its webhooks (PATCH /api/apps/{appId} with the app's key), as an
     * activation always did.
     *
     * @param callable|null $send Replaces the HTTP call in the plain-PHP checks.
     */
    public static function registerWebhook(string $appId, string $appToken, string $webhookToken, ?callable $send = null): bool
    {
        PaymentHoodHandler::safeLogModuleCall('gateway_webhook_registration_start', [
            'appId' => $appId
        ], []);

        $url = PaymentHoodHandler::paymenthood_getPaymentAppBaseUrl() . '/apps/' . rawurlencode($appId);
        $payload = [
            'webhookAuthorizationHeaderScheme' => ['value' => 'Bearer'],
            'webhookAuthorizationHeaderParameter' => ['value' => $webhookToken],
        ];

        $reply = self::send($send, 'PATCH', $url, [
            'Authorization: Bearer ' . $appToken,
            'Content-Type: application/json',
            'Accept: text/plain',
        ], (string) json_encode($payload));

        $success = $reply['httpCode'] >= 200 && $reply['httpCode'] < 300;
        $result = [
            'httpCode' => $reply['httpCode'],
            'success' => $success,
            'curlError' => $reply['error'],
        ];

        // A successful reply is just the app's settings and is not worth logging. A failed one says why, so keep it.
        // PaymentHood echoes the webhook token back in the app settings, so it is blanked before the reply is cut.
        if (!$success && $reply['body'] !== '') {
            $result['responseBody'] = substr(PaymentHoodHandler::redactSecrets($reply['body']), 0, 2000);
        }

        // The webhook token is a credential, so it is kept out of the log.
        $payload['webhookAuthorizationHeaderParameter']['value'] = '[redacted]';
        PaymentHoodHandler::safeLogModuleCall('gateway_webhook_registration_completed', [
            'appId' => $appId,
            'url' => $url,
            'payload' => $payload
        ], $result);

        return $success;
    }

    /**
     * @return array{httpCode: int, body: string, error: string}
     */
    private static function send(?callable $send, string $method, string $url, array $headers, string $body): array
    {
        $reply = $send !== null
            ? $send($method, $url, $headers, $body)
            : self::sendWithCurl($method, $url, $headers, $body);

        return [
            'httpCode' => isset($reply['httpCode']) ? (int) $reply['httpCode'] : 0,
            'body' => isset($reply['body']) && is_string($reply['body']) ? $reply['body'] : '',
            'error' => isset($reply['error']) ? (string) $reply['error'] : '',
        ];
    }

    private static function sendWithCurl(string $method, string $url, array $headers, string $body): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
        ]);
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
     * Stores a connection: the license, both apps with their keys and signing secrets, and the webhook token, in one
     * database transaction, so that all of it is stored or none of it.
     *
     * Two things are decided here, from what was stored before:
     * - the webhook token is kept only for the license that is already connected (see canKeepWebhookToken());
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
                self::readSetting('licenseId'),
                $storedWebhookToken,
                $connection['licenseId']
            );
            $webhookToken = $keepWebhookToken ? trim((string) $storedWebhookToken) : bin2hex(random_bytes(32));

            $settings = [
                'licenseId' => $connection['licenseId'],
                'licenseName' => $connection['licenseName'],
                'LiveAppId' => $connection['live']['appId'],
                'LiveAppToken' => $connection['live']['token'],
                'LiveWebhookSigningSecret' => $connection['live']['signingSecret'],
                'SandboxAppId' => $connection['sandbox']['appId'],
                'SandboxAppToken' => $connection['sandbox']['token'],
                'SandboxWebhookSigningSecret' => $connection['sandbox']['signingSecret'],
                'webhookToken' => $webhookToken,
            ];

            // The old connection goes whole before the new one comes, and the shop counts as connected only when all
            // of it is there. A transaction makes this one step; on tables without transactions (MyISAM) a write that
            // fails halfway then leaves the shop disconnected, never with one license's app beside another's.
            if (!$firstConnect) {
                self::writeSetting('activated', '0');
            }
            self::deleteConnectionSettings();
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
     * Removes the stored connection: the license's id and name, both app ids, both keys, both signing secrets and the
     * webhook token, in one database transaction. The gateway then takes no payments until a new connect. The sandbox
     * setting stays as it is.
     *
     * @throws \Throwable When the database refuses; the transaction is undone.
     */
    public static function clearConnection(): void
    {
        Capsule::connection()->transaction(function () {
            // Only a shop that was connected has the row; making it here would pass a never-connected shop off as one
            // at its first connect.
            if (self::readSetting('activated') !== null) {
                self::writeSetting('activated', '0');
            }
            self::deleteConnectionSettings();
        });
    }

    private static function deleteConnectionSettings(): void
    {
        foreach (self::CONNECTION_SETTINGS as $setting) {
            Capsule::table('tblpaymentgateways')
                ->where('gateway', PaymentHoodHandler::PAYMENTHOOD_GATEWAY)
                ->whereRaw('LOWER(setting) = ?', [strtolower($setting)])
                ->delete();
        }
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
