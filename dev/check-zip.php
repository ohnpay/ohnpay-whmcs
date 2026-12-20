<?php

/**
 * Load the unzipped plugin alone, without Composer, as WHMCS will: every class
 * must be found under its new name, on the oldest PHP too.
 *
 * Usage: php check-zip.php <folder the zip was unpacked in>
 */

declare(strict_types=1);

error_reporting(E_ALL);
set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
    throw new ErrorException($message, 0, $level, $file, $line);
});

define('WHMCS', true);
$hooks = [];
function add_hook(string $hook, int $priority, callable $function): void
{
    $GLOBALS['hooks'][] = $hook;
}

$root = $argv[1];
require "{$root}/modules/gateways/ohnpay.php";
require "{$root}/modules/addons/ohnpay_connect/ohnpay_connect.php";
require "{$root}/modules/addons/ohnpay_connect/hooks.php";

$count = 0;
foreach (['src' => 'OhnPay\\Whmcs\\', 'sdk' => 'OhnPay\\Whmcs\\Sdk\\'] as $folder => $namespace) {
    $base = "{$root}/modules/gateways/ohnpay/{$folder}/";
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $class = $namespace . strtr(substr($file->getPathname(), strlen($base), -4), '/', '\\');
        class_exists($class) || interface_exists($class) || exit("Cannot load {$class}\n");
        $count++;
    }
}

$connect = new OhnPay\Whmcs\Sdk\SiteConnect('live', ['transport' => new OhnPay\Whmcs\Sdk\Http\CurlTransport()]);
$pending = $connect->start(['platform' => 'whmcs', 'siteUrl' => 'https://a.example', 'returnUrl' => 'https://a.example/x']);
strpos($pending['url'], 'https://dashboard.ohnpay.com/connect/site?platform=whmcs') === 0 || exit("Wrong URL\n");
ohnpay_config()['paymentMode']['Default'] === 'test' || exit("A new shop must not start in Live\n");
class_exists('OhnPay\\Client', false) && exit("The SDK kept its old name\n");

echo "PHP " . PHP_VERSION . ": {$count} classes, hooks " . implode(', ', $hooks) . "\n";
