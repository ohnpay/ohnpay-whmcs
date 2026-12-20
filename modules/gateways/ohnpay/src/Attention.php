<?php

declare(strict_types=1);

namespace OhnPay\Whmcs;

/** Tells the shop that a person must look at a payment: in the addon's page, the Activity Log and an email. */
final class Attention
{
    /** OhnPay's Order is not the one this site asked for. */
    public const MISMATCH = 'mismatch';

    /** Money for an invoice that was paid already. */
    public const PAID_AGAIN = 'paid_again';

    /** Money for an invoice that was cancelled, refunded or deleted. */
    public const NOT_PAYABLE = 'not_payable';

    /** Recorded, but more or less than the invoice had left. */
    public const OTHER_BALANCE = 'other_balance';

    /** The keys saved now cannot read this payment any more. */
    public const OUT_OF_REACH = 'out_of_reach';

    /** The store gave money back through OhnPay. */
    public const REFUNDED = 'refunded';

    /** The customer transferred another amount. Not saved on the attempt: its status says so. */
    public const REVIEW = 'review';

    /** Put it on the attempt; the caller saves that. */
    public static function raise(Attempt $attempt, string $reason): void
    {
        if ($reason !== self::REVIEW) {
            $attempt->attention = $reason;
        }

        $message = self::describe($attempt, $reason);
        Log::write($message);

        // The page and the log have it too, so a mail server that fails stops nothing.
        localAPI('SendAdminEmail', [
            'customsubject' => Text::get('attention_subject', $attempt->invoiceId),
            'custommessage' => '<p>' . Text::escape($message) . '</p>',
            'type' => 'system',
        ]);
    }

    public static function describe(Attempt $attempt, string $reason): string
    {
        return Text::get(
            'attention_' . $reason,
            $attempt->invoiceId,
            $reason === self::REFUNDED ? $attempt->refunded : $attempt->amount,
            (string) $attempt->transactionId . ' (' . Settings::label($attempt->mode) . ')'
        );
    }
}
