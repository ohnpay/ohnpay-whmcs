<?php

declare(strict_types=1);

namespace OhnPay\Whmcs;

/** What a customer sees on an unpaid invoice. Showing it makes no OhnPay Order: pressing it does. */
final class PayButton
{
    /** @param bool $isAdmin Whether an admin of this WHMCS is signed in, in the same browser. */
    public static function html(int $invoiceId, bool $isAdmin): string
    {
        if (!Plugin::isAddonActive()) {
            return self::message(Text::get('pay_unavailable'));
        }

        $mode = Settings::mode();
        // A test slip would pay a real invoice and turn its services on, so customers never get this button.
        if ($mode === Settings::TEST && !$isAdmin) {
            return self::message(Text::get('pay_unavailable'));
        }

        $attempt = Attempts::latest($invoiceId);
        if ($attempt !== null && self::isWithShop($attempt)) {
            return self::message(Text::get('pay_received'));
        }

        $invoice = Invoice::find($invoiceId);
        if ($invoice === null || !self::canPay($invoice, $mode)) {
            return self::message(Text::get('pay_unavailable'));
        }

        $formId = 'ohnpay-pay-' . $invoiceId;

        return '<form method="post" id="' . $formId . '" action="' . Text::escape(Site::callbackUrl('pay')) . '">'
            . '<input type="hidden" name="invoice" value="' . $invoiceId . '">'
            . '<input type="hidden" name="token" value="' . PayToken::make($invoiceId, $mode) . '">'
            . '<button type="submit" class="btn btn-success">' . Text::escape(Text::get('pay_button')) . '</button>'
            . ($mode === Settings::TEST ? self::message(Text::get('pay_test_mode')) : '')
            . '</form>'
            . self::embed($formId);
    }

    /** What opens the checkout in the invoice instead, where the shop chose that. */
    private static function embed(string $formId): string
    {
        $style = Settings::checkoutStyle();
        if ($style === Settings::REDIRECT) {
            return '';
        }

        // Printed rather than linked: some servers do not serve files from the modules folder.
        $script = (string) file_get_contents(dirname(__DIR__) . '/assets/checkout.js');
        $settings = (string) json_encode([
            'formId' => $formId,
            'mode' => $style,
            'locale' => Text::htmlLang(),
        ], JSON_HEX_TAG | JSON_HEX_AMP);

        return '<p id="' . $formId . '-message" role="alert"></p>'
            . '<div id="' . $formId . '-frame" hidden></div>'
            . "<script>(function () {\n{$script}\nohnpayCheckout({$settings});\n})();</script>";
    }

    /** Whether the customer's money arrived and the shop still has to decide about it. */
    private static function isWithShop(Attempt $attempt): bool
    {
        return $attempt->status === 'REVIEW'
            || ($attempt->status === 'PAID' && !Ledger::has((string) $attempt->transactionId));
    }

    /** When OhnPay cannot be asked the button stays: the reason may be over once the customer presses it. */
    private static function canPay(Invoice $invoice, string $mode): bool
    {
        if (!$invoice->isPayable() || $invoice->currency !== 'THB' || !Credentials::canCall($mode)) {
            return false;
        }

        $check = Api::check($mode);
        $options = $check['options'];
        if ($options === null) {
            return !$check['isRefused'];
        }

        return ($options['acceptingOrders'] ?? false) === true
            && ($options['payOptions'] ?? []) !== []
            && $invoice->balance >= Money::toSatang((string) $options['limits']['minTotalAmount'])
            && $invoice->balance <= Money::toSatang((string) $options['limits']['maxTotalAmount']);
    }

    private static function message(string $text): string
    {
        return '<p class="ohnpay-message">' . Text::escape($text) . '</p>';
    }
}
