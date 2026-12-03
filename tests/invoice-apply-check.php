<?php
// Plain-PHP checks for what a PaymentHood payment's state does to its WHMCS invoice (PaymentHoodInvoice::apply()), for
// the customer's return, an event and the renewal cron alike: a captured payment recorded by its captured
// amount and its orders accepted once the invoice is paid, a failed one's invoice cancelled under the invoice's lock, a
// refund marked and added to the ledger once, an invoice bound to its app, and every step that did not go through left
// for a later try. No WHMCS and no network: tests/support/fake-whmcs.php answers WHMCS's API over its stand-in tables,
// and PaymentHood is a stand-in here.
//   php tests/invoice-apply-check.php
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

/** An invoice of client 5, whose currency is USD: WHMCS's tblinvoices has no currency of its own. */
function invoice(int $id, array $more = []): void
{
    Capsule::$tables['tblinvoices'][$id] = (object) array_merge(
        ['id' => $id, 'userid' => 5, 'status' => 'Unpaid', 'total' => '10.00', 'notes' => ''], $more);
}

function order(int $id, int $invoiceId, string $status = 'Pending'): void
{
    Capsule::$tables['tblorders'][$id] = (object) ['id' => $id, 'invoiceid' => $invoiceId, 'status' => $status];
}

/** A payment WHMCS recorded on the invoice through the gateway: its capture. */
function capture(int $invoiceId, string $transactionId, string $amount = '10.00'): void
{
    Capsule::table('tblaccounts')->insert(['gateway' => 'paymenthood', 'invoiceid' => $invoiceId, 'transid' => $transactionId,
        'amountin' => $amount, 'fees' => '0.00', 'amountout' => '0.00']);
}

function status(int $invoiceId): string
{
    return Capsule::$tables['tblinvoices'][$invoiceId]->status;
}

function notes(int $invoiceId): string
{
    return Capsule::$tables['tblinvoices'][$invoiceId]->notes;
}

function orderStatus(int $orderId): string
{
    return Capsule::$tables['tblorders'][$orderId]->status;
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

/** An invoice's custom field, as the callback keeps it. */
function setField(int $invoiceId, string $name, string $value): void
{
    $fieldId = Capsule::table('tblcustomfields')->where('type', 'invoice')->where('fieldname', $name)->value('id');
    if (!$fieldId) {
        Capsule::table('tblcustomfields')->insert(['type' => 'invoice', 'fieldname' => $name]);
        $fieldId = Capsule::table('tblcustomfields')->where('type', 'invoice')->where('fieldname', $name)->value('id');
    }
    Capsule::table('tblcustomfieldsvalues')->insert(['fieldid' => $fieldId, 'relid' => $invoiceId, 'value' => $value]);
}

function field(int $invoiceId, string $name): string
{
    return PaymentHoodInvoice::customField($invoiceId, $name);
}

/** The module log's entries of an action. */
function logged(string $action): array
{
    return array_values(array_filter($GLOBALS['paymenthoodTestLog'], function ($entry) use ($action) {
        return $entry['action'] === $action;
    }));
}

/** How many mails WHMCS was asked to send. */
function mails(): int
{
    return count(array_filter($GLOBALS['paymenthoodTestApiCalls'], function ($call) {
        return $call[0] === 'SendEmail';
    }));
}

/** A v2 payment, as v2 answers it, seen as the plugin acts on it. */
function payment(string $paymentId, string $status, array $more = []): array
{
    return PaymentHoodV2::view(array_merge([
        'paymentId' => $paymentId,
        'referenceId' => '1',
        'status' => $status,
        'amount' => ['value' => '10.00', 'currency' => 'USD'],
        'review' => ['status' => 'notRequired', 'reasons' => []],
        'readyForFulfillment' => false,
        'revision' => '1',
    ], $more));
}

function captured(string $paymentId, array $more = []): array
{
    return payment($paymentId, 'captured', array_merge([
        'capturedAmount' => ['value' => '10.00', 'currency' => 'USD'],
        'readyForFulfillment' => true,
        'gateway' => ['type' => 'Stripe', 'transactionId' => 'pi_1'],
        'fees' => ['appFee' => ['value' => '0.10', 'currency' => 'USD'], 'providerFee' => ['value' => '0.59', 'currency' => 'USD'],
            'net' => ['value' => '9.31', 'currency' => 'USD'], 'isProviderFeeActual' => true],
    ], $more));
}

function refunded(string $paymentId): array
{
    return captured($paymentId, ['refundedAmount' => ['value' => '10.00', 'currency' => 'USD'], 'readyForFulfillment' => false]);
}

/** A refund of a payment, as GET .../payments/{paymentId}/refunds lists it. */
function refund(string $refundId, string $status, array $more = []): array
{
    return array_merge(['refundId' => $refundId, 'status' => $status, 'amount' => ['value' => '10.00', 'currency' => 'USD']], $more);
}

/** A time as v2 gives it (UTC), so many seconds ago. */
function ago(int $seconds): string
{
    return gmdate('Y-m-d\TH:i:s\Z', time() - $seconds);
}

/** The invoice's note of a refund the gateway was answered for, as its claim writes it, claimed so many seconds ago. */
function claimNote(string $refundId, int $secondsAgo): string
{
    return 'Refund processed via PaymentHood (Refund: ' . $refundId . ', succeeded, claimed ' . ago($secondsAgo) . '). Amount: 10.00 USD.';
}

function apply(int $invoiceId, array $payment, string $source = PaymentHoodInvoice::SOURCE_EVENT, string $appId = 'app-live'): array
{
    return PaymentHoodInvoice::apply($invoiceId, $appId, $payment, $source);
}

foreach (['LiveAppId' => 'app-live', 'LiveAppToken' => 'ph_live_K', 'SandboxAppId' => 'app-sb', 'SandboxAppToken' => 'ph_sandbox_K',
             'IsSandboxActivated' => '', 'activated' => '1'] as $setting => $value) {
    Capsule::table('tblpaymentgateways')->insert(['gateway' => 'paymenthood', 'setting' => $setting, 'value' => $value]);
}
Capsule::$tables['tblclients'][5] = (object) ['id' => 5, 'currency' => 1];
Capsule::$tables['tblcurrencies'][1] = (object) ['id' => 1, 'code' => 'USD', 'default' => 1];
Capsule::$tables['tblcurrencies'][2] = (object) ['id' => 2, 'code' => 'EUR', 'default' => 0];
Capsule::$tables['tbladmins'][1] = (object) ['id' => 1, 'username' => 'admin', 'disabled' => 0];
Capsule::$tables['tblemailtemplates'][1] = (object) ['id' => 1, 'name' => 'Invoice Payment Failed'];
$GLOBALS['paymenthoodTestLocalApi'] = 'paymenthoodFakeApi';

// PaymentHood: a payment's refunds.
$calls = [];
$refundsAnswer = ['status' => 200, 'body' => '[]'];
PaymentHoodV2::$transport = function (string $method, string $url, array $headers, ?string $body, int $timeout) use (&$calls, &$refundsAnswer) {
    $calls[] = [$method, $url, $headers[0]];
    return $refundsAnswer;
};

echo "-- captured\n";

invoice(101);
order(201, 101);
$result = apply(101, captured('P101', ['amount' => ['value' => '12.00', 'currency' => 'USD']]));
expectSame('a captured payment is processed, and the customer\'s return shows it paid', ['processed' => true, 'outcome' => 'paymentsuccess'], $result);
expectSame('its captured amount is recorded, not the amount asked for, with its fee (PaymentHood\'s and the gateway\'s) and its id as the transaction',
    [['P101', '10.00', '0.69', '0.00']], ledger(101));
expectSame('the invoice is paid, and its pending order accepted', ['Paid', 'Active'], [status(101), orderStatus(201)]);
expectSame('the transaction names the provider', 'PaymentHood - Stripe', Capsule::$tables['tblaccounts'][max(array_keys(Capsule::$tables['tblaccounts']))]->description);
expectSame('the invoice names the payment, its app and its provider', ['P101', 'app-live', 'Stripe'],
    [field(101, 'paymenthood_payment_id'), field(101, 'paymenthood_app_id'), field(101, 'paymenthood_provider')]);
expectSame('it was done under the invoice\'s lock', ['GET paymenthood_invoice_101', 'RELEASE paymenthood_invoice_101'], Capsule::$lockCalls);
expectSame('and the gateway log has it', 'Successful', end($GLOBALS['paymenthoodTestTransactionLog'])['result']);

expectSame('the same event again is processed', true, apply(101, captured('P101'))['processed']);
expectSame('and records nothing twice', 1, count(ledger(101)));

invoice(102);
order(202, 102);
$result = apply(102, captured('P102', ['amount' => ['value' => '10.00', 'currency' => 'EUR'], 'capturedAmount' => ['value' => '10.00', 'currency' => 'EUR']]));
expectSame('a payment captured in another currency than the invoice\'s (its client\'s) is not recorded, and its order not accepted',
    [true, [], 'Unpaid', 'Pending'], [$result['processed'], ledger(102), status(102), orderStatus(202)]);

invoice(103);
order(203, 103);
$result = apply(103, captured('P103', ['capturedAmount' => ['value' => '6.00', 'currency' => 'USD']]));
expectSame('a part captured is recorded as it is, and its order not accepted while the invoice has a balance',
    [[['P103', '6.00', '0.69', '0.00']], 'Unpaid', 'Pending'], [ledger(103), status(103), orderStatus(203)]);
expectSame('and the customer\'s return shows it pending, not paid, as the invoice is not', 'paymentpending', $result['outcome']);

invoice(104);
order(204, 104);
$GLOBALS['paymenthoodTestAddInvoicePaymentFails'] = true;
Capsule::$lockCalls = [];
$result = apply(104, captured('P104'));
$GLOBALS['paymenthoodTestAddInvoicePaymentFails'] = false;
expectSame('a record that fails is not processed, and its order is not accepted', [false, [], 'Pending', 'paymentpending'],
    [$result['processed'], ledger(104), orderStatus(204), $result['outcome']]);
expectSame('and the lock is let go', 'RELEASE paymenthood_invoice_104', end(Capsule::$lockCalls));

invoice(105);
Capsule::$lockResult = 0;
$result = apply(105, captured('P105'));
Capsule::$lockResult = 1;
expectSame('without the invoice\'s lock nothing is recorded, and the payment is not processed (the return shows it pending)',
    [false, 'paymentpending', [], 'Unpaid'], [$result['processed'], $result['outcome'], ledger(105), status(105)]);

invoice(106);
order(206, 106);
$GLOBALS['paymenthoodTestApiFailures'] = ['AcceptOrder' => true];
$result = apply(106, captured('P106'));
$GLOBALS['paymenthoodTestApiFailures'] = [];
expectSame('an order WHMCS did not accept leaves the payment not processed (recorded, its order pending)',
    [false, 1, 'Pending'], [$result['processed'], count(ledger(106)), orderStatus(206)]);
$result = apply(106, captured('P106'));
expectSame('and its next try accepts the order, recording nothing twice', [true, 1, 'Active'],
    [$result['processed'], count(ledger(106)), orderStatus(206)]);

invoice(107);
$GLOBALS['paymenthoodTestApiFailures'] = ['GetInvoice' => true];
$result = apply(107, captured('P107'));
$GLOBALS['paymenthoodTestApiFailures'] = [];
expectSame('an invoice WHMCS did not read changes nothing, and is not processed', [false, [], 'Unpaid'],
    [$result['processed'], ledger(107), status(107)]);

invoice(108);
$GLOBALS['paymenthoodTestApiFailures'] = ['UpdateTransaction' => true];
expectSame('a transaction WHMCS did not name leaves the payment not processed', false, apply(108, captured('P108'))['processed']);
$GLOBALS['paymenthoodTestApiFailures'] = [];

invoice(109);
order(209, 109);
order(210, 109);
apply(109, captured('P109'));
expectSame('every pending order of a paid invoice is accepted, not one', ['Active', 'Active'], [orderStatus(209), orderStatus(210)]);

invoice(161);
$result = apply(161, payment('P161', 'captured', ['readyForFulfillment' => true]));
expectSame('a v2 payment captured without a captured amount is not recorded by the amount asked for', [true, 'paymentpending', [], 'Unpaid'],
    [$result['processed'], $result['outcome'], ledger(161), status(161)]);
apply(161, payment('P161', 'captured', ['readyForFulfillment' => true, 'capturedAmount' => ['value' => '10.00']]));
apply(161, payment('P161', 'captured', ['readyForFulfillment' => true, 'capturedAmount' => ['value' => 'ten', 'currency' => 'USD']]));
expectSame('nor one without its captured currency, or whose captured amount is no number; each is logged for an admin', [[], 3],
    [ledger(161), count(logged('callback_captured_amount_unknown'))]);

// Paid while the store was on v1: its capture is recorded under v1's number, and v2 reads the same payment by its own id.
invoice(171, ['status' => 'Paid']);
capture(171, '3171');
setField(171, 'paymenthood_payment_id', '3171');
setField(171, 'paymenthood_app_id', 'app-live');
$reportedPaid = count(logged('callback_captured_invoice_already_paid'));
$result = apply(171, captured('P171'));
expectSame('a capture version 1 recorded under its number is not recorded again under its v2 id', [true, 'paymentsuccess', [['3171', '10.00', '0.00', '0.00']]],
    [$result['processed'], $result['outcome'], ledger(171)]);
expectSame('nor reported as a second payment of a paid invoice', $reportedPaid, count(logged('callback_captured_invoice_already_paid')));

echo "-- the invoice's app\n";

invoice(151);
setField(151, 'paymenthood_app_id', 'app-live');
$result = apply(151, captured('P151'), PaymentHoodInvoice::SOURCE_EVENT, 'app-sb');
expectSame('a v2 payment of another app than the one the invoice was sent to pay in changes nothing of it', [true, [], 'Unpaid', 'app-live'],
    [$result['processed'], ledger(151), status(151), field(151, 'paymenthood_app_id')]);
$otherApp = logged('callback_payment_of_another_app');
expectSame('a capture so left is logged for an admin to settle', true, strpos((string) json_encode(end($otherApp)), 'ATTENTION') !== false);

invoice(152);
order(252, 152);
setField(152, 'paymenthood_app_id', 'app-live');
apply(152, payment('P152', 'failed'), PaymentHoodInvoice::SOURCE_EVENT, 'app-sb');
expectSame('nor does its failure cancel the invoice', ['Unpaid', 'Pending'], [status(152), orderStatus(252)]);

invoice(153, ['status' => 'Paid']);
capture(153, 'P153');
setField(153, 'paymenthood_app_id', 'app-live');
setField(153, 'paymenthood_payment_id', 'P153');
apply(153, refunded('P153'), PaymentHoodInvoice::SOURCE_EVENT, 'app-sb');
expectSame('nor its refund refund it', ['Paid', [['P153', '10.00', '0.00', '0.00']]], [status(153), ledger(153)]);

invoice(155);
setField(155, 'paymenthood_app_id', 'app-sb');
setField(155, 'paymenthood_payment_id', 'PSB155');
setField(155, 'paymenthood_provider', 'PayPal');
Capsule::$lockCalls = [];
expectSame('a payment opened in the other app binds the invoice to it, under the invoice\'s lock, the other app\'s payment dropped',
    [true, 'app-live', '', '', ['GET paymenthood_invoice_155', 'RELEASE paymenthood_invoice_155']],
    [PaymentHoodInvoice::bindApp(155, 'app-live'), field(155, 'paymenthood_app_id'), field(155, 'paymenthood_payment_id'),
        field(155, 'paymenthood_provider'), Capsule::$lockCalls]);
expectSame('and that app\'s payment is recorded then', [true, 'Paid'], [apply(155, captured('P155'))['processed'], status(155)]);
expectSame('binding the app it is bound to changes nothing', [true, 'P155'], [PaymentHoodInvoice::bindApp(155, 'app-live'), field(155, 'paymenthood_payment_id')]);

invoice(156);
Capsule::$lockResult = 0;
expectSame('without the invoice\'s lock no binding is written, and no payment is to be started', [false, ''],
    [PaymentHoodInvoice::bindApp(156, 'app-live'), field(156, 'paymenthood_app_id')]);
Capsule::$lockResult = 1;
Capsule::$failingWrites = ['tblcustomfieldsvalues'];
expectSame('nor where the database did not write it', false, PaymentHoodInvoice::bindApp(156, 'app-live'));
Capsule::$failingWrites = [];

invoice(157);
Capsule::$failingWrites = ['tblcustomfieldsvalues'];
$result = apply(157, captured('P157'));
Capsule::$failingWrites = [];
expectSame('a binding the database did not write leaves the payment not processed, and nothing recorded', [false, [], 'Unpaid'],
    [$result['processed'], ledger(157), status(157)]);
expectSame('and its next try records it', [true, 'Paid', 'P157'], [apply(157, captured('P157'))['processed'], status(157), field(157, 'paymenthood_payment_id')]);

invoice(158, ['notes' => 'Keep me']);
Capsule::$lockCalls = [];
expectSame('a note is added once, under the invoice\'s lock, below the notes there', [true, true, "Keep me\nA note", ['GET paymenthood_invoice_158', 'RELEASE paymenthood_invoice_158']],
    [PaymentHoodInvoice::appendNote(158, 'A note'), PaymentHoodInvoice::appendNote(158, 'A note'), notes(158), array_slice(Capsule::$lockCalls, 0, 2)]);
Capsule::$lockResult = 0;
expectSame('and not without the lock', [false, "Keep me\nA note"], [PaymentHoodInvoice::appendNote(158, 'Another'), notes(158)]);
Capsule::$lockResult = 1;

echo "-- failed\n";

invoice(111, ['notes' => 'Keep me']);
order(211, 111);
$result = apply(111, payment('P111', 'failed'));
expectSame('a new order\'s failed payment cancels its invoice, then its order', [true, 'paymentfailed', 'Cancelled', 'Cancelled'],
    [$result['processed'], $result['outcome'], status(111), orderStatus(211)]);
expectSame('the invoice keeps its notes, the reason below them', [true, true],
    [strpos(notes(111), 'Keep me') === 0, substr(notes(111), -strlen('Payment failed via PaymentHood')) === 'Payment failed via PaymentHood']);

invoice(112);
order(212, 112);
$GLOBALS['paymenthoodTestApiFailures'] = ['GetInvoice' => true];
$result = apply(112, payment('P112', 'failed'));
$GLOBALS['paymenthoodTestApiFailures'] = [];
expectSame('an invoice whose status WHMCS did not read is never cancelled, and the payment is not processed',
    [false, 'Unpaid', 'Pending'], [$result['processed'], status(112), orderStatus(212)]);

invoice(118);
order(218, 118);
$GLOBALS['paymenthoodTestApiCounts'] = [];
$GLOBALS['paymenthoodTestApiFailures'] = ['GetInvoice' => 2];
$result = apply(118, payment('P118', 'failed'));
$GLOBALS['paymenthoodTestApiFailures'] = [];
expectSame('nor one whose status WHMCS did not read again inside the invoice\'s lock', [false, 'Unpaid', 'Pending'],
    [$result['processed'], status(118), orderStatus(218)]);

invoice(181);
order(281, 181);
$GLOBALS['paymenthoodTestLocalApi'] = function ($command, $values) {
    $answer = paymenthoodFakeApi($command, $values);
    unset($answer['status']);
    return $answer;
};
$result = apply(181, payment('P181', 'failed'));
$GLOBALS['paymenthoodTestLocalApi'] = 'paymenthoodFakeApi';
expectSame('nor one WHMCS answered without its status', [false, 'Unpaid', 'Pending'], [$result['processed'], status(181), orderStatus(281)]);

invoice(182);
order(282, 182);
Capsule::$failingTables = ['tblinvoiceitems'];
$result = apply(182, payment('P182', 'failed'));
Capsule::$failingTables = [];
expectSame('nor one whose kind (a renewal or a new order) could not be read: the payment is not processed', [false, 'Unpaid', 'Pending'],
    [$result['processed'], status(182), orderStatus(282)]);

// Paid by another request while this event waited for the invoice's lock: what the invoice is inside the lock counts.
invoice(119);
order(219, 119, 'Active');
$GLOBALS['paymenthoodTestLocalApi'] = function ($command, $values) {
    $answer = paymenthoodFakeApi($command, $values);
    if ($command === 'GetInvoice' && (int) $values['invoiceid'] === 119) {
        Capsule::$tables['tblinvoices'][119]->status = 'Paid';
    }
    return $answer;
};
$result = apply(119, payment('P119', 'failed'));
$GLOBALS['paymenthoodTestLocalApi'] = 'paymenthoodFakeApi';
expectSame('an invoice paid meanwhile is read again inside the lock, and not cancelled', [true, 'Paid', 'Active'],
    [$result['processed'], status(119), orderStatus(219)]);

invoice(113);
order(213, 113);
Capsule::$lockResult = 0;
$result = apply(113, payment('P113', 'failed'));
Capsule::$lockResult = 1;
expectSame('without the invoice\'s lock it is not cancelled either', [false, 'Unpaid', 'Pending'],
    [$result['processed'], status(113), orderStatus(213)]);

invoice(114);
order(214, 114);
$GLOBALS['paymenthoodTestApiFailures'] = ['UpdateInvoice' => true];
$result = apply(114, payment('P114', 'failed'));
$GLOBALS['paymenthoodTestApiFailures'] = [];
expectSame('an invoice WHMCS did not cancel keeps its order', [false, 'Unpaid', 'Pending'],
    [$result['processed'], status(114), orderStatus(214)]);

invoice(115, ['status' => 'Cancelled']);
order(215, 115);
$result = apply(115, payment('P115', 'failed'));
expectSame('an event sent again for a cancelled invoice still cancels its pending order', [true, 'Cancelled'],
    [$result['processed'], orderStatus(215)]);

invoice(116, ['status' => 'Paid']);
order(216, 116, 'Active');
$result = apply(116, payment('P116', 'failed'));
expectSame('a paid invoice is not cancelled by a failed payment', [true, 'Paid', 'Active'],
    [$result['processed'], status(116), orderStatus(216)]);

invoice(117);
apply(117, payment('P117', 'expired'));
expectSame('one that expired unused says so', [true, true],
    [strpos(notes(117), 'Payment provider state: Expired') !== false, strpos(notes(117), 'Payment expired unused via PaymentHood') !== false]);

invoice(183);
order(283, 183);
order(284, 183);
apply(183, payment('P183', 'failed'));
expectSame('a new order\'s failure cancels every pending order of its invoice', ['Cancelled', 'Cancelled'], [orderStatus(283), orderStatus(284)]);

// A renewal: a recurring service, Active, due when its invoice is.
invoice(184, ['duedate' => '2026-12-01']);
Capsule::$tables['tblinvoiceitems'][84] = (object) ['id' => 84, 'invoiceid' => 184, 'type' => 'Hosting', 'relid' => 84];
Capsule::$tables['tblhosting'][84] = (object) ['id' => 84, 'billingcycle' => 'Monthly', 'domainstatus' => 'Active', 'nextduedate' => '2026-12-01'];
$sent = mails();
$first = apply(184, payment('P184', 'failed'));
$second = apply(184, payment('P184', 'failed'));
expectSame('a failed renewal stays unpaid, and its customer is mailed once of its payment however often its event comes',
    [true, true, 'Unpaid', 1], [$first['processed'], $second['processed'], status(184), mails() - $sent]);
apply(184, payment('P185', 'failed'));
expectSame('another payment\'s failure is mailed of', 2, mails() - $sent);

echo "-- refunded\n";

invoice(121, ['status' => 'Paid', 'notes' => 'Keep me']);
setField(121, 'paymenthood_payment_id', 'P121');
Capsule::table('tblaccounts')->insert(['gateway' => 'paymenthood', 'invoiceid' => 121, 'transid' => 'P121', 'amountin' => '10.00',
    'fees' => '0.69', 'amountout' => '0.00']);
$calls = [];
$refundsAnswer = ['status' => 200, 'body' => json_encode([refund('R121', 'succeeded', ['referenceId' => 'console-1'])])];
$result = apply(121, refunded('P121'));
expectSame('the invoice\'s payment refunded marks it Refunded', [true, 'paymentcancelled', 'Refunded'],
    [$result['processed'], $result['outcome'], status(121)]);
expectSame('its notes are kept, the refund below them', [true, true],
    [strpos(notes(121), 'Keep me') === 0, strpos(notes(121), 'Payment refunded via PaymentHood') !== false]);
expectSame('a refund made outside WHMCS (in the console) is added: its succeeded refund\'s id, the refunded amount',
    [['P121', '10.00', '0.69', '0.00'], ['R121', '0.00', '0.00', '10.00']], ledger(121));
expectSame('its refunds were read in its app, with that app\'s key',
    [['GET', 'https://merchant-api.paymenthood.com/v2/apps/app-live/payments/P121/refunds', 'Authorization: Bearer ph_live_K']], $calls);

apply(121, refunded('P121'));
expectSame('the same event again adds nothing, and writes the refund once', [2, 1],
    [count(ledger(121)), substr_count(notes(121), 'Payment refunded via PaymentHood')]);
expectSame('its row names the capture it refunds (refundid), as WHMCS\'s own refund does, so WHMCS counts that capture refunded',
    (int) Capsule::table('tblaccounts')->where('invoiceid', 121)->where('transid', 'P121')->value('id'),
    (int) Capsule::table('tblaccounts')->where('invoiceid', 121)->where('transid', 'R121')->value('refundid'));

// A refund started from WHMCS's Refund button is booked by WHMCS itself, from its answer: its event, which may come first,
// does not book it while that answer may come, and is not acknowledged before.
invoice(122, ['status' => 'Paid']);
capture(122, 'P122');
$refundsAnswer = ['status' => 200, 'body' => json_encode([refund('R122', 'succeeded', ['referenceId' => 'invoice-122-refund-0a1b2c3d-1',
    'createTime' => ago(60)])])];
$first = apply(122, refunded('P122'));
$ledgerFirst = ledger(122);
Capsule::table('tblaccounts')->insert(['gateway' => 'paymenthood', 'invoiceid' => 122, 'transid' => 'R122', 'amountin' => '0.00',
    'fees' => '0.00', 'amountout' => '10.00']);
$again = apply(122, refunded('P122'));
expectSame('a refund started from WHMCS is not added by its event, which is sent again while WHMCS has not booked it, and is processed, adding nothing, once WHMCS has',
    [false, 'Refunded', [['P122', '10.00', '0.00', '0.00']], true, [['P122', '10.00', '0.00', '0.00'], ['R122', '0.00', '0.00', '10.00']]],
    [$first['processed'], status(122), $ledgerFirst, $again['processed'], ledger(122)]);

// One that waited for a person's approval is made long after it was asked for: WHMCS booked nothing of it.
invoice(128, ['status' => 'Paid', 'notes' => PaymentHoodInvoice::awaitingRefundNote('invoice-128-refund-0a1b2c3d-1')]);
capture(128, 'P128');
$refundsAnswer = ['status' => 200, 'body' => json_encode([
    refund('R128', 'succeeded', ['referenceId' => 'invoice-128-refund-0a1b2c3d-1', 'createTime' => ago(3600)]),
])];
$result = apply(128, refunded('P128'));
expectSame('one WHMCS started that waited for a person\'s approval is booked by its event once made',
    [true, [['P128', '10.00', '0.00', '0.00'], ['R128', '0.00', '0.00', '10.00']]], [$result['processed'], ledger(128)]);

invoice(130, ['status' => 'Paid']);
capture(130, 'P130');
Capsule::table('tblaccounts')->insert(['gateway' => 'paymenthood', 'invoiceid' => 130, 'transid' => 'R130', 'amountin' => '0.00',
    'fees' => '0.00', 'amountout' => '10.00']);
$refundsAnswer = ['status' => 200, 'body' => json_encode([refund('R130', 'succeeded'), refund('R130B', 'succeeded', ['amount' => ['value' => '2.00', 'currency' => 'USD']])])];
apply(130, refunded('P130'));
expectSame('a refund is added once by its id: one in the ledger already is not, another is',
    [['P130', '10.00', '0.00', '0.00'], ['R130', '0.00', '0.00', '10.00'], ['R130B', '0.00', '0.00', '2.00']], ledger(130));

invoice(127, ['status' => 'Paid']);
capture(127, 'P127');
$refundsAnswer = ['status' => 200, 'body' => json_encode([refund('R127', 'succeeded', ['amount' => ['value' => '10.00', 'currency' => 'EUR']])])];
$result = apply(127, refunded('P127'));
expectSame('a refund in another currency than the invoice\'s is not added, and is logged for an admin', [true, 'Refunded', 1, 1],
    [$result['processed'], status(127), count(ledger(127)), count(logged('callback_refund_not_booked'))]);

invoice(123, ['status' => 'Paid', 'notes' => 'Keep me']);
capture(123, 'P123');
setField(123, 'paymenthood_payment_id', 'P123');
$calls = [];
$result = apply(123, refunded('P999'));
expectSame('another payment\'s refund changes nothing of an invoice that records its own', [true, 'Paid', 'Keep me', 1, []],
    [$result['processed'], status(123), notes(123), count(ledger(123)), $calls]);

invoice(124, ['status' => 'Paid', 'notes' => 'Keep me']);
Capsule::table('tblaccounts')->insert(['gateway' => 'banktransfer', 'invoiceid' => 124, 'transid' => 'BANK-1', 'amountin' => '10.00',
    'fees' => '0.00', 'amountout' => '0.00']);
$result = apply(124, refunded('P124'));
expectSame('nor does a refund of an invoice WHMCS recorded no PaymentHood capture of: no refund without its payment',
    [true, 'paymentpending', 'Paid', 'Keep me', 1], [$result['processed'], $result['outcome'], status(124), notes(124), count(ledger(124))]);

// Paid and refunded from WHMCS while the store was on v1: WHMCS booked the refund under the id version 1 answered. An event
// of the payment after the move lists that refund by its v2 id: it is not booked again.
invoice(191, ['status' => 'Refunded']);
capture(191, '3191');
setField(191, 'paymenthood_payment_id', '3191');
Capsule::table('tblaccounts')->insert(['gateway' => 'paymenthood', 'invoiceid' => 191, 'transid' => 'refund_3191', 'amountin' => '0.00',
    'fees' => '0.00', 'amountout' => '10.00']);
$refundsAnswer = ['status' => 200, 'body' => json_encode([refund('R191', 'succeeded')])];
$result = apply(191, refunded('P191'));
expectSame('a refund booked before the move, under another id, is not booked again', [true,
    [['3191', '10.00', '0.00', '0.00'], ['refund_3191', '0.00', '0.00', '10.00']], 1],
    [$result['processed'], ledger(191), count(logged('callback_refund_booked_before'))]);

invoice(192, ['status' => 'Paid']);
capture(192, '3192');
Capsule::table('tblaccounts')->insert(['gateway' => 'paymenthood', 'invoiceid' => 192, 'transid' => '77', 'amountin' => '0.00',
    'fees' => '0.00', 'amountout' => '4.00']);
$refundsAnswer = ['status' => 200, 'body' => json_encode([
    refund('R192B', 'succeeded', ['amount' => ['value' => '6.00', 'currency' => 'USD'], 'createTime' => '2026-12-02T10:00:00Z']),
    refund('R192A', 'succeeded', ['amount' => ['value' => '4.00', 'currency' => 'USD'], 'createTime' => '2026-11-20T10:00:00Z']),
])];
apply(192, refunded('P192'));
expectSame('one booked before stands for the oldest refund: another refund, made in the console since, is booked',
    [['3192', '10.00', '0.00', '0.00'], ['77', '0.00', '0.00', '4.00'], ['R192B', '0.00', '0.00', '6.00']], ledger(192));

// Refunded whole by version 1 from WHMCS's Refund button, where the admin had typed a part: WHMCS booked that part.
invoice(193, ['status' => 'Refunded']);
capture(193, '3193');
Capsule::table('tblaccounts')->insert(['gateway' => 'paymenthood', 'invoiceid' => 193, 'transid' => 'refund_3193', 'amountin' => '0.00',
    'fees' => '0.00', 'amountout' => '3.00']);
$refundsAnswer = ['status' => 200, 'body' => json_encode([refund('R193', 'succeeded')])];
$attention = count(array_filter(logged('callback_refund_booked_before'), function ($entry) {
    return strpos((string) ($entry['request']['_note'] ?? ''), 'ATTENTION') === 0;
}));
apply(193, refunded('P193'));
expectSame('a refund booked before for another amount still stands for it, and the difference is logged for an admin',
    [[['3193', '10.00', '0.00', '0.00'], ['refund_3193', '0.00', '0.00', '3.00']], $attention + 1],
    [ledger(193), count(array_filter(logged('callback_refund_booked_before'), function ($entry) {
        return strpos((string) ($entry['request']['_note'] ?? ''), 'ATTENTION') === 0;
    }))]);

invoice(194, ['status' => 'Refunded']);
capture(194, '3194');
Capsule::table('tblaccounts')->insert(['gateway' => 'paymenthood', 'invoiceid' => 194, 'transid' => 'refund_3194', 'amountin' => '0.00',
    'fees' => '0.00', 'amountout' => '10.00']);
$refundsAnswer = ['status' => 200, 'body' => json_encode([refund('R194', 'succeeded', ['amount' => ['value' => '10.00', 'currency' => 'EUR']])])];
$attention = count(array_filter(logged('callback_refund_booked_before'), function ($entry) {
    return strpos((string) ($entry['request']['_note'] ?? ''), 'ATTENTION') === 0;
}));
apply(194, refunded('P194'));
expectSame('and one in another currency than the invoice\'s is told too',
    [2, $attention + 1], [count(ledger(194)), count(array_filter(logged('callback_refund_booked_before'), function ($entry) {
        return strpos((string) ($entry['request']['_note'] ?? ''), 'ATTENTION') === 0;
    }))]);

// Paid while the store was on v1, refunded in the console after it moved to v2.
invoice(129, ['status' => 'Paid']);
capture(129, '3129');
setField(129, 'paymenthood_payment_id', '3129');
setField(129, 'paymenthood_app_id', 'app-live');
$refundsAnswer = ['status' => 200, 'body' => json_encode([refund('R129', 'succeeded')])];
apply(129, refunded('P129'));
expectSame('a payment version 1 recorded (its number) is the invoice\'s by its reference: its refund marks it Refunded and is added',
    ['Refunded', [['3129', '10.00', '0.00', '0.00'], ['R129', '0.00', '0.00', '10.00']], 'P129'],
    [status(129), ledger(129), field(129, 'paymenthood_payment_id')]);

invoice(125, ['status' => 'Paid']);
capture(125, 'P125');
$refundsAnswer = ['status' => 200, 'body' => json_encode([refund('R125', 'pending')])];
$result = apply(125, refunded('P125'));
expectSame('a payment refunded with no succeeded refund yet is not processed (sent again), its refund not added yet', [false, 'Refunded', 1],
    [$result['processed'], status(125), count(ledger(125))]);
$refundsAnswer = ['status' => 200, 'body' => json_encode([refund('R125', 'succeeded')])];
expectSame('and added once it succeeded', [true, 2], [apply(125, refunded('P125'))['processed'], count(ledger(125))]);

invoice(126, ['status' => 'Paid']);
capture(126, 'P126');
$refundsAnswer = ['status' => 500, 'body' => '{"status":500,"code":"internalError"}'];
expectSame('refunds that could not be read leave the payment not processed', false, apply(126, refunded('P126'))['processed']);

// Started from WHMCS, and WHMCS booked nothing of it: its answer was lost, the request that waited for it ended (cut, or
// answered with a 4xx after PaymentHood took it, or with a status that names nothing made), or nobody noted it.
invoice(133, ['status' => 'Paid']);
capture(133, 'P133');
$young = refund('R133', 'succeeded', ['referenceId' => 'invoice-133-refund-0a1b2c3d-1', 'createTime' => ago(60)]);
$refundsAnswer = ['status' => 200, 'body' => json_encode([$young])];
$waiting = apply(133, refunded('P133'));
$ledgerWaiting = ledger(133);
$refundsAnswer = ['status' => 200, 'body' => json_encode([['createTime' => ago(700)] + $young])];
$late = apply(133, refunded('P133'));
expectSame('a refund started from WHMCS that WHMCS did not book is left to its answer for ten minutes (the event not processed), then booked by its event, noted on the invoice or not',
    [false, [['P133', '10.00', '0.00', '0.00']], true, [['P133', '10.00', '0.00', '0.00'], ['R133', '0.00', '0.00', '10.00']]],
    [$waiting['processed'], $ledgerWaiting, $late['processed'], ledger(133)]);

// The gateway's answer of it came, and WHMCS writes its row from that answer: the answer's note on the invoice says so (its
// claim). An old refund, as one sent again by "Refund again" long after its answer was lost.
invoice(134, ['status' => 'Paid', 'notes' => claimNote('R134', 10)]);
capture(134, 'P134');
$refundsAnswer = ['status' => 200, 'body' => json_encode([refund('R134', 'succeeded', ['referenceId' => 'invoice-134-refund-0a1b2c3d-1',
    'createTime' => ago(3600)])])];
$fresh = apply(134, refunded('P134'));
$ledgerFresh = ledger(134);
Capsule::$tables['tblinvoices'][134]->notes = claimNote('R134', 300);
$stale = apply(134, refunded('P134'));
expectSame('one WHMCS was answered for is left to WHMCS while its claim holds (two minutes, the event not processed), then booked by its event like any WHMCS did not record',
    [false, [['P134', '10.00', '0.00', '0.00']], true, [['P134', '10.00', '0.00', '0.00'], ['R134', '0.00', '0.00', '10.00']]],
    [$fresh['processed'], $ledgerFresh, $stale['processed'], ledger(134)]);

// A refund whose answer was lost, added by hand by an admin under another id.
invoice(135, ['status' => 'Paid']);
capture(135, 'P135');
Capsule::table('tblaccounts')->insert(['gateway' => 'paymenthood', 'invoiceid' => 135, 'transid' => 'by hand', 'amountin' => '0.00',
    'fees' => '0.00', 'amountout' => '10.00']);
$refundsAnswer = ['status' => 200, 'body' => json_encode([refund('R135', 'succeeded', ['referenceId' => 'invoice-135-refund-0a1b2c3d-1',
    'createTime' => ago(3600)])])];
$result = apply(135, refunded('P135'));
expectSame('one an admin added by hand under another id stands for it once its answer had its time: not booked again, and its event is processed, not failing for a day',
    [true, [['P135', '10.00', '0.00', '0.00'], ['by hand', '0.00', '0.00', '10.00']]], [$result['processed'], ledger(135)]);

// The refund's id typed on another invoice, and as money in on this one.
invoice(136, ['status' => 'Paid']);
capture(136, 'P136');
Capsule::table('tblaccounts')->insert(['gateway' => 'paymenthood', 'invoiceid' => 999, 'transid' => 'R136', 'amountin' => '0.00',
    'fees' => '0.00', 'amountout' => '10.00']);
Capsule::table('tblaccounts')->insert(['gateway' => 'paymenthood', 'invoiceid' => 136, 'transid' => 'R136', 'amountin' => '1.00',
    'fees' => '0.00', 'amountout' => '0.00']);
$refundsAnswer = ['status' => 200, 'body' => json_encode([refund('R136', 'succeeded', ['referenceId' => 'console-136'])])];
$result = apply(136, refunded('P136'));
expectSame('a refund\'s id on another invoice, or as money in, is not this invoice\'s booking: the refund is booked here',
    [true, [['P136', '10.00', '0.00', '0.00'], ['R136', '1.00', '0.00', '0.00'], ['R136', '0.00', '0.00', '10.00']]],
    [$result['processed'], ledger(136)]);

// Two payments of one invoice, each refunded: the first's refund booked under its v2 id, the second's not yet.
invoice(137, ['status' => 'Paid', 'total' => '20.00']);
capture(137, 'P137A');
capture(137, 'P137B');
Capsule::table('tblaccounts')->insert(['gateway' => 'paymenthood', 'invoiceid' => 137, 'transid' => '06ABRAAAAAAAAA37', 'amountin' => '0.00',
    'fees' => '0.00', 'amountout' => '10.00']);
$refundsAnswer = ['status' => 200, 'body' => json_encode([refund('06ABRBBBBBBBBB37', 'succeeded', ['referenceId' => 'console-137'])])];
$result = apply(137, refunded('P137B'));
expectSame('a row under another payment\'s v2 refund id is that refund\'s booking, never taken for this payment\'s: its refund is booked',
    [true, 4, 1], [$result['processed'], count(ledger(137)), count(array_filter(ledger(137), function ($row) {
        return $row[0] === '06ABRBBBBBBBBB37';
    }))]);

// Refunded from WHMCS and booked at once, pending, as WHMCS books a refund; its provider failed it since, and the payment is
// captured again.
invoice(138, ['status' => 'Refunded']);
capture(138, 'P138');
Capsule::table('tblaccounts')->insert(['gateway' => 'paymenthood', 'invoiceid' => 138, 'transid' => 'R138', 'amountin' => '0.00',
    'fees' => '0.00', 'amountout' => '10.00']);
$refundsAnswer = ['status' => 200, 'body' => json_encode([refund('R138', 'failed', ['referenceId' => 'invoice-138-refund-0a1b2c3d-1',
    'failureReason' => 'The provider rolled the refund back.', 'createTime' => ago(3600)])])];
$first = apply(138, captured('P138'));
$again = apply(138, captured('P138'));
expectSame('a refund booked here that failed since at its provider is noted on the invoice once, and logged for an admin to reverse by hand',
    [true, true, 1, 1], [$first['processed'], $again['processed'], substr_count(notes(138), 'R138 failed after it was booked here'),
        count(logged('callback_refund_failed_after_booking'))]);

echo "-- what is not acted on\n";

invoice(131, ['status' => 'Paid', 'notes' => 'Keep me']);
setField(131, 'paymenthood_payment_id', 'P131');
apply(131, payment('P132', 'created'));
expectSame('another payment\'s change leaves a paid invoice\'s payment and notes as they are', ['P131', 'Keep me'],
    [field(131, 'paymenthood_payment_id'), notes(131)]);

invoice(132, ['notes' => 'Keep me']);
$result = apply(132, payment('P133', 'settling'));
expectSame('a status this plugin does not know changes nothing', [true, 'Keep me', 'Unpaid', ''],
    [$result['processed'], notes(132), status(132), field(132, 'paymenthood_payment_id')]);
$result = apply(132, captured(''));
expectSame('nor does a payment without its id', [true, 'Keep me', [], 'Unpaid'], [$result['processed'], notes(132), ledger(132), status(132)]);

echo "-- the renewal cron\n";

invoice(141);
$settle = new ReflectionMethod(PaymentHoodHandler::class, 'settlePaidRenewal');
$settle->setAccessible(true);
Capsule::$lockCalls = [];
$settle->invoke(null, 141, ['status' => 'paid', 'paymentId' => 'P141', 'appId' => 'app-live', 'payment' => captured('P141')]);
expectSame('a renewal the cron finds paid is recorded as its event records it: under the lock, its id, its captured amount and fee',
    [[['P141', '10.00', '0.69', '0.00']], 'Paid', 'GET paymenthood_invoice_141'], [ledger(141), status(141), Capsule::$lockCalls[0] ?? null]);

invoice(145, ['status' => 'Paid']);
Capsule::table('tblaccounts')->insert(['gateway' => 'banktransfer', 'invoiceid' => 145, 'transid' => 'BANK-2', 'amountin' => '10.00',
    'fees' => '0.00', 'amountout' => '0.00']);
apply(145, refunded('P145'));
expectSame('a refund changes no invoice WHMCS recorded no PaymentHood capture of, one paid another way', ['Paid', [['BANK-2', '10.00', '0.00', '0.00']]],
    [status(145), array_values(array_filter(ledger(145), function ($row) { return $row[0] === 'BANK-2'; }))]);

echo "-- what was logged\n";

expectSame('no exception\'s trace is logged', [], array_values(array_filter($GLOBALS['paymenthoodTestLog'], function ($entry) {
    return $entry['data'] !== null || (is_array($entry['response']) && isset($entry['response']['trace']));
})));

echo $failures === 0 ? "\nAll checks passed.\n" : "\n$failures check(s) failed.\n";
exit($failures === 0 ? 0 : 1);
