<?php

declare(strict_types=1);

namespace OhnPay\Whmcs;

use WHMCS\Database\Capsule;

/** The plugin's texts, in Thai for who uses WHMCS in Thai and in English for everyone else. */
final class Text
{
    private const ENGLISH = 'english';
    private const THAI = 'thai';

    private static ?string $language = null;

    /** @var array<string, array<string, string>> */
    private static array $texts = [];

    /**
     * A text by its key in lang/, with `sprintf` values. Plain text: escape it before it goes in a page.
     *
     * @param int|string ...$values
     */
    public static function get(string $key, ...$values): string
    {
        $text = self::load(self::$language ?? self::systemLanguage())[$key] ?? self::load(self::ENGLISH)[$key];

        return $values === [] ? $text : vsprintf($text, $values);
    }

    /** @param mixed $language The language the customer picked, as WHMCS names it, or nothing. */
    public static function useCustomerLanguage($language): void
    {
        self::$language = is_string($language) && $language !== '' ? self::supported($language) : null;
    }

    public static function useAdminLanguage(int $adminId): void
    {
        $language = (string) Capsule::table('tbladmins')->where('id', $adminId)->value('language');

        self::$language = $language === '' ? null : self::supported($language);
    }

    public static function htmlLang(): string
    {
        return (self::$language ?? self::systemLanguage()) === self::THAI ? 'th' : 'en';
    }

    public static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }

    /** The language of the whole WHMCS, for the cron and webhooks, which no person reads. */
    private static function systemLanguage(): string
    {
        return self::supported((string) Capsule::table('tblconfiguration')->where('setting', 'Language')->value('value'));
    }

    private static function supported(string $language): string
    {
        return stripos($language, self::THAI) === 0 ? self::THAI : self::ENGLISH;
    }

    /** @return array<string, string> */
    private static function load(string $language): array
    {
        return self::$texts[$language] = self::$texts[$language] ?? require dirname(__DIR__) . "/lang/{$language}.php";
    }
}
