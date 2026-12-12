<?php
// Plain-PHP checks for the merchant API's events at the callback (PaymentHoodMerchantApi::takeEvent()): the Bearer token,
// the Standard Webhooks signature, the app an event names by its source (its old form too), the payment read back with
// that app's key, a payment of no invoice of this WHMCS skipped, and what a payment's state does to its invoice
// (PaymentHoodMerchantApi::view(), which the callback applies). No WHMCS and no network: tests/support/fake-whmcs.php, and
// PaymentHood answered by a stand-in in this file.
//   php tests/event-check.php
// Exits 1 when an expectation failed.

define('WHMCS', true);

require __DIR__ . '/support/fake-whmcs.php';
require __DIR__ . '/../modules/addons/paymenthood/paymenthoodhandler.php';

use WHMCS\Database\Capsule;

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

/** Standard Webhooks' headers of a body, signed with a secret ("whsec_" and the key's base64). */
function signed(string $body, string $secret, int $timestamp, string $id = 'msg_2Bq3Y8n0cJkqv1Wd'): array
{
    $key = base64_decode(substr($secret, 6));
    return [
        'webhook-id' => $id,
        'webhook-timestamp' => (string) $timestamp,
        'webhook-signature' => 'v1,' . base64_encode(hash_hmac('sha256', $id . '.' . $timestamp . '.' . $body, $key, true)),
    ];
}

/** A CloudEvent of a payment's change, as PaymentHood writes it; its source in the form of one made before /v1, where asked. */
function paymentEvent(string $appId, string $paymentId, string $type = 'payment.updated', string $sourcePrefix = ''): string
{
    return json_encode([
        'specversion' => '1.0',
        'id' => '5f0c7f6e-2a8e-4c86-9a8c-0f1d4a0c2f11',
        'source' => $sourcePrefix . '/apps/' . $appId,
        'type' => $type,
        'subject' => 'payments/' . $paymentId,
        'time' => '2026-12-02T09:31:12.4410000Z',
        'datacontenttype' => 'application/json',
        'data' => ['paymentId' => $paymentId, 'revision' => '639010134724410000'],
    ], JSON_UNESCAPED_SLASHES);
}

/** A payment, as GET /v1/apps/{appId}/payments/{paymentId} answers it. */
function paymentOf(string $paymentId, string $referenceId, string $status, array $more = []): array
{
    return array_merge([
        'paymentId' => $paymentId,
        'referenceId' => $referenceId,
        'status' => $status,
        'amount' => ['value' => '10.00', 'currency' => 'USD'],
        'captureMode' => 'automatic',
        'review' => ['status' => 'notRequired', 'reasons' => []],
        'readyForFulfillment' => false,
        'revision' => '639010134724410000',
        'createTime' => '2026-12-02T09:30:00Z',
        'updateTime' => '2026-12-02T09:31:12Z',
    ], $more);
}

$now = 1785000000;
$liveSecret = 'whsec_' . base64_encode(str_repeat("\x11\x22\x33\xfe", 8));
$sandboxSecret = 'whsec_' . base64_encode(str_repeat("\x44\x55\xfb\xef", 8));
$webhookToken = str_repeat('7c', 32);
$settings = [
    'LiveAppId' => 'app-live', 'LiveAppToken' => 'ph_live_Kq7Xb2', 'LiveWebhookSigningSecret' => $liveSecret,
    'SandboxAppId' => 'app-sb', 'SandboxAppToken' => 'ph_sandbox_Zt4Rn8', 'SandboxWebhookSigningSecret' => $sandboxSecret,
    'webhookToken' => $webhookToken, 'IsSandboxActivated' => '', 'activated' => '1',
];
foreach ($settings as $setting => $value) {
    Capsule::table('tblpaymentgateways')->insert(['gateway' => 'paymenthood', 'setting' => $setting, 'value' => $value]);
}
foreach ([42, 43] as $invoiceId) {
    Capsule::$tables['tblinvoices'][$invoiceId] = (object) ['id' => $invoiceId, 'status' => 'Unpaid'];
}

// PaymentHood: the payments it holds, by id, and every call it was made.
$payments = [];
$calls = [];
$paymentReply = null;
PaymentHoodMerchantApi::$transport = function (string $method, string $url, array $headers, ?string $body, int $timeout) use (&$payments, &$calls, &$paymentReply) {
    $calls[] = ['method' => $method, 'url' => $url, 'headers' => $headers];
    if ($paymentReply !== null) {
        return $paymentReply;
    }

    $id = rawurldecode(substr($url, strrpos($url, '/') + 1));
    return isset($payments[$id])
        ? ['status' => 200, 'body' => json_encode($payments[$id])]
        : ['status' => 404, 'body' => '{"status":404,"code":"notFound","detail":"Payment was not found."}'];
};

$bearer = 'Bearer ' . $webhookToken;
$take = function (string $body, array $headers, string $authorization = '') use ($bearer, $now) {
    return PaymentHoodMerchantApi::takeEvent($body, json_decode($body, true), $headers, $authorization !== '' ? $authorization : $bearer, $now);
};

echo "-- the signature (Standard Webhooks)\n";

// The specification's own example (standardwebhooks.com), which its libraries verify.
expectSame("the specification's example is valid", 'valid', PaymentHoodMerchantApi::verifySignature('{"test": 2432232314}', [
    'webhook-id' => 'msg_p5jXN8AQM9LWM0D4loKWxJek',
    'webhook-timestamp' => '1614265330',
    'webhook-signature' => 'v1,g0hM9SsE+OTPJTGt/tmIKtSyZlE3uFJELVlNIOLJ1OE=',
], 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw', 1614265330));

$body = paymentEvent('app-live', '06ABQ3Z1M8K2XRWD');
$headers = signed($body, $liveSecret, $now);
$verify = function (string $body, array $headers, string $secret, int $at) {
    return PaymentHoodMerchantApi::verifySignature($body, $headers, $secret, $at);
};
expectSame('an event signed with its secret is valid', 'valid', $verify($body, $headers, $liveSecret, $now));
expectSame('one changed byte of the body is a mismatch', 'mismatch', $verify($body . ' ', $headers, $liveSecret, $now));
expectSame('another secret is a mismatch', 'mismatch', $verify($body, $headers, $sandboxSecret, $now));
expectSame('300 s old is inside the window', 'valid', $verify($body, $headers, $liveSecret, $now + 300));
expectSame('301 s old is outside it', 'outside_window', $verify($body, $headers, $liveSecret, $now + 301));
expectSame('301 s ahead is outside it too', 'outside_window', $verify($body, $headers, $liveSecret, $now - 301));
$age = null;
PaymentHoodMerchantApi::verifySignature($body, $headers, $liveSecret, $now + 400, $age);
expectSame('the age is told for an outside_window refusal', 400, $age);
expectSame('a signature on another id is a mismatch', 'mismatch',
    $verify($body, ['webhook-id' => 'msg_other'] + $headers, $liveSecret, $now));
expectSame('one of several signatures may match', 'valid', $verify($body,
    ['webhook-signature' => 'v1,' . base64_encode(str_repeat('x', 32)) . ' ' . $headers['webhook-signature']] + $headers, $liveSecret, $now));
expectSame('a signature of another version is not one', 'malformed',
    $verify($body, ['webhook-signature' => 'v1a,' . substr($headers['webhook-signature'], 3)] + $headers, $liveSecret, $now));
expectSame('a timestamp that is not digits is malformed', 'malformed',
    $verify($body, ['webhook-timestamp' => '1785000000.5'] + $headers, $liveSecret, $now));
foreach (['webhook-id', 'webhook-timestamp', 'webhook-signature'] as $name) {
    $without = $headers;
    unset($without[$name]);
    expectSame("without $name it is missing", 'missing', $verify($body, $without, $liveSecret, $now));
}
expectSame('with no secret stored it is never taken', 'unverifiable', $verify($body, $headers, '', $now));
expectSame('the headers are found as $_SERVER names them', 'valid', $verify($body, [
    'WEBHOOK_ID' => $headers['webhook-id'], 'WEBHOOK_TIMESTAMP' => $headers['webhook-timestamp'],
    'WEBHOOK_SIGNATURE' => $headers['webhook-signature'],
], $liveSecret, $now));
expectSame('and as getallheaders() does', 'valid', $verify($body, [
    'Webhook-Id' => $headers['webhook-id'], 'Webhook-Timestamp' => $headers['webhook-timestamp'],
    'Webhook-Signature' => $headers['webhook-signature'],
], $liveSecret, $now));
$base64Url = 'whsec_' . rtrim(strtr(substr($liveSecret, 6), '+/', '-_'), '=');
expectSame('a secret made before the standard (base64url) is read as PaymentHood reads it', 'valid',
    $verify($body, $headers, $base64Url, $now));

echo "-- an event, taken\n";

$payments['06ABQ3Z1M8K2XRWD'] = paymentOf('06ABQ3Z1M8K2XRWD', '42', 'captured', [
    'capturedAmount' => ['value' => '10.00', 'currency' => 'USD'],
    'readyForFulfillment' => true,
    'gatewayId' => '6f1c2b0a-3d4e-4f5a-8b9c-0d1e2f3a4b5c',
    'provider' => ['type' => 'stripe', 'transactionId' => 'pi_3Q'],
    'fees' => [
        'platformFee' => ['value' => '0.10', 'currency' => 'USD'],
        'providerFee' => ['value' => '0.59', 'currency' => 'USD'],
        'net' => ['value' => '9.31', 'currency' => 'USD'],
        'isProviderFeeActual' => true,
    ],
]);
$taken = $take($body, $headers);
expectSame('a signed event of a payment is taken: its invoice, by the payment read back', [200, 'payment', 'app-live', 42],
    [$taken['status'], $taken['reason'], $taken['appId'] ?? null, $taken['invoiceId'] ?? null]);
expectSame('the payment is read with its app\'s key', ['GET', 'https://merchant-api.paymenthood.com/v1/apps/app-live/payments/06ABQ3Z1M8K2XRWD',
    'Authorization: Bearer ph_live_Kq7Xb2'], [$calls[0]['method'] ?? null, $calls[0]['url'] ?? null, $calls[0]['headers'][0] ?? null]);
$payment = $taken['payment'] ?? [];
expectSame('a captured payment ready to fulfil is recorded: its id the transaction, its fee PaymentHood\'s and the provider\'s, its provider\'s word with a capital',
    ['Captured', '06ABQ3Z1M8K2XRWD', 0.69, 'Stripe', '10.00', 'USD', '10.00'],
    [$payment['state'] ?? null, $payment['transactionId'] ?? null, $payment['fee'] ?? null, $payment['provider'] ?? null,
        $payment['amount'] ?? null, $payment['currency'] ?? null, $payment['capturedAmount'] ?? null]);
expectSame('a provider\'s word with a capital, where PaymentHood\'s list does not name it, as the invoices paid before name theirs; none '
    . 'for no word', ['PayPal', 'AuthorizeNet', 'JpMorganElectronicCheck', null, null],
    [PaymentHoodMerchantApi::capitalized('payPal'), PaymentHoodMerchantApi::capitalized('authorizeNet'),
        PaymentHoodMerchantApi::capitalized('jpMorganElectronicCheck'), PaymentHoodMerchantApi::capitalized(''),
        PaymentHoodMerchantApi::capitalized(null)]);

// A provider is named as PaymentHood's list of providers names it: GET /v1/providers, with no key, kept an hour.
$providers = ['status' => 200, 'body' => json_encode([
    ['type' => 'authorizeNet', 'name' => 'Authorize.Net', 'logo' => 'https://checkout.paymenthood.com/api/provider-logos/authorizenet.webp',
        'darkLogo' => null],
    ['type' => 'payPal', 'name' => 'PayPal', 'logo' => null, 'darkLogo' => null],
    ['type' => 'stripe', 'name' => 'Stripe', 'logo' => null, 'darkLogo' => null],
])];
$keptProviders = function (): array {
    $kept = json_decode((string) Capsule::setting(PaymentHoodMerchantApi::PROVIDERS_SETTING), true);
    return is_array($kept) ? $kept : [];
};
// So many seconds later: the times kept are that much older.
$ageProviders = function (int $seconds) use ($keptProviders): void {
    $kept = $keptProviders();
    foreach (['readAt', 'triedAt'] as $field) {
        if (is_int($kept[$field] ?? null)) {
            $kept[$field] -= $seconds;
        }
    }
    PaymentHoodHandler::saveGatewaySetting(PaymentHoodMerchantApi::PROVIDERS_SETTING, (string) json_encode($kept));
};
Capsule::table('tblpaymentgateways')->where('setting', PaymentHoodMerchantApi::PROVIDERS_SETTING)->delete();
$calls = [];
$paymentReply = $providers;
$named = PaymentHoodMerchantApi::providerName('authorizeNet');
$paymentReply = null;
expectSame('a provider is named as PaymentHood\'s list of providers names it, read with no key: authorizeNet is Authorize.Net',
    ['Authorize.Net', [['method' => 'GET', 'url' => 'https://merchant-api.paymenthood.com/v1/providers', 'headers' => ['Accept: application/json']]]],
    [$named, $calls]);
$calls = [];
expectSame('the list is kept: another provider is named with no call, one it does not name by its word with a capital, a payment\'s too',
    [['PayPal', 'Klasha', 'Authorize.Net'], []],
    [[PaymentHoodMerchantApi::providerName('payPal'), PaymentHoodMerchantApi::providerName('klasha'),
        PaymentHoodMerchantApi::view(paymentOf('P', '42', 'captured', ['provider' => ['type' => 'authorizeNet']]))['provider']], $calls]);
$ageProviders(PaymentHoodMerchantApi::PROVIDERS_SECONDS);
$paymentReply = ['status' => 500, 'body' => '{"status":500,"code":"internalError","traceId":"00-2"}'];
$stale = PaymentHoodMerchantApi::providerName('authorizeNet');
$staleCalls = count($calls);
$retried = PaymentHoodMerchantApi::providerName('authorizeNet');
expectSame('an hour later it is read again; a read that failed keeps the last list\'s names, and is tried again five minutes later, not before',
    ['Authorize.Net', 1, 'Authorize.Net', 1], [$stale, $staleCalls, $retried, count($calls)]);
$ageProviders(PaymentHoodMerchantApi::PROVIDERS_RETRY_SECONDS);
$paymentReply = $providers;
expectSame('five minutes later it is read again', ['Authorize.Net', 2], [PaymentHoodMerchantApi::providerName('authorizeNet'), count($calls)]);
Capsule::table('tblpaymentgateways')->where('setting', PaymentHoodMerchantApi::PROVIDERS_SETTING)->delete();
$paymentReply = ['status' => 0, 'body' => '', 'error' => 'Connection timed out after 5001 milliseconds'];
expectSame('with no list ever read and PaymentHood not answering, a provider is named by its word with a capital', 'AuthorizeNet',
    PaymentHoodMerchantApi::providerName('authorizeNet'));
$paymentReply = null;
$calls = [];
expectSame('a payment of the earlier words (gateway, appFee) names no provider and no fee', [null, 0.0],
    (function (array $view): array {
        return [$view['provider'], $view['fee']];
    })(PaymentHoodMerchantApi::view(paymentOf('P', '42', 'captured', ['gateway' => ['type' => 'Stripe'],
        'fees' => ['appFee' => ['value' => '0.10', 'currency' => 'USD']]]))));

// An event made before PaymentHood's paths moved to /v1 names its app as /v2/apps/{appId}, and a person may send it again
// for 90 days: it is taken as one of today's.
$calls = [];
$oldBody = paymentEvent('app-live', '06ABQ3Z1M8K2XRWD', 'payment.updated', '/v2');
$taken = $take($oldBody, signed($oldBody, $liveSecret, $now));
expectSame('an event whose source names its app in the old form (/v2/apps/{appId}) is taken as one of today\'s', [200, 'payment', 'app-live', 42, 1],
    [$taken['status'], $taken['reason'], $taken['appId'] ?? null, $taken['invoiceId'] ?? null, count($calls)]);
$apps = PaymentHoodMerchantApi::connection()['apps'];
expectSame('the source names an app as /apps/{appId}, or /v2/apps/{appId}, and no other way',
    ['app-live', 'app-sb', 'app-live', null, null, null, null, null, null],
    array_map(function ($source) use ($apps) {
        $app = PaymentHoodMerchantApi::appOfSource($source, $apps);
        return $app['appId'] ?? null;
    }, ['/apps/app-live', '/apps/app-sb', '/v2/apps/app-live', '/v1/apps/app-live', '/v3/apps/app-live', 'apps/app-live',
        '/apps/app-live/payments', '/apps/app-other', null]));

// The store takes live payments: its sandbox app's payment event is skipped, so a test payment never settles or cancels
// an invoice; in sandbox mode it is taken, with that app's secret and key.
$calls = [];
$payments['06ABQ3Z1SANDBOX1'] = paymentOf('06ABQ3Z1SANDBOX1', '43', 'failed', ['failureReason' => 'Card declined']);
$sandboxBody = paymentEvent('app-sb', '06ABQ3Z1SANDBOX1');
$taken = $take($sandboxBody, signed($sandboxBody, $sandboxSecret, $now));
expectSame('in live mode the sandbox app\'s payment event is answered 200 and skipped, its payment not read',
    [200, 'sandbox_event_in_live_mode', false, []], [$taken['status'], $taken['reason'], isset($taken['payment']), $calls]);
Capsule::table('tblpaymentgateways')->where('setting', 'IsSandboxActivated')->update(['value' => 'on']);
$taken = $take($sandboxBody, signed($sandboxBody, $sandboxSecret, $now));
expectSame('in sandbox mode it is taken, its app the one its source names', [200, 'app-sb', 43, 'Authorization: Bearer ph_sandbox_Zt4Rn8'],
    [$taken['status'], $taken['appId'] ?? null, $taken['invoiceId'] ?? null, $calls[0]['headers'][0] ?? null]);
$calls = [];
$taken = $take($body, $headers);
expectSame('and the live app\'s events are taken in either mode', [200, 'app-live'], [$taken['status'], $taken['appId'] ?? null]);
Capsule::table('tblpaymentgateways')->where('setting', 'IsSandboxActivated')->update(['value' => '']);
expectSame('an event signed with the other app\'s secret is refused', [401, 'signature_mismatch'],
    array_values(array_intersect_key($take($sandboxBody, signed($sandboxBody, $liveSecret, $now)), ['status' => 0, 'reason' => 0])));

// An app the store holds a token of PaymentHood's earlier API of (a connection made before 1.5.0): it reads no payment.
Capsule::table('tblpaymentgateways')->where('setting', 'LiveAppToken')->update(['value' => 'KEY.live.old']);
$calls = [];
$taken = $take($body, $headers);
expectSame('an event of an app the store holds no shop key of is not taken (409), and its payment not read', [409, 'outdated_key', []],
    [$taken['status'], $taken['reason'], $calls]);
Capsule::table('tblpaymentgateways')->where('setting', 'LiveAppToken')->update(['value' => 'ph_live_Kq7Xb2']);

echo "-- an event, refused\n";

$calls = [];
$refused = function (array $taken) {
    return [$taken['status'], $taken['reason'], isset($taken['payment'])];
};
expectSame('a wrong Bearer token is refused, 401', [401, 'bearer_mismatch', false],
    $refused($take($body, $headers, 'Bearer ' . str_repeat('0', 64))));
expectSame('so is none', [401, 'bearer_mismatch', false], $refused($take($body, $headers, 'Basic abc')));
expectSame('an old timestamp is refused, 401', [401, 'signature_outside_window', false],
    $refused($take($body, signed($body, $liveSecret, $now - 600))));
expectSame('a wrong signature is refused, 401', [401, 'signature_mismatch', false],
    $refused($take($body, ['webhook-signature' => 'v1,' . base64_encode(str_repeat('y', 32))] + $headers)));
expectSame('an unsigned event is refused, 401', [401, 'signature_missing', false], $refused($take($body, [])));
$otherApp = paymentEvent('app-of-another-store', '06ABQ3Z1M8K2XRWD');
expectSame('an event of an app this store is not connected to is refused, 404', [404, 'unknown_app', false],
    $refused($take($otherApp, signed($otherApp, $liveSecret, $now))));
expectSame('and no payment was read for any of them', [], $calls);

$testEvent = json_encode(['specversion' => '1.0', 'id' => 'e1', 'source' => '/apps/app-live', 'type' => 'test',
    'subject' => 'shops/1', 'time' => '2026-12-02T09:31:12Z', 'data' => ['shopId' => '1']]);
expectSame('a test event is answered 200 and does nothing', [200, 'test', false], $refused($take($testEvent, signed($testEvent, $liveSecret, $now))));
$otherType = paymentEvent('app-live', '06ABQ3Z1M8K2XRWD', 'payment.disputed');
expectSame('a type this plugin does not know is skipped, 200', [200, 'type_skipped', false],
    $refused($take($otherType, signed($otherType, $liveSecret, $now))));
expectSame('and neither read a payment', [], $calls);

$noPayment = json_encode(['specversion' => '1.0', 'id' => 'e2', 'source' => '/apps/app-live', 'type' => 'payment.updated', 'data' => []]);
expectSame('a payment event that names no payment is refused, 400', [400, 'no_payment_id', false],
    $refused($take($noPayment, signed($noPayment, $liveSecret, $now))));

// A payment of no invoice of this WHMCS can never be taken here: a 4xx would be sent again for days, so it is skipped.
$skippedLines = function (int $from, string $paymentId): array {
    return array_values(array_filter(array_slice($GLOBALS['paymenthoodTestLog'], $from), function ($entry) use ($paymentId) {
        return in_array($entry['action'], ['callback_event_skipped', 'callback_event_refused'], true)
            && ($entry['response']['paymentId'] ?? null) === $paymentId;
    }));
};
foreach (['5d1f0a3c-8e2b-4f6a-9c1d-7b3e2a4f6c80', 'INV-42', '42a', '0', '007', '-1', '100/../57', '12345678901'] as $referenceId) {
    $payments['06ABQ3Z1NOTINVOI'] = paymentOf('06ABQ3Z1NOTINVOI', $referenceId, 'captured', ['readyForFulfillment' => true]);
    $notInvoice = paymentEvent('app-live', '06ABQ3Z1NOTINVOI');
    $logFrom = count($GLOBALS['paymenthoodTestLog']);
    expectSame("a payment whose reference is \"$referenceId\", not an invoice's number, is answered 200 and skipped", [200, 'not_an_invoice', false],
        $refused($take($notInvoice, signed($notInvoice, $liveSecret, $now))));
    $lines = $skippedLines($logFrom, '06ABQ3Z1NOTINVOI');
    expectSame("and logged once as skipped, with its payment and reference", [1, 'callback_event_skipped', 'not_an_invoice', $referenceId],
        [count($lines), $lines[0]['action'] ?? null, $lines[0]['response']['reason'] ?? null, $lines[0]['response']['referenceId'] ?? null]);
}

$payments['06ABQ3Z1OTHERSTO'] = paymentOf('06ABQ3Z1OTHERSTO', '44', 'captured', ['readyForFulfillment' => true]);
$otherStore = paymentEvent('app-live', '06ABQ3Z1OTHERSTO');
$logFrom = count($GLOBALS['paymenthoodTestLog']);
expectSame('a payment of an invoice this WHMCS does not have (another store of the shop) is answered 200 and skipped', [200, 'unknown_invoice', false],
    $refused($take($otherStore, signed($otherStore, $liveSecret, $now))));
$lines = $skippedLines($logFrom, '06ABQ3Z1OTHERSTO');
expectSame('and logged once as skipped, with its payment and reference', [1, 'callback_event_skipped', 'unknown_invoice', '44'],
    [count($lines), $lines[0]['action'] ?? null, $lines[0]['response']['reason'] ?? null, $lines[0]['response']['referenceId'] ?? null]);
expectSame('neither touched an invoice', ['Unpaid', 'Unpaid', false],
    [Capsule::$tables['tblinvoices'][42]->status, Capsule::$tables['tblinvoices'][43]->status, isset(Capsule::$tables['tblinvoices'][44])]);
$calls = [];
expectSame('but one wrongly signed is still refused, 401, its payment not read', [401, 'signature_mismatch', false, []],
    array_merge($refused($take($otherStore, signed($otherStore, $sandboxSecret, $now))), [$calls]));

$unknown = paymentEvent('app-live', '06ABQ3Z1UNKNOWN0');
expectSame('a payment PaymentHood does not know is refused, 404', [404, 'payment_not_found', false],
    $refused($take($unknown, signed($unknown, $liveSecret, $now))));
$paymentReply = ['status' => 500, 'body' => '{"status":500,"code":"internalError","traceId":"00-1"}'];
expectSame('a payment that could not be read may be taken later: 503, and PaymentHood sends it again', [503, 'payment_not_read', false],
    $refused($take($body, $headers)));
$paymentReply = ['status' => 0, 'body' => '', 'error' => 'Connection timed out after 30001 milliseconds'];
expectSame('so may one when PaymentHood did not answer', [503, 'payment_not_read', false], $refused($take($body, $headers)));
$paymentReply = ['status' => 200, 'body' => json_encode(paymentOf('06ABQ3Z1ANOTHER0', '42', 'captured', ['readyForFulfillment' => true]))];
expectSame('and one PaymentHood answered with another payment than the event\'s: 503', [503, 'payment_mismatch', false],
    $refused($take($body, $headers)));
$paymentReply = null;

foreach (['42' => true, '1' => true, '4294967295' => true, '0' => false, '042' => false, ' 42' => false, '42 ' => false, '4.2' => false,
             '12345678901' => false, '' => false] as $value => $isNumber) {
    expectSame("\"$value\" " . ($isNumber ? 'is' : 'is not') . ' an invoice\'s number (the browser\'s return takes one alone, as events do)',
        $isNumber, PaymentHoodMerchantApi::isInvoiceNumber((string) $value));
}

echo "-- a payment's state, as the callback applies it\n";

$state = function (array $payment): array {
    $view = PaymentHoodMerchantApi::view($payment);
    return [$view['state'], $view['stateLabel'], $view['isUnusedExpiry'], $view['isOpen']];
};
expectSame('captured and ready to fulfil: Captured, recorded', ['Captured', 'Captured', false, false],
    $state(paymentOf('P', '42', 'captured', ['readyForFulfillment' => true])));
expectSame('captured with a refunded amount, of a capture that tells no amount: Refunded, a refund to check, never taken against the amount asked for',
    ['Refunded', 'Refund to check', false, false], $state(paymentOf('P', '42', 'captured', ['refundedAmount' => ['value' => '10.00', 'currency' => 'USD']])));
expectSame('and so not in full: its money is not taken as gone back', [false, false],
    (function (array $view): array {
        return [$view['isRefundedInFull'], $view['isReversed']];
    })(PaymentHoodMerchantApi::view(paymentOf('P', '42', 'captured', ['refundedAmount' => ['value' => '10.00', 'currency' => 'USD']]))));
$refund = function (array $more): array {
    $view = PaymentHoodMerchantApi::view(paymentOf('P', '42', 'captured', array_merge(['capturedAmount' => ['value' => '10.00', 'currency' => 'USD'],
        'refundedAmount' => ['value' => '10.00', 'currency' => 'USD']], $more)));
    return [$view['state'], $view['stateLabel'], $view['isRefundedInFull'] ?? null, $view['isReversed'] ?? null];
};
expectSame('refunded what was captured, in its currency, nothing on its way: Refunded in full, its money gone back', ['Refunded', 'Refunded', true, true],
    $refund([]));
expectSame('refunded less: Refunded in part, its money not all gone back', ['Refunded', 'Refunded in part', false, false],
    $refund(['refundedAmount' => ['value' => '4.00', 'currency' => 'USD']]));
expectSame('nor in full while a refund is on its way, its outcome is unknown, or it is in another currency than the capture', [false, false, false],
    [$refund(['pendingOperation' => 'refund'])[2], $refund(['lastOperationResult' => 'unknown'])[2],
        $refund(['refundedAmount' => ['value' => '10.00', 'currency' => 'EUR']])[2]]);
expectSame('each named by its amounts: the whole on its way, or of an outcome unknown, is no refund in part; another currency is to check',
    ['Refund on its way', 'Refund outcome unknown', 'Refunded in part', 'Refund to check'],
    [$refund(['pendingOperation' => 'refund'])[1], $refund(['lastOperationResult' => 'unknown'])[1],
        $refund(['refundedAmount' => ['value' => '4.00', 'currency' => 'USD'], 'lastOperationResult' => 'unknown'])[1],
        $refund(['refundedAmount' => ['value' => '10.00', 'currency' => 'EUR']])[1]]);
$kwd = function (string $refunded) use ($refund): array {
    return $refund(['capturedAmount' => ['value' => '10.004', 'currency' => 'KWD'], 'refundedAmount' => ['value' => $refunded, 'currency' => 'KWD']]);
};
expectSame('compared to their last decimal (a currency of three): 10.001 of 10.004 is a refund in part, though both are 10.00 in two, and 10.004 or 10.0040 in full',
    [[false, 'Refunded in part'], [true, 'Refunded'], [true, 'Refunded']],
    [[$kwd('10.001')[2], $kwd('10.001')[1]], [$kwd('10.004')[2], $kwd('10.004')[1]], [$kwd('10.0040')[2], $kwd('10.0040')[1]]]);
expectSame('a refund of a capture of 0.00 is never in full: its money is not taken as gone back', [false, false, 'Refund to check'],
    [$refund(['capturedAmount' => ['value' => '0.00', 'currency' => 'USD'], 'refundedAmount' => ['value' => '5.00', 'currency' => 'USD']])[2],
        $refund(['capturedAmount' => ['value' => '0.00', 'currency' => 'USD'], 'refundedAmount' => ['value' => '5.00', 'currency' => 'USD']])[3],
        $refund(['capturedAmount' => ['value' => '0.00', 'currency' => 'USD'], 'refundedAmount' => ['value' => '5.00', 'currency' => 'USD']])[1]]);
expectSame('amounts written one way: 8.0, 8 and 8.000 are 8.00, 10.005 stays, 010.50 is 10.50; no amount is null',
    ['8.00', '8.00', '8.00', '10.005', '10.50', null], [PaymentHoodMerchantApi::normalizeMoney('8.0'), PaymentHoodMerchantApi::normalizeMoney('8'),
        PaymentHoodMerchantApi::normalizeMoney('8.000'), PaymentHoodMerchantApi::normalizeMoney('10.005'), PaymentHoodMerchantApi::normalizeMoney('010.50'),
        PaymentHoodMerchantApi::normalizeMoney('ten')]);
expectSame('amounts compared as text, never as floats', [-1, 0, 1, 1, null, null],
    [PaymentHoodMerchantApi::compareMoney('9.99', '10.00'), PaymentHoodMerchantApi::compareMoney('010.50', '10.5'), PaymentHoodMerchantApi::compareMoney('100', '99.999'),
        PaymentHoodMerchantApi::compareMoney('0.001', '0'), PaymentHoodMerchantApi::compareMoney('ten', '10'), PaymentHoodMerchantApi::compareMoney(10.0, '10')]);
$lost = PaymentHoodMerchantApi::view(paymentOf('P', '42', 'captured', ['dispute' => ['status' => 'lost']]));
expectSame('a dispute lost: Disputed, its money gone back, not refunded', ['Disputed', false, true],
    [$lost['state'], $lost['isRefundedInFull'] ?? null, $lost['isReversed'] ?? null]);
expectSame('captured and held for review: nothing changes yet', ['Held for review', 'Held for review', false, false],
    $state(paymentOf('P', '42', 'captured', ['review' => ['status' => 'held', 'reasons' => ['velocity']]])));
expectSame('captured with an open dispute, not ready: nothing changes', ['Disputed', 'Disputed', false, false],
    $state(paymentOf('P', '42', 'captured', ['dispute' => ['status' => 'open']])));
expectSame('failed: Failed', ['Failed', 'Failed', false, false], $state(paymentOf('P', '42', 'failed')));
expectSame('canceled: Failed, as today', ['Failed', 'Canceled', false, false], $state(paymentOf('P', '42', 'canceled')));
expectSame('expired: Failed as an unused expiry (no "payment failed" mail for a renewal)', ['Failed', 'Expired', true, false],
    $state(paymentOf('P', '42', 'expired')));
expectSame('created: on its way, and open to a new checkout session', ['Created', 'Created', false, true],
    $state(paymentOf('P', '42', 'created')));
expectSame('pending: on its way, and open', ['Pending', 'Pending', false, true], $state(paymentOf('P', '42', 'pending')));
expectSame('authorized: on its way', ['Authorized', 'Authorized', false, false], $state(paymentOf('P', '42', 'authorized')));
expectSame('a payment with no fees yet has none', 0.0, PaymentHoodMerchantApi::view(paymentOf('P', '42', 'captured'))['fee']);
expectSame('a status this plugin does not know, or a payment without its id, is not acted on', [false, false, true],
    [PaymentHoodMerchantApi::view(paymentOf('P', '42', 'settling'))['actionable'], PaymentHoodMerchantApi::view(paymentOf('', '42', 'captured'))['actionable'],
        PaymentHoodMerchantApi::view(paymentOf('P', '42', 'captured'))['actionable']]);
expectSame('a payment\'s captured currency is its captured amount\'s', 'EUR',
    PaymentHoodMerchantApi::view(paymentOf('P', '42', 'captured', ['capturedAmount' => ['value' => '9.00', 'currency' => 'EUR']]))['capturedCurrency']);

echo "-- what was logged\n";

$log = (string) json_encode($GLOBALS['paymenthoodTestLog']);
$leaked = [];
foreach ([$liveSecret, $sandboxSecret, substr($liveSecret, 6), $webhookToken, 'ph_live_Kq7Xb2', 'ph_sandbox_Zt4Rn8'] as $secret) {
    if (strpos($log, $secret) !== false) {
        $leaked[] = $secret;
    }
}
expectSame('no signing secret, key or webhook token is in the module log', [], $leaked);
$reasons = array_column(array_column(array_filter($GLOBALS['paymenthoodTestLog'], function ($entry) {
    return $entry['action'] === 'callback_event_refused';
}), 'response'), 'reason');
expectSame('every refusal is logged by its reason', true, in_array('bearer_mismatch', $reasons, true)
    && in_array('signature_outside_window', $reasons, true) && in_array('no_payment_id', $reasons, true));
expectSame('and a payment of no invoice of this WHMCS is never logged as refused', false,
    in_array('not_an_invoice', $reasons, true) || in_array('unknown_invoice', $reasons, true));

echo $failures === 0 ? "\nAll checks passed.\n" : "\n$failures check(s) failed.\n";
exit($failures === 0 ? 0 : 1);
