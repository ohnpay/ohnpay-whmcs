<?php

declare(strict_types=1);

namespace OhnPay\Whmcs\Tests;

use OhnPay\Whmcs\Schema;
use WHMCS\Database\Capsule;

/** The WHMCS side of the tests: its tables, emails, logs and hooks. */
final class FakeWhmcs
{
    /** @var list<string> The Activity Log. */
    public static array $log = [];

    /** @var list<mixed> */
    public static array $transactionLog = [];

    /** @var list<array<string, mixed>> Emails to the admins. */
    public static array $emails = [];

    /** @var array<string, list<callable>> */
    public static array $hooks = [];

    public static bool $isLockedElsewhere = false;

    /** 32 bytes to really encrypt with, as the demo keeps real Sandbox keys. Tests need none. */
    public static ?string $encryptionKey = null;

    /** addInvoicePayment returns without recording anything. */
    public static bool $losesPayments = false;

    public static function reset(): void
    {
        self::$log = self::$transactionLog = self::$emails = [];
        self::$isLockedElsewhere = self::$losesPayments = false;

        $schema = Capsule::schema();
        foreach ([
            Schema::SETTINGS, Schema::PAYMENTS, 'tblinvoices', 'tblclients', 'tblcurrencies',
            'tblaccounts', 'tblconfiguration', 'tblpaymentgateways', 'tbladdonmodules', 'tbladmins',
        ] as $table) {
            $schema->dropIfExists($table);
        }

        $schema->create('tblinvoices', static function ($table): void {
            $table->increments('id');
            $table->integer('userid');
            $table->string('invoicenum')->default('');
            $table->string('status');
            $table->decimal('total', 16, 2);
        });
        $schema->create('tblclients', static function ($table): void {
            $table->increments('id');
            $table->string('firstname');
            $table->string('lastname');
            $table->string('email');
            $table->string('phonenumber');
            $table->integer('currency');
        });
        $schema->create('tblcurrencies', static function ($table): void {
            $table->increments('id');
            $table->string('code');
        });
        $schema->create('tblaccounts', static function ($table): void {
            $table->increments('id');
            $table->integer('invoiceid');
            $table->string('transid');
            $table->string('gateway');
            $table->decimal('amountin', 16, 2)->default(0);
            $table->decimal('amountout', 16, 2)->default(0);
        });
        foreach (['tblconfiguration' => ['setting', 'value'], 'tblpaymentgateways' => ['gateway', 'setting', 'value'], 'tbladdonmodules' => ['module', 'setting', 'value']] as $name => $columns) {
            $schema->create($name, static function ($table) use ($columns): void {
                foreach ($columns as $column) {
                    $table->string($column);
                }
            });
        }
        $schema->create('tbladmins', static function ($table): void {
            $table->increments('id');
            $table->string('language');
        });

        Capsule::table('tblcurrencies')->insert([['id' => 1, 'code' => 'THB'], ['id' => 2, 'code' => 'USD']]);
        Capsule::table('tblclients')->insert([
            ['id' => 1, 'firstname' => 'สมชาย', 'lastname' => 'ใจดี', 'email' => 'somchai@example.com', 'phonenumber' => '+66.812345678', 'currency' => 1],
            ['id' => 2, 'firstname' => 'Ann', 'lastname' => 'Lee', 'email' => 'ann@example.com', 'phonenumber' => '+1.5551234567', 'currency' => 2],
        ]);
        Capsule::table('tbladmins')->insert(['id' => 1, 'language' => 'english']);
        Capsule::table('tbladdonmodules')->insert(['module' => 'ohnpay_connect', 'setting' => 'version', 'value' => '0.1.0']);
        Capsule::table('tblconfiguration')->insert([
            ['setting' => 'SystemURL', 'value' => 'https://billing.example/whmcs/'],
            ['setting' => 'CompanyName', 'value' => 'Tom &amp; Co Hosting'],
            ['setting' => 'Language', 'value' => 'english'],
        ]);
        self::setGateway(['type' => 'Invoices', 'paymentMode' => 'live', 'paymentMinutes' => '15']);
        Schema::install();
    }

    /** @param array<string, string> $settings */
    public static function setGateway(array $settings): void
    {
        foreach ($settings as $setting => $value) {
            Capsule::table('tblpaymentgateways')->updateOrInsert(['gateway' => 'ohnpay', 'setting' => $setting], ['value' => $value]);
        }
    }

    public static function configure(string $setting, string $value): void
    {
        Capsule::table('tblconfiguration')->where('setting', $setting)->update(['value' => $value]);
    }

    public static function invoice(string $total = '500.00', int $clientId = 1): int
    {
        return (int) Capsule::table('tblinvoices')->insertGetId(['userid' => $clientId, 'status' => 'Unpaid', 'total' => $total]);
    }

    /** @param array<string, mixed> $values */
    public static function update(int $invoiceId, array $values): void
    {
        Capsule::table('tblinvoices')->where('id', $invoiceId)->update($values);
    }

    public static function status(int $invoiceId): string
    {
        return (string) Capsule::table('tblinvoices')->where('id', $invoiceId)->value('status');
    }

    /** @return list<object> */
    public static function payments(int $invoiceId): array
    {
        return Capsule::table('tblaccounts')->where('invoiceid', $invoiceId)->get()->all();
    }

    /** Records what it is given every time, as WHMCS does: not doing it twice is the plugin's work. */
    public static function addInvoicePayment(int $invoiceId, string $transactionId, string $amount, string $gateway): void
    {
        if (self::$losesPayments) {
            return;
        }

        Capsule::table('tblaccounts')->insert([
            'invoiceid' => $invoiceId, 'transid' => $transactionId, 'gateway' => $gateway, 'amountin' => $amount,
        ]);

        $received = (float) Capsule::table('tblaccounts')->where('invoiceid', $invoiceId)->sum('amountin');
        if ($received >= (float) Capsule::table('tblinvoices')->where('id', $invoiceId)->value('total')) {
            self::update($invoiceId, ['status' => 'Paid']);
            self::runHook('InvoicePaid', ['invoiceid' => $invoiceId]);
        }
    }

    /** @param array<string, mixed> $vars */
    public static function runHook(string $hook, array $vars = []): void
    {
        foreach (self::$hooks[$hook] ?? [] as $function) {
            $function($vars);
        }
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return array<string, mixed>
     */
    public static function api(string $command, array $values): array
    {
        switch ($command) {
            case 'EncryptPassword':
                return ['result' => 'success', 'password' => self::encrypt($values['password2'])];
            case 'DecryptPassword':
                return ['result' => 'success', 'password' => self::decrypt($values['password2'])];
            case 'SendAdminEmail':
                self::$emails[] = $values;

                return ['result' => 'success'];
            default:
                throw new \LogicException("Unexpected WHMCS API call {$command}");
        }
    }

    private static function encrypt(string $text): string
    {
        if (self::$encryptionKey === null) {
            return 'enc:' . strrev($text);
        }

        $iv = random_bytes(12);
        $sealed = openssl_encrypt($text, 'aes-256-gcm', self::$encryptionKey, OPENSSL_RAW_DATA, $iv, $tag);

        return base64_encode($iv . $tag . $sealed);
    }

    private static function decrypt(string $text): string
    {
        if (self::$encryptionKey === null) {
            return strrev(substr($text, 4));
        }

        $bytes = (string) base64_decode($text, true);

        return (string) openssl_decrypt(substr($bytes, 28), 'aes-256-gcm', self::$encryptionKey, OPENSSL_RAW_DATA, substr($bytes, 0, 12), substr($bytes, 12, 16));
    }
}
