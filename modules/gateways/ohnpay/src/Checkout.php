<?php

declare(strict_types=1);

namespace OhnPay\Whmcs;

use OhnPay\Exception\ApiException;
use OhnPay\Exception\ConflictException;
use OhnPay\Exception\OhnPayException;
use WHMCS\Database\Capsule;

/** Starts a payment: finds the OhnPay Order the customer can still pay, or makes a new one. */
final class Checkout
{
    /** A payment page with less time left than this is not worth sending a customer to. */
    private const MIN_SECONDS_LEFT = 120;

    private const MAX_DESCRIPTION_LENGTH = 255;

    /**
     * The URL to send the customer to: OhnPay's payment page, or the invoice when
     * it turns out to be paid already.
     *
     * @throws PaymentException with a message for the customer.
     */
    public static function start(int $invoiceId): string
    {
        try {
            return InvoiceLock::run($invoiceId, 10, static function () use ($invoiceId): string {
                return self::startLocked($invoiceId);
            });
        } catch (BusyException $error) {
            throw new PaymentException(Text::get('pay_busy'));
        } catch (OhnPayException $error) {
            Log::failure("Could not start a payment for invoice {$invoiceId}", $error);

            throw new PaymentException(Text::get(self::messageFor($error)));
        }
    }

    private static function startLocked(int $invoiceId): string
    {
        $mode = Settings::mode();

        $latest = Attempts::latest($invoiceId);
        if ($latest !== null) {
            $url = self::reuse($latest, $mode);
            if ($url !== null) {
                return $url;
            }
        }

        // Read after the earlier attempt, which may just have paid it.
        $invoice = Invoice::find($invoiceId);
        if ($invoice !== null && $invoice->isPaid()) {
            return Site::invoiceUrl($invoiceId);
        }

        // Paid at OhnPay but not settled here: never charge again.
        foreach (Attempts::ofInvoice($invoiceId) as $attempt) {
            if ($attempt->status === 'PAID' && !Ledger::has((string) $attempt->transactionId)) {
                throw new PaymentException(Text::get('pay_received'));
            }
        }

        if ($invoice === null || !$invoice->isPayable() || $invoice->currency !== 'THB') {
            throw new PaymentException(Text::get('pay_unavailable'));
        }

        return self::create($invoice, $mode);
    }

    /** The URL of an earlier attempt that still serves, or null when a new one is needed. */
    private static function reuse(Attempt $attempt, string $mode): ?string
    {
        // The shop switched modes or removed that mode's keys; the old attempt is still watched.
        if ($attempt->mode !== $mode || !$attempt->isOpen()) {
            return null;
        }

        $client = Api::client($mode);
        $remote = PaymentSync::read($attempt, $client);
        if ($remote !== null) {
            PaymentSync::apply($attempt, $remote);
        }
        Attempts::save($attempt);

        switch ($attempt->status) {
            case 'REVIEW':
                throw new PaymentException(Text::get('pay_received'));
            case 'VERIFYING':
                return (string) $attempt->paymentUrl;
            case 'PENDING':
                break;
            default:
                return null;
        }

        $invoice = Invoice::find($attempt->invoiceId);
        $isSameAmount = $invoice !== null && $invoice->isPayable() && $invoice->balance === Money::toSatang($attempt->amount);
        if ($isSameAmount && $attempt->expiresAt - time() >= self::MIN_SECONDS_LEFT && $attempt->paymentUrl !== null) {
            return $attempt->paymentUrl;
        }

        // The old page must stop taking money before another one opens. If the customer
        // just attached a slip, OhnPay refuses to cancel and they are asked to wait.
        $client->orders->cancel((string) $attempt->transactionId);
        $attempt->status = 'CANCELLED';
        Attempts::save($attempt);

        return null;
    }

    private static function create(Invoice $invoice, string $mode): string
    {
        $client = Api::client($mode);
        $amount = Money::toText($invoice->balance);
        $params = self::params($invoice, $mode, $amount, $client->payOptions->list());

        $attempt = Attempts::latest($invoice->id);
        // An attempt whose answer never came is sent again under the same `orderId`.
        if ($attempt === null || $attempt->status !== Attempt::UNSENT || $attempt->mode !== $mode) {
            $attempt = Attempts::add($invoice->id, $mode, $amount);
        }

        $attempt->amount = $amount;
        Attempts::save($attempt);

        try {
            $created = $client->orders->create(['orderId' => $attempt->orderId] + $params);
        } catch (ConflictException $error) {
            if ($error->getErrorCode() !== 'ORDER_ID_CONFLICT') {
                throw $error;
            }

            // OhnPay did get the lost request, and the invoice changed since. Close that one and make another.
            $lost = $client->orders->retrieveByOrderId($attempt->orderId);
            $client->orders->cancel((string) $lost['transactionId']);
            $attempt->transactionId = (string) $lost['transactionId'];
            $attempt->status = 'CANCELLED';
            Attempts::save($attempt);

            $attempt = Attempts::add($invoice->id, $mode, $amount);
            $created = $client->orders->create(['orderId' => $attempt->orderId] + $params);
        }

        $attempt->accept($created);
        $attempt->nextCheckAt = PaymentSync::nextCheck($attempt);
        Attempts::save($attempt);

        return (string) $attempt->paymentUrl;
    }

    /**
     * @param array<string, mixed> $payOptions
     *
     * @return array<string, mixed>
     */
    private static function params(Invoice $invoice, string $mode, string $amount, array $payOptions): array
    {
        $params = [
            'amount' => $amount,
            'description' => mb_substr(
                Text::get('order_description', $invoice->number, Site::companyName()),
                0,
                self::MAX_DESCRIPTION_LENGTH
            ),
            'customer' => self::customer($invoice->clientId),
            'metadata' => ['whmcsInvoiceId' => $invoice->id],
            'expiresIn' => Settings::paymentSeconds(),
            // Left out, OhnPay would offer a bank transfer only.
            'paymentMethods' => array_column($payOptions['payOptions'] ?? [], 'option'),
        ];

        // OhnPay takes https only, and a connected site's key only its own origin. A
        // local site does without both: the cron reads the status instead.
        $returnUrl = Site::callbackUrl('return', [
            'invoice' => $invoice->id,
            'token' => PayToken::make($invoice->id, $mode),
            'mode' => $mode,
        ]);
        if (strpos($returnUrl, 'https://') === 0 && Credentials::allowsUrl($mode, $returnUrl)) {
            $params['redirectUrl'] = $returnUrl;
        }

        $webhookUrl = Site::webhookUrl($mode);
        if ($webhookUrl !== null) {
            $params['webhookUrl'] = $webhookUrl;
        }

        return $params;
    }

    /**
     * Only details in the form OhnPay takes: a foreign phone number must not stop a payment.
     *
     * @return array<string, string>
     */
    private static function customer(int $clientId): array
    {
        $client = Capsule::table('tblclients')->where('id', $clientId)->first(['firstname', 'lastname', 'email', 'phonenumber']);
        if ($client === null) {
            return [];
        }

        // WHMCS writes +66.812345678.
        $phone = (string) preg_replace('/[\s().-]+/', '', (string) $client->phonenumber);
        $phone = (string) preg_replace('/^\+660?/', '0', $phone);
        $email = (string) $client->email;

        return array_filter([
            'name' => html_entity_decode(trim("{$client->firstname} {$client->lastname}"), ENT_QUOTES, 'UTF-8'),
            'email' => filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : '',
            'phone' => preg_match('/^0\d{8,9}$/D', $phone) === 1 ? $phone : '',
        ]);
    }

    private static function messageFor(OhnPayException $error): string
    {
        switch ($error instanceof ApiException ? $error->getErrorCode() : '') {
            case 'INVALID_STATE':
                return 'pay_checking';
            case 'MERCHANT_CLOSED':
            case 'INSUFFICIENT_CREDIT':
            case 'INVALID_SIGNATURE':
                return 'pay_unavailable';
            default:
                return 'pay_failed';
        }
    }
}
