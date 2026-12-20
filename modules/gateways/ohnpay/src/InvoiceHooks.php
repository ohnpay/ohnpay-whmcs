<?php

declare(strict_types=1);

namespace OhnPay\Whmcs;

use OhnPay\Exception\OhnPayException;

/** What the plugin does when WHMCS, the shop or the customer settles an invoice in another way. */
final class InvoiceHooks
{
    /**
     * Close the invoice's payment page, so the customer does not pay for nothing.
     * If OhnPay refuses because they just attached a slip, the payment is still
     * watched and the shop hears of it.
     */
    public static function closePayment(int $invoiceId): void
    {
        // The invoice was paid with OhnPay, which closed the page itself.
        if (Ledger::isRecording($invoiceId)) {
            return;
        }

        foreach (Attempts::ofInvoice($invoiceId) as $attempt) {
            if ($attempt->status !== 'PENDING' || !Credentials::canCall($attempt->mode)) {
                continue;
            }

            try {
                InvoiceLock::run($invoiceId, 2, static function () use ($attempt): void {
                    Api::quickClient($attempt->mode)->orders->cancel((string) $attempt->transactionId);
                    $attempt->status = 'CANCELLED';
                    Attempts::save($attempt);
                });
            } catch (OhnPayException | \RuntimeException $error) {
                Log::failure("The payment page of invoice {$invoiceId} could not be closed, so the customer may still pay it", $error);
            }
        }
    }
}
