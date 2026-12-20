<?php

declare(strict_types=1);

namespace OhnPay\Whmcs;

/**
 * One OhnPay Order made for a WHMCS invoice. A customer who comes back after one
 * expired gets another, so an invoice has a list of them (`Attempts`).
 */
final class Attempt
{
    /** Not known to exist at OhnPay yet: saved before the request, so a lost answer is not lost money. */
    public const UNSENT = 'UNSENT';

    /** The keys changed since, and the ones saved now cannot read it. */
    public const OUT_OF_REACH = 'OUT_OF_REACH';

    public const OPEN_STATUSES = ['PENDING', 'VERIFYING', 'REVIEW'];

    private const FINAL_STATUSES = ['PAID', 'EXPIRED', 'CANCELLED', self::OUT_OF_REACH];

    public ?int $id = null;

    public int $invoiceId;

    public int $number;

    public string $mode;

    public string $orderId;

    public string $amount;

    public string $status = self::UNSENT;

    public ?string $transactionId = null;

    public ?string $paymentUrl = null;

    /** Unix time of the Transfer deadline. OhnPay may still answer `PAID` for 10 minutes after it. */
    public int $expiresAt = 0;

    /** What OhnPay last said was refunded, so a refund is reported once. */
    public string $refunded = '0.00';

    /** Why a person must look at it, as a constant of `Attention`, or null. */
    public ?string $attention = null;

    /** When the cron reads it next, or null when it never will. */
    public ?int $nextCheckAt = null;

    public int $createdAt;

    public function __construct(int $invoiceId, int $number, string $mode, string $amount)
    {
        $this->invoiceId = $invoiceId;
        $this->number = $number;
        $this->mode = $mode;
        $this->orderId = OrderId::make($invoiceId, $number);
        $this->amount = $amount;
        $this->createdAt = time();
    }

    /** Whether OhnPay may still change it. */
    public function isOpen(): bool
    {
        return $this->transactionId !== null && !in_array($this->status, self::FINAL_STATUSES, true);
    }

    /** @param array<string, mixed> $created What `orders->create` answered. */
    public function accept(array $created): void
    {
        $this->transactionId = (string) $created['transactionId'];
        $this->paymentUrl = (string) $created['paymentUrl'];
        $this->expiresAt = (int) strtotime((string) $created['expiresAt']);
        $this->status = (string) $created['status'];
    }

    /** @return array<string, mixed> */
    public function toRow(): array
    {
        return [
            'invoice_id' => $this->invoiceId,
            'number' => $this->number,
            'mode' => $this->mode,
            'order_id' => $this->orderId,
            'amount' => $this->amount,
            'status' => $this->status,
            'transaction_id' => $this->transactionId,
            'payment_url' => $this->paymentUrl,
            'expires_at' => $this->expiresAt,
            'refunded' => $this->refunded,
            'attention' => $this->attention,
            'next_check_at' => $this->nextCheckAt,
            'created_at' => $this->createdAt,
        ];
    }

    /** @param object $row */
    public static function fromRow($row): self
    {
        $row = (array) $row;

        $attempt = new self((int) $row['invoice_id'], (int) $row['number'], (string) $row['mode'], (string) $row['amount']);
        $attempt->id = (int) $row['id'];
        // As it was sent: the site's address may have changed since.
        $attempt->orderId = (string) $row['order_id'];
        $attempt->status = (string) $row['status'];
        $attempt->transactionId = $row['transaction_id'];
        $attempt->paymentUrl = $row['payment_url'];
        $attempt->expiresAt = (int) $row['expires_at'];
        $attempt->refunded = (string) $row['refunded'];
        $attempt->attention = $row['attention'];
        $attempt->nextCheckAt = $row['next_check_at'] === null ? null : (int) $row['next_check_at'];
        $attempt->createdAt = (int) $row['created_at'];

        return $attempt;
    }
}
