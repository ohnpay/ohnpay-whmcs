<?php

/**
 * OhnPay payment gateway for WHMCS. Keys are not set here but in the addon
 * module "OhnPay", under Addons.
 */

declare(strict_types=1);

use OhnPay\Whmcs\PayButton;
use OhnPay\Whmcs\Text;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

require_once __DIR__ . '/ohnpay/autoload.php';

/** @return array<string, mixed> */
function ohnpay_MetaData(): array
{
    return [
        'DisplayName' => 'OhnPay',
        'APIVersion' => '1.1',
        'DisableLocalCreditCardInput' => true,
        'TokenisedStorage' => false,
    ];
}

/** @return array<string, array<string, mixed>> */
function ohnpay_config(): array
{
    return [
        'FriendlyName' => [
            'Type' => 'System',
            'Value' => 'OhnPay (โอนเงิน / พร้อมเพย์)',
        ],
        'paymentMode' => [
            'FriendlyName' => 'Mode',
            'Type' => 'dropdown',
            'Options' => [
                'test' => 'Sandbox: only admins see the button, no real money',
                'live' => 'Live',
            ],
            'Default' => 'test',
            'Description' => 'Connect the mode first in Addons > OhnPay.',
        ],
        'checkoutStyle' => [
            'FriendlyName' => 'Checkout',
            'Type' => 'dropdown',
            'Options' => [
                'redirect' => 'Redirect: the customer goes to the OhnPay page and comes back',
                'modal' => 'Modal: it opens over the invoice',
                'inline' => 'Inline: it opens inside the invoice',
            ],
            'Default' => 'redirect',
            'Description' => 'Modal and Inline work on a connected site. With keys typed by hand, add this site to Allowed origins in the OhnPay dashboard first. Where they cannot open, the customer goes to the OhnPay page.',
        ],
        'paymentMinutes' => [
            'FriendlyName' => 'Time to pay (minutes)',
            'Type' => 'text',
            'Size' => '5',
            'Default' => '15',
            'Description' => 'Between 5 and 1440. After it ends the customer can start again.',
        ],
    ];
}

/**
 * The button on an unpaid invoice.
 *
 * @param array<string, mixed> $params
 */
function ohnpay_link($params): string
{
    Text::useCustomerLanguage($_SESSION['Language'] ?? null);

    return PayButton::html((int) $params['invoiceid'], !empty($_SESSION['adminid']));
}
