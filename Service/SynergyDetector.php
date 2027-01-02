<?php

declare(strict_types=1);

namespace TypechoPlugin\SEOKit\Service;

use Throwable;
use Typecho\Plugin\Exception as PluginException;
use Widget\Options;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * Inspects environment health, active theme header compatibility, and ecosystem synergy
 * (CacheKit, SpeedKit, SecurityKit, SitemapExpert) per capability.
 */
final class SynergyDetector
{
    public const SITEMAP_EXPERT = 'SitemapExpert';
    public const CACHE_KIT = 'CacheKit';
    public const SPEED_KIT = 'SpeedKit';
    public const SECURITY_KIT = 'SecurityKit';

    public static function isPluginActive(string $pluginName, ?Options $options = null): bool
    {
        return EcosystemBridge::isPluginActive($pluginName, $options);
    }

    public static function isSitemapExpertActive(?Options $options = null): bool
    {
        return self::isPluginActive(self::SITEMAP_EXPERT, $options);
    }

    /**
     * @param array<string, mixed> $seokitConfig
     * @return array<string, mixed>
     */
    public static function inspect(array $seokitConfig, ?Options $options = null): array
    {
        $options = $options ?? Options::alloc();
        $seActive = self::isSitemapExpertActive($options);
        $skActive = EcosystemBridge::isPluginActive(self::SPEED_KIT, $options);
        $secActive = EcosystemBridge::isPluginActive(self::SECURITY_KIT, $options);
        $ckInfo = EcosystemBridge::cacheKitStatus($options);
        $seCfg = $seActive ? self::loadSitemapExpertConfig($options) : [];

        $capabilities = [
            'sitemap' => [
                'label' => 'XML Sitemap',
                'owner' => $seActive
                    ? 'SitemapExpert（专业分片）'
                    : ((int) ($seokitConfig['enableFallbackSitemap'] ?? 0) === 1 ? 'SEOKit（基础兜底）' : '未启用'),
                'conflict' => $seActive && (int) ($seokitConfig['enableFallbackSitemap'] ?? 0) === 1
            ],
            'robots' => [
                'label' => '动态 robots.txt',
                'owner' => self::resolveCapabilityOwner(
                    $seActive,
                    (int) ($seCfg['enableRobotsRoute'] ?? 0) === 1,
                    (int) ($seokitConfig['enableRobotsRoute'] ?? 0) === 1
                ),
                'conflict' =>
                    $seActive
                        && (int) ($seCfg['enableRobotsRoute'] ?? 0) === 1
                        && (int) ($seokitConfig['enableRobotsRoute'] ?? 0) === 1
            ],
            'indexnow' => [
                'label' => 'IndexNow 推送',
                'owner' => self::resolveCapabilityOwner(
                    $seActive,
                    (int) ($seCfg['enableIndexNow'] ?? 0) === 1,
                    (int) ($seokitConfig['enableIndexNow'] ?? 0) === 1
                ),
                'conflict' =>
                    $seActive
                        && (int) ($seCfg['enableIndexNow'] ?? 0) === 1
                        && (int) ($seokitConfig['enableIndexNow'] ?? 0) === 1
            ],
            'baidu' => [
                'label' => '百度主动推送',
                'owner' => self::resolveCapabilityOwner(
                    $seActive,
                    (int) ($seCfg['enableBaiduPush'] ?? 0) === 1 || (int) ($seCfg['enableBaiduFastPush'] ?? 0) === 1,
                    (int) ($seokitConfig['enableBaiduPush'] ?? 0) === 1
                ),
                'conflict' =>
                    $seActive
                        && (
                            (int) ($seCfg['enableBaiduPush'] ?? 0) === 1
                            || (int) ($seCfg['enableBaiduFastPush'] ?? 0) === 1
                        )
                        && (int) ($seokitConfig['enableBaiduPush'] ?? 0) === 1
            ]
        ];

        $themeName = is_string($options->theme) ? $options->theme : '';
        $themeHeaderOk = self::checkThemeCallsHeader($options);
        $siteUrl = is_string($options->siteUrl) ? $options->siteUrl : '';
        $isHttps = strpos(strtolower($siteUrl), 'https://') === 0;
        $rewriteOn = (int) $options->rewrite === 1;

        $physicalRobots =
            defined('__TYPECHO_ROOT_DIR__')
            && is_file(rtrim((string) constant('__TYPECHO_ROOT_DIR__'), '/\\') . '/robots.txt');
        $physicalSitemap =
            defined('__TYPECHO_ROOT_DIR__')
            && is_file(rtrim((string) constant('__TYPECHO_ROOT_DIR__'), '/\\') . '/sitemap.xml');

        $routing = is_array($options->routingTable) ? $options->routingTable : [];
        unset($routing[0]);
        $routeConflicts = RouteRegistrar::detectConflicts($seokitConfig, $routing);

        $ecosystem = [
            self::CACHE_KIT => [
                'label' => 'CacheKit 对象缓存',
                'active' => $ckInfo['active'],
                'detail' => $ckInfo['available']
                    ? '已连接（' . strtoupper($ckInfo['driver']) . '）'
                    : ($ckInfo['active'] ? '已启用（当前不可用，已回退文件缓存）' : '未启用（使用独立文件缓存）'),
                'panel' => 'CacheKit/panel/console.php'
            ],
            self::SPEED_KIT => [
                'label' => 'SpeedKit 加速中心',
                'active' => $skActive,
                'detail' => $skActive ? '已启用（支持精准标签 Purge 联动）' : '未启用',
                'panel' => 'SpeedKit/panel/console.php'
            ],
            self::SECURITY_KIT => [
                'label' => 'SecurityKit 安全中心',
                'active' => $secActive,
                'detail' => $secActive ? '已启用（生态协同）' : '未启用',
                'panel' => 'SecurityKit/panel/console.php'
            ],
            self::SITEMAP_EXPERT => [
                'label' => 'SitemapExpert',
                'active' => $seActive,
                'detail' => $seActive ? '已启用（接管专业分片 Sitemap）' : '未启用',
                'panel' => ''
            ]
        ];

        return [
            'phpVersion' => PHP_VERSION,
            'hasCurl' => function_exists('curl_init'),
            'hasMbstring' => function_exists('mb_strlen'),
            'isHttps' => $isHttps,
            'rewriteOn' => $rewriteOn,
            'sitemapExpertActive' => $seActive,
            'speedKitActive' => $skActive,
            'securityKitActive' => $secActive,
            'cacheKit' => $ckInfo,
            'ecosystem' => $ecosystem,
            'capabilities' => $capabilities,
            'themeName' => $themeName,
            'themeHeaderOk' => $themeHeaderOk,
            'physicalRobotsExists' => $physicalRobots,
            'physicalSitemapExists' => $physicalSitemap,
            'routeConflicts' => $routeConflicts,
            'tablesReady' => DatabaseMigrator::tablesExist()
        ];
    }

    /**
     * Best-effort check whether active theme header.php/index.php calls ->header(.
     */
    public static function checkThemeCallsHeader(Options $options): bool
    {
        try {
            $headerFile = $options->themeFile((string) $options->theme, 'header.php');
            if (is_file($headerFile)) {
                $content = @file_get_contents($headerFile);
                if (is_string($content) && strpos($content, '->header(') !== false) {
                    return true;
                }
            }

            $indexFile = $options->themeFile((string) $options->theme, 'index.php');
            if (is_file($indexFile)) {
                $content = @file_get_contents($indexFile);
                if (is_string($content) && strpos($content, '->header(') !== false) {
                    return true;
                }
            }
        } catch (Throwable $e) {
            return false;
        }

        return false;
    }

    /**
     * Scan active theme PHP templates for direct unescaped ->title() or ->fields->*() calls.
     *
     * @return array{ok: bool, unescapedFiles: array<int, string>}
     */
    public static function inspectThemeEscaping(?Options $options = null): array
    {
        $options = $options ?? Options::alloc();
        $theme = is_string($options->theme) ? $options->theme : '';
        if ($theme === '') {
            return ['ok' => true, 'unescapedFiles' => []];
        }

        $files = ['header.php', 'index.php', 'post.php', 'page.php', 'archive.php', 'functions.php'];
        $unescaped = [];
        foreach ($files as $file) {
            try {
                $path = $options->themeFile($theme, $file);
                if (!is_file($path)) {
                    continue;
                }
                $code = @file_get_contents($path);
                if (is_string($code) && self::scanTemplateForUnescapedOutput($code)) {
                    $unescaped[] = $file;
                }
            } catch (Throwable $e) {
                continue;
            }
        }

        return ['ok' => $unescaped === [], 'unescapedFiles' => $unescaped];
    }

    /**
     * Token-based scan ignoring PHP comments & whitespace so docblocks and safe property escaping do not false-positive.
     */
    public static function scanTemplateForUnescapedOutput(string $phpCode): bool
    {
        if (strpos($phpCode, '->') === false) {
            return false;
        }
        $tokens = [];
        foreach (token_get_all($phpCode) as $tok) {
            if (is_array($tok)) {
                $id = $tok[0];
                if ($id === T_WHITESPACE || $id === T_COMMENT || $id === T_DOC_COMMENT) {
                    continue;
                }
            }
            $tokens[] = $tok;
        }

        $count = count($tokens);
        $isObjOp = static function (array $tok): bool {
            return (
                isset($tok[0])
                && is_int($tok[0])
                && ($tok[0] === T_OBJECT_OPERATOR || token_name($tok[0]) === 'T_NULLSAFE_OBJECT_OPERATOR')
            );
        };
        for ($i = 0; $i < $count; $i++) {
            if (!is_array($tokens[$i]) || !$isObjOp($tokens[$i])) {
                continue;
            }
            if (
                ($i + 2) < $count
                && is_array($tokens[$i + 1])
                && $tokens[$i + 1][0] === T_STRING
                && $tokens[$i + 2] === '('
                && strtolower($tokens[$i + 1][1]) === 'title'
            ) {
                return true;
            }
            if (
                ($i + 4) < $count
                && is_array($tokens[$i + 1])
                && $tokens[$i + 1][0] === T_STRING
                && strtolower($tokens[$i + 1][1]) === 'fields'
                && is_array($tokens[$i + 2])
                && $isObjOp($tokens[$i + 2])
                && is_array($tokens[$i + 3])
                && $tokens[$i + 3][0] === T_STRING
                && $tokens[$i + 4] === '('
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Heuristic theme technical SEO & anti-back-button-hijacking check (Google Nov 2026 Spam Policy FAQ).
     *
     * @return array{hasViewport: bool, staticRobotsFiles: array<int, string>, backButtonHijackFiles: array<int, string>}
     */
    public static function inspectThemeTechnicalSeo(?Options $options = null): array
    {
        $options = $options ?? Options::alloc();
        $theme = is_string($options->theme) ? $options->theme : '';
        if ($theme === '') {
            return ['hasViewport' => true, 'staticRobotsFiles' => [], 'backButtonHijackFiles' => []];
        }

        $hasViewport = false;
        $viewportChecked = false;
        $staticRobots = [];
        $hijackFiles = [];
        foreach (['header.php', 'footer.php', 'index.php', 'post.php'] as $file) {
            try {
                $path = $options->themeFile($theme, $file);
                if (!is_file($path)) {
                    continue;
                }
                $code = @file_get_contents($path);
                if (!is_string($code) || $code === '') {
                    continue;
                }
                if ($file === 'header.php' || $file === 'index.php') {
                    $viewportChecked = true;
                    if (preg_match('/<meta\b[^>]*\bname\s*=\s*["\']viewport["\']/i', $code) === 1) {
                        $hasViewport = true;
                    }
                }
                if (preg_match('/<meta\b[^>]*\bname\s*=\s*["\']robots["\']/i', $code) === 1) {
                    $staticRobots[] = $file;
                }
                if (
                    preg_match('/history\s*\.\s*(?:pushState|replaceState)\s*\(/i', $code) === 1
                    && preg_match('/\bpopstate\b/i', $code) === 1
                ) {
                    $hijackFiles[] = $file;
                }
            } catch (Throwable $e) {
                continue;
            }
        }

        return [
            'hasViewport' => $viewportChecked ? $hasViewport : true,
            'staticRobotsFiles' => $staticRobots,
            'backButtonHijackFiles' => $hijackFiles
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function loadSitemapExpertConfig(Options $options): array
    {
        set_error_handler(static function (int $errno): bool {
            return $errno === E_WARNING || $errno === E_NOTICE;
        });
        try {
            $cfg = $options->plugin(self::SITEMAP_EXPERT);
            $raw = is_object($cfg) && method_exists($cfg, 'toArray') ? $cfg->toArray() : (array) $cfg;

            return is_array($raw) ? $raw : [];
        } catch (PluginException $e) {
            return [];
        } finally {
            restore_error_handler();
        }
    }

    private static function resolveCapabilityOwner(bool $seActive, bool $seEnabled, bool $skEnabled): string
    {
        if ($seActive && $seEnabled && $skEnabled) {
            return '冲突（两边均已开启）';
        }
        if ($seActive && $seEnabled) {
            return 'SitemapExpert';
        }
        if ($skEnabled) {
            return 'SEOKit';
        }

        return '未启用';
    }
}
