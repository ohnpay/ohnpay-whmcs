<?php

declare(strict_types=1);

namespace OhnPay\Whmcs;

/** Baht amounts. Compared in satang, so no float decides whether an invoice is paid. */
final class Money
{
    /** @param string $amount A decimal such as `1500.00`, as the database or OhnPay writes it. */
    public static function toSatang(string $amount): int
    {
        return (int) round((float) $amount * 100);
    }

    /** As OhnPay writes amounts: `1500.00`. */
    public static function toText(int $satang): string
    {
        return sprintf('%d.%02d', intdiv($satang, 100), $satang % 100);
    }
}
