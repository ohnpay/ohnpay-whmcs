<?php

declare(strict_types=1);

namespace OhnPay\Whmcs;

use OhnPay\Client;
use OhnPay\Exception\AuthenticationException;
use OhnPay\Exception\OhnPayException;
use OhnPay\Http\CurlTransport;
use OhnPay\Http\Transport;
use OhnPay\SiteConnect;

/** Makes SDK clients, and remembers for a few minutes what the store can take. */
final class Api
{
    private const ANSWER_SECONDS = 300;

    /** An invoice must not wait on every view while OhnPay cannot be reached. */
    private const FAILURE_SECONDS = 60;

    /** Tests put their own here. */
    public static ?Transport $transport = null;

    /**
     * A client of one mode.
     *
     * @param array{timeoutMs?: int, maxRetries?: int} $options
     */
    public static function client(string $mode, array $options = []): Client
    {
        $options['transport'] = self::$transport ?? new CurlTransport();

        // For development against another server, such as a local merchant-api.
        if (defined('OHNPAY_BASE_URL')) {
            $options['baseUrl'] = (string) constant('OHNPAY_BASE_URL');
        }

        return new Client(
            Credentials::get($mode, Credentials::API_KEY),
            Credentials::get($mode, Credentials::SECRET_KEY),
            $options
        );
    }

    /** A client for work a visitor, the cron or OhnPay's webhook waits on: one short attempt. */
    public static function quickClient(string $mode): Client
    {
        return self::client($mode, [
            'timeoutMs' => 4000,
            'maxRetries' => 0,
        ]);
    }

    public static function siteConnect(string $mode): SiteConnect
    {
        $options = [
            'transport' => self::$transport ?? new CurlTransport(),
            'dashboardUrl' => self::dashboardUrl(),
        ];
        if (defined('OHNPAY_BASE_URL')) {
            $options['baseUrl'] = (string) constant('OHNPAY_BASE_URL');
        }

        return new SiteConnect($mode, $options);
    }

    /** OhnPay's dashboard, where the store is run and this site can be disconnected too. */
    public static function dashboardUrl(): string
    {
        return defined('OHNPAY_DASHBOARD_URL') ? (string) constant('OHNPAY_DASHBOARD_URL') : 'https://dashboard.ohnpay.com';
    }

    /**
     * What the store takes now, asked at most every few minutes. `options` is null
     * when OhnPay gave none, which is not the same as taking nothing; `isRefused`
     * says that it was the key.
     *
     * @return array{checkedAt: int, isRefused: bool, options: array<string, mixed>|null}
     */
    public static function check(string $mode): array
    {
        $cached = Store::getArray(self::checkName($mode));
        if ($cached !== [] && time() < $cached['until']) {
            return $cached['check'];
        }

        $options = null;
        $isRefused = false;
        try {
            $options = self::quickClient($mode)->payOptions->list();
        } catch (OhnPayException $error) {
            $isRefused = $error instanceof AuthenticationException;
            Log::failure('Could not read the pay options', $error);
        }

        $check = [
            'checkedAt' => time(),
            'isRefused' => $isRefused,
            'options' => $options,
        ];
        Store::setArray(self::checkName($mode), [
            'until' => time() + ($options !== null ? self::ANSWER_SECONDS : self::FAILURE_SECONDS),
            'check' => $check,
        ]);

        return $check;
    }

    public static function forgetCheck(string $mode): void
    {
        Store::delete(self::checkName($mode));
    }

    private static function checkName(string $mode): string
    {
        return 'check_' . $mode;
    }
}
