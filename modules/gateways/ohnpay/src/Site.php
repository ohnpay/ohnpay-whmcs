<?php

declare(strict_types=1);

namespace OhnPay\Whmcs;

use WHMCS\Database\Capsule;

/** Where this WHMCS is, by its System URL: customers and OhnPay's webhooks come to it. */
final class Site
{
    /** The System URL, always with a slash at the end. */
    public static function systemUrl(): string
    {
        $url = (string) Capsule::table('tblconfiguration')->where('setting', 'SystemURL')->value('value');

        return self::asciiUrl(rtrim(trim($url), '/') . '/');
    }

    public static function companyName(): string
    {
        $name = (string) Capsule::table('tblconfiguration')->where('setting', 'CompanyName')->value('value');

        return html_entity_decode($name, ENT_QUOTES, 'UTF-8');
    }

    /** This site's origin as a browser writes it, such as `https://billing.example`. */
    public static function origin(): string
    {
        return self::originOf(self::systemUrl());
    }

    /** The origin of a URL: lower case, punycode, no default port. Empty for what is not a full URL. */
    public static function originOf(string $url): string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return '';
        }

        $scheme = strtolower($parts['scheme']);
        $defaultPort = $scheme === 'https' ? 443 : 80;
        $port = $parts['port'] ?? $defaultPort;

        return $scheme . '://' . self::asciiHost($parts['host']) . ($port === $defaultPort ? '' : ":{$port}");
    }

    /**
     * What tells this site from a copy of it, such as `billing.example/staging`.
     * Without a scheme, so moving to https does not count as another site.
     */
    public static function address(): string
    {
        return (string) preg_replace('~^https?://~', '', rtrim(self::systemUrl(), '/'));
    }

    /**
     * The public URL of one action of the gateway's callback file.
     *
     * @param array<string, int|string> $query
     */
    public static function callbackUrl(string $action, array $query = []): string
    {
        return self::systemUrl() . 'modules/gateways/callback/' . Plugin::GATEWAY . '.php?'
            . http_build_query(['action' => $action] + $query, '', '&', PHP_QUERY_RFC3986);
    }

    /** Where the customer goes once the payment page is done: the status is read first, then the invoice shown. */
    public static function returnUrl(int $invoiceId, string $mode): string
    {
        return self::callbackUrl('return', [
            'invoice' => $invoiceId,
            'token' => PayToken::make($invoiceId, $mode),
            'mode' => $mode,
        ]);
    }

    public static function invoiceUrl(int $invoiceId): string
    {
        return self::systemUrl() . 'viewinvoice.php?id=' . $invoiceId;
    }

    /**
     * Where OhnPay sends a mode's webhooks, or null when it cannot call this site:
     * it takes a domain name on https and the usual port only, and from a connected
     * site's key only the origin it was connected for.
     */
    public static function webhookUrl(string $mode): ?string
    {
        $url = self::callbackUrl('webhook', ['mode' => $mode]);
        $host = (string) parse_url($url, PHP_URL_HOST);

        $canBeCalled = self::origin() === 'https://' . $host
            && self::isDomain($host)
            && preg_match('/(^|\.)localhost$/i', $host) !== 1
            && Credentials::allowsUrl($mode, $url);

        return $canBeCalled ? $url : null;
    }

    /** Why OhnPay would refuse to connect this site, as a key of `Text`, or null when it can be connected. */
    public static function connectProblem(string $mode, string $adminUrl): ?string
    {
        $origin = self::origin();
        $host = (string) parse_url($origin, PHP_URL_HOST);

        if ($host !== 'localhost' && !self::isDomain($host)) {
            return 'connect_needs_domain';
        }
        if (strpos($origin, 'https://') !== 0 && !($mode === Settings::TEST && $host === 'localhost')) {
            return 'connect_needs_https';
        }

        // OhnPay sends the admin back to the page they came from, which must be on the origin it connects.
        return self::originOf($adminUrl) === $origin ? null : 'connect_needs_same_origin';
    }

    private static function isDomain(string $host): bool
    {
        return strpos($host, '.') !== false
            && strpos($host, '[') === false
            && filter_var($host, FILTER_VALIDATE_IP) === false;
    }

    /** The URL with its origin written as `originOf` does, as OhnPay takes ASCII only. */
    private static function asciiUrl(string $url): string
    {
        return (string) preg_replace('~^[^/]+//[^/?#]+~', self::originOf($url), $url, 1);
    }

    private static function asciiHost(string $host): string
    {
        $host = strtolower($host);
        if (preg_match('/[^\x21-\x7e]/', $host) !== 1 || !function_exists('idn_to_ascii')) {
            return $host;
        }

        return idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: $host;
    }
}
