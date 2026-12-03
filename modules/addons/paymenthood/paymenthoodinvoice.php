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
 * All of it runs under the invoice's lock: the invoice, its binding to a payment (its custom fields) and its notes are
 * read and written inside it. Every answer of WHMCS is checked: a step that did not go through leaves the payment not
 * processed, and its event is sent again.
 *
 * An invoice is bound to the PaymentHood app it records (paymenthood_app_id), which a payment's start writes (bindApp()):
 * another app's payment changes nothing of it. A refund changes an invoice only where WHMCS recorded the capture of the
 * refunded payment: by its id, or, for a capture recorded before the store moved to the merchant API's version 2 (under
 * the number version 1 gave its payment), by the invoice's reference, which every payment acted on here names.
 */
final class PaymentHoodInvoice
{
    /** Where a payment's state comes from, as the module log names it. */
    const SOURCE_RETURN = 'browser return (GET)';
    const SOURCE_EVENT = 'event (POST)';
    const SOURCE_CRON = 'renewal cron';

    /** The page the customer's return shows: viewinvoice.php's flag. */
    const OUTCOME_PAID = 'paymentsuccess';
    const OUTCOME_REFUNDED = 'paymentcancelled';
    const OUTCOME_FAILED = 'paymentfailed';
    const OUTCOME_PENDING = 'paymentpending';

    /** The invoice's note of its refund, written once. */
    private const REFUND_NOTE = 'Payment refunded via PaymentHood';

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
     * Applies a payment's state to its invoice.
     *
     * @param array $payment PaymentHoodV2::view()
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

    /** The reference a refund started from WHMCS has (paymenthood_refundV2()): WHMCS books such a refund itself. */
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
     * @param array[] $refunds The payment's refunds (PaymentHoodV2::refunds()).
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
            $latest = max($latest, $time !== '' ? (int) PaymentHoodV2::utcTime($time) : 0);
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
     * Binds the invoice to the v2 app a payment of it is opened or charged in, before its customer can pay it: that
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

        // Another request works on the invoice (the event and the customer's return usually come together), or the lock
        // is not to be had now: nothing is done, and a later callback applies the payment.
        if (!PaymentHoodHandler::acquireInvoiceLock($invoiceId)) {
            PaymentHoodHandler::safeLogModuleCall('callback_invoice_lock_not_taken', ['invoiceId' => $invoiceId, 'source' => $source], [
                '_result' => 'The invoice is not changed now; a later callback applies the payment.',
            ]);

            return self::result(false, self::OUTCOME_PENDING);
        }

        try {
            return self::applyLocked($invoiceId, $appId, $payment, $source);
        } finally {
            PaymentHoodHandler::releaseInvoiceLock($invoiceId);
        }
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

        // A refund changes an invoice only where WHMCS recorded the refunded payment's capture: never one paid otherwise.
        if ($state === 'Refunded' && !self::isCaptureRecorded($invoiceId, $paymentId)) {
            PaymentHoodHandler::safeLogModuleCall('callback_refund_without_capture', [
                'invoiceId' => $invoiceId,
                'paymentId' => $paymentId,
            ], [
                '_result' => 'WHMCS recorded no capture of this payment on the invoice: its refund changes nothing of it.',
            ]);

            return self::result(true, self::OUTCOME_PENDING);
        }

        // A number is a payment version 1 recorded: the invoice's payment is then the one of its reference, whatever its id.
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
            'provider' => $provider !== '' ? $provider : null,
            'recordedPaymentId' => $recordedPaymentId !== '' ? $recordedPaymentId : null,
        ]);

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
            $failed = self::applyFailed($invoiceId, $payment, $source);
            return self::result($failed['processed'] && $processed, $failed['outcome']);
        }

        // On its way, held for review or disputed: nothing changes yet.
        if ($source !== self::SOURCE_RETURN) {
            self::logTransaction($payment['raw'], 'Pending');
        }

        return self::result(self::reviewBookedRefunds($invoiceId, $appId, $paymentId) && $processed, self::OUTCOME_PENDING);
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
        } elseif (self::isRecordedByV1Number($invoiceId, $amount)) {
            // Recorded before the store moved to version 2, under the number version 1 gave it: read now by its id, it is
            // the same payment.
            PaymentHoodHandler::safeLogModuleCall('callback_captured_recorded_by_v1', [
                'invoiceId' => $invoiceId,
                'transactionId' => $paymentId,
                'source' => $source,
            ], [
                '_result' => 'The invoice has a PaymentHood capture of this amount recorded by version 1: not recorded again.',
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
     * Refunded: the invoice marked Refunded, its notes kept with the refund below them, and a refund made outside WHMCS
     * booked in its ledger. applyLocked() let only a payment whose capture WHMCS recorded come here.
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

        $update = [];
        if ($invoice['status'] !== 'Refunded') {
            $update['status'] = 'Refunded';
        }
        $notes = trim(is_string($invoice['notes'] ?? null) ? $invoice['notes'] : '');
        if (stripos($notes, self::REFUND_NOTE) === false) {
            $update['notes'] = $notes !== '' ? $notes . "\n" . self::REFUND_NOTE : self::REFUND_NOTE;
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
        if (PaymentHoodV2::moneyValue($payment['raw']['refundedAmount'] ?? null) <= 0) {
            return true;
        }

        $paymentId = (string) $payment['paymentId'];
        $refunds = PaymentHoodV2::refunds($appId, PaymentHoodV2::appKey($appId), $paymentId);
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

        // A refund booked before the store moved to version 2 (WHMCS's own, its transaction named by version 1's answer), or
        // one an admin added by hand, is in the ledger under an id no refund of this list has. Each such outgoing row stands
        // for one refund, the oldest first, whatever its amount: version 1 refunded a payment whole, while WHMCS booked what
        // the admin had typed. That refund is not booked a second time; an amount that differs is logged for an admin. A row
        // under a v2 refund's id is that refund's, another payment's of the invoice, and stands for none of these. A
        // database error is let out: the payment is applied again later.
        usort($refunds, function (array $a, array $b): int {
            return (int) PaymentHoodV2::utcTime($a['createTime'] ?? null) <=> (int) PaymentHoodV2::utcTime($b['createTime'] ?? null);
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
            if (!in_array((string) $row->transid, $listedIds, true) && !PaymentHoodV2::isShortId((string) $row->transid)) {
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
                $made = PaymentHoodV2::utcTime($refund['createTime'] ?? null);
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
                $differs = round(abs((float) $row->amountout - PaymentHoodV2::moneyValue($amount)), 2) >= 0.01
                    || strtoupper(trim((string) ($amount['currency'] ?? ''))) !== $invoiceCurrency;
                PaymentHoodHandler::safeLogModuleCall('callback_refund_booked_before', [
                    'invoiceId' => $invoiceId,
                    '_note' => $differs ? "ATTENTION: refund $refundId of invoice #$invoiceId is taken as the one WHMCS booked before the store moved to version 2 ({$row->transid}), whose amount or currency differs: check the invoice's transactions." : null,
                ], [
                    'refundId' => $refundId,
                    'bookedAs' => (string) $row->transid,
                    'bookedAmount' => (string) $row->amountout,
                    'refundAmount' => $amount['value'] ?? null,
                    '_result' => 'A transaction booked before the move stands for this refund: not booked again.',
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
                'amountout' => PaymentHoodV2::money(PaymentHoodV2::moneyValue($amount)),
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

    /** The invoice's ledger row of the payment's capture: by its id, else one version 1 recorded (its number); 0 for none. */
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
     * @param array[] $refunds The payment's refunds (PaymentHoodV2::refunds()).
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

        $refunds = PaymentHoodV2::refunds($appId, PaymentHoodV2::appKey($appId), $paymentId);
        $invoice = $refunds !== null ? self::readInvoice($invoiceId) : null;
        return $invoice !== null && self::noteFailedBookings($invoiceId, $invoice, $refunds);
    }

    /**
     * Failed: a renewal's invoice stays unpaid, and its customer is mailed once per payment (unless the payment expired
     * unused); a new order's invoice is cancelled, and its pending orders only once the invoice is. An invoice whose
     * status, or kind, could not be read is never cancelled; one that is cancelled already (a redelivery) still has its
     * pending orders cancelled.
     */
    private static function applyFailed(int $invoiceId, array $payment, string $source): array
    {
        // Read again: the notes just changed.
        $invoice = self::readInvoice($invoiceId);
        if ($invoice === null) {
            return self::result(false, self::OUTCOME_PENDING);
        }

        $status = $invoice['status'];
        if ($status === 'Paid' || $status === 'Refunded') {
            PaymentHoodHandler::safeLogModuleCall('callback_failed_duplicate_skipped', [
                'invoiceId' => $invoiceId,
                'source' => $source,
            ], [
                'currentStatus' => $status,
                '_result' => "Invoice #$invoiceId is $status: a failed payment changes nothing of it.",
            ]);
            return self::result(true, self::OUTCOME_FAILED);
        }

        if ($status === 'Cancelled') {
            return self::result(self::changePendingOrders($invoiceId, 'CancelOrder'), self::OUTCOME_FAILED);
        }

        if ($source !== self::SOURCE_RETURN) {
            self::logTransaction($payment['raw'], 'Failed');
        }

        // A database error lets out of here: an invoice whose kind is not known is not cancelled.
        if (self::isRecurringRenewalInvoice($invoiceId)) {
            return self::result(self::mailFailedRenewalOnce($invoiceId, $payment, $invoice), self::OUTCOME_FAILED);
        }

        // A new order's failure is final: its invoice is cancelled, its notes kept with the reason below them.
        $reason = !empty($payment['isUnusedExpiry']) ? 'Payment expired unused via PaymentHood' : 'Payment failed via PaymentHood';
        $notes = trim(is_string($invoice['notes'] ?? null) ? $invoice['notes'] : '');
        $cancelled = self::whmcs('UpdateInvoice', [
            'invoiceid' => $invoiceId,
            'status' => 'Cancelled',
            'notes' => $notes !== '' ? $notes . "\n" . $reason : $reason,
        ]);
        if ($cancelled === null) {
            return self::result(false, self::OUTCOME_PENDING);
        }

        $processed = self::changePendingOrders($invoiceId, 'CancelOrder');
        $emailStatus = self::sendInvoiceEmail($invoiceId, self::cancelledFailureTemplate());
        PaymentHoodHandler::safeLogModuleCall('callback_payment_failed', [
            'invoiceId' => $invoiceId,
            'transactionId' => $payment['paymentId'],
            'isRecurringRenewalInvoice' => 0,
        ], [
            'emailSent' => $emailStatus['sent'] ? 1 : 0,
            'emailMethod' => $emailStatus['method'],
            'emailError' => $emailStatus['error'],
            '_result' => 'Invoice cancelled, then its pending orders; one final mail attempted.',
        ]);

        return self::result($processed, self::OUTCOME_FAILED);
    }

    /**
     * A failed renewal's customer is mailed once per payment, as an event comes at least once: the invoice's note of the
     * payment's failure is written first, and a payment it names is not mailed of again. A mail that then fails is
     * logged, not sent twice.
     */
    private static function mailFailedRenewalOnce(int $invoiceId, array $payment, array $invoice): bool
    {
        $paymentId = (string) $payment['paymentId'];
        if (!empty($payment['isUnusedExpiry'])) {
            PaymentHoodHandler::safeLogModuleCall('callback_payment_failed', ['invoiceId' => $invoiceId, 'transactionId' => $paymentId,
                'isRecurringRenewalInvoice' => 1], ['_result' => 'Renewal invoice left Unpaid; no mail, as the payment expired unused.']);
            return true;
        }

        $note = 'PaymentHood renewal payment ' . $paymentId . ' failed.';
        $notes = trim(is_string($invoice['notes'] ?? null) ? $invoice['notes'] : '');
        if (stripos($notes, $note) !== false) {
            return true;
        }

        if (self::whmcs('UpdateInvoice', ['invoiceid' => $invoiceId, 'notes' => $notes !== '' ? $notes . "\n" . $note : $note]) === null) {
            return false;
        }

        $emailStatus = self::sendInvoiceEmail($invoiceId, self::recurringFailureTemplate());
        PaymentHoodHandler::safeLogModuleCall('callback_payment_failed', [
            'invoiceId' => $invoiceId,
            'transactionId' => $paymentId,
            'isRecurringRenewalInvoice' => 1,
        ], [
            'emailSent' => $emailStatus['sent'] ? 1 : 0,
            'emailMethod' => $emailStatus['method'],
            'emailError' => $emailStatus['error'],
            '_result' => 'Renewal invoice left Unpaid for a retry; its customer mailed once for this payment; no order changed.',
        ]);

        return true;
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

    /** Whether WHMCS recorded the payment's capture on the invoice: by its id, or a capture version 1 recorded (its number). */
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
     * its captured amount and currency, a capture of that amount recorded before the store moved to version 2, under the
     * number version 1 gave it. A database error is let out.
     *
     * @param array $payment PaymentHoodV2::view()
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
            && self::isRecordedByV1Number($invoiceId, $captured);
    }

    /** Whether version 1 recorded a capture of this amount on the invoice, under its number. */
    private static function isRecordedByV1Number(int $invoiceId, $amount): bool
    {
        foreach (self::captures($invoiceId) as $capture) {
            if (ctype_digit((string) $capture->transid) && round((float) $capture->amountin, 2) === round((float) $amount, 2)) {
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
     * Whether the invoice is a renewal: one of a hosting service that recurs, Active or Suspended (a new subscription's
     * is Pending), due when the service is. A database error is let out: an invoice whose kind is not known is not
     * cancelled.
     */
    private static function isRecurringRenewalInvoice(int $invoiceId): bool
    {
        $dueDate = (string) Capsule::table('tblinvoices')->where('id', $invoiceId)->value('duedate');
        $serviceIds = Capsule::table('tblinvoiceitems')->where('invoiceid', $invoiceId)->where('type', 'Hosting')->pluck('relid');
        foreach ($serviceIds as $serviceId) {
            $service = Capsule::table('tblhosting')->where('id', $serviceId)->first();
            if ($service !== null
                && !in_array((string) ($service->billingcycle ?? ''), ['One Time', 'Free', ''], true)
                && !in_array((string) ($service->domainstatus ?? ''), ['Pending', ''], true)
                && $dueDate !== '' && (string) ($service->nextduedate ?? '') === $dueDate) {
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
