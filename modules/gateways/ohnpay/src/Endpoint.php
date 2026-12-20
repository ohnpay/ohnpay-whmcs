<?php

declare(strict_types=1);

namespace OhnPay\Whmcs;

use OhnPay\Exception\OhnPayException;
use OhnPay\Exception\SignatureException;
use OhnPay\Webhook;

/** The public requests, all to the gateway's callback file: the pay button, the way back and OhnPay's webhooks. */
final class Endpoint
{
    /**
     * @param array<mixed> $get
     * @param array<mixed> $post
     * @param array<mixed> $server
     */
    public static function handle(array $get, array $post, array $server, string $rawBody): Response
    {
        if (!Settings::isGatewayActive() || !Plugin::isAddonActive()) {
            return Response::text(503, 'OhnPay is not active');
        }

        $isPost = ($server['REQUEST_METHOD'] ?? '') === 'POST';
        $action = self::text($get, 'action');

        if ($action === 'webhook' && $isPost) {
            $signature = self::text($server, 'HTTP_X_OHNPAY_SIGNATURE');

            return self::webhook(self::text($get, 'mode'), $rawBody, $signature);
        }
        if ($action === 'pay' && $isPost) {
            $invoiceId = (int) self::text($post, 'invoice');
            $token = self::text($post, 'token');

            // Asked by checkout.js, which opens the payment page in the invoice.
            return self::text($post, 'embed') === '1'
                ? self::payEmbedded($invoiceId, $token)
                : self::pay($invoiceId, $token);
        }
        if ($action === 'return') {
            return self::comeBack((int) self::text($get, 'invoice'), self::text($get, 'token'), self::text($get, 'mode'));
        }

        return Response::text(404, 'Not found');
    }

    private static function pay(int $invoiceId, string $token): Response
    {
        try {
            return Response::redirect(self::start($invoiceId, $token));
        } catch (PaymentException $error) {
            return Response::page(200, $error->getMessage(), Site::invoiceUrl($invoiceId));
        }
    }

    /** `message` to show, or `returnUrl` with, unless the invoice was paid meanwhile, `paymentUrl`. */
    private static function payEmbedded(int $invoiceId, string $token): Response
    {
        try {
            $url = self::start($invoiceId, $token);
        } catch (PaymentException $error) {
            return Response::json(['message' => $error->getMessage()]);
        }

        if ($url === Site::invoiceUrl($invoiceId)) {
            return Response::json(['returnUrl' => $url]);
        }

        return Response::json([
            'paymentUrl' => $url,
            'returnUrl' => Site::returnUrl($invoiceId, Settings::mode()),
        ]);
    }

    /** @throws PaymentException with a message for the customer. */
    private static function start(int $invoiceId, string $token): string
    {
        // The token names the mode, so a button from before the shop changed modes starts nothing.
        if (!PayToken::isValid($token, $invoiceId, Settings::mode())) {
            throw new PaymentException(Text::get('pay_stale'));
        }

        try {
            return Checkout::start($invoiceId);
        } catch (PaymentException $error) {
            throw $error;
        } catch (\RuntimeException $error) {
            Log::failure("Could not start a payment for invoice {$invoiceId}", $error);

            throw new PaymentException(Text::get('pay_failed'));
        }
    }

    /** The customer is back from the payment page: read the status before the invoice is drawn. */
    private static function comeBack(int $invoiceId, string $token, string $mode): Response
    {
        if (PayToken::isValid($token, $invoiceId, $mode)) {
            try {
                PaymentSync::run($invoiceId);
            } catch (OhnPayException | \RuntimeException $error) {
                // The invoice shows as it is; the webhook or the cron follows.
                Log::failure("Could not read invoice {$invoiceId} on return", $error);
            }
        }

        return Response::redirect(Site::invoiceUrl($invoiceId));
    }

    /** A webhook only says that something changed: once its signature checks out, the status is read from the API. */
    private static function webhook(string $mode, string $rawBody, string $signature): Response
    {
        if (!in_array($mode, Settings::MODES, true)) {
            return Response::text(404, 'Not found');
        }

        $secret = Credentials::get($mode, Credentials::WEBHOOK_SECRET);
        try {
            $event = Webhook::verify($rawBody, $signature, $secret, ['expectedMode' => $mode]);
        } catch (SignatureException $error) {
            // Without a secret every request is refused, which says nothing about it.
            if ($secret !== '') {
                WebhookHistory::refused($mode);
            }

            return Response::text(400, 'Signature refused');
        }

        WebhookHistory::received($mode);

        $orderId = $event['data']['order']['orderId'] ?? null;
        $attempt = is_string($orderId) ? Attempts::findByOrderId($orderId) : null;
        // An Event type or Order this site does not know is not an error, or OhnPay would send it again for a day.
        if ($attempt === null || $attempt->mode !== $mode) {
            return Response::text(200, 'OK');
        }

        try {
            self::learn($attempt, $event);
            PaymentSync::run($attempt->invoiceId);
        } catch (OhnPayException | \RuntimeException $error) {
            Log::failure("Could not update invoice {$attempt->invoiceId} from a webhook", $error);

            // OhnPay tries again later; the cron may be faster.
            return Response::text(503, 'Try again');
        }

        return Response::text(200, 'OK');
    }

    /**
     * Keep what only the signed Event says: the Transaction ID of an Order whose
     * answer never reached us, and a refund.
     *
     * @param array<string, mixed> $event
     */
    private static function learn(Attempt $found, array $event): void
    {
        $remote = $event['data']['order'];

        InvoiceLock::run($found->invoiceId, 2, static function () use ($found, $event, $remote): void {
            $attempt = Attempts::findByOrderId($found->orderId);
            if ($attempt === null) {
                return;
            }

            if ($attempt->transactionId === null) {
                $attempt->transactionId = (string) $remote['transactionId'];
                $attempt->status = 'PENDING';
                $attempt->expiresAt = (int) strtotime((string) ($remote['expiresAt'] ?? ''));
            }
            if ($event['type'] === 'order.refunded' && $attempt->transactionId === $remote['transactionId']) {
                PaymentSync::noteRefund($attempt, (string) ($remote['refundedAmount'] ?? '0.00'));
            }
            Attempts::save($attempt);
        });
    }

    /**
     * A text field, or '' when it is missing or not text: `?token[]=` is an array in PHP.
     *
     * @param array<mixed> $values
     */
    private static function text(array $values, string $name): string
    {
        $value = $values[$name] ?? null;

        return is_string($value) ? $value : '';
    }
}
