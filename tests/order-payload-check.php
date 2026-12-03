<?php
// Plain-PHP checks for what a payment's order says it is for (its description, which PaymentHood's payment page shows):
// the invoice's first line that says something, its description or else its type. No WHMCS and no network: the invoice
// is in the stand-in database of tests/support/fake-whmcs.php.
//   php tests/order-payload-check.php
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

/** The order's description for an invoice of these lines, each [description, type, amount]. */
function describe(array $lines): ?string
{
    Capsule::$tables = [];
    foreach ($lines as $index => [$description, $type, $amount]) {
        $id = $index + 1;
        Capsule::$tables['tblinvoiceitems'][$id] = (object) ['id' => $id, 'invoiceid' => 7, 'type' => $type, 'relid' => $id,
            'description' => $description, 'amount' => $amount, 'taxed' => '0'];
    }
    Capsule::$tables['tblinvoiceitems'][99] = (object) ['id' => 99, 'invoiceid' => 8, 'type' => 'Hosting', 'relid' => 1,
        'description' => 'Another invoice\'s line', 'amount' => '1.00', 'taxed' => '0'];

    $method = new ReflectionMethod(PaymentHoodHandler::class, 'orderDescription');
    $method->setAccessible(true);

    return $method->invoke(null, 7);
}

expectSame("the invoice's first line's description", 'Annual plan',
    describe([['Annual plan', 'Hosting', '10.00'], ['Setup', 'Item', '5.00']]));
expectSame('trimmed', 'Annual plan', describe([["  Annual plan\n", 'Hosting', '10.00']]));
expectSame('a line with no description and no amount is skipped', 'Setup',
    describe([['', 'Hosting', '0.00'], ['Setup', 'Item', '5.00']]));
expectSame('one with no description but an amount says its type', 'AddFunds', describe([['', 'AddFunds', '10.00']]));
expectSame('or "Item", where it has no type either', 'Item', describe([['', '', '10.00']]));
expectSame('an invoice with no line has none, never another invoice\'s', null, describe([]));

Capsule::$failingTables = ['tblinvoiceitems'];
expectSame('nor one whose lines could not be read', null, describe([['Annual plan', 'Hosting', '10.00']]));
Capsule::$failingTables = [];

echo $failures === 0 ? "\nAll checks passed.\n" : "\n$failures check(s) failed.\n";
exit($failures === 0 ? 0 : 1);
