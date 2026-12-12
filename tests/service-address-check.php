<?php
// Plain-PHP checks for the PaymentHood addresses the module calls: production's, unless WHMCS's configuration.php
// defines PAYMENTHOOD_API_URL and PAYMENTHOOD_CONSOLE_URL to use another PaymentHood deployment. No WHMCS and no network:
// tests/support/fake-whmcs.php.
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

expectSame('a store calls the merchant API in production', 'https://merchant-api.paymenthood.com',
    PaymentHoodHandler::paymenthood_getPaymentBaseUrl());
expectSame("and its /v1 paths at its origin", ['https://merchant-api.paymenthood.com', '/v1/apps/app-a/payments'],
    [PaymentHoodMerchantApi::baseUrl(), PaymentHoodMerchantApi::appRoute('app-a', ['payments'])]);
expectSame('and links to the console', 'https://console.paymenthood.com', PaymentHoodHandler::paymenthood_ConsoleUrl());
expectSame('and no other API of PaymentHood\'s: the console API\'s address is gone', [false, ['PAYMENTHOOD_API_URL', 'PAYMENTHOOD_CONSOLE_URL']],
    [method_exists('PaymentHoodHandler', 'paymenthood_getPaymentAppBaseUrl'), array_keys(PaymentHoodHandler::serviceUrls([]))]);

expectSame("the console's page of an app's gateways (the currency notice's and the settings' links)",
    'https://console.paymenthood.com/apps/app-a/gateways', PaymentHoodHandler::consoleGatewaysUrl('app-a'));
expectSame("the console's page of a payment (the order's View in PaymentHood, the report's Details), by its id",
    'https://console.paymenthood.com/apps/app-a/payments/06ABQ3Z1M8K2XRWD', PaymentHoodHandler::consolePaymentUrl('app-a', '06ABQ3Z1M8K2XRWD'));
expectSame('or by the number PaymentHood\'s earlier API gave it', 'https://console.paymenthood.com/apps/app-a/payments/3111',
    PaymentHoodHandler::consolePaymentUrl('app-a', '3111'));
expectSame("and the app's project billing, where an inactive app's project is paid again",
    'https://console.paymenthood.com/apps/app-a/billing', PaymentHoodHandler::getManageProjectsUrl('app-a'));
expectSame('an id goes into the address encoded', 'https://console.paymenthood.com/apps/a%2Fb/payments/x%3Fy',
    PaymentHoodHandler::consolePaymentUrl('a/b', 'x?y'));
expectSame('and into a path of the merchant API', '/v1/apps/a%2Fb/payments/x%3Fy',
    PaymentHoodMerchantApi::appRoute('a/b', ['payments', 'x?y']));

expectSame("an address written for an earlier version, ending in /api/v1, is taken at its origin, a port and a path kept",
    'https://payments.example.test:8443/ph',
    PaymentHoodMerchantApi::baseUrlOf('https://payments.example.test:8443/ph/api/v1'));
expectSame('and drops a closing slash, whatever the case of /api/v1', 'https://payments.example.test',
    PaymentHoodMerchantApi::baseUrlOf('https://payments.example.test/API/V1/'));

$other = [
    'PAYMENTHOOD_API_URL' => 'https://payments.example.test/api/v1/',
    'PAYMENTHOOD_CONSOLE_URL' => 'https://console.example.test/',
];
expectSame("another deployment's two addresses are used, without a closing slash", [
    'PAYMENTHOOD_API_URL' => 'https://payments.example.test/api/v1',
    'PAYMENTHOOD_CONSOLE_URL' => 'https://console.example.test',
], PaymentHoodHandler::serviceUrls($other));

$partial = $other;
unset($partial['PAYMENTHOOD_CONSOLE_URL']);
expectSame('one alone is refused, naming what is missing',
    'PaymentHood: configuration.php defines PAYMENTHOOD_API_URL but not PAYMENTHOOD_CONSOLE_URL. Define both PaymentHood '
    . 'addresses, or none.', refusal($partial));
$notBase = ' in configuration.php must be an https:// address with a host and no user, query or fragment.';
expectSame('a plain-http address is refused', 'PaymentHood: PAYMENTHOOD_API_URL' . $notBase,
    refusal(['PAYMENTHOOD_API_URL' => 'http://payments.example.test/api/v1'] + $other));
expectSame('so is a value that is not an address', 'PaymentHood: PAYMENTHOOD_CONSOLE_URL' . $notBase,
    refusal(['PAYMENTHOOD_CONSOLE_URL' => true] + $other));
expectSame('so is https:// with no host', 'PaymentHood: PAYMENTHOOD_API_URL' . $notBase,
    refusal(['PAYMENTHOOD_API_URL' => 'https://'] + $other));
expectSame('so is an address with a user', 'PaymentHood: PAYMENTHOOD_CONSOLE_URL' . $notBase,
    refusal(['PAYMENTHOOD_CONSOLE_URL' => 'https://someone:secret@console.example.test/'] + $other));
expectSame('so is one with a query, as the API paths follow it', 'PaymentHood: PAYMENTHOOD_API_URL' . $notBase,
    refusal(['PAYMENTHOOD_API_URL' => 'https://payments.example.test/api/v1?x=1'] + $other));
expectSame('so is one with a fragment', 'PaymentHood: PAYMENTHOOD_CONSOLE_URL' . $notBase,
    refusal(['PAYMENTHOOD_CONSOLE_URL' => 'https://console.example.test/#top'] + $other));
expectSame('a port is fine', 'https://payments.example.test:8443/api/v1',
    PaymentHoodHandler::serviceUrls(['PAYMENTHOOD_API_URL' => 'https://payments.example.test:8443/api/v1/'] + $other)['PAYMENTHOOD_API_URL']);

// Last, as a constant stays defined: what configuration.php defines reaches every call. A test WHMCS set up for an
// earlier version also defines PAYMENTHOOD_CONSOLE_API_URL, which is read no more.
foreach ($other + ['PAYMENTHOOD_CONSOLE_API_URL' => 'https://console-api.example.test/api'] as $name => $url) {
    define($name, $url);
}
expectSame('configuration.php moves the merchant API', 'https://payments.example.test/api/v1',
    PaymentHoodHandler::paymenthood_getPaymentBaseUrl());
expectSame("and its base with it", 'https://payments.example.test', PaymentHoodMerchantApi::baseUrl());
expectSame('and the console links', 'https://console.example.test', PaymentHoodHandler::paymenthood_ConsoleUrl());
expectSame("the app's pages with them", 'https://console.example.test/apps/app-a/gateways', PaymentHoodHandler::consoleGatewaysUrl('app-a'));

echo $failures === 0 ? "\nAll checks passed.\n" : "\n$failures check(s) failed.\n";
exit($failures === 0 ? 0 : 1);
