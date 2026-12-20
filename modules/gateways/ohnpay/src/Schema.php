<?php

declare(strict_types=1);

namespace OhnPay\Whmcs;

use WHMCS\Database\Capsule;

/** The plugin's two tables, made when the addon is activated. */
final class Schema
{
    public const SETTINGS = 'mod_ohnpay_settings';

    public const PAYMENTS = 'mod_ohnpay_payments';

    /** Safe to run again: activating the addon a second time keeps what is there. */
    public static function install(): void
    {
        $schema = Capsule::schema();

        if (!$schema->hasTable(self::SETTINGS)) {
            $schema->create(self::SETTINGS, static function ($table): void {
                $table->string('name', 64)->primary();
                $table->text('value');
            });
        }

        if (!$schema->hasTable(self::PAYMENTS)) {
            $schema->create(self::PAYMENTS, static function ($table): void {
                $table->increments('id');
                $table->unsignedInteger('invoice_id')->index();
                $table->unsignedInteger('number');
                $table->string('mode', 4);
                $table->string('order_id', 64)->unique();
                // As OhnPay writes amounts, "1500.00": compared as text, never as a float.
                $table->string('amount', 20);
                $table->string('status', 20);
                $table->string('transaction_id', 64)->nullable()->index();
                $table->text('payment_url')->nullable();
                $table->unsignedInteger('expires_at')->default(0);
                $table->string('refunded', 20)->default('0.00');
                $table->string('attention', 20)->nullable()->index();
                $table->unsignedInteger('next_check_at')->nullable()->index();
                $table->unsignedInteger('created_at');
            });
        }
    }
}
