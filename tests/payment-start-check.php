<?php
// Plain-PHP checks for where a payment may start and how a used invoice is told apart. PaymentHood takes one payment
// per invoice, so a payment started where nobody pays (WHMCS's mails, its cron, the admin area, an API or callback
// request) expires unused and leaves the invoice unpayable. No WHMCS and no network: tests/support/fake-whmcs.php.
//   php tests/payment-start-check.php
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

// A WHMCS root with a client-area page, and a module folder holding a file of the same name.
$root = sys_get_temp_dir() . '/paymenthood-start-' . getmypid();
@mkdir($root . '/crons', 0777, true);
@mkdir($root . '/modules/gateways/callback', 0777, true);

function request(string $method, string $script): array
{
    return ['REQUEST_METHOD' => $method, 'SCRIPT_FILENAME' => $script];
}

$starts = function (string $sapi, bool $admin, array $server, ?string $rootDir = null) use ($root): bool {
    return PaymentHoodHandler::isCustomerPaymentRequest($sapi, $admin, $server, $rootDir ?? $root);
};

expectSame("the invoice page's Pay button may start a payment", true, $starts('fpm-fcgi', false, request('POST', "$root/viewinvoice.php")));
expectSame('the invoice page shown may (it starts none until Pay)', true, $starts('fpm-fcgi', false, request('GET', "$root/viewinvoice.php")));
expectSame('the page the checkout leads to may', true, $starts('fpm-fcgi', false, request('GET', "$root/cart.php")));
expectSame("the checkout's own POST may not, as it draws its mails' links", false, $starts('fpm-fcgi', false, request('POST', "$root/cart.php")));
expectSame('the client area may', true, $starts('fpm-fcgi', false, request('GET', "$root/clientarea.php")));
expectSame('a form posted to the client area (Add Funds) may not', false, $starts('fpm-fcgi', false, request('POST', "$root/clientarea.php")));
expectSame('an upgrade may', true, $starts('fpm-fcgi', false, request('GET', "$root/upgrade.php")));
expectSame("an upgrade's own POST may not", false, $starts('fpm-fcgi', false, request('POST', "$root/upgrade.php")));
expectSame('the cron may not, as it mails the new invoices', false, $starts('cli', false, request('GET', "$root/viewinvoice.php")));
expectSame('the cron called over HTTP may not', false, $starts('fpm-fcgi', false, request('GET', "$root/crons/cron.php")));
expectSame('the admin area may not', false, $starts('fpm-fcgi', true, request('GET', "$root/viewinvoice.php")));
expectSame('a callback may not', false,
    $starts('fpm-fcgi', false, request('POST', "$root/modules/gateways/callback/paymenthood.php")));
expectSame("a module's file named like a client page may not", false,
    $starts('fpm-fcgi', false, request('GET', "$root/modules/gateways/callback/cart.php")));
expectSame('a request with no method may not', false, $starts('fpm-fcgi', false, ['SCRIPT_FILENAME' => "$root/cart.php"]));
expectSame('outside WHMCS (no ROOTDIR) the page name decides', true,
    PaymentHoodHandler::isCustomerPaymentRequest('fpm-fcgi', false, request('GET', '/elsewhere/viewinvoice.php'), null));

// The cron runs on the CLI: its invoice mail gets a plain link to the invoice, and no payment is started.
$link = paymenthood_link(['invoiceid' => 6756, 'systemurl' => 'https://shop.example/']);
expectSame('a mail drawn by the cron gets a plain link to the invoice',
    '<a href="https://shop.example/viewinvoice.php?id=6756">Pay with PaymentHood</a>', $link);

$expired = ['paymentState' => 'Failed',
    'lastError' => 'Created state has reached its timeout and system automatically Cancel the payment.. Canceled.'];
expectSame('a payment nobody used and PaymentHood cancelled is an unused expiry', true,
    PaymentHoodHandler::isUnusedPaymentExpiry($expired));
expectSame('an approved payment that timed out is not', false, PaymentHoodHandler::isUnusedPaymentExpiry(
    ['paymentState' => 'Failed', 'lastError' => 'Approved state has reached its timeout and system automatically Cancel the payment.']));
expectSame('a declined payment is not', false,
    PaymentHoodHandler::isUnusedPaymentExpiry(['paymentState' => 'Failed', 'lastError' => 'PaymentProvider message: {}']));
expectSame('a captured payment is not', false,
    PaymentHoodHandler::isUnusedPaymentExpiry(['paymentState' => 'Captured'] + $expired));
expectSame('a payment with no state is not', false, PaymentHoodHandler::isUnusedPaymentExpiry([]));

$duplicate = '{"TypeName":"DuplicateReferenceIdException","TypeFullName":"Paymenting.Service.Exceptions.DuplicateReferenceIdException",'
    . '"Message":"ProviderReferenceId already used, paymentId : 3111","Data":{"IsApiError":"true"},"InnerMessage":null}';
expectSame("PaymentHood's refusal of a second payment for an invoice is recognised", true,
    PaymentHoodHandler::isDuplicateReferenceError($duplicate));
expectSame('so is its message alone', true,
    PaymentHoodHandler::isDuplicateReferenceError('ProviderReferenceId already used, paymentId : 3111'));
expectSame('another refusal is not', false,
    PaymentHoodHandler::isDuplicateReferenceError('{"title":"One or more validation errors occurred."}'));

@rmdir($root . '/modules/gateways/callback');
@rmdir($root . '/modules/gateways');
@rmdir($root . '/modules');
@rmdir($root . '/crons');
@rmdir($root);

echo $failures === 0 ? "\nAll checks passed.\n" : "\n$failures check(s) failed.\n";
exit($failures === 0 ? 0 : 1);
