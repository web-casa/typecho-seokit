<?php

declare(strict_types=1);

namespace TypechoPlugin\SpeedKit;

// Read-only static-analysis stub matching /home/ivmm/typecho/speedkit/SpeedKit.php.
// Excluded from tests/bootstrap.php and dist/SEOKit.zip.
final class SpeedKit
{
    public const VERSION = '1.0.1';
    public const CONTRACT_VERSION = 1;

    public static function purgeAll(): void
    {
    }

    /**
     * @param array<int, string> $tags
     */
    public static function purgeTags(array $tags): void
    {
    }

    /**
     * @return array{version: string, contractVersion: int, server: string, cacheKitAvailable: bool}
     */
    public static function status(): array
    {
        return [
            'version' => self::VERSION,
            'contractVersion' => self::CONTRACT_VERSION,
            'server' => 'unknown',
            'cacheKitAvailable' => false
        ];
    }
}
