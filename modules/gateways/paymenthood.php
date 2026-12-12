<?php
use WHMCS\Database\Capsule;

if (!defined("WHMCS"))
    die("This file cannot be accessed directly");

$handlerPath = __DIR__ . '/../addons/paymenthood/paymenthoodhandler.php';
if (!file_exists($handlerPath)) {
    die('PaymentHood installation incomplete: Missing required file at modules/addons/paymenthood/paymenthoodhandler.php. Please ensure ALL plugin files and directories are uploaded to your WHMCS installation.');
}
require_once $handlerPath;

// Verify the class was loaded successfully
if (!class_exists('PaymentHoodHandler')) {
    die('PaymentHood installation error: The file modules/addons/paymenthood/paymenthoodhandler.php exists but the PaymentHoodHandler class could not be loaded. The file may be corrupted or incomplete. Please re-upload the file ensuring it is transferred in binary mode (not ASCII mode in FTP) and verify the file size matches the original.');
}

// Load WHMCS functions if not already loaded
if (!function_exists('addInvoiceRefund')) {
    require_once ROOTDIR . '/includes/invoicefunctions.php';
}
if (!function_exists('localAPI')) {
    require_once ROOTDIR . '/includes/functions.php';
}

if (!defined('paymenthood_GATEWAY')) {
    define('paymenthood_GATEWAY', 'paymenthood');
}

// Nothing runs when this file is loaded, and nothing in it reads a request to connect or changes the stored
// connection: WHMCS loads a gateway module on public pages too (the callback, the cart, an invoice). Connecting is the
// PaymentHood Connection addon's admin page (modules/addons/paymenthoodconnect).

/**
 * Gateway module metadata (used by WHMCS module discovery/UI, including Apps & Integrations).
 */
function paymenthood_MetaData()
{
    return [
        'DisplayName' => 'PaymentHood (Secure Invoice Payments)',
        // WHMCS gateway module API version (1.1 is current for modern gateway modules).
        'APIVersion' => '1.1',
    ];
}

function paymenthood_config()
{
    // Whether this WHMCS is connected to a PaymentHood project
    $activated = Capsule::table('tblpaymentgateways')
        ->where('gateway', paymenthood_GATEWAY)
        ->where('setting', 'activated')
        ->value('value');

    // Keep the gateway name stable in admin + gateway lists.
    // Sandbox indication is shown only on the checkout page via a client-area hook.
    $friendlyName = 'PaymentHood';
    // Build base configuration
    $config = [
        'FriendlyName' => [
            'Type' => 'System',
            'Value' => $friendlyName,
        ],
        'Description' => [
            'Type' => 'System',
            'Value' => 'Accept payments through PaymentHood with support for multiple payment gateways, subscription management, and secure payment processing. Seamlessly integrate with your WHMCS billing system for automated invoice payments.'
        ],
        'activation' => [
            'FriendlyName' => 'PaymentHood Connection',
            'Type' => 'system',
            'Description' => paymenthood_getConnectionStatus(),
        ],
        'IsSandboxActivated' => [
            'FriendlyName' => 'Use Sandbox Mode',
            'Type' => 'yesno',
            'Description' => 'Enable to use sandbox credentials for testing. Disable to use live credentials for production.'
                . ($activated == '1' ? '' : ' (Connect PaymentHood to apply this setting.)'),
        ],
    ];

    $inactiveState = PaymentHoodHandler::refreshAppInactiveState();
    if (!empty($inactiveState['isInactive'])) {
        $config['projectStatus'] = [
            'FriendlyName' => 'Project Status',
            'Type' => 'system',
            'Description' => paymenthood_getInactiveProjectNotice($inactiveState),
        ];
    }

    // Add extra links only if activated
    if ($activated == '1') {
        $config['manageSandboxGateways'] = [
            'FriendlyName' => 'Manage Sandbox Gateways',
            'Type' => 'system',
            'Description' => paymenthood_getManageSandboxGatewaysLink(),
        ];

        $config['manageLiveGateways'] = [
            'FriendlyName' => 'Manage Live Gateways',
            'Type' => 'system',
            'Description' => paymenthood_getManageLiveGatewaysLink(),
        ];
    }

    // Add checkout message field
    $config['checkoutMessage'] = [
        'FriendlyName' => 'Checkout Message',
        'Type' => 'textarea',
        'Rows' => '3',
        'Description' => 'Optional message to display to customers on the checkout page above payment methods. Supports HTML.',
        'Default' => 'To proceed with your payment, please click "Complete Order".<br>You will then be redirected to PaymentHood, where you can choose your preferred payment method or gateway.',
    ];

    return $config;
}

function paymenthood_getInactiveProjectNotice(array $inactiveState)
{
    $appId = isset($inactiveState['appId']) ? trim((string) $inactiveState['appId']) : '';
    $message = isset($inactiveState['message']) ? trim((string) $inactiveState['message']) : '';
    $detectedAt = isset($inactiveState['detectedAt']) ? trim((string) $inactiveState['detectedAt']) : '';
    $renewUrl = PaymentHoodHandler::getManageProjectsUrl($appId);

    $html = '<div style="padding:12px 14px;border:1px solid #f5c2c7;background:#fff3f3;color:#842029;border-radius:6px;">';
    $html .= '<div style="font-weight:bold;margin-bottom:6px;">PaymentHood project expired</div>';
    $html .= '<div>Your PaymentHood app is inactive. Renew the project to restore checkout and admin actions.</div>';

    if ($renewUrl) {
        $html .= '<div style="margin-top:12px;">'
            . '<a href="' . htmlspecialchars($renewUrl) . '" target="_blank" rel="noopener" '
            . 'style="padding:8px 16px;background:#dc3545;color:white;border-radius:4px;text-decoration:none;display:inline-block;">'
            . 'Renew PaymentHood Project'
            . '</a></div>';
    }

    $html .= '</div>';

    return $html;
}

/**
 * What the gateway's settings page says about the connection: which PaymentHood project this WHMCS is connected to,
 * and the way to the page where it is connected, connected to another project or disconnected.
 *
 * It only reads. Showing the settings page starts no connect and makes no state: connecting is an action of the
 * PaymentHood Connection addon's admin page, which WHMCS opens for a signed-in admin only.
 */
function paymenthood_getConnectionStatus()
{
    $connection = PaymentHoodHandler::getConnection();

    return PaymentHoodHandler::renderTemplate('connection-status', ['connection' => $connection, 'sandboxMode' => null])
        . '<div style="margin-top:12px;">'
        . '<a href="' . htmlspecialchars(PaymentHoodHandler::getConnectionPageUrl()) . '" data-testid="paymenthood-connection-page"
                style="padding:8px 16px;background:#007bff;color:white;border-radius:4px;text-decoration:none;display:inline-block;">'
        . ($connection['connected'] ? 'Connect to another project or disconnect' : 'Connect PaymentHood')
        . '</a></div>'
        . '<div style="margin-top:8px;">This opens <strong>Addons &gt; PaymentHood Connection</strong>. If WHMCS says that page is not available, '
        . 'activate the <strong>PaymentHood Connection</strong> addon under System Settings &gt; Addon Modules and give your administrator role access to it.</div>';
}

function paymenthood_getManageSandboxGatewaysLink()
{
    $sandboxAppId = PaymentHoodHandler::getGatewaySandboxAppId();
    $manageUrl = PaymentHoodHandler::consoleGatewaysUrl((string) $sandboxAppId);
    return '<a href="' . htmlspecialchars($manageUrl) . '" 
                target="_blank"
                style="padding:8px 16px;background:#28a745;color:white;border-radius:4px;text-decoration:none;display:inline-block;">
                Manage Sandbox Gateways in PaymentHood Console
            </a>';
}

function paymenthood_getManageLiveGatewaysLink()
{
    $liveAppId = PaymentHoodHandler::getGatewayLiveAppId();
    $manageUrl = PaymentHoodHandler::consoleGatewaysUrl((string) $liveAppId);
    return '<a href="' . htmlspecialchars($manageUrl) . '" 
                target="_blank"
                style="padding:8px 16px;background:#28a745;color:white;border-radius:4px;text-decoration:none;display:inline-block;">
                Manage Live Gateways in PaymentHood Console
            </a>';
}

function paymenthood_link($params)
{
    try {
        // WHMCS also draws this link for its mails, in its cron, in the admin area and in API and callback requests.
        // A payment started there is used by nobody and expires about an hour later, and PaymentHood then refuses
        // another one for the same invoice, so only a customer's own page may start one; the rest get a plain link.
        if ((defined('WHMCS_MAIL') && WHMCS_MAIL) || !PaymentHoodHandler::isCustomerPaymentPage()) {
            $systemUrl = rtrim((string) ($params['systemurl'] ?? PaymentHoodHandler::getSystemUrl()), '/');
            $invoiceId = (int) ($params['invoiceid'] ?? 0);
            $invoiceUrl = $invoiceId > 0
                ? $systemUrl . '/viewinvoice.php?id=' . $invoiceId
                : $systemUrl . '/clientarea.php?action=invoices';

            return '<a href="' . htmlspecialchars($invoiceUrl, ENT_QUOTES, 'UTF-8') . '">Pay with PaymentHood</a>';
        }

        return paymenthoodHandler::handleInvoice($params);
    } catch (\Throwable $ex) {
        PaymentHoodHandler::safeLogModuleCall('gateway_link_error', [
            'invoiceId' => $params['invoiceid'] ?? null
        ], [
            'error' => $ex->getMessage()
        ]);

        if ($ex instanceof PaymentHoodAppInactiveException) {
            return PaymentHoodHandler::renderAppInactiveError($ex->getAppId(), $ex->getMessage());
        }

        // Stay on the same invoice page and show message
        return '<div class="alert alert-danger">Error: ' . htmlspecialchars($ex->getMessage()) . '</div>';
    }
}

function paymenthood_refund($params)
{
    try {
        // WHMCS Fields
        $invoiceId = (int) $params['invoiceid'];
        $transactionId = $params['transid']; // PaymentHood paymentId
        $refundAmount = $params['amount'];
        $currency = $params['currency'];
        $clientId = (int) $params['clientdetails']['userid'];

        // Gateway Credentials
        $credentials = PaymentHoodHandler::getGatewayCredentials();
        $appId = $credentials['appId'];

        PaymentHoodHandler::safeLogModuleCall('gateway_refund_initiated', [
            'invoiceId' => $invoiceId,
            'transactionId' => $transactionId,
            'amount' => $refundAmount,
            'currency' => $currency,
            'clientId' => $clientId
        ], []);

        // 1. Check if invoice was paid by PaymentHood
        $invoicePaymentMethod = Capsule::table('tblinvoices')
            ->where('id', $invoiceId)
            ->value('paymentmethod');

        if ($invoicePaymentMethod !== paymenthood_GATEWAY) {
            PaymentHoodHandler::safeLogModuleCall('gateway_refund_invalid_gateway', [
                'invoiceId' => $invoiceId
            ], [
                'expected' => paymenthood_GATEWAY,
                'actual' => $invoicePaymentMethod,
                'error' => 'Invoice was not paid using PaymentHood gateway'
            ]);

            return [
                'status' => 'error',
                'rawdata' => 'Invoice was not paid using PaymentHood gateway'
            ];
        }

        // Safety check
        if (!$transactionId) {
            return [
                'status' => 'error',
                'rawdata' => 'Missing PaymentHood paymentId (transid)'
            ];
        }

        return paymenthood_refundPayment($invoiceId, (string) $transactionId, $refundAmount, (string) $currency, (string) $appId);
    } catch (\Throwable $e) {
        // Its class and message: a trace holds the arguments of every call, a key among them.
        PaymentHoodHandler::safeLogModuleCall(
            'gateway_refund_exception',
            [
                'invoiceId' => $params['invoiceid'] ?? null,
                'transactionId' => $params['transid'] ?? null,
                'amount' => $params['amount'] ?? null
            ],
            [
                'class' => get_class($e),
                'error' => $e->getMessage(),
            ]
        );

        return [
            'status' => 'error',
            'rawdata' => $e->getMessage()
        ];
    }
}

/**
 * A refund: the payment of the WHMCS transaction being refunded, in the app the invoice records it was paid in (the mode
 * in use may have changed since), refunded whole and in its own currency, with the amount WHMCS records, which PaymentHood
 * refuses where it is not the payment's whole captured amount. Its reference is the refund's, not the try's
 * (PaymentHoodInvoice::refundReference()): a try sent again after an answer lost on its way names the same refund, which
 * PaymentHood answers, or sends on where it stopped, and WHMCS records; one that failed or was rejected gives way to the
 * next. An answer lost, or that names no status, is read back by the reference before it is taken as lost. WHMCS records
 * nothing of a refund whose answer stays lost: its event books it once the answer had its time
 * (PaymentHoodInvoice::bookRefunds()). The shop's key needs its "Refund payments" scope, and a refund above the shop's
 * daily limits waits for a person's approval in PaymentHood's console, while WHMCS records nothing.
 *
 * @param string $transactionId The WHMCS transaction's id: the payment's id, or the number PaymentHood's earlier API gave
 *                              a payment made before 1.5.0.
 * @param mixed $refundAmount What WHMCS was asked to refund.
 * @param string $currency The invoice's currency.
 * @param string $currentAppId The app of the mode in use, for an invoice that records none.
 */
function paymenthood_refundPayment(int $invoiceId, string $transactionId, $refundAmount, string $currency, string $currentAppId): array
{
    try {
        $recordedAppId = PaymentHoodInvoice::customField($invoiceId, 'paymenthood_app_id');
    } catch (\Throwable $e) {
        return paymenthood_refundNotRecorded($invoiceId, 'The invoice\'s PaymentHood app could not be read. No money was moved.');
    }

    $notConnected = function (string $appId) use ($invoiceId): array {
        return paymenthood_refundNotRecorded($invoiceId, 'The invoice was paid in PaymentHood app ' . $appId . ', which this WHMCS '
            . 'holds no current key of (not connected to it, or connected before 1.5.0: connect it again under Addons > PaymentHood '
            . 'Connection). Refund the payment in PaymentHood\'s console. No money was moved.');
    };

    $payment = null;
    if (ctype_digit($transactionId) && $recordedAppId === '') {
        // Recorded before 1.5.0, under the number PaymentHood's earlier API gave its payment, which the merchant API does
        // not know, by an invoice that names no app: its payment is found by the invoice's reference in both apps, and
        // refunded only where exactly one has it, as the mode in use may not be the one it was paid in.
        $matches = [];
        $asked = 0;
        foreach (PaymentHoodMerchantApi::connection()['apps'] as $app) {
            if ($app['appId'] === '' || !PaymentHoodMerchantApi::isKey($app['key'])) {
                continue;
            }

            $asked++;
            $found = PaymentHoodMerchantApi::findPayment($app['appId'], $app['key'], (string) $invoiceId);
            if (!$found['known']) {
                return paymenthood_refundNotRecorded($invoiceId, 'PaymentHood could not be asked for the payment ('
                    . PaymentHoodMerchantApi::describe($found['reply']) . '). No money was moved.');
            }

            if ($found['payment'] !== null) {
                $matches[] = ['appId' => $app['appId'], 'key' => $app['key'], 'payment' => $found['payment']];
            }
        }

        if ($asked === 0) {
            return $notConnected($currentAppId);
        }

        if (count($matches) > 1) {
            return paymenthood_refundNotRecorded($invoiceId, 'Invoice #' . $invoiceId . ' has a payment in both the live and the '
                . 'sandbox app of PaymentHood, and names neither: refund the one it was paid by in PaymentHood\'s console. No money was moved.');
        }

        $appId = $matches[0]['appId'] ?? $currentAppId;
        $key = $matches[0]['key'] ?? '';
        $payment = $matches[0]['payment'] ?? null;
        $read = ['status' => 404, 'json' => null, 'error' => ''];
    } else {
        $appId = $recordedAppId !== '' ? $recordedAppId : $currentAppId;
        $key = PaymentHoodMerchantApi::appKey($appId);
        if (!PaymentHoodMerchantApi::isKey($key)) {
            return $notConnected($appId);
        }

        // The transaction names its payment; one recorded under a number is the invoice's, found by its reference.
        $read = PaymentHoodMerchantApi::call('GET', $appId, $key, ['payments', $transactionId]);
        if ($read['status'] === 200 && is_array($read['json']) && ($read['json']['paymentId'] ?? null) === $transactionId) {
            $payment = $read['json'];
        } elseif ($read['status'] === 404 && ctype_digit($transactionId)) {
            $found = PaymentHoodMerchantApi::findPayment($appId, $key, (string) $invoiceId);
            $payment = $found['payment'];
            $read = $found['reply'];
        }
    }

    if ($payment === null || !is_string($payment['paymentId'] ?? null)) {
        return paymenthood_refundNotRecorded($invoiceId, $read['status'] === 200 || $read['status'] === 404
            ? 'Payment ' . $transactionId . ' was not found in PaymentHood. No money was moved.'
            : 'PaymentHood could not be asked for the payment (' . PaymentHoodMerchantApi::describe($read) . '). No money was moved.');
    }

    // Only the invoice's own payment is refunded from it: a transaction id typed by hand may name another invoice's.
    if (($payment['referenceId'] ?? null) !== (string) $invoiceId) {
        return paymenthood_refundNotRecorded($invoiceId, 'Payment ' . $transactionId . ' is not invoice #' . $invoiceId
            . '\'s in PaymentHood. No money was moved.');
    }

    // A payment taken in another currency than the invoice's, or in one not known, is not refunded from it.
    $paymentCurrency = strtoupper(trim((string) ($payment['capturedAmount']['currency'] ?? $payment['amount']['currency'] ?? '')));
    $invoiceCurrency = strtoupper(trim($currency));
    if ($paymentCurrency === '' || $invoiceCurrency === '' || $paymentCurrency !== $invoiceCurrency) {
        return paymenthood_refundNotRecorded($invoiceId, 'The payment was taken in ' . ($paymentCurrency !== '' ? $paymentCurrency : 'a currency PaymentHood did not tell')
            . ', the invoice is in ' . ($invoiceCurrency !== '' ? $invoiceCurrency : 'a currency WHMCS did not tell')
            . ': refund the payment in PaymentHood\'s console. No money was moved.');
    }

    // PaymentHood refunds a payment whole. WHMCS lets the admin ask for a part, which would refund all of it, so the amount
    // WHMCS records is the captured amount to the currency's last decimal (10.000 KWD is no refund of 10.004), and is sent
    // with the refund for PaymentHood to refuse where the payment's whole is another.
    $whole = PaymentHoodMerchantApi::normalizeMoney($payment['capturedAmount']['value'] ?? $payment['amount']['value'] ?? null);
    if ($whole === null) {
        return paymenthood_refundNotRecorded($invoiceId, 'PaymentHood did not tell the payment\'s captured amount: refund it in '
            . 'PaymentHood\'s console. No money was moved.');
    }

    if (!PaymentHoodMerchantApi::isSameAmount($refundAmount, $whole, $paymentCurrency)) {
        return paymenthood_refundNotRecorded($invoiceId, 'PaymentHood refunds a payment whole: '
            . PaymentHoodMerchantApi::money($whole, $paymentCurrency) . ' ' . $paymentCurrency
            . '. Refund that amount, or record a part as a refund made outside WHMCS. No money was moved.');
    }

    $paymentId = $payment['paymentId'];
    $tries = PaymentHoodMerchantApi::refunds($appId, $key, $paymentId);
    if ($tries === null) {
        return paymenthood_refundNotRecorded($invoiceId, 'PaymentHood could not be asked for the payment\'s refunds. No money was '
            . 'moved: refund again.');
    }

    $referenceId = PaymentHoodInvoice::refundReference($invoiceId, $transactionId, $tries);
    $reply = PaymentHoodMerchantApi::call('POST', $appId, $key, ['payments', $paymentId, 'refunds'], [], [
        'referenceId' => $referenceId,
        'amount' => ['value' => PaymentHoodMerchantApi::money($refundAmount, $paymentCurrency), 'currency' => $paymentCurrency],
        'reason' => 'WHMCS refund of invoice #' . $invoiceId,
    ]);

    $refund = is_array($reply['json']) ? $reply['json'] : [];
    $refundId = isset($refund['refundId']) && is_string($refund['refundId']) ? $refund['refundId'] : '';
    $refundStatus = isset($refund['status']) && is_string($refund['status']) ? $refund['status'] : '';
    $problem = PaymentHoodMerchantApi::problem($reply);
    PaymentHoodHandler::safeLogModuleCall('gateway_refund_execute', [
        'invoiceId' => $invoiceId,
        'paymentId' => $paymentId,
        'referenceId' => $referenceId,
    ], [
        'httpCode' => $reply['status'],
        'refundId' => $refundId !== '' ? $refundId : null,
        'refundStatus' => $refundStatus !== '' ? $refundStatus : null,
        'code' => $problem['code'] !== '' ? $problem['code'] : null,
        'detail' => $problem['detail'] !== '' ? $problem['detail'] : null,
    ]);

    // 201 a new refund, 202 one that waits for a person, 200 the refund this reference named before, as it is now.
    $isAnswered = $reply['status'] >= 200 && $reply['status'] < 300;
    if ($isAnswered && $refundId !== '' && in_array($refundStatus, PaymentHoodMerchantApi::REFUND_STATUSES, true)) {
        return paymenthood_refundOutcome($invoiceId, $refund, $referenceId, $refundAmount, $currency, false);
    }

    if ($reply['status'] === 202 && $refundStatus === 'awaitingApproval') {
        return paymenthood_refundOutcome($invoiceId, $refund, $referenceId, $refundAmount, $currency, false);
    }

    // No answer, a server's error, or an answer that names no refund in a status this module knows: the try is read back
    // by its reference before it is taken as lost. PaymentHood may have made it; or its provider refused it, which can come
    // back as a 500, even one that names the provider's capability, with the refund recorded failed.
    if ($reply['status'] === 0 || $reply['status'] >= 500 || $isAnswered) {
        $lost = !$isAnswered ? PaymentHoodMerchantApi::describe($reply)
            : 'HTTP ' . $reply['status'] . ($refundId !== '' ? ' naming no status this module knows' : ' without its refund');
        $tries = PaymentHoodMerchantApi::refunds($appId, $key, $paymentId);
        $try = $tries !== null ? PaymentHoodMerchantApi::refundOfReference($tries, $referenceId) : null;
        if ($try !== null) {
            return paymenthood_refundOutcome($invoiceId, $try, $referenceId, $refundAmount, $currency, true);
        }

        PaymentHoodInvoice::appendNote($invoiceId, PaymentHoodInvoice::unansweredRefundNote($referenceId));

        // None found is no proof none is made: a proxy may answer while PaymentHood still works on the try, and makes it after.
        if ($tries !== null) {
            return paymenthood_refundNotRecorded($invoiceId, 'PaymentHood shows no refund of this try yet (' . $lost . '), so '
                . 'it may still be made. Check the payment in PaymentHood\'s console before refunding it any other way. Refund again '
                . 'here is safe: the retry names the same refund, so PaymentHood answers it rather than make another, and WHMCS '
                . 'records it.');
        }

        return paymenthood_refundNotRecorded($invoiceId, 'The refund\'s answer was lost (' . $lost . '), and PaymentHood could '
            . 'not be asked for it since, so it may have been made. Refund again: the retry names the same refund, so PaymentHood '
            . 'answers it rather than make another, and WHMCS records it. Without a retry, PaymentHood\'s event books it in this '
            . 'invoice, if it was made.');
    }

    $byCode = [
        'alreadyRefunded' => 'PaymentHood refunded this payment already, or its refund is on its way. No money was moved now.',
        'paymentNotRefundable' => 'PaymentHood refunds a captured payment only, and this one is not. No money was moved.',
        'refundOnItsWay' => 'A refund of this payment made outside this WHMCS is on its way: see the payment in PaymentHood\'s console. No money was moved now.',
        'refundAwaitingApproval' => 'A refund of this payment waits for a person\'s approval on the Shops page of PaymentHood\'s console. No money was moved now.',
        'refundOutcomeUnknown' => 'The outcome of this payment\'s last refund was lost at its provider: a person checks it there and records it in PaymentHood\'s console. No money was moved now.',
    ];

    if (PaymentHoodMerchantApi::isAppInactive($reply)) {
        $message = 'PaymentHood app is inactive. Please review the project in the PaymentHood console. No money was moved.';
    } elseif ($reply['status'] === 403) {
        $message = 'This shop\'s key may not refund. Turn on "Refund payments" for the shop on the Shops page of PaymentHood\'s console, '
            . 'then refund again. No money was moved.';
    } elseif ($reply['status'] === 409 && isset($byCode[$problem['code']])) {
        $message = $byCode[$problem['code']];
    } elseif ($problem['code'] === 'providerCapability') {
        $message = 'This payment\'s provider can\'t refund through PaymentHood. Refund it in the provider\'s dashboard, then use '
            . 'Mark as refund on the payment in PaymentHood\'s console: the invoice is then marked Refunded. No money was moved.';
    } else {
        $message = 'PaymentHood refused the refund (' . PaymentHoodMerchantApi::describe($reply) . '). No money was moved.';
    }

    return paymenthood_refundNotRecorded($invoiceId, $message);
}

/**
 * A try's refund, as PaymentHood answered it or read it back. One made, or answered on its way, is WHMCS's to record (a
 * pending one at once, as WHMCS books a refund), unless its event booked it in the invoice meanwhile. One read back on its
 * way may have stopped before PaymentHood sent it, which only a retry of its reference goes on from: it is not recorded.
 *
 * @param array $refund A refund, as the merchant API answers it.
 * @param bool $isReadBack Read back after an answer that was lost, or named no status this module knows.
 */
function paymenthood_refundOutcome(int $invoiceId, array $refund, string $referenceId, $refundAmount, string $currency,
    bool $isReadBack): array
{
    $refundId = isset($refund['refundId']) && is_string($refund['refundId']) ? $refund['refundId'] : '';
    $status = isset($refund['status']) && is_string($refund['status']) ? $refund['status'] : '';

    if ($refundId !== '' && ($status === 'succeeded' || ($status === 'pending' && !$isReadBack))) {
        $claim = PaymentHoodInvoice::claimRefund($invoiceId, $refundId, $status, PaymentHoodMerchantApi::money($refundAmount, $currency), $currency);
        if ($claim === 'booked') {
            return paymenthood_refundNotRecorded($invoiceId, 'PaymentHood made the refund (' . $refundId . '), and it is already '
                . 'booked in this invoice: its event booked it. Nothing more was recorded.');
        }

        if ($claim === 'taken') {
            return paymenthood_refundNotRecorded($invoiceId, 'PaymentHood made the refund (' . $refundId . '), and another request '
                . 'is booking it in this invoice now: refresh the invoice. Nothing more was recorded; if the refund does not show '
                . 'among the invoice\'s transactions in two minutes, refund again, which books it.');
        }

        if ($claim !== 'claimed') {
            return paymenthood_refundNotRecorded($invoiceId, 'PaymentHood made the refund (' . $refundId . ', ' . $status . '), '
                . 'but this WHMCS could not record it now. Refund again: the retry names the same refund, and WHMCS records it.');
        }

        return [
            'status' => 'success',
            'transid' => $refundId,
            'rawdata' => $refund,
        ];
    }

    if ($status === 'pending') {
        return paymenthood_refundNotRecorded($invoiceId, 'The refund\'s answer was lost, and the refund is on its way in '
            . 'PaymentHood, where it may have stopped before it was sent. Refund again: the retry names the same refund, so '
            . 'PaymentHood answers it, or sends it on where it stopped, and WHMCS records it. Nothing was recorded in WHMCS now.');
    }

    // A refund above the shop's daily limits waits for a person. WHMCS records nothing of it: its event books it once made.
    if ($status === 'awaitingApproval') {
        PaymentHoodInvoice::appendNote($invoiceId, PaymentHoodInvoice::awaitingRefundNote($referenceId));
        return paymenthood_refundNotRecorded($invoiceId, 'The refund is above this shop\'s daily refund limits in PaymentHood, '
            . 'so it waits for a person\'s approval on the Shops page of PaymentHood\'s console. Nothing was recorded in WHMCS: '
            . 'once the refund is approved and made, PaymentHood\'s event marks the invoice Refunded and adds the refund to its '
            . 'transactions.');
    }

    if ($status === 'unknown') {
        return paymenthood_refundNotRecorded($invoiceId, 'The refund\'s outcome was lost at its provider: a person checks it '
            . 'there and records it in PaymentHood\'s console. Nothing was recorded in WHMCS: once it is recorded as made, '
            . 'PaymentHood\'s event books it in this invoice.');
    }

    $reason = isset($refund['failureReason']) && is_string($refund['failureReason']) ? ': ' . $refund['failureReason'] : '';
    return paymenthood_refundNotRecorded($invoiceId, 'The refund in PaymentHood ended ' . ($status !== '' ? $status : 'without a status')
        . $reason . '. Nothing was recorded in WHMCS.');
}

/**
 * A refund that WHMCS does not record: told to the admin in a dialog on the next admin page (WHMCS itself says only
 * that the refund failed), and in the gateway log.
 */
function paymenthood_refundNotRecorded(int $invoiceId, string $message): array
{
    PaymentHoodHandler::flagRefundNotice($invoiceId, $message);

    return [
        'status' => 'error',
        'rawdata' => $message,
    ];
}
