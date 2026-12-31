<?php

declare(strict_types=1);

namespace TypechoPlugin\SEOKit\Service;

use Typecho\Common;
use Typecho\Plugin\Exception as PluginException;
use TypechoPlugin\SEOKit\PublicAction;
use Utils\Helper;
use Widget\Options;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * Atomic, ownership-checked route registrar.
 * Never removes or overwrites routes owned by SitemapExpert or other plugins.
 */
final class RouteRegistrar
{
    public const ROUTE_LLMS = 'seokit_llms_txt';
    public const ROUTE_MARKDOWN = 'seokit_post_markdown';
    public const ROUTE_SITEMAP = 'seokit_fallback_sitemap';
    public const ROUTE_SITEMAP_PAGE = 'seokit_fallback_sitemap_page';
    public const ROUTE_ROBOTS = 'seokit_robots_txt';
    public const ROUTE_INDEXNOW = 'seokit_indexnow_key';

    private const ALL_ROUTES = [
        self::ROUTE_LLMS,
        self::ROUTE_MARKDOWN,
        self::ROUTE_SITEMAP,
        self::ROUTE_SITEMAP_PAGE,
        self::ROUTE_ROBOTS,
        self::ROUTE_INDEXNOW
    ];

    /**
     * Build desired route map from config.
     *
     * @param array<string, mixed> $config
     * @return array<string, array{0: string, 1: string}>
     */
    public static function desiredRoutes(array $config): array
    {
        $desired = [];

        if ((int) ($config['enableLlmsTxt'] ?? 0) === 1) {
            $desired[self::ROUTE_LLMS] = ['/llms.txt', 'llms'];
        }

        if ((int) ($config['enableMarkdownDelivery'] ?? 0) === 1) {
            // Exact numeric route only: never hijack arbitrary *.md files.
            $desired[self::ROUTE_MARKDOWN] = ['/seokit-md/[cid:digital].md', 'markdown'];
        }

        if ((int) ($config['enableFallbackSitemap'] ?? 0) === 1) {
            $desired[self::ROUTE_SITEMAP] = ['/sitemap.xml', 'sitemap'];
            $desired[self::ROUTE_SITEMAP_PAGE] = ['/sitemap-seokit-[page:digital].xml', 'sitemapPage'];
        }

        if ((int) ($config['enableRobotsRoute'] ?? 0) === 1) {
            $desired[self::ROUTE_ROBOTS] = ['/robots.txt', 'robots'];
        }

        $indexNowKey = (string) ($config['indexNowKey'] ?? '');
        if ((int) ($config['enableIndexNow'] ?? 0) === 1 && preg_match('/^[a-f0-9]{32}$/', $indexNowKey) === 1) {
            $desired[self::ROUTE_INDEXNOW] = ['/' . $indexNowKey . '.txt', 'indexnowKey'];
        }

        return $desired;
    }

    /**
     * Detect name or path collisions between desired SEOKit routes and unrelated routes.
     *
     * @param array<string, mixed> $config
     * @param array<string, mixed> $routingTable
     * @return array<string, string> routeName => conflict reason
     */
    public static function detectConflicts(array $config, array $routingTable): array
    {
        $conflicts = [];
        $desired = self::desiredRoutes($config);

        foreach ($desired as $name => $spec) {
            [$desiredUrl] = $spec;
            if (isset($routingTable[$name]) && !self::isOwnedByPlugin($routingTable, $name)) {
                $conflicts[$name] = sprintf('路由名 %s 已被其他组件占用', $name);
                continue;
            }

            $normDesired = self::normalizeRoutePath($desiredUrl);
            foreach ($routingTable as $existingName => $existingSpec) {
                if (!is_array($existingSpec) || !isset($existingSpec['url'])) {
                    continue;
                }
                if (self::isOwnedByPlugin($routingTable, (string) $existingName)) {
                    continue;
                }
                $existingUrl = self::normalizeRoutePath((string) $existingSpec['url']);
                if ($existingUrl === $normDesired) {
                    $conflicts[$name] = sprintf('路径 %s 已被路由 %s 占用', $desiredUrl, (string) $existingName);
                    break;
                }
            }
        }

        return $conflicts;
    }

    /**
     * Synchronize plugin routes safely.
     * When $skipConflicts is true (used in activate()), conflicting routes are skipped cleanly
     * instead of blocking plugin activation.
     *
     * @param array<string, mixed> $config
     * @return array<string, string> skipped conflicts when $skipConflicts is true
     * @throws PluginException
     */
    public static function syncRoutes(array $config, bool $skipConflicts = false): array
    {
        $routingTable = self::getRawRoutingTable();
        $desired = self::desiredRoutes($config);
        $conflicts = self::detectConflicts($config, $routingTable);

        if ($conflicts !== []) {
            if (!$skipConflicts) {
                throw new PluginException(
                    implode('；', array_values($conflicts)) . '。请先停用冲突插件或关闭对应开关。'
                );
            }
            foreach (array_keys($conflicts) as $conflictName) {
                unset($desired[$conflictName]);
            }
        }

        // Remove stale optional routes strictly owned by SEOKit.
        foreach (self::ALL_ROUTES as $name) {
            if (!isset($desired[$name]) && self::isOwnedByPlugin($routingTable, $name)) {
                Helper::removeRoute($name);
                unset($routingTable[$name]);
            }
        }

        // Register desired routes after 'index' so wildcard /[slug].html does not shadow them.
        foreach (array_reverse($desired, true) as $name => $spec) {
            [$url, $action] = $spec;
            $existing = $routingTable[$name] ?? null;
            if (
                is_array($existing)
                && self::isOwnedByPlugin($routingTable, $name)
                && ($existing['url'] ?? '') === $url
                && ($existing['action'] ?? '') === $action
            ) {
                continue;
            }

            if (self::isOwnedByPlugin($routingTable, $name)) {
                Helper::removeRoute($name);
            }

            $after = isset($routingTable['index']) ? 'index' : null;
            Helper::addRoute($name, $url, PublicAction::class, $action, $after);
            $routingTable[$name] = [
                'url' => $url,
                'widget' => PublicAction::class,
                'action' => $action
            ];
        }

        return $conflicts;
    }

    public static function unregisterAll(): void
    {
        $routingTable = self::getRawRoutingTable();
        foreach (self::ALL_ROUTES as $name) {
            if (self::isOwnedByPlugin($routingTable, $name)) {
                Helper::removeRoute($name);
            }
        }
    }

    /**
     * @param array<string, mixed> $routingTable
     */
    public static function isOwnedByPlugin(array $routingTable, string $name): bool
    {
        if (!isset($routingTable[$name]) || !is_array($routingTable[$name])) {
            return false;
        }

        $widget = isset($routingTable[$name]['widget']) ? (string) $routingTable[$name]['widget'] : '';
        if ($widget === '') {
            return false;
        }

        $normalized = Common::nativeClassName(ltrim($widget, '\\'));
        $expected = Common::nativeClassName(PublicAction::class);

        return $normalized === $expected;
    }

    private static function normalizeRoutePath(string $url): string
    {
        $trimmed = TextHelper::trim($url);
        if ($trimmed === '' || $trimmed === '/') {
            return '/';
        }

        return '/' . trim($trimmed, '/');
    }

    /**
     * @return array<string, mixed>
     */
    private static function getRawRoutingTable(): array
    {
        $table = Options::alloc()->routingTable;
        if (!is_array($table)) {
            return [];
        }

        unset($table[0]);

        return $table;
    }
}
