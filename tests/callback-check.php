<?php
// Plain-PHP checks for PaymentHood's callback (PaymentHoodCallback, whose answer modules/gateways/callback/paymenthood.php
// sends): an event answered 200 once it is processed and 503 where it may be later, so PaymentHood sends it again; one of a
// payment of no invoice of this WHMCS answered 200 and skipped; a body
// that is no event refused; the customer's return sent to the invoice's page as the payment ended, an invoice's number
// taken as text alone; and no exception's trace or message in an answer or the log. No WHMCS and no network:
// tests/support/fake-whmcs.php, and PaymentHood answered by a stand-in in this file.
//   php tests/callback-check.php
// Exits 1 when an expectation failed.

define('WHMCS', true);
define('PAYMENTHOOD_API_URL', 'https://127.0.0.1:1');
define('PAYMENTHOOD_CONSOLE_API_URL', 'https://127.0.0.1:1/api');
define('PAYMENTHOOD_CONSOLE_URL', 'https://127.0.0.1:1');

require __DIR__ . '/support/fake-whmcs.php';
require __DIR__ . '/../modules/addons/paymenthood/paymenthoodhandler.php';
require __DIR__ . '/../modules/addons/paymenthood/paymenthoodcallback.php';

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

function setting(string $name, string $value): void
{
    Capsule::table('tblpaymentgateways')->where('gateway', 'paymenthood')->where('setting', $name)->delete();
    Capsule::table('tblpaymentgateways')->insert(['gateway' => 'paymenthood', 'setting' => $name, 'value' => $value]);
}

function invoice(int $id, array $more = []): void
{
    Capsule::$tables['tblinvoices'][$id] = (object) array_merge(
        ['id' => $id, 'userid' => 5, 'status' => 'Unpaid', 'total' => '10.00', 'notes' => ''], $more);
}

function status(int $invoiceId): string
{
    return Capsule::$tables['tblinvoices'][$invoiceId]->status;
}

/** A v2 payment of an invoice, as v2 answers it. */
function v2Payment(string $invoiceId, string $status, array $more = []): array
{
    return array_merge([
        'paymentId' => 'P' . $invoiceId,
        'referenceId' => $invoiceId,
        'status' => $status,
        'amount' => ['value' => '10.00', 'currency' => 'USD'],
        'review' => ['status' => 'notRequired', 'reasons' => []],
        'readyForFulfillment' => false,
        'revision' => '1',
    ], $more);
}

function captured(string $invoiceId, string $amount = '10.00'): array
{
    return v2Payment($invoiceId, 'captured', ['readyForFulfillment' => true, 'capturedAmount' => ['value' => $amount, 'currency' => 'USD']]);
}

$webhookToken = str_repeat('7c', 32);
$bearer = 'Bearer ' . $webhookToken;
foreach (['LiveAppId' => 'app-live', 'LiveAppToken' => 'ph_live_Kq7Xb2', 'SandboxAppId' => 'app-sb', 'SandboxAppToken' => 'ph_sandbox_Zt4Rn8',
             'webhookToken' => $webhookToken, 'IsSandboxActivated' => '', 'activated' => '1'] as $name => $value) {
    setting($name, $value);
}
Capsule::table('tblconfiguration')->insert(['setting' => 'SystemURL', 'value' => 'https://shop.example.com']);
Capsule::$tables['tblclients'][5] = (object) ['id' => 5, 'currency' => 1];
Capsule::$tables['tblcurrencies'][1] = (object) ['id' => 1, 'code' => 'USD', 'default' => 1];
$GLOBALS['paymenthoodTestLocalApi'] = 'paymenthoodFakeApi';

// PaymentHood: the payments it holds, by the invoice they are of (their reference), and by their id. Down, or where
// $answersLeft is a number, down after that many answers.
$payments = [];
$down = false;
$answersLeft = null;
PaymentHoodV2::$transport = function (string $method, string $url, array $headers, ?string $body, int $timeout) use (&$payments, &$down, &$answersLeft) {
    if ($down || ($answersLeft !== null && $answersLeft-- <= 0)) {
        return ['status' => 0, 'body' => '', 'error' => 'Connection timed out after 30001 milliseconds'];
    }
    if (preg_match('~/payments\?referenceId=([0-9]+)~', $url, $match) === 1) {
        return ['status' => 200, 'body' => json_encode(['payments' => isset($payments[$match[1]]) ? [$payments[$match[1]]] : []])];
    }
    foreach ($payments as $payment) {
        if (substr($url, -strlen('/payments/' . $payment['paymentId'])) === '/payments/' . $payment['paymentId']) {
            return ['status' => 200, 'body' => json_encode($payment)];
        }
    }
    return ['status' => 404, 'body' => '{"status":404,"code":"notFound"}'];
};

echo "-- a body that is no event\n";

invoice(42);
$payments['42'] = captured('42');
$legacy = json_encode(['payment' => ['referenceId' => '42', 'paymentState' => 'Captured']]);
$answer = PaymentHoodCallback::post($legacy, [], $bearer, time());
expectSame('a webhook of the merchant API\'s version 1, which is gone, is refused, 400, and changes nothing', [400, 'Unpaid'],
    [$answer['status'], status(42)]);
expectSame('so is a body that is no JSON', 400, PaymentHoodCallback::post('{"payment":', [], $bearer, time())['status']);
expectSame('and one whose specversion is no text', 400, PaymentHoodCallback::post('{"specversion":false}', [], $bearer, time())['status']);

echo "-- an event\n";

$secret = 'whsec_' . base64_encode(str_repeat("\x11\x22\x33\xfe", 8));
setting('LiveWebhookSigningSecret', $secret);
$event = function (string $paymentId) use ($secret, $bearer) {
    $body = json_encode(['specversion' => '1.0', 'id' => 'e1', 'source' => '/v2/apps/app-live', 'type' => 'payment.updated',
        'data' => ['paymentId' => $paymentId]], JSON_UNESCAPED_SLASHES);
    $now = time();
    $headers = ['webhook-id' => 'msg_1', 'webhook-timestamp' => (string) $now, 'webhook-signature' => 'v1,'
        . base64_encode(hash_hmac('sha256', 'msg_1.' . $now . '.' . $body, base64_decode(substr($secret, 6)), true))];
    return PaymentHoodCallback::post($body, $headers, $bearer, $now);
};

invoice(46);
$payments['46'] = captured('46');
Capsule::$lockResult = 0;
$answer = $event('P46');
Capsule::$lockResult = 1;
expectSame('an event not applied now is answered 503, as JSON', [503, '{"status":"not processed","reason":"payment"}', ['Content-Type: application/json']],
    [$answer['status'], $answer['body'], $answer['headers']]);
expectSame('and once applied, 200', [200, 'Paid'], [$event('P46')['status'], status(46)]);

// Read for the event, then not again under the invoice's lock.
invoice(51);
$payments['51'] = captured('51');
$answersLeft = 1;
$answer = $event('P51');
$answersLeft = null;
expectSame('an event whose payment could not be read again under the invoice\'s lock is answered 503, and changes nothing', [503, 'Unpaid'],
    [$answer['status'], status(51)]);

// A payment of no invoice of this WHMCS is answered as processed, so PaymentHood does not send it again for days.
$payments['5d1f0a3c-8e2b-4f6a-9c1d-7b3e2a4f6c80'] = captured('5d1f0a3c-8e2b-4f6a-9c1d-7b3e2a4f6c80');
expectSame('an event of a payment whose reference is no invoice\'s number is answered 200, skipped',
    [200, '{"status":"processed","reason":"not_an_invoice"}'],
    array_values(array_intersect_key($event('P5d1f0a3c-8e2b-4f6a-9c1d-7b3e2a4f6c80'), ['status' => 0, 'body' => 0])));
$payments['99'] = captured('99');
expectSame('and one of an invoice this WHMCS does not have, 200, skipped, no invoice made of it',
    [200, '{"status":"processed","reason":"unknown_invoice"}', false],
    array_merge(array_values(array_intersect_key($event('P99'), ['status' => 0, 'body' => 0])), [isset(Capsule::$tables['tblinvoices'][99])]));

echo "-- the customer's return\n";

$location = function (array $answer): string {
    return $answer['status'] === 302 ? substr((string) ($answer['headers'][0] ?? ''), strlen('Location: ')) : 'HTTP ' . $answer['status'];
};

invoice(47);
$payments['47'] = captured('47', '6.00');
expectSame('a part paid leaves the invoice unpaid, and its page shows the payment pending, not paid',
    ['https://shop.example.com/viewinvoice.php?id=47&paymentpending=true', 'Unpaid'], [$location(PaymentHoodCallback::browserReturn('47')), status(47)]);
invoice(48);
$payments['48'] = captured('48');
expectSame('one paid in full shows it paid', 'https://shop.example.com/viewinvoice.php?id=48&paymentsuccess=true',
    $location(PaymentHoodCallback::browserReturn('48')));
invoice(49);
$payments['49'] = v2Payment('49', 'failed');
expectSame('one that failed shows it failed', 'https://shop.example.com/viewinvoice.php?id=49&paymentfailed=true',
    $location(PaymentHoodCallback::browserReturn('49')));
invoice(50);
$payments['50'] = captured('50');
Capsule::$lockResult = 0;
expectSame('one not applied now shows it pending', 'https://shop.example.com/viewinvoice.php?id=50&paymentpending=true',
    $location(PaymentHoodCallback::browserReturn('50')));
Capsule::$lockResult = 1;
$down = true;
expectSame('one whose payment PaymentHood did not answer goes to its invoice, pending, never a 5xx a proxy would replace',
    'https://shop.example.com/viewinvoice.php?id=48&paymentpending=true', $location(PaymentHoodCallback::browserReturn('48')));
$down = false;
invoice(52);
$payments['52'] = captured('52');
$answersLeft = 1;
expectSame('so does one whose payment was found, but could not be read again under the invoice\'s lock, which changes nothing',
    ['https://shop.example.com/viewinvoice.php?id=52&paymentpending=true', 'Unpaid'], [$location(PaymentHoodCallback::browserReturn('52')), status(52)]);
$answersLeft = null;
expectSame('an invoice\'s number alone is taken', ['HTTP 400', 'HTTP 400', 'HTTP 400'],
    [$location(PaymentHoodCallback::browserReturn('100/../57')), $location(PaymentHoodCallback::browserReturn(null)),
        $location(PaymentHoodCallback::browserReturn(['50']))]);

echo "-- what was answered and logged\n";

Capsule::$failingTables = ['tblpaymentgateways'];
$answer = $event('P42');
Capsule::$failingTables = [];
expectSame('an event that failed unexpectedly is answered 500 without its message', [500, '{"error":"Internal error"}'], [$answer['status'], $answer['body']]);
$failed = array_values(array_filter($GLOBALS['paymenthoodTestLog'], function ($entry) {
    return $entry['action'] === 'callback_webhook_post_exception';
}));
expectSame('and logged by its class and message, no trace', [['class', 'error'], null],
    [array_keys($failed[0]['response'] ?? []), array_key_exists('data', $failed[0] ?? []) ? $failed[0]['data'] : 'no entry']);

$log = (string) json_encode($GLOBALS['paymenthoodTestLog']);
expectSame('no key, signing secret or webhook token is in the module log', [false, false, false],
    [strpos($log, 'ph_live_Kq7Xb2') !== false, strpos($log, substr($secret, 6)) !== false, strpos($log, $webhookToken) !== false]);

echo $failures === 0 ? "\nAll checks passed.\n" : "\n$failures check(s) failed.\n";
exit($failures === 0 ? 0 : 1);
