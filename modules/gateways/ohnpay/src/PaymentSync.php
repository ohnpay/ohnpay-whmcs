<?php

declare(strict_types=1);

namespace OhnPay\Whmcs;

use OhnPay\Client;
use OhnPay\Exception\ApiException;

/**
 * Brings a WHMCS invoice in line with what OhnPay says. The status always comes
 * from reading the OhnPay Order with the store's key, never from a webhook body
 * or a URL. Running it twice changes nothing the second time.
 */
final class PaymentSync
{
    /** The Transfer deadline plus OhnPay's 10-minute Grace period, and a little for its worker. */
    private const ENDS_AFTER_DEADLINE = 900;

    /** A slip may wait in REVIEW for the shop for days; after this it is the shop's to settle. */
    private const GIVE_UP_AFTER = 30 * 86400;

    /**
     * Read every open attempt of the invoice and apply what changed.
     *
     * @throws \OhnPay\Exception\OhnPayException when OhnPay could not be read; try again later.
     * @throws \RuntimeException when WHMCS could not record a payment, or is busy with it.
     */
    public static function run(int $invoiceId): void
    {
        InvoiceLock::run($invoiceId, 2, static function () use ($invoiceId): void {
            foreach (Attempts::ofInvoice($invoiceId) as $attempt) {
                if (!$attempt->isOpen()) {
                    continue;
                }

                // First, so one that fails every time does not keep the cron from the others.
                $attempt->nextCheckAt = self::nextCheck($attempt);
                Attempts::save($attempt);

                // Without its keys an attempt of the other mode cannot be read; keep it for when they are back.
                if (!Credentials::canCall($attempt->mode)) {
                    continue;
                }

                $remote = self::read($attempt, Api::quickClient($attempt->mode));
                if ($remote !== null) {
                    self::apply($attempt, $remote);
                }
                Attempts::save($attempt);
            }
        });
    }

    /**
     * The OhnPay Order of an attempt, or null when the key saved now cannot see it:
     * the site connected to another store since, or with the button instead of keys
     * typed by hand. The attempt is then closed here, or the customer could never
     * pay again. The caller saves the attempt.
     *
     * @return array<string, mixed>|null
     *
     * @throws \OhnPay\Exception\OhnPayException when OhnPay could not be read.
     */
    public static function read(Attempt $attempt, Client $client): ?array
    {
        try {
            return $client->orders->retrieve((string) $attempt->transactionId);
        } catch (ApiException $error) {
            if ($error->getErrorCode() !== 'ORDER_NOT_FOUND') {
                throw $error;
            }
        }

        $attempt->status = Attempt::OUT_OF_REACH;
        Attention::raise($attempt, Attention::OUT_OF_REACH);

        return null;
    }

    /**
     * Apply one OhnPay Order. The caller holds the invoice's lock and saves the attempt.
     *
     * @param array<string, mixed> $remote
     */
    public static function apply(Attempt $attempt, array $remote): void
    {
        $status = (string) $remote['status'];
        if ($status === $attempt->status) {
            return;
        }

        if (!self::isSamePayment($attempt, $remote)) {
            Attention::raise($attempt, Attention::MISMATCH);
        } elseif ($status === 'PAID') {
            self::paid($attempt);
        } elseif ($status === 'REVIEW') {
            Attention::raise($attempt, Attention::REVIEW);
        }

        // Last, so a change that throws is tried again by the next webhook or check.
        $attempt->status = $status;
    }

    /** Report money the store gave back through OhnPay. WHMCS's own refund stays the shop's decision. */
    public static function noteRefund(Attempt $attempt, string $refundedAmount): void
    {
        if ($refundedAmount === $attempt->refunded || $refundedAmount === '0.00') {
            return;
        }

        $attempt->refunded = $refundedAmount;
        Attention::raise($attempt, Attention::REFUNDED);
    }

    /** When the cron should read the attempt again, or null when it no longer should. */
    public static function nextCheck(Attempt $attempt): ?int
    {
        $sinceDeadline = time() - $attempt->expiresAt;
        if ($sinceDeadline > self::GIVE_UP_AFTER) {
            return null;
        }

        // A little under 5 minutes, or a cron of every 5 minutes would skip each second run.
        return time() + ($sinceDeadline < self::ENDS_AFTER_DEADLINE ? 240 : 3600);
    }

    /**
     * Whether OhnPay's Order is the one this attempt asked for.
     *
     * @param array<string, mixed> $remote
     */
    private static function isSamePayment(Attempt $attempt, array $remote): bool
    {
        return $remote['orderId'] === $attempt->orderId
            && $remote['transactionId'] === $attempt->transactionId
            && $remote['totalAmount'] === $attempt->amount
            && $remote['currency'] === 'THB';
    }

    private static function paid(Attempt $attempt): void
    {
        // Recorded by a request that ended before it could save the attempt.
        if (Ledger::has((string) $attempt->transactionId)) {
            return;
        }

        $invoice = Invoice::find($attempt->invoiceId);
        if ($invoice !== null && $invoice->isPaid()) {
            Attention::raise($attempt, Attention::PAID_AGAIN);

            return;
        }
        // The money arrived, but the shop must decide: the service may be gone.
        if ($invoice === null || !$invoice->isPayable() || $invoice->currency !== 'THB') {
            Attention::raise($attempt, Attention::NOT_PAYABLE);

            return;
        }

        Ledger::record($attempt);

        // Credit, a late fee or another payment came in between. What was received is recorded as it is.
        if ($invoice->balance !== Money::toSatang($attempt->amount)) {
            Attention::raise($attempt, Attention::OTHER_BALANCE);
        }
    }
}
