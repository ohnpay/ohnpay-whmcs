<?php

/**
 * Put the two modules and the SDK in a zip, laid out as WHMCS's own folders.
 * Run by dev/build.sh.
 *
 * The SDK goes to modules/gateways/ohnpay/sdk, and from `OhnPay\` to
 * `OhnPay\Whmcs\Sdk\`: WHMCS loads every module into one process, so another
 * module with another version of the SDK would otherwise decide which one this gets.
 *
 * Usage: php build.php <plugin folder> <output file>
 */

declare(strict_types=1);

const SDK_NAMESPACE = 'OhnPay\\Whmcs\\Sdk';

[, $plugin, $output] = $argv;
$sdk = "{$plugin}/vendor/ohnpay/ohnpay-php";
is_dir("{$sdk}/src") || fail('Run `composer install` first: the SDK is not in vendor/');

$files = [];
foreach (filesIn("{$plugin}/modules") as $file) {
    $files[substr($file, strlen($plugin) + 1)] = $file;
}
foreach (filesIn("{$sdk}/src") as $file) {
    $files['modules/gateways/ohnpay/sdk/' . substr($file, strlen("{$sdk}/src/"))] = $file;
}
$files['modules/gateways/ohnpay/LICENSE'] = "{$plugin}/LICENSE";
$files['modules/gateways/ohnpay/sdk/LICENSE'] = "{$sdk}/LICENSE";

@unlink($output);
$zip = new ZipArchive();
$zip->open($output, ZipArchive::CREATE) === true || fail('Cannot write the zip');
foreach ($files as $name => $file) {
    $content = (string) file_get_contents($file);
    if (substr($name, -4) === '.php') {
        $content = prefixSdk($content, $name);
    }
    refuseKeys($content, $name);
    $zip->addFromString($name, $content);
}
$zip->close() || fail('Cannot write the zip');

/** Rewrite each name of the SDK in a file, in code and in comments. The plugin's own names stay. */
function prefixSdk(string $code, string $file): string
{
    $result = '';
    $isNamespace = false;

    foreach (PhpToken::tokenize($code) as $token) {
        $text = $token->text;

        if ($token->is([T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_DOC_COMMENT, T_COMMENT])) {
            $text = (string) preg_replace('/(?<![\w\\\\])(\\\\?)OhnPay\\\\(?!Whmcs\b)/', '$1' . addslashes(SDK_NAMESPACE) . '\\\\', $text);
        } elseif ($isNamespace && $token->is(T_STRING) && $text === 'OhnPay') {
            $text = SDK_NAMESPACE;
        } elseif ($token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE]) && preg_match('/OhnPay\\\\+(?!Whmcs)[A-Z]/', $text) === 1) {
            fail("{$file}:{$token->line} names an SDK class in a string, which this script does not rewrite");
        }

        if (!$token->isIgnorable()) {
            $isNamespace = $token->is(T_NAMESPACE);
        }
        $result .= $text;
    }

    return $result;
}

/** No key of either mode may ship: a shop would take payments for someone else, or none at all. */
function refuseKeys(string $content, string $file): void
{
    if (preg_match('/\b(live|test)_[A-Za-z0-9]{12,}/', $content) === 1) {
        fail("{$file} seems to contain an API key");
    }
}

/** @return list<string> */
function filesIn(string $folder): array
{
    $files = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getFilename() !== '.DS_Store') {
            $files[] = $file->getPathname();
        }
    }
    sort($files);

    return $files;
}

/** @return never */
function fail(string $message): void
{
    fwrite(STDERR, $message . PHP_EOL);
    exit(1);
}
