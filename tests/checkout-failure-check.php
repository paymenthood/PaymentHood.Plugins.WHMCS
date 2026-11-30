<?php
// Plain-PHP checks for PaymentHoodHandler::reportCheckoutFailure(): when a customer cannot pay, the shop's admins get
// an activity line and an email, once a day per invoice. No WHMCS and no network: tests/support/fake-whmcs.php.
//   php tests/checkout-failure-check.php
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

function activityLines(): array
{
    return array_values(array_map(function ($row) {
        return $row->description;
    }, Capsule::$tables['tblactivitylog'] ?? []));
}

function emails(): array
{
    return $GLOBALS['paymenthoodTestAdminNotifications'];
}

$refusal = '{"title":"One or more validation errors occurred.","errors":{"$.customerOrder.items[0].category":["<cannot convert>"]}}';

PaymentHoodHandler::reportCheckoutFailure(6973, $refusal);
expectSame('the failure is in the activity log', ['PaymentHood could not start a payment for Invoice ID: 6973.'], activityLines());
expectSame('the admins get one email', 1, count(emails()));
expectSame('it goes to the system admins', 'system', emails()[0]['to'] ?? null);
expectSame('its subject names the invoice', 'PaymentHood could not start a payment for Invoice ID: 6973.', emails()[0]['subject'] ?? null);
expectSame("it carries PaymentHood's answer, escaped", true,
    strpos(emails()[0]['body'] ?? '', '&lt;cannot convert&gt;') !== false && strpos(emails()[0]['body'] ?? '', '<cannot') === false);

PaymentHoodHandler::reportCheckoutFailure(6973, $refusal);
expectSame('a retry the same day adds no line', 1, count(activityLines()));
expectSame('and sends no second email', 1, count(emails()));

// WHMCS may append the client to the line; the report still counts.
$first = array_key_first(Capsule::$tables['tblactivitylog']);
Capsule::$tables['tblactivitylog'][$first]->description .= ' - User ID: 1554';
PaymentHoodHandler::reportCheckoutFailure(6973, $refusal);
expectSame('a line with the client appended still counts as reported', 1, count(emails()));

PaymentHoodHandler::reportCheckoutFailure(697, $refusal);
expectSame('another invoice whose number starts the same is reported on its own', 2, count(emails()));

Capsule::$tables['tblactivitylog'][$first]->date = date('Y-m-d H:i:s', time() - 25 * 3600);
PaymentHoodHandler::reportCheckoutFailure(6973, $refusal);
expectSame('a report older than a day does not hold back the next', 3, count(emails()));

PaymentHoodHandler::reportCheckoutFailure(0, '{"error":"Upstream call failed"}');
PaymentHoodHandler::reportCheckoutFailure(0, '{"error":"Upstream call failed"}');
expectSame('a list of payment methods that did not load is reported once a day', 4, count(emails()));
expectSame('under its own subject', 'PaymentHood could not list the payment methods.', emails()[3]['subject'] ?? null);

echo $failures === 0 ? "\nAll checks passed.\n" : "\n$failures check(s) failed.\n";
exit($failures === 0 ? 0 : 1);
