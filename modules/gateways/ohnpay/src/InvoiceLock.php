<?php

declare(strict_types=1);

namespace OhnPay\Whmcs;

use WHMCS\Database\Capsule;

/**
 * One request at a time works on an invoice's payment: the webhook, the customer
 * coming back and the cron often arrive in the same second.
 */
final class InvoiceLock
{
    /**
     * @template T
     *
     * @param callable(): T $work Reads the invoice and its attempts itself, after the lock was taken.
     *
     * @return T
     *
     * @throws BusyException when another request holds the invoice for longer than `$waitSeconds`.
     * @throws \OhnPay\Exception\OhnPayException when `$work` calls OhnPay and it fails.
     */
    public static function run(int $invoiceId, int $waitSeconds, callable $work)
    {
        // MySQL's named locks are shared by every database on the server.
        $name = 'ohnpay_' . md5(Store::secret() . $invoiceId);
        $connection = Capsule::connection();

        $answer = (array) $connection->selectOne('SELECT GET_LOCK(?, ?) AS locked', [$name, $waitSeconds], false);
        if ((string) ($answer['locked'] ?? '') !== '1') {
            throw new BusyException("Invoice {$invoiceId} is being updated");
        }

        try {
            return $work();
        } finally {
            $connection->selectOne('SELECT RELEASE_LOCK(?) AS released', [$name], false);
        }
    }
}
