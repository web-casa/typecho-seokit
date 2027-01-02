<?php

declare(strict_types=1);

namespace TypechoPlugin\SEOKit\Service;

use Throwable;
use Typecho\Db;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * Lightweight server-side output cache with optional CacheKit object-cache acceleration,
 * revision-counter invalidation, flock anti-stampede locking, and weak/strong ETag 304 helpers.
 * Local file fallback lives in protected usr/cache/seokit (or private temp dir during core tests).
 */
final class PublicCache
{
    public static function currentVersion(): int
    {
        return self::readVersion();
    }

    public static function bumpVersion(): void
    {
        try {
            EcosystemBridge::cacheFlushPublic();
            $dir = self::cacheDir();
            self::ensureDir($dir);
            $verFile = $dir . '/version.txt';
            $next = self::readVersion() + 1;
            self::writeFileAtomic($verFile, (string) $next);
        } catch (Throwable $e) {
            DiagnosticLogger::record('cache_bump', $e->getMessage());
        }
    }

    public static function clearAll(bool $removeDir = false): int
    {
        $removed = 0;
        try {
            EcosystemBridge::cacheFlushPublic();
            $dir = self::cacheDir();
            if (!is_dir($dir) || is_link($dir)) {
                return 0;
            }
            $files = @scandir($dir);
            if (is_array($files)) {
                foreach ($files as $file) {
                    if ($file === '.' || $file === '..') {
                        continue;
                    }
                    if (
                        $removeDir === false
                        && (
                            $file === 'version.txt'
                            || $file === '.htaccess'
                            || $file === 'index.php'
                            || substr($file, -5) === '.lock'
                            || strpos($file, '.tmp.') !== false
                        )
                    ) {
                        continue;
                    }
                    $full = $dir . '/' . $file;
                    if (is_file($full) && !is_link($full) && @unlink($full)) {
                        $removed++;
                    }
                }
            }
            if ($removeDir) {
                @rmdir($dir);
            } else {
                self::bumpVersion();
            }
        } catch (Throwable $e) {
            DiagnosticLogger::record('cache_clear', $e->getMessage());
        }

        return $removed;
    }

    /**
     * @return array{version: int, files: int, backend: string}
     */
    public static function getStatus(): array
    {
        $count = 0;
        try {
            $dir = self::cacheDir();
            if (is_dir($dir) && !is_link($dir)) {
                $files = @scandir($dir);
                if (is_array($files)) {
                    foreach ($files as $file) {
                        if (
                            $file === '.'
                            || $file === '..'
                            || $file === 'version.txt'
                            || $file === '.htaccess'
                            || $file === 'index.php'
                            || substr($file, -5) === '.lock'
                        ) {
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

        $ck = EcosystemBridge::cacheKitStatus();
        $backend = $ck['available'] ? 'cachekit:' . $ck['driver'] : 'file';

        return [
            'version' => self::readVersion(),
            'files' => $count,
            'backend' => $backend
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
    public static function buildFingerprint(Db $db, array $config, string $extra = '', ?int $now = null): string
    {
        $cutoff = $now ?? time();
        $contentSig = '0:0:0';
        try {
            $row = $db->fetchRow(
                $db
                    ->select(['COUNT(*)' => 'cnt', 'MAX(modified)' => 'max_mod', 'MAX(created)' => 'max_cre'])
                    ->from('table.contents')
                    ->where('type IN ?', ['post', 'page'])
                    ->where('status = ?', 'publish')
                    ->where('created <= ?', $cutoff)
                    ->where("(password IS NULL OR password = '')")
            );
            if (is_array($row)) {
                $contentSig =
                    (string) (int) ($row['cnt'] ?? 0)
                    . ':'
                    . (string) (int) ($row['max_mod'] ?? 0)
                    . ':'
                    . (string) (int) ($row['max_cre'] ?? 0);
            }
        } catch (Throwable $e) {
            $contentSig = 'err';
        }

        $metaSig = '0';
        try {
            $mRow = $db->fetchRow($db->select(['COUNT(*)' => 'cnt', 'MAX(updated_at)' => 'max_upd'])->from('table.'
            . DatabaseMigrator::TABLE_META));
            if (is_array($mRow)) {
                $metaSig = (string) (int) ($mRow['cnt'] ?? 0) . ':' . (string) (int) ($mRow['max_upd'] ?? 0);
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
     * Non-blocking read from CacheKit (if available) with file-cache fallback for oversized objects.
     * Set $fileOnly=true for long-lived fallback snapshots that must survive CacheKit flushGroup().
     */
    public static function get(string $namespace, string $fingerprint, int $ttlSeconds, bool $fileOnly = false): ?string
    {
        if ($ttlSeconds <= 0) {
            return null;
        }

        $safeNs = (string) preg_replace('/[^a-zA-Z0-9_\-]/', '_', $namespace);
        $ckKey = $safeNs . ':' . $fingerprint;
        if (!$fileOnly && EcosystemBridge::isCacheKitAvailable()) {
            $ckHit = false;
            $ckVal = EcosystemBridge::cacheGet($ckKey, $ckHit);
            if ($ckHit === true && $ckVal !== null) {
                return $ckVal;
            }
        }

        $cacheFile = self::cacheFilePath($safeNs, $fingerprint);

        return self::readCacheFile($cacheFile, $ttlSeconds);
    }

    /**
     * Write payload into CacheKit (if available), transparently falling back to protected
     * file cache when CacheKit rejects oversized payloads (e.g. >4 MiB) or is unavailable.
     * Set $fileOnly=true for long-lived fallback snapshots that must survive CacheKit flushGroup().
     */
    public static function put(
        string $namespace,
        string $fingerprint,
        string $body,
        int $ttlSeconds,
        bool $fileOnly = false
    ): bool {
        if ($ttlSeconds <= 0 || $body === '') {
            return false;
        }

        $safeNs = (string) preg_replace('/[^a-zA-Z0-9_\-]/', '_', $namespace);
        $ckKey = $safeNs . ':' . $fingerprint;
        if (!$fileOnly && EcosystemBridge::isCacheKitAvailable()) {
            if (EcosystemBridge::cacheSet($ckKey, $body, $ttlSeconds)) {
                return true;
            }
            DiagnosticLogger::record('cache_put_fallback', 'CacheKit 拒写，已回退文件缓存：' . $safeNs);
        }

        $dir = self::cacheDir();
        self::ensureDir($dir);
        $cacheFile = self::cacheFilePath($safeNs, $fingerprint);
        $now = time();
        $payload = (string) json_encode(['ts' => $now, 'exp' => $now + $ttlSeconds, 'body' => $body]);
        $ok = self::writeFileAtomic($cacheFile, $payload);
        if (!$ok) {
            DiagnosticLogger::record('cache_put', '缓存文件写入失败：' . $safeNs);
        }

        if (random_int(1, 20) === 1) {
            self::gc($dir, max($ttlSeconds * 2, 3600));
        }

        return $ok;
    }

    /**
     * Acquire a single-flight file lock to prevent thundering-herd rebuilds.
     * Returns a lock resource on success, false if busy (when $blocking is false),
     * or null if locking is unavailable in the environment.
     *
     * @return resource|false|null
     */
    public static function acquireLock(string $name, bool $blocking = false)
    {
        $safe = (string) preg_replace('/[^a-zA-Z0-9_\-]/', '_', $name);
        $dir = self::cacheDir();
        self::ensureDir($dir);
        $lockFile = $dir . '/' . $safe . '.lock';
        if (is_link($lockFile)) {
            return null;
        }
        $fp = @fopen($lockFile, 'c');
        if ($fp === false) {
            return null;
        }
        $flags = $blocking ? LOCK_EX : LOCK_EX | LOCK_NB;
        if (!@flock($fp, $flags)) {
            @fclose($fp);

            return false;
        }
        @touch($lockFile);

        return $fp;
    }

    /**
     * @param resource|false|null $handle
     */
    public static function releaseLock($handle): void
    {
        if (is_resource($handle)) {
            @flock($handle, LOCK_UN);
            @fclose($handle);
        }
    }

    /**
     * @param callable(): string $generator
     */
    public static function remember(
        string $namespace,
        string $fingerprint,
        int $ttlSeconds,
        callable $generator
    ): string {
        if ($ttlSeconds <= 0) {
            return $generator();
        }

        $safeNs = (string) preg_replace('/[^a-zA-Z0-9_\-]/', '_', $namespace);
        $ckKey = $safeNs . ':' . $fingerprint;
        if (EcosystemBridge::isCacheKitAvailable()) {
            $ckHit = false;
            $ckVal = EcosystemBridge::cacheGet($ckKey, $ckHit);
            if ($ckHit === true && $ckVal !== null) {
                return $ckVal;
            }
            $body = $generator();
            if ($body !== '') {
                EcosystemBridge::cacheSet($ckKey, $body, $ttlSeconds);
            }

            return $body;
        }

        $dir = self::cacheDir();
        $cacheFile = self::cacheFilePath($safeNs, $fingerprint);
        // Bounded 16-slot lock pool prevents per-fingerprint .lock file accumulation.
        $slot = hexdec(substr(hash('sha256', $safeNs . '|' . $fingerprint), 0, 2)) % 16;
        $lockFile = $dir . '/remember_' . (string) $slot . '.lock';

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
                $now = time();
                $payload = (string) json_encode(['ts' => $now, 'exp' => $now + $ttlSeconds, 'body' => $body]);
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

    private static function cacheFilePath(string $safeNs, string $fingerprint): string
    {
        $key = hash('sha256', $safeNs . '|' . $fingerprint);

        return self::cacheDir() . '/' . $safeNs . '-' . substr($key, 0, 24) . '.cache';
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
        if (isset($decoded['exp']) && is_numeric($decoded['exp'])) {
            if (time() >= (int) $decoded['exp']) {
                return null;
            }
        } elseif ((time() - (int) $decoded['ts']) >= $ttlSeconds) {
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
        if (is_dir($dir) && strpos($dir, '/usr/cache/seokit') !== false) {
            $ht = $dir . '/.htaccess';
            if (!is_file($ht) && !is_link($ht)) {
                @file_put_contents($ht, "Require all denied\nDeny from all\n", LOCK_EX);
                @chmod($ht, 0644);
            }
            $idx = $dir . '/index.php';
            if (!is_file($idx) && !is_link($idx)) {
                @file_put_contents($idx, "<?php http_response_code(403); exit;\n", LOCK_EX);
                @chmod($idx, 0644);
            }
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
            $now = time();
            $cutoff = $now - max(300, $maxAgeSeconds);
            $tmpCutoff = $now - 3600;
            $files = @scandir($dir);
            if (!is_array($files)) {
                return;
            }
            foreach ($files as $file) {
                if (
                    $file === '.'
                    || $file === '..'
                    || $file === 'version.txt'
                    || $file === '.htaccess'
                    || $file === 'index.php'
                    || substr($file, -5) === '.lock'
                ) {
                    continue;
                }
                $full = $dir . '/' . $file;
                if (!is_file($full) || is_link($full)) {
                    continue;
                }
                $mtime = @filemtime($full);
                if (strpos($file, '.tmp.') !== false) {
                    if ($mtime !== false && $mtime < $tmpCutoff) {
                        @unlink($full);
                    }
                    continue;
                }
                // Respect each cache entry's embedded expiration so short-TTL writes never evict 7-day snapshots.
                $raw = @file_get_contents($full);
                if (is_string($raw) && $raw !== '') {
                    $decoded = json_decode($raw, true);
                    if (is_array($decoded) && isset($decoded['exp']) && is_numeric($decoded['exp'])) {
                        if ($now >= (int) $decoded['exp']) {
                            @unlink($full);
                        }
                        continue;
                    }
                }
                if ($mtime !== false && $mtime < $cutoff) {
                    @unlink($full);
                }
            }
        } catch (Throwable $e) {
            // Best-effort cleanup only.
        }
    }

    private static function cacheDir(): string
    {
        $root = defined('__TYPECHO_ROOT_DIR__') ? rtrim((string) constant('__TYPECHO_ROOT_DIR__'), '/\\') : '';
        if ($root !== '' && strpos($root, '.cache/typecho-cores') === false) {
            $usrDir = $root . '/usr';
            $primary = $usrDir . '/cache/seokit';
            if (is_dir($primary) && !is_link($primary) && is_writable($primary)) {
                return $primary;
            }
            if (is_dir($usrDir) && !is_link($usrDir) && is_writable($usrDir)) {
                return $primary;
            }
        }
        $hash = hash('sha256', $root . '|seokit-cache-v1');

        return rtrim(sys_get_temp_dir(), '/\\') . '/seokit-cache-' . substr($hash, 0, 16);
    }
}
