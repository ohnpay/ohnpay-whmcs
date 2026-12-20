<?php

/**
 * A stand-in for WHMCS: its tables and the few functions the plugin calls. The
 * database is SQLite in memory, or a real MySQL when TEST_MYSQL is host:port
 * (root without a password, database `whmcs`), as dev/test-mysql.sh runs it.
 */

declare(strict_types=1);

namespace WHMCS\Database {
    class_exists(\Illuminate\Database\Capsule\Manager::class) || require __DIR__ . '/../vendor/autoload.php';

    class Capsule extends \Illuminate\Database\Capsule\Manager
    {
    }
}

namespace {
    use OhnPay\Whmcs\Tests\FakeWhmcs;
    use WHMCS\Database\Capsule;

    define('WHMCS', true);

    require_once __DIR__ . '/../modules/gateways/ohnpay/autoload.php';

    /** @param array<string, mixed> $values */
    function localAPI(string $command, array $values): array
    {
        return FakeWhmcs::api($command, $values);
    }

    function logActivity(string $message, int $clientId = 0): void
    {
        FakeWhmcs::$log[] = $message;
    }

    function logTransaction(string $gateway, $data, string $result): void
    {
        FakeWhmcs::$transactionLog[] = $data;
    }

    function addInvoicePayment($invoiceId, $transactionId, $amount, $fee, $gateway): void
    {
        FakeWhmcs::addInvoicePayment($invoiceId, $transactionId, $amount, $gateway);
    }

    function add_hook(string $hook, int $priority, callable $function): void
    {
        FakeWhmcs::$hooks[$hook][] = $function;
    }

    $capsule = new Capsule();
    $mysql = getenv('TEST_MYSQL');
    if (is_string($mysql) && $mysql !== '') {
        [$host, $port] = explode(':', $mysql);
        $capsule->addConnection([
            'driver' => 'mysql', 'host' => $host, 'port' => $port, 'database' => 'whmcs', 'username' => 'root', 'password' => '',
            'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
        ]);
    } else {
        $capsule->addConnection(['driver' => 'sqlite', 'database' => getenv('DEMO_DATABASE') ?: ':memory:']);
    }
    $capsule->setAsGlobal();

    if (Capsule::connection()->getDriverName() === 'sqlite') {
        // Named locks are MySQL's own. One process never waits, except when a test says another holds it.
        @Capsule::connection()->getPdo()->sqliteCreateFunction('GET_LOCK', static function (): int {
            return FakeWhmcs::$isLockedElsewhere ? 0 : 1;
        }, 2);
        @Capsule::connection()->getPdo()->sqliteCreateFunction('RELEASE_LOCK', static function (): int {
            return 1;
        }, 1);
    }

    require_once __DIR__ . '/../modules/gateways/ohnpay.php';
    require_once __DIR__ . '/../modules/addons/ohnpay_connect/ohnpay_connect.php';
    require_once __DIR__ . '/../modules/addons/ohnpay_connect/hooks.php';
}
