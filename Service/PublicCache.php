<?php

declare(strict_types=1);

namespace TypechoPlugin\SEOKit\Service;

use Throwable;
use Typecho\Db;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * Lightweight server-side output cache with revision-counter invalidation,
 * flock anti-stampede locking, and weak/strong ETag 304 helpers.
 * Stored outside webroot (mode 0600) so private/password/noindex changes invalidate immediately.
 */
final class PublicCache
{
    public static function bumpVersion(): void
    {
        try {
            $dir = self::cacheDir();
            self::ensureDir($dir);
            $verFile = $dir . '/version.txt';
            $next = self::readVersion() + 1;
            self::writeFileAtomic($verFile, (string) $next);
        } catch (Throwable $e) {
            DiagnosticLogger::record('cache_bump', $e->getMessage());
        }
    }

    public static function clearAll(): int
    {
        $removed = 0;
        try {
            $dir = self::cacheDir();
            if (!is_dir($dir)) {
                return 0;
            }
            $files = @scandir($dir);
            if (is_array($files)) {
                foreach ($files as $file) {
                    if ($file === '.' || $file === '..' || $file === 'version.txt') {
                        continue;
                    }
                    $full = $dir . '/' . $file;
                    if (is_file($full) && @unlink($full)) {
                        $removed++;
                    }
                }
            }
            self::bumpVersion();
        } catch (Throwable $e) {
            DiagnosticLogger::record('cache_clear', $e->getMessage());
        }

        return $removed;
    }

    /**
     * @return array{version: int, files: int}
     */
    public static function getStatus(): array
    {
        $count = 0;
        try {
            $dir = self::cacheDir();
            if (is_dir($dir)) {
                $files = @scandir($dir);
                if (is_array($files)) {
                    foreach ($files as $file) {
                        if ($file === '.' || $file === '..' || $file === 'version.txt' || substr($file, -5) === '.lock') {
                            continue;
                        }
                        if (is_file($dir . '/' . $file)) {
                            $count++;
                        }
                    }
                }
            }
        } catch (Throwable $e) {
            $count = 0;
        }

        return [
            'version' => self::readVersion(),
            'files' => $count
        ];
    }

    /**
     * Build a cheap invalidation fingerprint sensitive to:
     * - explicit cache version bumps (config/publish/delete/bulk edit)
     * - content row count / max modified / status transitions
     * - seokit_meta max updated_at
     * - safe config snapshot
     *
     * @param array<string, mixed> $config
     */
    public static function buildFingerprint(Db $db, array $config, string $extra = ''): string
    {
        $now = time();
        $contentSig = '0:0:0';
        try {
            $row = $db->fetchRow(
                $db->select(['COUNT(*)' => 'cnt', 'MAX(modified)' => 'max_mod', 'MAX(created)' => 'max_cre'])
                    ->from('table.contents')
                    ->where('type IN ?', ['post', 'page'])
                    ->where('status = ?', 'publish')
                    ->where('created <= ?', $now)
                    ->where("(password IS NULL OR password = '')")
            );
            if (is_array($row)) {
                $contentSig = (string) ((int) ($row['cnt'] ?? 0))
                    . ':' . (string) ((int) ($row['max_mod'] ?? 0))
                    . ':' . (string) ((int) ($row['max_cre'] ?? 0));
            }
        } catch (Throwable $e) {
            $contentSig = 'err';
        }

        $metaSig = '0';
        try {
            $mRow = $db->fetchRow(
                $db->select(['COUNT(*)' => 'cnt', 'MAX(updated_at)' => 'max_upd'])
                    ->from('table.' . DatabaseMigrator::TABLE_META)
            );
            if (is_array($mRow)) {
                $metaSig = (string) ((int) ($mRow['cnt'] ?? 0)) . ':' . (string) ((int) ($mRow['max_upd'] ?? 0));
            }
        } catch (Throwable $e) {
            $metaSig = 'err';
        }

        $cfgHash = hash('sha256', (string) json_encode(ConfigManager::exportSafe($config)));

        return hash('sha256', implode('|', [
            'v' . (string) self::readVersion(),
            $contentSig,
            $metaSig,
            $cfgHash,
            $extra
        ]));
    }

    /**
     * @param callable(): string $generator
     */
    public static function remember(string $namespace, string $fingerprint, int $ttlSeconds, callable $generator): string
    {
        if ($ttlSeconds <= 0) {
            return $generator();
        }

        $dir = self::cacheDir();
        $safeNs = (string) preg_replace('/[^a-zA-Z0-9_\-]/', '_', $namespace);
        $key = hash('sha256', $safeNs . '|' . $fingerprint);
        $cacheFile = $dir . '/' . $safeNs . '-' . substr($key, 0, 24) . '.cache';
        $lockFile = $cacheFile . '.lock';

        $hit = self::readCacheFile($cacheFile, $ttlSeconds);
        if ($hit !== null) {
            return $hit;
        }

        self::ensureDir($dir);
        if (is_link($lockFile)) {
            $fp = false;
        } else {
            $fp = @fopen($lockFile, 'c');
            if ($fp !== false) {
                @flock($fp, LOCK_EX);
            }
        }

        try {
            // Double-check after acquiring lock to avoid thundering herd rebuilds.
            $hitAfterLock = self::readCacheFile($cacheFile, $ttlSeconds);
            if ($hitAfterLock !== null) {
                return $hitAfterLock;
            }

            $body = $generator();
            if ($body !== '') {
                $payload = (string) json_encode(['ts' => time(), 'body' => $body]);
                self::writeFileAtomic($cacheFile, $payload);
            }

            if (random_int(1, 20) === 1) {
                self::gc($dir, max($ttlSeconds * 2, 3600));
            }

            return $body;
        } finally {
            if ($fp !== false) {
                @flock($fp, LOCK_UN);
                @fclose($fp);
            }
        }
    }

    public static function computeEtag(string $body): string
    {
        return '"' . substr(hash('sha256', $body), 0, 32) . '"';
    }

    public static function matchesIfNoneMatch(string $etag, string $headerValue): bool
    {
        $trimmed = TextHelper::trim($headerValue);
        if ($trimmed === '') {
            return false;
        }
        if ($trimmed === '*') {
            return true;
        }
        $normalizedTarget = self::stripWeakPrefix($etag);
        $candidates = explode(',', $trimmed);
        foreach ($candidates as $candidate) {
            $item = self::stripWeakPrefix(TextHelper::trim($candidate));
            if ($item !== '' && hash_equals($normalizedTarget, $item)) {
                return true;
            }
        }

        return false;
    }

    private static function stripWeakPrefix(string $tag): string
    {
        if (strpos($tag, 'W/') === 0) {
            return TextHelper::trim(substr($tag, 2));
        }

        return $tag;
    }

    private static function readCacheFile(string $path, int $ttlSeconds): ?string
    {
        if (!is_file($path)) {
            return null;
        }
        $raw = @file_get_contents($path);
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !isset($decoded['ts'], $decoded['body']) || !is_string($decoded['body'])) {
            return null;
        }
        if ((time() - (int) $decoded['ts']) >= $ttlSeconds) {
            return null;
        }

        return $decoded['body'];
    }

    private static function readVersion(): int
    {
        $verFile = self::cacheDir() . '/version.txt';
        if (!is_file($verFile)) {
            return 1;
        }
        $raw = @file_get_contents($verFile);

        if (!is_string($raw)) {
            return 1;
        }
        $trimmed = TextHelper::trim($raw);

        return is_numeric($trimmed) ? max(1, (int) $trimmed) : 1;
    }

    private static function ensureDir(string $dir): void
    {
        if (is_link($dir)) {
            return;
        }
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
    }

    private static function writeFileAtomic(string $path, string $content): bool
    {
        if (is_link($path)) {
            return false;
        }
        try {
            $suffix = bin2hex(random_bytes(8));
        } catch (Throwable $e) {
            $suffix = (string) getmypid() . '-' . (string) mt_rand();
        }
        $tmp = $path . '.tmp.' . $suffix;
        $fp = @fopen($tmp, 'xb');
        if ($fp === false) {
            return false;
        }
        @chmod($tmp, 0600);
        $ok = fwrite($fp, $content) !== false;
        fclose($fp);
        if (!$ok || !@rename($tmp, $path)) {
            @unlink($tmp);

            return false;
        }

        return true;
    }

    private static function gc(string $dir, int $maxAgeSeconds): void
    {
        try {
            if (!is_dir($dir) || is_link($dir)) {
                return;
            }
            $cutoff = time() - max(300, $maxAgeSeconds);
            $files = @scandir($dir);
            if (!is_array($files)) {
                return;
            }
            foreach ($files as $file) {
                if ($file === '.' || $file === '..' || $file === 'version.txt') {
                    continue;
                }
                $full = $dir . '/' . $file;
                if (is_file($full) && !is_link($full)) {
                    $mtime = @filemtime($full);
                    if ($mtime !== false && $mtime < $cutoff) {
                        @unlink($full);
                    }
                }
            }
        } catch (Throwable $e) {
            // Best-effort cleanup only.
        }
    }

    private static function cacheDir(): string
    {
        $root = defined('__TYPECHO_ROOT_DIR__') ? (string) constant('__TYPECHO_ROOT_DIR__') : '';
        $hash = hash('sha256', $root . '|seokit-cache-v1');

        return rtrim(sys_get_temp_dir(), '/\\') . '/seokit-cache-' . substr($hash, 0, 16);
    }
}
