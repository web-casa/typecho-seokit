<?php

declare(strict_types=1);

namespace TypechoPlugin\SitemapExpert {
    // Read-only static-analysis stub matching /home/ivmm/typecho/sitemap/SitemapExpert.php.
    // Excluded from tests/bootstrap.php and dist/SEOKit.zip.
    final class SitemapExpert
    {
        public static function invalidate(bool $revokeStatic = true): void {}

        /**
         * @param array<int, int> $cids
         */
        public static function notifyCidsUpdated(array $cids): void {}
    }
}

namespace TypechoPlugin\SitemapExpert\Service {
    final class LifecycleObserver
    {
        public static function reconcile(int $cid, bool $forceRevoke): void {}
    }

    final class CacheStore
    {
        public static function bumpGeneration(bool $revokeImmediate = false): int
        {
            return 0;
        }
    }

    final class StaticSynchronizer
    {
        /**
         * @return array{ok: bool, removed: array<int, string>, remaining: array<int, string>}
         */
        public static function revokeAllDetailed(): array
        {
            return ['ok' => true, 'removed' => [], 'remaining' => []];
        }
    }
}
