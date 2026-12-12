<?php

if (!defined("WHMCS")) {
    die("This file cannot be accessed directly");
}

/**
 * PaymentHood's callback (modules/gateways/callback/paymenthood.php): its events (POST), and the customer's return from
 * the payment page (GET). Each reads the payment from PaymentHood's API and has PaymentHoodInvoice apply its state to the
 * invoice. The answer is made here and sent by the callback, so the plain-PHP checks in tests/ reach every path.
 *
 * An event is answered 2xx only once it is processed: PaymentHood sends again one answered otherwise, and 4xx is kept for
 * one that can never be taken.
 */
final class PaymentHoodCallback
{
    /**
     * An event (a CloudEvent) of one of the store's two apps.
     *
     * @param array $headers The request's headers, as PaymentHoodHandler::collectRequestHeaders() gives them.
     * @return array{status: int, body: string, headers: string[]}
     */
    public static function post(string $rawBody, array $headers, string $authorization, int $now): array
    {
        try {
            $json = json_decode($rawBody, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                PaymentHoodHandler::safeLogModuleCall('callback_webhook_json_parse_error', [], [
                    'error' => json_last_error_msg(),
                ]);
                return self::answer(400, (string) json_encode(['error' => 'Invalid JSON: ' . json_last_error_msg()]));
            }

            // PaymentHood sends events alone: a body of another shape (a webhook of PaymentHood's earlier API, which is
            // gone) can never be taken.
            if (!PaymentHoodMerchantApi::isEvent($json)) {
                PaymentHoodHandler::safeLogModuleCall('callback_webhook_not_an_event', [], [
                    'error' => 'The body is not an event.',
                ]);
                return self::answer(400, (string) json_encode(['error' => 'Not an event']));
            }

            return self::event($rawBody, $json, $headers, $authorization, $now);
        } catch (\Throwable $e) {
            // Its class and message: a trace holds the arguments of every call, a key among them.
            PaymentHoodHandler::safeLogModuleCall('callback_webhook_post_exception', [], [
                'class' => get_class($e),
                'error' => $e->getMessage(),
            ]);
            return self::answer(500, (string) json_encode(['error' => 'Internal error']));
        }
    }

    /**
     * The customer's return from the payment page: the invoice's payment applied, and the customer sent on to the
     * invoice, whose page says how the payment ended (applyCaptured() says paid only once the invoice is).
     *
     * @param mixed $invoiceId $_GET['invoiceid']
     * @return array{status: int, body: string, headers: string[]}
     */
    public static function browserReturn($invoiceId): array
    {
        if (!is_string($invoiceId) || $invoiceId === '') {
            return self::answer(400, 'Missing invoiceId');
        }

        // An invoice is named by its number alone, as the module writes it. Anything else reaches another path of
        // PaymentHood's: the browser return, which nothing authenticates, could name "100/../referenceId:57" and have invoice
        // 57's payment applied to invoice 100 (paid, failed and so cancelled, or refunded).
        if (!PaymentHoodMerchantApi::isInvoiceNumber($invoiceId)) {
            return self::answer(400, 'Invalid invoice id');
        }

        // A customer is never answered with a 5xx: a proxy in front of the store (Cloudflare) replaces its page with a bare
        // error. A payment not to be read now is shown pending on its invoice; its event settles it later.
        $pending = self::answer(302, '', ['Location: ' . PaymentHoodHandler::getSystemUrl()
            . "viewinvoice.php?id=$invoiceId&" . PaymentHoodInvoice::OUTCOME_PENDING . '=true']);
        $credentials = PaymentHoodHandler::getGatewayCredentials();
        if (!$credentials['appId'] || !PaymentHoodMerchantApi::isKey($credentials['token']) || !$credentials['webhookToken']) {
            return $pending;
        }

        $payment = self::readPayment((string) $credentials['appId'], (string) $credentials['token'], $invoiceId);
        if ($payment === null) {
            return $pending;
        }

        $applied = PaymentHoodInvoice::apply((int) $invoiceId, (string) $credentials['appId'], $payment, PaymentHoodInvoice::SOURCE_RETURN);
        $outcome = $applied['outcome'];
        if ($outcome !== PaymentHoodInvoice::OUTCOME_REFUNDED) {
            // WHMCS's own session data could send the customer back to the cart.
            unset($_SESSION['cart'], $_SESSION['orderdetails']);
        }

        return self::answer(302, '', ['Location: ' . PaymentHoodHandler::getSystemUrl() . "viewinvoice.php?id=$invoiceId&$outcome=true"]);
    }

    /** The request's Authorization header, '' when it has none. */
    public static function authorizationHeader(): string
    {
        // $_SERVER['HTTP_AUTHORIZATION'] is not populated on many Apache setups unless
        // "CGIPassAuth On" or "RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]"
        // is set. Try all known fallback sources before giving up.
        $authHeader = $_SERVER['HTTP_AUTHORIZATION']
            ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']  // set by some Apache rewrite rules
            ?? '';

        if ($authHeader === '' && function_exists('apache_request_headers')) {
            foreach (apache_request_headers() as $name => $value) {
                if (strtolower($name) === 'authorization') {
                    $authHeader = $value;
                    break;
                }
            }
        }

        return (string) $authHeader;
    }

    /**
     * An event: taken (its state applied to its invoice) and answered 2xx only when processed; 4xx for one that can
     * never be taken, 503 for one that may be later (its invoice's lock, WHMCS's answer).
     */
    private static function event(string $rawBody, array $event, array $headers, string $authorization, int $now): array
    {
        $taken = PaymentHoodMerchantApi::takeEvent($rawBody, $event, $headers, $authorization, $now);

        $status = $taken['status'];
        if (isset($taken['payment'])) {
            $applied = PaymentHoodInvoice::apply($taken['invoiceId'], $taken['appId'], $taken['payment'], PaymentHoodInvoice::SOURCE_EVENT);
            $status = $applied['processed'] ? 200 : 503;
        }

        return self::answer($status, (string) json_encode(['status' => $status < 300 ? 'processed' : 'not processed', 'reason' => $taken['reason']]),
            ['Content-Type: application/json']);
    }

    /**
     * The invoice's payment as apply() takes it, found by the invoice's reference. Null where it could not be read: no
     * answer, a refusal, or none found.
     */
    private static function readPayment(string $appId, string $key, string $invoiceId): ?array
    {
        $found = PaymentHoodMerchantApi::findPayment($appId, $key, $invoiceId);
        return $found['payment'] !== null ? PaymentHoodMerchantApi::view($found['payment']) : null;
    }

    /** @return array{status: int, body: string, headers: string[]} */
    private static function answer(int $status, string $body, array $headers = []): array
    {
        return ['status' => $status, 'body' => $body, 'headers' => $headers];
    }
}
