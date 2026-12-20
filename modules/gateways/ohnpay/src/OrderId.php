<?php

declare(strict_types=1);

namespace OhnPay\Whmcs;

/**
 * The `orderId` sent to OhnPay: `WH-{site}-{invoice}-{attempt}`, such as
 * `WH-3f9a1c-1001-1`. It must be unique in the whole store, and two sites that
 * share one API key both have an invoice 1001, so the site is part of it.
 */
final class OrderId
{
    public static function make(int $invoiceId, int $attemptNumber): string
    {
        return sprintf('WH-%s-%d-%d', substr(md5(Site::address()), 0, 6), $invoiceId, $attemptNumber);
    }
}
