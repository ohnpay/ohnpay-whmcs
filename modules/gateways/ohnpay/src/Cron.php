<?php

declare(strict_types=1);

namespace OhnPay\Whmcs;

use OhnPay\Exception\ConnectionException;
use OhnPay\Exception\OhnPayException;

/** Reads open payments on each run of WHMCS's cron, for a webhook that never arrives. */
final class Cron
{
    private const PAYMENTS_PER_RUN = 50;

    /** WHMCS's own work waits for this. */
    private const MAX_SECONDS = 60;

    public static function run(): void
    {
        $startedAt = time();
        $done = [];

        foreach (Attempts::due(self::PAYMENTS_PER_RUN) as $attempt) {
            if (time() - $startedAt > self::MAX_SECONDS) {
                return;
            }
            // One read covers every open payment of an invoice.
            if (isset($done[$attempt->invoiceId])) {
                continue;
            }
            $done[$attempt->invoiceId] = true;

            try {
                PaymentSync::run($attempt->invoiceId);
            } catch (OhnPayException | \RuntimeException $error) {
                Log::failure("Could not check invoice {$attempt->invoiceId}", $error);

                // OhnPay cannot be reached at all: each of the others would wait for nothing.
                if ($error instanceof ConnectionException) {
                    return;
                }
            }
        }
    }
}
