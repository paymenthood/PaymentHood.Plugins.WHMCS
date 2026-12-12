<?php
// Plain-PHP checks for what a PaymentHood payment's state does to its WHMCS invoice (PaymentHoodInvoice::apply()), for
// the customer's return, an event and the renewal cron alike: a captured payment recorded by its captured
// amount and its orders accepted once the invoice is paid, a failed one's invoice cancelled under the invoice's lock, a
// refund marked and added to the ledger once, an invoice bound to its app, a payment captured and refunded, disputed or
// held before WHMCS recorded it never marked paid, the payment read again under the lock, and every step that did not
// go through left for a later try. No WHMCS and no network: tests/support/fake-whmcs.php answers WHMCS's API over its stand-in tables,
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

/** A PaymentHood invoice of client 5, whose currency is USD: WHMCS's tblinvoices has no currency of its own. */
function invoice(int $id, array $more = []): void
{
    Capsule::$tables['tblinvoices'][$id] = (object) array_merge(
        ['id' => $id, 'userid' => 5, 'status' => 'Unpaid', 'paymentmethod' => 'paymenthood', 'total' => '10.00', 'notes' => ''], $more);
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

/** A payment, as the merchant API answers it, seen as the plugin acts on it. */
function payment(string $paymentId, string $status, array $more = []): array
{
    return PaymentHoodMerchantApi::view(array_merge([
        'paymentId' => $paymentId,
        'referenceId' => '1',
        'status' => $status,
        'amount' => ['value' => '10.00', 'currency' => 'USD'],
        'review' => ['status' => 'notRequired', 'reasons' => []],
        'readyForFulfillment' => false,
        'revision' => '1',
        'updateTime' => ago(60),
    ], $more));
}

function captured(string $paymentId, array $more = []): array
{
    return payment($paymentId, 'captured', array_merge([
        'capturedAmount' => ['value' => '10.00', 'currency' => 'USD'],
        'readyForFulfillment' => true,
        'provider' => ['type' => 'stripe', 'transactionId' => 'pi_1'],
        'fees' => ['platformFee' => ['value' => '0.10', 'currency' => 'USD'], 'providerFee' => ['value' => '0.59', 'currency' => 'USD'],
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

/** A time as the merchant API gives it (UTC), so many seconds ago. */
function ago(int $seconds): string
{
    return gmdate('Y-m-d\TH:i:s\Z', time() - $seconds);
}

/** The invoice's note of a refund the gateway was answered for, as its claim writes it, claimed so many seconds ago. */
function claimNote(string $refundId, int $secondsAgo): string
{
    return 'Refund processed via PaymentHood (Refund: ' . $refundId . ', succeeded, claimed ' . ago($secondsAgo) . '). Amount: 10.00 USD.';
}

/** Applies a payment as its path does: PaymentHood holds it as given, of the invoice's reference, and answers it so read again under the invoice's lock. */
function apply(int $invoiceId, array $payment, string $source = PaymentHoodInvoice::SOURCE_EVENT, string $appId = 'app-live'): array
{
    hold($invoiceId, $payment);
    return PaymentHoodInvoice::apply($invoiceId, $appId, $payment, $source);
}

/** A payment PaymentHood holds now, of the invoice's reference. */
function hold(int $invoiceId, array $payment): void
{
    if ($payment['paymentId'] !== '') {
        $GLOBALS['payments'][$payment['paymentId']] = ['referenceId' => (string) $invoiceId] + $payment['raw'];
    }
}

/** A renewal's invoice: of a recurring service, Active, due when its invoice is. */
function renewal(int $invoiceId, array $more = []): void
{
    invoice($invoiceId, array_merge(['duedate' => '2026-12-01', 'paymentmethod' => 'paymenthood'], $more));
    Capsule::$tables['tblinvoiceitems'][$invoiceId] = (object) ['id' => $invoiceId, 'invoiceid' => $invoiceId, 'type' => 'Hosting', 'relid' => $invoiceId];
    Capsule::$tables['tblhosting'][$invoiceId] = (object) ['id' => $invoiceId, 'billingcycle' => 'Monthly', 'domainstatus' => 'Active',
        'nextduedate' => '2026-12-01'];
}

/** How many times the shop's admins were told (an activity line and an email each), and what the last email said. */
function told(): array
{
    $emails = $GLOBALS['paymenthoodTestAdminNotifications'];
    return [count(Capsule::$tables['tblactivitylog'] ?? []), count($emails), (string) (end($emails)['body'] ?? '')];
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

// PaymentHood: the payments it holds, by id (apply() above holds the one it applies), read by id or by an invoice's
// reference, and a payment's refunds. $paymentReply, where set, answers a payment's read in its place; $onRead is called at
// each read of a payment by its id. Each call's timeout is kept.
$calls = [];
$timeouts = [];
$payments = [];
$paymentReply = null;
$onRead = null;
$refundsAnswer = ['status' => 200, 'body' => '[]'];
PaymentHoodMerchantApi::$transport = function (string $method, string $url, array $headers, ?string $body, int $timeout) use (&$calls, &$timeouts, &$payments, &$paymentReply, &$onRead, &$refundsAnswer) {
    $calls[] = [$method, $url, $headers[0]];
    $timeouts[] = $timeout;
    if (preg_match('~/payments/([^/?]+)\z~', $url, $match) === 1) {
        if ($onRead !== null) {
            $onRead();
        }
        $id = rawurldecode($match[1]);
        if ($paymentReply !== null) {
            return $paymentReply;
        }

        return isset($payments[$id]) ? ['status' => 200, 'body' => json_encode($payments[$id])]
            : ['status' => 404, 'body' => '{"status":404,"code":"notFound"}'];
    }
    if (preg_match('~/payments\?referenceId=([0-9]+)~', $url, $match) === 1) {
        $found = array_values(array_filter($payments, function ($payment) use ($match) {
            return ($payment['referenceId'] ?? null) === $match[1];
        }));
        return ['status' => 200, 'body' => json_encode(['payments' => array_slice($found, 0, 1)])];
    }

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
expectSame('a payment captured without a captured amount is not recorded by the amount asked for', [true, 'paymentpending', [], 'Unpaid'],
    [$result['processed'], $result['outcome'], ledger(161), status(161)]);
apply(161, payment('P161', 'captured', ['readyForFulfillment' => true, 'capturedAmount' => ['value' => '10.00']]));
apply(161, payment('P161', 'captured', ['readyForFulfillment' => true, 'capturedAmount' => ['value' => 'ten', 'currency' => 'USD']]));
expectSame('nor one without its captured currency, or whose captured amount is no number; each is logged for an admin', [[], 3],
    [ledger(161), count(logged('callback_captured_amount_unknown'))]);

// Paid before 1.5.0: its capture is recorded under the number of PaymentHood's earlier API, and the merchant API reads the
// same payment by its own id.
invoice(171, ['status' => 'Paid']);
capture(171, '3171');
setField(171, 'paymenthood_payment_id', '3171');
setField(171, 'paymenthood_app_id', 'app-live');
$reportedPaid = count(logged('callback_captured_invoice_already_paid'));
$result = apply(171, captured('P171'));
expectSame('a capture recorded before 1.5.0 under its number is not recorded again under its id', [true, 'paymentsuccess', [['3171', '10.00', '0.00', '0.00']]],
    [$result['processed'], $result['outcome'], ledger(171)]);
expectSame('nor reported as a second payment of a paid invoice', $reportedPaid, count(logged('callback_captured_invoice_already_paid')));

echo "-- the invoice's app\n";

invoice(151);
setField(151, 'paymenthood_app_id', 'app-live');
$result = apply(151, captured('P151'), PaymentHoodInvoice::SOURCE_EVENT, 'app-sb');
expectSame('a payment of another app than the one the invoice was sent to pay in changes nothing of it', [true, [], 'Unpaid', 'app-live'],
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
$why = 'PaymentHood payment P111 did not go through: it failed.';
expectSame('the invoice keeps its notes, the reason below them, naming the payment', [true, true],
    [strpos(notes(111), 'Keep me') === 0, substr(notes(111), -strlen($why)) === $why]);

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

invoice(115, ['status' => 'Cancelled', 'notes' => 'PaymentHood payment P115 did not go through: it failed.']);
order(215, 115);
invoice(186, ['status' => 'Cancelled', 'notes' => 'Cancelled by hand']);
order(286, 186);
$result = apply(115, payment('P115', 'failed'));
$byHand = apply(186, payment('P186', 'failed'));
expectSame('an event sent again for an invoice this module cancelled for the payment still cancels its pending order; one an admin cancelled by hand keeps its order',
    [true, 'Cancelled', true, 'Pending'], [$result['processed'], orderStatus(215), $byHand['processed'], orderStatus(286)]);

invoice(116, ['status' => 'Paid']);
order(216, 116, 'Active');
$result = apply(116, payment('P116', 'failed'));
expectSame('a paid invoice is not cancelled by a failed payment', [true, 'Paid', 'Active'],
    [$result['processed'], status(116), orderStatus(216)]);

invoice(117);
order(217, 117);
apply(117, payment('P117', 'expired'));
expectSame('one that expired unused says so', [true, true],
    [strpos(notes(117), 'Payment provider state: Expired') !== false, strpos(notes(117), 'PaymentHood payment P117 did not go through: it expired unused.') !== false]);

// Never cancelled by a failed payment: an invoice moved to another gateway, paid in part, standalone, or whose order was
// accepted by hand. It stays unpaid for another way to pay, its order as it is, noted and its customer mailed once.
invoice(187, ['paymentmethod' => 'banktransfer']);
order(287, 187);
invoice(188);
order(288, 188);
Capsule::table('tblaccounts')->insert(['gateway' => 'banktransfer', 'invoiceid' => 188, 'transid' => 'BANK-188', 'amountin' => '4.00',
    'fees' => '0.00', 'amountout' => '0.00']);
invoice(189);
invoice(190);
order(290, 190, 'Active');
$sent = mails();
$kept = [];
foreach ([187 => 287, 188 => 288, 189 => null, 190 => 290] as $invoiceId => $orderId) {
    apply($invoiceId, payment('P' . $invoiceId, 'failed'));
    apply($invoiceId, payment('P' . $invoiceId, 'failed'));
    $kept[$invoiceId] = [status($invoiceId), $orderId !== null ? orderStatus($orderId) : null,
        substr_count(notes($invoiceId), 'PaymentHood payment P' . $invoiceId . ' failed: this invoice stays unpaid.')];
}
expectSame('a failed payment cancels no invoice moved to another gateway, paid in part, standalone, or whose order was accepted by hand: each stays unpaid with its order, noted once, its customer mailed once',
    [[187 => ['Unpaid', 'Pending', 1], 188 => ['Unpaid', 'Pending', 1], 189 => ['Unpaid', null, 1], 190 => ['Unpaid', 'Active', 1]], 4],
    [$kept, mails() - $sent]);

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
expectSame('the payment was read again under the invoice\'s lock, and its refunds read, in its app, with that app\'s key',
    [['GET', 'https://merchant-api.paymenthood.com/v1/apps/app-live/payments/P121', 'Authorization: Bearer ph_live_K'],
        ['GET', 'https://merchant-api.paymenthood.com/v1/apps/app-live/payments/P121/refunds', 'Authorization: Bearer ph_live_K']], $calls);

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
expectSame('another payment\'s refund changes nothing of an invoice that records its own, and reads none of its refunds', [true, 'Paid', 'Keep me', 1, []],
    [$result['processed'], status(123), notes(123), count(ledger(123)), array_values(array_filter($calls, function ($call) {
        return substr($call[1], -strlen('/refunds')) === '/refunds';
    }))]);

invoice(124, ['status' => 'Paid', 'notes' => 'Keep me']);
Capsule::table('tblaccounts')->insert(['gateway' => 'banktransfer', 'invoiceid' => 124, 'transid' => 'BANK-1', 'amountin' => '10.00',
    'fees' => '0.00', 'amountout' => '0.00']);
$result = apply(124, refunded('P124'));
expectSame('nor does a refund of an invoice WHMCS recorded no PaymentHood capture of: no refund without its payment',
    [true, 'paymentpending', 'Paid', 'Keep me', 1], [$result['processed'], $result['outcome'], status(124), notes(124), count(ledger(124))]);

// Paid and refunded from WHMCS before 1.5.0: WHMCS booked the refund under the id PaymentHood's earlier API answered. An
// event of the payment after the move lists that refund by its short id: it is not booked again.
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

// Refunded whole by the earlier API from WHMCS's Refund button, where the admin had typed a part: WHMCS booked that part.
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

// Paid before 1.5.0, refunded in the console after the store moved to the merchant API.
invoice(129, ['status' => 'Paid']);
capture(129, '3129');
setField(129, 'paymenthood_payment_id', '3129');
setField(129, 'paymenthood_app_id', 'app-live');
$refundsAnswer = ['status' => 200, 'body' => json_encode([refund('R129', 'succeeded')])];
apply(129, refunded('P129'));
expectSame('a payment recorded before 1.5.0 (its number) is the invoice\'s by its reference: its refund marks it Refunded and is added',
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

// Two payments of one invoice, each refunded: the first's refund booked under its short id, the second's not yet.
invoice(137, ['status' => 'Paid', 'total' => '20.00']);
capture(137, 'P137A');
capture(137, 'P137B');
Capsule::table('tblaccounts')->insert(['gateway' => 'paymenthood', 'invoiceid' => 137, 'transid' => '06ABRAAAAAAAAA37', 'amountin' => '0.00',
    'fees' => '0.00', 'amountout' => '10.00']);
$refundsAnswer = ['status' => 200, 'body' => json_encode([refund('06ABRBBBBBBBBB37', 'succeeded', ['referenceId' => 'console-137'])])];
$result = apply(137, refunded('P137B'));
expectSame('a row under another payment\'s refund id is that refund\'s booking, never taken for this payment\'s: its refund is booked',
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

echo "-- a first read that shows several steps at once\n";

// Captured and refunded in full before WHMCS recorded the capture (its events missed, or come in another order): a
// payment that did not go through.
invoice(401, ['notes' => 'Keep me']);
order(501, 401);
[$lines, $emails] = told();
$result = apply(401, refunded('P401'));
$why = 'PaymentHood payment P401 did not go through: it was refunded in full (paid 10.00 USD, refunded 10.00 USD).';
expectSame('a new order\'s payment refunded in full before WHMCS recorded it did not go through: nothing recorded, its invoice cancelled, then its order',
    [true, 'paymentfailed', [], 'Cancelled', 'Cancelled'], [$result['processed'], $result['outcome'], ledger(401), status(401), orderStatus(501)]);
expectSame('the invoice is bound to it, and keeps its notes, the reason below them naming what was paid and refunded',
    ['P401', true, true], [field(401, 'paymenthood_payment_id'), strpos(notes(401), 'Keep me') === 0, substr(notes(401), -strlen($why)) === $why]);
expectSame('as a failed payment, it is not told to the admins', [$lines, $emails], array_slice(told(), 0, 2));

invoice(409);
order(509, 409);
$GLOBALS['paymenthoodTestApiFailures'] = ['CancelOrder' => true];
$first = apply(409, refunded('P409'));
$afterFirst = [$first['processed'], status(409), orderStatus(509)];
$GLOBALS['paymenthoodTestApiFailures'] = [];
$again = apply(409, refunded('P409'));
expectSame('an order WHMCS did not cancel leaves the payment not processed, its invoice cancelled and the order pending; the next read, the invoice cancelled for it already, cancels the order',
    [[false, 'Cancelled', 'Pending'], true, 'Cancelled'], [$afterFirst, $again['processed'], orderStatus(509)]);

// Cancelled by an admin by hand: no reversal of its payment touches its orders.
invoice(414, ['status' => 'Cancelled', 'notes' => 'Cancelled by hand']);
order(514, 414);
apply(414, refunded('P414'));
$afterRefund = [notes(414), field(414, 'paymenthood_payment_id')];
apply(414, captured('P414', ['dispute' => ['status' => 'lost'], 'readyForFulfillment' => false]));
expectSame('an invoice an admin cancelled by hand keeps its pending orders, whatever its payment\'s money went back by; its payment\'s refund leaves its notes and binding as they are',
    [['Cancelled by hand', ''], 'Pending'], [$afterRefund, orderStatus(514)]);

renewal(402);
$sent = mails();
$first = apply(402, refunded('P402'));
$again = apply(402, refunded('P402'));
expectSame('a renewal\'s so refunded stays unpaid, nothing recorded, its note naming what was paid and refunded, and its customer mailed once however often it is read',
    [true, true, [], 'Unpaid', 1, 1], [$first['processed'], $again['processed'], ledger(402), status(402),
        substr_count(notes(402), 'PaymentHood renewal payment P402 failed: it was refunded in full (paid 10.00 USD, refunded 10.00 USD).'),
        mails() - $sent]);

// Refunded in part, disputed or held for review before WHMCS recorded it: PaymentHood keeps money of it, which the shop checks.
invoice(403);
order(503, 403);
[$lines, $emails] = told();
$partial = captured('P403', ['refundedAmount' => ['value' => '4.00', 'currency' => 'USD'], 'readyForFulfillment' => false]);
$first = apply(403, $partial);
$again = apply(403, $partial);
expectSame('a payment refunded in part before WHMCS recorded it is never recorded: the invoice stays unpaid, its order pending, the invoice bound to it',
    [true, true, 'paymentpending', [], 'Unpaid', 'Pending', 'P403'], [$first['processed'], $again['processed'], $first['outcome'], ledger(403),
        status(403), orderStatus(503), field(403, 'paymenthood_payment_id')]);
[$linesNow, $emailsNow, $body] = told();
expectSame('its note says plainly what was paid and refunded, and the admins are told, by email and in the activity log, once however often it is read',
    [1, 1, 1, true], [substr_count(notes(403), 'PaymentHood payment P403, refunded in part: paid 10.00 USD, refunded 4.00 USD. It is being checked: this invoice is not marked paid until then.'),
        $linesNow - $lines, $emailsNow - $emails, strpos($body, 'refunded 4.00 USD') !== false]);
apply(403, captured('P403', ['refundedAmount' => ['value' => '8.00', 'currency' => 'USD'], 'readyForFulfillment' => false]));
apply(403, captured('P403', ['refundedAmount' => ['value' => '8.00', 'currency' => 'USD'], 'dispute' => ['status' => 'open'], 'readyForFulfillment' => false]));
apply(403, captured('P403', ['refundedAmount' => ['value' => '8.00', 'currency' => 'USD'], 'dispute' => ['status' => 'open'], 'readyForFulfillment' => false]));
expectSame('a refund that grows, then a dispute that comes, is noted and told again, each once', [1, 1, [$lines + 3, $emails + 3]],
    [substr_count(notes(403), 'PaymentHood payment P403, refunded in part: paid 10.00 USD, refunded 8.00 USD.'),
        substr_count(notes(403), 'PaymentHood payment P403, refunded in part: paid 10.00 USD, refunded 8.00 USD, dispute open.'), array_slice(told(), 0, 2)]);

invoice(404);
[$lines, $emails] = told();
$disputed = captured('P404', ['dispute' => ['status' => 'open'], 'readyForFulfillment' => false]);
apply(404, $disputed);
apply(404, $disputed);
expectSame('one disputed before WHMCS recorded it: nothing recorded, the invoice unpaid, its note naming what was paid and the dispute once, the admins told once',
    [[], 'Unpaid', 1, [$lines + 1, $emails + 1]], [ledger(404), status(404),
        substr_count(notes(404), 'PaymentHood payment P404, disputed: paid 10.00 USD, dispute open. It is being checked'), array_slice(told(), 0, 2)]);

invoice(405);
order(505, 405);
[$lines, $emails] = told();
$lost = captured('P405', ['dispute' => ['status' => 'lost'], 'readyForFulfillment' => false]);
$result = apply(405, $lost);
apply(405, $lost);
expectSame('one whose dispute was lost before WHMCS recorded it is money gone: nothing recorded, its invoice cancelled with its order, the reason noted, the admins told once',
    [true, 'paymentfailed', [], 'Cancelled', 'Cancelled', 1, 1, [$lines + 1, $emails + 1]], [$result['processed'], $result['outcome'], ledger(405),
        status(405), orderStatus(505),
        substr_count(notes(405), 'PaymentHood payment P405 did not go through: its dispute was lost (paid 10.00 USD, dispute lost).'),
        substr_count(notes(405), 'PaymentHood payment P405, disputed: paid 10.00 USD, dispute lost. This invoice is cancelled.'),
        array_slice(told(), 0, 2)]);

// Told right after the invoice's cancel: orders WHMCS did not cancel then are said to be cancelled nowhere.
invoice(410);
order(510, 410);
[$lines, $emails] = told();
$GLOBALS['paymenthoodTestApiFailures'] = ['CancelOrder' => true];
$first = apply(410, captured('P410', ['dispute' => ['status' => 'lost'], 'readyForFulfillment' => false]));
$GLOBALS['paymenthoodTestApiFailures'] = [];
[$linesNow, $emailsNow, $body] = told();
$failedLog = logged('callback_payment_failed');
$afterFirst = [$first['processed'], status(410), orderStatus(510), $emailsNow - $emails, strpos($body, 'pending orders') === false,
    strpos((string) (end($failedLog)['response']['_result'] ?? ''), 'did not cancel every pending order') !== false];
apply(410, captured('P410', ['dispute' => ['status' => 'lost'], 'readyForFulfillment' => false]));
expectSame('a dispute lost is told right after the cancel, saying nothing of the orders WHMCS did not cancel, as the log does not; the next read cancels them, and tells no more',
    [[false, 'Cancelled', 'Pending', 1, true, true], 'Cancelled', [$lines + 1, $emails + 1]], [$afterFirst, orderStatus(510), array_slice(told(), 0, 2)]);

invoice(421);
order(521, 421);
[$lines, $emails] = told();
$GLOBALS['paymenthoodTestApiThrows'] = ['CancelOrder' => true];
$first = apply(421, captured('P421', ['dispute' => ['status' => 'lost'], 'readyForFulfillment' => false]));
$GLOBALS['paymenthoodTestApiThrows'] = [];
$afterFirst = [$first['processed'], status(421), orderStatus(521), array_slice(told(), 0, 2)];
apply(421, captured('P421', ['dispute' => ['status' => 'lost'], 'readyForFulfillment' => false]));
expectSame('and told even where the orders\' step then fails outright (an exception): its next read cancels the order, and tells no more',
    [[false, 'Cancelled', 'Pending', [$lines + 1, $emails + 1]], 'Cancelled', [$lines + 1, $emails + 1]],
    [$afterFirst, orderStatus(521), array_slice(told(), 0, 2)]);

renewal(407);
[$lines, $emails] = told();
$sent = mails();
apply(407, captured('P407', ['dispute' => ['status' => 'lost'], 'readyForFulfillment' => false]));
apply(407, captured('P407', ['dispute' => ['status' => 'lost'], 'readyForFulfillment' => false]));
expectSame('and a renewal\'s stays unpaid, noted once, its customer mailed once, the admins told once',
    ['Unpaid', 1, 1, [$lines + 1, $emails + 1]], [status(407),
        substr_count(notes(407), 'PaymentHood renewal payment P407 failed: its dispute was lost (paid 10.00 USD, dispute lost).'),
        mails() - $sent, array_slice(told(), 0, 2)]);

invoice(415);
order(515, 415);
[$lines, $emails] = told();
apply(415, captured('P415', ['refundedAmount' => ['value' => '10.00', 'currency' => 'USD'], 'dispute' => ['status' => 'lost'], 'readyForFulfillment' => false]));
expectSame('one refunded in full whose dispute was lost too names both, and is told to the admins', ['Cancelled', true, [$lines + 1, $emails + 1]],
    [status(415), strpos(notes(415), 'PaymentHood payment P415 did not go through: it was refunded in full, and its dispute was lost (paid 10.00 USD, refunded 10.00 USD, dispute lost).') !== false,
        array_slice(told(), 0, 2)]);

invoice(406);
[$lines, $emails] = told();
$review = captured('P406', ['review' => ['status' => 'held', 'reasons' => ['velocity']], 'readyForFulfillment' => false]);
apply(406, $review);
apply(406, $review);
expectSame('one held for review before WHMCS recorded it: nothing recorded, the invoice unpaid, its note naming what was paid once, the admins told once',
    [[], 'Unpaid', 1, [$lines + 1, $emails + 1]], [ledger(406), status(406),
        substr_count(notes(406), 'PaymentHood payment P406, held for review: paid 10.00 USD. It is being checked'), array_slice(told(), 0, 2)]);
apply(406, captured('P406', ['dispute' => ['status' => 'open'], 'readyForFulfillment' => false]));
expectSame('another state of it is noted, and told, once again', [1, [$lines + 2, $emails + 2]],
    [substr_count(notes(406), 'PaymentHood payment P406, disputed: paid 10.00 USD, dispute open.'), array_slice(told(), 0, 2)]);
$result = apply(406, captured('P406'));
expectSame('and once it is ready to fulfil, it is recorded as any', [true, 'paymentsuccess', 'Paid', 1],
    [$result['processed'], $result['outcome'], status(406), count(ledger(406))]);

// A report that did not go through is no note: a later read tells the admins, then notes it.
invoice(408);
order(508, 408);
$partial = captured('P408', ['refundedAmount' => ['value' => '4.00', 'currency' => 'USD'], 'readyForFulfillment' => false]);
$GLOBALS['paymenthoodTestAdminNotificationFails'] = true;
[$lines, $emails] = told();
$result = apply(408, $partial);
$GLOBALS['paymenthoodTestAdminNotificationFails'] = false;
expectSame('an email to the admins that did not go through leaves the payment not processed, with no note and no activity line of it',
    [false, false, [$lines, $emails]], [$result['processed'], strpos(notes(408), 'PaymentHood payment P408,') !== false, array_slice(told(), 0, 2)]);
expectSame('its next read tells them, then notes it', [true, true, [$lines + 1, $emails + 1]],
    [apply(408, $partial)['processed'], strpos(notes(408), 'PaymentHood payment P408, refunded in part') !== false, array_slice(told(), 0, 2)]);
$GLOBALS['paymenthoodTestApiFailures'] = ['UpdateInvoice' => true];
$result = apply(408, captured('P408', ['refundedAmount' => ['value' => '5.00', 'currency' => 'USD'], 'readyForFulfillment' => false]));
$GLOBALS['paymenthoodTestApiFailures'] = [];
expectSame('and a note WHMCS did not write leaves it not processed', false, $result['processed']);

// Never cancelled: an invoice the client paid in part, or was sent to pay another way; nor one in collections.
invoice(413);
order(513, 413);
capture(413, '3413', '4.00');
[$lines, $emails] = told();
$legacy = captured('P413', ['amount' => ['value' => '6.00', 'currency' => 'USD'], 'capturedAmount' => ['value' => '6.00', 'currency' => 'USD'],
    'refundedAmount' => ['value' => '6.00', 'currency' => 'USD'], 'readyForFulfillment' => false]);
$result = apply(413, $legacy);
expectSame('an unpaid invoice paid in part before 1.5.0 (another amount: not this payment\'s capture) whose payment was refunded in full is not cancelled: nothing booked, its order pending, noted, the admins told',
    [true, 'Unpaid', 'Pending', [['3413', '4.00', '0.00', '0.00']], true, [$lines + 1, $emails + 1]],
    [$result['processed'], status(413), orderStatus(513), ledger(413), strpos(notes(413), 'PaymentHood payment P413, refunded: paid 6.00 USD, refunded 6.00 USD.') !== false,
        array_slice(told(), 0, 2)]);
expectSame('and the client area takes it as apply() does: not recorded, and paid another way', [false, 'ended'],
    [PaymentHoodInvoice::isPaymentRecorded(413, $legacy), PaymentHoodInvoice::standing(413, $legacy)]);

invoice(416, ['paymentmethod' => 'banktransfer']);
order(516, 416);
invoice(417, ['credit' => '2.00']);
order(517, 417);
[$lines, $emails] = told();
apply(416, refunded('P416'));
apply(417, captured('P417', ['dispute' => ['status' => 'lost'], 'readyForFulfillment' => false]));
expectSame('nor is one moved to another gateway, or with credit applied: each stays unpaid with its order pending, noted, and told',
    [['Unpaid', 'Pending'], ['Unpaid', 'Pending'], [$lines + 2, $emails + 2]], [[status(416), orderStatus(516)], [status(417), orderStatus(517)],
        array_slice(told(), 0, 2)]);

// A standalone invoice, and one whose order was accepted by hand: no pending order awaits either.
invoice(422);
invoice(423);
order(523, 423, 'Active');
[$lines, $emails] = told();
apply(422, refunded('P422'));
apply(423, captured('P423', ['dispute' => ['status' => 'lost'], 'readyForFulfillment' => false]));
expectSame('nor is a standalone invoice, or one whose order was accepted by hand: each stays unpaid, its order as it is, noted, and told',
    [['Unpaid', 'Unpaid', 'Active'], true, true, [$lines + 2, $emails + 2]],
    [[status(422), status(423), orderStatus(523)], strpos(notes(422), 'PaymentHood payment P422, refunded: paid 10.00 USD, refunded 10.00 USD.') !== false,
        strpos(notes(423), 'PaymentHood payment P423, disputed: paid 10.00 USD, dispute lost.') !== false, array_slice(told(), 0, 2)]);

// The order this module makes for an invoice paid without one is no checkout's: a standalone invoice so paid (a manual
// invoice, an upgrade's) is no new order's.
invoice(427);
Capsule::$tables['tblorders'][527] = (object) ['id' => 527, 'invoiceid' => 427, 'status' => 'Pending', 'notes' => 'Linked to existing invoice #427'];
invoice(428);
Capsule::$tables['tblorders'][528] = (object) ['id' => 528, 'invoiceid' => 428, 'status' => 'Pending', 'notes' => 'Linked to existing invoice #428'];
apply(427, payment('P427', 'failed'));
apply(428, refunded('P428'));
expectSame('a standalone invoice with the order this module made for it is no new order\'s: a failed payment, or one refunded in full, leaves it unpaid with its note, its order as it is',
    [['Unpaid', 'Pending', true], ['Unpaid', 'Pending', true]],
    [[status(427), orderStatus(527), strpos(notes(427), 'PaymentHood payment P427 failed: this invoice stays unpaid.') !== false],
        [status(428), orderStatus(528), strpos(notes(428), 'PaymentHood payment P428, refunded: paid 10.00 USD, refunded 10.00 USD.') !== false]]);
invoice(429);
Capsule::$tables['tblorders'][529] = (object) ['id' => 529, 'invoiceid' => 429, 'status' => 'Pending', 'notes' => "From the cart\nLinked to invoice #429"];
apply(429, refunded('P429'));
expectSame('an orphan checkout order this module linked to its invoice is a checkout\'s: that invoice is cancelled, with it', ['Cancelled', 'Cancelled'],
    [status(429), orderStatus(529)]);

// An invoice of an order accepted by hand, and of another one pending: it is the first one's receivable too.
invoice(435);
order(535, 435, 'Active');
order(536, 435);
invoice(436);
order(537, 436, 'Active');
order(538, 436);
apply(435, payment('P435', 'failed'));
apply(436, refunded('P436'));
expectSame('an invoice of an order accepted by hand and of a pending one is cancelled by neither a failed payment nor a refund in full',
    [['Unpaid', 'Active', 'Pending'], ['Unpaid', 'Active', 'Pending']],
    [[status(435), orderStatus(535), orderStatus(536)], [status(436), orderStatus(537), orderStatus(538)]]);

// A renewal's failed payment, read again after its due date moved: its customer is mailed of it once all the same.
renewal(437);
$sent = mails();
apply(437, payment('P437', 'failed'));
Capsule::$tables['tblinvoices'][437]->duedate = '2026-12-15';
apply(437, payment('P437', 'failed'));
expectSame('a failed payment is mailed of once, though its invoice reads as a renewal\'s, then as another\'s', [1, 0],
    [mails() - $sent, substr_count(notes(437), 'PaymentHood payment P437 failed')]);

// A domain that is cancelled is renewed no more: an invoice of it is no renewal's.
invoice(438, ['duedate' => '2026-12-01']);
Capsule::$tables['tblinvoiceitems'][438] = (object) ['id' => 438, 'invoiceid' => 438, 'type' => 'Domain', 'relid' => 438];
Capsule::$tables['tbldomains'][438] = (object) ['id' => 438, 'status' => 'Cancelled', 'nextduedate' => '2026-12-01'];
apply(438, payment('P438', 'failed'));
expectSame('a domain\'s invoice is a renewal\'s only while the domain is Active or Suspended', [false, true],
    [strpos(notes(438), 'PaymentHood renewal payment P438') !== false, strpos(notes(438), 'PaymentHood payment P438 failed: this invoice stays unpaid.') !== false]);

// A domain's and a service addon's renewal are renewals, as a hosting service's is, the order this module made for them none.
invoice(430, ['duedate' => '2026-12-01']);
Capsule::$tables['tblinvoiceitems'][430] = (object) ['id' => 430, 'invoiceid' => 430, 'type' => 'Domain', 'relid' => 430];
Capsule::$tables['tbldomains'][430] = (object) ['id' => 430, 'status' => 'Active', 'nextduedate' => '2026-12-01'];
Capsule::$tables['tblorders'][530] = (object) ['id' => 530, 'invoiceid' => 430, 'status' => 'Pending', 'notes' => 'Linked to existing invoice #430'];
invoice(431, ['duedate' => '2026-12-01']);
Capsule::$tables['tblinvoiceitems'][431] = (object) ['id' => 431, 'invoiceid' => 431, 'type' => 'Addon', 'relid' => 431];
Capsule::$tables['tblhostingaddons'][431] = (object) ['id' => 431, 'billingcycle' => 'Monthly', 'status' => 'Active', 'nextduedate' => '2026-12-01'];
[$lines, $emails] = told();
$sent = mails();
apply(430, payment('P430', 'failed'));
apply(431, refunded('P431'));
expectSame('a domain\'s or an addon\'s renewal goes as a renewal: unpaid, its renewal\'s note, its customer mailed once, the admins not told of a refund in full',
    [['Unpaid', 'Pending', true], ['Unpaid', true], 2, [$lines, $emails]],
    [[status(430), orderStatus(530), strpos(notes(430), 'PaymentHood renewal payment P430 failed.') !== false],
        [status(431), strpos(notes(431), 'PaymentHood renewal payment P431 failed: it was refunded in full (paid 10.00 USD, refunded 10.00 USD).') !== false],
        mails() - $sent, array_slice(told(), 0, 2)]);

// What the marker compares: a review added to a refund in part is told; an amount spelled another way is not.
invoice(424);
[$lines, $emails] = told();
apply(424, captured('P424', ['refundedAmount' => ['value' => '4.00', 'currency' => 'USD'], 'readyForFulfillment' => false]));
apply(424, captured('P424', ['refundedAmount' => ['value' => '4.0', 'currency' => 'USD'], 'readyForFulfillment' => false]));
$afterSpelling = array_slice(told(), 0, 2);
apply(424, captured('P424', ['refundedAmount' => ['value' => '4.00', 'currency' => 'USD'], 'review' => ['status' => 'held', 'reasons' => []],
    'readyForFulfillment' => false]));
expectSame('an amount spelled another way (4.0, 4.00) is the same note, told once; a review hold added to the refund in part is noted and told again',
    [[$lines + 1, $emails + 1], 1, [$lines + 2, $emails + 2]],
    [$afterSpelling, substr_count(notes(424), 'PaymentHood payment P424, refunded in part: paid 10.00 USD, refunded 4.00 USD, held for review.'),
        array_slice(told(), 0, 2)]);

invoice(418, ['status' => 'Collections']);
invoice(420, ['status' => 'Payment Pending']);
[$lines, $emails] = told();
apply(418, captured('P418', ['review' => ['status' => 'held', 'reasons' => []], 'readyForFulfillment' => false]));
apply(420, captured('P420', ['refundedAmount' => ['value' => '4.00', 'currency' => 'USD'], 'readyForFulfillment' => false]));
expectSame('an invoice in collections, or awaiting another payment, gets the note and the notice too', [true, true, [$lines + 2, $emails + 2]],
    [strpos(notes(418), 'PaymentHood payment P418, held for review: paid 10.00 USD.') !== false,
        strpos(notes(420), 'PaymentHood payment P420, refunded in part: paid 10.00 USD, refunded 4.00 USD.') !== false, array_slice(told(), 0, 2)]);

// A recorded payment refunded in part: WHMCS keeps an invoice it refunds in part as it is.
invoice(419, ['status' => 'Paid']);
capture(419, 'P419');
setField(419, 'paymenthood_payment_id', 'P419');
$refundsAnswer = ['status' => 200, 'body' => json_encode([refund('R419', 'succeeded', ['amount' => ['value' => '4.00', 'currency' => 'USD'], 'referenceId' => 'console-419'])])];
$result = apply(419, captured('P419', ['refundedAmount' => ['value' => '4.00', 'currency' => 'USD'], 'readyForFulfillment' => false]));
expectSame('a recorded payment refunded in part leaves its invoice paid, notes the refund in part, and books it',
    [true, 'Paid', true, [['P419', '10.00', '0.00', '0.00'], ['R419', '0.00', '0.00', '4.00']]],
    [$result['processed'], status(419), strpos(notes(419), 'Payment refunded in part via PaymentHood') !== false, ledger(419)]);

// Paid 40 through PaymentHood and 60 another way: the PaymentHood payment refunded in full is not the invoice refunded.
invoice(425, ['status' => 'Paid', 'total' => '100.00']);
capture(425, 'P425', '40.00');
Capsule::table('tblaccounts')->insert(['gateway' => 'banktransfer', 'invoiceid' => 425, 'transid' => 'BANK-425', 'amountin' => '60.00',
    'fees' => '0.00', 'amountout' => '0.00']);
setField(425, 'paymenthood_payment_id', 'P425');
$refundsAnswer = ['status' => 200, 'body' => json_encode([refund('R425', 'succeeded', ['amount' => ['value' => '40.00', 'currency' => 'USD'], 'referenceId' => 'console-425'])])];
$result = apply(425, captured('P425', ['amount' => ['value' => '40.00', 'currency' => 'USD'], 'capturedAmount' => ['value' => '40.00', 'currency' => 'USD'],
    'refundedAmount' => ['value' => '40.00', 'currency' => 'USD'], 'readyForFulfillment' => false]));
invoice(426, ['status' => 'Refunded']);
capture(426, 'P426');
setField(426, 'paymenthood_payment_id', 'P426');
$refundsAnswer = ['status' => 200, 'body' => json_encode([refund('R426', 'succeeded', ['amount' => ['value' => '4.00', 'currency' => 'USD'], 'referenceId' => 'console-426'])])];
apply(426, captured('P426', ['refundedAmount' => ['value' => '4.00', 'currency' => 'USD'], 'readyForFulfillment' => false]));
expectSame('one of several payments of an invoice refunded in full leaves it paid, the refund booked; an invoice 1.5.1 marked Refunded for a refund in part stays so',
    [true, 'Paid', true, 'Refunded'], [$result['processed'], status(425), in_array(['R425', '0.00', '0.00', '40.00'], ledger(425), true), status(426)]);

// Paid 40 through PaymentHood's merchant API and 60 through a payment recorded before 1.5.0 under its number: another
// payment's.
invoice(432, ['status' => 'Paid', 'total' => '100.00']);
capture(432, 'P432', '40.00');
capture(432, '3432', '60.00');
setField(432, 'paymenthood_payment_id', 'P432');
$refundsAnswer = ['status' => 200, 'body' => json_encode([refund('R432', 'succeeded', ['amount' => ['value' => '40.00', 'currency' => 'USD'], 'referenceId' => 'console-432'])])];
apply(432, captured('P432', ['amount' => ['value' => '40.00', 'currency' => 'USD'], 'capturedAmount' => ['value' => '40.00', 'currency' => 'USD'],
    'refundedAmount' => ['value' => '40.00', 'currency' => 'USD'], 'readyForFulfillment' => false]));
invoice(439, ['status' => 'Paid', 'total' => '40.00']);
capture(439, '3439', '60.00');
$refundsAnswer = ['status' => 200, 'body' => json_encode([refund('R439', 'succeeded', ['amount' => ['value' => '40.00', 'currency' => 'USD'], 'referenceId' => 'console-439'])])];
apply(439, captured('P439', ['amount' => ['value' => '40.00', 'currency' => 'USD'], 'capturedAmount' => ['value' => '40.00', 'currency' => 'USD'],
    'refundedAmount' => ['value' => '40.00', 'currency' => 'USD'], 'readyForFulfillment' => false]));
invoice(441, ['status' => 'Paid', 'total' => '40.00']);
capture(441, 'P441', '40.00');
capture(441, '3441', '60.00');
setField(441, 'paymenthood_payment_id', 'P441');
$refundsAnswer = ['status' => 200, 'body' => json_encode([refund('R441', 'succeeded', ['amount' => ['value' => '40.00', 'currency' => 'USD'], 'referenceId' => 'console-441'])])];
apply(441, captured('P441', ['amount' => ['value' => '40.00', 'currency' => 'USD'], 'capturedAmount' => ['value' => '40.00', 'currency' => 'USD'],
    'refundedAmount' => ['value' => '40.00', 'currency' => 'USD'], 'readyForFulfillment' => false]));
expectSame('a payment refunded in full beside another one recorded before 1.5.0 under its number leaves the invoice paid, though it covered the total (overpaid); so does one whose only transaction is a number of another amount',
    ['Paid', 'Paid', 'Paid'], [status(432), status(441), status(439)]);

// The only installment of an unpaid invoice refunded in full; and a payment recorded on an invoice an admin cancelled by hand.
invoice(433, ['total' => '100.00']);
capture(433, 'P433', '40.00');
setField(433, 'paymenthood_payment_id', 'P433');
$refundsAnswer = ['status' => 200, 'body' => json_encode([refund('R433', 'succeeded', ['amount' => ['value' => '40.00', 'currency' => 'USD'], 'referenceId' => 'console-433'])])];
apply(433, captured('P433', ['amount' => ['value' => '40.00', 'currency' => 'USD'], 'capturedAmount' => ['value' => '40.00', 'currency' => 'USD'],
    'refundedAmount' => ['value' => '40.00', 'currency' => 'USD'], 'readyForFulfillment' => false]));
invoice(434, ['status' => 'Cancelled', 'notes' => 'Cancelled by hand']);
capture(434, 'P434');
setField(434, 'paymenthood_payment_id', 'P434');
$refundsAnswer = ['status' => 200, 'body' => json_encode([refund('R434', 'succeeded', ['referenceId' => 'console-434'])])];
apply(434, refunded('P434'));
invoice(440, ['status' => 'Paid', 'total' => '100.00']);
capture(440, 'P440', '40.00');
setField(440, 'paymenthood_payment_id', 'P440');
$refundsAnswer = ['status' => 200, 'body' => json_encode([refund('R440', 'succeeded', ['amount' => ['value' => '40.00', 'currency' => 'USD'], 'referenceId' => 'console-440'])])];
apply(440, captured('P440', ['amount' => ['value' => '40.00', 'currency' => 'USD'], 'capturedAmount' => ['value' => '40.00', 'currency' => 'USD'],
    'refundedAmount' => ['value' => '40.00', 'currency' => 'USD'], 'readyForFulfillment' => false]));
expectSame('an unpaid invoice whose only installment is refunded in full books the refund and stays unpaid, its balance due again; a cancelled one is never made Refunded; nor one marked paid by hand whose capture did not cover its total',
    ['Unpaid', true, 'Cancelled', 'Paid'], [status(433), in_array(['R433', '0.00', '0.00', '40.00'], ledger(433), true), status(434), status(440)]);

echo "-- the payment read again under the invoice's lock\n";

// An older read, ready, applied after waiting for the lock while another request applied the payment's refund: PaymentHood
// holds the newer state.
invoice(411);
order(511, 411);
hold(411, refunded('P411'));
$calls = [];
$timeouts = [];
Capsule::$lockCalls = [];
$lockAtRead = null;
$onRead = function () use (&$lockAtRead) {
    $lockAtRead = $lockAtRead ?? Capsule::$lockCalls;
};
$result = PaymentHoodInvoice::apply(411, 'app-live', captured('P411'), PaymentHoodInvoice::SOURCE_EVENT);
$onRead = null;
expectSame('an older read of a payment, ready, is applied as the payment is now: refunded in full, nothing is recorded, nothing set up',
    [true, [], 'Cancelled', 'Cancelled'], [$result['processed'], ledger(411), status(411), orderStatus(511)]);
expectSame('read again by its id, in its app with that app\'s key, once the invoice\'s lock is taken, given 8 seconds',
    [['GET', 'https://merchant-api.paymenthood.com/v1/apps/app-live/payments/P411', 'Authorization: Bearer ph_live_K'], ['GET paymenthood_invoice_411'], 8],
    [$calls[0] ?? null, $lockAtRead, $timeouts[0] ?? null]);

invoice(412);
order(512, 412);
hold(412, captured('P412'));
$unread = [];
foreach (['a refusal' => ['status' => 500, 'body' => '{"status":500,"code":"internalError"}'],
             'no answer in time' => ['status' => 0, 'body' => '', 'error' => 'Operation timed out after 8001 milliseconds'],
             'another payment\'s answer' => ['status' => 200, 'body' => json_encode(['referenceId' => '412'] + captured('P999')['raw'])],
             'another invoice\'s answer' => ['status' => 200, 'body' => json_encode(['referenceId' => '413'] + captured('P412')['raw'])],
             'a status this version does not know' => ['status' => 200, 'body' => json_encode(['referenceId' => '412', 'status' => 'settling'] + captured('P412')['raw'])]]
         as $name => $reply) {
    $paymentReply = $reply;
    $result = PaymentHoodInvoice::apply(412, 'app-live', captured('P412'), PaymentHoodInvoice::SOURCE_RETURN);
    $paymentReply = null;
    $unread[$name] = [$result['processed'], $result['outcome']];
}
expectSame('a payment not read again as it was first read (a refusal, no answer in time, another payment\'s or another invoice\'s, a status this version does not know) is not processed, its return shown pending, and changes nothing',
    [['a refusal' => [false, 'paymentpending'], 'no answer in time' => [false, 'paymentpending'], 'another payment\'s answer' => [false, 'paymentpending'],
        'another invoice\'s answer' => [false, 'paymentpending'], 'a status this version does not know' => [false, 'paymentpending']], [], 'Unpaid', 'Pending'],
    [$unread, ledger(412), status(412), orderStatus(512)]);
unset($payments['P412']);
expectSame('nor is one PaymentHood no longer finds', [false, []],
    [PaymentHoodInvoice::apply(412, 'app-live', captured('P412'), PaymentHoodInvoice::SOURCE_EVENT)['processed'], ledger(412)]);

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
hold(141, captured('P141'));
$settle = new ReflectionMethod(PaymentHoodHandler::class, 'settlePaidRenewal');
$settle->setAccessible(true);
Capsule::$lockCalls = [];
$settle->invoke(null, 141, ['status' => 'paid', 'paymentId' => 'P141', 'appId' => 'app-live', 'payment' => captured('P141')]);
expectSame('a renewal the cron finds paid is recorded as its event records it: under the lock, its id, its captured amount and fee',
    [[['P141', '10.00', '0.69', '0.00']], 'Paid', 'GET paymenthood_invoice_141'], [ledger(141), status(141), Capsule::$lockCalls[0] ?? null]);

// Its events all missed: the cron's pre-check reads the renewal's payment refunded in full before WHMCS recorded it.
renewal(142);
hold(142, refunded('P142'));
$renew = new ReflectionMethod(PaymentHoodHandler::class, 'renewInvoice');
$renew->setAccessible(true);
$sent = mails();
$calls = [];
$result = $renew->invoke(null, '5', '142');
expectSame('a renewal the cron finds refunded in full before WHMCS recorded it is not charged again, and is applied as its event would be: nothing recorded, the invoice unpaid, the amounts noted, its customer mailed once',
    ['error', ['GET', 'GET'], [], 'Unpaid', true, 1], [$result['status'], array_column($calls, 0), ledger(142), status(142),
        strpos(notes(142), 'PaymentHood renewal payment P142 failed: it was refunded in full (paid 10.00 USD, refunded 10.00 USD).') !== false,
        mails() - $sent]);
$renew->invoke(null, '5', '142');
expectSame('and at its next run it is mailed of no more', 1, mails() - $sent);

// The cron takes every unpaid renewal, of any age: one whose payment is not paid is applied only while its events could
// still come (11 days since its last change), so its first run after an update does not mail every old one's customer.
renewal(143);
hold(143, payment('P143', 'failed', ['updateTime' => ago(12 * 86400)]));
$sent = mails();
$result = $renew->invoke(null, '5', '143');
expectSame('an old failed renewal the cron finds is not charged again, and not applied: no note, no mail', ['error', '', 0],
    [$result['status'], notes(143), mails() - $sent]);

renewal(144);
hold(144, payment('P144', 'failed'));
$sent = mails();
$renew->invoke(null, '5', '144');
$renew->invoke(null, '5', '144');
expectSame('a failed renewal the cron finds while its events could still come is noted, and its customer mailed, once over two runs', [1, 1],
    [substr_count(notes(144), 'PaymentHood renewal payment P144 failed.'), mails() - $sent]);

renewal(146);
hold(146, captured('P146', ['review' => ['status' => 'held', 'reasons' => []], 'readyForFulfillment' => false]));
[$lines, $emails] = told();
$renew->invoke(null, '5', '146');
$renew->invoke(null, '5', '146');
expectSame('and a held one is noted, and told to the admins, once over two runs', [1, [$lines + 1, $emails + 1]],
    [substr_count(notes(146), 'PaymentHood payment P146, held for review'), array_slice(told(), 0, 2)]);

$gatewayLog = function (): array {
    $counts = array_count_values(array_column($GLOBALS['paymenthoodTestTransactionLog'], 'result'));
    return [$counts['Failed'] ?? 0, $counts['Pending'] ?? 0];
};
[$failedLines, $pendingLines] = $gatewayLog();
$renew->invoke(null, '5', '144');
$renew->invoke(null, '5', '146');
apply(144, payment('P144', 'failed'), PaymentHoodInvoice::SOURCE_RETURN);
$afterReads = $gatewayLog();
apply(144, payment('P144', 'failed'));
apply(146, captured('P146', ['review' => ['status' => 'held', 'reasons' => []], 'readyForFulfillment' => false]));
expectSame('the gateway log has a failed or a held payment from its events alone, never from the cron\'s or the customer\'s reads',
    [[$failedLines, $pendingLines], [$failedLines + 1, $pendingLines + 1]], [$afterReads, $gatewayLog()]);

// Recorded by the cron, then an order WHMCS did not accept: the invoice is paid, and leaves the cron's scan.
renewal(147);
order(247, 147);
hold(147, captured('P147'));
$retries = function (): array {
    return array_keys((array) json_decode((string) PaymentHoodHandler::getGatewaySetting(PaymentHoodHandler::RENEWAL_RETRY_SETTING), true));
};
$GLOBALS['paymenthoodTestApiFailures'] = ['AcceptOrder' => true];
$renew->invoke(null, '5', '147');
$GLOBALS['paymenthoodTestApiFailures'] = [];
$afterFirst = [status(147), orderStatus(247), $retries()];
$retry = new ReflectionMethod(PaymentHoodHandler::class, 'retryRenewals');
$retry->setAccessible(true);
$retry->invoke(null);
expectSame('a renewal the cron recorded whose order WHMCS did not accept is applied again at its next run, though no longer unpaid, and let go once it went through',
    [['Paid', 'Pending', [147]], 'Active', []], [$afterFirst, orderStatus(247), $retries()]);

// Retries of an unpaid invoice, of one past its deadline, and of the sandbox app's while the store is live.
renewal(148);
hold(148, captured('P148'));
renewal(149);
hold(149, captured('P149'));
renewal(163, ['status' => 'Paid']);
order(263, 163);
hold(163, captured('P163'));
PaymentHoodHandler::saveGatewaySetting(PaymentHoodHandler::RENEWAL_RETRY_SETTING, json_encode([
    '148' => ['appId' => 'app-live', 'since' => time() - 60],
    '149' => ['appId' => 'app-live', 'since' => time() - 11 * 86400],
    '163' => ['appId' => 'app-sb', 'since' => time() - 60],
]));
$notSettled = count(logged('processUnpaidInvoices - renewal not settled'));
$calls = [];
$retry->invoke(null);
expectSame('a retry is applied whatever its invoice\'s status (an unpaid one too) and let go once it went through; one past its deadline is left unapplied with an ATTENTION line; one of the sandbox app while the store is live is not applied, and waits',
    ['Paid', 'Unpaid', $notSettled + 1, 'Pending', [149, 163], false],
    [status(148), status(149), count(logged('processUnpaidInvoices - renewal not settled')), orderStatus(263), $retries(),
        strpos((string) json_encode(array_column($calls, 1)), '/apps/app-sb/') !== false]);

// The whole cron run: its retry pass leaves an expired retry to an admin, and its unpaid scan, in this run or a later one,
// never applies that invoice again, nor starts a fresh period for it.
renewal(164);
hold(164, captured('P164'));
PaymentHoodHandler::saveGatewaySetting(PaymentHoodHandler::RENEWAL_RETRY_SETTING, json_encode(['164' => ['appId' => 'app-live', 'since' => time() - 11 * 86400]]));
PaymentHoodHandler::$dueRenewals = function (): array {
    return [(object) ['invoiceId' => 164, 'userid' => 5, 'total' => '10.00', 'duedate' => '2026-12-01', 'billingcycle' => 'Monthly',
        'nextduedate' => '2026-12-01']];
};
$notSettled = count(logged('processUnpaidInvoices - renewal not settled'));
PaymentHoodHandler::processUnpaidInvoices();
$afterFirstRun = [status(164), ledger(164), count(logged('processUnpaidInvoices - renewal not settled')) - $notSettled];
PaymentHoodHandler::processUnpaidInvoices();
$entry = json_decode((string) PaymentHoodHandler::getGatewaySetting(PaymentHoodHandler::RENEWAL_RETRY_SETTING), true)[164] ?? [];
PaymentHoodHandler::$dueRenewals = null;
expectSame('a retry past its deadline is left to an admin with one ATTENTION line, and neither the same cron run\'s scan nor a later one applies its invoice, or starts it again',
    [['Unpaid', [], 1], ['Unpaid', [], 1], true, true],
    [$afterFirstRun, [status(164), ledger(164), count(logged('processUnpaidInvoices - renewal not settled')) - $notSettled],
        !empty($entry['expired']), ($entry['since'] ?? 0) <= time() - 11 * 86400]);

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
