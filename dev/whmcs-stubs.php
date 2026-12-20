<?php

/** The parts of WHMCS this plugin calls, for PHPStan only. */

namespace WHMCS\Database {
    class Capsule extends \Illuminate\Database\Capsule\Manager
    {
    }
}

namespace {
    define('WHMCS', true);
    define('ROOTDIR', '/whmcs');

    /**
     * @param array<string, mixed> $values
     *
     * @return array<string, mixed>
     */
    function localAPI(string $command, array $values, string $adminUsername = ''): array
    {
        return [];
    }

    function logActivity(string $message, int $clientId = 0): void
    {
    }

    /** @param array<string, mixed>|string $data */
    function logTransaction(string $gateway, $data, string $result): void
    {
    }

    /** @return mixed */
    function addInvoicePayment(int $invoiceId, string $transactionId, string $amount, string $fee, string $gateway)
    {
    }

    /** @param callable(array<string, mixed>): mixed $function */
    function add_hook(string $hook, int $priority, callable $function): void
    {
    }
}
