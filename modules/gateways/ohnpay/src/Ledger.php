<?php

declare(strict_types=1);

namespace OhnPay\Whmcs;

use WHMCS\Database\Capsule;

/** Records money in WHMCS. Recording what covers an invoice makes WHMCS turn its services on. */
final class Ledger
{
    /** The invoice being recorded now: what WHMCS does to it meanwhile needs no answer to OhnPay. */
    private static ?int $recording = null;

    public static function isRecording(int $invoiceId): bool
    {
        return self::$recording === $invoiceId;
    }

    /** What the invoice received so far, less what was given back, in satang. */
    public static function received(int $invoiceId): int
    {
        $satang = 0;
        foreach (Capsule::table('tblaccounts')->where('invoiceid', $invoiceId)->get(['amountin', 'amountout']) as $row) {
            $satang += Money::toSatang((string) $row->amountin) - Money::toSatang((string) $row->amountout);
        }

        return $satang;
    }

    public static function has(string $transactionId): bool
    {
        return Capsule::table('tblaccounts')->where('transid', $transactionId)->exists();
    }

    /**
     * Whether the money arrived, was not recorded, and the shop has not dealt with
     * it yet. Until then the customer must not pay again.
     */
    public static function isWaiting(Attempt $attempt): bool
    {
        return $attempt->status === 'PAID'
            && $attempt->attention !== null
            && !self::has((string) $attempt->transactionId);
    }

    /**
     * Record a payment once. The caller holds the invoice's lock.
     *
     * @throws \RuntimeException when WHMCS did not record it; try again later.
     */
    public static function record(Attempt $attempt): void
    {
        $transactionId = (string) $attempt->transactionId;
        self::loadFunctions();

        self::$recording = $attempt->invoiceId;
        try {
            addInvoicePayment($attempt->invoiceId, $transactionId, $attempt->amount, '0.00', Plugin::GATEWAY);
        } finally {
            self::$recording = null;
        }

        // WHMCS does not document how addInvoicePayment reports a failure, so look for the money.
        if (!self::has($transactionId)) {
            throw new \RuntimeException("WHMCS did not record the payment of invoice {$attempt->invoiceId}");
        }

        logTransaction('OhnPay', [
            'invoiceId' => $attempt->invoiceId,
            'transactionId' => $transactionId,
            'orderId' => $attempt->orderId,
            'amount' => $attempt->amount,
            'mode' => Settings::label($attempt->mode),
        ], 'Successful');
    }

    /** The cron and the pages that show no invoice do not load these. */
    private static function loadFunctions(): void
    {
        if (!function_exists('logTransaction')) {
            require_once ROOTDIR . '/includes/gatewayfunctions.php';
        }
        if (!function_exists('addInvoicePayment')) {
            require_once ROOTDIR . '/includes/invoicefunctions.php';
        }
    }
}
