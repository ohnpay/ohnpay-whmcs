<?php

/** WHMCS loads this file on every page, so it only says what to call. */

declare(strict_types=1);

use OhnPay\Whmcs\Cron;
use OhnPay\Whmcs\InvoiceHooks;
use OhnPay\Whmcs\Log;
use OhnPay\Whmcs\Plugin;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

// An upload that stopped half way must not take the whole WHMCS down.
if (!is_file(__DIR__ . '/../../gateways/ohnpay/autoload.php')) {
    return;
}

require_once __DIR__ . '/../../gateways/ohnpay/autoload.php';

/** Run our part of a hook. WHMCS's own work goes on whatever happens in it. */
$safely = static function (callable $work): void {
    try {
        $work();
    } catch (\Throwable $error) {
        Log::failure('A hook failed', $error);
    }
};

$closePayment = static function (array $vars) use ($safely): void {
    $safely(static function () use ($vars): void {
        InvoiceHooks::closePayment((int) $vars['invoiceid']);
    });
};

add_hook('InvoiceCancelled', 1, $closePayment);
add_hook('InvoicePaid', 1, $closePayment);
add_hook('InvoiceChangeGateway', 1, static function (array $vars) use ($closePayment): void {
    if ($vars['paymentmethod'] !== Plugin::GATEWAY) {
        $closePayment($vars);
    }
});

// Each run of the cron. Before the daily work too, or it could suspend a service that was just paid for.
foreach (['PreCronJob', 'AfterCronJob'] as $hook) {
    add_hook($hook, 1, static function () use ($safely): void {
        $safely([Cron::class, 'run']);
    });
}
