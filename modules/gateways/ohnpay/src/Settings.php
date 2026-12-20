<?php

declare(strict_types=1);

namespace OhnPay\Whmcs;

use WHMCS\Database\Capsule;

/** The gateway's settings, as saved in WHMCS's Payment Gateways page. */
final class Settings
{
    public const LIVE = 'live';
    public const TEST = 'test';

    public const MODES = [self::LIVE, self::TEST];

    /** How the customer sees OhnPay's checkout. */
    public const REDIRECT = 'redirect';
    public const MODAL = 'modal';
    public const INLINE = 'inline';

    private const DEFAULT_PAYMENT_MINUTES = 15;

    /** Whether the shop turned the gateway on. */
    public static function isGatewayActive(): bool
    {
        return self::get('type') !== '';
    }

    /** The mode new payments use. An earlier payment keeps the mode it was made in. */
    public static function mode(): string
    {
        return self::get('paymentMode') === self::LIVE ? self::LIVE : self::TEST;
    }

    /** What OhnPay calls the mode, the same in every language. */
    public static function label(string $mode): string
    {
        return $mode === self::LIVE ? 'Live' : 'Sandbox';
    }

    /** Redirect unless the shop chose otherwise: it needs nothing of the site or the browser. */
    public static function checkoutStyle(): string
    {
        $style = self::get('checkoutStyle');

        return in_array($style, [self::MODAL, self::INLINE], true) ? $style : self::REDIRECT;
    }

    /** How long a customer has to transfer, in seconds. */
    public static function paymentSeconds(): int
    {
        $minutes = (int) self::get('paymentMinutes');

        return min(1440, max(5, $minutes ?: self::DEFAULT_PAYMENT_MINUTES)) * 60;
    }

    private static function get(string $setting): string
    {
        return (string) Capsule::table('tblpaymentgateways')
            ->where('gateway', Plugin::GATEWAY)
            ->where('setting', $setting)
            ->value('value');
    }
}
