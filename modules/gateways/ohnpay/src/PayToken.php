<?php

declare(strict_types=1);

namespace OhnPay\Whmcs;

/**
 * Proves that a request about an invoice comes from a page or a redirect this
 * site made, for customers who are not signed in, such as from an invoice email.
 * It opens nothing but the payment page of that one invoice.
 */
final class PayToken
{
    public static function make(int $invoiceId, string $mode): string
    {
        return hash_hmac('sha256', "pay|{$invoiceId}|{$mode}", Store::secret());
    }

    public static function isValid(string $token, int $invoiceId, string $mode): bool
    {
        return hash_equals(self::make($invoiceId, $mode), $token);
    }
}
