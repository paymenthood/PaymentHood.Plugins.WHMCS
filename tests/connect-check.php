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
function request(string $method, array $get = [], array $post = []): void
{
    $_SERVER['REQUEST_METHOD'] = $method;
    $_GET = $get;
    $_POST = $post;
}

/** An app's key as a connect answers it: a v2 key ("ph_..."), or a version 1 token, as PaymentHood gave before 1.5.0. */
function appKey(string $kind, string $tag, int $apiVersion = 2): string
{
    return $apiVersion === 2 ? "ph_{$kind}_KEY.$tag" : "KEY.$kind.$tag";
}

/** The id of a project's shop in one of its apps. */
function shopId(string $kind, string $tag): string
{
    return str_repeat($tag, 8) . ($kind === 'live' ? '-1111-4111-8111-' : '-2222-4222-8222-') . str_repeat($tag, 12);
}

/** The answer of POST /api/projects/{id}/connections for a project, as the API sends it. */
function connectionAnswer(string $projectId, string $projectName, string $tag, int $apiVersion = 2): string
{
    $apps = [];
    foreach (['live' => "app-$tag", 'sandbox' => "app-{$tag}_sandbox"] as $kind => $appId) {
        $key = appKey($kind, $tag, $apiVersion);
        $apps[] = [
            'appId' => $appId,
            'shopId' => shopId($kind, $tag),
            'authorizationCode' => $key,
            'apiKey' => $apiVersion === 2 ? $key : null,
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

    /** @var array[] What the session held as the pending connect while .../connections was being called. */
    public $pendingDuringConnect = [];

    public function __invoke(string $method, string $url, array $headers, string $body): array
    {
        $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];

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
        return $this->appReplies[$appId] ?? ['httpCode' => 200, 'body' => '{}', 'error' => ''];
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
}

/** Starts a connect as the admin; gives the action's result and the pending connect it left in the session. */
function startConnect(int $adminId): array
{
    global $secrets;

    request('POST', [], ['token' => $GLOBALS['paymenthoodTestCsrfToken'], 'paymenthood_action' => 'connect']);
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
expectSame('a complete answer of v2 keys is taken whole, with each key\'s shop', [
    'projectId' => $projectA,
    'projectName' => 'My shop',
    'live' => ['appId' => 'app-a', 'token' => 'ph_live_KEY.a', 'shopId' => shopId('live', 'a'), 'signingSecret' => 'whsec_live_a'],
    'sandbox' => ['appId' => 'app-a_sandbox', 'token' => 'ph_sandbox_KEY.a', 'shopId' => shopId('sandbox', 'a'), 'signingSecret' => 'whsec_sandbox_a'],
], PaymentHoodConnection::parseConnection($answer, $projectA));

expectSame('an answer of version 1 tokens is refused, as PaymentHood takes them no more', null,
    PaymentHoodConnection::parseConnection(json_decode(connectionAnswer($projectA, 'My shop', 'a', 1), true), $projectA));

$pascal = ['ProjectId' => strtoupper($projectA), 'ProjectName' => 'P', 'Apps' => [
    ['AppId' => 'l', 'AuthorizationCode' => 'ph_live_kl', 'IsSandbox' => false, 'ShopId' => strtoupper(shopId('live', 'a')),
        'WebhookSigningSecret' => 'whsec_l'],
    ['AppId' => 's', 'AuthorizationCode' => 'ph_sandbox_ks', 'IsSandbox' => true, 'ShopId' => shopId('sandbox', 'a'),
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
expectSame('an app without a key is refused', null, $broken(function (&$a) { unset($a['apps'][1]['authorizationCode']); }));
expectSame('an app with an empty key is refused', null, $broken(function (&$a) { $a['apps'][1]['authorizationCode'] = ''; }));
expectSame('an app whose kind is not said is refused', null, $broken(function (&$a) { unset($a['apps'][0]['isSandbox']); }));
expectSame('an app whose kind is a word, not true or false, is refused', null,
    $broken(function (&$a) { $a['apps'][0]['isSandbox'] = 'false'; }));
expectSame('one app given as both the live and the sandbox one is refused', null,
    $broken(function (&$a) { $a['apps'][1]['appId'] = $a['apps'][0]['appId']; }));
expectSame('a key that would add a header is refused', null,
    $broken(function (&$a) { $a['apps'][0]['authorizationCode'] = "k\r\nX-Injected: 1"; }));
expectSame('a key without its shop is refused, as its events could not be subscribed', null,
    $broken(function (&$a) { unset($a['apps'][1]['shopId']); }));
expectSame('a key whose shop is not a GUID is refused', null, $broken(function (&$a) { $a['apps'][0]['shopId'] = 'shop/../x'; }));
expectSame('a key without its signing secret is refused, as no event of its shop could be checked', null,
    $broken(function (&$a) { $a['apps'][0]['webhookSigningSecret'] = ''; }));
expectSame('a sandbox key given for the live app is refused', null,
    $broken(function (&$a) { $a['apps'][0]['authorizationCode'] = 'ph_sandbox_KEY.a'; }));
expectSame('so is a live key for the sandbox app', null,
    $broken(function (&$a) { $a['apps'][1]['authorizationCode'] = 'ph_live_KEY.a'; }));
expectSame('and a key that is its prefix alone', null, $broken(function (&$a) { $a['apps'][1]['authorizationCode'] = 'ph_sandbox_'; }));
expectSame('a version 1 token beside a key is refused', null,
    $broken(function (&$a) { $a['apps'][1]['authorizationCode'] = 'KEY.sandbox.a'; }));

expectSame('401 is a code that ran out', 'code_expired', PaymentHoodConnection::failureNotice(401, ''));
expectSame('403 is a code that was refused', 'code_refused', PaymentHoodConnection::failureNotice(403, ''));
expectSame('400 with ProjectClosedException is a closed project', 'project_closed',
    PaymentHoodConnection::failureNotice(400, '{"typeName":"PaymentHood.Services.Exceptions.ProjectClosedException","message":"closed"}'));
expectSame('another 400 is a failure', 'connect_failed', PaymentHoodConnection::failureNotice(400, '{"typeName":"Other"}'));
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
expectTrue('keys (v2\'s apiKey too), signing secrets and a verifier are blanked, whatever the case of the name',
    strpos($redacted, 'KEY.') === false && strpos($redacted, 'whsec_') === false && strpos($redacted, 'v\"x') === false
    && strpos($redacted, '"projectName":"My shop"') !== false);
$subscriptionJson = '{"url":"https://shop.example.com/x","authorizationHeaderScheme":"Bearer","authorizationHeaderParameter":"0123456789abcdef"}';
expectTrue('so is the token of a v2 event subscription',
    strpos(PaymentHoodHandler::redactSecrets($subscriptionJson), '0123456789abcdef') === false);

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
expectSame('nothing but these three parameters is sent, the third asking for keys of the merchant API v2: no projectId, no grantAuthorization',
    [['returnUrl', 'codeChallenge', 'apiVersion'], '2'], [array_keys($consoleQuery), $consoleQuery['apiVersion'] ?? null]);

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
$paymentHood->connectReply = ['httpCode' => 403, 'body' => '{"typeName":"UnauthorizedAccessException"}', 'error' => ''];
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
expectSame('the call is POST /api/projects/{projectId}/connections on the console API',
    ['POST', 'https://console-api.paymenthood.com/api/projects/' . $projectA . '/connections'], [$call['method'], $call['url']]);
expectSame('with the console\'s code as the bearer token',
    ['Authorization: Bearer ' . $code, 'Content-Type: application/json', 'Accept: application/json'], $call['headers']);
expectSame('and the verifier and the API version asked for as its body', ['codeVerifier' => $pending['codeVerifier'], 'apiVersion' => 2],
    json_decode($call['body'], true));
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

$toLive = $paymentHood->to('/apps/app-a/shops/' . shopId('live', 'a') . '/event-subscription');
$toSandbox = $paymentHood->to('/apps/app-a_sandbox/shops/' . shopId('sandbox', 'a') . '/event-subscription');
expectSame('each shop is subscribed to its events with its app\'s key, the callback\'s address and the webhook token: the live app\'s',
    ['PUT', 'https://console-api.paymenthood.com/api/apps/app-a/shops/' . shopId('live', 'a') . '/event-subscription',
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
expectSame('the gateway now pays with the sandbox app of that project, by its v2 key',
    ['app-a_sandbox', 'ph_sandbox_KEY.a', $webhookTokenA, true, true],
    [$credentials['appId'], $credentials['token'], $credentials['webhookToken'], $credentials['useSandbox'], PaymentHoodV2::isKey($credentials['token'])]);
expectSame('and checks each app\'s events with its signing secret', ['whsec_live_a', 'whsec_sandbox_a'],
    array_column(PaymentHoodV2::connection()['apps'], 'signingSecret'));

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

$pending = startConnect($admin)['pending'];
$paymentHood->connectReply = ['httpCode' => 200, 'body' => connectionAnswer($projectB, 'Other shop', 'b'), 'error' => ''];
Capsule::$failOnSetting = 'SandboxAppToken';
callbackRequest($pending['state'], ['projectId' => $projectB, 'authorizationCode' => $code]);
expectSame('a database that fails halfway stores nothing', ['notice' => 'store_failed'], paymenthoodconnect_callback($admin, $paymentHood));
expectSame('and the project that was connected stays as it was, whole', $connectedToA, Capsule::settings());
expectSame('and no app is told anything', 0, $paymentHood->count('/apps/'));
Capsule::$failOnSetting = null;

echo "-- a connect to another project\n";

// The shop went live since its first connect.
Capsule::table('tblpaymentgateways')->where('setting', 'IsSandboxActivated')->update(['value' => '']);
$paymentHood = new FakePaymentHood();
$paymentHood->appReplies['app-b'] = ['httpCode' => 500, 'error' => '',
    'body' => '{"status":500,"code":"internalError","url":"x","authorizationHeaderParameter":"' . $webhookTokenA . '"}'];
$pending = startConnect($admin)['pending'];
$paymentHood->connectReply = ['httpCode' => 200, 'body' => connectionAnswer($projectB, 'Other shop', 'b'), 'error' => ''];
callbackRequest($pending['state'], ['projectId' => $projectB, 'authorizationCode' => $code]);
expectSame('it connects, and says which app\'s shop could not be subscribed to its events', ['notice' => 'connected_events_failed_live'],
    paymenthoodconnect_callback($admin, $paymentHood));

$webhookTokenB = (string) Capsule::setting('webhookToken');
$secrets[] = $webhookTokenB;
expectTrue('the new project gets a webhook token of its own', $webhookTokenB !== $webhookTokenA && preg_match('/\A[0-9a-f]{64}\z/', $webhookTokenB) === 1);
$sentOldToken = false;
foreach ($paymentHood->requests as $made) {
    $sentOldToken = $sentOldToken || strpos($made['body'], $webhookTokenA) !== false;
}
expectTrue('the first project\'s webhook token is sent to no app of the second', !$sentOldToken && $paymentHood->count('/apps/') === 2);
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
request('POST', [], ['paymenthood_action' => 'disconnect']);
expectSame('without WHMCS\'s token it is refused', ['notice' => 'invalid_token'], paymenthoodconnect_disconnect($admin));
expectSame('and removes nothing', $connectedToB, Capsule::settings());

startConnect($admin);
request('POST', [], ['paymenthood_action' => 'disconnect', 'token' => $csrf]);
expectSame('with it, the shop is disconnected', ['notice' => 'disconnected'], paymenthoodconnect_disconnect($admin));
expectSame('the project, the apps, the keys, the signing secrets and the webhook token are gone', [],
    array_intersect_key(Capsule::settings(), $connectionSettings));
expectSame('the shop is no longer connected, and its mode is as it was', ['0', ''],
    [Capsule::setting('activated'), Capsule::setting('IsSandboxActivated')]);
expectSame('a connect that was started is not waiting any more', null, PaymentHoodConnection::readPendingConnect());
$credentials = PaymentHoodHandler::getGatewayCredentials();
expectSame('the gateway has nothing to pay with', [null, null, null], [$credentials['appId'], $credentials['token'], $credentials['webhookToken']]);
expectSame('and no signing secret', ['', ''], array_column(PaymentHoodV2::connection()['apps'], 'signingSecret'));

$disconnectedPage = page(['paymenthood_notice' => 'connected']);
expectTrue('the page says that nothing is connected, whatever notice a link names',
    strpos($disconnectedPage, 'data-testid="paymenthood-not-connected"') !== false && strpos($disconnectedPage, 'paymenthood-notice') === false);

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
expectSame('connecting it again to its project works', ['notice' => 'connected'], paymenthoodconnect_callback($admin, $paymentHood));
expectSame('it stays live, keeps the webhook token its apps know, and now has its project\'s name and v2 keys',
    ['', $oldWebhookToken, 'My shop', 'ph_live_KEY.a'],
    [Capsule::setting('IsSandboxActivated'), Capsule::setting('webhookToken'), Capsule::setting('projectName'), Capsule::setting('LiveAppToken')]);
expectSame('and what else it had set is still there', 'Pay with PaymentHood', Capsule::setting('checkoutMessage'));
expectSame('and its pages no longer ask to connect again', false, PaymentHoodHandler::getConnection()['earlierVersion']);

echo "-- a PaymentHood that answers version 1 tokens\n";

$paymentHood = new FakePaymentHood();
$pending = startConnect($admin)['pending'];
$paymentHood->connectReply = ['httpCode' => 200, 'body' => connectionAnswer($projectA, 'My shop', 'a', 1), 'error' => ''];
array_push($secrets, 'KEY.live.a', 'KEY.sandbox.a');
$beforeV1Answer = Capsule::settings();
callbackRequest($pending['state'], ['projectId' => $projectA, 'authorizationCode' => $code]);
expectSame('the answer is refused as incomplete', ['notice' => 'incomplete_answer'], paymenthoodconnect_callback($admin, $paymentHood));
expectSame('and nothing that was stored changes, and nothing is subscribed', [$beforeV1Answer, 0],
    [Capsule::settings(), $paymentHood->count('/event-subscription')]);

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
$shown = $notConnectedPage . $connectedPage . $settingsPage . $disconnectedPage . $updatedPage . $updatedSettingsPage . $withoutProjectId;
$leaked = [];
foreach (array_unique($secrets) as $secret) {
    if (strpos($log, $secret) !== false || strpos($shown, $secret) !== false) {
        $leaked[] = $secret;
    }
}
expectTrue('there were secrets to look for', count(array_unique($secrets)) > 30);
expectSame('no state, verifier, code, key, signing secret or webhook token is in the module log or on a page', [], $leaked);
expectTrue('the module log names no callback address', strpos($log, 'paymenthood_state') === false && strpos($log, 'authorizationCode=') === false);
$actions = array_count_values(array_column($GLOBALS['paymenthoodTestLog'], 'action'));
expectSame('the module log does tell what happened: seven connects, one disconnect',
    [7, 1], [$actions['connect_completed'] ?? 0, $actions['connect_disconnected'] ?? 0]);
expectTrue('and every start and every refusal', ($actions['connect_started'] ?? 0) > 10 && ($actions['connect_refused'] ?? 0) > 10);

// Every reason an action can end with has words for the admin: the ones that were logged above, and the ones
// PaymentHood's refusals map to.
$reasons = ['connected', 'connected_events_failed', 'connected_events_failed_live',
    'connected_events_failed_sandbox', 'disconnected', 'disconnect_failed'];
foreach ($GLOBALS['paymenthoodTestLog'] as $entry) {
    if ($entry['action'] === 'connect_refused') {
        $reasons[] = $entry['response']['reason'];
    }
}
foreach ([[401, ''], [403, ''], [400, 'ProjectClosedException'], [500, '']] as [$httpCode, $body]) {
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
