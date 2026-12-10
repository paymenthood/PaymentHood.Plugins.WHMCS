<?php
use WHMCS\Database\Capsule;

if (!defined("WHMCS")) {
    die("This file cannot be accessed directly");
}

require_once __DIR__ . '/paymenthoodcurrency.php';

/**
 * PaymentHood's merchant API version 2 (https://www.paymenthood.com/developer/v2/), which a store calls with its shop's
 * key ("ph_live_..." or "ph_sandbox_...").
 *
 * Pure where it can be, so the plain-PHP checks in tests/ reach it without WHMCS; every call goes through one transport,
 * which those checks replace.
 */
final class PaymentHoodV2
{
    const KEY_PREFIX = 'ph_';

    /** Seconds to connect, and for a whole call; a renewal's charge waits for its provider within the call. */
    const CONNECT_TIMEOUT = 10;
    const TIMEOUT = 30;
    const CHARGE_TIMEOUT = 60;

    /**
     * Seconds for a payment's read under its invoice's lock: fewer than the 10 another request waits for that lock
     * (PaymentHoodHandler::acquireInvoiceLock()), so a slow answer does not turn the request beside it away.
     */
    const LOCKED_READ_TIMEOUT = 8;

    /** How far an event's signed time may be from this clock, either way. */
    const EVENT_TOLERANCE_SECONDS = 300;

    /**
     * @var callable|null Replaces the HTTP call in the plain-PHP checks: function (string $method, string $url,
     *                    array $headers, ?string $body, int $timeout): array{status: int, body: string, error: string}
     */
    public static $transport = null;

    /**
     * Whether a stored key is one of version 2's. A connect of a version of this module before 1.5.0 stored a version 1
     * token in its place, which PaymentHood no longer takes: that store is connected again.
     */
    public static function isKey($token): bool
    {
        return is_string($token) && strncmp($token, self::KEY_PREFIX, strlen(self::KEY_PREFIX)) === 0;
    }

    /** The merchant API's origin, where its paths start: PAYMENTHOOD_API_URL, without the /api/v1 an older address ends in. */
    public static function baseUrl(): string
    {
        return self::baseUrlOf(PaymentHoodHandler::paymenthood_getPaymentBaseUrl());
    }

    public static function baseUrlOf(string $apiUrl): string
    {
        return (string) preg_replace('~/api/v1$~i', '', rtrim($apiUrl, '/'));
    }

    // ── Calls ───────────────────────────────────────────────────────────

    /**
     * A call to /v2/apps/{appId}/..., each path segment encoded. A refusal is logged by its problem (never the key), and
     * what it says of the app's activity is noted (noteAppActivity()).
     *
     * @param string[] $path The segments after the app's.
     * @param mixed $body An array or an object to send as JSON (an empty object as new \stdClass()); null sends none.
     * @return array{status: int, json: mixed, error: string} Status 0 when PaymentHood did not answer.
     */
    public static function call(string $method, string $appId, string $key, array $path, array $query = [], $body = null,
        int $timeout = self::TIMEOUT): array
    {
        $route = '/v2/apps/' . rawurlencode($appId);
        foreach ($path as $segment) {
            $route .= '/' . rawurlencode((string) $segment);
        }
        if ($query !== []) {
            $route .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }

        $headers = ['Authorization: Bearer ' . $key, 'Accept: application/json'];
        $json = null;
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            $json = (string) json_encode($body, JSON_UNESCAPED_SLASHES);
        }

        $reply = self::send($method, self::baseUrl() . $route, $headers, $json, $timeout);
        $result = [
            'status' => $reply['status'],
            'json' => $reply['body'] !== '' ? json_decode($reply['body'], true) : null,
            'error' => $reply['error'],
        ];

        if ($result['status'] < 200 || $result['status'] >= 300) {
            $problem = self::problem($result);
            PaymentHoodHandler::safeLogModuleCall('api_v2_refused', ['method' => $method, 'path' => $route], [
                'httpCode' => $result['status'],
                'code' => $problem['code'],
                'detail' => $problem['detail'],
                'traceId' => $problem['traceId'],
                'curlError' => $result['error'] !== '' ? $result['error'] : null,
            ]);
        }

        self::noteAppActivity($appId, $method, $result);
        return $result;
    }

    /**
     * What an answer says of the app's activity, for the admin pages: an app refused as inactive (its project unpaid or
     * closed) is marked so, and a change it accepts again clears the mark. A read does not clear it,
     * as PaymentHood answers the reads of an inactive app. Only the app of the mode in use marks or clears it: the other
     * one's state is not the store's.
     *
     * @param array{status: int, json: mixed} $result
     */
    public static function noteAppActivity(string $appId, string $method, array $result): void
    {
        $isInactive = self::isAppInactive($result);
        $succeeded = $result['status'] >= 200 && $result['status'] < 300;
        if (!$isInactive && (!$succeeded || $method === 'GET')) {
            return;
        }

        $current = PaymentHoodHandler::getGatewayCredentials()['appId'] ?? null;
        if (!is_string($current) || trim($current) !== $appId) {
            return;
        }

        if ($isInactive) {
            PaymentHoodHandler::markAppInactive($appId, self::problem($result)['detail']);
        } elseif (!empty(PaymentHoodHandler::getAppInactiveState()['isInactive'])) {
            PaymentHoodHandler::clearAppInactiveState();
        }
    }

    /** @return array{status: int, body: string, error: string} */
    public static function send(string $method, string $url, array $headers, ?string $body, int $timeout): array
    {
        if (self::$transport !== null) {
            $reply = call_user_func(self::$transport, $method, $url, $headers, $body, $timeout);
            return [
                'status' => (int) ($reply['status'] ?? 0),
                'body' => isset($reply['body']) && is_string($reply['body']) ? $reply['body'] : '',
                'error' => (string) ($reply['error'] ?? ''),
            ];
        }

        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
            CURLOPT_TIMEOUT => $timeout,
        ];
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, $options);
        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        return [
            'status' => $response === false ? 0 : $status,
            'body' => is_string($response) ? $response : '',
            'error' => $error,
        ];
    }

    /**
     * A refusal's problem (RFC 9457): its status, and the code and detail it names ('' where it names none).
     *
     * @return array{status: int, code: string, detail: string, traceId: string}
     */
    public static function problem(array $reply): array
    {
        $json = is_array($reply['json'] ?? null) ? $reply['json'] : [];
        $text = function (string $field) use ($json): string {
            return isset($json[$field]) && is_string($json[$field]) ? $json[$field] : '';
        };

        return [
            'status' => (int) ($reply['status'] ?? 0),
            'code' => $text('code'),
            'detail' => $text('detail'),
            'traceId' => $text('traceId'),
        ];
    }

    /** A refusal in a line, for a log or an administrator; its trace id is what PaymentHood's support finds it by. */
    public static function describe(array $reply): string
    {
        $problem = self::problem($reply);
        if ($problem['status'] === 0) {
            $error = (string) ($reply['error'] ?? '');
            return 'PaymentHood did not answer' . ($error !== '' ? ': ' . $error : '');
        }

        return 'HTTP ' . $problem['status']
            . ($problem['code'] !== '' ? ' ' . $problem['code'] : '')
            . ($problem['detail'] !== '' ? ': ' . $problem['detail'] : '')
            . ($problem['traceId'] !== '' ? ' (trace id ' . $problem['traceId'] . ')' : '');
    }

    /**
     * Whether PaymentHood refused the call because the app is inactive. The code appInactive, or the refusal of the
     * app's activity check, which answers 400 with this detail.
     */
    public static function isAppInactive(array $reply): bool
    {
        $problem = self::problem($reply);
        return $problem['status'] >= 400
            && ($problem['code'] === 'appInactive' || stripos($problem['detail'], 'App is not active') !== false);
    }

    /** Whether PaymentHood refused a payment because no gateway of the app takes its currency. */
    public static function isCurrencyRefusal(array $reply): bool
    {
        $problem = self::problem($reply);
        return ($problem['status'] === 400 || $problem['status'] === 409)
            && ($problem['code'] === 'invalidPaymentProfile'
                || stripos($problem['detail'], 'Can not find any profile for the app for specific currency') !== false);
    }

    // ── Values ──────────────────────────────────────────────────────────

    /**
     * An amount as v2 takes it: a decimal string in its currency's decimals ("1234" of JPY, "12.50" of USD), as
     * PaymentHoodCurrency::format() writes it; a fraction the currency can't hold is sent as it is, for PaymentHood to refuse.
     */
    public static function money($amount, string $currency): string
    {
        return PaymentHoodCurrency::format($amount, $currency);
    }

    /** @param mixed $money A v2 money object; 0 where there is none. */
    public static function moneyValue($money): float
    {
        return is_array($money) && isset($money['value']) && is_numeric($money['value']) ? (float) $money['value'] : 0.0;
    }

    /**
     * The customer's telephone in E.164, which v2 takes alone; null when WHMCS holds none. WHMCS keeps it as
     * "+1.4155550123" or as typed, so dots, spaces, dashes and brackets are dropped first.
     */
    public static function telephone(array $client): ?string
    {
        foreach (['phonenumberformatted', 'telephoneNumber', 'phonenumber'] as $field) {
            $phone = $client[$field] ?? null;
            if (!is_string($phone)) {
                continue;
            }

            $phone = (string) preg_replace('/[\s.()\-]/', '', $phone);
            if (preg_match('/\A\+[1-9][0-9]{1,14}\z/', $phone) === 1) {
                return $phone;
            }
        }

        return null;
    }

    // ── Payments ────────────────────────────────────────────────────────

    /**
     * The invoice's payment: its reference is the invoice's id, unique in the shop, so there is one at most.
     *
     * @return array{reply: array, known: bool, payment: array|null} known is false where PaymentHood did not answer with
     *     the list (a refusal, no answer, an answer of another shape, an entry that is no payment, a payment of another
     *     reference): the invoice's payment is then unknown, never "none". payment is null for none.
     */
    public static function findPayment(string $appId, string $key, string $invoiceId): array
    {
        $reply = self::call('GET', $appId, $key, ['payments'], ['referenceId' => $invoiceId, 'pageSize' => 1]);
        $payments = $reply['json']['payments'] ?? null;
        if ($reply['status'] !== 200 || !is_array($payments) || array_values($payments) !== $payments) {
            return ['reply' => $reply, 'known' => false, 'payment' => null];
        }

        if ($payments === []) {
            return ['reply' => $reply, 'known' => true, 'payment' => null];
        }

        $first = $payments[0];
        if (!is_array($first) || ($first['referenceId'] ?? null) !== $invoiceId) {
            PaymentHoodHandler::safeLogModuleCall('api_v2_unexpected_payment', ['invoiceId' => $invoiceId], [
                '_result' => 'The lookup by the invoice\'s reference answered no payment of that reference; it is not acted on.',
            ]);
            return ['reply' => $reply, 'known' => false, 'payment' => null];
        }

        return ['reply' => $reply, 'known' => true, 'payment' => $first];
    }

    /** Whether a value is an invoice's number as the module writes it: digits, no leading zero, 10 at most. */
    public static function isInvoiceNumber($value): bool
    {
        return is_string($value) && preg_match('/\A[1-9][0-9]{0,9}\z/', $value) === 1;
    }

    /** A v2 payment's statuses; a payment in another one (of a later API) is not acted on. */
    const STATUSES = ['created', 'pending', 'authorized', 'captured', 'failed', 'canceled', 'expired'];

    /**
     * A payment as the plugin acts on it (PaymentHoodInvoice::apply()). state: 'Captured' (paid and ready to fulfil:
     * recorded), 'Refunded' (in full or in part: isRefundedInFull tells which), 'Failed' (failed, canceled or expired), or
     * another word for a payment still on its way, held for review, disputed or on hold. One without its id, or in a
     * status this plugin does not know, is not actionable.
     *
     * A payment's first read may show several steps at once, as a store reads it when told it changed, and may never see
     * the state between: isReversed is a captured payment whose money went back (refunded in full, or a dispute lost).
     *
     * @return array{state: string, stateLabel: string, status: string, actionable: bool, apiVersion: int, isOpen: bool,
     *     isUnusedExpiry: bool, transactionId: string, paymentId: string, fee: float, provider: string|null, amount: mixed,
     *     currency: mixed, capturedAmount: mixed, capturedCurrency: mixed, refundedAmount: mixed, refundedCurrency: mixed,
     *     isReady: bool, review: string|null, dispute: string|null, isRefundedInFull: bool, isReversed: bool, raw: array}
     */
    public static function view(array $payment): array
    {
        $status = isset($payment['status']) && is_string($payment['status']) ? $payment['status'] : '';
        $isReady = ($payment['readyForFulfillment'] ?? false) === true;
        $review = $payment['review']['status'] ?? null;
        $dispute = $payment['dispute']['status'] ?? null;
        $isRefundedInFull = $status === 'captured' && self::isRefundedInFull($payment);

        if ($status === 'captured') {
            if (self::moneyValue($payment['refundedAmount'] ?? null) > 0) {
                $state = 'Refunded';
            } elseif ($isReady) {
                $state = 'Captured';
            } elseif ($review === 'held') {
                $state = 'Held for review';
            } elseif ($dispute === 'open' || $dispute === 'lost') {
                $state = 'Disputed';
            } else {
                $state = 'On hold';
            }
        } elseif ($status === 'failed' || $status === 'canceled' || $status === 'expired') {
            $state = 'Failed';
        } else {
            $state = ucfirst($status);
        }

        $fees = $payment['fees'] ?? null;
        $fee = is_array($fees) ? round(self::moneyValue($fees['appFee'] ?? null) + self::moneyValue($fees['providerFee'] ?? null), 2) : 0.0;
        $paymentId = isset($payment['paymentId']) && is_string($payment['paymentId']) ? $payment['paymentId'] : '';
        $provider = $payment['gateway']['type'] ?? null;

        if ($state === 'Failed') {
            $stateLabel = ucfirst($status);
        } elseif ($state === 'Refunded' && !$isRefundedInFull) {
            $stateLabel = self::refundLabel($payment);
        } else {
            $stateLabel = $state;
        }

        return [
            'state' => $state,
            'stateLabel' => $stateLabel,
            'status' => $status,
            'actionable' => $paymentId !== '' && in_array($status, self::STATUSES, true),
            // Read by no code of this version: a file of the dual-path 1.5.0 that runs beside this one for the moment of
            // a deploy or a rollback takes a view without it as a v1 payment's, and skips the checks of a v2 one.
            'apiVersion' => 2,
            // A payment that takes a new checkout session: one that nobody paid yet.
            'isOpen' => $status === 'created' || $status === 'pending',
            // Nobody paid it in its time: no try of the customer's, so no "payment failed" mail for a renewal.
            'isUnusedExpiry' => $status === 'expired',
            'transactionId' => $paymentId !== '' ? $paymentId : 'N/A',
            'paymentId' => $paymentId,
            'fee' => max(0.0, $fee),
            'provider' => is_string($provider) && $provider !== '' ? $provider : null,
            'amount' => $payment['amount']['value'] ?? null,
            'currency' => $payment['amount']['currency'] ?? null,
            // What was taken, and in what: never the amount asked for in its place (PaymentHoodInvoice::apply()).
            'capturedAmount' => $payment['capturedAmount']['value'] ?? null,
            'capturedCurrency' => $payment['capturedAmount']['currency'] ?? null,
            'refundedAmount' => $payment['refundedAmount']['value'] ?? null,
            'refundedCurrency' => $payment['refundedAmount']['currency'] ?? null,
            // The one flag to fulfil on: captured, and no review hold, refund, dispute or unknown outcome touches it.
            'isReady' => $isReady,
            'review' => is_string($review) ? $review : null,
            'dispute' => is_string($dispute) ? $dispute : null,
            'isRefundedInFull' => $isRefundedInFull,
            'isReversed' => $isRefundedInFull || ($status === 'captured' && $dispute === 'lost'),
            'raw' => $payment,
        ];
    }

    /**
     * Whether a payment's money went back whole: refunded at least what was captured, in the same currency, compared to
     * the last decimal v2 gives (a currency of three decimals among them), with no refund on its way and no operation of
     * an outcome unknown. A refund in part, one still moving, or one of a capture that tells no amount (never taken as the
     * amount asked for) or of nothing captured, is not.
     */
    public static function isRefundedInFull(array $payment): bool
    {
        $comparison = self::compareRefund($payment);
        return $comparison !== null && $comparison >= 0
            && ($payment['pendingOperation'] ?? null) !== 'refund' && ($payment['lastOperationResult'] ?? null) !== 'unknown';
    }

    /**
     * A refund that is not in full, named by its amounts: in part where less than the capture went back; otherwise its
     * outcome unknown or on its way, as v2 says; or to check, where the capture tells no amount, or another currency.
     */
    private static function refundLabel(array $payment): string
    {
        $comparison = self::compareRefund($payment);
        if ($comparison !== null && $comparison < 0) {
            return 'Refunded in part';
        }

        if (($payment['lastOperationResult'] ?? null) === 'unknown') {
            return 'Refund outcome unknown';
        }

        return ($payment['pendingOperation'] ?? null) === 'refund' ? 'Refund on its way' : 'Refund to check';
    }

    /**
     * What a payment refunded against what it captured (compareMoney()): null where it refunded nothing, captured nothing,
     * either tells no amount or currency, or they are of other currencies.
     */
    private static function compareRefund(array $payment): ?int
    {
        $refunded = $payment['refundedAmount'] ?? null;
        $captured = $payment['capturedAmount'] ?? null;
        $currency = function ($money): string {
            return is_array($money) && is_string($money['currency'] ?? null) ? strtoupper(trim($money['currency'])) : '';
        };
        if ($currency($refunded) === '' || $currency($refunded) !== $currency($captured)
            || self::compareMoney($refunded['value'] ?? null, '0') !== 1 || self::compareMoney($captured['value'] ?? null, '0') !== 1) {
            return null;
        }

        return self::compareMoney($refunded['value'] ?? null, $captured['value'] ?? null);
    }

    /**
     * Two amounts as v2 gives them (decimal strings: "12.50", "10.005"), compared to their last decimal, never through a
     * float: -1, 0 or 1; null where either is no such amount.
     */
    public static function compareMoney($a, $b): ?int
    {
        $x = self::decimalParts($a);
        $y = self::decimalParts($b);
        if ($x === null || $y === null) {
            return null;
        }

        if (strlen($x[0]) !== strlen($y[0])) {
            return strlen($x[0]) <=> strlen($y[0]);
        }

        $length = max(strlen($x[1]), strlen($y[1]));
        return strcmp($x[0] . str_pad($x[1], $length, '0'), $y[0] . str_pad($y[1], $length, '0')) <=> 0;
    }

    /**
     * An amount as v2 gives it, written one way: no leading zero, two decimals at least and no trailing zero past them, so
     * "8.0", "8.00" and "8.000" are all "8.00", and "10.005" stays as it is; null where it is no such amount.
     */
    public static function normalizeMoney($value): ?string
    {
        $parts = self::decimalParts($value);
        return $parts !== null ? $parts[0] . '.' . str_pad($parts[1], 2, '0') : null;
    }

    /** A decimal string's whole part without leading zeros, and its decimals without trailing ones; null for no such text. */
    private static function decimalParts($value): ?array
    {
        if (!is_string($value) || preg_match('/\A(\d+)(?:\.(\d+))?\z/', trim($value), $match) !== 1) {
            return null;
        }

        $whole = ltrim($match[1], '0');
        return [$whole !== '' ? $whole : '0', rtrim($match[2] ?? '', '0')];
    }

    // ── Refunds ─────────────────────────────────────────────────────────

    /**
     * A v2 refund's statuses: pending (its provider has not settled it), awaitingApproval (a person approves or rejects it
     * in the console), succeeded, failed (refused, or rolled back by its provider), rejected (by a person), unknown (its
     * provider's answer was lost). A refund in another one (of a later API) is read back before it is acted on.
     */
    const REFUND_STATUSES = ['pending', 'awaitingApproval', 'succeeded', 'failed', 'rejected', 'unknown'];

    /**
     * The payment's refunds (GET .../payments/{paymentId}/refunds); null where PaymentHood did not answer with its list,
     * or answered one holding an entry that is no refund (null, or one without its id): the refunds are then unknown,
     * never none, and none is taken for a refund of no id.
     *
     * @return array[]|null
     */
    public static function refunds(string $appId, string $key, string $paymentId): ?array
    {
        $reply = self::call('GET', $appId, $key, ['payments', $paymentId, 'refunds']);
        if ($reply['status'] !== 200 || !is_array($reply['json']) || array_values($reply['json']) !== $reply['json']) {
            return null;
        }

        foreach ($reply['json'] as $refund) {
            if (!is_array($refund) || !is_string($refund['refundId'] ?? null) || $refund['refundId'] === '') {
                return null;
            }
        }

        return $reply['json'];
    }

    /**
     * The refund of a list that the reference names, null for none. A shop's reference names one refund at most.
     *
     * @param array[] $refunds
     */
    public static function refundOfReference(array $refunds, string $referenceId): ?array
    {
        foreach ($refunds as $refund) {
            if (($refund['referenceId'] ?? null) === $referenceId) {
                return $refund;
            }
        }

        return null;
    }

    /**
     * Whether a value is one of v2's short ids, as a payment's and a refund's are: 16 characters of Crockford's base32, in
     * upper case. Version 1's numbers and a transaction typed by hand are not.
     */
    public static function isShortId($value): bool
    {
        return is_string($value) && preg_match('/\A[0-9A-HJKMNP-TV-Z]{16}\z/', $value) === 1;
    }

    /** A v2 time (ISO 8601) as a Unix time; one that names no offset is UTC, as v2's times are. Null where it is none. */
    public static function utcTime($text): ?int
    {
        if (!is_string($text) || preg_match('/\A\d{4}-\d\d-\d\dT\d\d:\d\d(:\d\d)?/', $text) !== 1) {
            return null;
        }

        try {
            return (new \DateTime($text, new \DateTimeZone('UTC')))->getTimestamp();
        } catch (\Throwable $e) {
            return null;
        }
    }

    // ── Events ──────────────────────────────────────────────────────────

    /** Whether a webhook's body is an event (a CloudEvent): its specversion is a text. */
    public static function isEvent($json): bool
    {
        return is_array($json) && is_string($json['specversion'] ?? null) && $json['specversion'] !== '';
    }

    /**
     * An event, checked and read: its Bearer token, its app (by its source), its signature with that
     * app's secret, and then its payment, read back with that app's key: an event tells that a payment changed, and the
     * payment tells what. The live app's events are always taken; the sandbox app's only while the store is in sandbox
     * mode, so a test payment never settles or cancels an invoice of a live store.
     *
     * @param array $headers The request's headers, as PaymentHoodHandler::collectRequestHeaders() gives them.
     * @return array{status: int, reason: string, appId?: string, invoiceId?: int, payment?: array}
     *     With 'payment' (view()), the state to apply to invoice 'invoiceId'. Without it, the answer: 2xx taken (a test
     *     event, a type this plugin does not act on, a sandbox event in live mode, a payment of no invoice of this WHMCS),
     *     4xx an event that can never be taken, 5xx one that may be later.
     */
    public static function takeEvent(string $rawBody, array $event, array $headers, string $authorization, int $now): array
    {
        $connection = self::connection();
        $eventId = isset($event['id']) && is_string($event['id']) ? $event['id'] : '';

        if ($connection['webhookToken'] === '' || !self::bearerMatches($authorization, $connection['webhookToken'])) {
            return self::refuse(401, 'bearer_mismatch', $eventId);
        }

        $app = self::appOfSource($event['source'] ?? null, $connection['apps']);
        if ($app === null) {
            return self::refuse(404, 'unknown_app', $eventId);
        }

        $age = null;
        $signature = self::verifySignature($rawBody, $headers, $app['signingSecret'], $now, $age);
        if ($signature !== 'valid') {
            return self::refuse(401, 'signature_' . $signature, $eventId, $app['appId'],
                $signature === 'outside_window' ? ['clockSkewSeconds' => abs((int) $age)] : []);
        }

        // An app the store holds no version 2 key of (a connection made before 1.5.0) can't read the payment: the store is
        // connected again.
        if (!self::isKey($app['key'])) {
            return self::refuse(409, 'app_not_v2', $eventId, $app['appId']);
        }

        $type = isset($event['type']) && is_string($event['type']) ? $event['type'] : '';
        if ($type !== 'payment.updated') {
            // A test event shows the subscription works; a type this plugin does not know is skipped, as more will come.
            return self::skip($type === 'test' ? 'test' : 'type_skipped', $eventId, $app['appId'], ['type' => $type]);
        }

        if ($app['isSandbox'] && !PaymentHoodHandler::isSandboxModeEnabled()) {
            return self::skip('sandbox_event_in_live_mode', $eventId, $app['appId']);
        }

        $paymentId = $event['data']['paymentId'] ?? null;
        if (!is_string($paymentId) || $paymentId === '') {
            return self::refuse(400, 'no_payment_id', $eventId, $app['appId']);
        }

        $reply = self::call('GET', $app['appId'], $app['key'], ['payments', $paymentId]);
        if ($reply['status'] === 404) {
            return self::refuse(404, 'payment_not_found', $eventId, $app['appId']);
        }
        if ($reply['status'] !== 200 || !is_array($reply['json'])) {
            return self::refuse(503, 'payment_not_read', $eventId, $app['appId'], ['httpCode' => $reply['status']]);
        }
        if (($reply['json']['paymentId'] ?? null) !== $paymentId) {
            return self::refuse(503, 'payment_mismatch', $eventId, $app['appId'], ['paymentId' => $paymentId]);
        }

        // An invoice is named by its number alone, as on the browser's return. A payment of none this WHMCS has (another
        // store of the shop, or one made outside a store) is answered 200 and skipped: a 4xx is sent again for days, and
        // the merchant is mailed of events not delivered.
        $referenceId = $reply['json']['referenceId'] ?? null;
        $skipped = ['paymentId' => $paymentId, 'referenceId' => $referenceId];
        if (!self::isInvoiceNumber($referenceId)) {
            return self::skip('not_an_invoice', $eventId, $app['appId'], $skipped);
        }
        if (!Capsule::table('tblinvoices')->where('id', (int) $referenceId)->exists()) {
            return self::skip('unknown_invoice', $eventId, $app['appId'], $skipped);
        }

        return [
            'status' => 200,
            'reason' => 'payment',
            'appId' => $app['appId'],
            'invoiceId' => (int) $referenceId,
            'payment' => self::view($reply['json']),
        ];
    }

    /** Whether the Authorization header is "Bearer " and the webhook token, compared in constant time. */
    public static function bearerMatches(string $authorization, string $webhookToken): bool
    {
        return $webhookToken !== '' && strpos($authorization, 'Bearer ') === 0
            && hash_equals($webhookToken, substr($authorization, 7));
    }

    /**
     * The app an event's source names ("/v2/apps/{appId}"), among the store's two; null for none of them.
     *
     * @param mixed $source
     * @param array[] $apps
     */
    public static function appOfSource($source, array $apps): ?array
    {
        if (!is_string($source) || preg_match('~\A/v2/apps/([^/?#]+)\z~', $source, $match) !== 1) {
            return null;
        }

        foreach ($apps as $app) {
            if ($app['appId'] !== '' && hash_equals($app['appId'], $match[1])) {
                return $app;
            }
        }

        return null;
    }

    /**
     * Checks an event's Standard Webhooks signature. Pure (no I/O), so it can be tested outside WHMCS.
     *
     * The signed text is "{webhook-id}.{webhook-timestamp}.{raw body}", HMAC-SHA256 with the secret's key, in base64;
     * webhook-signature holds one or more "v1,{signature}", a space between, and any may match. $rawBody must be the bytes
     * read off the wire: JSON encoded again has other spacing, and its signature never matches. Every entry is compared,
     * matched or not, in constant time.
     *
     * @param int|null $age Seconds the signed time is behind $now (negative when ahead), once it was readable: an
     *                      outside_window refusal is a clock problem, and this tells which clock.
     * @return string 'valid', 'missing', 'malformed', 'outside_window', 'mismatch' or 'unverifiable'
     */
    public static function verifySignature(string $rawBody, array $headers, string $secret, int $now, ?int &$age = null): string
    {
        $age = null;
        $id = self::header($headers, 'webhook-id');
        $timestamp = self::header($headers, 'webhook-timestamp');
        $signature = self::header($headers, 'webhook-signature');
        if ($id === null || $timestamp === null || $signature === null) {
            return 'missing';
        }

        // A v2 connect always stores its shop's secret: an event is never taken unsigned.
        if ($secret === '') {
            return 'unverifiable';
        }

        if (preg_match('/\A[0-9]{1,12}\z/', $timestamp) !== 1) {
            return 'malformed';
        }

        $age = $now - (int) $timestamp;
        if (abs($age) > self::EVENT_TOLERANCE_SECONDS) {
            return 'outside_window';
        }

        $expected = base64_encode(hash_hmac('sha256', $id . '.' . $timestamp . '.' . $rawBody, self::standardKey($secret), true));
        $hasEntry = false;
        $matched = false;
        foreach (preg_split('/\s+/', $signature) ?: [] as $entry) {
            if (strncmp($entry, 'v1,', 3) !== 0) {
                continue;
            }

            $hasEntry = true;
            $equal = hash_equals($expected, substr($entry, 3));
            $matched = $matched || $equal;
        }

        if (!$hasEntry) {
            return 'malformed';
        }

        return $matched ? 'valid' : 'mismatch';
    }

    /**
     * The key a signing secret stands for, as PaymentHood reads it: the bytes of its base64 after "whsec_" (base64url
     * too, as secrets made before the standard were), or the secret's own text where it is neither.
     */
    public static function standardKey(string $secret): string
    {
        $encoded = strncmp($secret, 'whsec_', 6) === 0 ? substr($secret, 6) : $secret;
        $encoded = strtr($encoded, '-_', '+/');
        $encoded .= str_repeat('=', (4 - strlen($encoded) % 4) % 4);
        $key = base64_decode($encoded, true);

        return is_string($key) && $key !== '' ? $key : $secret;
    }

    /** A request header by its name, whatever its case, and with "_" for "-" as $_SERVER has it; null when blank. */
    private static function header(array $headers, string $name): ?string
    {
        foreach ($headers as $key => $value) {
            if (is_string($key) && is_string($value) && strtolower(str_replace('_', '-', $key)) === $name && trim($value) !== '') {
                return trim($value);
            }
        }

        return null;
    }

    /**
     * The key the store holds of an app, '' for an app it is not connected to: a payment is acted on in the app it is
     * of, whichever mode the store is in now.
     */
    public static function appKey(string $appId): string
    {
        foreach (self::connection()['apps'] as $app) {
            if ($appId !== '' && $app['appId'] === $appId) {
                return $app['key'];
            }
        }

        return '';
    }

    /**
     * The webhook token and both apps, read together. A database error is let out (the callback answers 5xx, and
     * PaymentHood tries again), never read as "nothing stored".
     *
     * @return array{webhookToken: string, apps: array<int, array{appId: string, key: string, signingSecret: string, isSandbox: bool}>}
     */
    public static function connection(): array
    {
        $names = ['webhookToken', 'LiveAppId', 'LiveAppToken', 'LiveWebhookSigningSecret', 'SandboxAppId', 'SandboxAppToken',
            'SandboxWebhookSigningSecret'];
        $rows = Capsule::table('tblpaymentgateways')
            ->where('gateway', PaymentHoodHandler::PAYMENTHOOD_GATEWAY)
            ->whereIn('setting', $names)
            ->orderBy('id', 'asc')
            ->get();

        $values = [];
        foreach ($rows as $row) {
            $values[strtolower((string) $row->setting)] = trim((string) $row->value);
        }

        $read = function (string $name) use ($values): string {
            return $values[strtolower($name)] ?? '';
        };

        $apps = [];
        foreach (['Live', 'Sandbox'] as $kind) {
            $apps[] = [
                'appId' => $read($kind . 'AppId'),
                'key' => $read($kind . 'AppToken'),
                'signingSecret' => $read($kind . 'WebhookSigningSecret'),
                'isSandbox' => $kind === 'Sandbox',
            ];
        }

        return ['webhookToken' => $read('webhookToken'), 'apps' => $apps];
    }

    /** An event that is not taken, logged by its reason: never a secret, a header or the body. */
    private static function refuse(int $status, string $reason, string $eventId, string $appId = '', array $details = []): array
    {
        PaymentHoodHandler::safeLogModuleCall('callback_event_v2_refused', [
            'eventId' => $eventId,
            'appId' => $appId !== '' ? $appId : null,
            'remoteAddr' => $_SERVER['REMOTE_ADDR'] ?? 'unknown',
        ], array_merge(['reason' => $reason, 'httpStatus' => $status], $details));

        return ['status' => $status, 'reason' => $reason];
    }

    /** An event taken with nothing to do (answered 200, so it is not sent again), logged by why. */
    private static function skip(string $reason, string $eventId, string $appId, array $details = []): array
    {
        PaymentHoodHandler::safeLogModuleCall('callback_event_v2_skipped', ['eventId' => $eventId, 'appId' => $appId],
            array_merge(['reason' => $reason], $details));

        return ['status' => 200, 'reason' => $reason];
    }
}
