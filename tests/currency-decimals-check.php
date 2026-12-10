<?php
// Plain-PHP checks for amounts in their currency's own decimals (ISO 4217: JPY none, USD two, KWD three), which
// PaymentHood's merchant API v2 holds a value to: "1234.00" of JPY is refused. What is sent (a payment, a renewal), what a
// refund is checked and noted by, and what is read back and recorded (a capture, a refund) are each in their currency's
// decimals; a fraction the currency can't hold is sent as it is, for PaymentHood to refuse, never rounded. No WHMCS and no
// network: tests/support/fake-whmcs.php, and PaymentHood answered by a stand-in in this file.
//   php tests/currency-decimals-check.php
// Exits 1 when an expectation failed.

define('WHMCS', true);
define('PAYMENTHOOD_API_URL', 'https://127.0.0.1:1');
define('PAYMENTHOOD_CONSOLE_API_URL', 'https://127.0.0.1:1/api');
define('PAYMENTHOOD_CONSOLE_URL', 'https://127.0.0.1:1');

require __DIR__ . '/support/fake-whmcs.php';
require __DIR__ . '/../modules/gateways/paymenthood.php';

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

function answer(int $status, $body): array
{
    return ['status' => $status, 'body' => is_string($body) ? $body : json_encode($body)];
}

/** A v2 payment in yen, as v2 answers it. */
function yenPayment(string $paymentId, string $referenceId, string $status, array $more = []): array
{
    return array_merge([
        'paymentId' => $paymentId,
        'referenceId' => $referenceId,
        'status' => $status,
        'amount' => ['value' => '1234', 'currency' => 'JPY'],
        'captureMode' => 'automatic',
        'review' => ['status' => 'notRequired', 'reasons' => []],
        'readyForFulfillment' => false,
        'revision' => '1',
        'updateTime' => gmdate('Y-m-d\TH:i:s\Z', time() - 60),
    ], $more);
}

function yenCaptured(string $paymentId, string $referenceId, array $more = []): array
{
    return yenPayment($paymentId, $referenceId, 'captured', array_merge([
        'capturedAmount' => ['value' => '1234', 'currency' => 'JPY'],
        'readyForFulfillment' => true,
        'gateway' => ['type' => 'Stripe', 'transactionId' => 'pi_1'],
        'fees' => ['appFee' => ['value' => '12', 'currency' => 'JPY'], 'providerFee' => ['value' => '40', 'currency' => 'JPY'],
            'net' => ['value' => '1182', 'currency' => 'JPY'], 'isProviderFeeActual' => true],
    ], $more));
}

/** An unpaid PaymentHood invoice of the client, in the client's currency, with its pending order (200 + its id). */
function invoice(int $id, int $clientId, string $total): void
{
    Capsule::$tables['tblorders'][200 + $id] = (object) ['id' => 200 + $id, 'invoiceid' => $id, 'userid' => $clientId,
        'status' => 'Pending', 'paymentmethod' => 'paymenthood'];
    Capsule::$tables['tblinvoices'][$id] = (object) ['id' => $id, 'userid' => $clientId, 'status' => 'Unpaid',
        'paymentmethod' => 'paymenthood', 'subtotal' => $total, 'tax' => '0.00', 'tax2' => '0.00', 'credit' => '0.00',
        'total' => $total, 'notes' => ''];
    Capsule::$tables['tblinvoiceitems'][$id] = (object) ['id' => $id, 'invoiceid' => $id, 'type' => 'Hosting', 'relid' => $id,
        'description' => 'Annual plan', 'amount' => $total, 'taxed' => '0'];
}

/** The invoice's rows of WHMCS's ledger: transaction id, amount in, fees, amount out. */
function ledger(int $invoiceId): array
{
    $rows = [];
    foreach (Capsule::$tables['tblaccounts'] ?? [] as $row) {
        if ((int) $row->invoiceid === $invoiceId) {
            $rows[] = [$row->transid, $row->amountin, $row->fees, $row->amountout];
        }
    }
    return $rows;
}

function logged(string $action): array
{
    return array_values(array_filter($GLOBALS['paymenthoodTestLog'], function ($entry) use ($action) {
        return $entry['action'] === $action;
    }));
}

// PaymentHood: each call takes the next answer a check lines up and is recorded; with none lined up (null), a payment is
// read from those it holds, by its id or by an invoice's reference, and a payment's refunds are $refundsAnswer.
$calls = [];
$answers = [];
$payments = [];
$refundsAnswer = answer(200, []);
PaymentHoodV2::$transport = function (string $method, string $url, array $headers, ?string $body, int $timeout) use (&$calls, &$answers, &$payments, &$refundsAnswer) {
    $calls[] = ['method' => $method, 'url' => $url, 'body' => $body];
    if ($answers !== null) {
        return array_shift($answers) ?? ['status' => 0, 'body' => '', 'error' => 'no answer lined up'];
    }
    if (preg_match('~/payments/([^/?]+)\z~', $url, $match) === 1) {
        $id = rawurldecode($match[1]);
        return isset($payments[$id]) ? answer(200, $payments[$id]) : answer(404, ['status' => 404, 'code' => 'notFound']);
    }
    if (preg_match('~/payments\?referenceId=([0-9]+)~', $url, $match) === 1) {
        $found = array_values(array_filter($payments, function ($payment) use ($match) {
            return ($payment['referenceId'] ?? null) === $match[1];
        }));
        return answer(200, ['payments' => array_slice($found, 0, 1)]);
    }

    return $refundsAnswer;
};

$reset = function (?array $lined) use (&$calls, &$answers) {
    $calls = [];
    $answers = $lined;
};

/** The amount of the payment the last calls posted. */
$postedAmount = function () use (&$calls) {
    foreach ($calls as $call) {
        if ($call['method'] === 'POST' && preg_match('~/payments\z~', $call['url']) === 1) {
            return json_decode((string) $call['body'], true)['amount'] ?? null;
        }
    }
    return null;
};

Capsule::table('tblconfiguration')->insert(['setting' => 'SystemURL', 'value' => 'https://shop.example.com/']);
foreach (['type' => 'Invoices', 'activated' => '1', 'IsSandboxActivated' => '', 'LiveAppId' => 'app-live', 'SandboxAppId' => 'app-sb',
             'webhookToken' => str_repeat('7c', 32), 'LiveAppToken' => 'ph_live_K1', 'SandboxAppToken' => 'ph_sandbox_K1'] as $name => $value) {
    Capsule::table('tblpaymentgateways')->insert(['gateway' => 'paymenthood', 'setting' => $name, 'value' => $value]);
}
Capsule::$tables['tblcurrencies'][1] = (object) ['id' => 1, 'code' => 'USD', 'default' => 1];
Capsule::$tables['tblcurrencies'][3] = (object) ['id' => 3, 'code' => 'JPY', 'default' => 0];
Capsule::$tables['tblclients'][5] = (object) ['id' => 5, 'firstname' => 'Ada', 'lastname' => 'Lovelace', 'email' => 'ada@example.com',
    'currency' => 3];
Capsule::$tables['tblclients'][6] = (object) ['id' => 6, 'firstname' => 'Grace', 'lastname' => 'Hopper', 'email' => 'grace@example.com',
    'currency' => 1];
Capsule::$tables['tbladmins'][1] = (object) ['id' => 1, 'username' => 'admin', 'disabled' => 0];

echo "-- a currency's decimals, as PaymentHood's table has them\n";

expectSame('JPY and ISO 4217\'s other currencies of no decimals have none, BHD and its kind three, CLF and UYW four, any other two',
    [0, 0, 0, 0, 3, 3, 4, 4, 2, 2, 2],
    [PaymentHoodCurrency::decimalsOf('JPY'), PaymentHoodCurrency::decimalsOf('KRW'), PaymentHoodCurrency::decimalsOf('VND'),
        PaymentHoodCurrency::decimalsOf('XOF'), PaymentHoodCurrency::decimalsOf('KWD'), PaymentHoodCurrency::decimalsOf('TND'),
        PaymentHoodCurrency::decimalsOf('CLF'), PaymentHoodCurrency::decimalsOf('UYW'), PaymentHoodCurrency::decimalsOf('USD'),
        PaymentHoodCurrency::decimalsOf('EUR'), PaymentHoodCurrency::decimalsOf('')]);
expectSame('a code in any case and with spaces is the same currency', [0, 3], [PaymentHoodCurrency::decimalsOf(' jpy '), PaymentHoodCurrency::decimalsOf('kwd')]);
expectSame('the table is ISO 4217\'s, as PaymentHood\'s CurrencyMinorUnits has it: 17 currencies of no decimals, 7 of three, 2 of four',
    [17, 7, 2], [count(array_keys(PaymentHoodCurrency::NON_TWO_DECIMALS, 0, true)), count(array_keys(PaymentHoodCurrency::NON_TWO_DECIMALS, 3, true)),
        count(array_keys(PaymentHoodCurrency::NON_TWO_DECIMALS, 4, true))]);

expectSame('an amount is written in its currency\'s decimals: WHMCS\'s 1234.00 of JPY is "1234", 12.5 of USD "12.50", 1.5 of KWD "1.500"',
    ['1234', '1234', '1234', '12.50', '12.50', '10.00', '1.500', '1.2345', '0.50'],
    [PaymentHoodCurrency::format('1234.00', 'JPY'), PaymentHoodCurrency::format(1234, 'JPY'), PaymentHoodCurrency::format(1234.0, 'jpy'),
        PaymentHoodCurrency::format(12.5, 'USD'), PaymentHoodCurrency::format('12.50', 'USD'), PaymentHoodCurrency::format('10', 'USD'),
        PaymentHoodCurrency::format('1.5', 'KWD'), PaymentHoodCurrency::format('1.2345', 'CLF'), PaymentHoodCurrency::format('.5', 'EUR')]);
expectSame('a float\'s noise is the amount it stands for', ['1234', '0.30'],
    [PaymentHoodCurrency::format(1233.9999999999998, 'JPY'), PaymentHoodCurrency::format(0.1 + 0.2, 'USD')]);
expectSame('a fraction the currency can\'t hold is written as it is, never rounded', ['1234.56', '1234.5', '10.005'],
    [PaymentHoodCurrency::format('1234.56', 'JPY'), PaymentHoodCurrency::format(1234.5, 'JPY'), PaymentHoodCurrency::format('10.005', 'USD')]);

echo "-- a payment sends its amount in its currency's decimals\n";

$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['SCRIPT_FILENAME'] = '/var/www/whmcs/viewinvoice.php';
$_POST = ['paymentmethod' => 'paymenthood'];
$_GET = [];
$sessionUrl = 'https://checkout-api.example.test/api/sessions/link';
$opened = function (string $paymentId, string $referenceId) use ($sessionUrl): array {
    return [
        answer(200, ['payments' => []]),
        answer(201, yenPayment($paymentId, $referenceId, 'created')),
        answer(201, ['sessionId' => 'S1', 'paymentId' => $paymentId, 'url' => $sessionUrl, 'status' => 'open']),
    ];
};

invoice(42, 5, '1234.00');
$reset($opened('06ABQ3Z1M8K2XJPY', '42'));
$page = PaymentHoodHandler::handleInvoice(['invoiceid' => 42, 'amount' => '1234.00', 'currency' => 'JPY', 'clientdetails' => ['userid' => 5]]);
expectSame('a JPY invoice of 1234.00 sends "1234": JPY has no decimals, and PaymentHood refuses "1234.00"',
    [['value' => '1234', 'currency' => 'JPY'], true], [$postedAmount(), strpos($page, json_encode($sessionUrl)) !== false]);

invoice(43, 6, '12.50');
$reset($opened('06ABQ3Z1M8K2XUSD', '43'));
PaymentHoodHandler::handleInvoice(['invoiceid' => 43, 'amount' => 12.5, 'currency' => 'USD', 'clientdetails' => ['userid' => 6]]);
expectSame('a USD invoice of 12.5 sends "12.50"', ['value' => '12.50', 'currency' => 'USD'], $postedAmount());

invoice(44, 5, '1234.56');
$GLOBALS['paymenthoodTestAdminNotifications'] = [];
$reset([answer(200, ['payments' => []]), answer(400, ['type' => 'https://paymenthood.com/developer/v2/#errors', 'status' => 400,
    'code' => 'badRequest', 'detail' => "JPY takes no decimals: '1234.56' has 2.", 'traceId' => '00-abc'])]);
$page = PaymentHoodHandler::handleInvoice(['invoiceid' => 44, 'amount' => '1234.56', 'currency' => 'JPY', 'clientdetails' => ['userid' => 5]]);
$refused = logged('api_v2_refused');
expectSame('a yen fraction (from tax) is sent as it is, never rounded to another amount: PaymentHood refuses it, the customer is told the payment '
    . 'could not start, and the admins hear PaymentHood\'s reason, as of any refusal',
    [['value' => '1234.56', 'currency' => 'JPY'], ['GET', 'POST'], true, true, "JPY takes no decimals: '1234.56' has 2."],
    [$postedAmount(), array_column($calls, 'method'), strpos($page, 'We could not start your payment') !== false,
        strpos($GLOBALS['paymenthoodTestAdminNotifications'][0]['body'] ?? '', 'HTTP 400 badRequest: JPY takes no decimals') !== false,
        end($refused)['response']['detail'] ?? null]);
$_SERVER['REQUEST_METHOD'] = 'GET';
$_POST = [];

echo "-- a renewal charges its balance in its currency's decimals\n";

invoice(45, 5, '1234.00');
$charge = new ReflectionMethod(PaymentHoodHandler::class, 'chargeRenewalV2');
$charge->setAccessible(true);
$reset([answer(200, ['payments' => []]), answer(201, yenPayment('06ABQ3Z1RENEWJPY', '45', 'pending'))]);
$result = $charge->invoke(null, 'app-live', 'ph_live_K1', 5, 45, '1234.00', 'JPY');
expectSame('a JPY renewal of 1234.00 charges "1234"', ['success', ['value' => '1234', 'currency' => 'JPY']], [$result['status'], $postedAmount()]);

echo "-- a refund of a JPY payment\n";

$captured = yenCaptured('06ABQ3Z1M8K2XJPY', '42');
$refundParams = ['invoiceid' => 42, 'transid' => '06ABQ3Z1M8K2XJPY', 'amount' => '1234.00', 'currency' => 'JPY', 'clientdetails' => ['userid' => 5]];
$reset([answer(200, $captured), answer(200, []), answer(201, ['refundId' => '06ABR1JPY', 'paymentId' => '06ABQ3Z1M8K2XJPY',
    'status' => 'succeeded', 'amount' => ['value' => '1234', 'currency' => 'JPY'], 'recorded' => false])]);
$result = paymenthood_refund($refundParams);
$sent = json_decode((string) ($calls[2]['body'] ?? ''), true);
expectSame('WHMCS\'s refund of 1234.00 is the whole of a "1234" capture: refunded whole (v2 takes no amount: it refunds what was captured), '
    . 'and noted in yen', ['success', ['reason' => 'WHMCS refund of invoice #42'], true],
    [$result['status'], array_diff_key((array) $sent, ['referenceId' => 0]),
        strpos((string) Capsule::$tables['tblinvoices'][42]->notes, 'Amount: 1234 JPY.') !== false]);

$reset([answer(200, $captured)]);
$result = paymenthood_refund(['amount' => '1000.00'] + $refundParams);
expectSame('a part of it is refused before PaymentHood is asked, naming the whole in yen', ['error', 1, true],
    [$result['status'], count($calls), strpos($result['rawdata'], 'PaymentHood refunds a payment whole: 1234 JPY.') !== false]);

echo "-- a JPY payment read back\n";

$GLOBALS['paymenthoodTestLocalApi'] = 'paymenthoodFakeApi';
$reset(null);
invoice(46, 5, '1234.00');
$payments['P46'] = yenCaptured('P46', '46');
$result = PaymentHoodInvoice::apply(46, 'app-live', PaymentHoodV2::view($payments['P46']), PaymentHoodInvoice::SOURCE_EVENT);
expectSame('a capture read back as "1234" of JPY is recorded on its invoice of 1234.00 as paid in full, its fee (12 + 40) with it, its order accepted',
    [['processed' => true, 'outcome' => 'paymentsuccess'], [['P46', '1234.00', '52.00', '0.00']], 'Paid', 'Active'],
    [$result, ledger(46), Capsule::$tables['tblinvoices'][46]->status, Capsule::$tables['tblorders'][246]->status]);
expectSame('and is no amount mismatch', [], logged('callback_captured_amount_mismatch'));

$payments['P46'] = yenCaptured('P46', '46', ['refundedAmount' => ['value' => '1234', 'currency' => 'JPY'], 'readyForFulfillment' => false]);
$refundsAnswer = answer(200, [['refundId' => 'R46', 'status' => 'succeeded', 'amount' => ['value' => '1234', 'currency' => 'JPY'],
    'createTime' => gmdate('Y-m-d\TH:i:s\Z', time() - 3600)]]);
$result = PaymentHoodInvoice::apply(46, 'app-live', PaymentHoodV2::view($payments['P46']), PaymentHoodInvoice::SOURCE_EVENT);
expectSame('its refund read back as "1234" is a refund in full of the 1234.00 invoice: marked Refunded, and booked as 1234 out',
    [true, 'Refunded', ['R46', '0.00', '0.00', '1234']],
    [$result['processed'], Capsule::$tables['tblinvoices'][46]->status, ledger(46)[1] ?? null]);

invoice(47, 5, '1234.00');
$payments['P47'] = yenCaptured('P47', '47', ['refundedAmount' => ['value' => '234', 'currency' => 'JPY'], 'readyForFulfillment' => false]);
PaymentHoodInvoice::apply(47, 'app-live', PaymentHoodV2::view($payments['P47']), PaymentHoodInvoice::SOURCE_EVENT);
expectSame('one refunded in part before WHMCS recorded it is noted in yen, as PaymentHood tells it', [true, [], 'Unpaid'],
    [strpos((string) Capsule::$tables['tblinvoices'][47]->notes, 'PaymentHood payment P47, refunded in part: paid 1234 JPY, refunded 234 JPY.') !== false,
        ledger(47), Capsule::$tables['tblinvoices'][47]->status]);

echo $failures === 0 ? "\nAll checks passed.\n" : "\n$failures check(s) failed.\n";
exit($failures === 0 ? 0 : 1);
