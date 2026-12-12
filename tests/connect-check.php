<?php
// Plain-PHP checks for connecting a shop to a PaymentHood project (modules/addons/paymenthoodconnect) and for what is
// left of the old activation. No WHMCS and no network needed: WHMCS's database, CSRF token and module log are
// stand-ins (tests/support/fake-whmcs.php), and the calls to PaymentHood are answered by a recorder in this file.
//   php tests/connect-check.php
// Exits 1 when an expectation failed.

// Nothing is printed before the end: PHP cannot start a session, or write one and open it again, after output.
ob_start();

define('WHMCS', true);
define('ADMINAREA', true);
define('ROOTDIR', sys_get_temp_dir() . '/paymenthood-connect-check-no-whmcs-here');

require __DIR__ . '/support/fake-whmcs.php';
require __DIR__ . '/../modules/addons/paymenthoodconnect/paymenthoodconnect.php';

use WHMCS\Database\Capsule;

$failures = 0;

function expectTrue(string $name, bool $condition): void
{
    global $failures;
    if (!$condition) {
        $failures++;
        echo "FAIL  $name\n";
        return;
    }
    echo "ok    $name\n";
}

function expectSame(string $name, $expected, $actual): void
{
    global $failures;
    if ($actual !== $expected) {
        $failures++;
        echo "FAIL  $name: expected " . var_export($expected, true) . ', got ' . var_export($actual, true) . "\n";
        return;
    }
    echo "ok    $name\n";
}

/** An array in the order of its keys, so that two with the same content compare as the same. */
function sorted(array $values): array
{
    ksort($values);
    return $values;
}

/** A request as PHP would hand it to the page. */
/** An admin's request, to the host the admin's browser names: the System URL's, unless a check names another. */
function request(string $method, array $get = [], array $post = [], ?string $host = 'shop.example.com'): void
{
    $_SERVER['REQUEST_METHOD'] = $method;
    $_GET = $get;
    $_POST = $post;
    unset($_SERVER['HTTP_X_FORWARDED_HOST'], $_SERVER['HTTP_HOST']);
    if ($host !== null) {
        $_SERVER['HTTP_HOST'] = $host;
    }
}

/** An app's key as a connect answers it: a shop's key ("ph_..."), or a token of PaymentHood's earlier API, as before 1.5.0. */
function appKey(string $kind, string $tag, bool $isEarlier = false): string
{
    return $isEarlier ? "KEY.$kind.$tag" : "ph_{$kind}_KEY.$tag";
}

/** The id of a project's shop in one of its apps. */
function shopId(string $kind, string $tag): string
{
    return str_repeat($tag, 8) . ($kind === 'live' ? '-1111-4111-8111-' : '-2222-4222-8222-') . str_repeat($tag, 12);
}

/** The answer of POST /v1/projects/{id}/connections for a project, as the API sends it. */
function connectionAnswer(string $projectId, string $projectName, string $tag, bool $isEarlier = false): string
{
    $apps = [];
    foreach (['live' => "app-$tag", 'sandbox' => "app-{$tag}_sandbox"] as $kind => $appId) {
        $apps[] = [
            'appId' => $appId,
            'shopId' => shopId($kind, $tag),
            'apiKey' => appKey($kind, $tag, $isEarlier),
            'webhookSigningSecret' => "whsec_{$kind}_$tag",
            'isSandbox' => $kind === 'sandbox',
        ];
    }

    return json_encode(['projectId' => $projectId, 'projectName' => $projectName, 'apps' => $apps]);
}

/** Stands in for PaymentHood: records every call and answers it. */
final class FakePaymentHood
{
    /** @var array[] */
    public $requests = [];

    /** @var array The answer to the next POST .../connections. */
    public $connectReply = ['httpCode' => 500, 'body' => '', 'error' => ''];

    /** @var array<string, array> Answers to a call of an app (an event subscription, a PATCH), by app id; 200 when not named. */
    public $appReplies = [];

    /** The events address of this installation, where the shops' subscriptions post unless an answer says otherwise. */
    const OWN_EVENTS_URL = 'https://shop.example.com/whmcs/modules/gateways/callback/paymenthood.php';

    /**
     * @var array<string, array> Answers to GET .../apps/{appId}/event-subscription, by app id; when not named, a subscription
     *      that posts to this installation.
     */
    public $subscriptionReplies = [];

    /** @var array[] What the session held as the pending connect while .../connections was being called. */
    public $pendingDuringConnect = [];

    /** @var array<string, array> Answers to DELETE .../apps/{appId}/key, by the key it carries; 204 when not named. */
    public $keyReplies = [];

    /** @var callable|null Run at each call, given its method and its key: what happens elsewhere while the call is on its way. */
    public $onCall = null;

    public function __invoke(string $method, string $url, array $headers, string $body, int $timeout = 0): array
    {
        // The live key stored while the call is made: whether a connect called before or after storing its answer.
        $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body,
            'storedLiveKey' => Capsule::setting('LiveAppToken'), 'timeout' => $timeout];
        if ($this->onCall !== null) {
            ($this->onCall)($method, $this->bearer($headers));
        }

        if ($method === 'DELETE' && substr($url, -4) === '/key') {
            return $this->keyReplies[$this->bearer($headers)] ?? ['httpCode' => 204, 'body' => '', 'error' => ''];
        }

        if (substr($url, -12) === '/connections') {
            $sessionFile = rtrim(session_save_path(), '/\\') . '/sess_' . session_id();
            $this->pendingDuringConnect[] = [
                'inMemory' => PaymentHoodConnection::readPendingConnect(),
                'sessionFileRead' => is_file($sessionFile),
                'inSessionFile' => is_file($sessionFile)
                    && strpos((string) file_get_contents($sessionFile), PaymentHoodConnection::PENDING_SESSION_KEY) !== false,
            ];

            return $this->connectReply;
        }

        $appId = preg_match('~/apps/([^/]+)~', $url, $match) === 1 ? $match[1] : '';
        if ($method === 'GET' && substr($url, -19) === '/event-subscription') {
            return $this->subscriptionReplies[$appId] ?? self::subscription(self::OWN_EVENTS_URL);
        }

        return $this->appReplies[$appId] ?? ['httpCode' => 200, 'body' => '{}', 'error' => ''];
    }

    /** PaymentHood's answer to a subscription's read: one that posts to this address, or none. */
    public static function subscription(?string $url): array
    {
        return ['httpCode' => 200, 'error' => '', 'body' => (string) json_encode([
            'url' => $url,
            'authorizationHeaderScheme' => $url === null ? null : 'Bearer',
            'authorizationHeaderParameter' => $url === null ? null : '************cdef',
            'isSigningEnabled' => true,
        ], JSON_UNESCAPED_SLASHES)];
    }

    public function count(string $urlPart): int
    {
        $count = 0;
        foreach ($this->requests as $made) {
            if (strpos($made['url'], $urlPart) !== false) {
                $count++;
            }
        }
        return $count;
    }

    /** How many calls have an address that ends with this. */
    public function countEnding(string $urlEnd): int
    {
        return count(array_filter($this->requests, function ($made) use ($urlEnd) {
            return substr($made['url'], -strlen($urlEnd)) === $urlEnd;
        }));
    }

    /** The call whose address ends with this. */
    public function to(string $urlEnd): ?array
    {
        foreach ($this->requests as $made) {
            if (substr($made['url'], -strlen($urlEnd)) === $urlEnd) {
                return $made;
            }
        }
        return null;
    }

    /** The key each call (of this method, where one is named) carried as its Bearer token, in the order of the calls. */
    public function keysSent(string $method = ''): array
    {
        $calls = array_filter($this->requests, function ($made) use ($method) { return $method === '' || $made['method'] === $method; });
        return array_values(array_map(function ($made) { return $this->bearer($made['headers']); }, $calls));
    }

    /** Each call as [its method, its key], in the order of the calls. */
    public function methodsAndKeys(): array
    {
        return array_map(function ($made) { return [$made['method'], $this->bearer($made['headers'])]; }, $this->requests);
    }

    /** The seconds each call was given, in the order of the calls. */
    public function timeouts(): array
    {
        return array_column($this->requests, 'timeout');
    }

    /** Each call as [its method, its address, its key, the live key stored as it was made], in the order of the calls. */
    public function calls(): array
    {
        return array_map(function ($made) {
            return [$made['method'], $made['url'], $this->bearer($made['headers']), $made['storedLiveKey']];
        }, $this->requests);
    }

    private function bearer(array $headers): string
    {
        foreach ($headers as $header) {
            if (strncmp($header, 'Authorization: Bearer ', 22) === 0) {
                return substr($header, 22);
            }
        }
        return '';
    }
}

/** The lines the disconnects since this entry of the module log wrote of each app's key, request and answer together. */
function retirements(int $from): array
{
    return logLines('disconnect_key_retirement', $from);
}

/** The lines the disconnects since this entry wrote of each shop's event subscription, request and answer together. */
function subscriptionEnds(int $from): array
{
    return logLines('disconnect_event_subscription_end', $from);
}

function logLines(string $action, int $from): array
{
    $lines = [];
    foreach (array_slice($GLOBALS['paymenthoodTestLog'], $from) as $entry) {
        if ($entry['action'] === $action) {
            $lines[] = array_merge($entry['request'], $entry['response']);
        }
    }
    return $lines;
}

/**
 * The warnings a page shows of keys and events a connect or a disconnect could not confirm retired or stopped, in the
 * page's order, each as [key or events, its app, its words, where its link goes (null for none)].
 */
function warnings(string $page): array
{
    preg_match_all('~<div[^>]*data-testid="paymenthood-(key-not-retired|events-not-stopped|key-and-events-left)-(live|sandbox)"[^>]*>(.*?)</div>~s',
        $page, $matches, PREG_SET_ORDER);
    $warnings = [];
    foreach ($matches as [, $kind, $app, $inner]) {
        $warnings[] = [
            ['key-not-retired' => 'key', 'events-not-stopped' => 'events', 'key-and-events-left' => 'left'][$kind],
            $app,
            html_entity_decode(strip_tags($inner), ENT_QUOTES, 'UTF-8'),
            preg_match('~href="([^"]*)"~', $inner, $link) === 1 ? html_entity_decode($link[1], ENT_QUOTES, 'UTF-8') : null,
        ];
    }
    return $warnings;
}

/** An hour and a second later: the warnings kept for the admin are past their time. */
function ageWarnings(): void
{
    $key = defined('PaymentHoodConnection::WARNINGS_SESSION_KEY') ? PaymentHoodConnection::WARNINGS_SESSION_KEY : '';
    if ($key === '' || !isset($_SESSION[$key]) || !is_array($_SESSION[$key])) {
        return;
    }
    foreach ($_SESSION[$key] as $i => $warning) {
        $_SESSION[$key][$i]['at'] = (int) ($warning['at'] ?? 0) - PaymentHoodConnection::WARNINGS_TTL_SECONDS - 1;
    }
}

/** The warning of a shop whose events a connect or a disconnect could not confirm stopped, in the words all PaymentHood plugins use. */
function eventsWarning(string $app): string
{
    return "PaymentHood could not confirm that the store's events of the $app app were stopped, so it may still send them; "
        . "stop them in the PaymentHood console, on its shop's page.";
}

/**
 * The sentence of a shop's key and events a disconnect (cleared) or a connect (replaced) left as they were, and why: its
 * events go to another site, a copy of the store or a store that took the shop, which pays with the same key; or whose
 * they are could not be told.
 */
function leftWords(string $app, string $reason, string $address = '', string $done = 'cleared'): string
{
    $why = [
        'another_address' => "PaymentHood sends the events of the $app app's shop to $address, so its key and events were left as they were",
        'subscription_not_read' => "PaymentHood could not be asked where it sends the events of the $app app's shop, so its key and events "
            . "were left as they were (see its shop's page)",
        'no_system_url' => "WHMCS has no System URL to tell this site's events address by, so the key and events of the $app app's shop "
            . "were left as they were (see its shop's page)",
        'no_app_id' => "This site does not hold the $app app's id, so its key and the events of its shop were left as they were (see its "
            . "shop's page)",
        'another_host' => "This site is reached at $address, though WHMCS's System URL names shop.example.com, so the key and events of "
            . "the $app app's shop were left as they were",
        'no_request_host' => "This site could not tell the host it was reached at, so the key and events of the $app app's shop were left "
            . "as they were (see its shop's page)",
    ][$reason];

    return "$why; only this site's connection was $done.";
}

/** The warning of a key a connect or a disconnect could not confirm retired, in the words all PaymentHood plugins use. */
function keyWarning(string $app): string
{
    return "PaymentHood could not confirm that the store's key of the $app app was retired; if it is still active, revoke it "
        . "in the PaymentHood console, on its shop's page.";
}

/** Starts a connect as the admin; gives the action's result and the pending connect it left in the session. */
function startConnect(int $adminId, ?string $host = 'shop.example.com'): array
{
    global $secrets;

    request('POST', [], ['token' => $GLOBALS['paymenthoodTestCsrfToken'], 'paymenthood_action' => 'connect'], $host);
    $result = paymenthoodconnect_start($adminId);
    $pending = PaymentHoodConnection::readPendingConnect();
    if (is_array($pending)) {
        $secrets[] = $pending['state'];
        $secrets[] = $pending['codeVerifier'];
    }

    return ['result' => $result, 'pending' => $pending];
}

/** The request PaymentHood's console sends the browser back with. */
function callbackRequest(string $state, array $more): void
{
    request('GET', array_merge([
        'module' => 'paymenthoodconnect',
        'paymenthood_action' => 'callback',
        'paymenthood_state' => $state,
    ], $more));
}

/** The addon's page, as the admin's browser gets it. */
function page(array $get = []): string
{
    request('GET', array_merge(['module' => 'paymenthoodconnect'], $get));
    ob_start();
    paymenthoodconnect_output([]);
    return (string) ob_get_clean();
}

$projectA = '5f0c1a2b-3c4d-4e5f-8a9b-0c1d2e3f4a5b';
$projectB = '9a8b7c6d-5e4f-4a3b-9c2d-1e0f9a8b7c6d';
$csrf = $GLOBALS['paymenthoodTestCsrfToken'];
$admin = 7;
$appInactiveSettings = array_flip(['AppInactiveDetected', 'AppInactiveAppId', 'AppInactiveMessage', 'AppInactiveAt']);
$connectionSettings = array_flip(PaymentHoodConnection::CONNECTION_SETTINGS);

// Everything that must never be seen in a log or on a page is collected here as the checks go.
$secrets = [];

ini_set('session.use_cookies', '0');
ini_set('session.cache_limiter', '');
session_save_path(sys_get_temp_dir());
session_start();
$_SESSION['adminid'] = $admin;
$_SERVER['SCRIPT_FILENAME'] = '/var/www/whmcs/admin/addonmodules.php';

Capsule::table('tblconfiguration')->insert(['setting' => 'SystemURL', 'value' => 'https://shop.example.com/whmcs/']);
Capsule::table('tblpaymentgateways')->insert(['gateway' => 'paymenthood', 'setting' => 'name', 'value' => 'PaymentHood']);
Capsule::table('tblpaymentgateways')->insert(['gateway' => 'paymenthood', 'setting' => 'type', 'value' => 'Invoices']);
Capsule::table('tblpaymentgateways')->insert(['gateway' => 'paymenthood', 'setting' => 'visible', 'value' => 'on']);
$freshGateway = Capsule::settings();

echo "-- the values of a connect\n";

// RFC 7636, appendix B.
expectSame('the code challenge is the SHA-256 of the verifier in base64url without padding',
    'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM',
    PaymentHoodConnection::codeChallenge('dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk'));

$one = PaymentHoodConnection::newPendingConnect($admin, 1000);
$two = PaymentHoodConnection::newPendingConnect($admin, 1000);
expectTrue('the state is 64 hex characters', preg_match('/\A[0-9a-f]{64}\z/', $one['state']) === 1);
expectTrue('the code verifier is 43 base64url characters', preg_match('/\A[A-Za-z0-9_-]{43}\z/', $one['codeVerifier']) === 1);
expectTrue('the code challenge is 43 base64url characters',
    preg_match('/\A[A-Za-z0-9_-]{43}\z/', PaymentHoodConnection::codeChallenge($one['codeVerifier'])) === 1);
expectTrue('two connects share no state and no verifier',
    $one['state'] !== $two['state'] && $one['codeVerifier'] !== $two['codeVerifier']);
expectSame('the pending connect names its admin and its time', [$admin, 1000], [$one['adminId'], $one['createdAt']]);

echo "-- the pending connect\n";

expectSame('a pending connect of this admin is ok', 'ok', PaymentHoodConnection::checkPendingConnect($one, $admin, 1000));
expectSame('15 minutes old is still ok', 'ok', PaymentHoodConnection::checkPendingConnect($one, $admin, 1900));
expectSame('15 minutes and a second is expired', 'expired', PaymentHoodConnection::checkPendingConnect($one, $admin, 1901));
expectSame('one from the future is expired', 'expired', PaymentHoodConnection::checkPendingConnect($one, $admin, 999));
expectSame('another admin\'s is not this admin\'s', 'other_admin', PaymentHoodConnection::checkPendingConnect($one, 8, 1000));
expectSame('no admin has none', 'other_admin', PaymentHoodConnection::checkPendingConnect($one, 0, 1000));
expectSame('nothing is missing', 'missing', PaymentHoodConnection::checkPendingConnect(null, $admin, 1000));
expectSame('a string is missing', 'missing', PaymentHoodConnection::checkPendingConnect('state', $admin, 1000));
expectSame('one without a verifier is missing', 'missing',
    PaymentHoodConnection::checkPendingConnect(['state' => $one['state'], 'adminId' => $admin, 'createdAt' => 1000], $admin, 1000));
expectSame('one with a state of another shape is missing', 'missing',
    PaymentHoodConnection::checkPendingConnect(array_merge($one, ['state' => 'abc']), $admin, 1000));

echo "-- what the callback takes\n";

expectTrue('a GUID is a project id', PaymentHoodConnection::isProjectId($projectA));
expectTrue('an upper-case GUID is a project id', PaymentHoodConnection::isProjectId(strtoupper($projectA)));
expectTrue('a GUID with a line break after it is not', !PaymentHoodConnection::isProjectId($projectA . "\n"));
expectTrue('a GUID with a path after it is not', !PaymentHoodConnection::isProjectId($projectA . '/../x'));
expectTrue('an empty project id is not', !PaymentHoodConnection::isProjectId(''));
expectTrue('an array is not a project id', !PaymentHoodConnection::isProjectId([$projectA]));
expectTrue('a token is a bearer token', PaymentHoodConnection::isBearerToken('eyJhbGciOi.J9-_~+/=.sig'));
expectTrue('an empty code is not', !PaymentHoodConnection::isBearerToken(''));
expectTrue('a code with a line break is not (it would add a header)', !PaymentHoodConnection::isBearerToken("abc\r\nX-Injected: 1"));
expectTrue('a code with a trailing line break is not', !PaymentHoodConnection::isBearerToken("abc\n"));
expectTrue('a code with a space is not', !PaymentHoodConnection::isBearerToken('abc def'));
expectTrue('an array is not a code', !PaymentHoodConnection::isBearerToken(['abc']));
expectTrue('an app id as PaymentHood makes them is taken',
    PaymentHoodConnection::isAppId($projectA) && PaymentHoodConnection::isAppId($projectA . '_sandbox'));
expectTrue('an app id that would change an address is not',
    !PaymentHoodConnection::isAppId('a/b') && !PaymentHoodConnection::isAppId('a?b') && !PaymentHoodConnection::isAppId(''));

echo "-- the return address\n";

$state = $one['state'];
$tail = '/addonmodules.php?module=paymenthoodconnect&paymenthood_action=callback&paymenthood_state=' . $state;
expectSame('it is the addon\'s page in the admin folder, with the state',
    'https://shop.example.com/whmcs/admin' . $tail,
    PaymentHoodConnection::buildReturnUrl('https://shop.example.com/whmcs/', 'admin', $state));
expectSame('a System URL in http becomes https (a proxy that ends TLS)',
    'https://shop.example.com/secure' . $tail,
    PaymentHoodConnection::buildReturnUrl('http://shop.example.com', 'secure', $state));
expectSame('the usual http port goes with http', 'https://shop.example.com/admin' . $tail,
    PaymentHoodConnection::buildReturnUrl('http://shop.example.com:80/', 'admin', $state));
expectSame('another port is kept', 'https://shop.example.com:8443/admin' . $tail,
    PaymentHoodConnection::buildReturnUrl('https://Shop.Example.com:8443/', 'admin', $state));
expectSame('localhost may stay http', 'http://localhost/whmcs/admin' . $tail,
    PaymentHoodConnection::buildReturnUrl('http://localhost/whmcs', 'admin', $state));
expectSame('127.0.0.1 may stay http, with its port', 'http://127.0.0.1:8080/admin' . $tail,
    PaymentHoodConnection::buildReturnUrl('http://127.0.0.1:8080/', 'admin', $state));
expectSame('no System URL gives no address', null, PaymentHoodConnection::buildReturnUrl(null, 'admin', $state));
expectSame('a System URL without a scheme gives no address', null,
    PaymentHoodConnection::buildReturnUrl('shop.example.com/whmcs', 'admin', $state));
expectSame('a System URL with a login in it gives no address', null,
    PaymentHoodConnection::buildReturnUrl('https://user:pass@shop.example.com/', 'admin', $state));
expectSame('an admin folder that is a path gives no address', null,
    PaymentHoodConnection::buildReturnUrl('https://shop.example.com/', '../admin', $state));
expectSame('a state of another shape gives no address', null,
    PaymentHoodConnection::buildReturnUrl('https://shop.example.com/', 'admin', 'abc&x=1'));

// What a visitor can set must never reach the address.
$_SERVER['HTTP_HOST'] = 'evil.example.net';
$_SERVER['HTTP_X_FORWARDED_HOST'] = 'evil.example.net';
$_SERVER['REQUEST_URI'] = '/evil/addonmodules.php?module=paymenthoodconnect&returnUrl=https://evil.example.net/';
expectSame('the admin folder is the folder of the admin page that runs, when WHMCS is not there to ask', 'admin',
    PaymentHoodConnection::adminFolderName());
eval('final class App { public static function get_admin_folder_name() { return "secureadmin"; } }');
expectSame('the admin folder is the one WHMCS is set to', 'secureadmin', PaymentHoodConnection::adminFolderName());

echo "-- PaymentHood's answer\n";

$answer = json_decode(connectionAnswer($projectA, ' My shop ', 'a'), true);
expectSame('a complete answer of shop keys is taken whole, with each key\'s shop', [
    'projectId' => $projectA,
    'projectName' => 'My shop',
    'live' => ['appId' => 'app-a', 'token' => 'ph_live_KEY.a', 'shopId' => shopId('live', 'a'), 'signingSecret' => 'whsec_live_a'],
    'sandbox' => ['appId' => 'app-a_sandbox', 'token' => 'ph_sandbox_KEY.a', 'shopId' => shopId('sandbox', 'a'), 'signingSecret' => 'whsec_sandbox_a'],
], PaymentHoodConnection::parseConnection($answer, $projectA));

expectSame('an answer of tokens of PaymentHood\'s earlier API is refused, as PaymentHood takes them no more', null,
    PaymentHoodConnection::parseConnection(json_decode(connectionAnswer($projectA, 'My shop', 'a', true), true), $projectA));

$pascal = ['ProjectId' => strtoupper($projectA), 'ProjectName' => 'P', 'Apps' => [
    ['AppId' => 'l', 'ApiKey' => 'ph_live_kl', 'IsSandbox' => false, 'ShopId' => strtoupper(shopId('live', 'a')),
        'WebhookSigningSecret' => 'whsec_l'],
    ['AppId' => 's', 'ApiKey' => 'ph_sandbox_ks', 'IsSandbox' => true, 'ShopId' => shopId('sandbox', 'a'),
        'WebhookSigningSecret' => 'whsec_s'],
]];
$parsedPascal = PaymentHoodConnection::parseConnection($pascal, $projectA);
expectTrue('field names are read whatever their case, and a shop\'s id is kept in lower case',
    $parsedPascal !== null && $parsedPascal['projectId'] === $projectA && $parsedPascal['live']['signingSecret'] === 'whsec_l'
    && $parsedPascal['live']['shopId'] === shopId('live', 'a'));

$broken = function (callable $change) use ($answer, $projectA) {
    $copy = $answer;
    $change($copy);
    return PaymentHoodConnection::parseConnection($copy, $projectA);
};
expectSame('an answer that is not an object is refused', null, PaymentHoodConnection::parseConnection('[]', $projectA));
expectSame('an answer of another project is refused', null, PaymentHoodConnection::parseConnection($answer, $projectB));
expectSame('an answer without the project id is refused', null, $broken(function (&$a) { unset($a['projectId']); }));
expectSame('an answer without apps is refused', null, $broken(function (&$a) { unset($a['apps']); }));
expectSame('an answer with only the live app is refused', null, $broken(function (&$a) { unset($a['apps'][1]); }));
expectSame('an answer with only the sandbox app is refused', null, $broken(function (&$a) { unset($a['apps'][0]); }));
expectSame('an answer with two live apps is refused', null, $broken(function (&$a) { $a['apps'][1]['isSandbox'] = false; }));
expectSame('an answer with a third app is refused', null, $broken(function (&$a) { $a['apps'][] = $a['apps'][0]; }));
expectSame('an app without an id is refused', null, $broken(function (&$a) { $a['apps'][0]['appId'] = ''; }));
expectSame('an app without a key is refused', null, $broken(function (&$a) { unset($a['apps'][1]['apiKey']); }));
expectSame('an app with an empty key is refused', null, $broken(function (&$a) { $a['apps'][1]['apiKey'] = ''; }));
expectSame('so is one that names its key as an earlier answer did (authorizationCode), not as apiKey', null,
    $broken(function (&$a) { $a['apps'][1]['authorizationCode'] = $a['apps'][1]['apiKey']; unset($a['apps'][1]['apiKey']); }));
expectSame('an app whose kind is not said is refused', null, $broken(function (&$a) { unset($a['apps'][0]['isSandbox']); }));
expectSame('an app whose kind is a word, not true or false, is refused', null,
    $broken(function (&$a) { $a['apps'][0]['isSandbox'] = 'false'; }));
expectSame('one app given as both the live and the sandbox one is refused', null,
    $broken(function (&$a) { $a['apps'][1]['appId'] = $a['apps'][0]['appId']; }));
expectSame('a key that would add a header is refused', null,
    $broken(function (&$a) { $a['apps'][0]['apiKey'] = "k\r\nX-Injected: 1"; }));
expectSame('a key without its shop is refused, as its events could not be subscribed', null,
    $broken(function (&$a) { unset($a['apps'][1]['shopId']); }));
expectSame('a key whose shop is not a GUID is refused', null, $broken(function (&$a) { $a['apps'][0]['shopId'] = 'shop/../x'; }));
expectSame('a key without its signing secret is refused, as no event of its shop could be checked', null,
    $broken(function (&$a) { $a['apps'][0]['webhookSigningSecret'] = ''; }));
expectSame('a sandbox key given for the live app is refused', null,
    $broken(function (&$a) { $a['apps'][0]['apiKey'] = 'ph_sandbox_KEY.a'; }));
expectSame('so is a live key for the sandbox app', null,
    $broken(function (&$a) { $a['apps'][1]['apiKey'] = 'ph_live_KEY.a'; }));
expectSame('and a key that is its prefix alone', null, $broken(function (&$a) { $a['apps'][1]['apiKey'] = 'ph_sandbox_'; }));
expectSame('a token of PaymentHood\'s earlier API beside a key is refused', null,
    $broken(function (&$a) { $a['apps'][1]['apiKey'] = 'KEY.sandbox.a'; }));

expectSame('401 is a code that ran out, or is no PaymentHood\'s', 'code_expired', PaymentHoodConnection::failureNotice(401, ''));
expectSame('403 is a code that was refused', 'code_refused', PaymentHoodConnection::failureNotice(403, ''));
expectSame('400 whose problem\'s code is projectClosed is a closed project', 'project_closed',
    PaymentHoodConnection::failureNotice(400, '{"type":"https://paymenthood.com/developer/#errors","status":400,"code":"projectClosed","detail":"closed"}'));
expectSame('another 400 is a failure, a code\'s name in its words among them', 'connect_failed',
    PaymentHoodConnection::failureNotice(400, '{"status":400,"code":"invalidRequest","detail":"projectClosed"}'));
expectSame('so is a code used already (409)', 'connect_failed',
    PaymentHoodConnection::failureNotice(409, '{"status":409,"code":"connectionCodeUsed"}'));
expectSame('no answer at all is a failure', 'connect_failed', PaymentHoodConnection::failureNotice(0, ''));

expectTrue('the webhook token is kept for the same project',
    PaymentHoodConnection::canKeepWebhookToken(strtoupper($projectA), 'tok', $projectA));
expectTrue('it is not kept for another project', !PaymentHoodConnection::canKeepWebhookToken($projectB, 'tok', $projectA));
expectTrue('there is none to keep when none is stored',
    !PaymentHoodConnection::canKeepWebhookToken($projectA, '', $projectA) && !PaymentHoodConnection::canKeepWebhookToken($projectA, null, $projectA));
expectTrue('there is none to keep when no project is stored', !PaymentHoodConnection::canKeepWebhookToken(null, 'tok', $projectA));

echo "-- what a log may hold\n";

$appJson = '{"appId":"app-a","isActive":true,"webhookSettings":{"paymentWebhookUrl":null,"webhookAuthorizationHeaderScheme":"Bearer",'
    . '"webhookAuthorizationHeaderParameter":"0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef","isSigningEnabled":true}}';
$redacted = PaymentHoodHandler::redactSecrets($appJson);
expectTrue('the webhook token is blanked in an app\'s settings',
    strpos($redacted, '0123456789abcdef') === false && strpos($redacted, '"webhookAuthorizationHeaderParameter":"[redacted]"') !== false);
expectTrue('the rest of the settings stays', strpos($redacted, '"appId":"app-a"') !== false && strpos($redacted, '"isSigningEnabled":true') !== false);
$cutInTheToken = strpos($appJson, '0123456789abcdef') + 20;
expectTrue('cutting the settings in the middle of the token would leave half of it', strpos(substr($appJson, 0, $cutInTheToken), '0123456789abcdef') !== false);
expectTrue('blanked first and cut afterwards, none of it is left',
    strpos(substr(PaymentHoodHandler::redactSecrets($appJson), 0, $cutInTheToken), '0123456789abcdef') === false);
$connectionJson = connectionAnswer($projectA, 'My shop', 'a') . ' {"CodeVerifier" : "v\"x", "webhookAuthorizationHeaderParameter":null}';
$redacted = PaymentHoodHandler::redactSecrets($connectionJson);
expectTrue('keys (apiKey), signing secrets and a verifier are blanked, whatever the case of the name',
    strpos($redacted, 'KEY.') === false && strpos($redacted, 'whsec_') === false && strpos($redacted, 'v\"x') === false
    && strpos($redacted, '"projectName":"My shop"') !== false);
$subscriptionJson = '{"url":"https://shop.example.com/x","authorizationHeaderScheme":"Bearer","authorizationHeaderParameter":"0123456789abcdef"}';
expectTrue('so is the token of an event subscription',
    strpos(PaymentHoodHandler::redactSecrets($subscriptionJson), '0123456789abcdef') === false);
expectTrue('and the console\'s code a connect trades',
    strpos(PaymentHoodHandler::redactSecrets('{"authorizationCode":"CODE.0123456789abcdef","apiVersion":3}'), '0123456789abcdef') === false);

echo "-- the page, not connected\n";

$notConnectedPage = page();
expectTrue('it says that nothing is connected', strpos($notConnectedPage, 'data-testid="paymenthood-not-connected"') !== false);
expectTrue('it has the connect button and WHMCS\'s token',
    strpos($notConnectedPage, 'data-testid="paymenthood-connect">Connect PaymentHood</button>') !== false
    && strpos($notConnectedPage, 'name="token" value="' . $csrf . '"') !== false);
expectTrue('it has no disconnect button', strpos($notConnectedPage, 'paymenthood-disconnect') === false);
expectSame('showing it starts no connect', null, PaymentHoodConnection::readPendingConnect());
expectSame('showing it changes nothing in the database', $freshGateway, Capsule::settings());

unset($_SESSION['adminid']);
$noAdminPage = page();
expectTrue('nobody signed in gets no form', strpos($noAdminPage, '<form') === false && strpos($noAdminPage, 'administrator') !== false);
expectSame('nobody signed in has no admin id', 0, PaymentHoodConnection::currentAdminId());
$_SESSION['adminid'] = $admin;

echo "-- the start action\n";

request('POST', [], ['paymenthood_action' => 'connect']);
expectSame('without WHMCS\'s token it is refused', ['notice' => 'invalid_token'], paymenthoodconnect_start($admin));
request('POST', [], ['paymenthood_action' => 'connect', 'token' => str_repeat('0', 40)]);
expectSame('with a wrong token it is refused', ['notice' => 'invalid_token'], paymenthoodconnect_start($admin));
request('GET', ['paymenthood_action' => 'connect', 'token' => $csrf]);
expectSame('the token in the address instead of the form is refused', ['notice' => 'invalid_token'], paymenthoodconnect_start($admin));
expectSame('a refused start makes no pending connect', null, PaymentHoodConnection::readPendingConnect());
expectSame('a wrong token never got as far as WHMCS\'s own check', [], $GLOBALS['paymenthoodTestCheckTokenCalls']);

Capsule::table('tblpaymentgateways')->where('setting', 'type')->delete();
$started = startConnect($admin);
expectSame('it is refused while the gateway is not activated in WHMCS', ['notice' => 'gateway_inactive'], $started['result']);
expectSame('and makes no pending connect', null, $started['pending']);
Capsule::table('tblpaymentgateways')->insert(['gateway' => 'paymenthood', 'setting' => 'type', 'value' => 'Invoices']);

Capsule::table('tblconfiguration')->where('setting', 'SystemURL')->update(['value' => 'not a web address']);
$started = startConnect($admin);
expectSame('it is refused without a usable System URL', ['notice' => 'system_url'], $started['result']);
expectSame('and makes no pending connect', null, $started['pending']);
Capsule::table('tblconfiguration')->where('setting', 'SystemURL')->update(['value' => 'http://shop.example.com/whmcs/']);

$started = startConnect($admin);
$pending = $started['pending'];
expectTrue('WHMCS\'s own check was given the token', end($GLOBALS['paymenthoodTestCheckTokenCalls']) === ['WHMCS.admin.default', $csrf]);
expectSame('it keeps the pending connect of this admin in the session', 'ok',
    PaymentHoodConnection::checkPendingConnect($pending, $admin, time()));
$redirect = (string) ($started['result']['redirect'] ?? '');
parse_str((string) parse_url($redirect, PHP_URL_QUERY), $consoleQuery);
expectTrue('it sends the browser to the console\'s connect page',
    strpos($redirect, 'https://console.paymenthood.com/connect?returnUrl=') === 0);
expectSame('with the challenge of the verifier it keeps', PaymentHoodConnection::codeChallenge($pending['codeVerifier']),
    $consoleQuery['codeChallenge'] ?? null);
expectSame('and the return address: the System URL (in https), WHMCS\'s admin folder, this page, the state',
    'https://shop.example.com/whmcs/secureadmin/addonmodules.php?module=paymenthoodconnect&paymenthood_action=callback&paymenthood_state='
    . $pending['state'], $consoleQuery['returnUrl'] ?? null);
expectTrue('the verifier is not in the address', strpos($redirect, $pending['codeVerifier']) === false);
expectTrue('nothing a visitor can set made it into the address', strpos($redirect, 'evil') === false);
expectSame('nothing but these three parameters is sent, the third the connect\'s protocol, 3: no projectId, no grantAuthorization',
    [['returnUrl', 'codeChallenge', 'apiVersion'], '3'], [array_keys($consoleQuery), $consoleQuery['apiVersion'] ?? null]);

// The System URL in https from here on, as a store's is: the events are posted to it.
Capsule::table('tblconfiguration')->where('setting', 'SystemURL')->update(['value' => 'https://shop.example.com/whmcs/']);
$eventsUrl = 'https://shop.example.com/whmcs/modules/gateways/callback/paymenthood.php';

$replaced = $pending;
$pending = startConnect($admin)['pending'];
expectTrue('a new start replaces the pending connect', $pending['state'] !== $replaced['state']);

echo "-- the callback: what is refused\n";

$paymentHood = new FakePaymentHood();
$code = 'CODE.' . bin2hex(random_bytes(8));
$secrets[] = $code;

callbackRequest($replaced['state'], ['projectId' => $projectA, 'authorizationCode' => $code]);
expectSame('the state of a connect that was replaced is refused', ['notice' => 'state_mismatch'],
    paymenthoodconnect_callback($admin, $paymentHood));
expectTrue('and the pending connect stays for its own answer', PaymentHoodConnection::readPendingConnect() === $pending);

callbackRequest('', ['projectId' => $projectA, 'authorizationCode' => $code]);
expectSame('no state is refused', ['notice' => 'state_mismatch'], paymenthoodconnect_callback($admin, $paymentHood));

callbackRequest($pending['state'], ['projectId' => $projectA, 'authorizationCode' => $code]);
expectSame('another admin cannot complete this admin\'s connect', ['notice' => 'no_pending'],
    paymenthoodconnect_callback(8, $paymentHood));

callbackRequest($pending['state'], ['error' => 'access_denied']);
expectSame('a cancel on the console is said as one', ['notice' => 'cancelled'], paymenthoodconnect_callback($admin, $paymentHood));
expectSame('and uses the pending connect up', null, PaymentHoodConnection::readPendingConnect());

callbackRequest($pending['state'], ['projectId' => $projectA, 'authorizationCode' => $code]);
expectSame('with nothing pending, a callback is refused', ['notice' => 'no_pending'], paymenthoodconnect_callback($admin, $paymentHood));

$pending = startConnect($admin)['pending'];
callbackRequest($pending['state'], ['projectId' => 'not-a-guid', 'authorizationCode' => $code]);
expectSame('a project id that is not a GUID is refused', ['notice' => 'bad_callback'], paymenthoodconnect_callback($admin, $paymentHood));
expectSame('and uses the pending connect up', null, PaymentHoodConnection::readPendingConnect());

$pending = startConnect($admin)['pending'];
callbackRequest($pending['state'], ['projectId' => $projectA, 'authorizationCode' => ['a']]);
expectSame('a code that is not one value is refused', ['notice' => 'bad_callback'], paymenthoodconnect_callback($admin, $paymentHood));

$pending = startConnect($admin)['pending'];
$_SESSION[PaymentHoodConnection::PENDING_SESSION_KEY]['createdAt'] = time() - 901;
callbackRequest($pending['state'], ['projectId' => $projectA, 'authorizationCode' => $code]);
expectSame('a connect older than 15 minutes is refused', ['notice' => 'pending_expired'], paymenthoodconnect_callback($admin, $paymentHood));
expectSame('and is removed', null, PaymentHoodConnection::readPendingConnect());

expectSame('none of these called PaymentHood', [], $paymentHood->requests);
expectSame('and none of them stored anything', $freshGateway, Capsule::settings());

$pending = startConnect($admin)['pending'];
$paymentHood->connectReply = ['httpCode' => 403, 'body' => '{"status":403,"code":"forbidden"}', 'error' => ''];
callbackRequest($pending['state'], ['projectId' => $projectA, 'authorizationCode' => $code]);
expectSame('a code PaymentHood refuses connects nothing', ['notice' => 'code_refused'], paymenthoodconnect_callback($admin, $paymentHood));
expectSame('and stores nothing', $freshGateway, Capsule::settings());
expectSame('the same callback a second time finds nothing pending', ['notice' => 'no_pending'],
    paymenthoodconnect_callback($admin, $paymentHood));
expectSame('so PaymentHood was called once', 1, $paymentHood->count('/connections'));

echo "-- the callback: a first connect\n";

$paymentHood = new FakePaymentHood();
$pending = startConnect($admin)['pending'];
$paymentHood->connectReply = ['httpCode' => 200, 'body' => connectionAnswer($projectA, 'My shop', 'a'), 'error' => ''];
array_push($secrets, 'ph_live_KEY.a', 'ph_sandbox_KEY.a', 'whsec_live_a', 'whsec_sandbox_a');
callbackRequest($pending['state'], ['projectId' => $projectA, 'authorizationCode' => $code]);
$_SESSION['somethingOfWhmcs'] = 'kept';
expectSame('a complete answer connects', ['notice' => 'connected'], paymenthoodconnect_callback($admin, $paymentHood));

$call = $paymentHood->to('/connections');
expectSame('the call is POST /v1/projects/{projectId}/connections on the merchant API',
    ['POST', 'https://merchant-api.paymenthood.com/v1/projects/' . $projectA . '/connections'], [$call['method'], $call['url']]);
expectSame('with no key: the code is its own proof', ['Content-Type: application/json', 'Accept: application/json'], $call['headers']);
expectSame('and the console\'s code, the verifier and the connect\'s protocol as its body',
    ['authorizationCode' => $code, 'codeVerifier' => $pending['codeVerifier'], 'apiVersion' => 3], json_decode($call['body'], true));
expectSame('the pending connect was gone before PaymentHood was called, from the stored session too',
    [['inMemory' => null, 'sessionFileRead' => true, 'inSessionFile' => false]], $paymentHood->pendingDuringConnect);
expectSame('the rest of the session lived through that', [$admin, 'kept'], [$_SESSION['adminid'] ?? null, $_SESSION['somethingOfWhmcs'] ?? null]);

$webhookTokenA = (string) Capsule::setting('webhookToken');
$secrets[] = $webhookTokenA;
expectSame('the project, both apps, both keys, both shops, both signing secrets and the webhook token are stored together', sorted($freshGateway + [
    'IsSandboxActivated' => 'on',
    'LiveAppId' => 'app-a',
    'LiveAppToken' => 'ph_live_KEY.a',
    'LiveShopId' => shopId('live', 'a'),
    'LiveWebhookSigningSecret' => 'whsec_live_a',
    'SandboxAppId' => 'app-a_sandbox',
    'SandboxAppToken' => 'ph_sandbox_KEY.a',
    'SandboxShopId' => shopId('sandbox', 'a'),
    'SandboxWebhookSigningSecret' => 'whsec_sandbox_a',
    'activated' => '1',
    'projectId' => $projectA,
    'projectName' => 'My shop',
    'webhookToken' => $webhookTokenA,
]), array_diff_key(Capsule::settings(), $appInactiveSettings));
expectTrue('a shop connected for the first time starts in sandbox mode, as it always did', PaymentHoodHandler::isSandboxModeEnabled());
expectTrue('the webhook token is 64 hex characters', preg_match('/\A[0-9a-f]{64}\z/', $webhookTokenA) === 1);

$toLive = $paymentHood->to('/apps/app-a/event-subscription');
$toSandbox = $paymentHood->to('/apps/app-a_sandbox/event-subscription');
expectSame('each shop is subscribed to its events with its app\'s key, the callback\'s address and the webhook token: the live app\'s',
    ['PUT', 'https://merchant-api.paymenthood.com/v1/apps/app-a/event-subscription',
        'Authorization: Bearer ph_live_KEY.a',
        ['url' => $eventsUrl, 'authorizationHeaderScheme' => 'Bearer', 'authorizationHeaderParameter' => $webhookTokenA]],
    [$toLive['method'] ?? null, $toLive['url'] ?? null, $toLive['headers'][0] ?? null, json_decode($toLive['body'] ?? '', true)]);
expectSame('and the sandbox app\'s',
    ['PUT', 'Authorization: Bearer ph_sandbox_KEY.a',
        ['url' => $eventsUrl, 'authorizationHeaderScheme' => 'Bearer', 'authorizationHeaderParameter' => $webhookTokenA]],
    [$toSandbox['method'] ?? null, $toSandbox['headers'][0] ?? null, json_decode($toSandbox['body'] ?? '', true)]);
expectSame('three calls in all: the connect and the two shops, no PATCH of an app', [3, 0],
    [count($paymentHood->requests), count(array_filter($paymentHood->requests, function ($made) { return $made['method'] === 'PATCH'; }))]);
expectSame('the invoice custom fields are there', 3, count(Capsule::$tables['tblcustomfields'] ?? []));

$credentials = PaymentHoodHandler::getGatewayCredentials();
expectSame('the gateway now pays with the sandbox app of that project, by its shop key',
    ['app-a_sandbox', 'ph_sandbox_KEY.a', $webhookTokenA, true, true],
    [$credentials['appId'], $credentials['token'], $credentials['webhookToken'], $credentials['useSandbox'], PaymentHoodMerchantApi::isKey($credentials['token'])]);
expectSame('and checks each app\'s events with its signing secret', ['whsec_live_a', 'whsec_sandbox_a'],
    array_column(PaymentHoodMerchantApi::connection()['apps'], 'signingSecret'));

echo "-- the gateway module, as a public page loads it\n";

// What the old flow answered to: any page that loads the gateway module, with these in its address.
$connectedToA = Capsule::settings();
request('GET', ['invoiceid' => '1', 'projectId' => $projectB, 'authorizationCode' => $code, 'paymenthood_state' => str_repeat('a', 64)]);
$sessionBefore = $_SESSION;
require __DIR__ . '/../modules/gateways/paymenthood.php';
expectSame('loading it changes nothing that is stored', $connectedToA, Capsule::settings());
expectSame('and touches no session', $sessionBefore, $_SESSION);
expectTrue('the old handler is gone', !function_exists('paymenthood_handleActivationReturn') && !function_exists('paymenthood_saveCredentials')
    && !function_exists('paymenthood_syncWebhookToken') && !function_exists('paymenthood_saveGatewaySetting')
    && !function_exists('paymenthood_getActivationLink') && !method_exists('PaymentHoodHandler', 'paymenthood_grantAuthorizationUrl'));

echo "-- the pages, connected\n";

$connectedPage = page(['paymenthood_notice' => 'connected']);
expectTrue('the addon\'s page names the project', strpos($connectedPage, 'Connected to project') !== false
    && strpos($connectedPage, '<span data-testid="paymenthood-project-name">My shop</span>') !== false);
expectTrue('it shows the project id and both app ids as text',
    strpos($connectedPage, '<code data-testid="paymenthood-project-id">' . $projectA . '</code>') !== false
    && strpos($connectedPage, '<code data-testid="paymenthood-live-app-id">app-a</code>') !== false
    && strpos($connectedPage, '<code data-testid="paymenthood-sandbox-app-id">app-a_sandbox</code>') !== false);
expectTrue('it says which mode is in use', strpos($connectedPage, 'Sandbox (test payments)') !== false);
expectTrue('it offers to connect to another project and to disconnect',
    strpos($connectedPage, 'Connect to another project</button>') !== false && strpos($connectedPage, 'data-testid="paymenthood-disconnect"') !== false);
expectTrue('it says that the connect went through', strpos($connectedPage, 'data-testid="paymenthood-notice"') !== false);
expectTrue('it keeps the console links, to the apps\' gateways', strpos($connectedPage, 'https://console.paymenthood.com/apps/app-a/gateways') !== false
    && strpos($connectedPage, 'https://console.paymenthood.com/apps/app-a_sandbox/gateways') !== false);

// Not paymenthood_config(): with a connection stored it asks PaymentHood whether the app is active.
$settingsPage = paymenthood_getConnectionStatus();
expectTrue('the gateway\'s settings page names the project and its ids too',
    strpos($settingsPage, 'My shop') !== false && strpos($settingsPage, $projectA) !== false
    && strpos($settingsPage, 'app-a_sandbox') !== false && strpos($settingsPage, 'href="addonmodules.php?module=paymenthoodconnect"') !== false);
expectTrue('and has no form, no token and no state of its own',
    strpos($settingsPage, '<form') === false && strpos($settingsPage, $csrf) === false && strpos($settingsPage, 'paymenthood_state') === false);
expectSame('showing either starts no connect', null, PaymentHoodConnection::readPendingConnect());

echo "-- an answer that is not complete\n";

$paymentHood = new FakePaymentHood();
$pending = startConnect($admin)['pending'];
$incomplete = json_decode(connectionAnswer($projectB, 'Other shop', 'b'), true);
unset($incomplete['apps'][0]);
$paymentHood->connectReply = ['httpCode' => 200, 'body' => json_encode($incomplete), 'error' => ''];
array_push($secrets, 'ph_live_KEY.b', 'ph_sandbox_KEY.b', 'whsec_live_b', 'whsec_sandbox_b');
callbackRequest($pending['state'], ['projectId' => $projectB, 'authorizationCode' => $code]);
expectSame('an answer of another project that lacks its live app connects nothing', ['notice' => 'incomplete_answer'],
    paymenthoodconnect_callback($admin, $paymentHood));
expectSame('and the project that was connected stays as it was, whole', $connectedToA, Capsule::settings());
expectSame('and no app is told anything', 0, $paymentHood->count('/apps/'));
expectSame('and the connected project\'s keys are not retired', 0, $paymentHood->countEnding('/key'));

$pending = startConnect($admin)['pending'];
$paymentHood->connectReply = ['httpCode' => 200, 'body' => connectionAnswer($projectB, 'Other shop', 'b'), 'error' => ''];
Capsule::$failOnSetting = 'SandboxAppToken';
callbackRequest($pending['state'], ['projectId' => $projectB, 'authorizationCode' => $code]);
expectSame('a database that fails halfway stores nothing', ['notice' => 'store_failed'], paymenthoodconnect_callback($admin, $paymentHood));
expectSame('and the project that was connected stays as it was, whole', $connectedToA, Capsule::settings());
expectSame('and no app is told anything', 0, $paymentHood->count('/apps/'));
expectSame('and the keys of the project that stays connected are not retired: it goes on taking payments with them', 0,
    $paymentHood->countEnding('/key'));
Capsule::$failOnSetting = null;

$paymentHood = new FakePaymentHood();
$pending = startConnect($admin)['pending'];
$paymentHood->connectReply = ['httpCode' => 403, 'body' => '{"status":403,"code":"forbidden"}', 'error' => ''];
callbackRequest($pending['state'], ['projectId' => $projectB, 'authorizationCode' => $code]);
expectSame('a connect whose exchange is refused ends no shop\'s events and retires no key: the project connected stays as it was',
    [['notice' => 'code_refused'], [['POST', '']], $connectedToA],
    [paymenthoodconnect_callback($admin, $paymentHood), $paymentHood->methodsAndKeys(), Capsule::settings()]);

echo "-- a connect to another project\n";

// The shop went live since its first connect.
Capsule::table('tblpaymentgateways')->where('setting', 'IsSandboxActivated')->update(['value' => '']);
$paymentHood = new FakePaymentHood();
$paymentHood->appReplies['app-b'] = ['httpCode' => 500, 'error' => '',
    'body' => '{"status":500,"code":"internalError","url":"x","authorizationHeaderParameter":"' . $webhookTokenA . '"}'];
$pending = startConnect($admin)['pending'];
$paymentHood->connectReply = ['httpCode' => 200, 'body' => connectionAnswer($projectB, 'Other shop', 'b'), 'error' => ''];
callbackRequest($pending['state'], ['projectId' => $projectB, 'authorizationCode' => $code]);
$logFrom = count($GLOBALS['paymenthoodTestLog']);
expectSame('it connects, and says which app\'s shop could not be subscribed to its events', ['notice' => 'connected_events_failed_live'],
    paymenthoodconnect_callback($admin, $paymentHood));

$api = 'https://merchant-api.paymenthood.com/v1';
expectSame('the first project\'s shops\' events are read and ended and its keys retired, each with its own old key, once the second project is stored and before its shops are subscribed', [
    ['POST', "$api/projects/$projectB/connections", '', 'ph_live_KEY.a'],
    ['GET', "$api/apps/app-a/event-subscription", 'ph_live_KEY.a', 'ph_live_KEY.b'],
    ['PUT', "$api/apps/app-a/event-subscription", 'ph_live_KEY.a', 'ph_live_KEY.b'],
    ['DELETE', "$api/apps/app-a/key", 'ph_live_KEY.a', 'ph_live_KEY.b'],
    ['GET', "$api/apps/app-a_sandbox/event-subscription", 'ph_sandbox_KEY.a', 'ph_live_KEY.b'],
    ['PUT', "$api/apps/app-a_sandbox/event-subscription", 'ph_sandbox_KEY.a', 'ph_live_KEY.b'],
    ['DELETE', "$api/apps/app-a_sandbox/key", 'ph_sandbox_KEY.a', 'ph_live_KEY.b'],
    ['PUT', "$api/apps/app-b/event-subscription", 'ph_live_KEY.b', 'ph_live_KEY.b'],
    ['PUT', "$api/apps/app-b_sandbox/event-subscription", 'ph_sandbox_KEY.b', 'ph_live_KEY.b'],
], $paymentHood->calls());
expectSame('the old subscriptions\' reads give up after 5 seconds and the old keys\' other calls after 10; the exchange and the subscriptions keep their 30',
    [30, 5, 10, 10, 5, 10, 10, 30, 30], $paymentHood->timeouts());
expectSame('each old shop\'s events are ended with no address', ['{"url":null}', '{"url":null}'],
    array_values(array_map(function ($made) { return $made['body']; },
        array_filter($paymentHood->requests, function ($made) {
            return $made['method'] === 'PUT' && strpos($made['url'], '/apps/app-a') !== false;
        }))));
expectSame('the module log has a line for each old app, with its app id and shop: its shop\'s events ended, its key retired', [
    [['adminId' => $admin, 'app' => 'live', 'appId' => 'app-a', 'shopId' => shopId('live', 'a'), 'result' => 'ended', 'httpCode' => 200],
        ['adminId' => $admin, 'app' => 'sandbox', 'appId' => 'app-a_sandbox', 'shopId' => shopId('sandbox', 'a'), 'result' => 'ended', 'httpCode' => 200]],
    [['adminId' => $admin, 'app' => 'live', 'appId' => 'app-a', 'shopId' => shopId('live', 'a'), 'result' => 'retired', 'httpCode' => 204],
        ['adminId' => $admin, 'app' => 'sandbox', 'appId' => 'app-a_sandbox', 'shopId' => shopId('sandbox', 'a'), 'result' => 'retired', 'httpCode' => 204]],
], [logLines('connect_event_subscription_end', $logFrom), logLines('connect_key_retirement', $logFrom)]);

$webhookTokenB = (string) Capsule::setting('webhookToken');
$secrets[] = $webhookTokenB;
expectTrue('the new project gets a webhook token of its own', $webhookTokenB !== $webhookTokenA && preg_match('/\A[0-9a-f]{64}\z/', $webhookTokenB) === 1);
$sentOldToken = false;
foreach ($paymentHood->requests as $made) {
    $sentOldToken = $sentOldToken || strpos($made['body'], $webhookTokenA) !== false;
}
expectTrue('the first project\'s webhook token is sent to no app of the second', !$sentOldToken && $paymentHood->count('/apps/app-b') === 2);
expectSame('nothing of the first project is left beside the second', sorted([
    'LiveAppId' => 'app-b',
    'LiveAppToken' => 'ph_live_KEY.b',
    'LiveShopId' => shopId('live', 'b'),
    'LiveWebhookSigningSecret' => 'whsec_live_b',
    'SandboxAppId' => 'app-b_sandbox',
    'SandboxAppToken' => 'ph_sandbox_KEY.b',
    'SandboxShopId' => shopId('sandbox', 'b'),
    'SandboxWebhookSigningSecret' => 'whsec_sandbox_b',
    'projectId' => $projectB,
    'projectName' => 'Other shop',
    'webhookToken' => $webhookTokenB,
]), array_intersect_key(Capsule::settings(), $connectionSettings));
expectSame('a shop that was live stays live', ['', false], [Capsule::setting('IsSandboxActivated'), PaymentHoodHandler::isSandboxModeEnabled()]);
expectSame('and pays with the live app of the new project', 'app-b', PaymentHoodHandler::getGatewayCredentials()['appId']);

echo "-- a connect to the same project again\n";

$paymentHood = new FakePaymentHood();
$pending = startConnect($admin)['pending'];
$sameProject = json_decode(connectionAnswer(strtoupper($projectB), 'Other shop', 'b'), true);
$sameProject['apps'][0]['webhookSigningSecret'] = 'whsec_live_b_rotated';
$secrets[] = 'whsec_live_b_rotated';
$paymentHood->connectReply = ['httpCode' => 200, 'body' => json_encode($sameProject), 'error' => ''];
callbackRequest($pending['state'], ['projectId' => $projectB, 'authorizationCode' => $code]);
expectSame('it connects', ['notice' => 'connected'], paymenthoodconnect_callback($admin, $paymentHood));
expectSame('the webhook token its apps already know is kept', $webhookTokenB, Capsule::setting('webhookToken'));
expectSame('a rotated signing secret is fetched', 'whsec_live_b_rotated', Capsule::setting('LiveWebhookSigningSecret'));
expectSame('the mode stays', '', Capsule::setting('IsSandboxActivated'));

echo "-- a connect to the same shops again, with new keys\n";

$paymentHood = new FakePaymentHood();
$pending = startConnect($admin)['pending'];
$newKeys = json_decode(connectionAnswer($projectB, 'Other shop', 'b'), true);
$newKeys['apps'][0]['apiKey'] = 'ph_live_KEY.b2';
$newKeys['apps'][1]['apiKey'] = 'ph_sandbox_KEY.b2';
array_push($secrets, 'ph_live_KEY.b2', 'ph_sandbox_KEY.b2');
$paymentHood->connectReply = ['httpCode' => 200, 'body' => json_encode($newKeys), 'error' => ''];
callbackRequest($pending['state'], ['projectId' => $projectB, 'authorizationCode' => $code]);
// What the checkout kept of the apps' ways to pay, read with the keys this connect replaces.
Capsule::table('tblpaymentgateways')->insert(['gateway' => 'paymenthood', 'setting' => PaymentHoodHandler::CHECKOUT_OFFER_SETTING,
    'value' => json_encode(['app-b|USD' => ['offer' => 'notOffered', 'reason' => '', 'at' => time()]])]);
$logFrom = count($GLOBALS['paymenthoodTestLog']);
expectSame('it connects', ['notice' => 'connected'], paymenthoodconnect_callback($admin, $paymentHood));
expectSame('and the answers the checkout kept of the apps\' ways to pay go with the keys that read them: the new keys read them anew',
    null, Capsule::setting(PaymentHoodHandler::CHECKOUT_OFFER_SETTING));
expectSame('each old subscription is read with its old key, before the new one is set; posting to this site, its old key is retired, '
    . 'and the same shops\' events are not ended: their subscriptions are set again, with the new keys', [
    ['POST', ''], ['GET', 'ph_live_KEY.b'], ['DELETE', 'ph_live_KEY.b'], ['GET', 'ph_sandbox_KEY.b'], ['DELETE', 'ph_sandbox_KEY.b'],
    ['PUT', 'ph_live_KEY.b2'], ['PUT', 'ph_sandbox_KEY.b2'],
], $paymentHood->methodsAndKeys());
expectSame('the module log says why no shop\'s events were ended', [['not_sent', 'same_shop'], ['not_sent', 'same_shop']],
    array_map(function ($line) { return [$line['result'], $line['reason'] ?? null]; }, logLines('connect_event_subscription_end', $logFrom)));
expectSame('and the new keys are stored', ['ph_live_KEY.b2', 'ph_sandbox_KEY.b2'],
    [Capsule::setting('LiveAppToken'), Capsule::setting('SandboxAppToken')]);

$paymentHood = new FakePaymentHood();
$pending = startConnect($admin)['pending'];
$paymentHood->connectReply = ['httpCode' => 200, 'body' => json_encode($newKeys), 'error' => ''];
callbackRequest($pending['state'], ['projectId' => $projectB, 'authorizationCode' => $code]);
$logFrom = count($GLOBALS['paymenthoodTestLog']);
expectSame('a connect answered with the keys the store holds retires none of them', [['notice' => 'connected'], 0, ['key_kept', 'key_kept']],
    [paymenthoodconnect_callback($admin, $paymentHood), $paymentHood->countEnding('/key'),
        array_map(function ($line) { return $line['reason'] ?? null; }, logLines('connect_key_retirement', $logFrom))]);

echo "-- a subscription refused at the connect\n";

$inactive = ['httpCode' => 400, 'error' => '', 'body' => '{"status":400,"code":"appInactive","detail":"The app is not active."}'];
$paymentHood = new FakePaymentHood();
$paymentHood->appReplies['app-b_sandbox'] = $inactive;
$pending = startConnect($admin)['pending'];
$paymentHood->connectReply = ['httpCode' => 200, 'body' => connectionAnswer($projectB, 'Other shop', 'b'), 'error' => ''];
callbackRequest($pending['state'], ['projectId' => $projectB, 'authorizationCode' => $code]);
expectSame('the sandbox app\'s shop not subscribed is a failed step, named by its app', ['notice' => 'connected_events_failed_sandbox'],
    paymenthoodconnect_callback($admin, $paymentHood));
expectSame('and its refusal as inactive marks nothing: the store is live, its app is the live one', false,
    PaymentHoodHandler::getAppInactiveState()['isInactive']);

$paymentHood = new FakePaymentHood();
$paymentHood->appReplies['app-b'] = $inactive;
$pending = startConnect($admin)['pending'];
$paymentHood->connectReply = ['httpCode' => 200, 'body' => connectionAnswer($projectB, 'Other shop', 'b'), 'error' => ''];
callbackRequest($pending['state'], ['projectId' => $projectB, 'authorizationCode' => $code]);
expectSame('the live app\'s too', ['notice' => 'connected_events_failed_live'], paymenthoodconnect_callback($admin, $paymentHood));
expectSame('and the app in use refused as inactive is marked so, as any call\'s refusal marks it', true,
    PaymentHoodHandler::getAppInactiveState()['isInactive']);
$failedPage = page(['paymenthood_notice' => 'connected_events_failed_live']);
expectTrue('the page shows it as a failed step, naming the app and where PaymentHood\'s answer is',
    strpos($failedPage, 'alert-danger') !== false && strpos($failedPage, 'One step of the connect failed') !== false
    && strpos($failedPage, 'payment events of the live app:') !== false && strpos($failedPage, 'gateway_event_subscription_completed') !== false);
PaymentHoodHandler::clearAppInactiveState();

echo "-- disconnect\n";

$connectedToB = Capsule::settings();
$paymentHood = new FakePaymentHood();
request('POST', [], ['paymenthood_action' => 'disconnect']);
expectSame('without WHMCS\'s token it is refused', ['notice' => 'invalid_token'], paymenthoodconnect_disconnect($admin, $paymentHood));
expectSame('and removes nothing', $connectedToB, Capsule::settings());
expectSame('and retires no key at PaymentHood', [], $paymentHood->requests);

startConnect($admin);
$logFrom = count($GLOBALS['paymenthoodTestLog']);
request('POST', [], ['paymenthood_action' => 'disconnect', 'token' => $csrf]);
expectSame('with it, the shop is disconnected', ['notice' => 'disconnected'], paymenthoodconnect_disconnect($admin, $paymentHood));
$madeAs = function (string $method) use ($paymentHood): array {
    $made = array_filter($paymentHood->requests, function ($made) use ($method) { return $made['method'] === $method; });
    return array_values(array_map(function ($made) { return [$made['method'], $made['url'], $made['headers'], $made['body']]; }, $made));
};
$endCall = function (string $appId, string $key): array {
    return ['PUT', "https://merchant-api.paymenthood.com/v1/apps/$appId/event-subscription",
        ['Authorization: Bearer ' . $key, 'Content-Type: application/json', 'Accept: application/json'], '{"url":null}'];
};
$retireCall = function (string $appId, string $key): array {
    return ['DELETE', "https://merchant-api.paymenthood.com/v1/apps/$appId/key", ['Authorization: Bearer ' . $key, 'Accept: application/json'], ''];
};
$readCall = function (string $appId, string $key): array {
    return ['GET', "https://merchant-api.paymenthood.com/v1/apps/$appId/event-subscription",
        ['Authorization: Bearer ' . $key, 'Accept: application/json'], ''];
};
expectSame('each shop\'s event subscription is read first with its app\'s key: GET /v1/apps/{appId}/event-subscription, no body',
    [$readCall('app-b', 'ph_live_KEY.b'), $readCall('app-b_sandbox', 'ph_sandbox_KEY.b')], $madeAs('GET'));
expectSame('and, posting to this installation, ended with that key, the key\'s own shop: PUT /v1/apps/{appId}/event-subscription with {"url":null}',
    [$endCall('app-b', 'ph_live_KEY.b'), $endCall('app-b_sandbox', 'ph_sandbox_KEY.b')], $madeAs('PUT'));
expectSame('each app\'s key retires itself at PaymentHood: DELETE /v1/apps/{appId}/key with that key as its Bearer token and no body',
    [$retireCall('app-b', 'ph_live_KEY.b'), $retireCall('app-b_sandbox', 'ph_sandbox_KEY.b')], $madeAs('DELETE'));
expectSame('an app\'s subscription is read and ended before its key is retired, the live app first, and nothing else is asked', [
    ['GET', 'ph_live_KEY.b'], ['PUT', 'ph_live_KEY.b'], ['DELETE', 'ph_live_KEY.b'],
    ['GET', 'ph_sandbox_KEY.b'], ['PUT', 'ph_sandbox_KEY.b'], ['DELETE', 'ph_sandbox_KEY.b'],
], $paymentHood->methodsAndKeys());
expectSame('each read gives up after 5 seconds and each other call after 10, so the six stay within what a host gives a request',
    [5, 10, 10, 5, 10, 10], $paymentHood->timeouts());
expectSame('each shop has its line in the module log: its app id and shop, and that its subscription is ended', [
    ['adminId' => $admin, 'app' => 'live', 'appId' => 'app-b', 'shopId' => shopId('live', 'b'), 'result' => 'ended', 'httpCode' => 200],
    ['adminId' => $admin, 'app' => 'sandbox', 'appId' => 'app-b_sandbox', 'shopId' => shopId('sandbox', 'b'), 'result' => 'ended', 'httpCode' => 200],
], subscriptionEnds($logFrom));
expectSame('each app has its line in the module log: its app id and shop, and that its key is retired', [
    ['adminId' => $admin, 'app' => 'live', 'appId' => 'app-b', 'shopId' => shopId('live', 'b'), 'result' => 'retired', 'httpCode' => 204],
    ['adminId' => $admin, 'app' => 'sandbox', 'appId' => 'app-b_sandbox', 'shopId' => shopId('sandbox', 'b'), 'result' => 'retired', 'httpCode' => 204],
], retirements($logFrom));
expectSame('the project, the apps, the keys, the signing secrets and the webhook token are gone', [],
    array_intersect_key(Capsule::settings(), $connectionSettings));
expectSame('the shop is no longer connected, and its mode is as it was', ['0', ''],
    [Capsule::setting('activated'), Capsule::setting('IsSandboxActivated')]);
expectSame('a connect that was started is not waiting any more', null, PaymentHoodConnection::readPendingConnect());
$credentials = PaymentHoodHandler::getGatewayCredentials();
expectSame('the gateway has nothing to pay with', [null, null, null], [$credentials['appId'], $credentials['token'], $credentials['webhookToken']]);
expectSame('and no signing secret', ['', ''], array_column(PaymentHoodMerchantApi::connection()['apps'], 'signingSecret'));

$disconnectedPage = page(['paymenthood_notice' => 'connected']);
expectTrue('the page says that nothing is connected, whatever notice a link names',
    strpos($disconnectedPage, 'data-testid="paymenthood-not-connected"') !== false && strpos($disconnectedPage, 'paymenthood-notice') === false);
$retiredPage = page(['paymenthood_notice' => 'disconnected']);
expectSame('both keys retired, the page says the shop is disconnected, as it always did, and warns of nothing', [true, []],
    [strpos($retiredPage, 'Disconnected. PaymentHood takes no payments until this WHMCS is connected again.') !== false,
        warnings($retiredPage)]);

echo "-- a connect after a disconnect\n";

$paymentHood = new FakePaymentHood();
$pending = startConnect($admin)['pending'];
$paymentHood->connectReply = ['httpCode' => 200, 'body' => connectionAnswer($projectB, 'Other shop', 'b'), 'error' => ''];
callbackRequest($pending['state'], ['projectId' => $projectB, 'authorizationCode' => $code]);
expectSame('it connects', ['notice' => 'connected'], paymenthoodconnect_callback($admin, $paymentHood));
$webhookTokenAfter = (string) Capsule::setting('webhookToken');
$secrets[] = $webhookTokenAfter;
expectTrue('with a new webhook token, as the old one went with the disconnect', $webhookTokenAfter !== $webhookTokenB);
expectSame('a shop that was connected before keeps the mode it had', '', Capsule::setting('IsSandboxActivated'));

echo "-- a disconnect whose key PaymentHood does not retire\n";

/** Connects the shop to project B again, as an admin does after a disconnect. */
function connectToB(): void
{
    global $admin, $code, $projectB, $secrets;

    $paymentHood = new FakePaymentHood();
    $pending = startConnect($admin)['pending'];
    $paymentHood->connectReply = ['httpCode' => 200, 'body' => connectionAnswer($projectB, 'Other shop', 'b'), 'error' => ''];
    callbackRequest($pending['state'], ['projectId' => $projectB, 'authorizationCode' => $code]);
    expectSame('(the shop is connected again)', ['notice' => 'connected'], paymenthoodconnect_callback($admin, $paymentHood));
    $secrets[] = (string) Capsule::setting('webhookToken');
}

// Nothing of an answer's body, nor of the transport's error, may reach the log or the page.
$answerBody = 'ANSWER.' . bin2hex(random_bytes(8));
$secrets[] = $answerBody;
$unreachable = 'Could not resolve host: merchant-api.paymenthood.com';
$shopPage = function (string $app): string {
    return 'https://console.paymenthood.com/apps/' . ($app === 'live' ? 'app-b' : 'app-b_sandbox') . '/shops/' . shopId($app, 'b');
};
$warningPages = '';
$cases = [
    // [the app whose key is not retired, PaymentHood's answer, what its log line says of it]
    'PaymentHood is unreachable' => ['sandbox', ['httpCode' => 0, 'body' => '', 'error' => $unreachable],
        ['httpCode' => 0, 'reason' => 'unreachable']],
    'PaymentHood answers 500' => ['live', ['httpCode' => 500, 'body' => '<html><body>' . $answerBody . '</body></html>', 'error' => ''],
        ['httpCode' => 500, 'reason' => 'unexpected_status']],
    'PaymentHood answers 401' => ['sandbox', ['httpCode' => 401, 'error' => '',
        'body' => '{"typeName":"AuthenticationException","typeFullName":"System.Security.Authentication.AuthenticationException","message":"' . $answerBody . '"}'],
        ['httpCode' => 401, 'reason' => 'refused']],
];
foreach ($cases as $case => [$app, $reply, $logged]) {
    ageWarnings();
    $other = $app === 'live' ? 'sandbox' : 'live';
    $paymentHood = new FakePaymentHood();
    $paymentHood->keyReplies[appKey($app, 'b')] = $reply;
    $logFrom = count($GLOBALS['paymenthoodTestLog']);
    request('POST', [], ['paymenthood_action' => 'disconnect', 'token' => $csrf]);
    expectSame("$case for the $app key: the shop is disconnected all the same, and told that a key was not retired",
        ['notice' => 'disconnected', 'warnings' => true], paymenthoodconnect_disconnect($admin, $paymentHood));
    expectSame("$case for the $app key: the connection is gone all the same", [[], '0'],
        [array_intersect_key(Capsule::settings(), $connectionSettings), Capsule::setting('activated')]);
    expectSame("$case for the $app key: each key was sent once, the live one first", [appKey('live', 'b'), appKey('sandbox', 'b')],
        $paymentHood->keysSent('DELETE'));
    expectSame("$case for the $app key: the module log names the app not retired, with the status and a reason of the plugin's own, and the other retired", sorted([
        $other => ['adminId' => $admin, 'app' => $other, 'appId' => $other === 'live' ? 'app-b' : 'app-b_sandbox',
            'shopId' => shopId($other, 'b'), 'result' => 'retired', 'httpCode' => 204],
        $app => array_merge(['adminId' => $admin, 'app' => $app, 'appId' => $app === 'live' ? 'app-b' : 'app-b_sandbox',
            'shopId' => shopId($app, 'b'), 'result' => 'not_retired'], $logged),
    ]), sorted(array_column(retirements($logFrom), null, 'app')));

    $warningPage = page(['paymenthood_notice' => 'disconnected', 'paymenthood_warnings' => '1']);
    $warningPages .= $warningPage;
    expectSame("$case for the $app key: the page says the shop is disconnected, and warns of that app's key alone, linked to its shop's page",
        [true, [['key', $app, keyWarning(ucfirst($app)), $shopPage($app)]]],
        [strpos($warningPage, 'Disconnected. PaymentHood takes no payments until this WHMCS is connected again.') !== false,
            warnings($warningPage)]);

    connectToB();
}

echo "-- a disconnect whose event subscription PaymentHood does not end\n";

$cases = [
    // [the app whose shop's subscription is not ended, PaymentHood's answer, what its log line says of it]
    'PaymentHood answers 500' => ['live', ['httpCode' => 500, 'error' => '',
        'body' => '{"typeName":"InvalidOperationException","message":"' . $answerBody . '"}'],
        ['httpCode' => 500, 'reason' => 'unexpected_status']],
    'PaymentHood is unreachable' => ['sandbox', ['httpCode' => 0, 'body' => '', 'error' => $unreachable],
        ['httpCode' => 0, 'reason' => 'unreachable']],
    'PaymentHood answers 204, not 200' => ['live', ['httpCode' => 204, 'body' => '', 'error' => ''],
        ['httpCode' => 204, 'reason' => 'unexpected_status']],
];
foreach ($cases as $case => [$app, $reply, $logged]) {
    ageWarnings();
    $other = $app === 'live' ? 'sandbox' : 'live';
    $appIds = ['live' => 'app-b', 'sandbox' => 'app-b_sandbox'];
    $paymentHood = new FakePaymentHood();
    $paymentHood->appReplies[$appIds[$app]] = $reply;
    $logFrom = count($GLOBALS['paymenthoodTestLog']);
    request('POST', [], ['paymenthood_action' => 'disconnect', 'token' => $csrf]);
    expectSame("$case to the end of the $app shop's subscription: both keys are retired all the same, and the admin is told the shop's events may go on",
        [['notice' => 'disconnected', 'warnings' => true], [appKey('live', 'b'), appKey('sandbox', 'b')]],
        [paymenthoodconnect_disconnect($admin, $paymentHood), $paymentHood->keysSent('DELETE')]);
    expectSame("$case to the end of the $app shop's subscription: the end was asked for each shop, before its key's retirement", [
        ['GET', appKey('live', 'b')], ['PUT', appKey('live', 'b')], ['DELETE', appKey('live', 'b')],
        ['GET', appKey('sandbox', 'b')], ['PUT', appKey('sandbox', 'b')], ['DELETE', appKey('sandbox', 'b')],
    ], $paymentHood->methodsAndKeys());
    expectSame("$case to the end of the $app shop's subscription: the connection is gone all the same", [[], '0'],
        [array_intersect_key(Capsule::settings(), $connectionSettings), Capsule::setting('activated')]);
    expectSame("$case to the end of the $app shop's subscription: the module log names it, with the status and a reason of the plugin's own, and the other ended", sorted([
        $other => ['adminId' => $admin, 'app' => $other, 'appId' => $appIds[$other], 'shopId' => shopId($other, 'b'),
            'result' => 'ended', 'httpCode' => 200],
        $app => array_merge(['adminId' => $admin, 'app' => $app, 'appId' => $appIds[$app], 'shopId' => shopId($app, 'b'),
            'result' => 'not_ended'], $logged),
    ]), sorted(array_column(subscriptionEnds($logFrom), null, 'app')));

    $warningPage = page(['paymenthood_notice' => 'disconnected', 'paymenthood_warnings' => '1']);
    $warningPages .= $warningPage;
    expectSame("$case to the end of the $app shop's subscription: the page warns that that shop's events may go on, alone, linked to its shop's page",
        [['events', $app, eventsWarning(ucfirst($app)), $shopPage($app)]], warnings($warningPage));

    connectToB();
}

echo "-- a disconnect of a shop whose events go elsewhere\n";

/**
 * The calls of a disconnect of project B's apps, each as its shop's subscription was read: own (its subscription is
 * ended and its key retired, the app not named), none (its key retired) or left (neither: read alone).
 */
function disconnectCalls(array $read): array
{
    $calls = [];
    foreach (['live', 'sandbox'] as $app) {
        $calls[] = ['GET', appKey($app, 'b')];
        if (($read[$app] ?? 'own') === 'own') {
            $calls[] = ['PUT', appKey($app, 'b')];
        }
        if (($read[$app] ?? 'own') !== 'left') {
            $calls[] = ['DELETE', appKey($app, 'b')];
        }
    }
    return $calls;
}

// A copy of the store (a staging site made from its database) holds the store's own keys, and another store may have taken
// the shop: whose the shop's events are decides. Another site's are left whole, its key with them, as that site pays with it.
$elsewhere = 'https://staging.shop.example.com/whmcs/modules/gateways/callback/paymenthood.php';
$sameHostElsewhere = 'https://shop.example.com/whmcs-staging/modules/gateways/callback/paymenthood.php';
$appIds = ['live' => 'app-b', 'sandbox' => 'app-b_sandbox'];
$cases = [
    // [the app whose shop's subscription is read so, its read's answer, the address the page names]
    'posting to another site' => ['live', FakePaymentHood::subscription($elsewhere), 'staging.shop.example.com'],
    'posting to another installation under this site\'s host' => ['sandbox', FakePaymentHood::subscription($sameHostElsewhere),
        $sameHostElsewhere],
];
foreach ($cases as $case => [$app, $reply, $shown]) {
    ageWarnings();
    $other = $app === 'live' ? 'sandbox' : 'live';
    $paymentHood = new FakePaymentHood();
    $paymentHood->subscriptionReplies[$appIds[$app]] = $reply;
    $logFrom = count($GLOBALS['paymenthoodTestLog']);
    request('POST', [], ['paymenthood_action' => 'disconnect', 'token' => $csrf]);
    expectSame("the $app shop's subscription read $case: neither it nor the $app key is touched, the other shop's is ended and its key "
        . 'retired, and the connection here is cleared all the same',
        [['notice' => 'disconnected', 'warnings' => true], disconnectCalls([$app => 'left']), [], '0'],
        [paymenthoodconnect_disconnect($admin, $paymentHood), $paymentHood->methodsAndKeys(),
            array_intersect_key(Capsule::settings(), $connectionSettings), Capsule::setting('activated')]);
    $left = ['adminId' => $admin, 'app' => $app, 'appId' => $appIds[$app], 'shopId' => shopId($app, 'b'),
        'result' => 'not_sent', 'reason' => 'another_address'];
    expectSame("the $app shop's subscription read $case: the module log says why both were left", [$left, $left],
        [array_column(subscriptionEnds($logFrom), null, 'app')[$app] ?? null, array_column(retirements($logFrom), null, 'app')[$app] ?? null]);
    $warningPage = page(['paymenthood_notice' => 'disconnected', 'paymenthood_warnings' => '1']);
    $warningPages .= $warningPage;
    expectSame("the $app shop's subscription read $case: the page says what was left and why, in one sentence naming that site",
        [['left', $app, leftWords(ucfirst($app), 'another_address', $shown), null]], warnings($warningPage));

    connectToB();
}

ageWarnings();
$paymentHood = new FakePaymentHood();
$paymentHood->subscriptionReplies['app-b'] = FakePaymentHood::subscription(null);
$logFrom = count($GLOBALS['paymenthoodTestLog']);
request('POST', [], ['paymenthood_action' => 'disconnect', 'token' => $csrf]);
expectSame('a shop with no subscription has nothing to end, and its key is retired, with nothing to warn of',
    [['notice' => 'disconnected'], disconnectCalls(['live' => 'none']), ['not_sent', 'no_subscription'], ['retired', 204]],
    [paymenthoodconnect_disconnect($admin, $paymentHood), $paymentHood->methodsAndKeys(),
        array_values(array_intersect_key(array_column(subscriptionEnds($logFrom), null, 'app')['live'] ?? [], ['result' => 0, 'reason' => 0])),
        array_values(array_intersect_key(array_column(retirements($logFrom), null, 'app')['live'] ?? [], ['result' => 0, 'httpCode' => 0]))]);
connectToB();

$cases = [
    // [the app whose shop's subscription is not read, PaymentHood's answer to the read]
    'PaymentHood answers 500' => ['live', ['httpCode' => 500, 'error' => '', 'body' => '{"message":"' . $answerBody . '"}']],
    'PaymentHood is unreachable, or its time ran out' => ['sandbox', ['httpCode' => 0, 'body' => '', 'error' => $unreachable]],
    'PaymentHood answers 403' => ['live', ['httpCode' => 403, 'error' => '', 'body' => '{"message":"' . $answerBody . '"}']],
    'PaymentHood answers 200 with no subscription' => ['sandbox', ['httpCode' => 200, 'error' => '', 'body' => '<html>' . $answerBody . '</html>']],
];
foreach ($cases as $case => [$app, $reply]) {
    ageWarnings();
    $paymentHood = new FakePaymentHood();
    $paymentHood->subscriptionReplies[$appIds[$app]] = $reply;
    $logFrom = count($GLOBALS['paymenthoodTestLog']);
    request('POST', [], ['paymenthood_action' => 'disconnect', 'token' => $csrf]);
    expectSame("$case to the read of the $app shop's subscription: whose its events are is not known, so neither they nor the $app key "
        . 'is touched, and the connection here is cleared all the same',
        [['notice' => 'disconnected', 'warnings' => true], disconnectCalls([$app => 'left']), [], '0'],
        [paymenthoodconnect_disconnect($admin, $paymentHood), $paymentHood->methodsAndKeys(),
            array_intersect_key(Capsule::settings(), $connectionSettings), Capsule::setting('activated')]);
    $left = ['adminId' => $admin, 'app' => $app, 'appId' => $appIds[$app], 'shopId' => shopId($app, 'b'),
        'result' => 'not_sent', 'httpCode' => $reply['httpCode'], 'reason' => 'subscription_not_read'];
    expectSame("$case to the read of the $app shop's subscription: the module log names it, with the status and a reason of the plugin's own",
        [$left, $left],
        [array_column(subscriptionEnds($logFrom), null, 'app')[$app] ?? null, array_column(retirements($logFrom), null, 'app')[$app] ?? null]);
    $warningPage = page(['paymenthood_notice' => 'disconnected', 'paymenthood_warnings' => '1']);
    $warningPages .= $warningPage;
    expectSame("$case to the read of the $app shop's subscription: the page says what was left and why, in one sentence, linked to its shop's page",
        [['left', $app, leftWords(ucfirst($app), 'subscription_not_read'), $shopPage($app)]], warnings($warningPage));

    connectToB();
}

ageWarnings();
$paymentHood = new FakePaymentHood();
$paymentHood->subscriptionReplies['app-b'] = ['httpCode' => 401, 'error' => '', 'body' => '{"message":"' . $answerBody . '"}'];
$logFrom = count($GLOBALS['paymenthoodTestLog']);
request('POST', [], ['paymenthood_action' => 'disconnect', 'token' => $csrf]);
$refused = ['adminId' => $admin, 'app' => 'live', 'appId' => 'app-b', 'shopId' => shopId('live', 'b'), 'result' => 'not_sent',
    'reason' => 'key_refused'];
expectSame('a key the read is refused with (401) works no more: there is nothing to retire nor to end with it, and nothing to warn of',
    [['notice' => 'disconnected'], disconnectCalls(['live' => 'left']), [$refused, $refused], [], '0'],
    [paymenthoodconnect_disconnect($admin, $paymentHood), $paymentHood->methodsAndKeys(),
        [array_column(subscriptionEnds($logFrom), null, 'app')['live'] ?? null, array_column(retirements($logFrom), null, 'app')['live'] ?? null],
        array_intersect_key(Capsule::settings(), $connectionSettings), Capsule::setting('activated')]);
connectToB();

// One rule in every PaymentHood plugin: the scheme and the host in any case, a port written as the scheme's default the
// same as none, the path and the query exactly as written.
$sameAs = function (string $own, array $addresses): array {
    return array_map(function ($address) use ($own) {
        return PaymentHoodConnection::isSameEventsAddress($address, $own);
    }, $addresses);
};
expectSame('an events address is this installation\'s with its scheme and host in another case, or the scheme\'s default port written',
    [true, true, true, true],
    $sameAs(FakePaymentHood::OWN_EVENTS_URL, [
        FakePaymentHood::OWN_EVENTS_URL,
        'HTTPS://Shop.Example.COM/whmcs/modules/gateways/callback/paymenthood.php',
        'https://shop.example.com:443/whmcs/modules/gateways/callback/paymenthood.php',
        'Https://SHOP.example.com:443/whmcs/modules/gateways/callback/paymenthood.php',
    ]));
expectSame('and the same of an http address and its port 80', [true, true, false],
    $sameAs('http://shop.example.com/whmcs/modules/gateways/callback/paymenthood.php', [
        'HTTP://shop.example.com:80/whmcs/modules/gateways/callback/paymenthood.php',
        'http://Shop.Example.Com/whmcs/modules/gateways/callback/paymenthood.php',
        'http://shop.example.com:443/whmcs/modules/gateways/callback/paymenthood.php',
    ]));
expectSame('but not with another scheme, host, port, path or query, nor with the path\'s characters escaped or in another case, '
    . 'nor one that is no http or https address of a host', array_fill(0, 13, false),
    $sameAs(FakePaymentHood::OWN_EVENTS_URL, [
        'http://shop.example.com/whmcs/modules/gateways/callback/paymenthood.php',
        $elsewhere,
        'https://shop.example.com:8443/whmcs/modules/gateways/callback/paymenthood.php',
        'https://shop.example.com/WHMCS/modules/gateways/callback/paymenthood.php',
        'https://shop.example.com/whmcs/modules/gateways/callback/%70aymenthood.php',
        'https://shop.example.com/whmcs%2Fmodules/gateways/callback/paymenthood.php',
        'https://shop.example.com/whmcs/modules/gateways/callback/paymenthood.php?copy=1',
        'https://shop.example.com/whmcs/modules/gateways/callback/paymenthood.php/',
        'https://user@shop.example.com/whmcs/modules/gateways/callback/paymenthood.php',
        'shop.example.com/whmcs/modules/gateways/callback/paymenthood.php',
        'ftp://shop.example.com/whmcs/modules/gateways/callback/paymenthood.php',
        '',
        "https://shop.example.com/whmcs/modules/gateways/callback/paymenthood.php\n",
    ]));
expectSame('a query is compared as written, its case too', [true, false, false],
    $sameAs('https://shop.example.com/cb.php?store=A%2Fb', ['https://shop.example.com/cb.php?store=A%2Fb',
        'https://shop.example.com/cb.php?store=a%2Fb', 'https://shop.example.com/cb.php?store=A/b']));

ageWarnings();
$paymentHood = new FakePaymentHood();
$paymentHood->subscriptionReplies['app-b'] = FakePaymentHood::subscription('HTTPS://Shop.Example.COM:443/whmcs/modules/gateways/callback/paymenthood.php');
$paymentHood->subscriptionReplies['app-b_sandbox'] = FakePaymentHood::subscription('http://shop.example.com/whmcs/modules/gateways/callback/paymenthood.php');
$logFrom = count($GLOBALS['paymenthoodTestLog']);
request('POST', [], ['paymenthood_action' => 'disconnect', 'token' => $csrf]);
expectSame('this installation\'s address written back in another case, with its default port, is its own: ended and its key retired; '
    . 'its http form is another site\'s, left with its key, and the page names it whole, as its host is this site\'s',
    [['notice' => 'disconnected', 'warnings' => true], disconnectCalls(['sandbox' => 'left']), [['live', 'ended'], ['sandbox', 'not_sent']],
        [['left', 'sandbox', leftWords('Sandbox', 'another_address', 'http://shop.example.com/whmcs/modules/gateways/callback/paymenthood.php'),
            null]]],
    [paymenthoodconnect_disconnect($admin, $paymentHood), $paymentHood->methodsAndKeys(),
        array_map(function ($line) { return [$line['app'], $line['result']]; }, subscriptionEnds($logFrom)),
        warnings(page(['paymenthood_notice' => 'disconnected', 'paymenthood_warnings' => '1']))]);
connectToB();

ageWarnings();
Capsule::table('tblconfiguration')->where('setting', 'SystemURL')->delete();
$paymentHood = new FakePaymentHood();
$logFrom = count($GLOBALS['paymenthoodTestLog']);
request('POST', [], ['paymenthood_action' => 'disconnect', 'token' => $csrf]);
expectSame('with no System URL whose the shops\' events are can\'t be told: neither they nor the keys are touched, the connection is cleared, '
    . 'and the page says so of each',
    [['notice' => 'disconnected', 'warnings' => true], disconnectCalls(['live' => 'left', 'sandbox' => 'left']),
        [['not_sent', 'no_system_url'], ['not_sent', 'no_system_url']], [['not_sent', 'no_system_url'], ['not_sent', 'no_system_url']],
        [['left', 'live', leftWords('Live', 'no_system_url'), $shopPage('live')],
            ['left', 'sandbox', leftWords('Sandbox', 'no_system_url'), $shopPage('sandbox')]], []],
    [paymenthoodconnect_disconnect($admin, $paymentHood), $paymentHood->methodsAndKeys(),
        array_map(function ($line) { return [$line['result'], $line['reason'] ?? null]; }, subscriptionEnds($logFrom)),
        array_map(function ($line) { return [$line['result'], $line['reason'] ?? null]; }, retirements($logFrom)),
        warnings(page(['paymenthood_notice' => 'disconnected', 'paymenthood_warnings' => '1'])),
        array_intersect_key(Capsule::settings(), $connectionSettings)]);
Capsule::table('tblconfiguration')->insert(['setting' => 'SystemURL', 'value' => 'https://shop.example.com/whmcs/']);
connectToB();

// A copy made from the store's database carries the store's System URL: the host the admin's request came to tells them apart.
expectSame('the host a request came to is the browser\'s, as a proxy passes it on, in lower case, with a port other than 80 or 443; none '
    . 'where the request names none, or names no host', [
    'shop.example.com', 'shop.example.com', 'shop.example.com:8443', 'staging.shop.example.com', 'shop.example.com', null, null, '[::1]:8080',
], [
    PaymentHoodConnection::requestHost(['HTTP_HOST' => 'Shop.Example.COM']),
    PaymentHoodConnection::requestHost(['HTTP_HOST' => 'shop.example.com:443']),
    PaymentHoodConnection::requestHost(['HTTP_HOST' => 'shop.example.com:8443']),
    PaymentHoodConnection::requestHost(['HTTP_HOST' => '10.0.0.5:8080', 'HTTP_X_FORWARDED_HOST' => 'staging.shop.example.com, 10.0.0.5']),
    PaymentHoodConnection::requestHost(['HTTP_HOST' => 'shop.example.com', 'HTTP_X_FORWARDED_HOST' => ' ']),
    PaymentHoodConnection::requestHost([]),
    PaymentHoodConnection::requestHost(['HTTP_HOST' => 'shop.example.com/admin']),
    PaymentHoodConnection::requestHost(['HTTP_HOST' => '[::1]:8080']),
]);

ageWarnings();
$paymentHood = new FakePaymentHood();
$paymentHood->subscriptionReplies['app-b_sandbox'] = FakePaymentHood::subscription(null);
$logFrom = count($GLOBALS['paymenthoodTestLog']);
request('POST', [], ['paymenthood_action' => 'disconnect', 'token' => $csrf], 'staging.shop.example.com');
$copyLine = function (string $app) use ($admin): array {
    return ['adminId' => $admin, 'app' => $app, 'appId' => $app === 'live' ? 'app-b' : 'app-b_sandbox',
        'shopId' => shopId($app, 'b'), 'result' => 'not_sent', 'reason' => 'another_host'];
};
expectSame('a copy of the store with its System URL, reached at another host, takes the shop\'s events posted to that URL for the store\'s: '
    . 'neither they nor the keys are touched, a shop with no subscription\'s key neither, and the connection here is cleared all the same',
    [['notice' => 'disconnected', 'warnings' => true], disconnectCalls(['live' => 'left', 'sandbox' => 'left']), [], '0',
        [$copyLine('live'), $copyLine('sandbox')], [$copyLine('live'), $copyLine('sandbox')]],
    [paymenthoodconnect_disconnect($admin, $paymentHood), $paymentHood->methodsAndKeys(),
        array_intersect_key(Capsule::settings(), $connectionSettings), Capsule::setting('activated'),
        subscriptionEnds($logFrom), retirements($logFrom)]);
$warningPage = page(['paymenthood_notice' => 'disconnected', 'paymenthood_warnings' => '1']);
$warningPages .= $warningPage;
expectSame('and the page says so of each, in one sentence naming both hosts', [
    ['left', 'live', leftWords('Live', 'another_host', 'staging.shop.example.com'), null],
    ['left', 'sandbox', leftWords('Sandbox', 'another_host', 'staging.shop.example.com'), null],
], warnings($warningPage));
connectToB();

ageWarnings();
$paymentHood = new FakePaymentHood();
$logFrom = count($GLOBALS['paymenthoodTestLog']);
request('POST', [], ['paymenthood_action' => 'disconnect', 'token' => $csrf], null);
expectSame('a disconnect whose request names no host can\'t tell this site from a copy: neither the events nor the keys are touched, '
    . 'and the page says so', [['notice' => 'disconnected', 'warnings' => true], disconnectCalls(['live' => 'left', 'sandbox' => 'left']),
        [['not_sent', 'no_request_host'], ['not_sent', 'no_request_host']],
        [['left', 'live', leftWords('Live', 'no_request_host'), $shopPage('live')],
            ['left', 'sandbox', leftWords('Sandbox', 'no_request_host'), $shopPage('sandbox')]]],
    [paymenthoodconnect_disconnect($admin, $paymentHood), $paymentHood->methodsAndKeys(),
        array_map(function ($line) { return [$line['result'], $line['reason'] ?? null]; }, retirements($logFrom)),
        warnings(page(['paymenthood_notice' => 'disconnected', 'paymenthood_warnings' => '1']))]);
connectToB();

ageWarnings();
$paymentHood = new FakePaymentHood();
$logFrom = count($GLOBALS['paymenthoodTestLog']);
request('POST', [], ['paymenthood_action' => 'disconnect', 'token' => $csrf], 'Shop.Example.com:443');
expectSame('the store reached at its System URL\'s host, written in another case or with its default port, is the store: its events are '
    . 'ended and its keys retired', [['notice' => 'disconnected'], disconnectCalls([])],
    [paymenthoodconnect_disconnect($admin, $paymentHood), $paymentHood->methodsAndKeys()]);
connectToB();

echo "-- a disconnect while the store is connected again\n";

ageWarnings();
$newer = ['LiveAppId' => 'app-c', 'LiveAppToken' => 'ph_live_KEY.c', 'LiveShopId' => shopId('live', 'c'),
    'SandboxAppId' => 'app-c_sandbox', 'SandboxAppToken' => 'ph_sandbox_KEY.c', 'SandboxShopId' => shopId('sandbox', 'c')];
array_push($secrets, 'ph_live_KEY.c', 'ph_sandbox_KEY.c');
$paymentHood = new FakePaymentHood();
$paymentHood->keyReplies[appKey('live', 'b')] = ['httpCode' => 500, 'body' => '', 'error' => ''];
$paymentHood->onCall = function (string $method, string $key) use ($newer) {
    // Another admin's connect is stored while the live key's retirement is on its way, before the sandbox key's calls.
    if ($method === 'DELETE' && $key === appKey('live', 'b')) {
        foreach ($newer as $setting => $value) {
            Capsule::table('tblpaymentgateways')->where('setting', $setting)->update(['value' => $value]);
        }
    }
};
request('POST', [], ['paymenthood_action' => 'disconnect', 'token' => $csrf]);
expectSame('a connection stored while the disconnect\'s calls were on their way is kept, and the admin told so, with the warnings of what the disconnect found',
    [['notice' => 'disconnect_superseded', 'warnings' => true], sorted($newer + ['activated' => '1'])],
    [paymenthoodconnect_disconnect($admin, $paymentHood), sorted(array_intersect_key(Capsule::settings(), $newer + ['activated' => '1']))]);
expectSame('every call was made with the keys read at the disconnect\'s start, never the newer ones',
    array_merge(array_fill(0, 3, appKey('live', 'b')), array_fill(0, 3, appKey('sandbox', 'b'))), $paymentHood->keysSent());
$supersededPage = page(['paymenthood_notice' => 'disconnect_superseded', 'paymenthood_warnings' => '1']);
$warningPages .= $supersededPage;
expectSame('the page says the newer connection was kept, and warns of the key the disconnect could not retire',
    [true, [['key', 'live', keyWarning('Live'), $shopPage('live')]]],
    [strpos($supersededPage, 'The store was connected again while it was being disconnected, so that newer connection was kept.') !== false,
        warnings($supersededPage)]);

connectToB();

echo "-- a disconnect whose keys PaymentHood does not retire, of a shop not known\n";

// Neither retired: a 200 is no 204, and a redirect is not followed. The sandbox app's shop is not known.
ageWarnings();
Capsule::table('tblpaymentgateways')->where('setting', 'SandboxShopId')->delete();
$paymentHood = new FakePaymentHood();
$paymentHood->keyReplies[appKey('live', 'b')] = ['httpCode' => 200, 'body' => '{}', 'error' => ''];
$paymentHood->keyReplies[appKey('sandbox', 'b')] = ['httpCode' => 307, 'body' => '', 'error' => ''];
$logFrom = count($GLOBALS['paymenthoodTestLog']);
request('POST', [], ['paymenthood_action' => 'disconnect', 'token' => $csrf]);
expectSame('a key answered 200, or with a redirect, is not retired', ['notice' => 'disconnected', 'warnings' => true],
    paymenthoodconnect_disconnect($admin, $paymentHood));
expectSame('and the redirect is not followed: one retirement per key', 2, $paymentHood->countEnding('/key'));
expectSame('a key ends its own shop\'s events, so the shop WHMCS does not know is ended too: each shop\'s end is asked, and ends',
    [[['GET', appKey('live', 'b')], ['PUT', appKey('live', 'b')], ['DELETE', appKey('live', 'b')],
        ['GET', appKey('sandbox', 'b')], ['PUT', appKey('sandbox', 'b')], ['DELETE', appKey('sandbox', 'b')]],
        ['ended', 'ended'], [null, null]],
    [$paymentHood->methodsAndKeys(), array_column(subscriptionEnds($logFrom), 'result'),
        array_map(function ($line) { return $line['reason'] ?? null; }, subscriptionEnds($logFrom))]);
$warningPage = page(['paymenthood_notice' => 'disconnected', 'paymenthood_warnings' => '1']);
$warningPages .= $warningPage;
$notKnownWarnings = [
    ['key', 'live', keyWarning('Live'), $shopPage('live')],
    ['key', 'sandbox', keyWarning('Sandbox'), 'https://console.paymenthood.com/apps'],
];
expectSame('the page warns of both keys, the link of the one whose shop is not known to the console\'s apps',
    $notKnownWarnings, warnings($warningPage));

$paymentHood = new FakePaymentHood();
request('POST', [], ['paymenthood_action' => 'disconnect', 'token' => $csrf]);
expectSame('the same disconnect sent again finds no key, and erases none of the warnings waiting: its own page shows them',
    [['notice' => 'disconnected', 'warnings' => true], [], $notKnownWarnings],
    [paymenthoodconnect_disconnect($admin, $paymentHood), $paymentHood->requests,
        warnings(page(['paymenthood_notice' => 'disconnected', 'paymenthood_warnings' => '1']))]);

connectToB();
$warningPage = page(['paymenthood_notice' => 'disconnected', 'paymenthood_warnings' => '1']);
expectSame('a link that names it while the shop is connected shows nothing', [false, []],
    [strpos($warningPage, 'paymenthood-notice') !== false, warnings($warningPage)]);

$paymentHood = new FakePaymentHood();
request('POST', [], ['paymenthood_action' => 'disconnect', 'token' => $csrf]);
expectSame('a later disconnect that retires both keys says so as it always did', ['notice' => 'disconnected'],
    paymenthoodconnect_disconnect($admin, $paymentHood));
$warningPage = page(['paymenthood_notice' => 'disconnected', 'paymenthood_warnings' => '1']);
expectSame('and the warnings still waiting are kept, not erased by it: a link that names them shows them', [true, $notKnownWarnings],
    [strpos($warningPage, 'Disconnected. PaymentHood takes no payments until this WHMCS is connected again.') !== false,
        warnings($warningPage)]);
ageWarnings();
expectSame('an hour later they are past their time, and shown no more', [],
    warnings(page(['paymenthood_notice' => 'disconnected', 'paymenthood_warnings' => '1'])));

echo "-- a connect whose old keys PaymentHood does not retire\n";

/** A connect to a project, its exchange and the shops' subscriptions answered by this stand-in; gives the callback's result. */
function connectWith(FakePaymentHood $paymentHood, string $projectId, string $tag): array
{
    global $admin, $code, $secrets;

    $pending = startConnect($admin)['pending'];
    $paymentHood->connectReply = ['httpCode' => 200, 'body' => connectionAnswer($projectId, "Shop $tag", $tag), 'error' => ''];
    callbackRequest($pending['state'], ['projectId' => $projectId, 'authorizationCode' => $code]);
    $result = paymenthoodconnect_callback($admin, $paymentHood);
    $secrets[] = (string) Capsule::setting('webhookToken');

    return $result;
}

connectToB();
$projects = ['a' => $projectA, 'b' => $projectB];
$appOf = function (string $tag, string $app): string {
    return $app === 'live' ? "app-$tag" : "app-{$tag}_sandbox";
};
$oldShopPage = function (string $tag, string $app) use ($appOf): string {
    return 'https://console.paymenthood.com/apps/' . $appOf($tag, $app) . '/shops/' . shopId($app, $tag);
};
$cases = [
    // [the project connected, the project connected to, the old app whose key is not retired, its DELETE's answer, its log line]
    'PaymentHood is unreachable' => ['b', 'a', 'live', ['httpCode' => 0, 'body' => '', 'error' => $unreachable],
        ['httpCode' => 0, 'reason' => 'unreachable']],
    'PaymentHood answers 500' => ['a', 'b', 'sandbox', ['httpCode' => 500, 'body' => '<html><body>' . $answerBody . '</body></html>', 'error' => ''],
        ['httpCode' => 500, 'reason' => 'unexpected_status']],
    'PaymentHood answers 401' => ['b', 'a', 'sandbox', ['httpCode' => 401, 'error' => '',
        'body' => '{"typeName":"AuthenticationException","message":"' . $answerBody . '"}'],
        ['httpCode' => 401, 'reason' => 'refused']],
];
foreach ($cases as $case => [$old, $new, $app, $reply, $logged]) {
    ageWarnings();
    $other = $app === 'live' ? 'sandbox' : 'live';
    $paymentHood = new FakePaymentHood();
    $paymentHood->keyReplies[appKey($app, $old)] = $reply;
    $logFrom = count($GLOBALS['paymenthoodTestLog']);
    expectSame("$case for the old $app key: the new project is connected all the same, and told that an old key was not retired",
        ['notice' => 'connected', 'warnings' => true], connectWith($paymentHood, $projects[$new], $new));
    expectSame("$case for the old $app key: the new project is stored and its shops subscribed, as ever",
        [$projects[$new], appKey('live', $new), appKey('sandbox', $new), [appKey('live', $new), appKey('sandbox', $new)]],
        [Capsule::setting('projectId'), Capsule::setting('LiveAppToken'), Capsule::setting('SandboxAppToken'),
            array_values(array_map(function ($made) { return substr($made['headers'][0], 22); },
                array_filter($paymentHood->requests, function ($made) use ($new) {
                    return strpos($made['url'], "/apps/app-$new") !== false;
                })))]);
    expectSame("$case for the old $app key: the module log names the old app not retired, with the status and a reason of the plugin's own, and the other retired", sorted([
        $other => ['adminId' => $admin, 'app' => $other, 'appId' => $appOf($old, $other), 'shopId' => shopId($other, $old),
            'result' => 'retired', 'httpCode' => 204],
        $app => array_merge(['adminId' => $admin, 'app' => $app, 'appId' => $appOf($old, $app), 'shopId' => shopId($app, $old),
            'result' => 'not_retired'], $logged),
    ]), sorted(array_column(logLines('connect_key_retirement', $logFrom), null, 'app')));

    $warningPage = page(['paymenthood_notice' => 'connected', 'paymenthood_warnings' => '1']);
    $warningPages .= $warningPage;
    expectSame("$case for the old $app key: the page says the new project is connected, and warns of the old app's key alone, linked to the old shop's page",
        [true, [['key', $app, keyWarning(ucfirst($app)), $oldShopPage($old, $app)]]],
        [strpos($warningPage, 'This WHMCS is now connected to the project shown below.') !== false, warnings($warningPage)]);
}

$plainPage = page(['paymenthood_notice' => 'connected']);
expectSame('the warnings stay out of the page whose address does not say there are any', [true, []],
    [strpos($plainPage, 'This WHMCS is now connected to the project shown below.') !== false, warnings($plainPage)]);

// Connected to A: its live shop's end refused, both its keys retired.
ageWarnings();
$paymentHood = new FakePaymentHood();
$paymentHood->appReplies['app-a'] = ['httpCode' => 500, 'body' => '', 'error' => ''];
expectSame('a connect whose old shop\'s end is refused is connected all the same, and told so', ['notice' => 'connected', 'warnings' => true],
    connectWith($paymentHood, $projectB, 'b'));
$oldEventsWarnings = [['events', 'live', eventsWarning('Live'), $oldShopPage('a', 'live')]];
$warningPage = page(['paymenthood_notice' => 'connected', 'paymenthood_warnings' => '1']);
$warningPages .= $warningPage;
expectSame('and the page warns that the old live shop\'s events may go on, alone, linked to its page', $oldEventsWarnings, warnings($warningPage));

$paymentHood = new FakePaymentHood();
expectSame('a later connect that retires every old key says so as it always did', ['notice' => 'connected'],
    connectWith($paymentHood, $projectA, 'a'));
$warningPage = page(['paymenthood_notice' => 'connected', 'paymenthood_warnings' => '1']);
expectSame('and the warnings still waiting are kept, not erased by it: a link that names them shows them',
    [true, $oldEventsWarnings], [strpos($warningPage, 'This WHMCS is now connected to the project shown below.') !== false, warnings($warningPage)]);

if (!function_exists('paymenthoodconnect_resultUrl')) {
    expectTrue('the address an action\'s result is shown at can be read (paymenthoodconnect_resultUrl())', false);
} else {
    expectSame('an action\'s result is shown at the page\'s clean address, which says that there are warnings, and names no app', [
        'addonmodules.php?module=paymenthoodconnect&paymenthood_notice=connected_events_failed_live&paymenthood_warnings=1',
        'addonmodules.php?module=paymenthoodconnect&paymenthood_notice=disconnected',
    ], [
        paymenthoodconnect_resultUrl(['notice' => 'connected_events_failed_live', 'warnings' => true]),
        paymenthoodconnect_resultUrl(['notice' => 'disconnected']),
    ]);
}

echo "-- a connect whose old shops' events go elsewhere, or can't be read\n";

// Connected to A. A copy of the store, or a store that took the shop, gets A's live shop's events, and pays with its key.
ageWarnings();
$paymentHood = new FakePaymentHood();
foreach (['app-a', 'app-b', 'app-b_sandbox'] as $appId) {
    $paymentHood->subscriptionReplies[$appId] = FakePaymentHood::subscription($elsewhere);
}
$logFrom = count($GLOBALS['paymenthoodTestLog']);
expectSame('a connect to another project leaves the old live shop\'s subscription another site holds, and its key, and says so',
    ['notice' => 'connected', 'warnings' => true], connectWith($paymentHood, $projectB, 'b'));
expectSame('each old subscription is read with its old key before the new shops are subscribed, which are subscribed to this site unread: '
    . 'the latest connect takes their events', [
    ['POST', ''],
    ['GET', 'ph_live_KEY.a'],
    ['GET', 'ph_sandbox_KEY.a'], ['PUT', 'ph_sandbox_KEY.a'], ['DELETE', 'ph_sandbox_KEY.a'],
    ['PUT', 'ph_live_KEY.b'], ['PUT', 'ph_sandbox_KEY.b'],
], $paymentHood->methodsAndKeys());
expectSame('the module log says why the old live shop\'s subscription and key were left', [
    [['live', 'not_sent', 'another_address'], ['sandbox', 'ended', null]],
    [['live', 'not_sent', 'another_address'], ['sandbox', 'retired', null]],
], array_map(function (string $action) use ($logFrom) {
    return array_map(function ($line) { return [$line['app'], $line['result'], $line['reason'] ?? null]; }, logLines($action, $logFrom));
}, ['connect_event_subscription_end', 'connect_key_retirement']));
$warningPage = page(['paymenthood_notice' => 'connected', 'paymenthood_warnings' => '1']);
$warningPages .= $warningPage;
expectSame('and the page says what was left and why, in one sentence naming that site',
    [['left', 'live', leftWords('Live', 'another_address', 'staging.shop.example.com', 'replaced'), null]],
    warnings($warningPage));

// Connected to B. Each case is a connect back to A, then to B again.
$cases = [
    // [the old live shop's read, its answer, the calls of the old live key, its log lines' results and reasons, the page's warnings]
    'with no subscription' => [FakePaymentHood::subscription(null), [['GET', 'ph_live_KEY.b'], ['DELETE', 'ph_live_KEY.b']],
        [['not_sent', 'no_subscription'], ['retired', null]], []],
    'that PaymentHood answers 503 to' => [['httpCode' => 503, 'body' => '', 'error' => ''], [['GET', 'ph_live_KEY.b']],
        [['not_sent', 'subscription_not_read'], ['not_sent', 'subscription_not_read']],
        [['left', 'live', leftWords('Live', 'subscription_not_read', '', 'replaced'), $oldShopPage('b', 'live')]]],
    'that PaymentHood does not answer in its time' => [['httpCode' => 0, 'body' => '', 'error' => 'Operation timed out after 5000 milliseconds'],
        [['GET', 'ph_live_KEY.b']], [['not_sent', 'subscription_not_read'], ['not_sent', 'subscription_not_read']],
        [['left', 'live', leftWords('Live', 'subscription_not_read', '', 'replaced'), $oldShopPage('b', 'live')]]],
    'read with a key refused (401)' => [['httpCode' => 401, 'body' => '', 'error' => ''], [['GET', 'ph_live_KEY.b']],
        [['not_sent', 'key_refused'], ['not_sent', 'key_refused']], []],
];
foreach ($cases as $case => [$read, $liveCalls, $lines, $warned]) {
    ageWarnings();
    $paymentHood = new FakePaymentHood();
    $paymentHood->subscriptionReplies['app-b'] = $read;
    $logFrom = count($GLOBALS['paymenthoodTestLog']);
    expectSame("a connect whose old live shop is read $case connects all the same", $warned === [] ? ['notice' => 'connected']
        : ['notice' => 'connected', 'warnings' => true], connectWith($paymentHood, $projectA, 'a'));
    expectSame("a connect whose old live shop is read $case: its old key's calls, before the new shops are subscribed", array_merge(
        [['POST', '']], $liveCalls,
        [['GET', 'ph_sandbox_KEY.b'], ['PUT', 'ph_sandbox_KEY.b'], ['DELETE', 'ph_sandbox_KEY.b'], ['PUT', 'ph_live_KEY.a'], ['PUT', 'ph_sandbox_KEY.a']]
    ), $paymentHood->methodsAndKeys());
    expectSame("a connect whose old live shop is read $case: the module log says so", $lines, array_map(function (string $action) use ($logFrom) {
        $line = array_column(logLines($action, $logFrom), null, 'app')['live'] ?? [];
        return [$line['result'] ?? null, $line['reason'] ?? null];
    }, ['connect_event_subscription_end', 'connect_key_retirement']));
    $warningPage = page(['paymenthood_notice' => 'connected', 'paymenthood_warnings' => '1']);
    $warningPages .= $warningPage;
    expectSame("a connect whose old live shop is read $case: the page says what was left, if anything", $warned, warnings($warningPage));

    connectWith(new FakePaymentHood(), $projectB, 'b');
}

// Connected to B. A copy of the store with its System URL, reached at another host, connects to A.
ageWarnings();
$paymentHood = new FakePaymentHood();
$pending = startConnect($admin, 'staging.shop.example.com')['pending'];
expectSame('a connect keeps the host its start came to', 'staging.shop.example.com', $pending['host'] ?? null);
$paymentHood->connectReply = ['httpCode' => 200, 'body' => connectionAnswer($projectA, 'Shop a', 'a'), 'error' => ''];
callbackRequest($pending['state'], ['projectId' => $projectA, 'authorizationCode' => $code]);
$logFrom = count($GLOBALS['paymenthoodTestLog']);
expectSame('a reconnect started on a copy of the store at another host leaves the store\'s shops\' events and keys, which it reads, and '
    . 'subscribes its new shops: the connection here is replaced', [['notice' => 'connected', 'warnings' => true], [
        ['POST', ''], ['GET', 'ph_live_KEY.b'], ['GET', 'ph_sandbox_KEY.b'], ['PUT', 'ph_live_KEY.a'], ['PUT', 'ph_sandbox_KEY.a'],
    ], ['live' => 'another_host', 'sandbox' => 'another_host'], 'ph_live_KEY.a'],
    [paymenthoodconnect_callback($admin, $paymentHood), $paymentHood->methodsAndKeys(),
        array_map(function ($line) { return $line['reason'] ?? null; }, array_column(logLines('connect_key_retirement', $logFrom), null, 'app')),
        Capsule::setting('LiveAppToken')]);
$warningPage = page(['paymenthood_notice' => 'connected', 'paymenthood_warnings' => '1']);
$warningPages .= $warningPage;
expectSame('and the page says so of each, in one sentence naming both hosts', [
    ['left', 'live', leftWords('Live', 'another_host', 'staging.shop.example.com', 'replaced'), null],
    ['left', 'sandbox', leftWords('Sandbox', 'another_host', 'staging.shop.example.com', 'replaced'), null],
], warnings($warningPage));

// Connected to A. A connect started before this version kept no host: whose site this is is not known.
ageWarnings();
$paymentHood = new FakePaymentHood();
$pending = startConnect($admin)['pending'];
unset($_SESSION[PaymentHoodConnection::PENDING_SESSION_KEY]['host']);
$paymentHood->connectReply = ['httpCode' => 200, 'body' => connectionAnswer($projectB, 'Shop b', 'b'), 'error' => ''];
callbackRequest($pending['state'], ['projectId' => $projectB, 'authorizationCode' => $code]);
$logFrom = count($GLOBALS['paymenthoodTestLog']);
expectSame('a reconnect whose start\'s host is not known leaves the old shops\' events and keys', [['notice' => 'connected', 'warnings' => true],
    [['POST', ''], ['GET', 'ph_live_KEY.a'], ['GET', 'ph_sandbox_KEY.a'], ['PUT', 'ph_live_KEY.b'], ['PUT', 'ph_sandbox_KEY.b']],
    ['live' => 'no_request_host', 'sandbox' => 'no_request_host']],
    [paymenthoodconnect_callback($admin, $paymentHood), $paymentHood->methodsAndKeys(),
        array_map(function ($line) { return $line['reason'] ?? null; }, array_column(logLines('connect_key_retirement', $logFrom), null, 'app'))]);
$warningPages .= page(['paymenthood_notice' => 'connected', 'paymenthood_warnings' => '1']);

// Connected to B. The same shops again, with new keys, where a copy of the store took the live shop's events.
ageWarnings();
$paymentHood = new FakePaymentHood();
$paymentHood->subscriptionReplies['app-b'] = FakePaymentHood::subscription($elsewhere);
$pending = startConnect($admin)['pending'];
$paymentHood->connectReply = ['httpCode' => 200, 'body' => json_encode($newKeys), 'error' => ''];
callbackRequest($pending['state'], ['projectId' => $projectB, 'authorizationCode' => $code]);
$logFrom = count($GLOBALS['paymenthoodTestLog']);
expectSame('a connect to the same shops again, whose live shop\'s events another site gets, keeps that old key, which the site pays with, '
    . 'and says so; the new subscriptions are set after the reads', [['notice' => 'connected', 'warnings' => true], [
        ['POST', ''], ['GET', 'ph_live_KEY.b'], ['GET', 'ph_sandbox_KEY.b'], ['DELETE', 'ph_sandbox_KEY.b'],
        ['PUT', 'ph_live_KEY.b2'], ['PUT', 'ph_sandbox_KEY.b2'],
    ], ['live' => 'another_address', 'sandbox' => null]],
    [paymenthoodconnect_callback($admin, $paymentHood), $paymentHood->methodsAndKeys(),
        array_map(function ($line) { return $line['reason'] ?? null; }, array_column(logLines('connect_key_retirement', $logFrom), null, 'app'))]);
$warningPages .= page(['paymenthood_notice' => 'connected', 'paymenthood_warnings' => '1']);
connectWith(new FakePaymentHood(), $projectA, 'a');

echo "-- a disconnect of keys in the other app's slot, or without their app\n";

/** Puts this connection, and only it, in the gateway's settings. */
function storeSettings(array $settings): void
{
    Capsule::$tables['tblpaymentgateways'] = [];
    foreach (array_merge(['name' => 'PaymentHood', 'type' => 'Invoices', 'visible' => 'on', 'activated' => '1', 'IsSandboxActivated' => ''],
        $settings) as $setting => $value) {
        Capsule::table('tblpaymentgateways')->insert(['gateway' => 'paymenthood', 'setting' => $setting, 'value' => $value]);
    }
}

// A sandbox key in the live app's slot, its shop known; a live key in the sandbox app's slot, with no app id.
storeSettings(['projectId' => $projectA, 'LiveAppId' => 'app-d', 'LiveAppToken' => 'ph_sandbox_KEY.d', 'LiveShopId' => shopId('sandbox', 'd'),
    'SandboxAppToken' => 'ph_live_KEY.d', 'SandboxShopId' => shopId('live', 'd'), 'webhookToken' => str_repeat('2f', 32)]);
array_push($secrets, 'ph_sandbox_KEY.d', 'ph_live_KEY.d', str_repeat('2f', 32));
ageWarnings();
$paymentHood = new FakePaymentHood();
$paymentHood->keyReplies['ph_sandbox_KEY.d'] = ['httpCode' => 500, 'body' => '', 'error' => ''];
$logFrom = count($GLOBALS['paymenthoodTestLog']);
request('POST', [], ['paymenthood_action' => 'disconnect', 'token' => $csrf]);
expectSame('every shop key the store holds is sent to be retired, whatever slot it sits in, under its slot\'s app id; a key with no app id '
    . 'reads, ends and retires nothing, as the merchant API names the app in its path',
    [['notice' => 'disconnected', 'warnings' => true], [['GET', 'ph_sandbox_KEY.d'], ['PUT', 'ph_sandbox_KEY.d'], ['DELETE', 'ph_sandbox_KEY.d']]],
    [paymenthoodconnect_disconnect($admin, $paymentHood), $paymentHood->methodsAndKeys()]);
$warningPage = page(['paymenthood_notice' => 'disconnected', 'paymenthood_warnings' => '1']);
$warningPages .= $warningPage;
expectSame('each warning is labelled by its key\'s own mode, and the one of a key with no app id, left with its shop\'s events, links to the '
    . 'console\'s apps', [
    ['key', 'sandbox', keyWarning('Sandbox'), 'https://console.paymenthood.com/apps/app-d/shops/' . shopId('sandbox', 'd')],
    ['left', 'live', leftWords('Live', 'no_app_id'), 'https://console.paymenthood.com/apps'],
], warnings($warningPage));
expectSame('and the module log names each key by its own mode', [['sandbox', 'app-d', 'not_retired', 'unexpected_status'], ['live', '', 'not_sent', 'no_app_id']],
    array_map(function ($line) { return [$line['app'], $line['appId'], $line['result'], $line['reason'] ?? null]; }, retirements($logFrom)));

// A shop key in the live app's slot, and a token of PaymentHood's earlier API in the sandbox app's.
storeSettings(['projectId' => $projectA, 'LiveAppId' => 'app-e', 'LiveAppToken' => 'ph_live_KEY.e', 'LiveShopId' => shopId('live', 'e'),
    'SandboxAppId' => 'app-e_sandbox', 'SandboxAppToken' => 'EARLYKEY.e', 'webhookToken' => str_repeat('3e', 32)]);
array_push($secrets, 'ph_live_KEY.e', 'EARLYKEY.e', str_repeat('3e', 32));
ageWarnings();
$paymentHood = new FakePaymentHood();
$firstCallAt = null;
$paymentHood->onCall = function () use (&$firstCallAt) {
    if ($firstCallAt === null) {
        $firstCallAt = count($GLOBALS['paymenthoodTestLog']);
    }
};
$logFrom = count($GLOBALS['paymenthoodTestLog']);
request('POST', [], ['paymenthood_action' => 'disconnect', 'token' => $csrf]);
paymenthoodconnect_disconnect($admin, $paymentHood);
$beforeFirstCall = array_values(array_filter(array_slice($GLOBALS['paymenthoodTestLog'], $logFrom, (int) $firstCallAt - $logFrom),
    function ($entry) { return $entry['action'] === 'disconnect_key_retirement'; }));
expectSame('every key\'s form is checked before any call is made: the earlier API token\'s line is written before the first call',
    [['sandbox', 'not_sent']], array_map(function ($entry) { return [$entry['request']['app'], $entry['response']['result']]; }, $beforeFirstCall));

// A store connected by a version before 1.5.0 holds tokens of PaymentHood's earlier API, which it takes no more.
ageWarnings();
Capsule::$tables['tblpaymentgateways'] = [];
foreach (['name' => 'PaymentHood', 'type' => 'Invoices', 'activated' => '1', 'IsSandboxActivated' => '', 'projectId' => $projectA,
    'LiveAppId' => 'early-app', 'LiveAppToken' => 'EARLYKEY.live', 'SandboxAppId' => 'early-app_sandbox', 'SandboxAppToken' => 'EARLYKEY.sandbox',
    'webhookToken' => str_repeat('1e', 32)] as $setting => $value) {
    Capsule::table('tblpaymentgateways')->insert(['gateway' => 'paymenthood', 'setting' => $setting, 'value' => $value]);
}
array_push($secrets, 'EARLYKEY.live', 'EARLYKEY.sandbox', str_repeat('1e', 32));
$paymentHood = new FakePaymentHood();
$logFrom = count($GLOBALS['paymenthoodTestLog']);
request('POST', [], ['paymenthood_action' => 'disconnect', 'token' => $csrf]);
expectSame('a token of the earlier API is not sent: the store is disconnected, with no warning', [['notice' => 'disconnected'], [], '0'],
    [paymenthoodconnect_disconnect($admin, $paymentHood), $paymentHood->requests, Capsule::setting('activated')]);
expectSame('and the module log says why for each app', [
    ['adminId' => $admin, 'app' => 'live', 'appId' => 'early-app', 'shopId' => '', 'result' => 'not_sent', 'reason' => 'outdated_key'],
    ['adminId' => $admin, 'app' => 'sandbox', 'appId' => 'early-app_sandbox', 'shopId' => '', 'result' => 'not_sent', 'reason' => 'outdated_key'],
], retirements($logFrom));

echo "-- a shop that an earlier version activated, after the update\n";

// What the old activation left in tblpaymentgateways (1.3.0), in a shop that went live since. No project name.
$oldWebhookToken = str_repeat('0f', 32);
$activatedByOldVersion = [
    'name' => 'PaymentHood',
    'type' => 'Invoices',
    'visible' => 'on',
    'checkoutMessage' => 'Pay with PaymentHood',
    'SandboxAppId' => 'old-app_sandbox',
    'SandboxAppToken' => 'OLDKEY.sandbox',
    'SandboxWebhookSigningSecret' => 'whsec_old_sandbox',
    'LiveAppId' => 'old-app',
    'LiveAppToken' => 'OLDKEY.live',
    'LiveWebhookSigningSecret' => 'whsec_old_live',
    'activated' => '1',
    'IsSandboxActivated' => '',
    'projectId' => $projectA,
    'webhookToken' => $oldWebhookToken,
];
array_push($secrets, 'OLDKEY.sandbox', 'OLDKEY.live', 'whsec_old_sandbox', 'whsec_old_live', $oldWebhookToken);
Capsule::$tables['tblpaymentgateways'] = [];
foreach ($activatedByOldVersion as $setting => $value) {
    Capsule::table('tblpaymentgateways')->insert(['gateway' => 'paymenthood', 'setting' => $setting, 'value' => $value]);
}

$credentials = PaymentHoodHandler::getGatewayCredentials();
expectSame('its connection is read as it is, the live app in live mode',
    ['old-app', 'OLDKEY.live', $oldWebhookToken, false],
    [$credentials['appId'], $credentials['token'], $credentials['webhookToken'], $credentials['useSandbox']]);
expectSame('it counts as connected, by its project id alone, and is to connect again, as PaymentHood takes its tokens no more', [
    'connected' => true,
    'earlierVersion' => true,
    'projectId' => $projectA,
    'projectName' => '',
    'liveAppId' => 'old-app',
    'sandboxAppId' => 'old-app_sandbox',
], PaymentHoodHandler::getConnection());

$updatedPage = page();
$updatedSettingsPage = paymenthood_getConnectionStatus();
expectTrue('the pages show the project id in place of the name that is not known',
    strpos($updatedPage, 'Connected to project ' . $projectA) !== false && strpos($updatedPage, 'paymenthood-project-name') === false
    && strpos($updatedSettingsPage, 'Connected to project ' . $projectA) !== false
    && strpos($updatedPage, '<code data-testid="paymenthood-live-app-id">old-app</code>') !== false);
expectTrue('and both say to connect again',
    strpos($updatedPage, 'data-testid="paymenthood-connect-again"') !== false
    && strpos($updatedSettingsPage, 'data-testid="paymenthood-connect-again"') !== false);
expectTrue('and offer to connect to another project and to disconnect, and say the shop is live',
    strpos($updatedPage, 'Connect to another project</button>') !== false && strpos($updatedPage, 'paymenthood-disconnect') !== false
    && strpos($updatedPage, '<td data-testid="paymenthood-mode">Live</td>') !== false);
expectSame('showing them changes nothing that is stored', sorted($activatedByOldVersion), Capsule::settings());

Capsule::table('tblpaymentgateways')->where('setting', 'IsSandboxActivated')->update(['value' => 'on']);
$credentials = PaymentHoodHandler::getGatewayCredentials();
expectSame('a shop that was in sandbox mode goes on in sandbox mode, with its sandbox app',
    ['old-app_sandbox', 'OLDKEY.sandbox', true], [$credentials['appId'], $credentials['token'], $credentials['useSandbox']]);
Capsule::table('tblpaymentgateways')->where('setting', 'IsSandboxActivated')->update(['value' => '']);

Capsule::table('tblpaymentgateways')->where('setting', 'projectId')->delete();
$withoutProjectId = page();
expectTrue('a shop from before the project id was stored is connected too, and is told how to see its project',
    strpos($withoutProjectId, 'Connected to a PaymentHood project') !== false
    && strpos($withoutProjectId, 'data-testid="paymenthood-project-id-unknown"') !== false);
Capsule::table('tblpaymentgateways')->insert(['gateway' => 'paymenthood', 'setting' => 'projectId', 'value' => $projectA]);

$paymentHood = new FakePaymentHood();
$pending = startConnect($admin)['pending'];
$paymentHood->connectReply = ['httpCode' => 200, 'body' => connectionAnswer($projectA, 'My shop', 'a'), 'error' => ''];
callbackRequest($pending['state'], ['projectId' => $projectA, 'authorizationCode' => $code]);
$logFrom = count($GLOBALS['paymenthoodTestLog']);
expectSame('connecting it again to its project works', ['notice' => 'connected'], paymenthoodconnect_callback($admin, $paymentHood));
expectSame('and no token of the earlier API is sent to be retired, nor to end a shop\'s events: the exchange and the new subscriptions alone',
    [['POST', ''], ['PUT', 'ph_live_KEY.a'], ['PUT', 'ph_sandbox_KEY.a']], $paymentHood->methodsAndKeys());
expectSame('the module log says why each old token was not sent', [['not_sent', 'outdated_key'], ['not_sent', 'outdated_key']],
    array_map(function ($line) { return [$line['result'], $line['reason'] ?? null]; }, logLines('connect_key_retirement', $logFrom)));
expectSame('it stays live, keeps the webhook token its apps know, and now has its project\'s name and shop keys',
    ['', $oldWebhookToken, 'My shop', 'ph_live_KEY.a'],
    [Capsule::setting('IsSandboxActivated'), Capsule::setting('webhookToken'), Capsule::setting('projectName'), Capsule::setting('LiveAppToken')]);
expectSame('and what else it had set is still there', 'Pay with PaymentHood', Capsule::setting('checkoutMessage'));
expectSame('and its pages no longer ask to connect again', false, PaymentHoodHandler::getConnection()['earlierVersion']);

echo "-- a PaymentHood that answers tokens of its earlier API\n";

$paymentHood = new FakePaymentHood();
$pending = startConnect($admin)['pending'];
$paymentHood->connectReply = ['httpCode' => 200, 'body' => connectionAnswer($projectA, 'My shop', 'a', true), 'error' => ''];
array_push($secrets, 'KEY.live.a', 'KEY.sandbox.a');
$beforeEarlierAnswer = Capsule::settings();
callbackRequest($pending['state'], ['projectId' => $projectA, 'authorizationCode' => $code]);
expectSame('the answer is refused as incomplete', ['notice' => 'incomplete_answer'], paymenthoodconnect_callback($admin, $paymentHood));
expectSame('and nothing that was stored changes, and nothing is subscribed', [$beforeEarlierAnswer, 0],
    [Capsule::settings(), $paymentHood->count('/event-subscription')]);

echo "-- how a call to PaymentHood is sent\n";

// The calls above went to a stand-in; these are the options cURL is given for the real ones.
if (!method_exists('PaymentHoodConnection', 'curlOptions')) {
    expectTrue('the options of a call can be read (PaymentHoodConnection::curlOptions())', false);
} else {
    $options = PaymentHoodConnection::curlOptions('DELETE', ['Authorization: Bearer k', 'Accept: application/json'], '');
    expectSame('a call that carries a key follows no redirect, and gives up after 10 seconds to connect and 30 in all',
        ['DELETE', false, 10, 30, ['Authorization: Bearer k', 'Accept: application/json']],
        [$options[CURLOPT_CUSTOMREQUEST] ?? null, $options[CURLOPT_FOLLOWLOCATION] ?? null, $options[CURLOPT_CONNECTTIMEOUT] ?? null,
            $options[CURLOPT_TIMEOUT] ?? null, $options[CURLOPT_HTTPHEADER] ?? null]);
    expectTrue('a call without a body sends none, not an empty form', !array_key_exists(CURLOPT_POSTFIELDS, $options));
    expectSame('a call with a body sends it', '{"a":1}', PaymentHoodConnection::curlOptions('POST', [], '{"a":1}')[CURLOPT_POSTFIELDS] ?? null);
    $retireOptions = PaymentHoodConnection::curlOptions('DELETE', [], '', 10);
    expectSame('a call given 10 seconds gives up after 10, to connect and in all', [10, 10],
        [$retireOptions[CURLOPT_CONNECTTIMEOUT] ?? null, $retireOptions[CURLOPT_TIMEOUT] ?? null]);
}

echo "-- the source\n";

$root = dirname(__DIR__);
$reachesConnectCode = [];
$oldFlow = [];
$otherProjectCalls = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
    $path = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
    if (substr($path, -4) !== '.php' || preg_match('~^(includes|modules)/~', $path) !== 1) {
        continue;
    }

    $source = (string) file_get_contents($file->getPathname());
    $isAddon = strpos($path, 'modules/addons/paymenthoodconnect/') === 0;

    // Outside the addon: no file loads or calls the connect code, and none reads what a callback or an action carries.
    if (!$isAddon && preg_match(
        '/PaymentHoodConnection|paymenthoodconnection\.php|paymenthoodconnect\.php|paymenthoodconnect_'
        . '|\$_(GET|POST|REQUEST)\s*\[\s*[\'"](projectId|authorizationCode|paymenthood_state|paymenthood_action)[\'"]/',
        $source
    ) === 1) {
        $reachesConnectCode[] = $path;
    }

    if (preg_match('~grantAuthorization|auth/signin|handleActivationReturn~', $source) === 1) {
        $oldFlow[] = $path;
    }

    // The projects API is called in one place, and only for .../connections.
    foreach (preg_split('/\R/', $source) as $line) {
        if (strpos($line, '/projects/') !== false && (!$isAddon || strpos($line, '/connections') === false)) {
            $otherProjectCalls[] = $path;
        }
    }
}
expectSame('no file outside the addon loads or calls the connect code, or reads what a callback carries', [], $reachesConnectCode);
expectSame('nothing of the old flow is left in any file', [], $oldFlow);
expectSame('the projects API is called for /connections only, and by the addon only', [], $otherProjectCalls);

echo "-- what was logged, and shown\n";

$log = (string) json_encode($GLOBALS['paymenthoodTestLog']);
$shown = $notConnectedPage . $connectedPage . $settingsPage . $disconnectedPage . $retiredPage . $warningPages . $updatedPage
    . $updatedSettingsPage . $withoutProjectId;
$leaked = [];
foreach (array_unique($secrets) as $secret) {
    if (strpos($log, $secret) !== false || strpos($shown, $secret) !== false) {
        $leaked[] = $secret;
    }
}
expectTrue('there were secrets to look for', count(array_unique($secrets)) > 30);
expectSame('no state, verifier, code, key, signing secret or webhook token is in the module log or on a page', [], $leaked);
expectTrue('the module log names no callback address', strpos($log, 'paymenthood_state') === false && strpos($log, 'authorizationCode=') === false);
expectSame('nor an answer\'s type name, nor a transport\'s error: a retirement\'s line says its status and a reason of the plugin\'s own', [],
    array_values(array_filter(['AuthenticationException', 'InvalidOperationException', $unreachable],
        function ($text) use ($log) { return strpos($log, $text) !== false; })));
$actions = array_count_values(array_column($GLOBALS['paymenthoodTestLog'], 'action'));
expectSame('the module log does tell what happened: forty-nine connects, twenty-six disconnects, and one disconnect that kept a newer connection',
    [49, 26, 1], [$actions['connect_completed'] ?? 0, $actions['connect_disconnected'] ?? 0, $actions['connect_disconnect_superseded'] ?? 0]);
expectTrue('and every start and every refusal', ($actions['connect_started'] ?? 0) > 10 && ($actions['connect_refused'] ?? 0) > 10);

// Every reason an action can end with has words for the admin: the ones that were logged above, and the ones
// PaymentHood's refusals map to.
$reasons = ['connected', 'connected_events_failed', 'connected_events_failed_live',
    'connected_events_failed_sandbox', 'disconnected', 'disconnect_superseded', 'disconnect_failed'];
foreach ($GLOBALS['paymenthoodTestLog'] as $entry) {
    if ($entry['action'] === 'connect_refused') {
        $reasons[] = $entry['response']['reason'];
    }
}
foreach ([[401, ''], [403, ''], [400, '{"code":"projectClosed"}'], [500, '']] as [$httpCode, $body]) {
    $reasons[] = PaymentHoodConnection::failureNotice($httpCode, $body);
}
expectSame('every result of an action has a notice to show', [],
    array_values(array_diff(array_unique($reasons), array_keys(paymenthoodconnect_notices()))));
expectTrue('and the refusals were of many kinds', count(array_unique($reasons)) >= 18);

echo "-- once the page has begun to print\n";

// From here on headers count as sent, as on a page whose output has started.
ob_end_flush();
flush();
expectSame('a connect cannot be started when the browser cannot be sent on, and makes no pending connect',
    [['notice' => 'cannot_start'], null], array_values(startConnect($admin)));
request('POST', ['module' => 'paymenthoodconnect'], ['paymenthood_action' => 'disconnect', 'token' => 'wrong']);
ob_start();
paymenthoodconnect_output([]);
$inPlace = (string) ob_get_clean();
// In the script the address is a JavaScript string, where its "&" is written as an escape.
$cleanAddress = '"addonmodules.php?module=paymenthoodconnect' . chr(92) . 'u0026paymenthood_notice=invalid_token"';
expectTrue('an action\'s answer is then shown in place, and the address bar is cleaned',
    strpos($inPlace, 'history.replaceState(null, "", ' . $cleanAddress . ')') !== false
    && strpos($inPlace, 'The security token of the form was missing') !== false);
expectSame('and the refused disconnect removed nothing', $projectA, Capsule::setting('projectId'));

// The connect names WHMCS's default currency, in which the console adds the Test provider to the sandbox app; a code that is
// no three letters, or no default currency, sends none.
$hadCurrencies = Capsule::$tables['tblcurrencies'] ?? null;
foreach (['EUR' => 'EUR', 'gbp' => 'GBP', 'EURO' => null, null => null] as $default => $sent) {
    Capsule::$tables['tblcurrencies'] = $default === '' ? [] : [
        1 => (object) ['id' => 1, 'code' => 'USD', 'default' => 0],
        2 => (object) ['id' => 2, 'code' => (string) $default, 'default' => 1],
    ];
    parse_str((string) parse_url(PaymentHoodConnection::buildConsoleConnectUrl('https://shop.example.com/whmcs/admin/x', 'challenge',
        PaymentHoodConnection::defaultCurrency()), PHP_URL_QUERY), $consoleQuery);
    expectSame(sprintf('a WHMCS whose default currency is "%s" sends %s', (string) $default, $sent ?? 'none'), $sent,
        $consoleQuery['currency'] ?? null);
}
if ($hadCurrencies === null) {
    unset(Capsule::$tables['tblcurrencies']);
} else {
    Capsule::$tables['tblcurrencies'] = $hadCurrencies;
}

// The session these checks ran in is not left behind in the temporary folder.
if (session_status() === PHP_SESSION_ACTIVE) {
    session_destroy();
}

echo $failures === 0 ? "\nAll checks passed.\n" : "\n$failures check(s) failed.\n";
exit($failures === 0 ? 0 : 1);
