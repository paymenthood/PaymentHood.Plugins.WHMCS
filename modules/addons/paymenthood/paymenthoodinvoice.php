<?php
use WHMCS\Database\Capsule;

if (!defined("WHMCS")) {
    die("This file cannot be accessed directly");
}

/**
 * A PaymentHood payment's state applied to its WHMCS invoice, one way for every path a state comes by: the customer's
 * return from the payment page, an event and the renewal cron. Captured: the captured amount recorded and the invoice's
 * orders accepted once it is paid; Refunded: the invoice refunded; Failed: a new order's invoice and orders cancelled, a
 * renewal's invoice left unpaid. Any other state changes nothing.
 *
 * A payment's first read may show several steps at once, as a store reads a payment when told it changed, and may never
 * see the state between: an unpaid invoice's payment captured, and refunded, disputed or held before WHMCS recorded it, is
 * never recorded (applyUnrecorded()). One whose money went back goes as a failed payment where its invoice may be
 * cancelled, or is a renewal's; any other is the shop's to check, and its admins are told (tellOnce()). The invoice's notes
 * name it plainly, as a client reads them on the invoice and its PDF.
 *
 * All of it runs under the invoice's lock, on the payment as it is then: it is read again by its id inside the lock, and
 * the invoice, its binding to a payment (its custom fields) and its notes are read and written inside it. Every answer of
 * WHMCS is checked: a step that did not go through leaves the payment not processed, and its event is sent again.
 *
 * An invoice is bound to the PaymentHood app it records (paymenthood_app_id), which a payment's start writes (bindApp()):
 * another app's payment changes nothing of it. A refund changes an invoice only where WHMCS recorded the capture of the
 * refunded payment: by its id, or, for a capture recorded before 1.5.0 (under the number PaymentHood's earlier API gave
 * its payment), by the invoice's reference, which every payment acted on here names.
 */
final class PaymentHoodInvoice
{
    /**
     * Where a payment's state comes from, as the module log names it. The client area applies a payment only where its
     * events and the customer's return were missed (needsApplying()).
     */
    const SOURCE_RETURN = 'browser return (GET)';
    const SOURCE_EVENT = 'event (POST)';
    const SOURCE_CRON = 'renewal cron';
    const SOURCE_CLIENT_AREA = 'client area';

    /** The page the customer's return shows: viewinvoice.php's flag. */
    const OUTCOME_PAID = 'paymentsuccess';
    const OUTCOME_REFUNDED = 'paymentcancelled';
    const OUTCOME_FAILED = 'paymentfailed';
    const OUTCOME_PENDING = 'paymentpending';

    /** The invoice's note of its refund in full, and of one in part, each written once. */
    private const REFUND_NOTE = 'Payment refunded via PaymentHood';
    private const PART_REFUND_NOTE = 'Payment refunded in part via PaymentHood';

    /** WHMCS's statuses of an invoice still to be paid, where a payment held for the shop to check is noted and told. */
    private const UNPAID_STATUSES = ['Unpaid', 'Payment Pending', 'Collections'];

    /** What a held payment's note says of the invoice: plain, as a client reads the notes on the invoice and its PDF. */
    private const HELD_OUTCOME = 'It is being checked: this invoice is not marked paid until then.';

    /**
     * How long a refund started from WHMCS is left to WHMCS, which books it from the gateway's answer: the answer comes
     * within this time (a call gives up after 30 seconds), or never. Its event books it after.
     */
    private const REFUND_ANSWER_SECONDS = 600;

    /**
     * How long a claim (claimRefund()) is its request's: longer than one request's reads, its POST and its wait for the
     * invoice's lock together, and WHMCS writes its row right after. An older one is a request's that ended without it.
     */
    private const CLAIM_SECONDS = 120;

    /**
     * Applies a payment's state to its invoice: the payment as it is when the invoice's lock is taken, read again by its id.
     *
     * @param array $payment PaymentHoodMerchantApi::view(), the read of the payment's path; its id names the payment to read
     *                       again.
     * @param string $source One of the SOURCE_ constants.
     * @return array{processed: bool, outcome: string} processed is false where a step did not go through (the invoice's
     *     lock, an answer of WHMCS, the database) and a later try may; outcome is the page the customer's return shows.
     */
    public static function apply(int $invoiceId, string $appId, array $payment, string $source): array
    {
        try {
            return self::applyNow($invoiceId, $appId, $payment, $source);
        } catch (\Throwable $e) {
            PaymentHoodHandler::safeLogModuleCall('callback_payment_apply_error', [
                'invoiceId' => $invoiceId,
                'source' => $source,
            ], [
                'class' => get_class($e),
                'error' => $e->getMessage(),
            ]);

            return self::result(false, self::OUTCOME_PENDING);
        }
    }

    /**
     * A custom field of an invoice (paymenthood_payment_id, paymenthood_app_id), '' where it has none. A database error
     * is let out, never read as "none".
     */
    public static function customField(int $invoiceId, string $fieldName): string
    {
        $fieldId = Capsule::table('tblcustomfields')->where('type', 'invoice')->where('fieldname', $fieldName)->value('id');
        if (!$fieldId) {
            return '';
        }

        $value = Capsule::table('tblcustomfieldsvalues')->where('fieldid', $fieldId)->where('relid', $invoiceId)->value('value');
        return is_string($value) ? trim($value) : '';
    }

    /** The reference a refund started from WHMCS has (paymenthood_refundPayment()): WHMCS books such a refund itself. */
    public static function refundReferencePrefix(int $invoiceId): string
    {
        return 'invoice-' . $invoiceId . '-refund-';
    }

    /**
     * The reference of a refund of the invoice's capture (its WHMCS transaction) started from WHMCS: one per refund, not
     * per try, so a try sent again after an answer lost on its way names the same refund, and PaymentHood answers it, or
     * sends it on where it stopped, rather than make another. The latest this module sent for the capture is sent again
     * until its refund is booked in the invoice's ledger or ended (failed or rejected): PaymentHood answers a used
     * reference with its refund whatever became of it, so an ended one would answer every later try. Then the next. The
     * capture is named by a digest of its transaction, as its id and the invoice's would pass the reference's 40 characters.
     *
     * @param array[] $refunds The payment's refunds (PaymentHoodMerchantApi::refunds()).
     */
    public static function refundReference(int $invoiceId, string $transactionId, array $refunds): string
    {
        $base = self::refundReferencePrefix($invoiceId) . substr(sha1($transactionId), 0, 8) . '-';
        $latest = 0;
        $latestRefund = null;
        foreach ($refunds as $refund) {
            $reference = is_string($refund['referenceId'] ?? null) ? $refund['referenceId'] : '';
            if (strncmp($reference, $base, strlen($base)) !== 0) {
                continue;
            }

            $number = (string) substr($reference, strlen($base));
            if (preg_match('/\A[1-9][0-9]{0,3}\z/', $number) === 1 && (int) $number > $latest) {
                $latest = (int) $number;
                $latestRefund = $refund;
            }
        }

        if ($latestRefund === null) {
            return $base . '1';
        }

        $refundId = is_string($latestRefund['refundId'] ?? null) ? $latestRefund['refundId'] : '';
        $isSpent = in_array($latestRefund['status'] ?? null, ['failed', 'rejected'], true)
            || ($refundId !== '' && self::bookedRefund($invoiceId, $refundId) !== null);

        return $base . ($isSpent ? $latest + 1 : $latest);
    }

    /**
     * The invoice's note of a refund started from WHMCS that waits for a person's approval in PaymentHood's console.
     * WHMCS booked nothing of it: its event books it once it is made.
     */
    public static function awaitingRefundNote(string $referenceId): string
    {
        return 'PaymentHood refund ' . $referenceId . ' waits for a person\'s approval: it is booked here once it is made.';
    }

    /**
     * The invoice's note of a refund started from WHMCS whose answer was lost, and could not be read back since:
     * PaymentHood may have made it while WHMCS booked nothing.
     */
    public static function unansweredRefundNote(string $referenceId): string
    {
        return 'PaymentHood refund ' . $referenceId . ' was not answered: it is booked here if it is made.';
    }

    /**
     * The invoice's note of a refund started from WHMCS that PaymentHood answered made or on its way, which WHMCS books from
     * that answer: its claim (claimRefund()), with the time it was claimed.
     */
    private static function answeredRefundNote(string $refundId, string $status, string $amount, string $currency, int $time): string
    {
        return self::answeredRefundMarker($refundId) . ' ' . $status . ', claimed ' . gmdate('Y-m-d\TH:i:s\Z', $time) . '). Amount: '
            . $amount . ' ' . $currency . '.';
    }

    private static function answeredRefundMarker(string $refundId): string
    {
        return 'Refund processed via PaymentHood (Refund: ' . $refundId . ',';
    }

    /**
     * When the invoice's notes last claimed the refund: 0 for a claim of no time, written before claims had one; null for
     * none.
     */
    private static function claimTime(string $notes, string $refundId): ?int
    {
        $pattern = '/' . preg_quote(self::answeredRefundMarker($refundId), '/')
            . '(?: [A-Za-z]+, claimed (\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ)\))?/i';
        if (preg_match_all($pattern, $notes, $matches) < 1) {
            return null;
        }

        $latest = 0;
        foreach ($matches[1] as $time) {
            $latest = max($latest, $time !== '' ? (int) PaymentHoodMerchantApi::utcTime($time) : 0);
        }

        return $latest;
    }

    /** Whether the notes hold a claim of the refund that is still its request's. */
    private static function isClaimHeld(string $notes, string $refundId, int $now): bool
    {
        $claimed = self::claimTime($notes, $refundId);
        return $claimed !== null && $now - $claimed < self::CLAIM_SECONDS;
    }

    /** The invoice's note of a refund WHMCS booked that failed since at PaymentHood. */
    private static function failedBookingNote(string $refundId): string
    {
        return 'PaymentHood refund ' . $refundId . ' failed after it was booked here: no money went back. Reverse its transaction by hand.';
    }

    /**
     * Claims a refund PaymentHood answered made or on its way for WHMCS's own booking, which follows the gateway's answer:
     * under the invoice's lock, one already in the invoice's ledger (its event booked it meanwhile) is not claimed, and
     * otherwise the invoice notes the answer, which its event leaves to WHMCS while the claim holds. Without the claim, an
     * event that booked the refund between this check and WHMCS's own write would book it a second time. A claim is its
     * request's for CLAIM_SECONDS: a second request of the refund (a double click, two admins) finds it there before the
     * first one's write. One older is a request's that ended without WHMCS's write, and this request takes it over.
     *
     * @return string 'claimed', where the claim is this request's now; 'taken', where another request's claim holds and
     *     the ledger does not hold the refund yet; 'booked', where it does; or 'failed', where the lock, the ledger or the
     *     notes were not to be had (logged). WHMCS is to record the refund only where it is 'claimed'.
     */
    public static function claimRefund(int $invoiceId, string $refundId, string $status, string $amount, string $currency): string
    {
        if (!PaymentHoodHandler::acquireInvoiceLock($invoiceId)) {
            PaymentHoodHandler::safeLogModuleCall('refund_claim_not_written', ['invoiceId' => $invoiceId, 'refundId' => $refundId], [
                '_result' => 'The invoice\'s lock was not to be had: WHMCS records nothing of the refund now.',
            ]);
            return 'failed';
        }

        try {
            if (self::bookedRefund($invoiceId, $refundId) !== null) {
                return 'booked';
            }

            $notes = Capsule::table('tblinvoices')->where('id', $invoiceId)->value('notes');
            $notes = is_string($notes) ? trim($notes) : '';
            $now = time();
            if (self::isClaimHeld($notes, $refundId, $now)) {
                return 'taken';
            }

            // A claim taken over is written again in its place, with this request's time.
            $line = self::answeredRefundNote($refundId, $status, $amount, $currency, $now);
            $count = 0;
            $replaced = preg_replace_callback('/^' . preg_quote(self::answeredRefundMarker($refundId), '/') . '[^\r\n]*/mi',
                function () use ($line): string {
                    return $line;
                }, $notes, 1, $count);
            $notes = is_string($replaced) && $count > 0 ? $replaced : ($notes !== '' ? $notes . "\n" . $line : $line);
            Capsule::table('tblinvoices')->where('id', $invoiceId)->update(['notes' => $notes]);
            return 'claimed';
        } catch (\Throwable $e) {
            PaymentHoodHandler::safeLogModuleCall('refund_claim_not_written', ['invoiceId' => $invoiceId, 'refundId' => $refundId], [
                'class' => get_class($e),
                'error' => $e->getMessage(),
            ]);
            return 'failed';
        } finally {
            PaymentHoodHandler::releaseInvoiceLock($invoiceId);
        }
    }

    /**
     * Binds the invoice to the app a payment of it is opened or charged in, before its customer can pay it: that
     * app's payments act on it from then on, the other app's do not (the mode in use changed since an earlier try). The
     * other app's payment and provider it named are dropped with it, as the admin's links name an app and its payment
     * together. Under the invoice's lock; false where it was not written (logged), and the payment is then not started.
     */
    public static function bindApp(int $invoiceId, string $appId): bool
    {
        if (!PaymentHoodHandler::acquireInvoiceLock($invoiceId)) {
            PaymentHoodHandler::safeLogModuleCall('invoice_binding_not_written', ['invoiceId' => $invoiceId, 'appId' => $appId], [
                '_result' => 'The invoice\'s lock was not to be had: no payment is started now.',
            ]);
            return false;
        }

        try {
            return self::customField($invoiceId, 'paymenthood_app_id') === $appId
                || self::writeFields($invoiceId, ['paymenthood_app_id' => $appId, 'paymenthood_payment_id' => '', 'paymenthood_provider' => '']);
        } catch (\Throwable $e) {
            PaymentHoodHandler::safeLogModuleCall('invoice_binding_not_written', ['invoiceId' => $invoiceId, 'appId' => $appId], [
                'class' => get_class($e),
                'error' => $e->getMessage(),
            ]);
            return false;
        } finally {
            PaymentHoodHandler::releaseInvoiceLock($invoiceId);
        }
    }

    /**
     * Adds a line to the invoice's notes once (where they do not hold $marker yet, the line itself by default), under the
     * invoice's lock, so a note apply() writes meanwhile is never lost. False where it was not written (logged).
     */
    public static function appendNote(int $invoiceId, string $line, string $marker = ''): bool
    {
        if ($invoiceId <= 0 || $line === '') {
            return false;
        }

        if (!PaymentHoodHandler::acquireInvoiceLock($invoiceId)) {
            PaymentHoodHandler::safeLogModuleCall('invoice_note_not_written', ['invoiceId' => $invoiceId], [
                '_result' => 'The invoice\'s lock was not to be had: the note is not written.',
            ]);
            return false;
        }

        try {
            self::writeNote($invoiceId, $line, $marker !== '' ? $marker : $line);
            return true;
        } catch (\Throwable $e) {
            PaymentHoodHandler::safeLogModuleCall('invoice_note_not_written', ['invoiceId' => $invoiceId], [
                'class' => get_class($e),
                'error' => $e->getMessage(),
            ]);
            return false;
        } finally {
            PaymentHoodHandler::releaseInvoiceLock($invoiceId);
        }
    }

    /** A line added below the invoice's notes where they do not hold $marker yet; its caller holds the invoice's lock. */
    private static function writeNote(int $invoiceId, string $line, string $marker): void
    {
        $notes = Capsule::table('tblinvoices')->where('id', $invoiceId)->value('notes');
        $notes = is_string($notes) ? trim($notes) : '';
        if (stripos($notes, $marker) === false) {
            Capsule::table('tblinvoices')->where('id', $invoiceId)->update(['notes' => $notes !== '' ? $notes . "\n" . $line : $line]);
        }
    }

    private static function applyNow(int $invoiceId, string $appId, array $payment, string $source): array
    {
        $paymentId = (string) $payment['paymentId'];
        if ($paymentId === '' || empty($payment['actionable'])) {
            return self::notActedOn($invoiceId, $payment, $source);
        }

        // The providers' names read now, where PaymentHood's list is to be read again, so the payment's read under the
        // lock names its provider with no call: the lock's other waiters give up after 10 seconds.
        PaymentHoodMerchantApi::providerNames();

        // Another request works on the invoice (the event and the customer's return usually come together), or the lock
        // is not to be had now: nothing is done, and a later callback applies the payment.
        if (!PaymentHoodHandler::acquireInvoiceLock($invoiceId)) {
            PaymentHoodHandler::safeLogModuleCall('callback_invoice_lock_not_taken', ['invoiceId' => $invoiceId, 'source' => $source], [
                '_result' => 'The invoice is not changed now; a later callback applies the payment.',
            ]);

            return self::result(false, self::OUTCOME_PENDING);
        }

        try {
            // The payment as it is now. A read taken before the lock (the event's, the customer's return's, the cron's) may
            // be older than the payment: taken before its refund, and applied after waiting for the lock while another
            // request applied that refund, a "ready" read would record a payment refunded since.
            $now = self::readAgain($invoiceId, $appId, $paymentId, $source);
            return $now !== null ? self::applyLocked($invoiceId, $appId, $now, $source) : self::result(false, self::OUTCOME_PENDING);
        } finally {
            PaymentHoodHandler::releaseInvoiceLock($invoiceId);
        }
    }

    /** A payment without its id, or in a status this plugin does not know: it changes nothing, and is processed. */
    private static function notActedOn(int $invoiceId, array $payment, string $source): array
    {
        $paymentId = (string) ($payment['paymentId'] ?? '');
        PaymentHoodHandler::safeLogModuleCall('callback_payment_not_acted_on', [
            'invoiceId' => $invoiceId,
            'source' => $source,
        ], [
            'paymentId' => $paymentId !== '' ? $paymentId : null,
            'status' => $payment['status'] ?? null,
            '_result' => 'A payment without its id, or in a status this plugin does not know, changes nothing.',
        ]);

        return self::result(true, self::OUTCOME_PENDING);
    }

    /**
     * The payment read again by its id, with its app's key, under the invoice's lock, and taken as a first read is
     * (PaymentHoodMerchantApi::takeEvent(), PaymentHoodMerchantApi::findPayment()): the payment of that id, in a status this
     * plugin acts on, of this invoice's reference. Its read is given LOCKED_READ_TIMEOUT. Null where it was not so (logged): no current key
     * of its app, no answer in time, a refusal, an answer that is no payment, another payment's or another invoice's, or a
     * status this plugin does not know. The payment is then not processed, and a later callback applies it.
     */
    private static function readAgain(int $invoiceId, string $appId, string $paymentId, string $source): ?array
    {
        $key = PaymentHoodMerchantApi::appKey($appId);
        $reply = PaymentHoodMerchantApi::isKey($key)
            ? PaymentHoodMerchantApi::call('GET', $appId, $key, ['payments', $paymentId], [], null, PaymentHoodMerchantApi::LOCKED_READ_TIMEOUT)
            : null;
        $json = $reply !== null && $reply['status'] === 200 && is_array($reply['json']) ? $reply['json'] : null;
        $payment = $json !== null ? PaymentHoodMerchantApi::view($json) : null;
        if ($payment !== null && $payment['paymentId'] === $paymentId && $payment['actionable']
            && ($json['referenceId'] ?? null) === (string) $invoiceId) {
            return $payment;
        }

        PaymentHoodHandler::safeLogModuleCall('callback_payment_not_read_again', [
            'invoiceId' => $invoiceId,
            'source' => $source,
        ], [
            'paymentId' => $paymentId,
            'appId' => $appId,
            'httpCode' => $reply['status'] ?? null,
            'answeredPaymentId' => $payment['paymentId'] ?? null,
            'answeredReferenceId' => $json['referenceId'] ?? null,
            'answeredStatus' => $payment['status'] ?? null,
            '_result' => $reply === null
                ? 'The store holds no current key of the payment\'s app: the invoice is not changed.'
                : 'The payment was not read again as it was first read under the invoice\'s lock: the invoice is not changed now, and a later callback applies it.',
        ]);

        return null;
    }

    private static function applyLocked(int $invoiceId, string $appId, array $payment, string $source): array
    {
        $invoice = self::readInvoice($invoiceId);
        if ($invoice === null) {
            return self::result(false, self::OUTCOME_PENDING);
        }

        $paymentId = (string) $payment['paymentId'];
        $state = (string) $payment['state'];
        $recordedAppId = self::customField($invoiceId, 'paymenthood_app_id');
        if ($recordedAppId !== '' && $recordedAppId !== $appId) {
            PaymentHoodHandler::safeLogModuleCall('callback_payment_of_another_app', [
                'invoiceId' => $invoiceId,
                'paymentId' => $paymentId,
                'appId' => $appId,
                '_note' => $state === 'Captured'
                    ? "ATTENTION: a payment of invoice #$invoiceId was captured in PaymentHood app $appId, but the invoice was last sent to pay in app $recordedAppId. It is not recorded: review it in PaymentHood's console, and settle or refund it by hand."
                    : null,
            ], [
                'recordedAppId' => $recordedAppId,
                'paymentState' => $state,
                '_result' => 'The invoice is bound to another PaymentHood app: this payment changes nothing of it.',
            ]);

            return self::result(true, self::OUTCOME_PENDING);
        }

        // A number is a payment recorded before 1.5.0: the invoice's payment is then the one of its reference, whatever its id.
        $recordedPaymentId = self::customField($invoiceId, 'paymenthood_payment_id');
        $isRecordedPayment = $recordedPaymentId === '' || $recordedPaymentId === $paymentId || ctype_digit($recordedPaymentId);
        $isSettled = in_array($invoice['status'], ['Paid', 'Refunded'], true);
        $provider = is_string($payment['provider'] ?? null) ? (string) $payment['provider'] : '';

        PaymentHoodHandler::safeLogModuleCall('callback_payment_state_received', [
            'invoiceId' => $invoiceId,
            'source' => $source,
            '_note' => "PaymentHood's payment of invoice #$invoiceId, read from PaymentHood's API.",
        ], [
            'paymentState' => $state,
            'transactionId' => $paymentId,
            'amount' => $payment['amount'],
            'capturedAmount' => $payment['capturedAmount'],
            'refundedAmount' => $payment['refundedAmount'] ?? null,
            'dispute' => $payment['dispute'] ?? null,
            'review' => $payment['review'] ?? null,
            'provider' => $provider !== '' ? $provider : null,
            'recordedPaymentId' => $recordedPaymentId !== '' ? $recordedPaymentId : null,
        ]);

        // Captured, not to be recorded as it is (refunded, or not ready to fulfil), and its capture not recorded as the client
        // area takes it (isPaymentRecorded(): a capture recorded before 1.5.0 of another amount is another payment's): an
        // invoice's still to be paid (applyUnrecorded()); or the reversal of one this module cancelled for this payment, whose
        // pending orders a later read cancels where its first cancel did not go through. An invoice an admin cancelled by
        // hand is never touched.
        $isUnrecorded = $payment['status'] === 'captured' && $state !== 'Captured' && !self::isPaymentRecorded($invoiceId, $payment);
        if ($isUnrecorded && (in_array($invoice['status'], self::UNPAID_STATUSES, true)
                || ($invoice['status'] === 'Cancelled' && !empty($payment['isReversed']) && self::isCancelledFor($invoice, $paymentId)))) {
            return self::applyUnrecorded($invoiceId, $appId, $payment, $source, $invoice);
        }

        // A refund changes any other invoice only where WHMCS recorded the refunded payment's capture: never one paid otherwise.
        if ($state === 'Refunded' && !self::isCaptureRecorded($invoiceId, $paymentId)) {
            PaymentHoodHandler::safeLogModuleCall('callback_refund_without_capture', [
                'invoiceId' => $invoiceId,
                'paymentId' => $paymentId,
            ], [
                '_result' => 'WHMCS recorded no capture of this payment on the invoice: its refund changes nothing of it.',
            ]);

            return self::result(true, self::OUTCOME_PENDING);
        }

        // The invoice's binding and notes follow its own payment: the one recorded on it, or, while it is not settled,
        // the latest. Another payment's change (a second payment of a paid invoice, another payment's refund) leaves them.
        $processed = true;
        if ($isRecordedPayment || (!$isSettled && $state !== 'Refunded')) {
            if (!self::bind($invoiceId, $appId, $paymentId, $provider)) {
                return self::result(false, self::OUTCOME_PENDING);
            }
            $processed = self::updateNotes($invoiceId, $invoice, $provider, (string) $payment['stateLabel']);
        }

        if ($state === 'Captured') {
            $captured = self::applyCaptured($invoiceId, $appId, $payment, $source, $invoice);
            $reviewed = self::reviewBookedRefunds($invoiceId, $appId, $paymentId);
            return self::result($captured['processed'] && $reviewed && $processed, $captured['outcome']);
        }

        if ($state === 'Refunded') {
            $refunded = self::applyRefunded($invoiceId, $appId, $payment, $source);
            return self::result($refunded['processed'] && $processed, $refunded['outcome']);
        }

        if ($state === 'Failed') {
            $failed = self::applyFailed($invoiceId, $appId, $payment, $source);
            return self::result($failed['processed'] && $processed, $failed['outcome']);
        }

        // On its way, held for review or disputed: nothing changes yet. The gateway log has it from an event alone: the
        // renewal cron and the client area read a payment again and again.
        if ($source === self::SOURCE_EVENT) {
            self::logTransaction($payment['raw'], 'Pending');
        }

        return self::result(self::reviewBookedRefunds($invoiceId, $appId, $paymentId) && $processed, self::OUTCOME_PENDING);
    }

    /**
     * A captured payment that WHMCS did not record, and is not to record as it is, of an invoice still to be paid: its
     * first read shows several steps at once. The invoice is bound to it, and never marked paid by it.
     *
     * One whose money went back (refunded in full, a dispute lost) did not go through: a renewal's unpaid invoice, or a new
     * order's that this module may cancel (isCancellable()), goes as a failed payment's (applyFailed()); so does the
     * redelivery of one this module cancelled for it. Any other is the shop's to check (tellOnce()), and the invoice stays
     * unpaid: one refunded in part, disputed, held for review or on hold; or one whose money went back from an invoice that
     * is not to be cancelled (paid in part, moved to another way to pay, in collections or awaiting another payment).
     */
    private static function applyUnrecorded(int $invoiceId, string $appId, array $payment, string $source, array $invoice): array
    {
        $paymentId = (string) $payment['paymentId'];
        $provider = is_string($payment['provider'] ?? null) ? (string) $payment['provider'] : '';
        if (!self::bind($invoiceId, $appId, $paymentId, $provider)) {
            return self::result(false, self::OUTCOME_PENDING);
        }

        $processed = self::updateNotes($invoiceId, $invoice, $provider, (string) $payment['stateLabel']);
        if (!empty($payment['isReversed']) && ($invoice['status'] === 'Cancelled' || ($invoice['status'] === 'Unpaid'
                    && (self::isRecurringRenewalInvoice($invoiceId) || self::isCancellable($invoiceId))))) {
            $failed = self::applyFailed($invoiceId, $appId, $payment, $source);
            return self::result($failed['processed'] && $processed, $failed['outcome']);
        }

        if ($source === self::SOURCE_EVENT) {
            self::logTransaction($payment['raw'], 'Pending');
        }

        $told = self::tellOnce($invoiceId, $appId, $payment, self::HELD_OUTCOME);
        return self::result($told && self::reviewBookedRefunds($invoiceId, $appId, $paymentId) && $processed, self::OUTCOME_PENDING);
    }

    /**
     * Tells the shop's admins of a payment of the invoice they are to check (PaymentHoodHandler::reportPaymentToCheck()),
     * then notes it on the invoice, once per payment and what it shows: its state, its amounts and its dispute, the note's
     * start (checkMarker()), so a refund that grows, or a dispute that comes, is noted and told again. The note is written
     * only once they were told, so a report that did not go through is sent on a later read. False where either did not
     * go through: the payment is then not processed.
     *
     * @param string $outcome What became of the invoice, for the note's end.
     */
    private static function tellOnce(int $invoiceId, string $appId, array $payment, string $outcome): bool
    {
        // Read again: the notes just changed.
        $invoice = self::readInvoice($invoiceId);
        if ($invoice === null) {
            return false;
        }

        $marker = self::checkMarker($payment);
        $notes = trim(is_string($invoice['notes'] ?? null) ? $invoice['notes'] : '');
        if (stripos($notes, $marker) !== false) {
            return true;
        }

        $paymentId = (string) $payment['paymentId'];
        $line = $marker . self::checkDetails($payment) . ' ' . $outcome;
        if (!PaymentHoodHandler::reportPaymentToCheck($invoiceId, $appId, $paymentId, $line)) {
            return false;
        }

        if (self::whmcs('UpdateInvoice', ['invoiceid' => $invoiceId, 'notes' => $notes !== '' ? $notes . "\n" . $line : $line]) === null) {
            return false;
        }

        PaymentHoodHandler::safeLogModuleCall('callback_payment_to_check', [
            'invoiceId' => $invoiceId,
            'transactionId' => $paymentId,
            '_note' => "ATTENTION: PaymentHood payment $paymentId of invoice #$invoiceId was captured, and is not recorded as it is ({$payment['stateLabel']}): check it in PaymentHood's console, and settle the invoice.",
        ], [
            'paymentState' => $payment['state'],
            'note' => $line,
            '_result' => 'The shop\'s admins told, then the invoice noted: once for what the payment shows now.',
        ]);

        return true;
    }

    /**
     * The start of a note of a payment the shop is to check, what makes it once (tellOnce()): its id, its state, and its
     * facts (factsOf(): its amounts, its dispute, its review hold), ended by a period so no other state's start is part of
     * it. Plain, as a client reads the notes on the invoice and its PDF.
     */
    private static function checkMarker(array $payment): string
    {
        return 'PaymentHood payment ' . $payment['paymentId'] . ', ' . strtolower((string) $payment['stateLabel']) . ': '
            . self::factsOf($payment) . '.';
    }

    /**
     * What a captured payment's notes name, each amount written one way (PaymentHoodMerchantApi::normalizeMoney()): what it
     * took, what went back where anything did, its dispute, and its review hold where its state does not say it already.
     */
    private static function factsOf(array $payment): string
    {
        $facts = 'paid ' . self::moneyText($payment['capturedAmount'] ?? null, $payment['capturedCurrency'] ?? null);
        if (PaymentHoodMerchantApi::compareMoney($payment['refundedAmount'] ?? null, '0') === 1) {
            $facts .= ', refunded ' . self::moneyText($payment['refundedAmount'] ?? null, $payment['refundedCurrency'] ?? null);
        }

        $dispute = $payment['dispute'] ?? null;
        if (is_string($dispute) && $dispute !== '') {
            $facts .= ', dispute ' . $dispute;
        }

        return ($payment['review'] ?? null) === 'held' && ($payment['stateLabel'] ?? '') !== 'Held for review' ? $facts . ', held for review' : $facts;
    }

    /** What else a held payment's note says, where its state does not: an operation on its way, or of an outcome unknown. */
    private static function checkDetails(array $payment): string
    {
        $label = (string) ($payment['stateLabel'] ?? '');
        $details = '';
        $operation = $payment['raw']['pendingOperation'] ?? null;
        if (is_string($operation) && $operation !== '' && $label !== 'Refund on its way') {
            $details .= ' A ' . $operation . ' of it is on its way.';
        }

        if (($payment['raw']['lastOperationResult'] ?? null) === 'unknown' && $label !== 'Refund outcome unknown') {
            $details .= ' The outcome of its last operation is not known yet.';
        }

        return $details;
    }

    /**
     * An amount of a payment in a note, written one way, in its currency's decimals ("10.00 USD", "1234 JPY", "10.005 KWD"),
     * or that PaymentHood did not tell it.
     */
    private static function moneyText($value, $currency): string
    {
        $amount = PaymentHoodMerchantApi::normalizeMoney($value);
        if ($amount === null) {
            return '(an amount PaymentHood did not tell)';
        }

        $code = is_string($currency) ? strtoupper(trim($currency)) : '';
        return $code !== '' ? PaymentHoodMerchantApi::money($amount, $code) . ' ' . $code : $amount;
    }

    /**
     * How a captured payment's money went back, for its notes: refunded in full, its dispute lost, or both; '' for a
     * payment whose money did not (PaymentHoodMerchantApi::view()'s isReversed).
     */
    private static function reversal(array $payment): string
    {
        if (empty($payment['isReversed'])) {
            return '';
        }

        if (empty($payment['isRefundedInFull'])) {
            return 'its dispute was lost';
        }

        return self::isLostToDispute($payment) ? 'it was refunded in full, and its dispute was lost' : 'it was refunded in full';
    }

    /** Whether a payment's money went back by a dispute lost, refunded in full too or not: its admins are told of it. */
    private static function isLostToDispute(array $payment): bool
    {
        return !empty($payment['isReversed']) && ($payment['dispute'] ?? null) === 'lost';
    }

    /** The start of the note of a new order's invoice this module cancelled as the payment did not go through. */
    private static function cancelMarker(string $paymentId): string
    {
        return 'PaymentHood payment ' . $paymentId . ' did not go through';
    }

    /** The start of a renewal's note of its failed payment, what makes its customer's mail once (mailFailedRenewalOnce()). */
    private static function renewalMarker(string $paymentId): string
    {
        return 'PaymentHood renewal payment ' . $paymentId . ' failed';
    }

    /** Whether this module cancelled the invoice as this payment did not go through: its own note of it says so. */
    private static function isCancelledFor(array $invoice, string $paymentId): bool
    {
        $notes = is_string($invoice['notes'] ?? null) ? $invoice['notes'] : '';
        return stripos($notes, self::cancelMarker($paymentId)) !== false;
    }

    /**
     * Whether an invoice may be cancelled as its payment did not go through: a new order's, unpaid, still to be paid
     * through PaymentHood, with no incoming transaction of a positive amount (of any gateway) and no credit applied, and
     * pending orders alone awaiting it, one at least a checkout's (hasCheckoutOrder()). One that is not (standalone, an
     * order of it accepted by hand, moved to another gateway, paid in part, credit applied) is left unpaid for the shop.
     * What WHMCS writes after this read is not seen. A database error is let out.
     */
    private static function isCancellable(int $invoiceId): bool
    {
        $invoice = Capsule::table('tblinvoices')->where('id', $invoiceId)->first();
        return $invoice !== null && $invoice->status === 'Unpaid'
            && strtolower(trim((string) ($invoice->paymentmethod ?? ''))) === PaymentHoodHandler::PAYMENTHOOD_GATEWAY
            && round((float) ($invoice->credit ?? 0), 2) < 0.01
            && !Capsule::table('tblaccounts')->where('invoiceid', $invoiceId)->where('amountin', '>', 0)->exists()
            && self::hasCheckoutOrder($invoiceId);
    }

    /**
     * Whether the invoice awaits pending orders alone, one at least that WHMCS made: a checkout's, an orphan one this
     * module linked to it among them. One order linked to it that is not pending (accepted, active, ended) makes it that
     * order's receivable too. The order this module makes for an invoice paid without one
     * (PaymentHoodHandler::OWN_ORDER_NOTE) is no checkout's: a standalone invoice (a manual invoice, an upgrade's) has one
     * as soon as its customer opens its payment page. A database error is let out.
     */
    private static function hasCheckoutOrder(int $invoiceId): bool
    {
        $ownNote = '/' . preg_quote(PaymentHoodHandler::OWN_ORDER_NOTE . $invoiceId, '/') . '(?!\d)/';
        $hasCheckoutOrder = false;
        foreach (Capsule::table('tblorders')->where('invoiceid', $invoiceId)->get() as $order) {
            if ((string) ($order->status ?? '') !== 'Pending') {
                return false;
            }

            $hasCheckoutOrder = $hasCheckoutOrder || preg_match($ownNote, (string) ($order->notes ?? '')) !== 1;
        }

        return $hasCheckoutOrder;
    }

    /**
     * Whether what the invoice was paid is this payment's capture alone: no credit was applied, and its one incoming
     * transaction is this payment's, by its id, or by a number PaymentHood's earlier API gave it where it is recorded under
     * no id of its own and the number's amount is its captured amount (as isPaymentRecorded() takes it). Any other
     * transaction is another payment's, a number of the earlier API too. Only then does the payment's refund in full refund
     * the invoice. A database error is let out.
     *
     * @param array $payment PaymentHoodMerchantApi::view()
     */
    private static function isPaidByPaymentAlone(int $invoiceId, array $payment): bool
    {
        $credit = Capsule::table('tblinvoices')->where('id', $invoiceId)->value('credit');
        $rows = [];
        foreach (Capsule::table('tblaccounts')->where('invoiceid', $invoiceId)->where('amountin', '>', 0)->get() as $row) {
            $rows[] = $row;
        }

        if (round((float) ($credit ?? 0), 2) >= 0.01 || count($rows) !== 1 || (string) $rows[0]->gateway !== PaymentHoodHandler::PAYMENTHOOD_GATEWAY) {
            return false;
        }

        $transactionId = (string) $rows[0]->transid;
        return $transactionId === (string) $payment['paymentId']
            || (ctype_digit($transactionId) && is_string($payment['capturedCurrency'] ?? null)
                && PaymentHoodMerchantApi::isSameAmount($rows[0]->amountin, $payment['capturedAmount'] ?? null, $payment['capturedCurrency']));
    }

    /**
     * Captured: the captured amount recorded once, in the currency it was captured in, and the invoice's pending orders
     * accepted once the invoice is paid. A payment that tells no captured amount, or no currency of it, is not recorded
     * by the amount asked for: it changes nothing.
     */
    private static function applyCaptured(int $invoiceId, string $appId, array $payment, string $source, array $invoice): array
    {
        $paymentId = (string) $payment['paymentId'];
        $provider = is_string($payment['provider'] ?? null) ? (string) $payment['provider'] : '';
        $captured = $payment['capturedAmount'];
        $currency = $payment['capturedCurrency'] ?? null;
        if (!is_numeric($captured) || !is_string($currency) || trim($currency) === '') {
            PaymentHoodHandler::safeLogModuleCall('callback_captured_amount_unknown', [
                'invoiceId' => $invoiceId,
                'transactionId' => $paymentId,
                '_note' => "ATTENTION: PaymentHood reported invoice #$invoiceId's payment captured, but not the amount or the currency it captured. It is not recorded; review it in PaymentHood's console.",
            ], [
                'capturedAmount' => $captured,
                'capturedCurrency' => $currency,
            ]);

            return self::result(true, self::OUTCOME_PENDING);
        }

        // What was taken is recorded, in the currency it was taken in; the amount asked for is compared with it.
        $amount = $captured;
        $decision = PaymentHoodHandler::evaluateCapturedPayment($invoice, [
            'amount' => $amount,
            'currency' => $currency,
            'capturedAmount' => $payment['amount'],
        ]);

        $processed = true;
        if (PaymentHoodHandler::isTransactionRecorded($paymentId)) {
            // Recorded already: a callback of it again (an event comes at least once, and with each change of it).
            PaymentHoodHandler::safeLogModuleCall('callback_captured_duplicate_skipped', [
                'invoiceId' => $invoiceId,
                'transactionId' => $paymentId,
                'source' => $source,
            ], [
                '_result' => "Transaction #$paymentId is already recorded in WHMCS. Duplicate callback ignored.",
            ]);
        } elseif (self::isRecordedUnderNumber($invoiceId, $amount, $currency)) {
            // Recorded before 1.5.0, under the number PaymentHood's earlier API gave it: read now by its id, it is the same
            // payment.
            PaymentHoodHandler::safeLogModuleCall('callback_captured_recorded_under_number', [
                'invoiceId' => $invoiceId,
                'transactionId' => $paymentId,
                'source' => $source,
            ], [
                '_result' => 'The invoice has a PaymentHood capture of this amount recorded before 1.5.0, under its number: not recorded again.',
            ]);
        } elseif ($decision['reason'] === 'already_paid') {
            PaymentHoodHandler::safeLogModuleCall('callback_captured_invoice_already_paid', [
                'invoiceId' => $invoiceId,
                'transactionId' => $paymentId,
                'source' => $source,
                '_note' => "ATTENTION: Invoice #$invoiceId was already Paid when PaymentHood reported Captured. The customer may have been double-charged. Manual review and refund required via PaymentHood console.",
            ], [
                'amount' => $amount,
                '_result' => 'No automated action taken. Admin must review and issue refund manually if needed.',
            ]);
        } elseif (!$decision['record']) {
            // Charged, but not to be recorded as it is: an admin settles it by hand.
            PaymentHoodHandler::safeLogModuleCall('callback_captured_not_recorded', [
                'invoiceId' => $invoiceId,
                'transactionId' => $paymentId,
                'source' => $source,
                '_note' => "ATTENTION: PaymentHood reported Captured for invoice #$invoiceId but the payment was NOT recorded ({$decision['reason']}). The customer may have been charged. Review the invoice and refund or apply the payment manually via the PaymentHood console.",
            ], [
                'reason' => $decision['reason'],
                'amount' => $amount,
                'currency' => $currency,
                'invoiceStatus' => $invoice['status'],
                'invoiceCurrency' => $invoice['currencycode'] ?? null,
                '_result' => 'No automated action taken.',
            ]);
        } else {
            if ($decision['amountMismatch'] || $decision['capturedMismatch']) {
                PaymentHoodHandler::safeLogModuleCall('callback_captured_amount_mismatch', [
                    'invoiceId' => $invoiceId,
                    'transactionId' => $paymentId,
                    '_note' => "WARNING: the amount PaymentHood captured for invoice #$invoiceId does not match the WHMCS invoice, or the amount asked for. The captured amount is recorded (WHMCS keeps a partial payment or overpayment as such); review the invoice.",
                ], [
                    'requestedAmount' => $payment['amount'],
                    'capturedAmount' => $amount,
                    'invoiceBalance' => $invoice['balance'] ?? null,
                ]);
            }

            // addInvoicePayment() marks the invoice paid, records the transaction and sends WHMCS's own mails, as
            // every gateway does. The gateway log has it once: not from the customer's return.
            if ($source !== self::SOURCE_RETURN) {
                self::logTransaction($payment['raw'], 'Successful');
            }
            PaymentHoodHandler::recordInvoicePayment($invoiceId, $paymentId, $amount, $payment['fee']);
            $processed = self::bind($invoiceId, $appId, $paymentId, $provider);

            PaymentHoodHandler::safeLogModuleCall('callback_payment_recorded', [
                'invoiceId' => $invoiceId,
                'transactionId' => $paymentId,
                'amount' => $amount,
                'source' => $source,
            ], [
                'fee' => $payment['fee'],
                '_result' => 'Payment recorded in WHMCS.',
            ]);
        }

        $processed = self::describeTransaction($paymentId, $provider) && $processed;

        // The invoice's orders are accepted only once it is paid: not when the record failed, or left a balance. Its
        // customer's return says paid only then too.
        $invoice = self::readInvoice($invoiceId);
        if ($invoice === null) {
            return self::result(false, self::OUTCOME_PENDING);
        }

        if ($invoice['status'] !== 'Paid') {
            return self::result($processed, self::OUTCOME_PENDING);
        }

        return self::result(self::changePendingOrders($invoiceId, 'AcceptOrder') && $processed, self::OUTCOME_PAID);
    }

    /**
     * Refunded: the invoice marked Refunded where the payment was refunded in full and its capture was all the invoice was
     * paid (isPaidByPaymentAlone()); one refunded in part, or one of several payments of the invoice, leaves it as it is,
     * as WHMCS keeps an invoice it refunds in part, and an invoice marked Refunded before stays so. Its notes are kept with
     * the refund below them, and a refund made outside WHMCS is booked in its ledger. applyLocked() let only a payment
     * whose capture WHMCS recorded come here.
     */
    private static function applyRefunded(int $invoiceId, string $appId, array $payment, string $source): array
    {
        // Read again: the notes just changed.
        $invoice = self::readInvoice($invoiceId);
        if ($invoice === null) {
            return self::result(false, self::OUTCOME_PENDING);
        }

        if ($source !== self::SOURCE_RETURN) {
            self::logTransaction($payment['raw'], 'Refunded');
        }

        // A refund not in full, whose amounts do not say it is in part (on its way, its outcome unknown, a capture of no
        // amount told), is noted by its state line alone (updateNotes()).
        // Refunded is a paid invoice's end alone: an unpaid one whose installment went back is due again, and a cancelled
        // one stays cancelled. Its payment's capture covered its total, and was all it was paid.
        $isInFull = !empty($payment['isRefundedInFull']);
        $coversTotal = PaymentHoodMerchantApi::compareMoney($payment['capturedAmount'] ?? null, (string) ($invoice['total'] ?? ''));
        $update = [];
        if ($isInFull && $invoice['status'] === 'Paid' && $coversTotal !== null && $coversTotal >= 0
            && self::isPaidByPaymentAlone($invoiceId, $payment)) {
            $update['status'] = 'Refunded';
        }
        $note = $isInFull ? self::REFUND_NOTE : (($payment['stateLabel'] ?? '') === 'Refunded in part' ? self::PART_REFUND_NOTE : '');
        $notes = trim(is_string($invoice['notes'] ?? null) ? $invoice['notes'] : '');
        if ($note !== '' && stripos($notes, $note) === false) {
            $update['notes'] = $notes !== '' ? $notes . "\n" . $note : $note;
        }
        if ($update !== [] && self::whmcs('UpdateInvoice', ['invoiceid' => $invoiceId] + $update) === null) {
            return self::result(false, self::OUTCOME_REFUNDED);
        }

        // As it is now: a note bookRefunds() adds keeps the one just written.
        $booked = self::bookRefunds($invoiceId, $appId, $payment, $update + $invoice);
        return self::result($booked, self::OUTCOME_REFUNDED);
    }

    /**
     * Books in WHMCS's ledger each succeeded refund of the payment that WHMCS did not book, once per refund id, in the
     * invoice's currency only, naming the capture it refunds as WHMCS's own refund does. A refund WHMCS started is booked
     * by WHMCS from the gateway's answer: it is left to that answer for REFUND_ANSWER_SECONDS, and to WHMCS's write while a
     * claim of it holds (claimRefund()), the payment not processed meanwhile; then booked here, claimed or noted or not:
     * its answer was lost, the request that claimed it ended without WHMCS's write, or it waited for a person's approval. A
     * refund booked here that failed since is noted for an admin. A payment refunded with no succeeded refund in its list
     * yet is not processed: a later try books it.
     */
    private static function bookRefunds(int $invoiceId, string $appId, array $payment, array $invoice): bool
    {
        if (PaymentHoodMerchantApi::moneyValue($payment['raw']['refundedAmount'] ?? null) <= 0) {
            return true;
        }

        $paymentId = (string) $payment['paymentId'];
        $refunds = PaymentHoodMerchantApi::refunds($appId, PaymentHoodMerchantApi::appKey($appId), $paymentId);
        if ($refunds === null) {
            return false;
        }

        $invoiceCurrency = strtoupper(trim((string) ($invoice['currencycode'] ?? '')));
        $notes = is_string($invoice['notes'] ?? null) ? $invoice['notes'] : '';
        $prefix = self::refundReferencePrefix($invoiceId);
        $captureRowId = self::captureRowId($invoiceId, $paymentId);
        $now = time();
        $succeeded = 0;
        $processed = self::noteFailedBookings($invoiceId, $invoice, $refunds);

        // A refund booked before 1.5.0 (WHMCS's own, its transaction named by the answer of PaymentHood's earlier API), or
        // one an admin added by hand, is in the ledger under an id no refund of this list has. Each such outgoing row stands
        // for one refund, the oldest first, whatever its amount: the earlier API refunded a payment whole, while WHMCS booked
        // what the admin had typed. That refund is not booked a second time; an amount that differs is logged for an admin.
        // A row under a refund's short id is that refund's, another payment's of the invoice, and stands for none of these.
        // A database error is let out: the payment is applied again later.
        usort($refunds, function (array $a, array $b): int {
            return (int) PaymentHoodMerchantApi::utcTime($a['createTime'] ?? null) <=> (int) PaymentHoodMerchantApi::utcTime($b['createTime'] ?? null);
        });
        $listedIds = [];
        foreach ($refunds as $refund) {
            if (is_string($refund['refundId'] ?? null)) {
                $listedIds[] = $refund['refundId'];
            }
        }
        $bookedBefore = [];
        foreach (Capsule::table('tblaccounts')->where('invoiceid', $invoiceId)->where('gateway', PaymentHoodHandler::PAYMENTHOOD_GATEWAY)
                     ->where('amountout', '>', 0)->orderBy('id', 'asc')->get() as $row) {
            if (!in_array((string) $row->transid, $listedIds, true) && !PaymentHoodMerchantApi::isShortId((string) $row->transid)) {
                $bookedBefore[] = $row;
            }
        }
        foreach ($refunds as $refund) {
            if (($refund['status'] ?? null) !== 'succeeded' || !is_string($refund['refundId'] ?? null) || $refund['refundId'] === '') {
                continue;
            }

            $succeeded++;
            $refundId = $refund['refundId'];
            $reference = is_string($refund['referenceId'] ?? null) ? $refund['referenceId'] : '';

            // Once per refund: its id is its transaction's in this invoice, whoever booked it.
            $booked = self::bookedRefund($invoiceId, $refundId);
            if ($booked !== null) {
                $processed = self::linkRefund($booked, $captureRowId) && $processed;
                continue;
            }

            // Started from WHMCS's Refund button, whose answer WHMCS books: the event that comes first is not acknowledged
            // while that answer, or WHMCS's write from it, may still come (the refund younger than REFUND_ANSWER_SECONDS, or
            // a claim of it holding), as an event acknowledged never comes again. After, it is booked here, claimed or not:
            // its answer was lost, or the request that claimed it ended without WHMCS's write. One whose time PaymentHood
            // did not tell is booked: the ledger and the claim keep a refund booked once whoever comes first.
            if (strncmp($reference, $prefix, strlen($prefix)) === 0) {
                $made = PaymentHoodMerchantApi::utcTime($refund['createTime'] ?? null);
                if (self::isClaimHeld($notes, $refundId, $now) || ($made !== null && $now - $made < self::REFUND_ANSWER_SECONDS)) {
                    PaymentHoodHandler::safeLogModuleCall('callback_refund_answer_awaited', ['invoiceId' => $invoiceId], [
                        'paymentId' => $paymentId,
                        'refundId' => $refundId,
                        '_result' => 'A refund started from WHMCS that WHMCS has not booked: its answer, or WHMCS\'s write from it, may still come. Not processed: a later try finds it booked, or books it once that time is past.',
                    ]);
                    $processed = false;
                    continue;
                }
            }

            $amount = $refund['amount'] ?? null;
            if ($bookedBefore !== []) {
                $row = array_shift($bookedBefore);
                $differs = strtoupper(trim((string) ($amount['currency'] ?? ''))) !== $invoiceCurrency
                    || !PaymentHoodMerchantApi::isSameAmount($row->amountout, $amount['value'] ?? null, $invoiceCurrency);
                PaymentHoodHandler::safeLogModuleCall('callback_refund_booked_before', [
                    'invoiceId' => $invoiceId,
                    '_note' => $differs ? "ATTENTION: refund $refundId of invoice #$invoiceId is taken as the one WHMCS booked before 1.5.0, or an admin by hand ({$row->transid}), whose amount or currency differs: check the invoice's transactions." : null,
                ], [
                    'refundId' => $refundId,
                    'bookedAs' => (string) $row->transid,
                    'bookedAmount' => (string) $row->amountout,
                    'refundAmount' => $amount['value'] ?? null,
                    '_result' => 'A transaction booked before 1.5.0, or by hand, stands for this refund: not booked again.',
                ]);
                continue;
            }

            $currency = strtoupper(trim((string) ($amount['currency'] ?? '')));
            if ($currency === '' || $currency !== $invoiceCurrency) {
                PaymentHoodHandler::safeLogModuleCall('callback_refund_not_booked', ['invoiceId' => $invoiceId], [
                    'refundId' => $refundId,
                    'refundCurrency' => $currency,
                    'invoiceCurrency' => $invoiceCurrency,
                    '_note' => "ATTENTION: refund $refundId of invoice #$invoiceId is not in the invoice's currency, and is not booked in WHMCS: book it by hand.",
                ]);
                continue;
            }

            // WHMCS refuses a transaction id it has anywhere unless told; the id on another invoice, or as money in, is not
            // this invoice's booking (bookedRefund()).
            $added = self::whmcs('AddTransaction', [
                'paymentmethod' => PaymentHoodHandler::PAYMENTHOOD_GATEWAY,
                'userid' => (int) ($invoice['userid'] ?? 0),
                'invoiceid' => $invoiceId,
                'transid' => $refundId,
                'description' => 'Refund via PaymentHood (payment ' . $paymentId . ')',
                'amountout' => PaymentHoodMerchantApi::money(PaymentHoodMerchantApi::moneyValue($amount), $currency),
                'allowduplicatetransid' => true,
            ]);
            $row = $added !== null ? self::bookedRefund($invoiceId, $refundId) : null;
            $linked = $row !== null && self::linkRefund($row, $captureRowId);
            PaymentHoodHandler::safeLogModuleCall('callback_refund_booked', ['invoiceId' => $invoiceId], [
                'paymentId' => $paymentId,
                'refundId' => $refundId,
                'success' => $added !== null,
                'capture' => $captureRowId > 0 ? $captureRowId : null,
            ]);
            $processed = $linked && $processed;
        }

        if ($succeeded === 0) {
            PaymentHoodHandler::safeLogModuleCall('callback_refund_waits', ['invoiceId' => $invoiceId], [
                'paymentId' => $paymentId,
                '_result' => 'Refunded, but no refund of the payment has succeeded yet: a later callback books it.',
            ]);
            return false;
        }

        return $processed;
    }

    /**
     * The invoice's ledger row of a refund, money out under its id (booked by WHMCS from its answer, by its event, or by
     * hand); null for none. The invoice's alone: the id typed on another invoice, or as money in, books nothing here.
     */
    private static function bookedRefund(int $invoiceId, string $refundId): ?object
    {
        return Capsule::table('tblaccounts')->where('invoiceid', $invoiceId)->where('transid', $refundId)->where('amountout', '>', 0)
            ->orderBy('id', 'asc')->first();
    }

    /** The invoice's ledger row of the payment's capture: by its id, else one recorded before 1.5.0 (its number); 0 for none. */
    private static function captureRowId(int $invoiceId, string $paymentId): int
    {
        $byNumber = 0;
        foreach (self::captures($invoiceId) as $capture) {
            if ((string) $capture->transid === $paymentId) {
                return (int) $capture->id;
            }
            if ($byNumber === 0 && ctype_digit((string) $capture->transid)) {
                $byNumber = (int) $capture->id;
            }
        }

        return $byNumber;
    }

    /**
     * Names the capture a refund's row refunds (refundid), as WHMCS's own refund does: WHMCS then counts the capture
     * refunded, and offers no second refund of it. A row that names one already is left as it is.
     */
    private static function linkRefund(object $row, int $captureRowId): bool
    {
        if ($captureRowId <= 0 || (int) ($row->refundid ?? 0) > 0) {
            return true;
        }

        return self::whmcs('UpdateTransaction', ['transactionid' => (int) $row->id, 'refundid' => $captureRowId]) !== null;
    }

    /**
     * Refunds booked in the invoice's ledger that failed since at PaymentHood: WHMCS books a pending refund at once, and its
     * provider may refuse it or roll it back after. WHMCS keeps no undo of a refund, so the invoice notes each once and the
     * module log tells an admin to reverse it by hand. False where the note was not written.
     *
     * @param array[] $refunds The payment's refunds (PaymentHoodMerchantApi::refunds()).
     */
    private static function noteFailedBookings(int $invoiceId, array $invoice, array $refunds): bool
    {
        $notes = trim(is_string($invoice['notes'] ?? null) ? $invoice['notes'] : '');
        $lines = [];
        foreach ($refunds as $refund) {
            $refundId = is_string($refund['refundId'] ?? null) ? $refund['refundId'] : '';
            if (($refund['status'] ?? null) !== 'failed' || $refundId === '' || self::bookedRefund($invoiceId, $refundId) === null
                || stripos($notes, self::failedBookingNote($refundId)) !== false) {
                continue;
            }

            $lines[] = self::failedBookingNote($refundId);
            PaymentHoodHandler::safeLogModuleCall('callback_refund_failed_after_booking', [
                'invoiceId' => $invoiceId,
                '_note' => "ATTENTION: refund $refundId of invoice #$invoiceId was booked in WHMCS, then failed at PaymentHood: no money went back. Reverse its transaction by hand.",
            ], [
                'refundId' => $refundId,
                'failureReason' => $refund['failureReason'] ?? null,
            ]);
        }

        return $lines === []
            || self::whmcs('UpdateInvoice', ['invoiceid' => $invoiceId, 'notes' => ($notes !== '' ? $notes . "\n" : '') . implode("\n", $lines)]) !== null;
    }

    /**
     * A payment not refunded now whose refund the invoice booked: that refund failed since, and is noted
     * (noteFailedBookings()). Its refunds are read only where the invoice has a PaymentHood refund in its ledger.
     */
    private static function reviewBookedRefunds(int $invoiceId, string $appId, string $paymentId): bool
    {
        if (!Capsule::table('tblaccounts')->where('invoiceid', $invoiceId)->where('gateway', PaymentHoodHandler::PAYMENTHOOD_GATEWAY)
            ->where('amountout', '>', 0)->exists()) {
            return true;
        }

        $refunds = PaymentHoodMerchantApi::refunds($appId, PaymentHoodMerchantApi::appKey($appId), $paymentId);
        $invoice = $refunds !== null ? self::readInvoice($invoiceId) : null;
        return $invoice !== null && self::noteFailedBookings($invoiceId, $invoice, $refunds);
    }

    /**
     * Failed: a new order's invoice is cancelled where this module may cancel it (isCancellable()), and its pending orders
     * only once the invoice is; a renewal's invoice, or one the module may not cancel, stays unpaid, and its customer is
     * mailed once per payment (unless the payment expired unused). An invoice whose status, or kind, could not be read is
     * never cancelled. One that is cancelled already has its pending orders cancelled on a later read only where this
     * module cancelled it for this payment (its own note says so): one an admin cancelled by hand is never touched.
     *
     * A payment captured whose money went back before WHMCS recorded it (applyUnrecorded()) did not go through, and goes
     * this way too: its note names how, and what it paid and refunded. A dispute lost is told to the shop's admins
     * (tellOnce()), right after the invoice is cancelled, or once its renewal's note is written, and again on a later read
     * where that did not go through.
     */
    private static function applyFailed(int $invoiceId, string $appId, array $payment, string $source): array
    {
        // Read again: the notes just changed.
        $invoice = self::readInvoice($invoiceId);
        if ($invoice === null) {
            return self::result(false, self::OUTCOME_PENDING);
        }

        $paymentId = (string) $payment['paymentId'];
        $status = $invoice['status'];
        if ($status === 'Paid' || $status === 'Refunded' || ($status === 'Cancelled' && !self::isCancelledFor($invoice, $paymentId))) {
            PaymentHoodHandler::safeLogModuleCall('callback_failed_duplicate_skipped', [
                'invoiceId' => $invoiceId,
                'source' => $source,
            ], [
                'currentStatus' => $status,
                '_result' => "Invoice #$invoiceId is $status" . ($status === 'Cancelled' ? ', not by this module for this payment' : '')
                    . ': a failed payment changes nothing of it.',
            ]);
            return self::result(true, self::OUTCOME_FAILED);
        }

        if ($status === 'Cancelled') {
            $cancelled = self::changePendingOrders($invoiceId, 'CancelOrder');
            return self::result(self::tellLostDispute($invoiceId, $appId, $payment, 'This invoice is cancelled.') && $cancelled,
                self::OUTCOME_FAILED);
        }

        // The gateway log has it from an event alone: the renewal cron and the client area read a payment again and again.
        if ($source === self::SOURCE_EVENT) {
            self::logTransaction($payment['raw'], 'Failed');
        }

        // A database error lets out of here: an invoice whose kind is not known is not cancelled.
        $isRenewal = self::isRecurringRenewalInvoice($invoiceId);
        if ($isRenewal || !self::isCancellable($invoiceId)) {
            return self::result(self::mailFailedOnce($invoiceId, $appId, $payment, $invoice, $isRenewal), self::OUTCOME_FAILED);
        }

        // A new order's failure is final: its invoice is cancelled, its notes kept with the reason below them, which names the
        // payment (isCancelledFor()).
        $reversal = self::reversal($payment);
        if ($reversal !== '') {
            $why = $reversal . ' (' . self::factsOf($payment) . ')';
        } elseif (!empty($payment['isUnusedExpiry'])) {
            $why = 'it expired unused';
        } else {
            $why = ($payment['status'] ?? '') === 'canceled' ? 'it was canceled' : 'it failed';
        }
        $reason = self::cancelMarker($paymentId) . ': ' . $why . '.';
        $notes = trim(is_string($invoice['notes'] ?? null) ? $invoice['notes'] : '');
        $cancelled = self::whmcs('UpdateInvoice', [
            'invoiceid' => $invoiceId,
            'status' => 'Cancelled',
            'notes' => $notes !== '' ? $notes . "\n" . $reason : $reason,
        ]);
        if ($cancelled === null) {
            return self::result(false, self::OUTCOME_PENDING);
        }

        // Told right after the cancel, before its orders, which may not all go through.
        $told = self::tellLostDispute($invoiceId, $appId, $payment, 'This invoice is cancelled.');
        $processed = self::changePendingOrders($invoiceId, 'CancelOrder');
        $emailStatus = self::sendInvoiceEmail($invoiceId, self::cancelledFailureTemplate());
        PaymentHoodHandler::safeLogModuleCall('callback_payment_failed', [
            'invoiceId' => $invoiceId,
            'transactionId' => $payment['paymentId'],
            'isRecurringRenewalInvoice' => 0,
        ], [
            'reason' => $reason,
            'emailSent' => $emailStatus['sent'] ? 1 : 0,
            'emailMethod' => $emailStatus['method'],
            'emailError' => $emailStatus['error'],
            '_result' => $processed
                ? 'Invoice cancelled, then its pending orders; one final mail attempted.'
                : 'Invoice cancelled; WHMCS did not cancel every pending order of it, which a later read tries again; one final mail attempted.',
        ]);

        return self::result($processed && $told, self::OUTCOME_FAILED);
    }

    /** A dispute lost told to the shop's admins once (tellOnce()); true for a payment that lost none. */
    private static function tellLostDispute(int $invoiceId, string $appId, array $payment, string $outcome): bool
    {
        return !self::isLostToDispute($payment) || self::tellOnce($invoiceId, $appId, $payment, $outcome);
    }

    /**
     * A failed payment of an invoice that stays unpaid (a renewal's, or one the module may not cancel): its customer is
     * mailed once per payment, as an event comes at least once. The invoice's note of the payment's failure is written
     * first, and a payment it names is not mailed of again (its marker, which every reason's note starts with; a renewal's
     * is the one of 1.5.1). A mail that then fails is logged, not sent twice. A dispute lost is told to the shop's admins,
     * and again on a later read where that did not go through.
     */
    private static function mailFailedOnce(int $invoiceId, string $appId, array $payment, array $invoice, bool $isRenewal): bool
    {
        $paymentId = (string) $payment['paymentId'];
        if (!empty($payment['isUnusedExpiry'])) {
            PaymentHoodHandler::safeLogModuleCall('callback_payment_failed', ['invoiceId' => $invoiceId, 'transactionId' => $paymentId,
                'isRecurringRenewalInvoice' => $isRenewal ? 1 : 0], ['_result' => 'Invoice left Unpaid; no mail, as the payment expired unused.']);
            return true;
        }

        $marker = $isRenewal ? self::renewalMarker($paymentId) : self::failureMarker($paymentId);
        $reversal = self::reversal($payment);
        if ($reversal !== '') {
            $note = $marker . ': ' . $reversal . ' (' . self::factsOf($payment) . ').';
        } else {
            $note = $isRenewal ? $marker . '.' : $marker . ': this invoice stays unpaid.';
        }
        // Once per payment whatever the invoice was taken for: its kind may read otherwise later (a due date moved).
        $notes = trim(is_string($invoice['notes'] ?? null) ? $invoice['notes'] : '');
        if (stripos($notes, self::renewalMarker($paymentId)) === false && stripos($notes, self::failureMarker($paymentId)) === false) {
            if (self::whmcs('UpdateInvoice', ['invoiceid' => $invoiceId, 'notes' => $notes !== '' ? $notes . "\n" . $note : $note]) === null) {
                return false;
            }

            $emailStatus = self::sendInvoiceEmail($invoiceId, self::recurringFailureTemplate());
            PaymentHoodHandler::safeLogModuleCall('callback_payment_failed', [
                'invoiceId' => $invoiceId,
                'transactionId' => $paymentId,
                'isRecurringRenewalInvoice' => $isRenewal ? 1 : 0,
            ], [
                'emailSent' => $emailStatus['sent'] ? 1 : 0,
                'emailMethod' => $emailStatus['method'],
                'emailError' => $emailStatus['error'],
                '_result' => 'Invoice left Unpaid for another way to pay; its customer mailed once for this payment; no order changed.',
            ]);
        }

        return self::tellLostDispute($invoiceId, $appId, $payment, 'This invoice stays unpaid.');
    }

    /**
     * The start of the note of an invoice left unpaid as its payment failed, where it is not a renewal's: never the start
     * of a cancel's note (cancelMarker()), so an invoice cancelled by hand after it is not taken for one this module
     * cancelled.
     */
    private static function failureMarker(string $paymentId): string
    {
        return 'PaymentHood payment ' . $paymentId . ' failed';
    }

    /** The invoice's PaymentHood captures in WHMCS's ledger. A database error is let out. */
    private static function captures(int $invoiceId): array
    {
        $captures = [];
        foreach (Capsule::table('tblaccounts')->where('invoiceid', $invoiceId)->where('gateway', PaymentHoodHandler::PAYMENTHOOD_GATEWAY)
                     ->where('amountin', '>', 0)->get() as $row) {
            $captures[] = $row;
        }

        return $captures;
    }

    /** Whether WHMCS recorded the payment's capture on the invoice: by its id, or a capture recorded before 1.5.0 (its number). */
    private static function isCaptureRecorded(int $invoiceId, string $paymentId): bool
    {
        foreach (self::captures($invoiceId) as $capture) {
            $transactionId = (string) $capture->transid;
            if ($transactionId === $paymentId || ctype_digit($transactionId)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether WHMCS recorded a captured payment on the invoice, as apply() takes it: by its id, or, once the payment tells
     * its captured amount and currency, a capture of that amount recorded before 1.5.0, under the number PaymentHood's
     * earlier API gave it. A database error is let out.
     *
     * @param array $payment PaymentHoodMerchantApi::view()
     */
    public static function isPaymentRecorded(int $invoiceId, array $payment): bool
    {
        foreach (self::captures($invoiceId) as $capture) {
            if ((string) $capture->transid === (string) $payment['paymentId']) {
                return true;
            }
        }

        $captured = $payment['capturedAmount'] ?? null;
        $currency = $payment['capturedCurrency'] ?? null;
        return is_numeric($captured) && is_string($currency) && trim($currency) !== ''
            && self::isRecordedUnderNumber($invoiceId, $captured, $currency);
    }

    /**
     * Where an unpaid invoice's PaymentHood payment leaves its client's other ways to pay (another gateway, credit):
     * - 'open' while it may still be paid or settle: created, pending, authorized, captured and ready but not recorded yet,
     *   or in a status this version does not know;
     * - 'held' while it is captured and not recorded, but not ready to fulfil and its money not gone back (refunded in
     *   part, disputed, held for review, on hold): the shop checks it, and the client pays no other way meanwhile, as
     *   PaymentHood keeps money of it;
     * - 'closing' where its money went back (refunded in full, a dispute lost) from a new order's invoice this module
     *   cancels (isCancellable()): no other way to pay until it is cancelled;
     * - 'ended' where it failed, was canceled or expired, its money went back from a renewal's invoice or one the client
     *   was sent to pay another way, or its capture is recorded on the invoice (isPaymentRecorded(), as apply() takes it).
     * A database error is let out.
     *
     * @param array $payment PaymentHoodMerchantApi::view()
     */
    public static function standing(int $invoiceId, array $payment): string
    {
        $status = (string) ($payment['status'] ?? '');
        if (in_array($status, ['failed', 'canceled', 'expired'], true)) {
            return 'ended';
        }

        if ($status !== 'captured') {
            return 'open';
        }

        if (self::isPaymentRecorded($invoiceId, $payment)) {
            return 'ended';
        }

        if (empty($payment['isReversed'])) {
            return ($payment['state'] ?? '') === 'Captured' ? 'open' : 'held';
        }

        return self::isRecurringRenewalInvoice($invoiceId) || !self::isCancellable($invoiceId) ? 'ended' : 'closing';
    }

    /**
     * Whether an unpaid invoice's payment, read where nothing applies it (the client area), shows what its events or the
     * customer's return would have applied, and was not, as they were missed: one captured and ready, not recorded; one
     * held whose note is not on the invoice (its admins not told); one whose money went back of a new order's invoice not
     * cancelled yet; or of a renewal's whose failure is not noted, or whose dispute lost is not told; or of an invoice not
     * to be cancelled, not told. A database error is let out.
     *
     * @param array $payment PaymentHoodMerchantApi::view()
     */
    public static function needsApplying(int $invoiceId, array $payment): bool
    {
        if (($payment['status'] ?? '') !== 'captured' || self::isPaymentRecorded($invoiceId, $payment)) {
            return false;
        }

        if (($payment['state'] ?? '') === 'Captured') {
            return true;
        }

        $notes = (string) Capsule::table('tblinvoices')->where('id', $invoiceId)->value('notes');
        $isTold = stripos($notes, self::checkMarker($payment)) !== false;
        if (empty($payment['isReversed'])) {
            return !$isTold;
        }

        if (self::isRecurringRenewalInvoice($invoiceId)) {
            return stripos($notes, self::renewalMarker((string) $payment['paymentId'])) === false
                || (self::isLostToDispute($payment) && !$isTold);
        }

        return self::isCancellable($invoiceId) || !$isTold;
    }

    /**
     * Whether a capture of this amount (as the merchant API gives it) was recorded on the invoice before 1.5.0, under its
     * number: the same to the currency's last decimal.
     */
    private static function isRecordedUnderNumber(int $invoiceId, $amount, string $currency): bool
    {
        foreach (self::captures($invoiceId) as $capture) {
            if (ctype_digit((string) $capture->transid) && PaymentHoodMerchantApi::isSameAmount($capture->amountin, $amount, $currency)) {
                return true;
            }
        }

        return false;
    }

    /** Accepts (AcceptOrder) or cancels (CancelOrder) every pending order of the invoice: true when each went through. */
    private static function changePendingOrders(int $invoiceId, string $command): bool
    {
        $changed = true;
        foreach (Capsule::table('tblorders')->where('invoiceid', $invoiceId)->where('status', 'Pending')->pluck('id') as $orderId) {
            $values = $command === 'AcceptOrder'
                // addInvoicePayment() sent the payment's confirmation already.
                ? ['orderid' => $orderId, 'sendemail' => false, 'autosetup' => true]
                : ['orderid' => $orderId];
            $done = self::whmcs($command, $values) !== null;

            PaymentHoodHandler::safeLogModuleCall($command === 'AcceptOrder' ? 'callback_order_accepted' : 'callback_order_cancelled_on_failure', [
                'invoiceId' => $invoiceId,
                'orderId' => $orderId,
            ], [
                'success' => $done ? 1 : 0,
            ]);
            $changed = $done && $changed;
        }

        return $changed;
    }

    /** The WHMCS transaction of the payment names its provider ("PaymentHood - Stripe"). */
    private static function describeTransaction(string $paymentId, string $provider): bool
    {
        if ($provider === '') {
            return true;
        }

        $transaction = Capsule::table('tblaccounts')->where('transid', $paymentId)
            ->where('gateway', PaymentHoodHandler::PAYMENTHOOD_GATEWAY)->first();
        $description = 'PaymentHood - ' . $provider;
        if ($transaction === null || (string) ($transaction->description ?? '') === $description) {
            return true;
        }

        return self::whmcs('UpdateTransaction', ['transactionid' => (int) $transaction->id, 'description' => $description]) !== null;
    }

    /** The invoice's notes name the payment's provider once, and its state on one line that follows the payment. */
    private static function updateNotes(int $invoiceId, array $invoice, string $provider, string $stateLabel): bool
    {
        $notes = is_string($invoice['notes'] ?? null) ? $invoice['notes'] : '';
        $newNotes = $notes;

        if ($provider !== '' && stripos($newNotes, 'Payment Provider:') === false) {
            $newNotes = trim($newNotes);
            $newNotes = ($newNotes !== '' ? $newNotes . "\n" : '') . 'Payment Provider: ' . $provider;
        }

        $line = 'Payment provider state: ' . $stateLabel;
        $statePattern = '/^Payment provider state:.*$/mi';
        if (preg_match($statePattern, $newNotes) === 1) {
            $replaced = preg_replace($statePattern, $line, $newNotes, 1);
            $newNotes = is_string($replaced) ? $replaced : $newNotes;
        } else {
            $newNotes = trim($newNotes);
            $newNotes = ($newNotes !== '' ? $newNotes . "\n" : '') . $line;
        }

        return $newNotes === $notes || self::whmcs('UpdateInvoice', ['invoiceid' => $invoiceId, 'notes' => $newNotes]) !== null;
    }

    /**
     * The invoice as WHMCS's GetInvoice answers it, its currency (its client's) added where the answer names none; null
     * where WHMCS did not answer with its status. A database error is let out.
     */
    private static function readInvoice(int $invoiceId): ?array
    {
        $invoice = self::whmcs('GetInvoice', ['invoiceid' => $invoiceId]);
        if ($invoice === null) {
            return null;
        }

        if (!isset($invoice['status']) || !is_string($invoice['status']) || $invoice['status'] === '') {
            PaymentHoodHandler::safeLogModuleCall('callback_whmcs_refused', ['command' => 'GetInvoice', 'invoiceId' => $invoiceId], [
                '_result' => 'WHMCS answered no status of the invoice: nothing is changed, and a later callback tries again.',
            ]);
            return null;
        }

        if (!isset($invoice['currencycode']) || !is_string($invoice['currencycode']) || trim($invoice['currencycode']) === '') {
            $invoice['currencycode'] = (string) PaymentHoodHandler::getInvoiceCurrencyCode($invoiceId);
        }

        return $invoice;
    }

    /** A WHMCS API command, its answer when it is "success"; null otherwise, logged with WHMCS's message. */
    private static function whmcs(string $command, array $values): ?array
    {
        $answer = localAPI($command, $values);
        if (is_array($answer) && ($answer['result'] ?? '') === 'success') {
            return $answer;
        }

        PaymentHoodHandler::safeLogModuleCall('callback_whmcs_refused', ['command' => $command, 'invoiceId' => $values['invoiceid'] ?? null], [
            'message' => is_array($answer) ? ($answer['message'] ?? null) : null,
            '_result' => 'WHMCS did not do it; the payment is not processed, and a later callback tries again.',
        ]);

        return null;
    }

    private static function logTransaction($data, string $result): void
    {
        if (!function_exists('logTransaction') && defined('ROOTDIR') && is_file(ROOTDIR . '/includes/gatewayfunctions.php')) {
            require_once ROOTDIR . '/includes/gatewayfunctions.php';
        }

        if (function_exists('logTransaction')) {
            logTransaction(PaymentHoodHandler::PAYMENTHOOD_GATEWAY, $data, $result);
        }
    }

    /** @return array{processed: bool, outcome: string} */
    private static function result(bool $processed, string $outcome): array
    {
        return ['processed' => $processed, 'outcome' => $outcome];
    }

    /**
     * Whether the invoice is a renewal, due when what it renews is: a hosting service that recurs and is not Pending (a
     * new one's is), as since 1.5.0; or a service's addon that recurs, or a domain, Active or Suspended. A domain's renewal
     * is its invoice item of type Domain (a new registration or a transfer has its own type). A database error is let out:
     * an invoice whose kind is not known is not cancelled.
     */
    private static function isRecurringRenewalInvoice(int $invoiceId): bool
    {
        $dueDate = (string) Capsule::table('tblinvoices')->where('id', $invoiceId)->value('duedate');

        // Each item's kind: its table, the column of its status there, and the statuses it is renewed in (null: any but
        // Pending).
        $kinds = [
            'Hosting' => ['tblhosting', 'domainstatus', null],
            'Addon' => ['tblhostingaddons', 'status', ['Active', 'Suspended']],
            'Domain' => ['tbldomains', 'status', ['Active', 'Suspended']],
        ];
        $items = Capsule::table('tblinvoiceitems')->where('invoiceid', $invoiceId)->whereIn('type', array_keys($kinds))->get();
        foreach ($items as $item) {
            // MySQL matched the type without regard to case.
            [$table, $statusColumn, $statuses] = $kinds[ucfirst(strtolower((string) $item->type))] ?? $kinds['Hosting'];
            $recurring = Capsule::table($table)->where('id', $item->relid)->first();
            $status = (string) ($recurring->$statusColumn ?? '');
            if ($recurring !== null
                && ($table === 'tbldomains' || !in_array((string) ($recurring->billingcycle ?? ''), ['One Time', 'Free', ''], true))
                && ($statuses !== null ? in_array($status, $statuses, true) : !in_array($status, ['Pending', ''], true))
                && $dueDate !== '' && (string) ($recurring->nextduedate ?? '') === $dueDate) {
                return true;
            }
        }

        return false;
    }

    /**
     * The invoice's custom fields name its payment, its app and its provider: its binding, which the admin's links and
     * report read too. False where a write failed (logged): a binding not written is tried again with the payment.
     */
    private static function bind(int $invoiceId, string $appId, string $paymentId, string $provider): bool
    {
        $values = ['paymenthood_app_id' => $appId, 'paymenthood_payment_id' => $paymentId];
        if ($provider !== '') {
            $values['paymenthood_provider'] = $provider;
        }

        try {
            return self::writeFields($invoiceId, $values);
        } catch (\Throwable $e) {
            PaymentHoodHandler::safeLogModuleCall('callback_custom_fields_store_error', [
                'invoiceId' => $invoiceId,
            ], [
                'class' => get_class($e),
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Writes the invoice's custom fields given ('' clears one), making a field the first time. A database error is let out.
     *
     * @param array<string, string> $values Field name => value.
     */
    private static function writeFields(int $invoiceId, array $values): bool
    {
        $descriptions = [
            'paymenthood_provider' => 'PaymentHood Payment Provider',
            'paymenthood_app_id' => 'PaymentHood App ID',
            'paymenthood_payment_id' => 'PaymentHood Payment ID',
        ];

        $now = date('Y-m-d H:i:s');
        foreach ($values as $fieldName => $value) {
            $fieldId = (int) Capsule::table('tblcustomfields')->where('type', 'invoice')->where('fieldname', $fieldName)->value('id');
            if ($fieldId <= 0) {
                Capsule::table('tblcustomfields')->insert([
                    'type' => 'invoice',
                    'fieldname' => $fieldName,
                    'fieldtype' => 'text',
                    'description' => $descriptions[$fieldName] ?? $fieldName,
                    'fieldoptions' => '',
                    'regexpr' => '',
                    'adminonly' => 'on',
                    'required' => '',
                    'showorder' => 'on',
                    'showinvoice' => '',
                    'sortorder' => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $fieldId = (int) Capsule::table('tblcustomfields')->where('type', 'invoice')->where('fieldname', $fieldName)->value('id');
                if ($fieldId <= 0) {
                    throw new \RuntimeException("The invoice custom field $fieldName could not be made.");
                }
            }

            $existing = Capsule::table('tblcustomfieldsvalues')->where('fieldid', $fieldId)->where('relid', $invoiceId)->first();
            if ($existing) {
                if ((string) ($existing->value ?? '') !== $value) {
                    Capsule::table('tblcustomfieldsvalues')->where('id', $existing->id)->update(['value' => $value]);
                }
            } elseif ($value !== '') {
                Capsule::table('tblcustomfieldsvalues')->insert(['fieldid' => $fieldId, 'relid' => $invoiceId, 'value' => $value]);
            }
        }

        return true;
    }

    // ── The customer's mails ────────────────────────────────────────────
    //
    // Best effort: a mail that could not be sent is logged, and never makes a payment unprocessed, as a retry would mail
    // the customer again.

    private static function recurringFailureTemplate(): array
    {
        return self::resolveEmailTemplate(['Invoice Payment Failed', 'Credit Card Payment Failed'], function ($existingName) {
            $lowerName = strtolower((string) $existingName);
            return strpos($lowerName, 'payment') !== false && strpos($lowerName, 'failed') !== false;
        });
    }

    private static function cancelledFailureTemplate(): array
    {
        return self::resolveEmailTemplate(['Order Cancelled', 'Order Cancellation Confirmation', 'Invoice Cancelled', 'Payment Cancelled'],
            function ($existingName) {
                $lowerName = strtolower((string) $existingName);
                $hasCancel = strpos($lowerName, 'cancel') !== false;
                $hasOrderOrInvoice = strpos($lowerName, 'order') !== false || strpos($lowerName, 'invoice') !== false;
                return $hasCancel && $hasOrderOrInvoice;
            });
    }

    private static function resolveEmailTemplate(array $preferredNames, callable $fallbackMatcher): array
    {
        $result = [
            'name' => null,
            'candidates' => [],
        ];

        try {
            $existingNames = [];
            foreach (Capsule::table('tblemailtemplates')->pluck('name') as $name) {
                if (is_string($name) && trim($name) !== '') {
                    $existingNames[] = trim($name);
                }
            }

            $result['candidates'] = $existingNames;

            foreach ($preferredNames as $preferredName) {
                foreach ($existingNames as $existingName) {
                    if (strcasecmp($existingName, $preferredName) === 0) {
                        $result['name'] = $existingName;
                        return $result;
                    }
                }
            }

            foreach ($existingNames as $existingName) {
                if ($fallbackMatcher($existingName)) {
                    $result['name'] = $existingName;
                    return $result;
                }
            }
        } catch (\Throwable $e) {
            $result['candidates'] = [];
        }

        return $result;
    }

    private static function sendInvoiceEmail(int $invoiceId, array $template): array
    {
        $result = [
            'sent' => false,
            'method' => null,
            'error' => null,
            'details' => [],
        ];

        if ($invoiceId <= 0) {
            $result['error'] = 'Invalid invoice ID';
            return $result;
        }

        $templateName = $template['name'];
        $result['details']['availableTemplates'] = $template['candidates'];
        $result['details']['templateName'] = $templateName;

        if (!$templateName) {
            $result['error'] = 'No payment failure email template found in tblemailtemplates';
            return $result;
        }

        if (!function_exists('sendMessage') && defined('ROOTDIR')) {
            $candidateFiles = [
                ROOTDIR . '/includes/functions.php',
                ROOTDIR . '/includes/clientfunctions.php',
            ];

            foreach ($candidateFiles as $candidateFile) {
                if (is_file($candidateFile)) {
                    require_once $candidateFile;
                    if (function_exists('sendMessage')) {
                        break;
                    }
                }
            }
        }

        if (function_exists('sendMessage')) {
            try {
                $sendMessageResult = sendMessage($templateName, $invoiceId);
                $result['sent'] = (bool) $sendMessageResult;
                $result['method'] = 'sendMessage';
                $result['details']['returnValue'] = $sendMessageResult;

                if ($result['sent']) {
                    return $result;
                }

                $result['error'] = 'sendMessage returned false';
            } catch (\Throwable $e) {
                $result['method'] = 'sendMessage';
                $result['error'] = $e->getMessage();
            }
        }

        try {
            $adminUser = Capsule::table('tbladmins')
                ->where('disabled', 0)
                ->orderBy('id', 'asc')
                ->value('username');

            $result['details']['adminUser'] = $adminUser;

            if (!$adminUser) {
                if ($result['error'] === null) {
                    $result['error'] = 'No active admin found for SendEmail fallback';
                }
                return $result;
            }

            $emailResult = localAPI('SendEmail', [
                'messagename' => $templateName,
                'id' => $invoiceId,
            ], $adminUser);

            $result['sent'] = (($emailResult['result'] ?? '') === 'success');
            $result['method'] = 'localAPI';
            $result['details']['localApiResult'] = $emailResult;

            if (!$result['sent']) {
                $result['error'] = $emailResult['message'] ?? 'localAPI SendEmail failed';
            }
        } catch (\Throwable $e) {
            $result['method'] = 'localAPI';
            $result['error'] = $e->getMessage();
        }

        return $result;
    }
}
