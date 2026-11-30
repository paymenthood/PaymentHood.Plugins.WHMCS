<?php
// Plain-PHP checks for the order the handler sends PaymentHood with a payment: every item's category must be one
// PaymentHood accepts, or it refuses the whole payment (400) and the customer cannot pay. No WHMCS and no network:
// the invoice is in the stand-in database of tests/support/fake-whmcs.php.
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

/** PaymentProviderCustomerOrderItemCategory on PaymentHood's side. */
const ACCEPTED_CATEGORIES = ['DigitalGoods', 'PhysicalGoods'];

/** The order the handler builds for an invoice with one line of each given WHMCS item type. */
function buildOrder(array $itemTypes): array
{
    Capsule::$tables = [];
    $total = 0.0;
    foreach ($itemTypes as $index => $type) {
        $id = $index + 1;
        Capsule::$tables['tblinvoiceitems'][$id] = (object) [
            'id' => $id, 'invoiceid' => 7, 'type' => $type, 'relid' => $id,
            'description' => "$type line", 'amount' => '10.00', 'taxed' => '0',
        ];
        $total += 10.0;
    }
    Capsule::$tables['tblinvoices'][7] = (object) [
        'id' => 7, 'subtotal' => $total, 'tax' => 0, 'tax2' => 0, 'credit' => 0, 'total' => $total,
    ];

    $build = new ReflectionMethod(PaymentHoodHandler::class, 'buildCustomerOrderPayload');
    $build->setAccessible(true);

    return $build->invoke(null, 1, 7, 'USD', $total, ['clientdetails' => ['userid' => 1, 'email' => 'buyer@example.com']]);
}

$whmcsItemTypes = ['AddFunds', 'Hosting', 'Domain', 'DomainRegister', 'Addon', 'Upgrade', 'Item', 'Invoice', 'LateFee', ''];
$order = buildOrder($whmcsItemTypes);

expectSame('one item per invoice line', count($whmcsItemTypes), count($order['items'] ?? []));
foreach ($order['items'] ?? [] as $index => $item) {
    $type = $whmcsItemTypes[$index] !== '' ? $whmcsItemTypes[$index] : '(no type)';
    expectSame("$type line has a category PaymentHood accepts", true, in_array($item['category'] ?? null, ACCEPTED_CATEGORIES, true));
}

$addFunds = buildOrder(['AddFunds']);
expectSame('an Add Funds invoice is digital goods', 'DigitalGoods', $addFunds['items'][0]['category'] ?? null);

echo $failures === 0 ? "\nAll checks passed.\n" : "\n$failures check(s) failed.\n";
exit($failures === 0 ? 0 : 1);
