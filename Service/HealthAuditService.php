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
        'canonical_noindex_conflict',
        'schema_missing_required',
        'nosnippet_on_public',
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
        'outdated_year_or_stale',
        'fake_freshness_year',
        'thin_indexable_terms',
        'img_cls_or_lcp_risk'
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
    private const CACHE_NS_OVERVIEW = 'health_audit_ov_v3';
    private const CACHE_NS_OVERVIEW_LATEST = 'health_audit_ov_latest_v3';
    private const CACHE_NS_LINKS_META = 'health_audit_links_meta_v3';
    private const CACHE_NS_LINKS_CHUNK = 'health_audit_links_c_v3';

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
     *   tierCounts: array{P0: int, P1: int, P2: int},
     *   generatedAt: int,
     *   fromCache: bool,
     *   stale: bool,
     *   deferred: bool,
     *   cacheSaved: bool,
     *   cacheBackend: string,
     *   issues: array<int, array{key: string, label: string, severity: string, tier: string, evidence: string, count: int, tab: string, desc: string}>,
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
            'canonical_noindex_conflict' => [
                'label' => 'noindex 与异页 Canonical 信号冲突',
                'severity' => 'high',
                'tier' => 'P0',
                'evidence' => 'official',
                'tab' => 'bulk',
                'desc' => '同时设置禁止收录与异页规范地址，易导致 Google 误判（前台已自动抑制异页 Canonical）'
            ],
            'schema_missing_required' => [
                'label' => 'SoftwareApplication 缺少必填价格',
                'severity' => 'high',
                'tier' => 'P0',
                'evidence' => 'official',
                'tab' => 'bulk',
                'desc' => '未填价格（免费填 0）会触发 Google 富结果报错，前台已自动回退为 TechArticle'
            ],
            'nosnippet_on_public' => [
                'label' => '公开可索引页面启用了 nosnippet',
                'severity' => 'medium',
                'tier' => 'P0',
                'evidence' => 'official',
                'tab' => 'bulk',
                'desc' => 'Google 官方规定 nosnippet 将直接熔断搜索摘要与 AI Overviews / AI Mode 引用资格'
            ],
            'broken_or_redirected_links' => [
                'label' => '死链或指向 301 的站内旧链',
                'severity' => 'high',
                'tier' => 'P0',
                'evidence' => 'official',
                'tab' => 'links',
                'desc' => '正文中包含已失效或被重定向的站内链接'
            ],
            'kw_cannibalization' => [
                'label' => '焦点关键词蚕食',
                'severity' => 'high',
                'tier' => 'P1',
                'evidence' => 'heuristic',
                'tab' => 'bulk',
                'desc' => '多篇可索引公开内容使用相同的焦点关键词'
            ],
            'duplicate_title' => [
                'label' => '重复 SEO 标题',
                'severity' => 'high',
                'tier' => 'P1',
                'evidence' => 'official',
                'tab' => 'bulk',
                'desc' => '多篇可索引内容按模板渲染后的最终标题完全相同'
            ],
            'duplicate_desc' => [
                'label' => '重复 Meta 描述',
                'severity' => 'medium',
                'tier' => 'P1',
                'evidence' => 'official',
                'tab' => 'bulk',
                'desc' => '多篇可索引公开内容自定义描述完全相同'
            ],
            'fake_freshness_year' => [
                'label' => '动态年份模板疑似伪造新鲜度',
                'severity' => 'high',
                'tier' => 'P1',
                'evidence' => 'official',
                'tab' => 'bulk',
                'desc' => '标题含 %%currentyear%% 但正文超 180 天未修改（2027.01 Core Update 时效性重点）'
            ],
            'outdated_year_or_stale' => [
                'label' => '标题含往年年份且超一年未更新',
                'severity' => 'low',
                'tier' => 'P1',
                'evidence' => 'official',
                'tab' => 'bulk',
                'desc' => '标题写死往年年份（< 今年）且超过 365 天未更新，建议核实内容与版本号'
            ],
            'thin_content' => [
                'label' => '薄内容风险（<150 字/词）',
                'severity' => 'medium',
                'tier' => 'P1',
                'evidence' => 'heuristic',
                'tab' => 'bulk',
                'desc' => '可索引文章篇幅过短，易陷入“已抓取未编入索引”'
            ],
            'thin_indexable_terms' => [
                'label' => '空/薄分类或强制索引薄标签（≤1 篇）',
                'severity' => 'medium',
                'tier' => 'P1',
                'evidence' => 'heuristic',
                'tab' => 'terms',
                'desc' => '允许索引但内容过少的分类/标签易造成索引膨胀'
            ],
            'canonical_non_self' => [
                'label' => '非自引用 Canonical',
                'severity' => 'medium',
                'tier' => 'P1',
                'evidence' => 'official',
                'tab' => 'bulk',
                'desc' => '规范地址指向其他 URL，不会进入 Sitemap'
            ],
            'noindex_public' => [
                'label' => '公开但设为 noindex',
                'severity' => 'medium',
                'tier' => 'P1',
                'evidence' => 'official',
                'tab' => 'bulk',
                'desc' => '已公开发布但显式禁止搜索引擎收录（仅信息展示，不扣重复/薄内容分）'
            ],
            'orphan_posts' => [
                'label' => '零入链孤岛内容',
                'severity' => 'medium',
                'tier' => 'P1',
                'evidence' => 'heuristic',
                'tab' => 'links',
                'desc' => '没有任何其他公开内容链向此可索引页面'
            ],
            'missing_desc' => [
                'label' => '缺少手写 Meta 描述',
                'severity' => 'low',
                'tier' => 'P2',
                'evidence' => 'heuristic',
                'tab' => 'bulk',
                'desc' => '建议为可索引页面补充概括核心价值的手写摘要'
            ],
            'missing_img_alt' => [
                'label' => '图片缺少 Alt 文本',
                'severity' => 'low',
                'tier' => 'P2',
                'evidence' => 'official',
                'tab' => 'bulk',
                'desc' => '正文存在未填写替代文本的图片'
            ],
            'img_cls_or_lcp_risk' => [
                'label' => '原生 HTML 图片缺宽高或首图 lazy-load（CWV/Agentic）',
                'severity' => 'low',
                'tier' => 'P2',
                'evidence' => 'official',
                'tab' => 'bulk',
                'desc' => '原生 <img> 缺 width/height 易拉高 CLS，首图 loading="lazy" 易拖慢 LCP'
            ],
            'stale_cornerstone' => [
                'label' => '基石长文超过 180 天未更新',
                'severity' => 'low',
                'tier' => 'P2',
                'evidence' => 'heuristic',
                'tab' => 'bulk',
                'desc' => '建议复核时效数据与版本号以维持搜索与 AI 引用优势'
            ]
        ];

        $issues = [];
        $tierCounts = ['P0' => 0, 'P1' => 0, 'P2' => 0];
        $penalty = 0;
        foreach ($issueMeta as $key => $info) {
            $cnt = count($dataset['issueCids'][$key] ?? []);
            $tier = $info['tier'];
            if ($cnt > 0) {
                $tierCounts[$tier] += $cnt;
            }
            $issues[] = [
                'key' => $key,
                'label' => $info['label'],
                'severity' => $info['severity'],
                'tier' => $tier,
                'evidence' => $info['evidence'],
                'count' => $cnt,
                'tab' => $info['tab'],
                'desc' => $info['desc']
            ];
            if ($cnt > 0 && $dataset['totalPublic'] > 0 && $key !== 'noindex_public') {
                $denom = $key === 'thin_indexable_terms' ? max(1, $cnt + 5) : $dataset['totalPublic'];
                $ratio = min(1.0, $cnt / $denom);
                $weight = $info['severity'] === 'high' ? 16.0 : ($info['severity'] === 'medium' ? 8.0 : 4.0);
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
            'tierCounts' => $dataset['deferred'] ? ['P0' => 0, 'P1' => 0, 'P2' => 0] : $tierCounts,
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
                    ->select('mid', 'type', 'slug', 'count')
                    ->from('table.metas')
                    ->where('type IN ?', ['category', 'tag'])
                    ->order('type', Db::SORT_ASC)
                    ->order('mid', Db::SORT_ASC)
            );
            $mCtx = hash_init('sha256');
            foreach ($mRows as $mRow) {
                if (is_array($mRow)) {
                    hash_update(
                        $mCtx,
                        (string) ($mRow['type'] ?? '')
                        . ':'
                        . (string) (int) ($mRow['mid'] ?? 0)
                        . ':'
                        . (string) ($mRow['slug'] ?? '')
                        . ':'
                        . (string) (int) ($mRow['count'] ?? 0)
                        . '|'
                    );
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

        $lock = PublicCache::acquireLock('health_audit_scan', false);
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
        if ($issue === 'broken_or_redirected_links' || $issue === 'thin_indexable_terms') {
            return ['total' => 0, 'rows' => []];
        }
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

        // Fast path: default unfiltered listing (and wildcard-free search) uses direct SQL COUNT + pagination
        // instead of loading all published contents into PHP memory.
        if ($issue === '' && !$hasWildcard) {
            $cntSel = $db
                ->select(['COUNT(*)' => 'cnt'])
                ->from('table.contents')
                ->where('type IN ?', ['post', 'page'])
                ->where('status = ?', 'publish')
                ->where('created <= ?', $now)
                ->where("(password IS NULL OR password = '')");
            if ($sqlNeedle !== '') {
                $like = '%' . $sqlNeedle . '%';
                $cntSel->where('(title LIKE ? OR slug LIKE ?)', $like, $like);
            }
            $cntObj = $db->fetchObject($cntSel);
            $total = is_object($cntObj) ? (int) $cntObj->cnt : 0;
            $rows = $total > 0
                ? $db->fetchAll($buildBaseSelect()->order('cid', Db::SORT_DESC)->page($page, $pageSize))
                : [];

            return ['total' => $total, 'rows' => $rows];
        }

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

        // On large cold-start sites without cached link chunks, defer to explicit overview scan.
        if (self::countPublicContents($db, $now) > self::COLD_START_DEFER_THRESHOLD) {
            return ['total' => 0, 'rows' => []];
        }

        // Single scan fallback behind non-blocking single-flight lock so UI reads never stall behind an active scan.
        $lock = PublicCache::acquireLock('health_audit_scan', false);
        if ($lock === false) {
            return ['total' => 0, 'rows' => []];
        }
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
     * Check whether the site is currently in large-site cold-start deferred mode with no ready audit snapshot.
     */
    public static function isAuditSnapshotDeferred(
        Db $db,
        Options $options,
        ?int $now = null,
        int $deferThreshold = self::COLD_START_DEFER_THRESHOLD
    ): bool {
        $now = $now ?? time();
        if ($deferThreshold < 0) {
            return false;
        }
        $fingerprint = self::buildAuditFingerprint($db, $options, $now);
        if (PublicCache::get(self::CACHE_NS_LINKS_META, $fingerprint, self::SNAPSHOT_TTL_SECONDS) !== null) {
            return false;
        }

        return self::countPublicContents($db, $now) > $deferThreshold;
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
        if (!$allOk) {
            return false;
        }
        $metaJson = json_encode(['total' => count($linkIssues), 'chunks' => count($chunks)]);
        if (!is_string($metaJson)) {
            return false;
        }

        return PublicCache::put(self::CACHE_NS_LINKS_META, $fingerprint, $metaJson, self::SNAPSHOT_TTL_SECONDS);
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
                    ->select(
                        'cid',
                        'title',
                        'slug',
                        'created',
                        'modified',
                        'text',
                        'type',
                        'status',
                        'password',
                        'authorId'
                    )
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
            $catNamesByCid = [];
            foreach (array_chunk($cids, 500) as $chunk) {
                $relRows = $db->fetchAll(
                    $db
                        ->select('r.cid', 'r.mid', 'm.name')
                        ->from('table.relationships AS r')
                        ->join('table.metas AS m', 'm.mid = r.mid')
                        ->where('m.type = ?', 'category')
                        ->where('r.cid IN ?', $chunk)
                        ->order('m.order', Db::SORT_ASC)
                        ->order('m.mid', Db::SORT_ASC)
                );
                foreach ($relRows as $rel) {
                    if (is_array($rel) && isset($rel['cid'], $rel['mid'])) {
                        $rCid = (int) $rel['cid'];
                        $catsByCid[$rCid][] = (int) $rel['mid'];
                        if (!isset($catNamesByCid[$rCid]) && isset($rel['name'])) {
                            $catNamesByCid[$rCid] = TextHelper::trim((string) $rel['name']);
                        }
                    }
                }
            }

            $authorIds = [];
            foreach ($rows as $row) {
                if (is_array($row) && isset($row['authorId']) && (int) $row['authorId'] > 0) {
                    $authorIds[(int) $row['authorId']] = (int) $row['authorId'];
                }
            }
            $authorsById = [];
            if ($authorIds !== []) {
                foreach (array_chunk(array_values($authorIds), 500) as $uChunk) {
                    $uRows = $db->fetchAll(
                        $db->select('uid', 'screenName')->from('table.users')->where('uid IN ?', $uChunk)
                    );
                    foreach ($uRows as $ur) {
                        if (is_array($ur) && isset($ur['uid'])) {
                            $authorsById[(int) $ur['uid']] = TextHelper::trim((string) ($ur['screenName'] ?? ''));
                        }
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

                $isIndexable = EligibilityPolicy::isSearchIndexable($row, $meta, $fields, $selfUrl, $now, $resolver);
                if ($isIndexable) {
                    $indexable++;
                }

                $rawText = (string) ($row['text'] ?? '');
                $plainForVars = TextHelper::markdownToPlainText($rawText);
                $autoExcerpt = $plainForVars !== '' ? TextHelper::truncate($plainForVars, 155) : '';
                $rawSeoTitle = TextHelper::trim((string) $meta['seo_title']);
                $tplKey = $type === 'page' ? 'pageTitleTemplate' : 'postTitleTemplate';
                $titleTpl = $rawSeoTitle !== '' ? $rawSeoTitle : (string) ($config[$tplKey] ?? '%%title%%');
                $renderedTitle = TemplateVars::render($titleTpl, [
                    'title' => (string) ($row['title'] ?? ''),
                    'sitename' => $siteName,
                    'sitedesc' => $siteDesc,
                    'sep' => $sep,
                    'category' => $catNamesByCid[$cid] ?? '',
                    'author' => $authorsById[(int) ($row['authorId'] ?? 0)] ?? '',
                    'excerpt' => $autoExcerpt,
                    'current_year' => (string) $currentYear
                ]);
                if ($renderedTitle === '') {
                    $renderedTitle = $siteName;
                }

                $metaNoindex = (int) ($meta['robots_noindex'] ?? 0);
                $isNoindex =
                    $metaNoindex === 1 || $metaNoindex === 0 && EligibilityPolicy::fieldsIndicateNoindex($fields);
                if ($isNoindex) {
                    $issueMap['noindex_public'][$cid] = $cid;
                }

                $customCanonical = EligibilityPolicy::resolveEffectiveCanonical($meta, $fields);
                $isNonSelfCanonical =
                    $customCanonical !== ''
                    && $selfUrl !== ''
                    && !$resolver->isSameCanonicalTarget($customCanonical, $selfUrl);
                if ($isNonSelfCanonical) {
                    $issueMap['canonical_non_self'][$cid] = $cid;
                }

                if ($isNoindex && $isNonSelfCanonical) {
                    $issueMap['canonical_noindex_conflict'][$cid] = $cid;
                }

                if ($type === 'post' && (string) ($meta['schema_type'] ?? '') === 'SoftwareApplication') {
                    $swData = SchemaGraphBuilder::normalizeSchemaData($meta['schema_data'] ?? '');
                    if (($swData['app_price'] ?? '') === '') {
                        $issueMap['schema_missing_required'][$cid] = $cid;
                    }
                }

                if ($isIndexable && (int) ($meta['robots_nosnippet'] ?? 0) === 1) {
                    $issueMap['nosnippet_on_public'][$cid] = $cid;
                }

                $lastMod = max((int) ($row['created'] ?? 0), (int) ($row['modified'] ?? 0));

                // Only evaluate competition/thinness/duplication across indexable pages.
                if ($isIndexable) {
                    $effTitle = TextHelper::strtolower(TextHelper::collapseWhitespace($renderedTitle));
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

                    $usesDynamicYear = strpos($titleTpl, '%%currentyear%%') !== false;
                    if ($usesDynamicYear && $lastMod > 0 && ($now - $lastMod) > self::STALE_CORNERSTONE_SECONDS) {
                        $issueMap['fake_freshness_year'][$cid] = $cid;
                    }
                }

                if (self::hasMissingImageAlt($rawText)) {
                    $issueMap['missing_img_alt'][$cid] = $cid;
                }
                if (self::hasImageClsOrLcpRisk($rawText)) {
                    $issueMap['img_cls_or_lcp_risk'][$cid] = $cid;
                }

                if ($isIndexable) {
                    if (TextHelper::countContentUnits($plainForVars) < 150) {
                        $issueMap['thin_content'][$cid] = $cid;
                    }
                }

                if (
                    (int) ($meta['is_cornerstone'] ?? 0) === 1
                    && $lastMod > 0
                    && ($now - $lastMod) > self::STALE_CORNERSTONE_SECONDS
                ) {
                    $issueMap['stale_cornerstone'][$cid] = $cid;
                }

                if ($lastMod > 0 && ($now - $lastMod) > self::OUTDATED_CONTENT_SECONDS) {
                    if (preg_match_all('/(?<!\d)(20\d{2})(?!\d)/', $renderedTitle, $ym) > 0) {
                        foreach ($ym[1] as $yStr) {
                            $yr = (int) $yStr;
                            if ($yr >= 2000 && $yr < $currentYear) {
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
                    $bestPrefix = null;
                    $bestPrefixLen = -1;
                    foreach ($redirectPrefix as $pr) {
                        if ($path === $pr['prefix'] || strpos($path, $pr['prefix'] . '/') === 0) {
                            $pLen = strlen($pr['prefix']);
                            if ($pLen > $bestPrefixLen) {
                                $bestPrefixLen = $pLen;
                                $bestPrefix = $pr;
                            }
                        }
                    }
                    if ($bestPrefix !== null) {
                        $matchedRedir = [
                            'target' => RedirectManager::resolveMatchedTarget([
                                'source_path' => $bestPrefix['prefix'],
                                'match_type' => 'prefix',
                                'target_url' => $bestPrefix['target']
                            ], $path),
                            'code' => $bestPrefix['code']
                        ];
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

        // Detect indexable thin/empty categories or explicitly indexed thin tags (<= 1 post).
        try {
            $termRows = $db->fetchAll(
                $db
                    ->select('mid', 'type', 'count')
                    ->from('table.metas')
                    ->where('type IN ?', ['category', 'tag'])
                    ->where('count <= ?', 1)
            );
            $catMids = [];
            $tagMids = [];
            foreach ($termRows as $tr) {
                if (!is_array($tr) || !isset($tr['mid'], $tr['type'])) {
                    continue;
                }
                if ((string) $tr['type'] === 'category') {
                    $catMids[] = (int) $tr['mid'];
                } else {
                    $tagMids[] = (int) $tr['mid'];
                }
            }
            $catMetas = MetaRepository::findManyByIds($db, 'category', $catMids);
            $tagMetas = MetaRepository::findManyByIds($db, 'tag', $tagMids);
            $noindexTagsDefault = (int) ($config['noindexTags'] ?? 1) === 1;
            foreach ($catMids as $mid) {
                $tNoindex = (int) ($catMetas[$mid]['robots_noindex'] ?? 0);
                if ($tNoindex !== 1) {
                    $issueMap['thin_indexable_terms'][$mid] = $mid;
                }
            }
            foreach ($tagMids as $mid) {
                $tNoindex = (int) ($tagMetas[$mid]['robots_noindex'] ?? 0);
                $isTermIndexed = $tNoindex === 2 || $tNoindex === 0 && !$noindexTagsDefault;
                if ($isTermIndexed) {
                    $issueMap['thin_indexable_terms'][$mid] = $mid;
                }
            }
        } catch (Throwable $e) {
            DiagnosticLogger::record('audit_thin_terms', $e->getMessage());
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

    /**
     * Flag raw HTML <img> missing explicit width/height (CLS risk) or first image using loading="lazy" (LCP risk).
     */
    private static function hasImageClsOrLcpRisk(string $rawText): bool
    {
        if (preg_match_all('/<img\b([^>]*)>/i', $rawText, $html) <= 0) {
            return false;
        }
        $idx = 0;
        foreach ($html[1] as $attrs) {
            $attrStr = (string) $attrs;
            $hasWidth = preg_match('/(?:\A|\s)width\s*=/i', $attrStr) === 1;
            $hasHeight = preg_match('/(?:\A|\s)height\s*=/i', $attrStr) === 1;
            if (!$hasWidth || !$hasHeight) {
                return true;
            }
            if ($idx === 0 && preg_match('/(?:\A|\s)loading\s*=\s*(?:"lazy"|\'lazy\'|lazy\b)/i', $attrStr) === 1) {
                return true;
            }
            $idx++;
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
