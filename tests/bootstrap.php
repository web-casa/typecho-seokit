<?php

declare(strict_types=1);

$coreRef = getenv('TYPECHO_CORE_REF') ?: 'v1.3.0';
$root = getenv('TYPECHO_ROOT') ?: dirname(__DIR__) . '/.cache/typecho-cores/' . $coreRef;

if (!is_file($root . '/var/Typecho/Common.php')) {
    fwrite(STDERR, "Missing Typecho core at {$root}. Run scripts/prepare-typecho-cores.sh first.\n");
    exit(1);
}

define('__TYPECHO_ROOT_DIR__', $root);
define('__TYPECHO_ROOT_URL__', 'https://example.com');
define('__TYPECHO_PLUGIN_DIR__', '/usr/plugins');
define('__TYPECHO_THEME_DIR__', '/usr/themes');
define('__TYPECHO_ADMIN_DIR__', '/admin/');
define('__TYPECHO_SEOKIT_TEST__', true);

require_once $root . '/var/Typecho/Common.php';
require_once dirname(__DIR__) . '/vendor/autoload.php';

date_default_timezone_set('UTC');

if (PHP_VERSION_ID >= 80400) {
    $coreVarPrefix = (realpath($root . '/var') ?: ($root . '/var')) . DIRECTORY_SEPARATOR;
    $vendorDir = dirname(__DIR__) . '/vendor';
    $vendorPrefix = (realpath($vendorDir) ?: $vendorDir) . DIRECTORY_SEPARATOR;
    set_error_handler(
        static function (
            int $errno,
            string $errstr,
            string $errfile = '',
            int $errline = 0
        ) use (
            $coreVarPrefix,
            $vendorPrefix
        ): bool {
            if (!($errno & error_reporting())) {
                return false;
            }
            $isDeprecation = ($errno === E_DEPRECATED || $errno === E_USER_DEPRECATED);
            $inThirdParty = (strpos($errfile, $coreVarPrefix) === 0 || strpos($errfile, $vendorPrefix) === 0);
            if ($isDeprecation && $inThirdParty) {
                return true;
            }

            throw new \ErrorException($errstr, 0, $errno, $errfile, $errline);
        }
    );
}
