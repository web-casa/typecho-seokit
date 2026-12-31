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
 * Inspects environment health, active theme header compatibility, and SitemapExpert synergy
 * per capability (never blindly assuming an active plugin enabled robots/push).
 */
final class SynergyDetector
{
    public const SITEMAP_EXPERT = 'SitemapExpert';

    public static function isSitemapExpertActive(?Options $options = null): bool
    {
        $options = $options ?? Options::alloc();
        $plugins = $options->plugins;
        if (!is_array($plugins)) {
            return false;
        }
        $activated = $plugins['activated'] ?? null;

        return is_array($activated) && isset($activated[self::SITEMAP_EXPERT]);
    }

    /**
     * @param array<string, mixed> $seokitConfig
     * @return array<string, mixed>
     */
    public static function inspect(array $seokitConfig, ?Options $options = null): array
    {
        $options = $options ?? Options::alloc();
        $seActive = self::isSitemapExpertActive($options);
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
                'conflict' => $seActive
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
                'conflict' => $seActive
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
                'conflict' => $seActive
                    && ((int) ($seCfg['enableBaiduPush'] ?? 0) === 1 || (int) ($seCfg['enableBaiduFastPush'] ?? 0) === 1)
                    && (int) ($seokitConfig['enableBaiduPush'] ?? 0) === 1
            ]
        ];

        $themeName = is_string($options->theme) ? $options->theme : '';
        $themeHeaderOk = self::checkThemeCallsHeader($options);
        $siteUrl = $options->siteUrl;
        $isHttps = strpos(strtolower($siteUrl), 'https://') === 0;
        $rewriteOn = (int) $options->rewrite === 1;

        $physicalRobots = defined('__TYPECHO_ROOT_DIR__')
            && is_file(rtrim(__TYPECHO_ROOT_DIR__, '/\\') . '/robots.txt');
        $physicalSitemap = defined('__TYPECHO_ROOT_DIR__')
            && is_file(rtrim(__TYPECHO_ROOT_DIR__, '/\\') . '/sitemap.xml');

        $routing = is_array($options->routingTable) ? $options->routingTable : [];
        unset($routing[0]);
        $routeConflicts = RouteRegistrar::detectConflicts($seokitConfig, $routing);

        return [
            'phpVersion' => PHP_VERSION,
            'hasCurl' => function_exists('curl_init'),
            'hasMbstring' => function_exists('mb_strlen'),
            'isHttps' => $isHttps,
            'rewriteOn' => $rewriteOn,
            'sitemapExpertActive' => $seActive,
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
     * @return array<string, mixed>
     */
    private static function loadSitemapExpertConfig(Options $options): array
    {
        set_error_handler(static function (int $errno): bool {
            return $errno === E_WARNING || $errno === E_NOTICE;
        });
        try {
            $cfg = $options->plugin(self::SITEMAP_EXPERT);

            return (is_object($cfg) && method_exists($cfg, 'toArray')) ? $cfg->toArray() : (array) $cfg;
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
