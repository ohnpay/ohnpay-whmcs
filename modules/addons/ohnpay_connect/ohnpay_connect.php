<?php

/**
 * The addon half of OhnPay for WHMCS: connects this site to an OhnPay store,
 * shows whether it works and lists payments a person must look at. The gateway
 * half is modules/gateways/ohnpay.php.
 */

declare(strict_types=1);

use OhnPay\Whmcs\AdminPage;
use OhnPay\Whmcs\Plugin;
use OhnPay\Whmcs\Schema;
use OhnPay\Whmcs\Site;
use OhnPay\Whmcs\Text;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

require_once __DIR__ . '/../../gateways/ohnpay/autoload.php';

/** @return array<string, mixed> */
function ohnpay_connect_config(): array
{
    return [
        'name' => 'OhnPay',
        'description' => 'Connects this WHMCS to an OhnPay store. Use it with the OhnPay payment gateway.',
        'version' => Plugin::VERSION,
        'author' => 'OhnPay',
        'fields' => [],
    ];
}

/** @return array{status: string, description: string} */
function ohnpay_connect_activate(): array
{
    try {
        Schema::install();
    } catch (\Throwable $error) {
        return ['status' => 'error', 'description' => 'Could not create the tables: ' . $error->getMessage()];
    }

    return ['status' => 'success', 'description' => 'Open Addons > OhnPay to connect your store.'];
}

/**
 * Keeps the tables and the keys: payments may still be open, and WHMCS has no
 * other way to turn an addon off for a moment.
 *
 * @return array{status: string, description: string}
 */
function ohnpay_connect_deactivate(): array
{
    return [
        'status' => 'info',
        'description' => 'Customers can no longer pay with OhnPay. The saved keys and payments were kept. To end the connection, activate the addon again and press Disconnect.',
    ];
}

/** @param array<string, mixed> $vars */
function ohnpay_connect_output($vars): void
{
    Text::useAdminLanguage((int) ($_SESSION['adminid'] ?? 0));

    // The scheme comes from the System URL: behind a proxy PHP may see http on an https site.
    $scheme = (string) parse_url(Site::origin(), PHP_URL_SCHEME);
    $pageUrl = "{$scheme}://{$_SERVER['HTTP_HOST']}{$_SERVER['SCRIPT_NAME']}?module=" . Plugin::ADDON;

    $next = AdminPage::act($_GET, $_POST, $_SESSION, $pageUrl);
    if ($next === null) {
        echo AdminPage::html($_SESSION, $pageUrl);

        return;
    }

    if (!headers_sent()) {
        header('Cache-Control: no-store');
        header('Location: ' . $next, true, 303);
        exit;
    }

    echo '<a class="btn btn-primary" href="' . Text::escape($next) . '">' . Text::escape(Text::get('continue')) . '</a>';
}
