<?php

declare(strict_types=1);

namespace TypechoPlugin\CacheKit;

// Read-only static-analysis stub matching /home/ivmm/typecho/cachekit/CacheKit.php.
// Excluded from tests/bootstrap.php and dist/SEOKit.zip.
final class CacheKit
{
    public const VERSION = '1.0.1';
    public const CONTRACT_VERSION = 1;

    public static function isAvailable(): bool
    {
        return false;
    }

    /**
     * @return array{
     *   enabled: bool,
     *   configuredDriver: string,
     *   activeDriver: string,
     *   transport: string,
     *   degraded: bool,
     *   lastError: string,
     *   prependReady: bool,
     *   prefix: string,
     *   contractVersion: int
     * }
     */
    public static function status(): array
    {
        return [
            'enabled' => false,
            'configuredDriver' => 'file',
            'activeDriver' => 'none',
            'transport' => 'none',
            'degraded' => false,
            'lastError' => '',
            'prependReady' => false,
            'prefix' => '',
            'contractVersion' => 1
        ];
    }

    /**
     * @param mixed $default
     * @param bool|null $hit
     * @return mixed
     */
    public static function get(string $group, string $key, $default = null, ?bool &$hit = null)
    {
        $hit = false;

        return $default;
    }

    /**
     * @param mixed $value
     */
    public static function set(string $group, string $key, $value, int $ttl = 3600): bool
    {
        return false;
    }

    public static function delete(string $group, string $key): bool
    {
        return false;
    }

    public static function flushGroup(string $group): bool
    {
        return false;
    }

    public static function flushAll(): bool
    {
        return false;
    }
}
