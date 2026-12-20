<?php

declare(strict_types=1);

namespace OhnPay\Whmcs;

use WHMCS\Database\Capsule;

/** The payment attempts of WHMCS invoices, in the plugin's own table. */
final class Attempts
{
    /** @return list<Attempt> Oldest first. */
    public static function ofInvoice(int $invoiceId): array
    {
        return self::read(Capsule::table(Schema::PAYMENTS)->where('invoice_id', $invoiceId)->orderBy('number'));
    }

    public static function latest(int $invoiceId): ?Attempt
    {
        $attempts = self::ofInvoice($invoiceId);

        return $attempts === [] ? null : $attempts[count($attempts) - 1];
    }

    public static function findByOrderId(string $orderId): ?Attempt
    {
        return self::read(Capsule::table(Schema::PAYMENTS)->where('order_id', $orderId))[0] ?? null;
    }

    public static function add(int $invoiceId, string $mode, string $amount): Attempt
    {
        $latest = self::latest($invoiceId);
        $attempt = new Attempt($invoiceId, $latest === null ? 1 : $latest->number + 1, $mode, $amount);
        self::save($attempt);

        return $attempt;
    }

    public static function save(Attempt $attempt): void
    {
        if ($attempt->id === null) {
            $attempt->id = (int) Capsule::table(Schema::PAYMENTS)->insertGetId($attempt->toRow());

            return;
        }

        Capsule::table(Schema::PAYMENTS)->where('id', $attempt->id)->update($attempt->toRow());
    }

    /**
     * Open attempts the cron should read now, the longest waiting first.
     *
     * @return list<Attempt>
     */
    public static function due(int $limit): array
    {
        return self::read(
            Capsule::table(Schema::PAYMENTS)
                ->whereIn('status', Attempt::OPEN_STATUSES)
                ->where('next_check_at', '<=', time())
                ->orderBy('next_check_at')
                ->limit($limit)
        );
    }

    /**
     * What a person must look at, newest first.
     *
     * @return list<Attempt>
     */
    public static function needingAttention(int $limit): array
    {
        return self::read(
            Capsule::table(Schema::PAYMENTS)
                ->where(static function ($query): void {
                    $query->whereNotNull('attention')->orWhere('status', 'REVIEW');
                })
                ->orderBy('id', 'desc')
                ->limit($limit)
        );
    }

    /** The shop dealt with it. An attempt in REVIEW stays listed until it is decided at OhnPay. */
    public static function settle(int $id): void
    {
        Capsule::table(Schema::PAYMENTS)->where('id', $id)->update(['attention' => null]);
    }

    /** How many payments made in this mode are still open. */
    public static function countOpen(string $mode): int
    {
        return Capsule::table(Schema::PAYMENTS)
            ->where('mode', $mode)
            ->whereIn('status', Attempt::OPEN_STATUSES)
            ->count();
    }

    /**
     * @param \Illuminate\Database\Query\Builder $query
     *
     * @return list<Attempt>
     */
    private static function read($query): array
    {
        $attempts = [];
        foreach ($query->get() as $row) {
            $attempts[] = Attempt::fromRow($row);
        }

        return $attempts;
    }
}
