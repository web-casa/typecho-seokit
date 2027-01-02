<?php

declare(strict_types=1);

namespace TypechoPlugin\SEOKit\Service;

use Throwable;
use Typecho\Db;
use Widget\Options;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * Safe redirect manager (301/302/307/308/410/451) with path_hash unique indexing,
 * segment-boundary prefix matching, chain flattening & cycle breaking, admin/API exclusions,
 * and ring-buffered query-stripped 404 monitor.
 */
final class RedirectManager
{
    public const VALID_STATUS_CODES = [301, 302, 307, 308, 410, 451];
    public const VALID_MATCH_TYPES = ['exact', 'prefix'];

    private const SKIP_PREFIXES = [
        '/action/',
        '/seokit-md/',
        '/sitemap.xml',
        '/sitemap.xsl',
        '/sitemap-',
        '/robots.txt',
        '/llms.txt'
    ];

    private const NOISY_404_EXTENSIONS = [
        'ico',
        'png',
        'jpg',
        'jpeg',
        'gif',
        'webp',
        'svg',
        'bmp',
        'avif',
        'css',
        'js',
        'map',
        'woff',
        'woff2',
        'ttf',
        'eot',
        'env',
        'git',
        'php',
        'asp',
        'aspx',
        'jsp'
    ];

    public static function pathHash(string $matchType, string $normalizedPath): string
    {
        return hash('sha256', $matchType . ':' . $normalizedPath);
    }

    /**
     * Check whether a request path MUST bypass redirects so admin/API/SEO endpoints are never locked out.
     */
    public static function isProtectedPath(string $path): bool
    {
        $norm = TextHelper::normalizePath($path);
        $adminDir = defined('__TYPECHO_ADMIN_DIR__') ? (string) constant('__TYPECHO_ADMIN_DIR__') : '/admin/';
        $adminNorm = TextHelper::normalizePath($adminDir);

        if ($norm === $adminNorm || strpos($norm, $adminNorm . '/') === 0) {
            return true;
        }

        foreach (self::SKIP_PREFIXES as $prefix) {
            $trimPrefix = rtrim($prefix, '/');
            if (substr($prefix, -1) === '/') {
                if ($norm === $trimPrefix || strpos($norm, $prefix) === 0) {
                    return true;
                }
            } elseif (strpos($norm, $prefix) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Validate and save a redirect rule with automatic chain flattening and cycle prevention.
     *
     * @return array{ok: bool, error: string, id: int, warning?: string}
     */
    public static function saveRule(
        Db $db,
        string $rawSource,
        string $matchType,
        string $rawTarget,
        int $statusCode,
        string $note = '',
        bool $allowExternal = false,
        int $enabled = 1,
        bool $skipCycleCheck = false
    ): array {
        $matchType = in_array($matchType, self::VALID_MATCH_TYPES, true) ? $matchType : 'exact';
        if (!in_array($statusCode, self::VALID_STATUS_CODES, true)) {
            return ['ok' => false, 'error' => '不支持的状态码。', 'id' => 0];
        }

        $sourcePath = TextHelper::normalizePath($rawSource);
        if ($sourcePath === '/') {
            return ['ok' => false, 'error' => '禁止将站点头路径 "/" 配置为重定向源。', 'id' => 0];
        }
        if (self::isProtectedPath($sourcePath)) {
            return ['ok' => false, 'error' => '该路径属于后台、Action 或系统保留端点，禁止重定向。', 'id' => 0];
        }

        $isGone = $statusCode === 410 || $statusCode === 451;
        $targetUrl = '';
        if (!$isGone) {
            $targetUrl = TextHelper::sanitizeUrl($rawTarget, true);
            if ($targetUrl === '') {
                return ['ok' => false, 'error' => '目标 URL 无效或包含非法协议/字符。', 'id' => 0];
            }
            $isExternal = $targetUrl[0] !== '/';
            if ($isExternal && !$allowExternal) {
                return [
                    'ok' => false,
                    'error' => '默认仅允许同站相对路径重定向；外链跳转需管理员开启允许外链开关。',
                    'id' => 0
                ];
            }
            if (!$isExternal) {
                $suffixParts = '';
                $qPos = strpos($targetUrl, '?');
                $hPos = strpos($targetUrl, '#');
                $cutPos = false;
                if ($qPos !== false && $hPos !== false) {
                    $cutPos = min($qPos, $hPos);
                } elseif ($qPos !== false) {
                    $cutPos = $qPos;
                } elseif ($hPos !== false) {
                    $cutPos = $hPos;
                }
                if ($cutPos !== false) {
                    $suffixParts = substr($targetUrl, $cutPos);
                    $targetPathOnly = substr($targetUrl, 0, $cutPos);
                } else {
                    $targetPathOnly = $targetUrl;
                }
                $normPath = TextHelper::normalizePath($targetPathOnly);
                $normTarget = $normPath . $suffixParts;
                if ($normPath === $sourcePath && $suffixParts === '') {
                    return ['ok' => false, 'error' => '源路径与目标路径相同，将造成自环重定向。', 'id' => 0];
                }
                if ($matchType === 'prefix' && strpos($normPath, $sourcePath . '/') === 0) {
                    return [
                        'ok' => false,
                        'error' => '前缀重定向目标禁止位于源前缀目录之下，避免子路径拼接导致无限增长循环。',
                        'id' => 0
                    ];
                }
                $targetUrl = $normTarget;
            }
        }

        // Cycle prevention across both exact and prefix rules (accounting for prefix suffix resolution).
        if (!$skipCycleCheck && !$isGone && $targetUrl !== '' && $targetUrl[0] === '/') {
            if ($matchType === 'prefix') {
                $prefixLoop = self::hasCrossRuleCycle($db, $sourcePath, $matchType, $targetUrl);
                if ($prefixLoop) {
                    return [
                        'ok' => false,
                        'error' => '检测到跨规则循环重定向（含前缀子路径拼接），已拒绝保存。',
                        'id' => 0
                    ];
                }
            } else {
                $finalTarget = self::resolveChainTarget($db, $sourcePath, $targetUrl);
                if ($finalTarget === null) {
                    return ['ok' => false, 'error' => '检测到循环重定向（A → B → A），已拒绝保存。', 'id' => 0];
                }
                if (self::hasCrossRuleCycle($db, $sourcePath, $matchType, $finalTarget)) {
                    return ['ok' => false, 'error' => '检测到与前缀规则形成的循环重定向，已拒绝保存。', 'id' => 0];
                }
                $targetUrl = $finalTarget;

                // Flatten existing rules that pointed directly to $sourcePath so they jump straight to $targetUrl.
                $existingIncoming = $db->fetchAll(
                    $db
                        ->select('id', 'source_path')
                        ->from('table.' . DatabaseMigrator::TABLE_REDIRECTS)
                        ->where('match_type = ?', 'exact')
                        ->where('target_url = ?', $sourcePath)
                );
                foreach ($existingIncoming as $row) {
                    if (!is_array($row) || !isset($row['id'])) {
                        continue;
                    }
                    if ((string) ($row['source_path'] ?? '') === $targetUrl) {
                        $db->query(
                            $db->delete('table.' . DatabaseMigrator::TABLE_REDIRECTS)->where(
                                'id = ?',
                                (int) $row['id']
                            ),
                            Db::WRITE
                        );
                    } else {
                        $db->query(
                            $db
                                ->update('table.' . DatabaseMigrator::TABLE_REDIRECTS)
                                ->rows(['target_url' => $targetUrl])
                                ->where('id = ?', (int) $row['id']),
                            Db::WRITE
                        );
                    }
                }
            }
        }

        $hash = self::pathHash($matchType, $sourcePath);
        $now = time();
        $data = [
            'path_hash' => $hash,
            'source_path' => TextHelper::substr($sourcePath, 0, 500),
            'match_type' => $matchType,
            'target_url' => TextHelper::substr($targetUrl, 0, 500),
            'status_code' => $statusCode,
            'enabled' => $enabled === 1 ? 1 : 0,
            'note' => TextHelper::substr(TextHelper::collapseWhitespace(TextHelper::cleanUtf8($note)), 0, 191)
        ];

        $existing = $db->fetchRow(
            $db
                ->select('id')
                ->from('table.' . DatabaseMigrator::TABLE_REDIRECTS)
                ->where('path_hash = ?', $hash)
                ->limit(1)
        );
        $soft404Warning = '';
        if (!$isGone && $targetUrl === '/') {
            $soft404Warning = '注意：Google 官方 404 排查指南提醒，将无等价替代页的失效 URL 重定向至首页 "/" 易被识别为 Soft 404；若内容已永久下线无替代页，建议改用 410 Gone。';
        }

        if (is_array($existing) && isset($existing['id'])) {
            $id = (int) $existing['id'];
            $db->query(
                $db
                    ->update('table.' . DatabaseMigrator::TABLE_REDIRECTS)
                    ->rows($data)
                    ->where('id = ?', $id),
                Db::WRITE
            );
            PublicCache::bumpVersion();

            $res = ['ok' => true, 'error' => '', 'id' => $id];
            if ($soft404Warning !== '') {
                $res['warning'] = $soft404Warning;
            }

            return $res;
        }

        $data['hits'] = 0;
        $data['last_hit_at'] = 0;
        $data['created_at'] = $now;
        $id = (int) $db->query($db->insert('table.' . DatabaseMigrator::TABLE_REDIRECTS)->rows($data), Db::WRITE);
        PublicCache::bumpVersion();

        $res = ['ok' => true, 'error' => '', 'id' => $id];
        if ($soft404Warning !== '') {
            $res['warning'] = $soft404Warning;
        }

        return $res;
    }

    /**
     * Resolve effective redirect target for a matched rule.
     * Prefix rules preserve the remaining subpath when the target is a directory/prefix URL
     * rather than '/' or a specific file endpoint (.html/.php/.xml/.txt/.md/.pdf/.json).
     *
     * @param array<string, mixed> $rule
     */
    public static function resolveMatchedTarget(array $rule, string $matchedLocalPath): string
    {
        $target = (string) ($rule['target_url'] ?? '');
        if ($target === '' || (string) ($rule['match_type'] ?? 'exact') !== 'prefix') {
            return $target;
        }
        $src = TextHelper::normalizePath((string) ($rule['source_path'] ?? ''));
        if ($src === '/' || strpos($matchedLocalPath, $src) !== 0) {
            return $target;
        }
        $suffix = substr($matchedLocalPath, strlen($src));
        if ($suffix === '' || $suffix === '/' || $target === '/') {
            return $target;
        }
        if (strpos($target, '?') !== false || strpos($target, '#') !== false) {
            return $target;
        }
        $targetPath = parse_url($target, PHP_URL_PATH);
        if (is_string($targetPath) && preg_match('/\.(?:html?|php|xml|txt|md|pdf|json)$/i', $targetPath) === 1) {
            return $target;
        }

        return rtrim($target, '/') . '/' . ltrim($suffix, '/');
    }

    /**
     * Find matching enabled redirect rule for a request path.
     * Exact matches run O(1) on path_hash and double-check source_path;
     * prefix matches respect strict path-segment boundaries and choose longest prefix first.
     *
     * @return array<string, mixed>|null
     */
    public static function matchRule(Db $db, string $rawRequestPath): ?array
    {
        $path = TextHelper::normalizePath($rawRequestPath);
        if ($path === '/' || self::isProtectedPath($path)) {
            return null;
        }

        try {
            $hash = self::pathHash('exact', $path);
            $exact = $db->fetchRow(
                $db
                    ->select()
                    ->from('table.' . DatabaseMigrator::TABLE_REDIRECTS)
                    ->where('enabled = ? AND match_type = ? AND path_hash = ?', 1, 'exact', $hash)
                    ->limit(1)
            );
            if (is_array($exact) && (string) ($exact['source_path'] ?? '') === $path) {
                return $exact;
            }

            $prefixes = $db->fetchAll(
                $db
                    ->select()
                    ->from('table.' . DatabaseMigrator::TABLE_REDIRECTS)
                    ->where('enabled = ? AND match_type = ?', 1, 'prefix')
            );
            $bestMatch = null;
            $bestLen = -1;
            foreach ($prefixes as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $src = (string) ($row['source_path'] ?? '');
                if ($src === '' || $src === '/') {
                    continue;
                }
                // Strict path-segment boundary: /old matches /old and /old/foo, never /older.
                if ($path === $src || strpos($path, $src . '/') === 0) {
                    $len = strlen($src);
                    if ($len > $bestLen) {
                        $bestLen = $len;
                        $bestMatch = $row;
                    }
                }
            }

            return $bestMatch;
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * Hook: index.php:begin — intercept GET/HEAD requests matching active redirect rules.
     */
    public static function dispatch(): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if ($method !== 'GET' && $method !== 'HEAD') {
            return;
        }

        try {
            $options = Options::alloc();
            $config = ConfigManager::load($options);
            if ((int) $config['enableRedirects'] !== 1) {
                return;
            }
            $requestUri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
            $rawPath = parse_url($requestUri, PHP_URL_PATH);
            $path = is_string($rawPath) ? $rawPath : '/';

            $db = Db::get();
            $resolver = new TrustedUrlResolver($db, $options);
            $localPath = $resolver->toLocalPath($path) ?? TextHelper::normalizePath($path);
            if (strpos($localPath, '/index.php/') === 0) {
                $localPath = TextHelper::normalizePath(substr($localPath, 10));
            }

            $rule = self::matchRule($db, $localPath);
            if ($rule === null) {
                return;
            }

            $id = (int) ($rule['id'] ?? 0);
            $status = (int) ($rule['status_code'] ?? 301);
            $target = (string) ($rule['target_url'] ?? '');

            if ($id > 0) {
                $db->query(
                    $db
                        ->update('table.' . DatabaseMigrator::TABLE_REDIRECTS)
                        ->expression('hits', 'hits + 1')
                        ->rows(['last_hit_at' => time()])
                        ->where('id = ?', $id),
                    Db::WRITE
                );
            }

            if ($status === 410 || $status === 451) {
                $label = $status === 410 ? '410 Gone' : '451 Unavailable For Legal Reasons';
                // Drain Typecho Common::init() ob_start callback so Response::sendHeaders()
                // never overwrites our status with 200 or hits missing HTTP_CODE[451] on exit.
                while (($lvl = ob_get_level()) > 0 && @ob_end_clean() && ob_get_level() < $lvl) {
                    // Stop if a non-removable buffer exists.
                }
                if (!headers_sent()) {
                    header('HTTP/1.1 ' . $label, true, $status);
                    header('Status: ' . $label, true, $status);
                    header('Content-Type: text/plain; charset=UTF-8', true);
                    http_response_code($status);
                }
                echo $label;
                exit;
            }

            $rawFixedTarget = $target;
            $target = self::resolveMatchedTarget($rule, $localPath);
            if ($target === '') {
                return;
            }
            if (
                (string) ($rule['match_type'] ?? 'exact') === 'prefix'
                && $target !== $rawFixedTarget
                && $target[0] === '/'
            ) {
                $resolvedPathOnly = TextHelper::normalizePath($target);
                $revRule = self::matchRule($db, $resolvedPathOnly);
                if (
                    is_array($revRule)
                    && (string) ($revRule['match_type'] ?? '') === 'exact'
                    && TextHelper::normalizePath((string) ($revRule['target_url'] ?? '')) === $localPath
                ) {
                    $target = $rawFixedTarget;
                }
            }
            $location = $target[0] === '/' ? $resolver->absolutize($target) : TextHelper::sanitizeUrl($target, false);
            if ($location === '') {
                return;
            }

            // Drain Typecho Common::init() output buffer so Response::sendHeaders() cannot
            // overwrite 301/302/307/308 back to 200 (Apache/Caddy) or 302 (Nginx/LiteHTTPD).
            while (($lvl = ob_get_level()) > 0 && @ob_end_clean() && ob_get_level() < $lvl) {
                // Stop if a non-removable buffer exists.
            }
            if (!headers_sent()) {
                $reason = self::redirectReason($status);
                $location = str_replace(["\r", "\n", "\0"], '', $location);
                header('HTTP/1.1 ' . $status . ' ' . $reason, true, $status);
                header('Status: ' . $status . ' ' . $reason, true, $status);
                header('Location: ' . $location, true, $status);
                http_response_code($status);
            }
            exit;
        } catch (Throwable $e) {
            // Never break front-end rendering if redirect lookup fails.
        }
    }

    public static function redirectReason(int $status): string
    {
        switch ($status) {
            case 301:
                return 'Moved Permanently';
            case 302:
                return 'Found';
            case 307:
                return 'Temporary Redirect';
            case 308:
                return 'Permanent Redirect';
            case 410:
                return 'Gone';
            case 451:
                return 'Unavailable For Legal Reasons';
            default:
                return 'Found';
        }
    }

    /**
     * Record a 404 path (query string stripped, bot noise extensions filtered, ring-capped).
     */
    public static function log404(Db $db, string $rawUri, string $rawReferer, string $rawUa, int $maxRows = 500): void
    {
        $path = TextHelper::normalizePath($rawUri);
        if ($path === '/' || self::isProtectedPath($path) || self::isNoisyAssetPath($path)) {
            return;
        }
        $path = TextHelper::substr($path, 0, 255);
        $referer = '';
        if ($rawReferer !== '') {
            $refClean = TextHelper::sanitizeUrl($rawReferer, true);
            if ($refClean !== '') {
                // Strip query string from referer to avoid persisting private tokens/PII.
                $qPos = strpos($refClean, '?');
                $referer = TextHelper::substr($qPos !== false ? substr($refClean, 0, $qPos) : $refClean, 0, 255);
            }
        }
        $ua = TextHelper::substr(TextHelper::collapseWhitespace(TextHelper::cleanUtf8($rawUa)), 0, 191);
        $hash = hash('sha256', $path);
        $now = time();

        try {
            $existing = $db->fetchRow(
                $db
                    ->select('id')
                    ->from('table.' . DatabaseMigrator::TABLE_LOGS_404)
                    ->where('path_hash = ?', $hash)
                    ->limit(1)
            );
            if (is_array($existing) && isset($existing['id'])) {
                $db->query(
                    $db
                        ->update('table.' . DatabaseMigrator::TABLE_LOGS_404)
                        ->expression('hits', 'hits + 1')
                        ->rows(['last_seen_at' => $now, 'referer' => $referer, 'user_agent' => $ua])
                        ->where('id = ?', (int) $existing['id']),
                    Db::WRITE
                );

                return;
            }

            $db->query($db->insert('table.' . DatabaseMigrator::TABLE_LOGS_404)->rows([
                'path_hash' => $hash,
                'request_path' => $path,
                'referer' => $referer,
                'user_agent' => $ua,
                'hits' => 1,
                'first_seen_at' => $now,
                'last_seen_at' => $now
            ]), Db::WRITE);

            self::enforce404Cap($db, max(10, $maxRows));
        } catch (Throwable $e) {
            // Never disrupt 404 responses on logging failure.
        }
    }

    /**
     * Hook: Widget\Archive::error404Handle
     *
     * @param object $archive
     */
    public static function onError404($archive): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }
        try {
            $options = Options::alloc();
            $config = ConfigManager::load($options);
            if ((int) $config['enable404Monitor'] !== 1) {
                return;
            }
            $db = Db::get();
            $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
            $referer = (string) ($_SERVER['HTTP_REFERER'] ?? '');
            $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
            self::log404($db, $uri, $referer, $ua, (int) $config['max404Logs']);
        } catch (Throwable $e) {
            // Do not break 404 rendering.
        }
    }

    private static function enforce404Cap(Db $db, int $maxRows): void
    {
        $cntObj = $db->fetchObject($db->select(['COUNT(*)' => 'cnt'])->from('table.'
        . DatabaseMigrator::TABLE_LOGS_404));
        $total = is_object($cntObj) ? (int) $cntObj->cnt : 0;
        $overflow = $total - $maxRows;
        if ($overflow <= 0) {
            return;
        }

        $oldRows = $db->fetchAll(
            $db
                ->select('id')
                ->from('table.' . DatabaseMigrator::TABLE_LOGS_404)
                ->order('last_seen_at', Db::SORT_ASC)
                ->order('id', Db::SORT_ASC)
                ->limit($overflow)
        );
        $ids = [];
        foreach ($oldRows as $row) {
            if (is_array($row) && isset($row['id'])) {
                $ids[] = (int) $row['id'];
            }
        }
        if ($ids !== []) {
            $db->query($db->delete('table.' . DatabaseMigrator::TABLE_LOGS_404)->where('id IN ?', $ids), Db::WRITE);
        }
    }

    /**
     * Indexed O(1)-exact / descending-prefix cycle check preserving 410/451/external terminal rules.
     * Only probes the changed rule and direct prefix neighbors instead of rescanning the full table.
     */
    private static function hasCrossRuleCycle(Db $db, string $sourcePath, string $matchType, string $targetUrl): bool
    {
        try {
            $all = $db->fetchAll(
                $db
                    ->select('source_path', 'match_type', 'target_url', 'status_code')
                    ->from('table.' . DatabaseMigrator::TABLE_REDIRECTS)
                    ->where('enabled = ?', 1)
            );
        } catch (Throwable $e) {
            return false;
        }

        $exactMap = [];
        $prefixList = [];
        $addRule = static function (string $src, string $mt, string $tgt, int $code) use (
            &$exactMap,
            &$prefixList
        ): void {
            if ($src === '/') {
                return;
            }
            $entry = [
                'source_path' => $src,
                'match_type' => $mt,
                'target_url' => $tgt,
                'status_code' => $code,
                'terminal' => $code === 410 || $code === 451 || $tgt === '' || $tgt[0] !== '/'
            ];
            if ($mt === 'exact') {
                $exactMap[$src] = $entry;
            } else {
                $prefixList[] = $entry;
            }
        };

        foreach ($all as $r) {
            if (!is_array($r)) {
                continue;
            }
            $src = TextHelper::normalizePath((string) ($r['source_path'] ?? ''));
            $mt = (string) ($r['match_type'] ?? 'exact');
            $tgt = (string) ($r['target_url'] ?? '');
            $code = (int) ($r['status_code'] ?? 301);
            if ($src === $sourcePath && $mt === $matchType) {
                continue;
            }
            $addRule($src, $mt, $tgt, $code);
        }
        $addRule($sourcePath, $matchType, $targetUrl, 301);

        usort($prefixList, static function (array $a, array $b): int {
            return strlen($b['source_path']) <=> strlen($a['source_path']);
        });

        $matchFromIndex = static function (string $path) use (&$exactMap, &$prefixList): ?array {
            if (isset($exactMap[$path])) {
                return $exactMap[$path];
            }
            foreach ($prefixList as $pr) {
                $ps = $pr['source_path'];
                if ($path === $ps || strpos($path, $ps . '/') === 0) {
                    return $pr;
                }
            }

            return null;
        };

        $probes = [$sourcePath];
        if ($matchType === 'prefix') {
            $probes[] = rtrim($sourcePath, '/') . '/__seokit_probe';
            $prefixSlash = rtrim($sourcePath, '/') . '/';
            foreach ($exactMap as $ex) {
                if (!$ex['terminal'] && strpos($ex['target_url'], $prefixSlash) === 0) {
                    $probes[] = $ex['source_path'];
                }
            }
        } elseif ($targetUrl !== '' && $targetUrl[0] === '/') {
            $probes[] = TextHelper::normalizePath($targetUrl);
        }
        $probes = array_values(array_unique($probes));

        foreach ($probes as $start) {
            $visited = [];
            $cur = $start;
            for ($hop = 0; $hop < 12; $hop++) {
                if (isset($visited[$cur])) {
                    return true;
                }
                $visited[$cur] = true;
                $hit = $matchFromIndex($cur);
                if ($hit === null || $hit['terminal'] === true) {
                    break;
                }
                $next = self::resolveMatchedTarget($hit, $cur);
                if ($next === '' || $next[0] !== '/') {
                    break;
                }
                $nextNorm = TextHelper::normalizePath($next);
                if (
                    $hop >= 10
                    || strlen($nextNorm) > 500
                    || $hit['match_type'] === 'prefix' && strpos($nextNorm, rtrim($cur, '/') . '/') === 0
                ) {
                    return true;
                }
                $cur = $nextNorm;
            }
        }

        return false;
    }

    private static function resolveChainTarget(Db $db, string $sourcePath, string $initialTarget): ?string
    {
        $visited = [$sourcePath => true];
        $current = $initialTarget;
        $hops = 0;

        while ($hops < 10) {
            $hops++;
            if (isset($visited[$current])) {
                return null;
            }
            $visited[$current] = true;

            $hash = self::pathHash('exact', $current);
            $next = $db->fetchRow(
                $db
                    ->select('source_path', 'target_url', 'status_code')
                    ->from('table.' . DatabaseMigrator::TABLE_REDIRECTS)
                    ->where('enabled = ? AND match_type = ? AND path_hash = ?', 1, 'exact', $hash)
                    ->limit(1)
            );
            if (!is_array($next) || (string) ($next['source_path'] ?? '') !== $current) {
                break;
            }
            $nextStatus = (int) ($next['status_code'] ?? 301);
            if ($nextStatus === 410 || $nextStatus === 451) {
                break;
            }
            $nextTarget = (string) ($next['target_url'] ?? '');
            if ($nextTarget === '' || $nextTarget[0] !== '/') {
                return $nextTarget !== '' ? $nextTarget : $current;
            }
            $current = TextHelper::normalizePath($nextTarget);
        }

        return $current;
    }

    private static function isNoisyAssetPath(string $path): bool
    {
        $lower = strtolower($path);
        if (
            strpos($lower, '/wp-admin') === 0
            || strpos($lower, '/wp-login') === 0
            || strpos($lower, '/.well-known/') === 0
        ) {
            return true;
        }
        $ext = strtolower((string) pathinfo($lower, PATHINFO_EXTENSION));

        return $ext !== '' && in_array($ext, self::NOISY_404_EXTENSIONS, true);
    }
}
