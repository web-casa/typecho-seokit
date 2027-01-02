<?php

declare(strict_types=1);

namespace TypechoPlugin\SEOKit\Service;

use Typecho\Db;
use Typecho\Widget\Request;
use Widget\Options;
use Widget\Security;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * Prepares per-tab view models and paginated query datasets for SEOKit/panel.php.
 */
final class WorkbenchContextBuilder
{
    public const VALID_TABS = ['overview', 'terms', 'bulk', 'links', 'redirects', 'tools'];

    public const ISSUE_LABELS = [
        'canonical_noindex_conflict' => 'noindex 与异页 Canonical 冲突',
        'schema_missing_required' => 'SoftwareApplication 缺少必填价格',
        'nosnippet_on_public' => '公开可索引页面启用 nosnippet',
        'broken_or_redirected_links' => '死链或指向 301 的站内旧链',
        'kw_cannibalization' => '焦点关键词蚕食',
        'duplicate_title' => '重复 SEO 标题',
        'duplicate_desc' => '重复 Meta 描述',
        'fake_freshness_year' => '动态年份模板疑似伪造新鲜度',
        'outdated_year_or_stale' => '标题含往年年份且超一年未更新',
        'thin_content' => '薄内容风险（<150 字/词）',
        'thin_indexable_terms' => '空/薄分类或强制索引薄标签',
        'canonical_non_self' => '非自引用 Canonical',
        'noindex_public' => '公开但设为 noindex',
        'orphan_posts' => '零入链孤岛内容',
        'missing_desc' => '缺少手写 Meta 描述',
        'missing_img_alt' => '图片缺少 Alt 文本',
        'img_cls_or_lcp_risk' => '图片缺宽高或首图 lazy-load',
        'stale_cornerstone' => '基石长文超过 180 天未更新'
    ];

    /**
     * @return array{
     *   activeTab: string,
     *   pageSize: int,
     *   page: int,
     *   query: string,
     *   adminBaseUrl: string,
     *   panelBase: string,
     *   cacheKitActive: bool,
     *   speedKitActive: bool,
     *   securityKitActive: bool,
     *   cssUrl: string,
     *   tablesReady: bool,
     *   config: array<string, mixed>,
     *   isAdmin: bool
     * }
     */
    public static function buildShellContext(Db $db, Options $options, Request $request, bool $isAdmin): array
    {
        $config = ConfigManager::load($options);
        $rawTab = $request->get('tab');
        $activeTab = is_string($rawTab) ? TextHelper::trim($rawTab) : 'overview';
        if (!in_array($activeTab, self::VALID_TABS, true)) {
            $activeTab = 'overview';
        }
        $pageSize = 20;
        $page = max(1, (int) ($request->get('page') ?? 1));
        $rawQuery = $request->get('q');
        $query = is_string($rawQuery) ? TextHelper::trim($rawQuery) : '';
        $adminBaseUrl = rtrim((string) $options->adminUrl, '/');
        $panelBase = $adminBaseUrl . '/extending.php?panel=' . rawurlencode('SEOKit/panel.php');
        $cssMtime = @filemtime(dirname(__DIR__) . '/assets/admin.css');
        $cssVer = is_int($cssMtime) ? (string) $cssMtime : ConfigManager::VERSION;
        $cssUrl = rtrim((string) $options->pluginUrl, '/') . '/SEOKit/assets/admin.css?v=' . rawurlencode($cssVer);

        return [
            'activeTab' => $activeTab,
            'pageSize' => $pageSize,
            'page' => $page,
            'query' => $query,
            'adminBaseUrl' => $adminBaseUrl,
            'panelBase' => $panelBase,
            'cacheKitActive' => SynergyDetector::isPluginActive(SynergyDetector::CACHE_KIT, $options),
            'speedKitActive' => SynergyDetector::isPluginActive(SynergyDetector::SPEED_KIT, $options),
            'securityKitActive' => SynergyDetector::isPluginActive(SynergyDetector::SECURITY_KIT, $options),
            'cssUrl' => $cssUrl,
            'tablesReady' => DatabaseMigrator::tablesExist($db),
            'config' => $config,
            'isAdmin' => $isAdmin
        ];
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public static function buildOverviewTab(Db $db, Options $options, Security $security, array $config): array
    {
        $overview = HealthAuditService::computeOverview($db, $options, null, false, true);
        $synergy = SynergyDetector::inspect($config, $options);
        $synergy['themeEscaping'] = SynergyDetector::inspectThemeEscaping($options);
        $synergy['themeTechnicalSeo'] = SynergyDetector::inspectThemeTechnicalSeo($options);
        $healthBucket = $overview['deferred']
            ? 'warn'
            : ($overview['healthScore'] >= 80 ? 'good' : ($overview['healthScore'] >= 55 ? 'warn' : 'bad'));
        $lastScanLabel = $overview['generatedAt'] > 0
            ? TextHelper::formatW3cDatetime((int) $overview['generatedAt'], (int) $options->timezone)
            : '尚未生成快照';
        $cacheModeLabel =
            (
                $overview['deferred']
                    ? '冷启动待扫描'
                    : (
                        $overview['stale']
                            ? '旧快照（待手动重新体检）'
                            : ($overview['fromCache'] ? '快照命中' : '实时生成')
                    )
            )
            . ' · '
            . $overview['cacheBackend'];

        return [
            'overview' => $overview,
            'synergy' => $synergy,
            'healthBucket' => $healthBucket,
            'chunkUrl' => $security->getIndex('/action/seokit-admin?do=rebuild_index_chunk'),
            'refreshAuditUrl' => $security->getIndex('/action/seokit-admin?do=refresh_health_audit'),
            'lastScanLabel' => $lastScanLabel,
            'cacheModeLabel' => $cacheModeLabel
        ];
    }

    /**
     * @return array{
     *   filter: string,
     *   total: int,
     *   items: array<int, array{term: array<string, mixed>, meta: array<string, mixed>}>
     * }
     */
    public static function buildTermsTab(
        Db $db,
        string $query,
        int $page,
        int $pageSize,
        string $filter = '',
        ?Options $options = null
    ): array {
        $filter = $filter === 'thin' ? 'thin' : '';
        if ($filter === 'thin') {
            $opts = $options ?? Options::alloc();
            $cfg = ConfigManager::load($opts);
            $noindexTagsDefault = (int) ($cfg['noindexTags'] ?? 1) === 1;
            $listSelect = $db
                ->select('mid', 'name', 'slug', 'type', 'count')
                ->from('table.metas')
                ->where('type IN ?', ['category', 'tag'])
                ->where('count <= ?', 1);
            if ($query !== '') {
                $like = '%' . $query . '%';
                $listSelect->where('(name LIKE ? OR slug LIKE ?)', $like, $like);
            }
            $allThinCandidates = $db->fetchAll($listSelect->order('type', Db::SORT_ASC)->order('mid', Db::SORT_ASC));
            $catIds = [];
            $tagIds = [];
            foreach ($allThinCandidates as $cand) {
                if (!is_array($cand) || !isset($cand['mid'], $cand['type'])) {
                    continue;
                }
                if ((string) $cand['type'] === 'category') {
                    $catIds[] = (int) $cand['mid'];
                } else {
                    $tagIds[] = (int) $cand['mid'];
                }
            }
            $catMetas = MetaRepository::findManyByIds($db, 'category', $catIds);
            $tagMetas = MetaRepository::findManyByIds($db, 'tag', $tagIds);
            $matched = [];
            foreach ($allThinCandidates as $term) {
                if (!is_array($term) || !isset($term['mid'], $term['type'])) {
                    continue;
                }
                $mid = (int) $term['mid'];
                $tType = (string) $term['type'];
                $tMeta = (
                    $tType === 'category' ? $catMetas[$mid] ?? null : $tagMetas[$mid] ?? null
                ) ?? MetaRepository::emptyMeta($tType, $mid);
                $tNoindex = (int) ($tMeta['robots_noindex'] ?? 0);
                $isIndexed = $tType === 'category'
                    ? $tNoindex !== 1
                    : $tNoindex === 2 || $tNoindex === 0 && !$noindexTagsDefault;
                if ($isIndexed) {
                    $matched[] = ['term' => $term, 'meta' => $tMeta];
                }
            }
            $total = count($matched);
            $slice = array_slice($matched, (max(1, $page) - 1) * max(1, $pageSize), max(1, $pageSize));

            return ['filter' => $filter, 'total' => $total, 'items' => $slice];
        }

        $cntSelect = $db->select(['COUNT(*)' => 'cnt'])->from('table.metas')->where('type IN ?', ['category', 'tag']);
        $listSelect = $db
            ->select('mid', 'name', 'slug', 'type', 'count')
            ->from('table.metas')
            ->where('type IN ?', ['category', 'tag']);
        if ($query !== '') {
            $like = '%' . $query . '%';
            $cntSelect->where('(name LIKE ? OR slug LIKE ?)', $like, $like);
            $listSelect->where('(name LIKE ? OR slug LIKE ?)', $like, $like);
        }
        $cntObj = $db->fetchObject($cntSelect);
        $total = is_object($cntObj) ? (int) $cntObj->cnt : 0;
        $terms = $db->fetchAll(
            $listSelect->order('type', Db::SORT_ASC)->order('mid', Db::SORT_ASC)->page($page, $pageSize)
        );

        $items = [];
        foreach ($terms as $term) {
            if (!is_array($term) || !isset($term['mid'], $term['type'])) {
                continue;
            }
            $mid = (int) $term['mid'];
            $tType = (string) $term['type'];
            $items[] = [
                'term' => $term,
                'meta' => MetaRepository::find($db, $tType, $mid) ?? MetaRepository::emptyMeta($tType, $mid)
            ];
        }

        return ['filter' => $filter, 'total' => $total, 'items' => $items];
    }

    /**
     * @return array{
     *   issue: string,
     *   total: int,
     *   contents: array<int, array<string, mixed>>,
     *   postMetas: array<int, array<string, mixed>>,
     *   pageMetas: array<int, array<string, mixed>>
     * }
     */
    public static function buildBulkTab(
        Db $db,
        Options $options,
        Request $request,
        string $query,
        int $page,
        int $pageSize
    ): array {
        $rawIssue = $request->get('issue');
        $issue = is_string($rawIssue) ? TextHelper::trim($rawIssue) : '';
        if (!in_array($issue, HealthAuditService::VALID_ISSUES, true)) {
            $issue = '';
        }
        $bulkRes = HealthAuditService::queryBulkContents($db, $options, $issue, $query, $page, $pageSize);
        $contents = $bulkRes['rows'];
        $postIds = [];
        $pageIds = [];
        foreach ($contents as $c) {
            if ((string) $c['type'] === 'page') {
                $pageIds[] = (int) $c['cid'];
            } else {
                $postIds[] = (int) $c['cid'];
            }
        }

        // Seed rows missing from seokit_meta with legacy table.fields so bulk edit never wipes them.
        return [
            'issue' => $issue,
            'total' => $bulkRes['total'],
            'contents' => $contents,
            'postMetas' => MetaRepository::findOrSeedManyByIds($db, 'post', $postIds),
            'pageMetas' => MetaRepository::findOrSeedManyByIds($db, 'page', $pageIds)
        ];
    }

    /**
     * @return array{
     *   filter: string,
     *   total: int,
     *   deferred: bool,
     *   issueRows: array<int, array{source_cid: int, source_title: string, source_type: string, target_path: string, anchor: string, status: string, detail: string}>,
     *   linkRows: array<int, array<string, mixed>>
     * }
     */
    public static function buildLinksTab(
        Db $db,
        Options $options,
        Request $request,
        string $query,
        int $page,
        int $pageSize,
        ?int $now = null
    ): array {
        $now = $now ?? time();
        $rawFilter = $request->get('filter');
        $filter = is_string($rawFilter) ? TextHelper::trim($rawFilter) : 'orphans';
        if (!in_array($filter, ['orphans', 'cornerstone', 'issues'], true)) {
            $filter = 'orphans';
        }

        if ($filter === 'issues') {
            $isDeferred = HealthAuditService::isAuditSnapshotDeferred($db, $options, $now);
            $liRes = $isDeferred
                ? ['total' => 0, 'rows' => []]
                : HealthAuditService::queryLinkIssues($db, $options, $query, $page, $pageSize, $now);

            return [
                'filter' => $filter,
                'total' => $liRes['total'],
                'deferred' => $isDeferred,
                'issueRows' => $liRes['rows'],
                'linkRows' => []
            ];
        }

        $cntQ = $db
            ->select(['COUNT(*)' => 'cnt'])
            ->from('table.contents AS c')
            ->join(
                'table.' . DatabaseMigrator::TABLE_META . ' AS m',
                'm.object_id = c.cid AND m.object_type = c.type',
                Db::LEFT_JOIN
            )
            ->where('c.type IN ?', ['post', 'page'])
            ->where('c.status = ?', 'publish')
            ->where('c.created <= ?', $now)
            ->where("(c.password IS NULL OR c.password = '')");
        $dataQ = $db
            ->select(
                'c.cid',
                'c.title',
                'c.type',
                'm.seo_score',
                'm.readability_score',
                'm.incoming_links',
                'm.outgoing_links',
                'm.is_cornerstone'
            )
            ->from('table.contents AS c')
            ->join(
                'table.' . DatabaseMigrator::TABLE_META . ' AS m',
                'm.object_id = c.cid AND m.object_type = c.type',
                Db::LEFT_JOIN
            )
            ->where('c.type IN ?', ['post', 'page'])
            ->where('c.status = ?', 'publish')
            ->where('c.created <= ?', $now)
            ->where("(c.password IS NULL OR c.password = '')");

        if ($filter === 'cornerstone') {
            $cntQ->where('m.is_cornerstone = ?', 1);
            $dataQ->where('m.is_cornerstone = ?', 1);
        } else {
            // Match HealthAuditService orphan_posts口径: only indexable public content.
            $ov = HealthAuditService::computeOverview($db, $options, $now, false, true);
            if ($ov['deferred']) {
                return ['filter' => $filter, 'total' => 0, 'deferred' => true, 'issueRows' => [], 'linkRows' => []];
            }
            $orphanCids = $ov['issueCids']['orphan_posts'] ?? [];
            if ($orphanCids === []) {
                return ['filter' => $filter, 'total' => 0, 'deferred' => false, 'issueRows' => [], 'linkRows' => []];
            }
            $allMatched = [];
            foreach (array_chunk($orphanCids, 500) as $chunk) {
                $chunkQ = $db
                    ->select(
                        'c.cid',
                        'c.title',
                        'c.type',
                        'm.seo_score',
                        'm.readability_score',
                        'm.incoming_links',
                        'm.outgoing_links',
                        'm.is_cornerstone'
                    )
                    ->from('table.contents AS c')
                    ->join(
                        'table.' . DatabaseMigrator::TABLE_META . ' AS m',
                        'm.object_id = c.cid AND m.object_type = c.type',
                        Db::LEFT_JOIN
                    )
                    ->where('c.type IN ?', ['post', 'page'])
                    ->where('c.status = ?', 'publish')
                    ->where('c.created <= ?', $now)
                    ->where("(c.password IS NULL OR c.password = '')")
                    ->where('c.cid IN ?', $chunk);
                if ($query !== '') {
                    $like = '%' . $query . '%';
                    $chunkQ->where('(c.title LIKE ? OR c.slug LIKE ?)', $like, $like);
                }
                $rows = $db->fetchAll($chunkQ);
                foreach ($rows as $r) {
                    if (is_array($r)) {
                        $allMatched[] = $r;
                    }
                }
            }
            usort($allMatched, static function (array $a, array $b): int {
                return (int) ($b['cid'] ?? 0) <=> (int) ($a['cid'] ?? 0);
            });
            $total = count($allMatched);
            $linkRows = array_slice($allMatched, (max(1, $page) - 1) * max(1, $pageSize), max(1, $pageSize));

            return [
                'filter' => $filter,
                'total' => $total,
                'deferred' => false,
                'issueRows' => [],
                'linkRows' => $linkRows
            ];
        }
        if ($query !== '') {
            $like = '%' . $query . '%';
            $cntQ->where('(c.title LIKE ? OR c.slug LIKE ?)', $like, $like);
            $dataQ->where('(c.title LIKE ? OR c.slug LIKE ?)', $like, $like);
        }
        $cntObj = $db->fetchObject($cntQ);
        $total = is_object($cntObj) ? (int) $cntObj->cnt : 0;
        $linkRows = $db->fetchAll($dataQ->order('c.cid', Db::SORT_DESC)->page($page, $pageSize));

        return [
            'filter' => $filter,
            'total' => $total,
            'deferred' => false,
            'issueRows' => [],
            'linkRows' => $linkRows
        ];
    }

    /**
     * @return array{
     *   prefillSource: string,
     *   redirPage: int,
     *   logPage: int,
     *   rq: string,
     *   lq: string,
     *   rTotal: int,
     *   redirects: array<int, array<string, mixed>>,
     *   lTotal: int,
     *   logs404: array<int, array<string, mixed>>
     * }
     */
    public static function buildRedirectsTab(Db $db, Request $request, int $page, int $pageSize): array
    {
        $rawPrefillSource = $request->get('prefill_source');
        $prefillSource = TextHelper::normalizePath(
            is_string($rawPrefillSource) ? TextHelper::trim($rawPrefillSource) : ''
        );
        if ($prefillSource === '/') {
            $prefillSource = '';
        }
        $redirPage = max(1, (int) ($request->get('rpage') ?? $page));
        $logPage = max(1, (int) ($request->get('lpage') ?? 1));
        $rawRq = $request->get('rq');
        $rq = is_string($rawRq) ? TextHelper::trim($rawRq) : '';
        $rawLq = $request->get('lq');
        $lq = is_string($rawLq) ? TextHelper::trim($rawLq) : '';

        $rCntQ = $db->select(['COUNT(*)' => 'cnt'])->from('table.' . DatabaseMigrator::TABLE_REDIRECTS);
        $rDataQ = $db->select()->from('table.' . DatabaseMigrator::TABLE_REDIRECTS);
        if ($rq !== '') {
            $likeR = '%' . $rq . '%';
            $rCntQ->where('(source_path LIKE ? OR target_url LIKE ? OR note LIKE ?)', $likeR, $likeR, $likeR);
            $rDataQ->where('(source_path LIKE ? OR target_url LIKE ? OR note LIKE ?)', $likeR, $likeR, $likeR);
        }
        $rCntObj = $db->fetchObject($rCntQ);
        $rTotal = is_object($rCntObj) ? (int) $rCntObj->cnt : 0;
        $redirects = $db->fetchAll($rDataQ->order('id', Db::SORT_DESC)->page($redirPage, $pageSize));

        $lCntQ = $db->select(['COUNT(*)' => 'cnt'])->from('table.' . DatabaseMigrator::TABLE_LOGS_404);
        $lDataQ = $db->select()->from('table.' . DatabaseMigrator::TABLE_LOGS_404);
        if ($lq !== '') {
            $likeL = '%' . $lq . '%';
            $lCntQ->where('(request_path LIKE ? OR referer LIKE ?)', $likeL, $likeL);
            $lDataQ->where('(request_path LIKE ? OR referer LIKE ?)', $likeL, $likeL);
        }
        $lCntObj = $db->fetchObject($lCntQ);
        $lTotal = is_object($lCntObj) ? (int) $lCntObj->cnt : 0;
        $logs404 = $db->fetchAll(
            $lDataQ->order('hits', Db::SORT_DESC)->order('last_seen_at', Db::SORT_DESC)->page($logPage, $pageSize)
        );

        return [
            'prefillSource' => $prefillSource,
            'redirPage' => $redirPage,
            'logPage' => $logPage,
            'rq' => $rq,
            'lq' => $lq,
            'rTotal' => $rTotal,
            'redirects' => $redirects,
            'lTotal' => $lTotal,
            'logs404' => $logs404
        ];
    }

    /**
     * @return array{
     *   snap: array{ts: int, reason: string, count: int, hasRedirects: bool}|null,
     *   cacheStatus: array{version: int, files: int, backend: string},
     *   ckStatus: array{installed: bool, active: bool, available: bool, driver: string},
     *   diagLogs: array<int, array{ts: int, op: string, cid: int, msg: string}>,
     *   seoBeerIntel: array<string, mixed>|null
     * }
     */
    public static function buildToolsTab(): array
    {
        return [
            'snap' => BackupRestoreService::getUndoSnapshotInfo(),
            'cacheStatus' => PublicCache::getStatus(),
            'ckStatus' => EcosystemBridge::cacheKitStatus(),
            'diagLogs' => DiagnosticLogger::all(),
            'seoBeerIntel' => SeoBeerClient::getCachedIntel()
        ];
    }
}
