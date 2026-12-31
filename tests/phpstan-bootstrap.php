<?php

declare(strict_types=1);

$coreRef = getenv('TYPECHO_CORE_REF') ?: 'v1.3.0';
$root = getenv('TYPECHO_ROOT') ?: dirname(__DIR__) . '/.cache/typecho-cores/' . $coreRef;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    define('__TYPECHO_ROOT_DIR__', $root);
}
if (!defined('__TYPECHO_PLUGIN_DIR__')) {
    define('__TYPECHO_PLUGIN_DIR__', '/usr/plugins');
}
if (!defined('__TYPECHO_THEME_DIR__')) {
    define('__TYPECHO_THEME_DIR__', '/usr/themes');
}
if (!defined('__TYPECHO_ADMIN_DIR__')) {
    define('__TYPECHO_ADMIN_DIR__', '/admin/');
}

if (is_file($root . '/var/Typecho/Common.php')) {
    require_once $root . '/var/Typecho/Common.php';
    class_exists(\Typecho\Widget\Helper\Form::class);
}
