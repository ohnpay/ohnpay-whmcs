<?php

declare(strict_types=1);

namespace OhnPay\Whmcs;

use OhnPay\Exception\ApiException;

/** Writes to WHMCS's Activity Log. Never pass it a key, a secret or a request body. */
final class Log
{
    /** @param int $clientId The client it is about, so it also shows in their profile. */
    public static function write(string $message, int $clientId = 0): void
    {
        logActivity('OhnPay: ' . $message, $clientId);
    }

    public static function failure(string $message, \Throwable $error): void
    {
        $detail = $error->getMessage();
        if ($error instanceof ApiException) {
            $detail = "{$error->getErrorCode()}, HTTP {$error->getStatus()}, request {$error->getRequestId()}: {$detail}";
        }

        self::write("{$message}. {$detail}");
    }
}
