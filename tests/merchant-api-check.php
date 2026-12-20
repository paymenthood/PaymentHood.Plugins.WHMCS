<?php
// Plain-PHP checks for the merchant API calls the store makes: the payment start and its checkout session, the renewal,
// the refund, the app's status and the checkout's ways to pay; and a store that still holds a token of PaymentHood's
// earlier API (a connection made before 1.5.0, which PaymentHood no longer takes) calls nothing, and tells its admins to
// connect again. No WHMCS and no network: tests/support/fake-whmcs.php, and PaymentHood answered by a stand-in in this
// file.
//   php tests/merchant-api-check.php
// Exits 1 when an expectation failed.

define('WHMCS', true);
define('PAYMENTHOOD_API_URL', 'https://127.0.0.1:1');
define('PAYMENTHOOD_CONSOLE_URL', 'https://127.0.0.1:1');

require __DIR__ . '/support/fake-whmcs.php';
require __DIR__ . '/../modules/gateways/paymenthood.php';

use WHMCS\Database\Capsule;

/** WHMCS's hook registry: each hook a file adds, by its point, for the checks to call. */
function add_hook($hookPoint, $priority, $function)
{
    $GLOBALS['paymenthoodTestHooks'][$hookPoint][] = $function;
}

require __DIR__ . '/../includes/hooks/paymenthood-payment-profiles-hook.php';
require __DIR__ . '/../includes/hooks/paymenthood-admin-refund-hook.php';
require __DIR__ . '/../includes/hooks/paymenthood-checkout-label-hook.php';
require __DIR__ . '/../modules/gateways/paymenthood/icon-proxy-guard.php';

$failures = 0;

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

function expectTrue(string $name, bool $condition): void
{
    expectSame($name, true, $condition);
}

/** The URLs the module log names for an action. */
function loggedUrls(string $action): array
{
    $urls = [];
    foreach ($GLOBALS['paymenthoodTestLog'] as $entry) {
        if ($entry['action'] === $action && is_array($entry['request']) && isset($entry['request']['url'])) {
            $urls[] = $entry['request']['url'];
        }
    }
    return $urls;
}

function setting(string $name, string $value): void
{
    Capsule::table('tblpaymentgateways')->where('gateway', 'paymenthood')->where('setting', $name)->delete();
    Capsule::table('tblpaymentgateways')->insert(['gateway' => 'paymenthood', 'setting' => $name, 'value' => $value]);
}

/** A payment, as the merchant API answers it. */
function paymentOf(string $paymentId, string $status, array $more = []): array
{
    return array_merge([
        'paymentId' => $paymentId,
        'referenceId' => '42',
        'status' => $status,
        'amount' => ['value' => '10.00', 'currency' => 'USD'],
        'captureMode' => 'automatic',
        'review' => ['status' => 'notRequired', 'reasons' => []],
        'readyForFulfillment' => false,
        'revision' => '1',
    ], $more);
}

function answer(int $status, $body): array
{
    return ['status' => $status, 'body' => is_string($body) ? $body : json_encode($body)];
}

function problem(int $status, string $code, string $detail): array
{
    return answer($status, ['type' => 'https://paymenthood.com/developer/#errors', 'status' => $status, 'code' => $code,
        'detail' => $detail, 'traceId' => '00-abc']);
}

/** A gateway, as GET /v1/apps/{appId}/gateways lists it. */
function gateway(string $gatewayId, string $type, array $waysToPay, array $more = []): array
{
    return array_merge([
        'gatewayId' => $gatewayId,
        'name' => null,
        'provider' => ['type' => $type, 'name' => ucfirst($type), 'logo' => "https://checkout.paymenthood.com/logos/$type.svg",
            'darkLogo' => null],
        'currency' => 'USD',
        'paymentMethodType' => 'card',
        'canSaveMethods' => false,
        'waysToPay' => $waysToPay,
    ], $more);
}

// PaymentHood's merchant API: each call takes the next of the answers a check lines up, and is recorded.
$calls = [];
$answers = [];
PaymentHoodMerchantApi::$transport = function (string $method, string $url, array $headers, ?string $body, int $timeout) use (&$calls, &$answers) {
    $calls[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body, 'timeout' => $timeout];
    return array_shift($answers) ?? ['status' => 0, 'body' => '', 'error' => 'no answer lined up'];
};

$reset = function (array $lined) use (&$calls, &$answers) {
    $calls = [];
    $answers = $lined;
};

Capsule::table('tblconfiguration')->insert(['setting' => 'SystemURL', 'value' => 'https://shop.example.com/']);
foreach (['type' => 'Invoices', 'activated' => '1', 'IsSandboxActivated' => '', 'LiveAppId' => 'app-live', 'SandboxAppId' => 'app-sb',
             'webhookToken' => str_repeat('7c', 32), 'LiveAppToken' => 'KEY.live.old'] as $name => $value) {
    setting($name, $value);
}
Capsule::$tables['tblinvoices'][42] = (object) ['id' => 42, 'userid' => 5, 'status' => 'Unpaid', 'paymentmethod' => 'paymenthood',
    'subtotal' => '10.00', 'tax' => '0.00', 'tax2' => '0.00', 'credit' => '0.00', 'total' => '10.00', 'notes' => ''];
Capsule::$tables['tblinvoiceitems'][1] = (object) ['id' => 1, 'invoiceid' => 42, 'type' => 'Hosting', 'relid' => 9,
    'description' => 'Annual plan', 'amount' => '10.00', 'taxed' => '0'];
Capsule::$tables['tblclients'][5] = (object) ['id' => 5, 'firstname' => 'Ada', 'lastname' => 'Lovelace', 'email' => 'ada@example.com',
    'phonenumber' => '+1.4155550123', 'currency' => 1];
Capsule::$tables['tblcurrencies'][1] = (object) ['id' => 1, 'code' => 'USD', 'default' => 1];
Capsule::$tables['tblcurrencies'][2] = (object) ['id' => 2, 'code' => 'EUR', 'default' => 0];
Capsule::$tables['tblorders'][3] = (object) ['id' => 3, 'invoiceid' => 42, 'userid' => 5, 'status' => 'Pending', 'paymentmethod' => 'paymenthood'];

$refundParams = ['invoiceid' => 42, 'transid' => 'T-1', 'amount' => '10.00', 'currency' => 'USD', 'clientdetails' => ['userid' => 5]];

echo "-- a store that still holds a token of PaymentHood's earlier API (a connection made before 1.5.0) calls nothing\n";

$reset([]);
expectSame('its invoice has no payment it could read', ['exists' => false],
    PaymentHoodHandler::checkInvoiceStatus('42', 'app-live', 'KEY.live.old'));
PaymentHoodHandler::refreshAppInactiveState();
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['SCRIPT_FILENAME'] = '/var/www/whmcs/viewinvoice.php';
$_POST = ['paymentmethod' => 'paymenthood'];
$_GET = [];
$GLOBALS['paymenthoodTestAdminNotifications'] = [];
$page = PaymentHoodHandler::handleInvoice(['invoiceid' => 42, 'amount' => '10.00', 'currency' => 'USD', 'clientdetails' => ['userid' => 5]]);
expectSame('a payment start shows a plain message, and the admins hear that the store is to be connected again', [true, true],
    [strpos($page, 'We could not start your payment') !== false,
        strpos($GLOBALS['paymenthoodTestAdminNotifications'][0]['body'] ?? '', 'connect it again') !== false]);
$_SERVER['REQUEST_METHOD'] = 'GET';
$_POST = [];
$page = PaymentHoodHandler::handleInvoice(['invoiceid' => 42, 'amount' => '10.00', 'currency' => 'USD', 'clientdetails' => ['userid' => 5]]);
expectSame('its invoice page offers no Pay button that could only fail, and says PaymentHood can\'t take the invoice now',
    [true, false], [strpos($page, 'cannot be paid via PaymentHood') !== false, strpos($page, 'id="paymenthood-form"') !== false]);
$charge = new ReflectionMethod(PaymentHoodHandler::class, 'chargeRenewal');
$charge->setAccessible(true);
$result = $charge->invoke(null, 'app-live', 'KEY.live.old', 5, 42, '10.00', 'USD');
expectSame('a renewal is not charged, and says why', ['error', true], [$result['status'], strpos($result['rawdata'], 'connect it again') !== false]);
$result = paymenthood_refund($refundParams);
expectSame('a refund moves no money, and says why', ['error', true], [$result['status'], strpos($result['rawdata'], 'connect it again') !== false]);
expectSame('and nothing called PaymentHood', [], $calls);
expectSame('the admin pages say to connect again', true, PaymentHoodHandler::getConnection()['earlierVersion']);

echo "-- a store connected by 1.5.0 or later calls the merchant API\n";

setting('LiveAppToken', 'ph_live_K1');
setting('SandboxAppToken', 'ph_sandbox_K1');
expectSame('and its admin pages do not ask to connect again', false, PaymentHoodHandler::getConnection()['earlierVersion']);

$reset([answer(200, ['payments' => [], 'nextPageToken' => null])]);
expectSame('the invoice\'s payment is looked up by its reference, and there is none', ['exists' => false],
    PaymentHoodHandler::checkInvoiceStatus('42', 'app-live', 'ph_live_K1'));
expectSame('GET /v1/apps/{appId}/payments?referenceId={invoiceId}&pageSize=1 with the key, on the API\'s origin',
    ['GET', 'https://127.0.0.1:1/v1/apps/app-live/payments?referenceId=42&pageSize=1', 'Authorization: Bearer ph_live_K1', 30],
    [$calls[0]['method'] ?? null, $calls[0]['url'] ?? null, $calls[0]['headers'][0] ?? null, $calls[0]['timeout'] ?? null]);

$reset([answer(200, ['appId' => 'app-live', 'isSandbox' => false, 'isActive' => false, 'projectEndTime' => '2026-11-30T00:00:00Z',
    'isSetupCompleted' => true, 'key' => ['shopId' => 's', 'scopes' => []]])]);
$state = PaymentHoodHandler::refreshAppInactiveState();
expectSame('the app\'s status is GET /v1/apps/{appId}: inactive, so marked inactive', ['GET', 'https://127.0.0.1:1/v1/apps/app-live', true],
    [$calls[0]['method'] ?? null, $calls[0]['url'] ?? null, $state['isInactive']]);
$reset([answer(200, ['appId' => 'app-live', 'isSandbox' => false, 'isActive' => true, 'isSetupCompleted' => true])]);
expectSame('and active again, cleared', false, PaymentHoodHandler::refreshAppInactiveState()['isInactive']);

echo "-- the payment start\n";

$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['SCRIPT_FILENAME'] = '/var/www/whmcs/viewinvoice.php';
$_POST = ['paymentmethod' => 'paymenthood'];
$_GET = [];
$invoiceParams = ['invoiceid' => 42, 'amount' => '10.00', 'currency' => 'USD', 'clientdetails' => [
    'userid' => 5, 'firstname' => 'Ada', 'lastname' => 'Lovelace', 'email' => 'ada@example.com',
    'phonenumber' => '4155550123', 'phonenumberformatted' => '+1.4155550123',
]];
$sessionUrl = 'https://checkout-api.example.test/api/sessions/s3cr3t-link';

$reset([
    answer(200, ['payments' => []]),
    answer(200, [gateway('g-stripe', 'stripe', ['card'])]),
    answer(201, paymentOf('06ABQ3Z1M8K2XRWD', 'created')),
    answer(201, ['sessionId' => '06ABQ41C2NVJ7H5T', 'paymentId' => '06ABQ3Z1M8K2XRWD', 'url' => $sessionUrl, 'status' => 'open',
        'createTime' => '2026-12-02T09:30:00Z', 'expireTime' => '2026-12-03T09:30:00Z']),
]);
$page = PaymentHoodHandler::handleInvoice($invoiceParams);
expectTrue('the customer is sent to the checkout session\'s link', strpos($page, json_encode($sessionUrl)) !== false);
expectSame('four calls: the lookup, the app\'s gateways in the invoice\'s currency (whether PaymentHood\'s checkout page offers a way to pay '
    . 'in it, given 5 seconds), the payment, its session', [['GET', 'GET', 'POST', 'POST'], 'https://127.0.0.1:1/v1/apps/app-live/gateways?currency=USD', 5],
    [array_column($calls, 'method'), $calls[1]['url'] ?? null, $calls[1]['timeout'] ?? null]);
expectSame('the payment is POST /v1/apps/{appId}/payments', 'https://127.0.0.1:1/v1/apps/app-live/payments', $calls[2]['url'] ?? null);
expectSame('with exactly the fields the merchant API takes: the invoice as the reference and the order, the amount as a decimal string, '
    . 'automatic capture, the customer (telephone in E.164) and the return address', [
    'referenceId' => '42',
    'amount' => ['value' => '10.00', 'currency' => 'USD'],
    'captureMode' => 'automatic',
    'customer' => ['customerId' => '5', 'givenName' => 'Ada', 'familyName' => 'Lovelace', 'email' => 'ada@example.com',
        'telephone' => '+14155550123'],
    'order' => ['id' => '42', 'description' => 'Annual plan'],
    'returnUrl' => 'https://shop.example.com/modules/gateways/callback/paymenthood.php?invoiceid=42',
], json_decode((string) ($calls[2]['body'] ?? ''), true));
expectSame('its session is POST .../payments/{paymentId}/checkout-sessions with an empty object',
    ['https://127.0.0.1:1/v1/apps/app-live/payments/06ABQ3Z1M8K2XRWD/checkout-sessions', '{}'],
    [$calls[3]['url'] ?? null, $calls[3]['body'] ?? null]);
expectTrue('the session\'s link, the payer\'s secret, is not in the module log',
    strpos((string) json_encode($GLOBALS['paymenthoodTestLog']), 's3cr3t-link') === false);

// The page opens in the customer's language: the client area's now, else the client's own, as its locale's tag.
$GLOBALS['paymenthoodTestSession'] = ['Language' => 'portuguese-br'];
$reset([
    answer(200, ['payments' => [paymentOf('06ABQ3Z1M8K2XRWD', 'created')]]),
    answer(201, ['sessionId' => 'S3', 'paymentId' => '06ABQ3Z1M8K2XRWD', 'url' => $sessionUrl, 'status' => 'open']),
]);
$page = PaymentHoodHandler::handleInvoice($invoiceParams);
expectTrue('the link takes the client area\'s language as lang', strpos($page, json_encode($sessionUrl . '?lang=pt-BR')) !== false);
$GLOBALS['paymenthoodTestSession'] = [];
$reset([
    answer(200, ['payments' => [paymentOf('06ABQ3Z1M8K2XRWD', 'created')]]),
    answer(201, ['sessionId' => 'S4', 'paymentId' => '06ABQ3Z1M8K2XRWD', 'url' => $sessionUrl, 'status' => 'open']),
]);
$page = PaymentHoodHandler::handleInvoice(['clientdetails' => ['language' => 'farsi'] + $invoiceParams['clientdetails']] + $invoiceParams);
expectTrue('else the client\'s own', strpos($page, json_encode($sessionUrl . '?lang=fa-IR')) !== false);
$reset([
    answer(200, ['payments' => [paymentOf('06ABQ3Z1M8K2XRWD', 'created')]]),
    answer(201, ['sessionId' => 'S5', 'paymentId' => '06ABQ3Z1M8K2XRWD', 'url' => $sessionUrl, 'status' => 'open']),
]);
$page = PaymentHoodHandler::handleInvoice(['clientdetails' => ['language' => 'klingon'] + $invoiceParams['clientdetails']] + $invoiceParams);
expectTrue('and none where WHMCS has no locale for it', strpos($page, json_encode($sessionUrl)) !== false);

$reset([
    answer(200, ['payments' => [paymentOf('06ABQ3Z1M8K2XRWD', 'created')]]),
    answer(201, ['sessionId' => 'S2', 'paymentId' => '06ABQ3Z1M8K2XRWD', 'url' => $sessionUrl, 'status' => 'open']),
]);
$page = PaymentHoodHandler::handleInvoice($invoiceParams);
expectSame('an open payment of the invoice gets a new session, and no second payment',
    [['GET', 'POST'], 'https://127.0.0.1:1/v1/apps/app-live/payments/06ABQ3Z1M8K2XRWD/checkout-sessions', true],
    [array_column($calls, 'method'), $calls[1]['url'] ?? null, strpos($page, json_encode($sessionUrl)) !== false]);

$reset([answer(200, ['payments' => [paymentOf('06ABQ3Z1M8K2XRWD', 'expired')]])]);
$page = PaymentHoodHandler::handleInvoice($invoiceParams);
expectSame('one that ended is shown as ended, and nothing more is made', [['GET'], true],
    [array_column($calls, 'method'), strpos($page, 'can no longer be paid online') !== false]);

$reset([
    answer(200, ['payments' => []]),
    problem(409, 'referenceConflict', 'The reference names another payment of this shop, made with other input.'),
    answer(200, ['payments' => [paymentOf('06ABQ3Z1M8K2XRWD', 'created', ['customer' => ['customerId' => '5', 'email' => 'old@example.com']])]]),
]);
$page = PaymentHoodHandler::handleInvoice($invoiceParams);
expectSame('a payment made with other input (409 referenceConflict) is read back by the reference and shown, with its Pay button',
    [['GET', 'POST', 'GET'], true], [array_column($calls, 'method'), strpos($page, 'id="paymenthood-form"') !== false]);

// The invoice changed since its open payment was made (an item, a credit, a part paid): never paid for the old amount.
Capsule::$tables['tblactivitylog'] = [];
$GLOBALS['paymenthoodTestAdminNotifications'] = [];
$reset([answer(200, ['payments' => [paymentOf('06ABQ3Z1M8K2XRWD', 'created', ['amount' => ['value' => '9.00', 'currency' => 'USD']])]])]);
$page = PaymentHoodHandler::handleInvoice($invoiceParams);
expectSame('an open payment for another amount than the invoice\'s now is shown as ended, with no session, and the admins hear of it',
    [['GET'], true, true], [array_column($calls, 'method'), strpos($page, 'can no longer be paid online') !== false,
        strpos($GLOBALS['paymenthoodTestAdminNotifications'][0]['body'] ?? '', 'is for 9.00 USD, but the invoice now asks for 10.00 USD') !== false]);
$reset([answer(200, ['payments' => [paymentOf('06ABQ3Z1M8K2XRWD', 'created', ['amount' => ['value' => '10.00', 'currency' => 'EUR']])]])]);
$page = PaymentHoodHandler::handleInvoice($invoiceParams);
expectSame('so is one in another currency', [['GET'], true], [array_column($calls, 'method'), strpos($page, 'can no longer be paid online') !== false]);
$reset([
    answer(200, ['payments' => []]),
    problem(409, 'referenceConflict', 'The reference names another payment of this shop, made with other input.'),
    answer(200, ['payments' => [paymentOf('06ABQ3Z1M8K2XRWD', 'created', ['amount' => ['value' => '9.00', 'currency' => 'USD']])]]),
]);
$page = PaymentHoodHandler::handleInvoice($invoiceParams);
expectSame('and one read back after a 409 for another amount, with no Pay button', [['GET', 'POST', 'GET'], true, false],
    [array_column($calls, 'method'), strpos($page, 'can no longer be paid online') !== false, strpos($page, 'id="paymenthood-form"') !== false]);

$reset([answer(200, ['payments' => []]), problem(400, 'invalidGateway', 'App does not have any active profiles.')]);
$page = PaymentHoodHandler::handleInvoice($invoiceParams);
expectSame('a currency no gateway of the app takes shows the currency notice, with its link to the app\'s gateways in the console',
    [true, true], [strpos($page, 'PaymentHood is not configured for this currency') !== false,
        strpos($page, 'href="https://127.0.0.1:1/apps/app-live/gateways"') !== false]);
$reset([answer(200, ['payments' => []]), problem(400, 'invalidPaymentProfile', 'App does not have any active profiles.')]);
$page = PaymentHoodHandler::handleInvoice($invoiceParams);
expectSame('so does the refusal by the name the merchant API\'s document gives it (invalidPaymentProfile)', true,
    strpos($page, 'PaymentHood is not configured for this currency') !== false);

$reset([answer(200, ['payments' => []]), problem(400, 'appInactive', 'The app is not active.')]);
$page = PaymentHoodHandler::handleInvoice($invoiceParams);
expectSame('an inactive app tells the customer the service is unavailable, and is marked inactive', [true, true],
    [strpos($page, PaymentHoodHandler::getCustomerAppInactiveMessage()) !== false, PaymentHoodHandler::getAppInactiveState()['isInactive']]);
expectSame('and what the checkout kept of its ways to pay is dropped at once', '',
    (string) PaymentHoodHandler::getGatewaySetting(PaymentHoodHandler::CHECKOUT_OFFER_SETTING));
PaymentHoodHandler::clearAppInactiveState();
// The app active again: its ways to pay read, and kept, for the payment starts below.
$reset([answer(200, [gateway('g-stripe', 'stripe', ['card'])])]);
PaymentHoodHandler::checkoutOffer('app-live', 'ph_live_K1', 'USD');

$reset([answer(400, ['status' => 400, 'code' => 'appInactive', 'detail' => 'The app is not active.'])]);
PaymentHoodMerchantApi::call('POST', 'app-sb', 'ph_sandbox_K1', ['payments'], [], ['referenceId' => '42']);
expectSame('the other mode\'s app refused as inactive marks nothing: the store\'s app is the mode\'s', false,
    PaymentHoodHandler::getAppInactiveState()['isInactive']);

Capsule::$tables['tblinvoices'][42]->status = 'Paid';
$reset([]);
$page = PaymentHoodHandler::handleInvoice($invoiceParams);
expectSame('an invoice that is not unpaid gets no payment, the Pay button\'s form neither', [[], true],
    [$calls, strpos($page, 'cannot be paid via PaymentHood') !== false]);
Capsule::$tables['tblinvoices'][42]->status = 'Unpaid';
PaymentHoodHandler::handleInvoice(['invoiceid' => 0] + $invoiceParams);
expectSame('nor does an invoice of no id', [], $calls);

// The invoice's earlier reports today would hold this one back (once a day per invoice).
Capsule::$tables['tblactivitylog'] = [];
$GLOBALS['paymenthoodTestAdminNotifications'] = [];
$reset([answer(200, ['payments' => []]), problem(400, 'invalidRequest', "The field 'customer.email' is not an e-mail address.")]);
$page = PaymentHoodHandler::handleInvoice($invoiceParams);
expectSame('another refusal shows a plain message, and its problem reaches the administrators', [true, true],
    [strpos($page, 'We could not start your payment') !== false,
        strpos($GLOBALS['paymenthoodTestAdminNotifications'][0]['body'] ?? '', 'HTTP 400 invalidRequest') !== false]);

$reset([answer(200, ['payments' => []]), answer(201, '{}')]);
$page = PaymentHoodHandler::handleInvoice($invoiceParams);
expectSame('a payment answered without its id is not opened to the customer', [['GET', 'POST'], true],
    [array_column($calls, 'method'), strpos($page, 'We could not start your payment') !== false]);
$reset([answer(200, ['payments' => []]), answer(201, paymentOf('06ABQ3Z1OTHERREF', 'created', ['referenceId' => '43']))]);
$page = PaymentHoodHandler::handleInvoice($invoiceParams);
expectSame('nor one of another reference than the invoice\'s', [['GET', 'POST'], true],
    [array_column($calls, 'method'), strpos($page, 'We could not start your payment') !== false]);
$reset([answer(200, ['payments' => [paymentOf('', 'created')]])]);
$page = PaymentHoodHandler::handleInvoice($invoiceParams);
expectSame('nor one found without its id', [['GET'], true], [array_column($calls, 'method'), strpos($page, 'cannot be paid via PaymentHood') !== false]);

echo "-- the invoice's app, written before the customer pays\n";

PaymentHoodInvoice::bindApp(42, 'app-sb');
$reset([
    answer(200, ['payments' => [paymentOf('06ABQ3Z1M8K2XRWD', 'created')]]),
    answer(201, ['sessionId' => 'S3', 'paymentId' => '06ABQ3Z1M8K2XRWD', 'url' => $sessionUrl, 'status' => 'open']),
]);
PaymentHoodHandler::handleInvoice($invoiceParams);
expectSame('a checkout binds the invoice to the app it is paid in (the mode changed since an earlier try), before the customer is sent to pay',
    ['app-live', 2], [PaymentHoodInvoice::customField(42, 'paymenthood_app_id'), count($calls)]);
Capsule::$lockResult = 0;
$reset([answer(200, ['payments' => [paymentOf('06ABQ3Z1M8K2XRWD', 'created')]])]);
$page = PaymentHoodHandler::handleInvoice($invoiceParams);
Capsule::$lockResult = 1;
expectSame('and where the invoice could not be bound, nobody is sent to pay', [['GET'], true],
    [array_column($calls, 'method'), strpos($page, 'We could not start your payment') !== false]);

echo "-- the lookup by the invoice's reference\n";

foreach (['a list holding no payment' => json_encode(['payments' => [null]]), 'an empty answer' => '{}',
             'payments that are no list' => json_encode(['payments' => ['0' => paymentOf('06ABQ3Z1M8K2XRWD', 'created'), 'more' => []]]),
             'a payment without its reference' => json_encode(['payments' => [['paymentId' => '06ABQ3Z1M8K2XRWD']]])] as $name => $body) {
    $reset([answer(200, $body)]);
    $found = PaymentHoodMerchantApi::findPayment('app-live', 'ph_live_K1', '42');
    expectSame("$name is an unknown payment, never none", [false, null], [$found['known'], $found['payment']]);
}

echo "-- the client's other ways to pay (credit, another gateway)\n";

// Each invoice is asked of PaymentHood once per request: a new invoice for each answer.
Capsule::table('tblaccounts')->insert(['gateway' => 'paymenthood', 'invoiceid' => 68, 'transid' => 'P68', 'amountin' => '10.00',
    'fees' => '0.00', 'amountout' => '0.00']);
// Paid in part before 1.5.0: the capture is under the number PaymentHood's earlier API gave the payment.
Capsule::table('tblaccounts')->insert(['gateway' => 'paymenthood', 'invoiceid' => 73, 'transid' => '3173', 'amountin' => '4.00',
    'fees' => '0.00', 'amountout' => '0.00']);
Capsule::table('tblaccounts')->insert(['gateway' => 'paymenthood', 'invoiceid' => 74, 'transid' => '3174', 'amountin' => '4.00',
    'fees' => '0.00', 'amountout' => '0.00']);
Capsule::table('tblaccounts')->insert(['gateway' => 'paymenthood', 'invoiceid' => 75, 'transid' => '3175', 'amountin' => '4.00',
    'fees' => '0.00', 'amountout' => '0.00']);
// A payment's id recorded on another invoice (by hand, say) is not this invoice's capture.
Capsule::table('tblaccounts')->insert(['gateway' => 'paymenthood', 'invoiceid' => 99, 'transid' => 'P76', 'amountin' => '10.00',
    'fees' => '0.00', 'amountout' => '0.00']);
// A renewal, and a new order still to be paid through PaymentHood with nothing paid on it, its order pending.
Capsule::$tables['tblinvoices'][77] = (object) ['id' => 77, 'userid' => 5, 'status' => 'Unpaid', 'paymentmethod' => 'paymenthood',
    'total' => '10.00', 'notes' => '', 'duedate' => '2026-12-01'];
Capsule::$tables['tblinvoiceitems'][77] = (object) ['id' => 77, 'invoiceid' => 77, 'type' => 'Hosting', 'relid' => 77];
Capsule::$tables['tblhosting'][77] = (object) ['id' => 77, 'billingcycle' => 'Monthly', 'domainstatus' => 'Active', 'nextduedate' => '2026-12-01'];
Capsule::$tables['tblinvoices'][78] = (object) ['id' => 78, 'userid' => 5, 'status' => 'Unpaid', 'paymentmethod' => 'paymenthood',
    'total' => '10.00', 'notes' => ''];
Capsule::$tables['tblorders'][78] = (object) ['id' => 78, 'invoiceid' => 78, 'userid' => 5, 'status' => 'Pending', 'paymentmethod' => 'paymenthood'];
// A standalone invoice, with the order this module made for it as its customer opened its payment page.
Capsule::$tables['tblinvoices'][79] = (object) ['id' => 79, 'userid' => 5, 'status' => 'Unpaid', 'paymentmethod' => 'paymenthood',
    'total' => '10.00', 'notes' => ''];
Capsule::$tables['tblorders'][79] = (object) ['id' => 79, 'invoiceid' => 79, 'userid' => 5, 'status' => 'Pending', 'paymentmethod' => 'paymenthood',
    'notes' => 'Linked to existing invoice #79'];
$ready = ['readyForFulfillment' => true, 'capturedAmount' => ['value' => '10.00', 'currency' => 'USD']];
$lost = ['dispute' => ['status' => 'lost'], 'capturedAmount' => ['value' => '10.00', 'currency' => 'USD']];
$lookups = [61 => answer(0, ''), 62 => answer(200, ['nextPageToken' => null]), 63 => answer(200, ['payments' => []])];
foreach ([64 => ['created', []], 65 => ['pending', []], 66 => ['authorized', []], 67 => ['captured', $ready], 68 => ['captured', $ready],
             69 => ['failed', []], 70 => ['canceled', []], 71 => ['expired', []],
             72 => ['captured', ['refundedAmount' => ['value' => '10.00', 'currency' => 'USD']]], 73 => ['captured', ['capturedAmount' => ['value' => '4.00', 'currency' => 'USD']]],
             74 => ['captured', ['capturedAmount' => ['value' => '10.00', 'currency' => 'USD']]],
             75 => ['captured', ['capturedAmount' => ['value' => '4.00']]], 76 => ['captured', []], 77 => ['captured', $lost], 78 => ['captured', $lost],
             79 => ['captured', $lost]]
         as $invoiceId => [$status, $more]) {
    $lookups[$invoiceId] = answer(200, ['payments' => [paymentOf('P' . $invoiceId, $status, ['referenceId' => (string) $invoiceId] + $more)]]);
}
$states = [];
$blocked = [];
foreach ($lookups as $invoiceId => $lookup) {
    $reset([$lookup]);
    $states[$invoiceId] = paymenthoodInvoicePaymentState($invoiceId);
    $blocked[$invoiceId] = paymenthoodHasExistingInvoicePayment($invoiceId);
}
expectSame('a payment unknown (no answer, another shape), created, pending, authorized, or captured, ready and not recorded yet is open; '
    . 'held where it is captured and not recorded, and not ready (refunded in part, of a capture that tells no amount, on hold); ended '
    . 'where it failed, was canceled or expired, its capture is recorded (under the number the earlier API gave it too, at its captured amount: '
    . 'another amount is another capture, and one of no currency is not taken as recorded), or its dispute was lost on a renewal; '
    . 'closing where a new order\'s dispute was lost, until its invoice is cancelled; ended for a standalone invoice\'s, the order this '
    . 'module made for it no checkout\'s',
    [61 => 'open', 62 => 'open', 63 => 'none', 64 => 'open', 65 => 'open', 66 => 'open', 67 => 'open', 68 => 'ended', 69 => 'ended',
        70 => 'ended', 71 => 'ended', 72 => 'held', 73 => 'ended', 74 => 'held', 75 => 'held', 76 => 'held', 77 => 'ended', 78 => 'closing',
        79 => 'ended'], $states);
expectSame('and the other ways to pay stay blocked for an open, a held or a closing one, open where there is none or it ended',
    [61 => true, 62 => true, 63 => false, 64 => true, 65 => true, 66 => true, 67 => true, 68 => false, 69 => false, 70 => false,
        71 => false, 72 => true, 73 => false, 74 => true, 75 => true, 76 => true, 77 => false, 78 => true, 79 => false], $blocked);
// 76: a payment recorded on another invoice.
$reset([answer(200, ['payments' => [paymentOf('P64', 'failed', ['referenceId' => '64'])]])]);
expectSame('and PaymentHood is asked once per request: both hooks of the invoice page take the same answer', [true, 'ended', []],
    [paymenthoodHasExistingInvoicePayment(64), paymenthoodInvoicePaymentState(69), $calls]);

$_SERVER['PHP_SELF'] = '/viewinvoice.php';
$gateways = ['gateways' => [['sysname' => 'paymenthood'], ['sysname' => 'stripe']]];
foreach ([81 => 'failed', 82 => 'pending'] as $invoiceId => $status) {
    Capsule::$tables['tblinvoices'][$invoiceId] = (object) ['id' => $invoiceId, 'userid' => 5, 'status' => 'Unpaid',
        'paymentmethod' => 'paymenthood', 'total' => '10.00', 'notes' => ''];
}
$reset([answer(200, ['payments' => [paymentOf('P81', 'failed', ['referenceId' => '81'])]])]);
$_GET = ['id' => '81'];
$filtered = $GLOBALS['paymenthoodTestHooks']['ClientAreaPageViewInvoice'][0](['invoiceid' => 81] + $gateways);
$head = (string) $GLOBALS['paymenthoodTestHooks']['ClientAreaHeadOutput'][0]([]);
expectSame('on the page of an unpaid invoice whose payment ended, the gateways and credit stay open', [[], false, 1],
    [$filtered, strpos($head, 'select[name="gateway"]') !== false, count($calls)]);
$reset([answer(200, ['payments' => [paymentOf('P82', 'pending', ['referenceId' => '82'])]])]);
$_GET = ['id' => '82'];
$filtered = $GLOBALS['paymenthoodTestHooks']['ClientAreaPageViewInvoice'][0](['invoiceid' => 82] + $gateways);
$head = (string) $GLOBALS['paymenthoodTestHooks']['ClientAreaHeadOutput'][0]([]);
expectSame('and on one whose payment is on its way, PaymentHood alone is offered, the other gateways and credit hidden',
    [['gateways' => [['sysname' => 'paymenthood']]], true, true], [$filtered, strpos($head, 'select[name="gateway"]') !== false,
        strpos($head, 'blockCreditApplication = true') !== false]);

// Captured, then refunded in part before WHMCS recorded it, read here alone (its events and the customer's return missed):
// PaymentHood keeps money of it, and the shop checks it.
$GLOBALS['paymenthoodTestLocalApi'] = 'paymenthoodFakeApi';
$GLOBALS['paymenthoodTestAdminNotifications'] = [];
Capsule::$tables['tblinvoices'][83] = (object) ['id' => 83, 'userid' => 5, 'status' => 'Unpaid', 'paymentmethod' => 'paymenthood',
    'total' => '10.00', 'notes' => ''];
$partlyRefunded = paymentOf('P83', 'captured', ['referenceId' => '83', 'capturedAmount' => ['value' => '10.00', 'currency' => 'USD'],
    'refundedAmount' => ['value' => '4.00', 'currency' => 'USD']]);
$reset([answer(200, ['payments' => [$partlyRefunded]]), answer(200, $partlyRefunded), answer(200, ['payments' => [$partlyRefunded]])]);
$_GET = ['id' => '83'];
$filtered = $GLOBALS['paymenthoodTestHooks']['ClientAreaPageViewInvoice'][0](['invoiceid' => 83] + $gateways);
$head = (string) $GLOBALS['paymenthoodTestHooks']['ClientAreaHeadOutput'][0]([]);
$page = PaymentHoodHandler::renderInvoiceUI('83', 'app-live', 'ph_live_K1');
expectSame('on one whose payment was captured, then refunded in part, and not recorded, no other way to pay is offered, and the page says the payment is with the shop to check',
    [['gateways' => [['sysname' => 'paymenthood']]], true, true, true, false],
    [$filtered, strpos($head, 'select[name="gateway"]') !== false, strpos($head, 'we are checking it') !== false,
        strpos($page, 'we are checking it') !== false, strpos($page, 'id="paymenthood-form"') !== false]);
expectSame('read here alone, it is applied as its events would apply it, under the invoice\'s lock: noted, and the admins told, once',
    [true, 1, false], [strpos((string) Capsule::$tables['tblinvoices'][83]->notes, 'PaymentHood payment P83, refunded in part: paid 10.00 USD, refunded 4.00 USD.') !== false,
        count($GLOBALS['paymenthoodTestAdminNotifications']), PaymentHoodInvoice::needsApplying(83, PaymentHoodMerchantApi::view($partlyRefunded))]);

// Its money went back from a new order's invoice still to be paid through PaymentHood, with nothing paid on it: no other
// way to pay until it is cancelled, which the client area does where nothing else did.
Capsule::$tables['tblinvoices'][85] = (object) ['id' => 85, 'userid' => 5, 'status' => 'Unpaid', 'paymentmethod' => 'paymenthood',
    'total' => '10.00', 'notes' => ''];
Capsule::$tables['tblorders'][85] = (object) ['id' => 85, 'invoiceid' => 85, 'userid' => 5, 'status' => 'Pending', 'paymentmethod' => 'paymenthood'];
$refundedInFull = paymentOf('P85', 'captured', ['referenceId' => '85', 'capturedAmount' => ['value' => '10.00', 'currency' => 'USD'],
    'refundedAmount' => ['value' => '10.00', 'currency' => 'USD']]);
$reset([answer(200, ['payments' => [$refundedInFull]]), answer(200, $refundedInFull)]);
$_GET = ['id' => '85'];
$filtered = $GLOBALS['paymenthoodTestHooks']['ClientAreaPageViewInvoice'][0](['invoiceid' => 85] + $gateways);
expectSame('one whose money went back from a new order\'s invoice offers no other way to pay, and the client area cancels it, with its order',
    [['gateways' => [['sysname' => 'paymenthood']]], 'Cancelled', 'Cancelled'],
    [$filtered, Capsule::$tables['tblinvoices'][85]->status, Capsule::$tables['tblorders'][85]->status]);

// A renewal whose payment's dispute was lost: unpaid, and paid another way. The dispute lost has its own notice.
$reset([answer(200, ['payments' => [paymentOf('P77', 'captured', ['referenceId' => '77'] + $lost)]])]);
$emailsBefore = count($GLOBALS['paymenthoodTestAdminNotifications']);
$page = PaymentHoodHandler::renderInvoiceUI('77', 'app-live', 'ph_live_K1');
expectSame('the page of a renewal whose payment\'s dispute was lost says it can no longer be paid online, and sends the admins no second notice of it',
    [true, $emailsBefore], [strpos($page, 'can no longer be paid online') !== false, count($GLOBALS['paymenthoodTestAdminNotifications'])]);

// Captured and ready, its events and the customer's return missed: the client area records it, as its event would.
Capsule::$tables['tblinvoices'][86] = (object) ['id' => 86, 'userid' => 5, 'status' => 'Unpaid', 'paymentmethod' => 'paymenthood',
    'total' => '10.00', 'notes' => ''];
Capsule::$tables['tblorders'][86] = (object) ['id' => 86, 'invoiceid' => 86, 'userid' => 5, 'status' => 'Pending', 'paymentmethod' => 'paymenthood'];
$readyPayment = paymentOf('P86', 'captured', ['referenceId' => '86'] + $ready);
$reset([answer(200, ['payments' => [$readyPayment]]), answer(200, $readyPayment)]);
$_GET = ['id' => '86'];
$GLOBALS['paymenthoodTestHooks']['ClientAreaPageViewInvoice'][0](['invoiceid' => 86] + $gateways);
expectSame('a payment captured and ready that only the client area read is recorded there, under the invoice\'s lock, and its order accepted',
    ['Paid', 'Active'], [Capsule::$tables['tblinvoices'][86]->status, Capsule::$tables['tblorders'][86]->status]);

// Recorded there, then an order WHMCS did not accept: the invoice is paid, the client area may not be seen again, and the
// invoice has left the cron's unpaid scan. The cron's next run accepts the order.
Capsule::$tables['tblinvoices'][87] = (object) ['id' => 87, 'userid' => 5, 'status' => 'Unpaid', 'paymentmethod' => 'paymenthood',
    'total' => '10.00', 'notes' => ''];
Capsule::$tables['tblorders'][87] = (object) ['id' => 87, 'invoiceid' => 87, 'userid' => 5, 'status' => 'Pending', 'paymentmethod' => 'paymenthood'];
PaymentHoodHandler::saveGatewaySetting(PaymentHoodHandler::RENEWAL_RETRY_SETTING, '{}');
$readyPayment = paymentOf('P87', 'captured', ['referenceId' => '87'] + $ready);
$reset([answer(200, ['payments' => [$readyPayment]]), answer(200, $readyPayment)]);
$_GET = ['id' => '87'];
$GLOBALS['paymenthoodTestApiFailures'] = ['AcceptOrder' => true];
$GLOBALS['paymenthoodTestHooks']['ClientAreaPageViewInvoice'][0](['invoiceid' => 87] + $gateways);
$GLOBALS['paymenthoodTestApiFailures'] = [];
$afterPage = [Capsule::$tables['tblinvoices'][87]->status, Capsule::$tables['tblorders'][87]->status];
$reset([answer(200, ['payments' => [$readyPayment]]), answer(200, $readyPayment)]);
PaymentHoodHandler::$dueRenewals = function (): array {
    return [];
};
PaymentHoodHandler::processUnpaidInvoices();
PaymentHoodHandler::$dueRenewals = null;
expectSame('a payment the client area recorded whose order WHMCS did not accept is left to the cron, whose next run accepts the order',
    [['Paid', 'Pending'], 'Active', '{}'], [$afterPage, Capsule::$tables['tblorders'][87]->status,
        (string) PaymentHoodHandler::getGatewaySetting(PaymentHoodHandler::RENEWAL_RETRY_SETTING)]);
$GLOBALS['paymenthoodTestLocalApi'] = null;

// A new order's checkout: the client's latest unpaid PaymentHood invoice, which the checkout falls back to, may be an older one.
$_SERVER['PHP_SELF'] = '/cart.php';
$_SESSION = ['invoiceid' => 83];
$cartHeld = (string) $GLOBALS['paymenthoodTestHooks']['ClientAreaHeadOutput'][0]([]);
$_SESSION = ['invoiceid' => 82];
$cartOpen = (string) $GLOBALS['paymenthoodTestHooks']['ClientAreaHeadOutput'][0]([]);
expectSame('at a checkout, an invoice held for the shop to check locks neither credit nor the gateway choice; one in progress does',
    [false, true], [strpos($cartHeld, 'blockCreditApplication=true') !== false, strpos($cartOpen, 'blockCreditApplication=true') !== false]);
$_SESSION = [];
$_SERVER['PHP_SELF'] = '/viewinvoice.php';
$_GET = [];

echo "-- the renewal\n";

$charge = new ReflectionMethod(PaymentHoodHandler::class, 'chargeRenewal');
$charge->setAccessible(true);
$renew = function () use ($charge) {
    return $charge->invoke(null, 'app-live', 'ph_live_K1', 5, 42, '10.00', 'USD');
};

$reset([answer(200, ['payments' => []]), answer(201, paymentOf('06ABQ3Z1RENEWAL1', 'captured', ['readyForFulfillment' => true]))]);
expectSame('a renewal with no payment yet is charged, and its event records it', ['status' => 'success', 'paymentId' => '06ABQ3Z1RENEWAL1'],
    $renew());
expectSame('POST /v1/apps/{appId}/payments, given a minute for its provider', ['POST', 'https://127.0.0.1:1/v1/apps/app-live/payments', 60],
    [$calls[1]['method'] ?? null, $calls[1]['url'] ?? null, $calls[1]['timeout'] ?? null]);
expectSame('with the payment\'s fields and the customer\'s default saved method, and no return address', [
    'referenceId' => '42',
    'amount' => ['value' => '10.00', 'currency' => 'USD'],
    'captureMode' => 'automatic',
    'customer' => ['customerId' => '5', 'givenName' => 'Ada', 'familyName' => 'Lovelace', 'email' => 'ada@example.com',
        'telephone' => '+14155550123'],
    'order' => ['id' => '42', 'description' => 'Annual plan'],
    'savedPaymentMethod' => [],
], json_decode((string) ($calls[1]['body'] ?? ''), true));
expectTrue('the saved method is an empty object, as the merchant API takes it, not an empty list', strpos((string) ($calls[1]['body'] ?? ''), '"savedPaymentMethod":{}') !== false);

$reset([answer(200, ['payments' => [paymentOf('06ABQ3Z1RENEWAL1', 'captured', ['readyForFulfillment' => true])]])]);
$result = $renew();
expectSame('a renewal paid already is recorded by the cron, with its payment, to apply as its event would',
    ['paid', '06ABQ3Z1RENEWAL1', 'app-live', 'Captured'],
    [$result['status'], $result['paymentId'] ?? null, $result['appId'] ?? null, $result['payment']['state'] ?? null]);
$reset([answer(200, ['payments' => [paymentOf('06ABQ3Z1RENEWAL1', 'failed')]])]);
expectSame('one that failed is not charged again', ['error', 1], [$renew()['status'], count($calls)]);
$reset([answer(200, ['payments' => [paymentOf('06ABQ3Z1M8K2XRWD', 'created')]])]);
expectSame('nor one whose checkout payment nobody paid', ['error', 1], [$renew()['status'], count($calls)]);
$reset([answer(200, ['payments' => [paymentOf('06ABQ3Z1RENEWAL1', 'pending')]])]);
$result = $renew();
expectSame('one on its way is not charged again, and is taken to apply as its event would be', ['success', '06ABQ3Z1RENEWAL1', 'Pending', 1],
    [$result['status'], $result['paymentId'] ?? null, $result['payment']['state'] ?? null, count($calls)]);

$reset([answer(200, ['nextPageToken' => null])]);
expectSame('a lookup answered without its list is unknown, never none: nothing is charged', ['error', 1], [$renew()['status'], count($calls)]);
$reset([answer(200, ['payments' => [paymentOf('06ABQ3Z1OTHERREF', 'captured', ['referenceId' => '43', 'readyForFulfillment' => true])]])]);
expectSame('nor when it answers a payment of another reference', ['error', 1], [$renew()['status'], count($calls)]);
$reset([
    answer(200, ['payments' => []]),
    problem(409, 'referenceConflict', 'The reference names another payment of this shop, made with other input.'),
    answer(200, ['payments' => [paymentOf('06ABQ3Z1M8K2XRWD', 'captured', ['readyForFulfillment' => true])]]),
]);
$result = $renew();
expectSame('a charge refused as the reference is taken reads the payment that took it, and takes it as the pre-check would',
    [['GET', 'POST', 'GET'], 'paid', '06ABQ3Z1M8K2XRWD'], [array_column($calls, 'method'), $result['status'], $result['paymentId'] ?? null]);

$reset([answer(200, ['payments' => []]), answer(201, '{}')]);
expectSame('a charge answered without the invoice\'s payment is no success: the next run reads it by its reference', 'error', $renew()['status']);
$reset([answer(200, ['payments' => []]), answer(201, paymentOf('06ABQ3Z1OTHERREF', 'captured', ['referenceId' => '43', 'readyForFulfillment' => true]))]);
expectSame('nor one answered with a payment of another reference', 'error', $renew()['status']);

PaymentHoodInvoice::bindApp(42, 'app-sb');
$reset([answer(200, ['payments' => []]), answer(201, paymentOf('06ABQ3Z1RENEWAL1', 'pending'))]);
$renew();
expectSame('a renewal binds its invoice to the app it is charged in before the charge, whose event may come before its answer',
    'app-live', PaymentHoodInvoice::customField(42, 'paymenthood_app_id'));
Capsule::$lockResult = 0;
$reset([answer(200, ['payments' => []])]);
$result = $renew();
Capsule::$lockResult = 1;
expectSame('and is not charged where it could not be bound', ['error', ['GET']], [$result['status'], array_column($calls, 'method')]);

echo "-- the renewal's amount and currency, as the cron asks for them\n";

$GLOBALS['paymenthoodTestLocalApi'] = 'paymenthoodFakeApi';
$auto = new ReflectionMethod(PaymentHoodHandler::class, 'createAutoPayment');
$auto->setAccessible(true);
Capsule::$tables['tblclients'][6] = (object) ['id' => 6, 'firstname' => 'Grace', 'lastname' => 'Hopper', 'email' => 'grace@example.com', 'currency' => 2];
Capsule::$tables['tblclients'][7] = (object) ['id' => 7, 'firstname' => 'Alan', 'lastname' => 'Turing', 'email' => 'alan@example.com', 'currency' => 0];
foreach ([52 => 6, 53 => 7] as $invoiceId => $clientId) {
    Capsule::$tables['tblinvoices'][$invoiceId] = (object) ['id' => $invoiceId, 'userid' => $clientId, 'status' => 'Unpaid',
        'paymentmethod' => 'paymenthood', 'total' => '10.00', 'notes' => ''];
}
Capsule::table('tblaccounts')->insert(['gateway' => 'banktransfer', 'invoiceid' => 52, 'transid' => 'BANK-52', 'amountin' => '4.00',
    'fees' => '0.00', 'amountout' => '0.00']);

$reset([answer(200, ['payments' => []]), answer(201, paymentOf('06ABQ3Z1RENEW052', 'pending', ['referenceId' => '52']))]);
$result = $auto->invoke(null, '6', '52');
expectSame('a renewal is charged its invoice\'s balance, not its total, in its client\'s currency (a WHMCS invoice has none of its own)',
    ['success', ['value' => '6.00', 'currency' => 'EUR']], [$result['status'], json_decode((string) ($calls[1]['body'] ?? ''), true)['amount'] ?? null]);

$reset([answer(200, ['payments' => []]), answer(201, paymentOf('06ABQ3Z1RENEW053', 'pending', ['referenceId' => '53']))]);
$auto->invoke(null, '7', '53');
expectSame('a client that names no currency pays in the default one', ['value' => '10.00', 'currency' => 'USD'],
    json_decode((string) ($calls[1]['body'] ?? ''), true)['amount'] ?? null);

Capsule::$tables['tblclients'][8] = (object) ['id' => 8, 'firstname' => 'Edsger', 'email' => 'edsger@example.com', 'currency' => null];
Capsule::$tables['tblinvoices'][56] = (object) ['id' => 56, 'userid' => 8, 'status' => 'Unpaid', 'paymentmethod' => 'paymenthood',
    'total' => '10.00', 'notes' => ''];
$reset([answer(200, ['payments' => []]), answer(201, paymentOf('06ABQ3Z1RENEW056', 'pending', ['referenceId' => '56']))]);
$auto->invoke(null, '8', '56');
expectSame('so does one whose currency is null', 'USD', json_decode((string) ($calls[1]['body'] ?? ''), true)['amount']['currency'] ?? null);

Capsule::$failingTables = ['tblcurrencies'];
$reset([]);
$result = $auto->invoke(null, '6', '52');
Capsule::$failingTables = [];
expectSame('a database error reading the currency is an error tried again on the next run, never "no currency", and nothing is charged',
    ['error', false, true, []], [$result['status'], strpos($result['rawdata'], 'no currency') !== false,
        strpos($result['rawdata'], 'SQLSTATE') !== false, $calls]);

// A client's currency that is gone, or an invoice's client that is gone, is never the default currency.
Capsule::$tables['tblclients'][9] = (object) ['id' => 9, 'firstname' => 'Barbara', 'email' => 'barbara@example.com', 'currency' => 7];
Capsule::$tables['tblinvoices'][54] = (object) ['id' => 54, 'userid' => 9, 'status' => 'Unpaid', 'paymentmethod' => 'paymenthood',
    'total' => '10.00', 'notes' => ''];
Capsule::$tables['tblinvoices'][55] = (object) ['id' => 55, 'userid' => 99, 'status' => 'Unpaid', 'paymentmethod' => 'paymenthood',
    'total' => '10.00', 'notes' => ''];
$reset([answer(200, ['payments' => []])]);
$result = $auto->invoke(null, '9', '54');
expectSame('a client whose currency is not in WHMCS\'s currencies is not charged, and it is logged', ['error', true, []],
    [$result['status'], strpos($result['rawdata'], 'Currency #7 of client #9') !== false, $calls]);
$reset([answer(200, ['payments' => []])]);
$result = $auto->invoke(null, '99', '55');
expectSame('nor an invoice whose client is not there', ['error', true, []],
    [$result['status'], strpos($result['rawdata'], 'Invoice #55 has no client') !== false, $calls]);

// The batch chose the invoice a moment before: what WHMCS answers now decides.
foreach (['paid meanwhile' => ['status' => 'Paid'], 'moved to another gateway' => ['paymentmethod' => 'banktransfer'],
             'given to another client' => ['userid' => 7]] as $name => $change) {
    $before = clone Capsule::$tables['tblinvoices'][52];
    foreach ($change as $column => $value) {
        Capsule::$tables['tblinvoices'][52]->$column = $value;
    }
    $reset([]);
    $result = $auto->invoke(null, '6', '52');
    Capsule::$tables['tblinvoices'][52] = $before;
    expectSame("a renewal invoice $name is not charged", ['error', true, []],
        [$result['status'], strpos($result['rawdata'], 'is no longer an unpaid PaymentHood invoice of client #6') !== false, $calls]);
}

Capsule::table('tblaccounts')->insert(['gateway' => 'banktransfer', 'invoiceid' => 53, 'transid' => 'BANK-53', 'amountin' => '10.00',
    'fees' => '0.00', 'amountout' => '0.00']);
$reset([]);
expectSame('one with nothing left to pay is not charged', ['error', []], [$auto->invoke(null, '7', '53')['status'], $calls]);
$GLOBALS['paymenthoodTestApiFailures'] = ['GetInvoice' => true];
$reset([]);
$result = $auto->invoke(null, '6', '52');
expectSame('nor one whose balance WHMCS did not answer', ['error', true, []],
    [$result['status'], strpos($result['rawdata'], 'did not answer invoice #52\'s balance') !== false, $calls]);
$GLOBALS['paymenthoodTestApiFailures'] = [];
$GLOBALS['paymenthoodTestLocalApi'] = null;

echo "-- the checkout's ways to pay\n";

$gateways = [
    gateway('g-stripe', 'stripe', ['card']),
    gateway('g-authnet', 'authorizeNet', ['card'], ['canSaveMethods' => true,
        'provider' => ['type' => 'authorizeNet', 'name' => 'Authorize.Net', 'logo' => null, 'darkLogo' => null]]),
    gateway('g-paypal', 'payPal', ['providerPage'], ['name' => 'PayPal (USD)', 'paymentMethodType' => 'payPal',
        'provider' => ['type' => 'payPal', 'name' => 'PayPal', 'logo' => 'https://checkout.paymenthood.com/logos/paypal.svg',
            'darkLogo' => 'https://checkout.paymenthood.com/logos/paypal-dark.svg']]),
    gateway('g-paypal-2', 'payPal', ['providerPage'], ['canSaveMethods' => true, 'paymentMethodType' => 'payPal']),
    gateway('g-ach', 'jpMorganElectronicCheck', ['bankAccount'], ['paymentMethodType' => 'bankAccount']),
    gateway('g-off', 'oxapay', [], ['paymentMethodType' => 'crypto']),
    gateway('g-bitpay', 'bitPay', ['providerPage'], ['paymentMethodType' => 'crypto',
        'provider' => ['type' => 'bitPay', 'logo' => 'http://checkout.paymenthood.com/logos/bitpay.svg']]),
    'no gateway',
];
$reset([answer(200, $gateways)]);
$ways = PaymentHoodMerchantApi::checkoutWays('app-live', 'ph_live_K1', 'USD');
expectSame('the ways to pay are the app\'s gateways in the customer\'s currency: GET /v1/apps/{appId}/gateways?currency= with the key, '
    . 'given 5 seconds, as a page waits for it (the cart\'s, and the payer\'s browser\'s list of them, get-payment-profiles.php)',
    ['GET', 'https://127.0.0.1:1/v1/apps/app-live/gateways?currency=USD', 'Authorization: Bearer ph_live_K1', 5],
    [$calls[0]['method'] ?? null, $calls[0]['url'] ?? null, $calls[0]['headers'][0] ?? null, $calls[0]['timeout'] ?? null]);
expectSame('a card row where any gateway takes a card on PaymentHood\'s card form, keeping a method for renewals where any of them does, and '
    . 'a bank account row where any takes a bank account typed on it, neither with a provider\'s logo; then a row per provider of the '
    . 'provider\'s own page, named as the provider, never as the merchant\'s own name of a gateway, with its logos, an https one alone; a '
    . 'gateway the checkout does not offer has none', [
    ['id' => 'card', 'wayToPay' => 'card', 'name' => 'Card', 'provider' => null, 'canSaveMethods' => true],
    ['id' => 'bankAccount', 'wayToPay' => 'bankAccount', 'name' => 'Bank account', 'provider' => null, 'canSaveMethods' => false],
    ['id' => 'g-paypal', 'wayToPay' => 'providerPage', 'name' => 'PayPal', 'provider' => ['type' => 'payPal', 'name' => 'PayPal',
        'logo' => 'https://checkout.paymenthood.com/logos/paypal.svg', 'darkLogo' => 'https://checkout.paymenthood.com/logos/paypal-dark.svg'],
        'canSaveMethods' => true],
    ['id' => 'g-bitpay', 'wayToPay' => 'providerPage', 'name' => 'BitPay', 'provider' => ['type' => 'bitPay', 'name' => 'BitPay',
        'logo' => null, 'darkLogo' => null], 'canSaveMethods' => false],
], $ways['rows']);
$reset([answer(200, [gateway('g-stripe', 'stripe', ['card'])])]);
$ways = PaymentHoodMerchantApi::checkoutWays('app-live', 'ph_live_K1', null);
expectSame('where the customer\'s currency is not known, every gateway is asked for', ['https://127.0.0.1:1/v1/apps/app-live/gateways', 1],
    [$calls[0]['url'] ?? null, count($ways['rows'] ?? [])]);
expectSame('the card row comes first and the bank account row next, whatever the gateways\' order; one of them alone has its row alone; '
    . 'none of the checkout\'s ways makes no row; an answer that is no list is none', [
    ['card', 'bankAccount', 'g-stripe'], ['bankAccount'], [], null, null,
], [
    array_column(PaymentHoodMerchantApi::checkoutRows([gateway('g-ach', 'jpMorganElectronicCheck', ['bankAccount'], ['canSaveMethods' => true]),
        gateway('g-stripe', 'stripe', ['providerPage', 'card'])]), 'id'),
    array_column(PaymentHoodMerchantApi::checkoutRows([gateway('g-ach', 'jpMorganElectronicCheck', ['bankAccount'])]), 'id'),
    PaymentHoodMerchantApi::checkoutRows([gateway('g-off', 'oxapay', [])]),
    PaymentHoodMerchantApi::checkoutRows(['gateways' => []]), PaymentHoodMerchantApi::checkoutRows('[]'),
]);
$reset([problem(500, 'internalError', 'An error PaymentHood did not expect.')]);
$ways = PaymentHoodMerchantApi::checkoutWays('app-live', 'ph_live_K1', 'USD');
expectSame('a refusal lists none, and is logged by its problem', [500, null, 'internalError'],
    [$ways['reply']['status'], $ways['rows'], end($GLOBALS['paymenthoodTestLog'])['response']['code'] ?? null]);
$reset([problem(400, 'appInactive', 'The app is not active.')]);
$ways = PaymentHoodMerchantApi::checkoutWays('app-live', 'ph_live_K1', 'USD');
expectSame('an inactive app\'s refusal is told by its code, and marks the app inactive', [true, true],
    [PaymentHoodMerchantApi::isAppInactive($ways['reply']), PaymentHoodHandler::getAppInactiveState()['isInactive']]);
PaymentHoodHandler::clearAppInactiveState();

// The currency the checkout lists the ways to pay of: a signed-in client's, else the cart's, else the store's default.
$currencyOf = function (array $session): ?string {
    $_SESSION = $session;
    $code = PaymentHoodHandler::sessionCurrencyCode();
    $_SESSION = [];
    return $code;
};
expectSame('a signed-in client pays in their own currency, whatever the cart was in; one that names none, or one WHMCS does not have, in '
    . 'the default; a visitor in the cart\'s; with nothing chosen, the default',
    ['EUR', 'USD', 'USD', 'EUR', 'USD', 'USD'],
    [$currencyOf(['uid' => 6, 'currency' => 1]), $currencyOf(['uid' => 7]), $currencyOf(['uid' => 9]), $currencyOf(['currency' => 2]),
        $currencyOf(['currency' => 'x']), $currencyOf([])]);
Capsule::$failingTables = ['tblcurrencies'];
expectSame('where no currency can be read, none is named, and every gateway is listed', null, $currencyOf(['uid' => 6]));
Capsule::$failingTables = [];

// A logo reaches the payer through the store's icon proxy from PaymentHood's checkout alone.
expectSame('the icon proxy fetches from PaymentHood\'s checkout alone: not from the storage host earlier versions allowed, whose account '
    . 'is gone and whose name anyone may take, nor from another paymenthood.com host, a white-label checkout\'s own domain or a name '
    . 'made to look like the checkout\'s', [true, false, false, false, false, false],
    [paymenthood_iconProxyHostAllowed('checkout.paymenthood.com'), paymenthood_iconProxyHostAllowed('phpaymentstorageaccount.blob.core.windows.net'),
        paymenthood_iconProxyHostAllowed('www.paymenthood.com'), paymenthood_iconProxyHostAllowed('pay.shop.example'),
        paymenthood_iconProxyHostAllowed('checkout.paymenthood.com.evil.example'), paymenthood_iconProxyHostAllowed('cdn.checkout.paymenthood.com')]);
expectSame('so a logo\'s address on the old storage host is refused, one on the checkout fetched', [false,
    'https://checkout.paymenthood.com/api/provider-logos/stripe.webp'],
    [paymenthood_iconProxyValidateUrl('https://phpaymentstorageaccount.blob.core.windows.net/icons/stripe.png'),
        paymenthood_iconProxyValidateUrl('https://checkout.paymenthood.com/api/provider-logos/stripe.webp')['url'] ?? null]);
$_SERVER['PHP_SELF'] = '/cart.php';
$_SESSION = [];
$head = (string) $GLOBALS['paymenthoodTestHooks']['ClientAreaHeadOutput'][0]([]);
expectSame('and the checkout\'s page is told those hosts, so its script loads any other logo, a white-label checkout\'s, as it is', true,
    strpos($head, '"iconProxyHosts":["checkout.paymenthood.com"]') !== false);
$_SERVER['PHP_SELF'] = '/viewinvoice.php';

// PaymentHood is offered only where its checkout page offers a way to pay in the currency.
expectSame('PaymentHood\'s checkout page offers a way to pay where a gateway that takes the currency has one (waysToPay), a bank account '
    . 'typed on the page too; not where every gateway has none, nor through a gateway of another currency, unless no currency is named',
    [true, true, false, false, false, true],
    [PaymentHoodMerchantApi::offersAWayToPay([gateway('g-off', 'oxapay', []), gateway('g-stripe', 'stripe', ['card'])], 'USD'),
        PaymentHoodMerchantApi::offersAWayToPay([gateway('g-ach', 'jpMorganElectronicCheck', ['bankAccount'])], 'USD'),
        PaymentHoodMerchantApi::offersAWayToPay([gateway('g-off', 'oxapay', []), gateway('g-junk', 'bitPay', [''])], 'USD'),
        PaymentHoodMerchantApi::offersAWayToPay([gateway('g-eur', 'stripe', ['card'], ['currency' => 'EUR'])], 'USD'),
        PaymentHoodMerchantApi::offersAWayToPay([], 'USD'),
        PaymentHoodMerchantApi::offersAWayToPay([gateway('g-eur', 'stripe', ['card'], ['currency' => 'EUR'])], null)]);
$offered = [];
foreach ([answer(200, [gateway('g-off', 'oxapay', [])]), answer(200, [gateway('g-stripe', 'stripe', ['card'])]),
             problem(500, 'internalError', 'An error PaymentHood did not expect.')] as $answer) {
    $reset([$answer]);
    $offered[] = PaymentHoodMerchantApi::checkoutWays('app-live', 'ph_live_K1', 'USD')['offered'];
}
expectSame('the gateways\' read tells it beside the rows: not where none has a way to pay, offered where one has, not known where the list '
    . 'was not read', [false, true, null], $offered);

$offerOf = function (string $currency = 'USD'): string {
    return PaymentHoodHandler::checkoutOffer('app-live', 'ph_live_K1', $currency)['offer'];
};
$offersKept = function (): array {
    $kept = json_decode((string) PaymentHoodHandler::getGatewaySetting(PaymentHoodHandler::CHECKOUT_OFFER_SETTING), true);
    return is_array($kept) ? $kept : [];
};
$age = function (int $seconds) use ($offersKept): void {
    $kept = $offersKept();
    foreach (array_keys($kept) as $name) {
        $kept[$name]['at'] -= $seconds;
    }
    setting(PaymentHoodHandler::CHECKOUT_OFFER_SETTING, (string) json_encode($kept));
};
$forgetOffers = function (): void {
    setting(PaymentHoodHandler::CHECKOUT_OFFER_SETTING, '');
};
$forgetOffers();
$_SESSION = ['uid' => 6];
$reset([answer(200, [gateway('g-off', 'oxapay', [])])]);
$first = $offerOf();
$firstCalls = $calls;
$_SESSION = [];
$reset([]);
expectSame('the offer is read once, given 5 seconds, and kept for every visitor: none, then none again for another visitor with no call',
    [PaymentHoodHandler::NOT_OFFERED, 5, PaymentHoodHandler::NOT_OFFERED, []], [$first, $firstCalls[0]['timeout'] ?? null, $offerOf(), $calls]);
$age(PaymentHoodHandler::CHECKOUT_OFFER_SECONDS);
$reset([answer(200, [gateway('g-stripe', 'stripe', ['card'])])]);
expectSame('five minutes later it is read again', [PaymentHoodHandler::OFFERED, 1], [$offerOf(), count($calls)]);
$reset([answer(200, [gateway('g-eur', 'stripe', ['card'], ['currency' => 'EUR'])])]);
expectSame('each currency is read and kept apart, by its app', [PaymentHoodHandler::OFFERED,
    'https://127.0.0.1:1/v1/apps/app-live/gateways?currency=EUR', ['app-live|USD', 'app-live|EUR']],
    [$offerOf('EUR'), $calls[0]['url'] ?? null, array_keys($offersKept())]);
$age(PaymentHoodHandler::CHECKOUT_OFFER_SECONDS);
$reset([answer(200, [gateway('g-stripe', 'stripe', ['card'])])]);
expectSame('and what is past its time is dropped as another is kept', [PaymentHoodHandler::OFFERED, ['app-live|USD']],
    [$offerOf(), array_keys($offersKept())]);

$forgetOffers();
$reset([problem(500, 'internalError', 'An error PaymentHood did not expect.')]);
$failed = PaymentHoodHandler::checkoutOffer('app-live', 'ph_live_K1', 'USD');
$reset([]);
$failedAgain = $offerOf();
$age(PaymentHoodHandler::CHECKOUT_OFFER_FAILED_SECONDS);
$reset([answer(200, [gateway('g-stripe', 'stripe', ['card'])])]);
expectSame('a read that failed is not known, PaymentHood\'s answer telling why, kept a minute for every visitor, then read again', [
    ['offer' => PaymentHoodHandler::OFFER_UNKNOWN, 'reason' => 'HTTP 500 internalError: An error PaymentHood did not expect. (trace id 00-abc)'],
    PaymentHoodHandler::OFFER_UNKNOWN, PaymentHoodHandler::OFFERED,
], [$failed, $failedAgain, $offerOf()]);
$forgetOffers();
$reset([answer(0, '')]);
expectSame('one PaymentHood did not answer in its time is not known either', PaymentHoodHandler::OFFER_UNKNOWN, $offerOf());

$forgetOffers();
$reset([problem(400, 'appInactive', 'The app is not active.')]);
expectSame('an app that takes no payments (its project unpaid or closed) is offered nothing, and its refusal marks it inactive, as a payment start\'s does',
    [PaymentHoodHandler::OFFER_APP_INACTIVE, true], [$offerOf(), PaymentHoodHandler::getAppInactiveState()['isInactive']]);
PaymentHoodHandler::clearAppInactiveState();
$forgetOffers();
$reset([]);
expectSame('a store that holds no key of its app is offered nothing, and asks nothing', [PaymentHoodHandler::NOT_OFFERED, []],
    [PaymentHoodHandler::checkoutOffer('app-live', 'KEY.live.old', 'USD')['offer'], $calls]);

// Any read that finds the app taking no payments drops what was kept of its ways to pay, in every currency, at once.
$keepOffered = function () use ($reset, $offerOf): void {
    foreach (['USD', 'EUR'] as $currency) {
        $reset([answer(200, [gateway('g-' . $currency, 'stripe', ['card'], ['currency' => $currency])])]);
        $offerOf($currency);
    }
    $reset([answer(200, [gateway('g-sb', 'stripe', ['card'])])]);
    PaymentHoodHandler::checkoutOffer('app-sb', 'ph_sandbox_K1', 'USD');
};
$keepOffered();
$reset([problem(400, 'appInactive', 'The app is not active.')]);
PaymentHoodMerchantApi::call('GET', 'app-live', 'ph_live_K1', ['payments', '06ABQ3Z1M8K2XRWD']);
expectSame('a payment\'s read refused as the app takes no payments drops the app\'s kept offers, in every currency; the other app\'s stay',
    ['app-sb|USD'], array_keys($offersKept()));
$reset([problem(400, 'appInactive', 'The app is not active.')]);
expectSame('so the next view asks again, and is offered nothing', [PaymentHoodHandler::OFFER_APP_INACTIVE, 1], [$offerOf('EUR'), count($calls)]);
PaymentHoodHandler::clearAppInactiveState();

$forgetOffers();
$keepOffered();
$reset([problem(400, 'appInactive', 'The app is not active.')]);
PaymentHoodMerchantApi::call('GET', 'app-sb', 'ph_sandbox_K1', ['payments', '06ABQ3Z1M8K2XRWD']);
expectSame('the app of the other mode\'s refusal drops its own', ['app-live|USD', 'app-live|EUR'], array_keys($offersKept()));

$forgetOffers();
$keepOffered();
$reset([answer(200, ['appId' => 'app-live', 'isSandbox' => false, 'isActive' => false])]);
PaymentHoodHandler::refreshAppInactiveState();
expectSame('and so does a read of the app that says it is not active', ['app-sb|USD'], array_keys($offersKept()));
PaymentHoodHandler::clearAppInactiveState();
$forgetOffers();

// The invoice's Pay button and its payment's start, where the checkout page offers no way to pay in its currency.
Capsule::$tables['tblinvoices'][95] = (object) ['id' => 95, 'userid' => 5, 'status' => 'Unpaid', 'paymentmethod' => 'paymenthood',
    'total' => '10.00', 'notes' => ''];
Capsule::$tables['tblorders'][95] = (object) ['id' => 95, 'invoiceid' => 95, 'userid' => 5, 'status' => 'Pending', 'paymentmethod' => 'paymenthood'];
$_SESSION = [];
$forgetOffers();
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['SCRIPT_FILENAME'] = '/var/www/whmcs/viewinvoice.php';
$_POST = [];
$_GET = [];
$reset([answer(200, ['payments' => []]), answer(200, [gateway('g-off', 'oxapay', [])])]);
$page = PaymentHoodHandler::renderInvoiceUI('95', 'app-live', 'ph_live_K1');
expectSame('an invoice whose currency PaymentHood\'s checkout page offers no way to pay in shows the currency notice, not the Pay button',
    [true, false, ['GET', 'GET'], 'https://127.0.0.1:1/v1/apps/app-live/gateways?currency=USD'],
    [strpos($page, 'PaymentHood is not configured for this currency') !== false, strpos($page, 'id="paymenthood-form"') !== false,
        array_column($calls, 'method'), $calls[1]['url'] ?? null]);
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = ['paymentmethod' => 'paymenthood'];
$payParams = ['invoiceid' => 95, 'amount' => '10.00', 'currency' => 'USD', 'clientdetails' => ['userid' => 5]];
$reset([answer(200, ['payments' => []])]);
$page = PaymentHoodHandler::handleInvoice($payParams);
expectSame('nor is its payment started: no payment is made for a page with no way to pay (the answer kept, not asked again)',
    [true, ['GET']], [strpos($page, 'PaymentHood is not configured for this currency') !== false, array_column($calls, 'method')]);
$reset([answer(200, ['payments' => [paymentOf('06ABQ3Z1OPEN0095', 'created', ['referenceId' => '95'])]])]);
$page = PaymentHoodHandler::handleInvoice($payParams);
expectSame('nor is an open payment of it sent to the checkout page', [true, ['GET']],
    [strpos($page, 'PaymentHood is not configured for this currency') !== false, array_column($calls, 'method')]);
expectSame('and the module log says why', true, in_array('handler_checkout_not_offered',
    array_column(array_slice($GLOBALS['paymenthoodTestLog'], -12), 'action'), true));

$forgetOffers();
$GLOBALS['paymenthoodTestAdminNotifications'] = [];
$reset([answer(200, ['payments' => []]), problem(500, 'internalError', 'An error PaymentHood did not expect.')]);
$page = PaymentHoodHandler::handleInvoice($payParams);
expectSame('where the app\'s gateways could not be read, the payer is told paying is temporarily unavailable, not to configure gateways; no '
    . 'payment is made, and the admins hear why', [true, false, ['GET', 'GET'], true],
    [strpos($page, 'This payment method is temporarily unavailable. Please try again in a few minutes.') !== false,
        strpos($page, 'not configured for this currency') !== false, array_column($calls, 'method'),
        strpos($GLOBALS['paymenthoodTestAdminNotifications'][0]['body'] ?? '', 'HTTP 500 internalError: An error PaymentHood did not expect.') !== false]);
$_SERVER['REQUEST_METHOD'] = 'GET';
$_POST = [];
$reset([answer(200, ['payments' => []])]);
$page = PaymentHoodHandler::renderInvoiceUI('95', 'app-live', 'ph_live_K1');
expectSame('and its invoice page, for that minute, has no Pay button but the same notice', [true, false, ['GET']],
    [strpos($page, 'temporarily unavailable') !== false, strpos($page, 'id="paymenthood-form"') !== false, array_column($calls, 'method')]);

foreach (['its invoice page' => 'GET', 'its payment\'s start' => 'POST'] as $case => $method) {
    $forgetOffers();
    Capsule::$tables['tblactivitylog'] = [];
    $GLOBALS['paymenthoodTestAdminNotifications'] = [];
    $_SERVER['REQUEST_METHOD'] = $method;
    $_POST = $method === 'POST' ? ['paymentmethod' => 'paymenthood'] : [];
    $reset([answer(200, ['payments' => []]), problem(400, 'appInactive', 'The app is not active.')]);
    $page = PaymentHoodHandler::handleInvoice($payParams);
    expectSame("an app that takes no payments shows $case the inactive app's notice, as a payment start does, makes no payment, is marked "
        . 'inactive, and the admins hear of it', [true, false, ['GET', 'GET'], true, true],
        [strpos($page, 'Payment service is temporarily unavailable. Please contact the administrator.') !== false,
            strpos($page, 'id="paymenthood-form"') !== false, array_column($calls, 'method'),
            PaymentHoodHandler::getAppInactiveState()['isInactive'], count($GLOBALS['paymenthoodTestAdminNotifications']) === 1]);
    PaymentHoodHandler::clearAppInactiveState();
}
$_SERVER['REQUEST_METHOD'] = 'GET';
$_POST = [];
$forgetOffers();

// The cart's checkout lists PaymentHood only where its checkout page offers a way to pay in the cart's currency.
$cart = $GLOBALS['paymenthoodTestHooks']['ClientAreaPageCart'][0];
$cartGateways = ['gateways' => ['paymenthood' => ['sysname' => 'paymenthood', 'name' => 'PaymentHood'],
    'banktransfer' => ['sysname' => 'banktransfer', 'name' => 'Bank Transfer']]];
$listed = [];
$bankTransferOnly = ['gateways' => ['gateways' => ['banktransfer' => ['sysname' => 'banktransfer', 'name' => 'Bank Transfer']]]];
foreach (['none has a way to pay' => answer(200, [gateway('g-off', 'oxapay', [])]),
             'the gateways could not be read' => problem(500, 'internalError', 'An error PaymentHood did not expect.'),
             'the app takes no payments' => problem(400, 'appInactive', 'The app is not active.'),
             'one has a way to pay' => answer(200, [gateway('g-stripe', 'stripe', ['card'])])] as $case => $answer) {
    $forgetOffers();
    $reset([$answer]);
    $listed[$case] = $cart(['action' => 'checkout', 'gateways' => $cartGateways]);
}
PaymentHoodHandler::clearAppInactiveState();
expectSame('the cart\'s checkout lists PaymentHood no more where none of the app\'s gateways in the cart\'s currency has a way to pay, '
    . 'nor where they could not be read, nor where the app takes no payments; where one has, the list is left as it is', [
    'none has a way to pay' => $bankTransferOnly,
    'the gateways could not be read' => $bankTransferOnly,
    'the app takes no payments' => $bankTransferOnly,
    'one has a way to pay' => [],
], $listed);
$reset([]);
expectSame('the answer is kept for the cart\'s next views, of every visitor: no call', [[], []],
    [$cart(['action' => 'checkout', 'gateways' => $cartGateways]), $calls]);
setting('IsSandboxActivated', 'on');
$forgetOffers();
$reset([answer(200, [gateway('g-stripe', 'stripe', ['card'])])]);
$sandboxCart = $cart(['action' => 'checkout', 'gateways' => $cartGateways]);
setting('IsSandboxActivated', '');
expectSame('in sandbox mode it is asked of the sandbox app, and named so where offered', ['https://127.0.0.1:1/v1/apps/app-sb/gateways?currency=USD',
    'PaymentHood (Sandbox)'], [$calls[0]['url'] ?? null, $sandboxCart['gateways']['gateways']['paymenthood']['name'] ?? null]);
$_SESSION = [];
$forgetOffers();

echo "-- the refund\n";

$captured = paymentOf('06ABQ3Z1M8K2XRWD', 'captured', ['readyForFulfillment' => true,
    'capturedAmount' => ['value' => '10.00', 'currency' => 'USD']]);
$refundParams['transid'] = '06ABQ3Z1M8K2XRWD';
// The payment's refunds: none yet.
$noRefunds = answer(200, []);
$reset([answer(200, $captured), $noRefunds, answer(201, ['refundId' => '06ABR1', 'paymentId' => '06ABQ3Z1M8K2XRWD',
    'referenceId' => 'invoice-42-refund-0a1b2c3d-1', 'status' => 'succeeded', 'amount' => ['value' => '10.00', 'currency' => 'USD'], 'recorded' => false])]);
$result = paymenthood_refund($refundParams);
expectSame('a refund reads the payment of the WHMCS transaction being refunded and its refunds, and refunds it: POST .../payments/{paymentId}/refunds',
    ['success', '06ABR1', ['GET https://127.0.0.1:1/v1/apps/app-live/payments/06ABQ3Z1M8K2XRWD',
        'GET https://127.0.0.1:1/v1/apps/app-live/payments/06ABQ3Z1M8K2XRWD/refunds',
        'POST https://127.0.0.1:1/v1/apps/app-live/payments/06ABQ3Z1M8K2XRWD/refunds']],
    [$result['status'], $result['transid'] ?? null, array_map(function ($call) {
        return $call['method'] . ' ' . $call['url'];
    }, $calls)]);
$sent = json_decode((string) ($calls[2]['body'] ?? ''), true);
expectSame('with the refund\'s own reference, the first of this capture\'s, the whole captured amount to make sure of it, the invoice\'s reason, and no code',
    [true, ['amount' => ['value' => '10.00', 'currency' => 'USD'], 'reason' => 'WHMCS refund of invoice #42']],
    [preg_match('/\\Ainvoice-42-refund-[0-9a-f]{8}-1\\z/', (string) ($sent['referenceId'] ?? '')) === 1, array_diff_key((array) $sent, ['referenceId' => 0])]);

// The invoice was paid in the sandbox app; the store is live now.
PaymentHoodInvoice::bindApp(42, 'app-sb');
$reset([answer(200, $captured), $noRefunds, answer(201, ['refundId' => '06ABR3', 'paymentId' => '06ABQ3Z1M8K2XRWD', 'status' => 'pending'])]);
$result = paymenthood_refund($refundParams);
expectSame('it is refunded in the app the invoice records, with that app\'s key, whichever mode is in use; one pending is a success too, as WHMCS books a refund at once',
    ['success', 'https://127.0.0.1:1/v1/apps/app-sb/payments/06ABQ3Z1M8K2XRWD/refunds', 'Authorization: Bearer ph_sandbox_K1'],
    [$result['status'], $calls[2]['url'] ?? null, $calls[2]['headers'][0] ?? null]);
PaymentHoodInvoice::bindApp(42, 'app-live');

$reset([answer(404, ['status' => 404, 'code' => 'notFound']), answer(200, ['payments' => [$captured]]), $noRefunds,
    answer(201, ['refundId' => '06ABR4', 'paymentId' => '06ABQ3Z1M8K2XRWD', 'status' => 'succeeded'])]);
$result = paymenthood_refund(['transid' => '3111'] + $refundParams);
expectSame('a transaction recorded before 1.5.0 (its number) is refunded as the invoice\'s payment, found by its reference',
    ['success', 'https://127.0.0.1:1/v1/apps/app-live/payments?referenceId=42&pageSize=1'], [$result['status'], $calls[1]['url'] ?? null]);

$reset([answer(200, paymentOf('06ABQ3Z1M8K2XRWD', 'captured', ['capturedAmount' => ['value' => '10.00', 'currency' => 'EUR']]))]);
$result = paymenthood_refund($refundParams);
expectSame('a payment taken in another currency than the invoice\'s is not refunded from it', ['error', 1, true],
    [$result['status'], count($calls), strpos($result['rawdata'], 'taken in EUR') !== false]);
$reset([answer(200, paymentOf('06ABQ3Z1M8K2XRWD', 'captured', ['amount' => ['value' => '10.00'], 'capturedAmount' => ['value' => '10.00']]))]);
expectSame('nor one whose currency PaymentHood did not tell', ['error', 1], [paymenthood_refund($refundParams)['status'], count($calls)]);
$reset([answer(200, $captured)]);
expectSame('nor from an invoice whose currency WHMCS did not tell', ['error', 1], [paymenthood_refund(['currency' => ''] + $refundParams)['status'], count($calls)]);
$reset([answer(200, paymentOf('06ABQ3Z1M8K2XRWD', 'captured', ['amount' => ['value' => '10.00'], 'capturedAmount' => ['value' => '10.00']]))]);
expectSame('nor where neither told it', ['error', 1], [paymenthood_refund(['currency' => ''] + $refundParams)['status'], count($calls)]);
$reset([answer(200, paymentOf('06ABQ3Z1M8K2XRWD', 'captured', ['referenceId' => '43', 'capturedAmount' => ['value' => '10.00', 'currency' => 'USD']]))]);
$result = paymenthood_refund($refundParams);
expectSame('a payment of another invoice (a transaction id typed by hand) is not refunded from this one', ['error', 1, true],
    [$result['status'], count($calls), strpos($result['rawdata'], 'is not invoice #42\'s') !== false]);

$notice = function () {
    $flag = json_decode((string) PaymentHoodHandler::getGatewaySetting(PaymentHoodHandler::REFUND_NOTICE_SETTING), true);
    return is_array($flag) ? (string) $flag['message'] : '';
};
$reset([answer(200, $captured), $noRefunds, answer(202, ['refundId' => '06ABR2', 'paymentId' => '06ABQ3Z1M8K2XRWD',
    'status' => 'awaitingApproval', 'amount' => ['value' => '10.00', 'currency' => 'USD'], 'recorded' => false])]);
$result = paymenthood_refund($refundParams);
expectSame('one above the shop\'s limits (202) records nothing, and the admin is told it waits for approval', ['error', true],
    [$result['status'], strpos($notice(), 'approval') !== false]);
$sent = json_decode((string) ($calls[2]['body'] ?? ''), true);
expectSame('and the invoice notes it by its reference, so its event books the refund once it is made', true,
    strpos((string) Capsule::$tables['tblinvoices'][42]->notes, PaymentHoodInvoice::awaitingRefundNote((string) ($sent['referenceId'] ?? '?'))) !== false);
$reset([answer(200, $captured), $noRefunds, answer(202, ['status' => 'awaitingApproval'])]);
expectSame('a 202 without its refund\'s id is one waiting for approval too', true,
    strpos(paymenthood_refund($refundParams)['rawdata'], 'approval') !== false);

// One reference per refund of the capture, not per try. The reference a refund is sent with, the payment's refunds listed
// as given (PaymentHood then refuses it, which is no matter here).
$sentReference = function (array $listed) use (&$calls, $reset, $captured, $refundParams): ?string {
    $reset([answer(200, $captured), answer(200, $listed), problem(409, 'alreadyRefunded', 'The payment is refunded already.')]);
    paymenthood_refund($refundParams);
    $sent = json_decode((string) ($calls[2]['body'] ?? ''), true);
    return is_array($sent) && is_string($sent['referenceId'] ?? null) ? $sent['referenceId'] : null;
};
$first = (string) $sentReference([]);
$base = substr($first, 0, -1);
$of = function (string $number, string $status, string $refundId = '06ABR7') use ($base): array {
    return ['refundId' => $refundId, 'paymentId' => '06ABQ3Z1M8K2XRWD', 'referenceId' => $base . $number, 'status' => $status,
        'amount' => ['value' => '10.00', 'currency' => 'USD']];
};
// A refund of the payment booked in invoice 42's ledger, money out under its id.
Capsule::table('tblaccounts')->insert(['gateway' => 'paymenthood', 'invoiceid' => 42, 'transid' => '06ABR8', 'amountin' => '0.00',
    'fees' => '0.00', 'amountout' => '10.00']);
expectSame('a refund\'s reference is one per refund of the capture, not per try, as PaymentHood answers a used reference with its refund: '
    . 'the same while that refund is on its way, made and not booked here, waits for approval or its outcome was lost; the next once it '
    . 'failed, was rejected or is booked here; another capture\'s refunds are not counted',
    [true, $base . '1', $base . '1', $base . '1', $base . '1', $base . '2', $base . '2', $base . '3', $base . '1'],
    [preg_match('/\\Ainvoice-42-refund-[0-9a-f]{8}-1\\z/', $first) === 1,
        $sentReference([$of('1', 'pending')]), $sentReference([$of('1', 'succeeded')]), $sentReference([$of('1', 'awaitingApproval')]),
        $sentReference([$of('1', 'unknown')]), $sentReference([$of('1', 'failed')]), $sentReference([$of('1', 'rejected')]),
        $sentReference([$of('1', 'failed', '06ABR6'), $of('2', 'succeeded', '06ABR8')]),
        $sentReference([['refundId' => '06ABR9', 'referenceId' => 'invoice-42-refund-ffffffff-4', 'status' => 'failed']])]);

// Its answer lost, and not to be read back: PaymentHood may have made the refund, of which WHMCS records nothing.
$lostAnswers = [];
foreach (['no answer' => answer(0, ''), 'a proxy\'s error' => answer(502, '<html><body>Bad gateway</body></html>'),
             'an answer that names no refund' => answer(201, '{}')] as $name => $lost) {
    Capsule::$tables['tblinvoices'][42]->notes = '';
    $reset([answer(200, $captured), $noRefunds, $lost, answer(0, '')]);
    $result = paymenthood_refund($refundParams);
    $sent = json_decode((string) ($calls[2]['body'] ?? ''), true);
    $lostAnswers[$name] = [$result['status'], strpos($notice(), 'may have been made') !== false,
        strpos((string) Capsule::$tables['tblinvoices'][42]->notes, (string) ($sent['referenceId'] ?? '?')) !== false];
}
expectSame('one whose answer was lost, and could not be read back since, records nothing, the admin is told PaymentHood may have made it, and the invoice notes it by its reference',
    ['no answer' => ['error', true, true], 'a proxy\'s error' => ['error', true, true], 'an answer that names no refund' => ['error', true, true]],
    $lostAnswers);
$lostReference = (string) ($sent['referenceId'] ?? '?');
$reset([answer(200, $captured), answer(200, [$of('1', 'succeeded', '06ABR5')]), answer(200, $of('1', 'succeeded', '06ABR5'))]);
$result = paymenthood_refund($refundParams);
expectSame('"Refund again" names the same refund, which PaymentHood answers as it is (200), and WHMCS records it',
    [true, $lostReference, 'success', '06ABR5'], [strpos($notice(), 'Refund again: the retry names the same refund') !== false,
        json_decode((string) ($calls[2]['body'] ?? ''), true)['referenceId'] ?? null, $result['status'], $result['transid'] ?? null]);

// Booked in this invoice by its event meanwhile: WHMCS adds no second row.
Capsule::table('tblaccounts')->insert(['gateway' => 'paymenthood', 'invoiceid' => 42, 'transid' => '06ABR10', 'amountin' => '0.00',
    'fees' => '0.00', 'amountout' => '10.00']);
$reset([answer(200, $captured), $noRefunds, answer(201, ['refundId' => '06ABR10', 'paymentId' => '06ABQ3Z1M8K2XRWD', 'status' => 'succeeded'])]);
$result = paymenthood_refund($refundParams);
expectSame('one its event booked in this invoice meanwhile is refused as booked already, so WHMCS adds no second row; one WHMCS records is noted on the invoice first, which its event leaves to WHMCS',
    ['error', true, true], [$result['status'], strpos($notice(), 'already booked in this invoice') !== false,
        strpos((string) Capsule::$tables['tblinvoices'][42]->notes, 'Refund processed via PaymentHood (Refund: 06ABR5, succeeded') !== false]);

// An answer lost, or that names no status this module knows, is read back by the try's reference before it is taken as lost.
$readBack = [];
foreach (['a provider\'s refusal (500)' => [problem(500, 'internalError', 'An error occurred.'), ['status' => 'failed', 'failureReason' => 'Your card was declined.'], 'ended failed: Your card was declined.'],
             'a 201 that names no status' => [answer(201, ['refundId' => '06ABR11']), ['status' => 'succeeded'], ''],
             'a 502 naming the provider\'s capability' => [problem(502, 'providerCapability', 'The provider cannot refund through PaymentHood.'), ['status' => 'succeeded'], ''],
             'no answer, and the refund on its way' => [answer(0, ''), ['status' => 'pending'], 'may have stopped before it was sent']]
         as $name => [$answer, $try, $says]) {
    Capsule::$tables['tblinvoices'][42]->notes = '';
    PaymentHoodHandler::saveGatewaySetting(PaymentHoodHandler::REFUND_NOTICE_SETTING, '');
    $reset([answer(200, $captured), $noRefunds, $answer, answer(200, [$try + $of('1', 'pending', '06ABR11')])]);
    $result = paymenthood_refund($refundParams);
    $readBack[$name] = [$result['status'], $result['transid'] ?? null, $says === '' ? $notice() === '' : strpos($notice(), $says) !== false,
        strpos((string) Capsule::$tables['tblinvoices'][42]->notes, 'was not answered') !== false];
}
expectSame('one read back as it is: a provider\'s refusal (a 500) tells its reason, writes no note; a made refund is recorded, whatever the answer said (a 5xx naming the provider\'s capability is no refusal); one on its way may have stopped, and a retry goes on from it',
    ['a provider\'s refusal (500)' => ['error', null, true, false], 'a 201 that names no status' => ['success', '06ABR11', true, false],
        'a 502 naming the provider\'s capability' => ['success', '06ABR11', true, false],
        'no answer, and the refund on its way' => ['error', null, true, false]],
    $readBack);

// A 202 is an approval to wait for only where it says so.
Capsule::$tables['tblinvoices'][42]->notes = '';
$reset([answer(200, $captured), $noRefunds, answer(202, ['refundId' => '06ABR11', 'status' => 'queued']),
    answer(200, [['status' => 'succeeded'] + $of('1', 'pending', '06ABR11')])]);
$result = paymenthood_refund($refundParams);
expectSame('a 202 naming a status this module does not know is read back as any unclear answer, not taken for an approval to wait for',
    ['success', '06ABR11', 4], [$result['status'], $result['transid'] ?? null, count($calls)]);

// A proxy may answer (504) while PaymentHood still works on the try, and makes its refund after a read-back that found none.
Capsule::$tables['tblinvoices'][42]->notes = '';
$reset([answer(200, $captured), $noRefunds, answer(504, '<html><body>Gateway timeout</body></html>'), $noRefunds]);
$result = paymenthood_refund($refundParams);
expectSame('a try PaymentHood shows no refund of yet is no proof none was made: the admin is sent to the payment in PaymentHood\'s console before refunding any other way, never told no money was moved, and the invoice notes it',
    ['error', true, true, false, true], [$result['status'], strpos($notice(), 'shows no refund of this try yet') !== false,
        strpos($notice(), 'PaymentHood\'s console') !== false, strpos($notice(), 'No money was moved') !== false,
        strpos((string) Capsule::$tables['tblinvoices'][42]->notes, 'was not answered') !== false]);

// A list holding an entry that is no refund is no list.
$unreadable = [];
foreach (['a list holding null' => answer(200, [null]),
             'a refund without its id' => answer(200, [['referenceId' => $base . '1', 'status' => 'succeeded']])] as $name => $list) {
    Capsule::$tables['tblinvoices'][42]->notes = '';
    $reset([answer(200, $captured), $noRefunds, answer(0, ''), $list]);
    $result = paymenthood_refund($refundParams);
    $unreadable[$name] = [$result['status'], strpos($notice(), 'could not be asked for it since') !== false,
        strpos((string) Capsule::$tables['tblinvoices'][42]->notes, 'was not answered') !== false];
}
expectSame('a read-back list holding null, or a refund without its id, is read as no list, never as none or as a refund: the answer stays lost, and the invoice notes it',
    ['a list holding null' => ['error', true, true], 'a refund without its id' => ['error', true, true]], $unreadable);

// Two requests of one refund (a double click, two admins): the second comes before WHMCS wrote the first one's row.
Capsule::$tables['tblinvoices'][42]->notes = '';
$made12 = $of('1', 'succeeded', '06ABR12');
$reset([answer(200, $captured), answer(200, [$made12]), answer(200, $made12)]);
$first = paymenthood_refund($refundParams);
$reset([answer(200, $captured), answer(200, [$made12]), answer(200, $made12)]);
$second = paymenthood_refund($refundParams);
expectSame('a refund another request claimed for WHMCS\'s booking, not in the ledger yet, is refused to a second request, which is told to refresh the invoice: WHMCS adds no second row',
    ['success', 'error', true], [$first['status'], $second['status'], strpos($notice(), 'refresh the invoice') !== false]);

// A claim whose request ended without WHMCS's write (its WHMCS stopped after the answer), one of a time and one written
// before claims had one.
$takenOver = [];
foreach (['claimed five minutes ago' => ', claimed ' . gmdate('Y-m-d\TH:i:s\Z', time() - 300), 'claimed before claims had a time' => '']
         as $name => $time) {
    Capsule::$tables['tblinvoices'][42]->notes = 'Keep me' . "\n" . 'Refund processed via PaymentHood (Refund: 06ABR14, succeeded' . $time
        . '). Amount: 10.00 USD.';
    $reset([answer(200, $captured), answer(200, [$of('1', 'succeeded', '06ABR14')]), answer(200, $of('1', 'succeeded', '06ABR14'))]);
    $result = paymenthood_refund($refundParams);
    $notes = (string) Capsule::$tables['tblinvoices'][42]->notes;
    $takenOver[$name] = [$result['status'], $result['transid'] ?? null, substr_count($notes, '(Refund: 06ABR14,'),
        strpos($notes, 'Keep me') === 0, preg_match('/claimed (\S+Z)\)/', $notes, $claimedAt) === 1 && abs(time() - strtotime($claimedAt[1])) < 60];
}
expectSame('"Refund again" takes over a claim older than two minutes, whose request ended without WHMCS\'s write: its claim is this request\'s now, and WHMCS records the refund',
    ['claimed five minutes ago' => ['success', '06ABR14', 1, true, true], 'claimed before claims had a time' => ['success', '06ABR14', 1, true, true]],
    $takenOver);

// Paid and refunded from WHMCS, the refund's answer lost and not to be read back; PaymentHood made it, and its event comes.
Capsule::$tables['tblinvoices'][44] = (object) ['id' => 44, 'userid' => 5, 'status' => 'Paid', 'paymentmethod' => 'paymenthood',
    'total' => '10.00', 'notes' => ''];
Capsule::table('tblaccounts')->insert(['gateway' => 'paymenthood', 'invoiceid' => 44, 'transid' => '06ABQ3Z1PAID0044', 'amountin' => '10.00',
    'fees' => '0.00', 'amountout' => '0.00']);
$captured44 = paymentOf('06ABQ3Z1PAID0044', 'captured', ['referenceId' => '44', 'readyForFulfillment' => true,
    'capturedAmount' => ['value' => '10.00', 'currency' => 'USD']]);
$reset([answer(200, $captured44), $noRefunds, answer(0, ''), answer(0, '')]);
paymenthood_refund(['invoiceid' => 44, 'transid' => '06ABQ3Z1PAID0044'] + $refundParams);
$sent = json_decode((string) ($calls[2]['body'] ?? ''), true);
$refunds44 = answer(200, [['refundId' => '06ABR44', 'paymentId' => '06ABQ3Z1PAID0044', 'referenceId' => (string) ($sent['referenceId'] ?? ''),
    'status' => 'succeeded', 'amount' => ['value' => '10.00', 'currency' => 'USD'], 'createTime' => gmdate('Y-m-d\TH:i:s\Z', time() - 3600)]]);
$refunded44 = PaymentHoodMerchantApi::view($captured44 + ['refundedAmount' => ['value' => '10.00', 'currency' => 'USD']]);
$GLOBALS['paymenthoodTestLocalApi'] = 'paymenthoodFakeApi';
// The payment read again under the invoice's lock, then its refunds.
$reset([answer(200, $refunded44['raw']), $refunds44]);
$first = PaymentHoodInvoice::apply(44, 'app-live', $refunded44, PaymentHoodInvoice::SOURCE_EVENT);
$reset([answer(200, $refunded44['raw']), $refunds44]);
$again = PaymentHoodInvoice::apply(44, 'app-live', $refunded44, PaymentHoodInvoice::SOURCE_EVENT);
$GLOBALS['paymenthoodTestLocalApi'] = null;
expectSame('and its event, once that answer had its time, marks the invoice Refunded and books the refund, once however often it comes',
    [true, true, 'Refunded', 1], [$first['processed'], $again['processed'], Capsule::$tables['tblinvoices'][44]->status,
        count(Capsule::table('tblaccounts')->where('transid', '06ABR44')->where('amountout', '10.00')->get())]);

$reset([answer(200, $captured), $noRefunds, problem(403, 'forbidden', '')]);
$result = paymenthood_refund($refundParams);
expectSame('one the key may not make (403) tells the admin to turn on "Refund payments"', ['error', true],
    [$result['status'], strpos($result['rawdata'], '"Refund payments"') !== false]);

$reset([answer(200, $captured), $noRefunds, problem(409, 'alreadyRefunded', 'The payment is refunded already.')]);
expectSame('a payment refunded already says so', true, strpos(paymenthood_refund($refundParams)['rawdata'], 'refunded this payment already') !== false);

$reset([answer(200, $captured), $noRefunds, problem(409, 'refundOnItsWay', 'A refund of the payment is on its way: send it again with its own reference.')]);
expectSame('a refund of the payment made outside this WHMCS, on its way, sends the admin to PaymentHood\'s console', true,
    strpos(paymenthood_refund($refundParams)['rawdata'], 'see the payment in PaymentHood\'s console') !== false);

$reset([answer(200, $captured), $noRefunds, problem(400, 'providerCapability', 'The provider cannot refund through PaymentHood.')]);
expectSame('a provider that cannot refund through PaymentHood sends the admin to Mark as refund in the console', true,
    strpos(paymenthood_refund($refundParams)['rawdata'], 'Mark as refund') !== false);

$reset([answer(200, $captured), answer(503, '')]);
$result = paymenthood_refund($refundParams);
expectSame('nor is one made where the payment\'s refunds could not be read, as its reference is chosen by them', ['error', ['GET', 'GET'], true],
    [$result['status'], array_column($calls, 'method'), strpos($result['rawdata'], 'No money was moved') !== false]);

$reset([answer(200, $captured)]);
$result = paymenthood_refund(['amount' => '4.00'] + $refundParams);
expectSame('a part of the payment is refused before PaymentHood is asked, which refunds a payment whole', ['error', 1, true],
    [$result['status'], count($calls), strpos($result['rawdata'], 'whole: 10.00 USD') !== false]);

// Paid before 1.5.0: its transaction is the number PaymentHood's earlier API gave the payment, its invoice names no app.
Capsule::$tables['tblinvoices'][91] = (object) ['id' => 91, 'userid' => 5, 'status' => 'Paid', 'paymentmethod' => 'paymenthood',
    'total' => '10.00', 'notes' => ''];
$oldRefund = ['invoiceid' => 91, 'transid' => '3191', 'amount' => '10.00', 'currency' => 'USD', 'clientdetails' => ['userid' => 5]];
$captured91 = paymentOf('06ABQ3Z1PAID0091', 'captured', ['referenceId' => '91', 'readyForFulfillment' => true,
    'capturedAmount' => ['value' => '10.00', 'currency' => 'USD']]);
$reset([answer(200, ['payments' => []]), answer(200, ['payments' => [$captured91]]), $noRefunds,
    answer(201, ['refundId' => '06ABR9', 'paymentId' => '06ABQ3Z1PAID0091', 'status' => 'succeeded'])]);
$result = paymenthood_refund($oldRefund);
expectSame('an old invoice\'s payment, named by its number and no app, is looked up in both apps and refunded in the one that has it',
    ['success', ['https://127.0.0.1:1/v1/apps/app-live/payments?referenceId=91&pageSize=1',
        'https://127.0.0.1:1/v1/apps/app-sb/payments?referenceId=91&pageSize=1',
        'https://127.0.0.1:1/v1/apps/app-sb/payments/06ABQ3Z1PAID0091/refunds',
        'https://127.0.0.1:1/v1/apps/app-sb/payments/06ABQ3Z1PAID0091/refunds']],
    [$result['status'], array_column($calls, 'url')]);
$reset([answer(200, ['payments' => [$captured91]]), answer(200, ['payments' => [$captured91]])]);
$result = paymenthood_refund($oldRefund);
expectSame('one that both apps have is not refunded: the admin refunds the right one in the console', ['error', 2, true],
    [$result['status'], count($calls), strpos($result['rawdata'], 'both the live and the sandbox app') !== false]);
$reset([answer(200, ['payments' => []]), answer(200, ['payments' => []])]);
$result = paymenthood_refund($oldRefund);
expectSame('and one neither has is not found', ['error', true], [$result['status'], strpos($result['rawdata'], 'was not found') !== false]);

echo "-- a refund's notice on the next admin page\n";

$footer = $GLOBALS['paymenthoodTestHooks']['AdminAreaFooterOutput'][0];
PaymentHoodHandler::flagRefundNotice(42, 'Waits for approval </script><img src=x onerror=alert(1)>');
$page = (string) $footer([]);
$escaped = substr((string) json_encode('Waits for approval </script>', JSON_UNESCAPED_SLASHES | JSON_HEX_TAG), 1, -1);
expectSame('the next admin page shows it, its text escaped out of the script, with only a Close button', [true, false, true, false],
    [strpos($page, $escaped) !== false, strpos($page, '</script><img') !== false, strpos($page, 'id="phrn-close"') !== false,
        strpos($page, 'one-time-code') !== false]);
expectSame('once: the page after it shows nothing', '', (string) $footer([]));
PaymentHoodHandler::saveGatewaySetting(PaymentHoodHandler::REFUND_NOTICE_SETTING, json_encode(['invoiceId' => 42,
    'message' => 'Old', 'at' => time() - PaymentHoodHandler::REFUND_NOTICE_TTL - 1]));
expectSame('and one older than its time is never shown, and is cleared', ['', ''],
    [(string) $footer([]), (string) PaymentHoodHandler::getGatewaySetting(PaymentHoodHandler::REFUND_NOTICE_SETTING)]);

echo "-- what was logged\n";

$log = (string) json_encode($GLOBALS['paymenthoodTestLog']);
expectSame('no key is in the module log', [false, false], [strpos($log, 'ph_live_K1') !== false, strpos($log, 'KEY.live.old') !== false]);
expectSame('nor any exception\'s trace, which holds the arguments of every call', [], array_values(array_filter($GLOBALS['paymenthoodTestLog'], function ($entry) {
    return $entry['data'] !== null || (is_array($entry['response']) && isset($entry['response']['trace']));
})));

echo $failures === 0 ? "\nAll checks passed.\n" : "\n$failures check(s) failed.\n";
exit($failures === 0 ? 0 : 1);
