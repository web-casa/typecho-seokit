<?php

declare(strict_types=1);

namespace TypechoPlugin\SEOKit\Service;

use Throwable;
use Widget\Options;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * Zero-coupling soft-dependency bridge connecting SEOKit with sibling ecosystem plugins
 * (CacheKit object cache, SpeedKit full-page cache invalidation, SecurityKit status).
 * Every call degrades cleanly when sibling plugins are absent or deactivated.
 */
final class EcosystemBridge
{
    public const CACHE_GROUP_PUBLIC = 'seokit_public';

    /** @var bool|null */
    private static ?bool $forcedUnavailable = null;

    public static function setForcedUnavailable(?bool $flag): void
    {
        self::$forcedUnavailable = $flag;
    }

    public static function isPluginActive(string $pluginName, ?Options $options = null): bool
    {
        try {
            $options = $options ?? Options::alloc();
            $plugins = $options->plugins;
            if (!is_array($plugins)) {
                return false;
            }
            $activated = $plugins['activated'] ?? null;

            return is_array($activated) && isset($activated[$pluginName]);
        } catch (Throwable $e) {
            if ($options === null && class_exists(\Typecho\Plugin::class, false)) {
                $exported = \Typecho\Plugin::export();
                $activated = $exported['activated'] ?? null;

                return is_array($activated) && isset($activated[$pluginName]);
            }

            return false;
        }
    }

    public static function isCacheKitAvailable(?Options $options = null): bool
    {
        if (self::$forcedUnavailable === true) {
            return false;
        }
        if (!self::isPluginActive('CacheKit', $options)) {
            return false;
        }
        if (!class_exists('\TypechoPlugin\CacheKit\CacheKit')) {
            return false;
        }
        try {
            return \TypechoPlugin\CacheKit\CacheKit::isAvailable();
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * @return array{installed: bool, active: bool, available: bool, driver: string}
     */
    public static function cacheKitStatus(?Options $options = null): array
    {
        $installed =
            class_exists('\TypechoPlugin\CacheKit\CacheKit', false)
            || defined('__TYPECHO_ROOT_DIR__')
            && is_file(rtrim((string) constant('__TYPECHO_ROOT_DIR__'), '/\\') . '/usr/plugins/CacheKit/CacheKit.php');
        $active = self::isPluginActive('CacheKit', $options);
        if (!$active || self::$forcedUnavailable === true || !class_exists('\TypechoPlugin\CacheKit\CacheKit')) {
            return [
                'installed' => $installed,
                'active' => $active,
                'available' => false,
                'driver' => 'none'
            ];
        }
        try {
            $st = \TypechoPlugin\CacheKit\CacheKit::status();

            return [
                'installed' => true,
                'active' => true,
                'available' => \TypechoPlugin\CacheKit\CacheKit::isAvailable(),
                'driver' => (string) ($st['activeDriver'] ?? 'none')
            ];
        } catch (Throwable $e) {
            return [
                'installed' => $installed,
                'active' => $active,
                'available' => false,
                'driver' => 'error'
            ];
        }
    }

    /**
     * @param-out bool $hit
     */
    public static function cacheGet(string $key, ?bool &$hit = null): ?string
    {
        $hit = false;
        if (!self::isCacheKitAvailable()) {
            return null;
        }
        try {
            $innerHit = false;
            $val = \TypechoPlugin\CacheKit\CacheKit::get(self::CACHE_GROUP_PUBLIC, $key, null, $innerHit);
            if ($innerHit === true && is_string($val)) {
                $hit = true;

                return $val;
            }
        } catch (Throwable $e) {
            return null;
        }

        return null;
    }

    public static function cacheSet(string $key, string $value, int $ttl): bool
    {
        if (!self::isCacheKitAvailable() || $ttl <= 0) {
            return false;
        }
        try {
            return \TypechoPlugin\CacheKit\CacheKit::set(self::CACHE_GROUP_PUBLIC, $key, $value, $ttl);
        } catch (Throwable $e) {
            return false;
        }
    }

    public static function cacheFlushPublic(): void
    {
        if (!self::isCacheKitAvailable()) {
            return;
        }
        try {
            \TypechoPlugin\CacheKit\CacheKit::flushGroup(self::CACHE_GROUP_PUBLIC);
        } catch (Throwable $e) {
            DiagnosticLogger::record('cachekit_flush', $e->getMessage());
        }
    }

    public static function purgeSpeedKitAll(?Options $options = null): void
    {
        if (self::$forcedUnavailable === true || !self::isPluginActive('SpeedKit', $options)) {
            return;
        }
        if (!class_exists('\TypechoPlugin\SpeedKit\SpeedKit')) {
            return;
        }
        try {
            \TypechoPlugin\SpeedKit\SpeedKit::purgeAll();
        } catch (Throwable $e) {
            DiagnosticLogger::record('speedkit_purge_all', $e->getMessage());
        }
    }

    /**
     * @param array<int, int> $cids
     */
    public static function purgeSpeedKitContents(array $cids, ?Options $options = null): void
    {
        if (self::$forcedUnavailable === true || $cids === [] || !self::isPluginActive('SpeedKit', $options)) {
            return;
        }
        if (!class_exists('\TypechoPlugin\SpeedKit\SpeedKit')) {
            return;
        }
        $tags = ['HOME', 'ARCH'];
        foreach ($cids as $cid) {
            $intCid = (int) $cid;
            if ($intCid > 0) {
                $tags[] = 'P' . $intCid;
                $tags[] = 'PG' . $intCid;
            }
        }
        try {
            \TypechoPlugin\SpeedKit\SpeedKit::purgeTags(array_values(array_unique($tags)));
        } catch (Throwable $e) {
            DiagnosticLogger::record('speedkit_purge_tags', $e->getMessage());
        }
    }

    public static function purgeSpeedKitTerm(string $taxonomy, int $mid, ?Options $options = null): void
    {
        if (self::$forcedUnavailable === true || $mid <= 0 || !self::isPluginActive('SpeedKit', $options)) {
            return;
        }
        if (!class_exists('\TypechoPlugin\SpeedKit\SpeedKit')) {
            return;
        }
        $prefix = $taxonomy === 'tag' ? 'T' : 'C';
        try {
            \TypechoPlugin\SpeedKit\SpeedKit::purgeTags(['HOME', 'ARCH', $prefix . $mid]);
        } catch (Throwable $e) {
            DiagnosticLogger::record('speedkit_purge_term', $e->getMessage(), $mid);
        }
    }

    /**
     * Invalidate SitemapExpert caches (and revoke/rebuild managed static XML files on v1.1+).
     * On legacy v1.0.x, bumps cache generation and revokes managed static XML if StaticSynchronizer
     * is available, logging a diagnostic note for any follow-up rebuild.
     */
    public static function invalidateSitemapExpert(bool $revokeStatic = true, ?Options $options = null): void
    {
        if (self::$forcedUnavailable === true || !self::isPluginActive('SitemapExpert', $options)) {
            return;
        }
        /** @var class-string $facadeClass */
        $facadeClass = 'TypechoPlugin\\SitemapExpert\\SitemapExpert';
        if (class_exists($facadeClass)) {
            try {
                if (is_callable([$facadeClass, 'invalidate'])) {
                    call_user_func([$facadeClass, 'invalidate'], $revokeStatic);

                    return;
                }
            } catch (Throwable $e) {
                DiagnosticLogger::record('sitemapexpert_invalidate', $e->getMessage());
            }
        }
        /** @var class-string $cacheClass */
        $cacheClass = 'TypechoPlugin\\SitemapExpert\\Service\\CacheStore';
        if (class_exists($cacheClass)) {
            try {
                if (is_callable([$cacheClass, 'bumpGeneration'])) {
                    call_user_func([$cacheClass, 'bumpGeneration'], $revokeStatic);
                }
            } catch (Throwable $e) {
                DiagnosticLogger::record('sitemapexpert_bump', $e->getMessage());
            }
        }
        if ($revokeStatic) {
            /** @var class-string $syncClass */
            $syncClass = 'TypechoPlugin\\SitemapExpert\\Service\\StaticSynchronizer';
            if (class_exists($syncClass) && is_callable([$syncClass, 'revokeAllDetailed'])) {
                try {
                    call_user_func([$syncClass, 'revokeAllDetailed']);
                    DiagnosticLogger::record(
                        'sitemapexpert_legacy_fallback',
                        'Revoked static XML via legacy SitemapExpert fallback; manual or cron rebuild may be required.'
                    );
                } catch (Throwable $e) {
                    DiagnosticLogger::record('sitemapexpert_legacy_revoke', $e->getMessage());
                }
            }
        }
    }

    /**
     * Queue updated published CIDs for SitemapExpert IndexNow/Baidu push without duplicate rebuilds.
     *
     * @param array<int, int> $cids
     */
    public static function notifySitemapExpertUpdatedCids(array $cids, ?Options $options = null): void
    {
        if (self::$forcedUnavailable === true || $cids === [] || !self::isPluginActive('SitemapExpert', $options)) {
            return;
        }
        /** @var class-string $facadeClass */
        $facadeClass = 'TypechoPlugin\\SitemapExpert\\SitemapExpert';
        if (class_exists($facadeClass) && is_callable([$facadeClass, 'notifyCidsUpdated'])) {
            try {
                call_user_func([$facadeClass, 'notifyCidsUpdated'], $cids);

                return;
            } catch (Throwable $e) {
                DiagnosticLogger::record('sitemapexpert_notify_cids', $e->getMessage());
            }
        }
    }
}
