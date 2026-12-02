<?php
// Plain-PHP checks for the PaymentHood addresses the module calls: production's, unless WHMCS's configuration.php
// defines PAYMENTHOOD_API_URL, PAYMENTHOOD_CONSOLE_API_URL and PAYMENTHOOD_CONSOLE_URL to use another PaymentHood
// deployment. No WHMCS and no network: tests/support/fake-whmcs.php.
//   php tests/service-address-check.php
// Exits 1 when an expectation failed.

define('WHMCS', true);

require __DIR__ . '/support/fake-whmcs.php';
require __DIR__ . '/../modules/gateways/paymenthood.php';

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

function refusal(array $defined): string
{
    try {
        PaymentHoodHandler::serviceUrls($defined);
        return 'accepted';
    } catch (\RuntimeException $e) {
        return $e->getMessage();
    }
}

expectSame('a store calls the payment API in production', 'https://merchant-api.paymenthood.com/api/v1',
    PaymentHoodHandler::paymenthood_getPaymentBaseUrl());
expectSame('and the console API', 'https://console-api.paymenthood.com/api', PaymentHoodHandler::paymenthood_getPaymentAppBaseUrl());
expectSame('and links to the console', 'https://console.paymenthood.com', PaymentHoodHandler::paymenthood_ConsoleUrl());

$other = [
    'PAYMENTHOOD_API_URL' => 'https://payments.example.test/api/v1/',
    'PAYMENTHOOD_CONSOLE_API_URL' => 'https://console-api.example.test/api',
    'PAYMENTHOOD_CONSOLE_URL' => 'https://console.example.test/',
];
expectSame("another deployment's three addresses are used, without a closing slash", [
    'PAYMENTHOOD_API_URL' => 'https://payments.example.test/api/v1',
    'PAYMENTHOOD_CONSOLE_API_URL' => 'https://console-api.example.test/api',
    'PAYMENTHOOD_CONSOLE_URL' => 'https://console.example.test',
], PaymentHoodHandler::serviceUrls($other));

$partial = $other;
unset($partial['PAYMENTHOOD_CONSOLE_API_URL']);
expectSame('a partial set is refused, naming what is missing',
    'PaymentHood: configuration.php defines PAYMENTHOOD_API_URL, PAYMENTHOOD_CONSOLE_URL but not '
    . 'PAYMENTHOOD_CONSOLE_API_URL. Define all three PaymentHood addresses, or none.', refusal($partial));
$notBase = ' in configuration.php must be an https:// address with a host and no user, query or fragment.';
expectSame('a plain-http address is refused', 'PaymentHood: PAYMENTHOOD_API_URL' . $notBase,
    refusal(['PAYMENTHOOD_API_URL' => 'http://payments.example.test/api/v1'] + $other));
expectSame('so is a value that is not an address', 'PaymentHood: PAYMENTHOOD_CONSOLE_URL' . $notBase,
    refusal(['PAYMENTHOOD_CONSOLE_URL' => true] + $other));
expectSame('so is https:// with no host', 'PaymentHood: PAYMENTHOOD_API_URL' . $notBase,
    refusal(['PAYMENTHOOD_API_URL' => 'https://'] + $other));
expectSame('so is an address with a user', 'PaymentHood: PAYMENTHOOD_CONSOLE_API_URL' . $notBase,
    refusal(['PAYMENTHOOD_CONSOLE_API_URL' => 'https://someone:secret@console-api.example.test/api'] + $other));
expectSame('so is one with a query, as the API paths follow it', 'PaymentHood: PAYMENTHOOD_API_URL' . $notBase,
    refusal(['PAYMENTHOOD_API_URL' => 'https://payments.example.test/api/v1?x=1'] + $other));
expectSame('so is one with a fragment', 'PaymentHood: PAYMENTHOOD_CONSOLE_URL' . $notBase,
    refusal(['PAYMENTHOOD_CONSOLE_URL' => 'https://console.example.test/#top'] + $other));
expectSame('a port is fine', 'https://payments.example.test:8443/api/v1',
    PaymentHoodHandler::serviceUrls(['PAYMENTHOOD_API_URL' => 'https://payments.example.test:8443/api/v1/'] + $other)['PAYMENTHOOD_API_URL']);

// Last, as a constant stays defined: what configuration.php defines reaches every call.
foreach ($other as $name => $url) {
    define($name, $url);
}
expectSame('configuration.php moves the payment API', 'https://payments.example.test/api/v1',
    PaymentHoodHandler::paymenthood_getPaymentBaseUrl());
expectSame('the console API', 'https://console-api.example.test/api', PaymentHoodHandler::paymenthood_getPaymentAppBaseUrl());
expectSame('and the console links', 'https://console.example.test', PaymentHoodHandler::paymenthood_ConsoleUrl());

echo $failures === 0 ? "\nAll checks passed.\n" : "\n$failures check(s) failed.\n";
exit($failures === 0 ? 0 : 1);
