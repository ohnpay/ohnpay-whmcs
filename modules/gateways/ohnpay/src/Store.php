<?php

declare(strict_types=1);

namespace OhnPay\Whmcs;

use WHMCS\Database\Capsule;

/** Small values the plugin keeps between requests, by name. */
final class Store
{
    public static function get(string $name): ?string
    {
        $value = Capsule::table(Schema::SETTINGS)->where('name', $name)->value('value');

        return $value === null ? null : (string) $value;
    }

    public static function set(string $name, string $value): void
    {
        Capsule::table(Schema::SETTINGS)->updateOrInsert(['name' => $name], ['value' => $value]);
    }

    public static function delete(string $name): void
    {
        Capsule::table(Schema::SETTINGS)->where('name', $name)->delete();
    }

    /**
     * A saved array, or an empty one.
     *
     * @return array<string, mixed>
     */
    public static function getArray(string $name): array
    {
        $value = json_decode(self::get($name) ?? '', true);

        return is_array($value) ? $value : [];
    }

    /** @param array<string, mixed> $value */
    public static function setArray(string $name, array $value): void
    {
        self::set($name, (string) json_encode($value));
    }

    /** A random secret of this WHMCS, made the first time it is asked for. */
    public static function secret(): string
    {
        $secret = self::get('secret');
        if ($secret !== null) {
            return $secret;
        }

        // Of two first requests at once, both use the one that was written first.
        Capsule::table(Schema::SETTINGS)->insertOrIgnore([
            'name' => 'secret',
            'value' => bin2hex(random_bytes(32)),
        ]);

        return (string) self::get('secret');
    }
}
