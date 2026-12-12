<?php
/**
 * AJAX endpoint of the checkout's ways to pay, read from the app's gateways on PaymentHood's merchant API
 *
 * GET  -> returns { success: true, profiles: [...] } (PaymentHoodMerchantApi::checkoutRows())
 *      -> GET with ?proxy=1&u=... proxies icon image
 * POST -> supports:
 *   - { logError: true, ... } (client-side error logging)
 *   - { profileId: 123 } (store selection in session)
 */

ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
error_reporting(0);

// Handle icon proxy mode (GET with ?proxy=1&u=...)
if ($_SERVER['REQUEST_METHOD'] === 'GET' && !empty($_GET['proxy'])) {
    // Ensure absolutely no output before headers
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    // icon-proxy-guard.php ships in this same directory and both proxy entry
    // points require it. A missing file here is almost always a partial upload,
    // and without this check it surfaces as a bare fatal with no explanation.
    $guardPath = __DIR__ . '/icon-proxy-guard.php';
    if (!is_file($guardPath)) {
        error_log('PaymentHood icon proxy: missing ' . $guardPath
            . ' - re-upload modules/gateways/paymenthood/ in full.');
        http_response_code(500);
        header('Content-Type: text/plain');
        echo 'Icon proxy misconfigured';
        exit;
    }
    require_once $guardPath;

    // Validates scheme/host/port/credentials and rebuilds the URL from the
    // parts that were actually checked. See icon-proxy-guard.php.
    $requestedUrl = isset($_GET['u']) ? (string) $_GET['u'] : '';
    $target = paymenthood_iconProxyValidateUrl($requestedUrl);
    if ($target === false) {
        // Logged server-side only. Echoing the rejected host back to the caller
        // would leak it, but with no record at all a blocked icon is impossible
        // to diagnose.
        error_log('PaymentHood icon proxy blocked url=' . $requestedUrl);
        http_response_code(403);
        header('Content-Type: text/plain');
        echo 'Host not allowed';
        exit;
    }

    // Follows redirects manually, re-running the allowlist on every hop.
    $result = paymenthood_iconProxyFetch($target['url']);

    if (!$result['ok']) {
        error_log(sprintf(
            'PaymentHood icon proxy upstream failure: host=%s, HTTP=%d, error=%s',
            $target['host'],
            $result['status'],
            $result['error'] !== '' ? $result['error'] : 'none'
        ));

        http_response_code(502);
        header('Content-Type: text/plain');
        echo 'Upstream failed';
        exit;
    }

    $finalPath = parse_url($result['url'], PHP_URL_PATH);
    $contentType = paymenthood_iconProxyResolveContentType(
        $result['type'],
        $finalPath === null ? '' : $finalPath
    );

    if ($contentType === false) {
        error_log(sprintf(
            'PaymentHood icon proxy rejected content type: host=%s, type=%s',
            $target['host'],
            $result['type']
        ));

        http_response_code(502);
        header('Content-Type: text/plain');
        echo 'Unsupported content type';
        exit;
    }

    // Clear any output buffers before sending image
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    paymenthood_iconProxySendHeaders($contentType, strlen($result['body']));
    echo $result['body'];
    exit;
}

// Ensure we can still emit JSON even if something echoes before headers.
if (!ob_get_level()) {
    ob_start();
}

/**
 * Emit a JSON response and end.
 */
$paymenthoodRespond = function (int $statusCode, array $payload): void {
    // A list that failed to load leaves the customer nothing to pay with. Before WHMCS has loaded, error_log has it.
    if ($statusCode >= 400 && ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' && class_exists('PaymentHoodHandler', false)) {
        PaymentHoodHandler::reportCheckoutFailure(0, (string) json_encode($payload));
    }

    // Many servers replace/strip 4xx/5xx bodies. Always return 200 and carry the real status in JSON.
    $payload['httpStatus'] = $statusCode;

    if (!headers_sent()) {
        header('Content-Type: application/json');
        http_response_code(200);
    }
    // Clear any buffered HTML/output before returning JSON.
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    echo json_encode($payload);
    exit;
};

set_exception_handler(function (\Throwable $e) use ($paymenthoodRespond): void {
    // Can't rely on WHMCS logger here; init.php might not have loaded.
    error_log('PaymentHood get-payment-profiles exception: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    $paymenthoodRespond(500, [
        'success' => false,
        'error' => 'Internal error',
        'detail' => $e->getMessage(),
        'file' => basename($e->getFile()),
        'line' => $e->getLine(),
    ]);
});

set_error_handler(function (int $severity, string $message, string $file, int $line) use ($paymenthoodRespond): bool {
    // Convert warnings/notices into exceptions so we can surface them.
    if (!(error_reporting() & $severity)) {
        return false;
    }

    $paymenthoodRespond(500, [
        'success' => false,
        'error' => 'PHP error',
        'detail' => $message,
        'file' => basename($file),
        'line' => $line,
    ]);
    return true;
});

register_shutdown_function(function () use ($paymenthoodRespond): void {
    $err = error_get_last();
    if (!$err) {
        return;
    }

    $fatalTypes = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR];
    if (!in_array($err['type'] ?? 0, $fatalTypes, true)) {
        return;
    }

    error_log('PaymentHood get-payment-profiles fatal: ' . ($err['message'] ?? '') . ' in ' . ($err['file'] ?? '') . ':' . ($err['line'] ?? ''));

    $paymenthoodRespond(500, [
        'success' => false,
        'error' => 'Fatal error',
        'detail' => $err['message'] ?? 'Unknown fatal error',
        'file' => isset($err['file']) ? basename((string) $err['file']) : null,
        'line' => $err['line'] ?? null,
    ]);
});

try {
    require_once __DIR__ . '/../../../init.php';
    require_once __DIR__ . '/../../addons/paymenthood/paymenthoodhandler.php';
} catch (\Throwable $e) {
    $paymenthoodRespond(500, [
        'success' => false,
        'error' => 'Bootstrap failed',
        'detail' => $e->getMessage(),
        'file' => basename($e->getFile()),
        'line' => $e->getLine(),
    ]);
}

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $inputRaw = file_get_contents('php://input');
        $input = json_decode($inputRaw, true);
        if (!is_array($input)) {
            $input = [];
        }

        if (!empty($input['logError'])) {
            PaymentHoodHandler::safeLogModuleCall(
                'get_payment_profiles_client_error',
                [
                    'errorType' => $input['errorType'] ?? 'fetch_error',
                    'errorMessage' => $input['errorMessage'] ?? 'Unknown error',
                    'httpStatus' => $input['httpStatus'] ?? null,
                ],
                [
                    'responseText' => $input['responseText'] ?? null,
                    'stack' => $input['stack'] ?? null,
                    'url' => $_SERVER['HTTP_REFERER'] ?? null,
                    'rawInputLength' => is_string($inputRaw) ? strlen($inputRaw) : null,
                ]
            );

            $paymenthoodRespond(200, ['success' => true]);
        }

        if (!empty($input['logClient'])) {
            $paymenthoodRespond(200, ['success' => true]);
        }

        $profileId = $input['profileId'] ?? null;
        if ($profileId !== null && $profileId !== '') {
            $_SESSION['paymenthood_profile_id'] = $profileId;
            $paymenthoodRespond(200, ['success' => true]);
        }

        $paymenthoodRespond(400, [
            'success' => false,
            'error' => 'Missing profileId'
        ]);
    } catch (\Throwable $e) {
        // Its class and message: a trace holds the arguments of every call, a key among them.
        PaymentHoodHandler::safeLogModuleCall('get_payment_profiles_post_error', [], [
            'class' => get_class($e),
            'error' => $e->getMessage(),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
        ]);

        $paymenthoodRespond(500, [
            'success' => false,
            'error' => 'POST failed',
            'detail' => $e->getMessage(),
        ]);
    }
}

// GET: the checkout's ways to pay
try {
    $credentials = PaymentHoodHandler::getGatewayCredentials();
    $appId = $credentials['appId'] ?? null;
    $token = $credentials['token'] ?? null;

    // A store not connected, or connected before 1.5.0 (a token PaymentHood no longer takes), calls nothing.
    if (empty($appId) || !PaymentHoodMerchantApi::isKey($token)) {
        $paymenthoodRespond(400, [
            'success' => false,
            'error' => 'PaymentHood not configured'
        ]);
    }

    // The app's gateways in the currency the customer pays in, read with the shop's key: GET .../gateways?currency=.
    $ways = PaymentHoodMerchantApi::checkoutWays((string) $appId, (string) $token, PaymentHoodHandler::sessionCurrencyCode());
    $reply = $ways['reply'];

    if ($reply['status'] === 0) {
        $paymenthoodRespond(502, [
            'success' => false,
            'error' => 'Upstream call failed',
            'detail' => $reply['error'],
        ]);
    }

    // An inactive app's refusal marked it so (PaymentHoodMerchantApi::call()).
    if (PaymentHoodMerchantApi::isAppInactive($reply)) {
        $paymenthoodRespond(503, [
            'success' => false,
            'appInactive' => true,
            'error' => PaymentHoodHandler::getCustomerAppInactiveMessage(),
        ]);
    }

    if ($reply['status'] < 200 || $reply['status'] >= 300) {
        $paymenthoodRespond($reply['status'], [
            'success' => false,
            'error' => 'PaymentHood API returned error',
            'httpCode' => $reply['status'],
            'details' => PaymentHoodMerchantApi::describe($reply),
        ]);
    }

    if ($ways['rows'] === null) {
        PaymentHoodHandler::safeLogModuleCall('get_payment_profiles_invalid_json', [], [
            'error' => 'The answer is no list of gateways.',
            'httpCode' => $reply['status'],
        ]);
        $paymenthoodRespond(502, [
            'success' => false,
            'error' => 'Invalid JSON from PaymentHood API'
        ]);
    }

    $paymenthoodRespond(200, [
        'success' => true,
        'profiles' => $ways['rows'],
    ]);
} catch (\Throwable $e) {
    PaymentHoodHandler::safeLogModuleCall('get_payment_profiles_ajax_error', [], [
        'class' => get_class($e),
        'error' => $e->getMessage(),
        'file' => $e->getFile(),
        'line' => $e->getLine(),
    ]);

    $paymenthoodRespond(500, [
        'success' => false,
        'error' => 'Internal error',
        'detail' => $e->getMessage(),
    ]);
}

