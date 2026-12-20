<?php

declare(strict_types=1);

namespace OhnPay\Whmcs;

use WHMCS\Database\Capsule;

/** The names WHMCS knows this plugin by. */
final class Plugin
{
    public const VERSION = '0.1.0';

    /** The payment gateway module. */
    public const GATEWAY = 'ohnpay';

    /** The addon module. Not `ohnpay` too: WHMCS would want two functions called `ohnpay_config`. */
    public const ADDON = 'ohnpay_connect';

    /** Whether the addon is activated: it has the tables, the keys and the scheduled check. */
    public static function isAddonActive(): bool
    {
        return Capsule::table('tbladdonmodules')->where('module', self::ADDON)->exists();
    }
}
