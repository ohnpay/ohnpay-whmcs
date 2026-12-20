<?php

/**
 * Loads this module's classes and the OhnPay SDK. The zip carries the SDK in
 * sdk/, under a namespace of its own so another module may bring its own copy;
 * in the repository it comes from Composer.
 */

declare(strict_types=1);

(static function (): void {
    $folders = ['OhnPay\\Whmcs\\' => __DIR__ . '/src/'];
    if (is_dir(__DIR__ . '/sdk')) {
        $folders = ['OhnPay\\Whmcs\\Sdk\\' => __DIR__ . '/sdk/'] + $folders;
    } else {
        require_once dirname(__DIR__, 3) . '/vendor/autoload.php';
    }

    spl_autoload_register(static function (string $class) use ($folders): void {
        foreach ($folders as $prefix => $folder) {
            if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
                continue;
            }

            $file = $folder . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($file)) {
                require_once $file;
            }

            return;
        }
    });
})();
