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
 * Unified, strictly public-scoped site health audit service:
 * - Fixes workbench KPI mismatch (good + warn + bad + unscored === totalPublic).
 * - Computes 0-100 site health score and 11 actionable drill-down checks.
 * - Provides filtered/paginated queries for bulk editor drill-down and broken/redirected link inspection.
 */
final class HealthAuditService
{
    public const VALID_ISSUES = [
        'duplicate_title',
        'missing_desc',
        'duplicate_desc',
        'kw_cannibalization',
        'orphan_posts',
        'broken_or_redirected_links',
        'canonical_non_self',
        'noindex_public',
        'missing_img_alt',
        'thin_content',
        'stale_cornerstone',
        'outdated_year_or_stale'
    ];

    /** @var int 180 days in seconds for cornerstone freshness warning */
    public const STALE_CORNERSTONE_SECONDS = 15552000;
    /** @var int 365 days in seconds for outdated-year freshness warning */
    public const OUTDATED_CONTENT_SECONDS = 31536000;

    public const SCAN_BATCH_SIZE = 300;
    public const LINKS_CHUNK_SIZE = 500;
    public const SNAPSHOT_TTL_SECONDS = 900;
    public const STALE_SNAPSHOT_TTL_SECONDS = 604800;
    public const COLD_START_DEFER_THRESHOLD = 2000;
    private const CACHE_NS_OVERVIEW = 'health_audit_ov_v2';
    private const CACHE_NS_OVERVIEW_LATEST = 'health_audit_ov_latest_v2';
    private const CACHE_NS_LINKS_META = 'health_audit_links_meta_v2';
    private const CACHE_NS_LINKS_CHUNK = 'health_audit_links_c_v2';

    /**
     * @return array{
     *   totalPublic: int,
     *   indexable: int,
     *   good: int,
     *   warn: int,
     *   bad: int,
     *   unscored: int,
     *   orphans: int,
     *   redirects: int,
     *   logs404: int,
     *   healthScore: int,
     *   generatedAt: int,
     *   fromCache: bool,
     *   stale: bool,
     *   deferred: bool,
     *   cacheSaved: bool,
     *   cacheBackend: string,
     *   issues: array<int, array{key: string, label: string, severity: string, count: int, tab: string, desc: string}>,
     *   issueCids: array<string, array<int, int>>
     * }
     */
    public static function computeOverview(
        Db $db,
        Options $options,
        ?int $now = null,
        bool $forceRefresh = false,
        bool $allowDeferColdStart = false,
        int $deferThreshold = self::COLD_START_DEFER_THRESHOLD
    ): array {
        $now = $now ?? time();
        $dataset = self::loadOrBuildDataset($db, $options, $now, $forceRefresh, $allowDeferColdStart, $deferThreshold);
        $cacheStatus = PublicCache::getStatus();

        $redirCntObj = $db->fetchObject($db->select(['COUNT(*)' => 'cnt'])->from('table.'
        . DatabaseMigrator::TABLE_REDIRECTS));
        $redirCnt = is_object($redirCntObj) ? (int) $redirCntObj->cnt : 0;

        $log404CntObj = $db->fetchObject($db->select(['COUNT(*)' => 'cnt'])->from('table.'
        . DatabaseMigrator::TABLE_LOGS_404));
        $log404Cnt = is_object($log404CntObj) ? (int) $log404CntObj->cnt : 0;

        $issueMeta = [
            'kw_cannibalization' => [
                'label' => '焦点关键词蚕食',
                'severity' => 'high',
                'tab' => 'bulk',
                'desc' => '多篇公开内容使用相同的焦点关键词'
            ],
            'broken_or_redirected_links' => [
                'label' => '死链或指向 301 的站内旧链',
                'severity' => 'high',
                'tab' => 'links',
                'desc' => '正文中包含已失效或被重定向的站内链接'
            ],
            'canonical_non_self' => [
                'label' => '非自引用 Canonical',
                'severity' => 'medium',
                'tab' => 'bulk',
                'desc' => '规范地址指向其他 URL，不会进入 Sitemap'
            ],
            'noindex_public' => [
                'label' => '公开但设为 noindex',
                'severity' => 'medium',
                'tab' => 'bulk',
                'desc' => '已公开发布但显式禁止搜索引擎收录'
            ],
            'duplicate_title' => [
                'label' => '重复 SEO 标题',
                'severity' => 'high',
                'tab' => 'bulk',
                'desc' => '多篇公开内容最终标题完全相同'
            ],
            'duplicate_desc' => [
                'label' => '重复 Meta 描述',
                'severity' => 'medium',
                'tab' => 'bulk',
                'desc' => '多篇公开内容自定义描述完全相同'
            ],
            'missing_desc' => [
                'label' => '缺少手写 Meta 描述',
                'severity' => 'low',
                'tab' => 'bulk',
                'desc' => '建议补充概括核心价值的手写摘要'
            ],
            'orphan_posts' => [
                'label' => '零入链孤岛内容',
                'severity' => 'medium',
                'tab' => 'links',
                'desc' => '没有任何其他公开内容链向此页面'
            ],
            'missing_img_alt' => [
                'label' => '图片缺少 Alt 文本',
                'severity' => 'low',
                'tab' => 'bulk',
                'desc' => '正文存在未填写替代文本的图片'
            ],
            'thin_content' => [
                'label' => '薄内容风险（<150 字/词）',
                'severity' => 'medium',
                'tab' => 'bulk',
                'desc' => '篇幅过短易陷入已抓取未编入索引'
            ],
            'stale_cornerstone' => [
                'label' => '基石长文超过 180 天未更新',
                'severity' => 'low',
                'tab' => 'bulk',
                'desc' => '建议复核时效数据与版本号以维持 AI 引用优势'
            ],
            'outdated_year_or_stale' => [
                'label' => '标题含过期年份且超一年未更新',
                'severity' => 'low',
                'tab' => 'bulk',
                'desc' => '标题含往年年份且超过 365 天未更新，建议复核时效性'
            ]
        ];

        $issues = [];
        $penalty = 0;
        foreach ($issueMeta as $key => $info) {
            $cnt = count($dataset['issueCids'][$key] ?? []);
            $issues[] = [
                'key' => $key,
                'label' => $info['label'],
                'severity' => $info['severity'],
                'count' => $cnt,
                'tab' => $info['tab'],
                'desc' => $info['desc']
            ];
            if ($cnt > 0 && $dataset['totalPublic'] > 0) {
                $ratio = min(1.0, $cnt / $dataset['totalPublic']);
                $weight = $info['severity'] === 'high' ? 18.0 : ($info['severity'] === 'medium' ? 10.0 : 5.0);
                $penalty += (int) round($ratio * $weight);
            }
        }

        $healthScore = $dataset['totalPublic'] === 0 ? 100 : max(0, min(100, 100 - $penalty));

        return [
            'totalPublic' => $dataset['totalPublic'],
            'indexable' => $dataset['indexable'],
            'good' => $dataset['good'],
            'warn' => $dataset['warn'],
            'bad' => $dataset['bad'],
            'unscored' => $dataset['unscored'],
            'orphans' => count($dataset['issueCids']['orphan_posts'] ?? []),
            'redirects' => $redirCnt,
            'logs404' => $log404Cnt,
            'healthScore' => $dataset['deferred'] ? 0 : $healthScore,
            'generatedAt' => $dataset['generatedAt'],
            'fromCache' => $dataset['fromCache'],
            'stale' => $dataset['stale'],
            'deferred' => $dataset['deferred'],
            'cacheSaved' => $dataset['cacheSaved'],
            'cacheBackend' => $cacheStatus['backend'],
            'issues' => $dataset['deferred'] ? [] : $issues,
            'issueCids' => $dataset['issueCids']
        ];
    }

    /**
     * Build snapshot invalidation fingerprint spanning content (at $now cutoff), meta,
     * redirects, links, shared custom fields, taxonomy/routes, config, and PublicCache version.
     */
    public static function buildAuditFingerprint(Db $db, Options $options, ?int $now = null): string
    {
        $cutoff = $now ?? time();
        $base = PublicCache::buildFingerprint($db, ConfigManager::load($options), 'health_audit', $cutoff);

        $redirSig = '0';
        try {
            $rRows = $db->fetchAll(
                $db
                    ->select('id', 'source_path', 'match_type', 'target_url', 'status_code')
                    ->from('table.' . DatabaseMigrator::TABLE_REDIRECTS)
                    ->where('enabled = ?', 1)
                    ->order('id', Db::SORT_ASC)
            );
            $ctx = hash_init('sha256');
            foreach ($rRows as $rRow) {
                if (is_array($rRow)) {
                    hash_update(
                        $ctx,
                        (string) json_encode([
                            (int) ($rRow['id'] ?? 0),
                            (string) ($rRow['source_path'] ?? ''),
                            (string) ($rRow['match_type'] ?? ''),
                            (string) ($rRow['target_url'] ?? ''),
                            (int) ($rRow['status_code'] ?? 0)
                        ])
                    );
                }
            }
            $redirSig = hash_final($ctx);
        } catch (Throwable $e) {
            $redirSig = 'err';
        }

        $linkSig = '0:0';
        try {
            $lRow = $db->fetchRow($db->select(['COUNT(*)' => 'cnt', 'MAX(id)' => 'max_id'])->from('table.'
            . DatabaseMigrator::TABLE_LINKS));
            if (is_array($lRow)) {
                $linkSig = (string) (int) ($lRow['cnt'] ?? 0) . ':' . (string) (int) ($lRow['max_id'] ?? 0);
            }
        } catch (Throwable $e) {
            $linkSig = 'err';
        }

        $fieldSig = '0';
        try {
            $fRows = $db->fetchAll(
                $db
                    ->select('cid', 'name', 'str_value', 'int_value')
                    ->from('table.fields')
                    ->where('name IN ?', [
                        'canonical',
                        'noindex',
                        'robots',
                        'sitemap_exclude',
                        'og_image'
                    ])
                    ->order('cid', Db::SORT_ASC)
                    ->order('name', Db::SORT_ASC)
            );
            $fCtx = hash_init('sha256');
            foreach ($fRows as $fRow) {
                if (is_array($fRow)) {
                    hash_update(
                        $fCtx,
                        (string) json_encode([
                            (int) ($fRow['cid'] ?? 0),
                            (string) ($fRow['name'] ?? ''),
                            (string) ($fRow['str_value'] ?? ''),
                            (int) ($fRow['int_value'] ?? 0)
                        ])
                    );
                }
            }
            $fieldSig = hash_final($fCtx);
        } catch (Throwable $e) {
            $fieldSig = 'err';
        }

        $taxSig = '0:0';
        try {
            $mRows = $db->fetchAll(
                $db
                    ->select('mid', 'slug')
                    ->from('table.metas')
                    ->where('type = ?', 'category')
                    ->order('mid', Db::SORT_ASC)
            );
            $mCtx = hash_init('sha256');
            foreach ($mRows as $mRow) {
                if (is_array($mRow)) {
                    hash_update($mCtx, (string) (int) ($mRow['mid'] ?? 0) . ':' . (string) ($mRow['slug'] ?? '') . '|');
                }
            }
            $relObj = $db->fetchObject($db->select(['COUNT(*)' => 'cnt'])->from('table.relationships'));
            $taxSig = hash_final($mCtx) . ':' . (is_object($relObj) ? (string) (int) $relObj->cnt : '0');
        } catch (Throwable $e) {
            $taxSig = 'err';
        }

        $routeHash = md5((string) json_encode([
            'rewrite' => (int) $options->rewrite,
            'siteUrl' => is_string($options->siteUrl) ? $options->siteUrl : '',
            'routingTable' => is_array($options->routingTable) ? $options->routingTable : []
        ]));

        return hash('sha256', implode('|', [$base, $redirSig, $linkSig, $fieldSig, $taxSig, $routeHash]));
    }

    /**
     * Load compact cached overview snapshot (without linkIssues payload) or build it in
     * bounded 300-row cursor batches behind a single-flight lock.
     *
     * @return array{
     *   totalPublic: int,
     *   indexable: int,
     *   good: int,
     *   warn: int,
     *   bad: int,
     *   unscored: int,
     *   issueCids: array<string, array<int, int>>,
     *   generatedAt: int,
     *   fromCache: bool,
     *   stale: bool,
     *   deferred: bool,
     *   cacheSaved: bool
     * }
     */
    public static function loadOrBuildDataset(
        Db $db,
        Options $options,
        int $now,
        bool $forceRefresh = false,
        bool $allowDeferColdStart = false,
        int $deferThreshold = self::COLD_START_DEFER_THRESHOLD
    ): array {
        $fingerprint = self::buildAuditFingerprint($db, $options, $now);

        if (!$forceRefresh) {
            $cached = PublicCache::get(self::CACHE_NS_OVERVIEW, $fingerprint, self::SNAPSHOT_TTL_SECONDS);
            if ($cached !== null) {
                $decoded = self::decodeOverviewSnapshot($cached);
                unset($cached);
                if ($decoded !== null) {
                    $decoded['fromCache'] = true;
                    $decoded['stale'] = false;
                    $decoded['deferred'] = false;
                    $decoded['cacheSaved'] = true;

                    return $decoded;
                }
            }
        }

        // On large sites (>threshold), retain the last generated snapshot (file-only, 7-day TTL)
        // with an explicit stale notice until an administrator triggers a manual refresh.
        if ($allowDeferColdStart && !$forceRefresh && $deferThreshold >= 0) {
            $totalPublic = self::countPublicContents($db, $now);
            if ($totalPublic > $deferThreshold) {
                $staleRaw = PublicCache::get(
                    self::CACHE_NS_OVERVIEW_LATEST,
                    'latest',
                    self::STALE_SNAPSHOT_TTL_SECONDS,
                    true
                );
                if ($staleRaw !== null) {
                    $staleDecoded = self::decodeOverviewSnapshot($staleRaw);
                    unset($staleRaw);
                    if ($staleDecoded !== null) {
                        $staleDecoded['fromCache'] = true;
                        $staleDecoded['stale'] = true;
                        $staleDecoded['deferred'] = false;
                        $staleDecoded['cacheSaved'] = true;

                        return $staleDecoded;
                    }
                }

                return self::buildDeferredSummary($db, $now, $totalPublic);
            }
        }

        $lock = PublicCache::acquireLock('health_audit_scan', !$forceRefresh);
        if ($lock === false) {
            $staleRaw = PublicCache::get(
                self::CACHE_NS_OVERVIEW_LATEST,
                'latest',
                self::STALE_SNAPSHOT_TTL_SECONDS,
                true
            );
            if ($staleRaw !== null) {
                $staleDecoded = self::decodeOverviewSnapshot($staleRaw);
                unset($staleRaw);
                if ($staleDecoded !== null) {
                    $staleDecoded['fromCache'] = true;
                    $staleDecoded['stale'] = true;
                    $staleDecoded['deferred'] = false;
                    $staleDecoded['cacheSaved'] = false;

                    return $staleDecoded;
                }
            }

            // Never run a duplicate un-locked scan when another process actively holds the scan lock.
            $busySummary = self::buildDeferredSummary($db, $now, self::countPublicContents($db, $now));
            $busySummary['stale'] = true;
            $busySummary['cacheSaved'] = false;

            return $busySummary;
        }

        try {
            // Double-check after acquiring lock to avoid redundant concurrent scans.
            if (!$forceRefresh) {
                $afterLock = PublicCache::get(self::CACHE_NS_OVERVIEW, $fingerprint, self::SNAPSHOT_TTL_SECONDS);
                if ($afterLock !== null) {
                    $decoded = self::decodeOverviewSnapshot($afterLock);
                    unset($afterLock);
                    if ($decoded !== null) {
                        $decoded['fromCache'] = true;
                        $decoded['stale'] = false;
                        $decoded['deferred'] = false;
                        $decoded['cacheSaved'] = true;

                        return $decoded;
                    }
                }
            }

            $scanned = self::scanPublicDataset($db, $options, $now);
            $linkIssues = $scanned['linkIssues'];
            unset($scanned['linkIssues']);

            $ovSaved = false;
            $ovJson = json_encode($scanned, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (is_string($ovJson)) {
                $ovSaved = PublicCache::put(self::CACHE_NS_OVERVIEW, $fingerprint, $ovJson, self::SNAPSHOT_TTL_SECONDS);
                // Store 7-day fallback snapshot strictly in file cache so CacheKit flushGroup() never wipes it.
                PublicCache::put(
                    self::CACHE_NS_OVERVIEW_LATEST,
                    'latest',
                    $ovJson,
                    self::STALE_SNAPSHOT_TTL_SECONDS,
                    true
                );
                unset($ovJson);
            }

            $linksSaved = self::storeChunkedLinkIssues($fingerprint, $linkIssues);
            unset($linkIssues);

            $scanned['fromCache'] = false;
            $scanned['stale'] = false;
            $scanned['deferred'] = false;
            $scanned['cacheSaved'] = $ovSaved && $linksSaved;

            return $scanned;
        } finally {
            PublicCache::releaseLock($lock);
        }
    }

    /**
     * Query bulk editor contents with optional health-issue drill-down filter and keyword search.
     *
     * @return array{total: int, rows: array<int, array<string, mixed>>}
     */
    public static function queryBulkContents(
        Db $db,
        Options $options,
        string $issue,
        string $query,
        int $page,
        int $pageSize,
        ?int $now = null
    ): array {
        $now = $now ?? time();
        $page = max(1, $page);
        $pageSize = max(1, min(100, $pageSize));
        $issue = in_array($issue, self::VALID_ISSUES, true) ? $issue : '';
        $query = TextHelper::trim($query);

        $hasWildcard = strpbrk($query, '%_\\') !== false;
        $sqlNeedle = $query;
        if ($hasWildcard) {
            $sqlNeedle = '';
            $fragments = preg_split('/[%_\\\\]+/', $query);
            if (is_array($fragments)) {
                foreach ($fragments as $frag) {
                    if (strlen($frag) > strlen($sqlNeedle)) {
                        $sqlNeedle = $frag;
                    }
                }
            }
        }
        $buildBaseSelect = static function () use ($db, $now, $sqlNeedle) {
            $sel = $db
                ->select('cid', 'title', 'slug', 'type')
                ->from('table.contents')
                ->where('type IN ?', ['post', 'page'])
                ->where('status = ?', 'publish')
                ->where('created <= ?', $now)
                ->where("(password IS NULL OR password = '')");
            if ($sqlNeedle !== '') {
                $like = '%' . $sqlNeedle . '%';
                $sel->where('(title LIKE ? OR slug LIKE ?)', $like, $like);
            }

            return $sel;
        };

        $allMatches = [];
        if ($issue !== '') {
            $dataset = self::loadOrBuildDataset($db, $options, $now, false, true);
            if ($dataset['deferred']) {
                return ['total' => 0, 'rows' => []];
            }
            $cids = $dataset['issueCids'][$issue] ?? [];
            if ($cids === []) {
                return ['total' => 0, 'rows' => []];
            }
            foreach (array_chunk($cids, 500) as $chunk) {
                $rows = $db->fetchAll($buildBaseSelect()->where('cid IN ?', $chunk));
                foreach ($rows as $r) {
                    if (is_array($r)) {
                        $allMatches[] = $r;
                    }
                }
            }
            usort($allMatches, static function (array $a, array $b): int {
                return (int) ($b['cid'] ?? 0) <=> (int) ($a['cid'] ?? 0);
            });
        } else {
            $allMatches = $db->fetchAll($buildBaseSelect()->order('cid', Db::SORT_DESC));
        }

        // Exact literal substring filter avoids cross-DB LIKE wildcard/ESCAPE incompatibilities
        // (Typecho Db\Query::filterColumn() erroneously quotes the SQL ESCAPE keyword).
        if ($query !== '' && $hasWildcard) {
            $qLower = TextHelper::strtolower($query);
            $filtered = [];
            foreach ($allMatches as $r) {
                $hay = TextHelper::strtolower((string) ($r['title'] ?? '') . ' ' . (string) ($r['slug'] ?? ''));
                if (strpos($hay, $qLower) !== false) {
                    $filtered[] = $r;
                }
            }
            $allMatches = $filtered;
        }

        $total = count($allMatches);
        $slice = array_slice($allMatches, ($page - 1) * $pageSize, $pageSize);

        return ['total' => $total, 'rows' => $slice];
    }

    /**
     * Scan internal links inside public posts/pages for references pointing to active redirects or missing local URLs.
     *
     * @return array{total: int, rows: array<int, array{source_cid: int, source_title: string, source_type: string, target_path: string, anchor: string, status: string, detail: string}>}
     */
    public static function queryLinkIssues(
        Db $db,
        Options $options,
        string $query,
        int $page,
        int $pageSize,
        ?int $now = null
    ): array {
        $now = $now ?? time();
        $page = max(1, $page);
        $pageSize = max(1, min(100, $pageSize));
        $queryLower = TextHelper::strtolower(TextHelper::trim($query));

        $fingerprint = self::buildAuditFingerprint($db, $options, $now);
        $paged = self::readChunkedLinkIssues($fingerprint, $queryLower, $page, $pageSize);
        if ($paged !== null) {
            return $paged;
        }

        // Single scan fallback behind shared single-flight lock when link chunk cache is cold or unwritable.
        $lock = PublicCache::acquireLock('health_audit_scan', true);
        try {
            $afterLock = self::readChunkedLinkIssues($fingerprint, $queryLower, $page, $pageSize);
            if ($afterLock !== null) {
                return $afterLock;
            }

            $scanned = self::scanPublicDataset($db, $options, $now);
            $allIssues = $scanned['linkIssues'];
            unset($scanned['linkIssues']);

            $ovJson = json_encode($scanned, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (is_string($ovJson)) {
                PublicCache::put(self::CACHE_NS_OVERVIEW, $fingerprint, $ovJson, self::SNAPSHOT_TTL_SECONDS);
                PublicCache::put(
                    self::CACHE_NS_OVERVIEW_LATEST,
                    'latest',
                    $ovJson,
                    self::STALE_SNAPSHOT_TTL_SECONDS,
                    true
                );
                unset($ovJson);
            }
            self::storeChunkedLinkIssues($fingerprint, $allIssues);
        } finally {
            PublicCache::releaseLock($lock);
        }

        if ($queryLower !== '') {
            $filtered = [];
            foreach ($allIssues as $item) {
                $hay = TextHelper::strtolower(
                    $item['source_title'] . ' ' . $item['target_path'] . ' ' . $item['detail']
                );
                if (strpos($hay, $queryLower) !== false) {
                    $filtered[] = $item;
                }
            }
            $allIssues = $filtered;
        }

        $total = count($allIssues);
        $slice = array_slice($allIssues, ($page - 1) * $pageSize, $pageSize);

        return ['total' => $total, 'rows' => $slice];
    }

    /**
     * Store link issues in bounded 500-row chunks so cached page reads never decode the entire array at once.
     *
     * @param array<int, array{source_cid: int, source_title: string, source_type: string, target_path: string, anchor: string, status: string, detail: string}> $linkIssues
     */
    private static function storeChunkedLinkIssues(string $fingerprint, array $linkIssues): bool
    {
        $chunks = array_chunk($linkIssues, self::LINKS_CHUNK_SIZE);
        $allOk = true;
        foreach ($chunks as $idx => $chunk) {
            $chunkJson = json_encode($chunk, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (!is_string($chunkJson)) {
                $allOk = false;
                continue;
            }
            $saved = PublicCache::put(
                self::CACHE_NS_LINKS_CHUNK,
                $fingerprint . ':c' . (string) $idx,
                $chunkJson,
                self::SNAPSHOT_TTL_SECONDS
            );
            unset($chunkJson);
            if (!$saved) {
                $allOk = false;
            }
        }
        $metaJson = json_encode(['total' => count($linkIssues), 'chunks' => count($chunks)]);
        if (!is_string($metaJson)) {
            return false;
        }
        $metaSaved = PublicCache::put(self::CACHE_NS_LINKS_META, $fingerprint, $metaJson, self::SNAPSHOT_TTL_SECONDS);

        return $allOk && $metaSaved;
    }

    /**
     * Read only the chunks needed for the requested page (or stream-filter chunks when searching).
     *
     * @return array{total: int, rows: array<int, array{source_cid: int, source_title: string, source_type: string, target_path: string, anchor: string, status: string, detail: string}>}|null
     */
    private static function readChunkedLinkIssues(
        string $fingerprint,
        string $queryLower,
        int $page,
        int $pageSize
    ): ?array {
        $metaRaw = PublicCache::get(self::CACHE_NS_LINKS_META, $fingerprint, self::SNAPSHOT_TTL_SECONDS);
        if ($metaRaw === null) {
            return null;
        }
        $meta = json_decode($metaRaw, true);
        if (!is_array($meta) || !isset($meta['total'], $meta['chunks'])) {
            return null;
        }
        $total = (int) $meta['total'];
        $chunkCount = (int) $meta['chunks'];
        if ($total === 0 || $chunkCount === 0) {
            return ['total' => 0, 'rows' => []];
        }

        if ($queryLower === '') {
            $offset = ($page - 1) * $pageSize;
            if ($offset >= $total) {
                return ['total' => $total, 'rows' => []];
            }
            $startChunk = intdiv($offset, self::LINKS_CHUNK_SIZE);
            $endOffset = min($total - 1, $offset + $pageSize - 1);
            $endChunk = intdiv($endOffset, self::LINKS_CHUNK_SIZE);
            $slice = [];
            for ($idx = $startChunk; $idx <= $endChunk; $idx++) {
                $raw = PublicCache::get(
                    self::CACHE_NS_LINKS_CHUNK,
                    $fingerprint . ':c' . (string) $idx,
                    self::SNAPSHOT_TTL_SECONDS
                );
                if ($raw === null) {
                    return null;
                }
                $chunk = json_decode($raw, true);
                unset($raw);
                if (!is_array($chunk)) {
                    return null;
                }
                $chunkBase = $idx * self::LINKS_CHUNK_SIZE;
                $localStart = max(0, $offset - $chunkBase);
                $localLen = min(count($chunk) - $localStart, $pageSize - count($slice));
                for ($j = 0; $j < $localLen; $j++) {
                    $row = $chunk[$localStart + $j];
                    if (is_array($row)) {
                        /** @var array{source_cid: int, source_title: string, source_type: string, target_path: string, anchor: string, status: string, detail: string} $row */
                        $slice[] = $row;
                    }
                }
                unset($chunk);
            }

            return ['total' => $total, 'rows' => $slice];
        }

        $matchedTotal = 0;
        $offset = ($page - 1) * $pageSize;
        $slice = [];
        for ($idx = 0; $idx < $chunkCount; $idx++) {
            $raw = PublicCache::get(
                self::CACHE_NS_LINKS_CHUNK,
                $fingerprint . ':c' . (string) $idx,
                self::SNAPSHOT_TTL_SECONDS
            );
            if ($raw === null) {
                return null;
            }
            $chunk = json_decode($raw, true);
            unset($raw);
            if (!is_array($chunk)) {
                return null;
            }
            foreach ($chunk as $item) {
                if (!is_array($item)) {
                    continue;
                }
                /** @var array{source_cid: int, source_title: string, source_type: string, target_path: string, anchor: string, status: string, detail: string} $item */
                $hay = TextHelper::strtolower(
                    $item['source_title'] . ' ' . $item['target_path'] . ' ' . $item['detail']
                );
                if (strpos($hay, $queryLower) !== false) {
                    if ($matchedTotal >= $offset && count($slice) < $pageSize) {
                        $slice[] = $item;
                    }
                    $matchedTotal++;
                }
            }
            unset($chunk);
        }

        return ['total' => $matchedTotal, 'rows' => $slice];
    }

    /**
     * @return array{
     *   totalPublic: int,
     *   indexable: int,
     *   good: int,
     *   warn: int,
     *   bad: int,
     *   unscored: int,
     *   generatedAt: int,
     *   issueCids: array<string, array<int, int>>,
     *   linkIssues: array<int, array{source_cid: int, source_title: string, source_type: string, target_path: string, anchor: string, status: string, detail: string}>
     * }
     */
    private static function scanPublicDataset(Db $db, Options $options, int $now): array
    {
        $resolver = new TrustedUrlResolver($db, $options);
        $config = ConfigManager::load($options);
        $currentYear = (int) gmdate('Y', $now);
        $siteName = is_string($options->title) ? $options->title : '';
        $siteDesc = is_string($options->description) ? $options->description : '';
        $sep = (string) ($config['titleSeparator'] ?? '-');

        $liveIncoming = [];
        try {
            $inRows = $db->fetchAll(
                $db
                    ->select(['target_cid', 'COUNT(DISTINCT source_cid)' => 'cnt'])
                    ->from('table.' . DatabaseMigrator::TABLE_LINKS)
                    ->group('target_cid')
            );
            foreach ($inRows as $ir) {
                if (is_array($ir) && isset($ir['target_cid'])) {
                    $liveIncoming[(int) $ir['target_cid']] = (int) ($ir['cnt'] ?? 0);
                }
            }
        } catch (Throwable $e) {
            $liveIncoming = [];
        }

        $redirectExact = [];
        $redirectPrefix = [];
        try {
            $redirRows = $db->fetchAll(
                $db
                    ->select('source_path', 'match_type', 'target_url', 'status_code')
                    ->from('table.' . DatabaseMigrator::TABLE_REDIRECTS)
                    ->where('enabled = ?', 1)
            );
            foreach ($redirRows as $rr) {
                if (!is_array($rr)) {
                    continue;
                }
                $sp = TextHelper::normalizePath((string) ($rr['source_path'] ?? ''));
                if ($sp === '/') {
                    continue;
                }
                if ((string) ($rr['match_type'] ?? 'exact') === 'prefix') {
                    $redirectPrefix[] = [
                        'prefix' => rtrim($sp, '/'),
                        'target' => (string) ($rr['target_url'] ?? ''),
                        'code' => (int) ($rr['status_code'] ?? 301)
                    ];
                } else {
                    $redirectExact[$sp] = [
                        'target' => (string) ($rr['target_url'] ?? ''),
                        'code' => (int) ($rr['status_code'] ?? 301)
                    ];
                }
            }
        } catch (Throwable $e) {
            $redirectExact = [];
            $redirectPrefix = [];
        }

        $totalPublic = 0;
        $good = 0;
        $warn = 0;
        $bad = 0;
        $unscored = 0;
        $indexable = 0;

        $titleGroups = [];
        $descGroups = [];
        $kwGroups = [];
        $knownPublicPaths = [];
        $parsedLinks = [];

        $issueMap = [];
        foreach (self::VALID_ISSUES as $ik) {
            $issueMap[$ik] = [];
        }

        // Cursor-batched scan keeps peak memory bounded even on 10k-100k post sites.
        $cursorCid = 0;
        while (true) {
            $rows = $db->fetchAll(
                $db
                    ->select('cid', 'title', 'slug', 'created', 'modified', 'text', 'type', 'status', 'password')
                    ->from('table.contents')
                    ->where('type IN ?', ['post', 'page'])
                    ->where('status = ?', 'publish')
                    ->where('created <= ?', $now)
                    ->where("(password IS NULL OR password = '')")
                    ->where('cid > ?', $cursorCid)
                    ->order('cid', Db::SORT_ASC)
                    ->limit(self::SCAN_BATCH_SIZE)
            );
            $batchCount = count($rows);
            if ($batchCount === 0) {
                break;
            }

            $cids = [];
            $postIds = [];
            $pageIds = [];
            foreach ($rows as $row) {
                if (!is_array($row) || !isset($row['cid'])) {
                    continue;
                }
                $cid = (int) $row['cid'];
                if ($cid > $cursorCid) {
                    $cursorCid = $cid;
                }
                $cids[] = $cid;
                if ((string) $row['type'] === 'page') {
                    $pageIds[] = $cid;
                } else {
                    $postIds[] = $cid;
                }
            }
            if ($cids === []) {
                break;
            }

            $fieldsMap = MetaRepository::loadContentFieldsMap($db, $cids);
            $postMetas = MetaRepository::findManyByIds($db, 'post', $postIds);
            foreach ($postIds as $pid) {
                if (!isset($postMetas[$pid])) {
                    $postMetas[$pid] = MetaRepository::seedFromLegacyFields($db, 'post', $pid, $fieldsMap[$pid] ?? []);
                }
            }
            $pageMetas = MetaRepository::findManyByIds($db, 'page', $pageIds);
            foreach ($pageIds as $pgId) {
                if (!isset($pageMetas[$pgId])) {
                    $pageMetas[$pgId] = MetaRepository::seedFromLegacyFields(
                        $db,
                        'page',
                        $pgId,
                        $fieldsMap[$pgId] ?? []
                    );
                }
            }

            $catsByCid = [];
            foreach (array_chunk($cids, 500) as $chunk) {
                $relRows = $db->fetchAll(
                    $db
                        ->select('r.cid', 'r.mid')
                        ->from('table.relationships AS r')
                        ->join('table.metas AS m', 'm.mid = r.mid')
                        ->where('m.type = ?', 'category')
                        ->where('r.cid IN ?', $chunk)
                );
                foreach ($relRows as $rel) {
                    if (is_array($rel) && isset($rel['cid'], $rel['mid'])) {
                        $catsByCid[(int) $rel['cid']][] = (int) $rel['mid'];
                    }
                }
            }

            foreach ($rows as $row) {
                if (!is_array($row) || !isset($row['cid'])) {
                    continue;
                }
                $totalPublic++;
                $cid = (int) $row['cid'];
                $type = (string) $row['type'];
                $meta = $type === 'page'
                    ? $pageMetas[$cid] ?? MetaRepository::emptyMeta('page', $cid)
                    : $postMetas[$cid] ?? MetaRepository::emptyMeta('post', $cid);
                $fields = $fieldsMap[$cid] ?? [];
                $selfUrl = $resolver->contentUrl($row, $catsByCid[$cid] ?? []) ?? '';
                if ($selfUrl !== '') {
                    $localSelf = $resolver->toLocalPath($selfUrl);
                    if ($localSelf !== null) {
                        $knownPublicPaths[$localSelf] = $cid;
                    }
                }

                $score = (int) ($meta['seo_score'] ?? -1);
                if ($score < 0) {
                    $unscored++;
                } elseif ($score >= 75) {
                    $good++;
                } elseif ($score >= 45) {
                    $warn++;
                } else {
                    $bad++;
                }

                if (EligibilityPolicy::isSearchIndexable($row, $meta, $fields, $selfUrl, $now, $resolver)) {
                    $indexable++;
                }

                $effTitle = TextHelper::strtolower(TextHelper::collapseWhitespace(
                    TextHelper::trim((string) $meta['seo_title']) !== ''
                        ? (string) $meta['seo_title']
                        : (string) ($row['title'] ?? '')
                ));
                if ($effTitle !== '') {
                    $titleGroups[$effTitle][] = $cid;
                }

                $seoDesc = TextHelper::trim((string) $meta['seo_desc']);
                if ($seoDesc === '') {
                    $issueMap['missing_desc'][$cid] = $cid;
                } else {
                    $descKey = TextHelper::strtolower(TextHelper::collapseWhitespace($seoDesc));
                    $descGroups[$descKey][] = $cid;
                }

                $kw = TextHelper::strtolower(TextHelper::collapseWhitespace((string) $meta['focus_kw']));
                if ($kw !== '') {
                    $kwGroups[$kw][] = $cid;
                }

                if (($liveIncoming[$cid] ?? 0) === 0 && (int) ($meta['incoming_links'] ?? 0) === 0) {
                    $issueMap['orphan_posts'][$cid] = $cid;
                }

                $metaNoindex = (int) ($meta['robots_noindex'] ?? 0);
                if ($metaNoindex === 1 || $metaNoindex === 0 && EligibilityPolicy::fieldsIndicateNoindex($fields)) {
                    $issueMap['noindex_public'][$cid] = $cid;
                }

                $customCanonical = EligibilityPolicy::resolveEffectiveCanonical($meta, $fields);
                if (
                    $customCanonical !== ''
                    && $selfUrl !== ''
                    && !$resolver->isSameCanonicalTarget($customCanonical, $selfUrl)
                ) {
                    $issueMap['canonical_non_self'][$cid] = $cid;
                }

                $rawText = (string) ($row['text'] ?? '');
                if (self::hasMissingImageAlt($rawText)) {
                    $issueMap['missing_img_alt'][$cid] = $cid;
                }

                $plain = TextHelper::markdownToPlainText($rawText);
                if (TextHelper::countContentUnits($plain) < 150) {
                    $issueMap['thin_content'][$cid] = $cid;
                }

                $lastMod = max((int) ($row['created'] ?? 0), (int) ($row['modified'] ?? 0));
                if (
                    (int) ($meta['is_cornerstone'] ?? 0) === 1
                    && $lastMod > 0
                    && ($now - $lastMod) > self::STALE_CORNERSTONE_SECONDS
                ) {
                    $issueMap['stale_cornerstone'][$cid] = $cid;
                }

                if ($lastMod > 0 && ($now - $lastMod) > self::OUTDATED_CONTENT_SECONDS) {
                    $rawSeoTitle = TextHelper::trim((string) $meta['seo_title']);
                    $tplKey = $type === 'page' ? 'pageTitleTemplate' : 'postTitleTemplate';
                    $titleTpl = $rawSeoTitle !== '' ? $rawSeoTitle : (string) ($config[$tplKey] ?? '%%title%%');
                    $titleForYear = TemplateVars::render($titleTpl, [
                        'title' => (string) ($row['title'] ?? ''),
                        'sitename' => $siteName,
                        'sitedesc' => $siteDesc,
                        'sep' => $sep,
                        'current_year' => (string) $currentYear
                    ]);
                    if (preg_match_all('/(?<!\d)(20\d{2})(?!\d)/', $titleForYear, $ym) > 0) {
                        foreach ($ym[1] as $yStr) {
                            $yr = (int) $yStr;
                            if ($yr >= 2000 && $yr <= ($currentYear - 2)) {
                                $issueMap['outdated_year_or_stale'][$cid] = $cid;
                                break;
                            }
                        }
                    }
                }

                $links = LinkGraphService::extractInternalLinks($rawText, $resolver);
                if ($links !== []) {
                    $parsedLinks[] = [
                        'cid' => $cid,
                        'title' => (string) ($row['title'] ?? ''),
                        'type' => $type,
                        'links' => $links
                    ];
                }
            }

            unset($rows, $postMetas, $pageMetas, $fieldsMap, $catsByCid);
            if ($batchCount < self::SCAN_BATCH_SIZE) {
                break;
            }
        }

        foreach ($titleGroups as $group) {
            if (count($group) > 1) {
                foreach ($group as $cid) {
                    $issueMap['duplicate_title'][$cid] = $cid;
                }
            }
        }
        foreach ($descGroups as $group) {
            if (count($group) > 1) {
                foreach ($group as $cid) {
                    $issueMap['duplicate_desc'][$cid] = $cid;
                }
            }
        }
        foreach ($kwGroups as $group) {
            if (count($group) > 1) {
                foreach ($group as $cid) {
                    $issueMap['kw_cannibalization'][$cid] = $cid;
                }
            }
        }

        // Check internal links against known public paths and active redirect rules.
        $linkIssues = [];
        foreach ($parsedLinks as $entry) {
            $srcCid = $entry['cid'];
            foreach ($entry['links'] as $path => $anchor) {
                $matchedRedir = $redirectExact[$path] ?? null;
                if ($matchedRedir === null) {
                    foreach ($redirectPrefix as $pr) {
                        if ($path === $pr['prefix'] || strpos($path, $pr['prefix'] . '/') === 0) {
                            $matchedRedir = $pr;
                            break;
                        }
                    }
                }
                if ($matchedRedir !== null) {
                    $issueMap['broken_or_redirected_links'][$srcCid] = $srcCid;
                    $linkIssues[] = [
                        'source_cid' => $srcCid,
                        'source_title' => $entry['title'],
                        'source_type' => $entry['type'],
                        'target_path' => $path,
                        'anchor' => $anchor,
                        'status' => 'redirect_' . (string) $matchedRedir['code'],
                        'detail' => $matchedRedir['target'] !== ''
                            ? sprintf('命中 %d 重定向 → %s', $matchedRedir['code'], $matchedRedir['target'])
                            : sprintf('命中 %d 已失效规则', $matchedRedir['code'])
                    ];
                    continue;
                }
                if (self::shouldSkipPathCheck($path)) {
                    continue;
                }
                if (!isset($knownPublicPaths[$path])) {
                    $issueMap['broken_or_redirected_links'][$srcCid] = $srcCid;
                    $linkIssues[] = [
                        'source_cid' => $srcCid,
                        'source_title' => $entry['title'],
                        'source_type' => $entry['type'],
                        'target_path' => $path,
                        'anchor' => $anchor,
                        'status' => 'unresolved',
                        'detail' => '未匹配到公开文章/页面（可能为死链、分类页或私密内容）'
                    ];
                }
            }
        }

        $issueCids = [];
        foreach ($issueMap as $k => $assoc) {
            $issueCids[$k] = array_values($assoc);
        }

        return [
            'totalPublic' => $totalPublic,
            'indexable' => $indexable,
            'good' => $good,
            'warn' => $warn,
            'bad' => $bad,
            'unscored' => $unscored,
            'generatedAt' => $now,
            'issueCids' => $issueCids,
            'linkIssues' => $linkIssues
        ];
    }

    private static function countPublicContents(Db $db, int $now): int
    {
        $obj = $db->fetchObject(
            $db
                ->select(['COUNT(*)' => 'cnt'])
                ->from('table.contents')
                ->where('type IN ?', ['post', 'page'])
                ->where('status = ?', 'publish')
                ->where('created <= ?', $now)
                ->where("(password IS NULL OR password = '')")
        );

        return is_object($obj) ? (int) $obj->cnt : 0;
    }

    /**
     * Pure-SQL score summary returned on cold start for very large sites so overview GET never stalls.
     *
     * @return array{
     *   totalPublic: int,
     *   indexable: int,
     *   good: int,
     *   warn: int,
     *   bad: int,
     *   unscored: int,
     *   issueCids: array<string, array<int, int>>,
     *   generatedAt: int,
     *   fromCache: bool,
     *   stale: bool,
     *   deferred: bool,
     *   cacheSaved: bool
     * }
     */
    private static function buildDeferredSummary(Db $db, int $now, int $totalPublic): array
    {
        $countRange = static function (int $min, int $max) use ($db, $now): int {
            try {
                $obj = $db->fetchObject(
                    $db
                        ->select(['COUNT(*)' => 'cnt'])
                        ->from('table.contents AS c')
                        ->join(
                            'table.' . DatabaseMigrator::TABLE_META . ' AS m',
                            'm.object_type = c.type AND m.object_id = c.cid'
                        )
                        ->where('c.type IN ?', ['post', 'page'])
                        ->where('c.status = ?', 'publish')
                        ->where('c.created <= ?', $now)
                        ->where("(c.password IS NULL OR c.password = '')")
                        ->where('m.seo_score >= ?', $min)
                        ->where('m.seo_score <= ?', $max)
                );

                return is_object($obj) ? (int) $obj->cnt : 0;
            } catch (Throwable $e) {
                return 0;
            }
        };

        $good = $countRange(75, 100);
        $warn = $countRange(45, 74);
        $bad = $countRange(0, 44);
        $unscored = max(0, $totalPublic - $good - $warn - $bad);
        $emptyIssues = [];
        foreach (self::VALID_ISSUES as $ik) {
            $emptyIssues[$ik] = [];
        }

        return [
            'totalPublic' => $totalPublic,
            'indexable' => 0,
            'good' => $good,
            'warn' => $warn,
            'bad' => $bad,
            'unscored' => $unscored,
            'issueCids' => $emptyIssues,
            'generatedAt' => 0,
            'fromCache' => false,
            'stale' => false,
            'deferred' => true,
            'cacheSaved' => false
        ];
    }

    /**
     * Decode compact overview snapshot in-place without duplicating row arrays.
     *
     * @return array{
     *   totalPublic: int,
     *   indexable: int,
     *   good: int,
     *   warn: int,
     *   bad: int,
     *   unscored: int,
     *   generatedAt: int,
     *   issueCids: array<string, array<int, int>>
     * }|null
     */
    private static function decodeOverviewSnapshot(string $json): ?array
    {
        $decoded = json_decode($json, true);
        if (
            !is_array($decoded)
            || !isset(
                $decoded['totalPublic'],
                $decoded['indexable'],
                $decoded['good'],
                $decoded['warn'],
                $decoded['bad'],
                $decoded['unscored'],
                $decoded['generatedAt'],
                $decoded['issueCids']
            )
            || !is_array($decoded['issueCids'])
        ) {
            return null;
        }

        /** @var array<string, array<int, int>> $issueCids */
        $issueCids = [];
        foreach (self::VALID_ISSUES as $ik) {
            $rawList = $decoded['issueCids'][$ik] ?? [];
            $issueCids[$ik] = is_array($rawList) ? array_values(array_map('intval', $rawList)) : [];
        }

        return [
            'totalPublic' => (int) $decoded['totalPublic'],
            'indexable' => (int) $decoded['indexable'],
            'good' => (int) $decoded['good'],
            'warn' => (int) $decoded['warn'],
            'bad' => (int) $decoded['bad'],
            'unscored' => (int) $decoded['unscored'],
            'generatedAt' => (int) $decoded['generatedAt'],
            'issueCids' => $issueCids
        ];
    }

    private static function hasMissingImageAlt(string $rawText): bool
    {
        if (preg_match_all('/!\[([^\]]*)\]\([^)]+\)/u', $rawText, $md) > 0) {
            foreach ($md[1] as $alt) {
                if (TextHelper::trim((string) $alt) === '') {
                    return true;
                }
            }
        }
        if (preg_match_all('/<img\b([^>]*)>/i', $rawText, $html) > 0) {
            foreach ($html[1] as $attrs) {
                if (preg_match('/\balt\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', (string) $attrs, $am) === 1) {
                    if ($am[1] !== '') {
                        $val = $am[1];
                    } elseif (isset($am[2])) {
                        $val = $am[2];
                    } else {
                        $val = '';
                    }
                    if (TextHelper::trim($val) === '') {
                        return true;
                    }
                } else {
                    return true;
                }
            }
        }

        return false;
    }

    private static function shouldSkipPathCheck(string $path): bool
    {
        foreach ([
            '/category/',
            '/tag/',
            '/author/',
            '/search/',
            '/page/',
            '/usr/',
            '/admin/',
            '/action/',
            '/feed',
            '/sitemap',
            '/llms.txt',
            '/robots.txt'
        ] as $skipPrefix) {
            if (strpos($path, $skipPrefix) === 0) {
                return true;
            }
        }
        if (preg_match('/\.(?:png|jpe?g|webp|gif|svg|ico|pdf|zip|css|js)$/i', $path) === 1) {
            return true;
        }

        return false;
    }
}
