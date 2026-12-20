<?php

declare(strict_types=1);

namespace OhnPay\Whmcs;

/**
 * When webhooks of a mode last arrived, for the status page only. Anyone can
 * call the webhook URL, so a refused request leaves nothing but its time and a count.
 */
final class WebhookHistory
{
    /** A webhook whose signature checked out. */
    public static function received(string $mode): void
    {
        Store::set('webhook_received_' . $mode, (string) time());
        Store::delete('webhook_refused_' . $mode);
    }

    /** A request that did not prove it came from OhnPay. */
    public static function refused(string $mode): void
    {
        Store::setArray('webhook_refused_' . $mode, [
            'at' => time(),
            'count' => self::refusals($mode)['count'] + 1,
        ]);
    }

    /** Unix time of the last webhook that checked out, or null. */
    public static function lastReceived(string $mode): ?int
    {
        $time = (int) Store::get('webhook_received_' . $mode);

        return $time > 0 ? $time : null;
    }

    /**
     * The requests refused since the last webhook that checked out.
     *
     * @return array{at: int, count: int}
     */
    public static function refusals(string $mode): array
    {
        $saved = Store::getArray('webhook_refused_' . $mode);

        return [
            'at' => (int) ($saved['at'] ?? 0),
            'count' => (int) ($saved['count'] ?? 0),
        ];
    }

    public static function forget(string $mode): void
    {
        Store::delete('webhook_received_' . $mode);
        Store::delete('webhook_refused_' . $mode);
    }
}
