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
        'stale_cornerstone'
    ];

    /** @var int 180 days in seconds for cornerstone freshness warning */
    public const STALE_CORNERSTONE_SECONDS = 15552000;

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
     *   issues: array<int, array{key: string, label: string, severity: string, count: int, tab: string, desc: string}>,
     *   issueCids: array<string, array<int, int>>
     * }
     */
    public static function computeOverview(Db $db, Options $options, ?int $now = null): array
    {
        $now = $now ?? time();
        $dataset = self::scanPublicDataset($db, $options, $now);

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
            'healthScore' => $healthScore,
            'issues' => $issues,
            'issueCids' => $dataset['issueCids']
        ];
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
            $dataset = self::scanPublicDataset($db, $options, $now);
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

        $resolver = new TrustedUrlResolver($db, $options);
        $dataset = self::scanPublicDataset($db, $options, $now);
        $items = $dataset['linkIssues'];

        if ($queryLower !== '') {
            $filtered = [];
            foreach ($items as $item) {
                $hay = TextHelper::strtolower(
                    $item['source_title'] . ' ' . $item['target_path'] . ' ' . $item['detail']
                );
                if (strpos($hay, $queryLower) !== false) {
                    $filtered[] = $item;
                }
            }
            $items = $filtered;
        }

        $total = count($items);
        $slice = array_slice($items, ($page - 1) * $pageSize, $pageSize);

        unset($resolver);

        return ['total' => $total, 'rows' => $slice];
    }

    /**
     * @return array{
     *   totalPublic: int,
     *   indexable: int,
     *   good: int,
     *   warn: int,
     *   bad: int,
     *   unscored: int,
     *   issueCids: array<string, array<int, int>>,
     *   linkIssues: array<int, array{source_cid: int, source_title: string, source_type: string, target_path: string, anchor: string, status: string, detail: string}>
     * }
     */
    private static function scanPublicDataset(Db $db, Options $options, int $now): array
    {
        $resolver = new TrustedUrlResolver($db, $options);
        $rows = $db->fetchAll(
            $db
                ->select('cid', 'title', 'slug', 'created', 'modified', 'text', 'type', 'status', 'password')
                ->from('table.contents')
                ->where('type IN ?', ['post', 'page'])
                ->where('status = ?', 'publish')
                ->where('created <= ?', $now)
                ->where("(password IS NULL OR password = '')")
                ->order('cid', Db::SORT_ASC)
        );

        $cids = [];
        $postIds = [];
        $pageIds = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !isset($row['cid'])) {
                continue;
            }
            $cid = (int) $row['cid'];
            $cids[] = $cid;
            if ((string) $row['type'] === 'page') {
                $pageIds[] = $cid;
            } else {
                $postIds[] = $cid;
            }
        }

        $postMetas = MetaRepository::findOrSeedManyByIds($db, 'post', $postIds);
        $pageMetas = MetaRepository::findOrSeedManyByIds($db, 'page', $pageIds);
        $fieldsMap = MetaRepository::loadContentFieldsMap($db, $cids);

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

        $catsByCid = [];
        if ($cids !== []) {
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

        foreach ($rows as $row) {
            if (!is_array($row) || !isset($row['cid'])) {
                continue;
            }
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
            'totalPublic' => count($rows),
            'indexable' => $indexable,
            'good' => $good,
            'warn' => $warn,
            'bad' => $bad,
            'unscored' => $unscored,
            'issueCids' => $issueCids,
            'linkIssues' => $linkIssues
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
