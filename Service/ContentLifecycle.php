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
 * Coordinates Post/Page lifecycle hooks safely across Typecho 1.2.1, 1.3.0, and master:
 * - Captures before-write snapshots (old URL, public status, child draft CIDs).
 * - Isolates draft/revision SEO meta under ('draft', $draftCid) so live published meta is never polluted.
 * - On publish, persists live meta, cleans stale draft rows, syncs shared table.fields,
 *   updates SitemapExpert if active, rebuilds link graph, creates auto-301 on slug change,
 *   and triggers optional async IndexNow / Baidu Push.
 * - Preserves existing meta when seokit[_present] is absent (XML-RPC, quick edit, etc.).
 */
final class ContentLifecycle
{
    /** @var array<int, array{oldPath: string, wasPublic: bool, oldDraftCids: array<int, int>}> */
    private static array $writeSnapshots = [];

    /**
     * Hook: Widget\Contents\Post\Edit::write & Page\Edit::write (filter)
     *
     * @param array<string, mixed> $contents
     * @param object $widget
     * @return array<string, mixed>
     */
    public static function onBeforeWrite(array $contents, object $widget): array
    {
        $cid = self::extractCid($widget);
        if ($cid > 0) {
            try {
                $db = Db::get();
                $options = Options::alloc();
                $row = $db->fetchRow(
                    $db
                        ->select('cid', 'slug', 'created', 'type', 'status', 'password')
                        ->from('table.contents')
                        ->where('cid = ?', $cid)
                        ->limit(1)
                );
                if (is_array($row)) {
                    $resolver = new TrustedUrlResolver($db, $options);
                    $mids = self::fetchCategoryMids($db, $cid);
                    $url = $resolver->contentUrl($row, $mids) ?? '';
                    $oldPath = $url !== '' ? $resolver->toLocalPath($url) ?? '' : '';
                    $wasPublic = EligibilityPolicy::isStrictlyPublicContent($row, time());

                    self::$writeSnapshots[$cid] = [
                        'oldPath' => $oldPath,
                        'wasPublic' => $wasPublic,
                        'oldDraftCids' => MetaRepository::findChildDraftCids($db, $cid)
                    ];
                }
            } catch (Throwable $e) {
                // Never block writing.
            }
        }

        return $contents;
    }

    /**
     * Hook: Widget\Contents\Post\Edit::finishSave & Page\Edit::finishSave
     *
     * @param array<string, mixed> $contents
     * @param object $widget
     */
    public static function onFinishSave(array $contents, object $widget): void
    {
        try {
            $seokitPayload = self::extractSeokitPostPayload();
            if ($seokitPayload === null) {
                return;
            }

            $cid = self::extractCid($widget);
            if ($cid <= 0) {
                return;
            }

            $db = Db::get();
            DatabaseMigrator::ensureSchemaCurrent($db);
            $row = $db->fetchRow(
                $db
                    ->select('cid', 'title', 'slug', 'text', 'type', 'parent')
                    ->from('table.contents')
                    ->where('cid = ?', $cid)
                    ->limit(1)
            );
            if (!is_array($row)) {
                return;
            }

            $rowType = (string) ($row['type'] ?? '');
            $targetDraftCid = 0;
            if (($rowType === 'post_draft' || $rowType === 'page_draft') && (int) ($row['parent'] ?? 0) === 0) {
                $targetDraftCid = $cid;
            } elseif ($rowType === 'post' || $rowType === 'page') {
                $targetDraftCid = MetaRepository::findUniqueChildDraftCid($db, $cid);
            }

            if ($targetDraftCid <= 0) {
                return;
            }

            // Compute live score against the draft content itself when available.
            $draftRow = $targetDraftCid === $cid
                ? $row
                : $db->fetchRow(
                    $db
                        ->select('title', 'slug', 'text')
                        ->from('table.contents')
                        ->where('cid = ?', $targetDraftCid)
                        ->limit(1)
                );
            $isPageDraft = $rowType === 'page' || $rowType === 'page_draft';
            $payload = self::enrichWithScores(
                $db,
                Options::alloc(),
                $seokitPayload,
                is_array($draftRow) ? $draftRow : $row,
                $cid,
                $isPageDraft
            );
            MetaRepository::upsert($db, 'draft', $targetDraftCid, $payload);
        } catch (Throwable $e) {
            DiagnosticLogger::record('draft_save', $e->getMessage(), $cid ?? 0);
        }
    }

    /**
     * Hook: Widget\Contents\Post\Edit::finishPublish & Page\Edit::finishPublish
     *
     * @param array<string, mixed> $contents
     * @param object $widget
     */
    public static function onFinishPublish(array $contents, object $widget): void
    {
        try {
            $cid = self::extractCid($widget);
            if ($cid <= 0) {
                return;
            }

            $db = Db::get();
            DatabaseMigrator::ensureSchemaCurrent($db);
            $options = Options::alloc();
            $config = ConfigManager::load($options);

            $row = $db->fetchRow(
                $db
                    ->select('cid', 'title', 'slug', 'created', 'text', 'type', 'status', 'password')
                    ->from('table.contents')
                    ->where('cid = ?', $cid)
                    ->limit(1)
            );
            if (!is_array($row)) {
                return;
            }

            $snapshot = self::$writeSnapshots[$cid] ?? ['oldPath' => '', 'wasPublic' => false, 'oldDraftCids' => []];
            unset(self::$writeSnapshots[$cid]);

            $realType = (string) ($row['type'] ?? 'post');
            $isDraftRow = $realType === 'post_draft' || $realType === 'page_draft';
            $objectType = $isDraftRow ? 'draft' : ($realType === 'page' ? 'page' : 'post');
            $now = time();
            $isPublic = !$isDraftRow && EligibilityPolicy::isStrictlyPublicContent($row, $now);

            $seokitPayload = self::extractSeokitPostPayload();
            if ($seokitPayload !== null) {
                $enriched = self::enrichWithScores(
                    $db,
                    $options,
                    $seokitPayload,
                    $row,
                    $cid,
                    in_array($realType, ['page', 'page_draft'], true)
                );
                MetaRepository::upsert($db, $objectType, $cid, $enriched);

                if (!$isDraftRow) {
                    // Clean up promoted draft rows (self draft row + prior child drafts).
                    MetaRepository::delete($db, 'draft', $cid);
                    foreach ($snapshot['oldDraftCids'] as $oldDraftCid) {
                        MetaRepository::delete($db, 'draft', $oldDraftCid);
                    }

                    // Sync shared custom-field contract to live table.fields row only.
                    $savedMeta = MetaRepository::find($db, $objectType, $cid);
                    if ($savedMeta !== null) {
                        MetaRepository::syncSharedFieldsToLive($db, $cid, $savedMeta);
                    }
                }
            } elseif (!$isDraftRow) {
                // No seokit[_present]: preserve existing live meta; promote draft meta only if live is absent.
                $liveMeta = MetaRepository::find($db, $objectType, $cid);
                if ($liveMeta === null) {
                    $draftMeta = MetaRepository::find($db, 'draft', $cid);
                    if ($draftMeta !== null) {
                        MetaRepository::upsert($db, $objectType, $cid, $draftMeta);
                        MetaRepository::delete($db, 'draft', $cid);
                    }
                }
            }

            if (!$isDraftRow) {
                $catMids = self::fetchCategoryMids($db, $cid);
                UrlIndexService::syncOne($db, $options, $cid, $row, $catMids, $now);
                LinkGraphService::rebuildForSource(
                    $db,
                    $options,
                    $cid,
                    $objectType,
                    (string) ($row['text'] ?? ''),
                    $isPublic
                );
                PublicCache::bumpVersion();
                EcosystemBridge::purgeSpeedKitContents([$cid], $options);

                $resolver = new TrustedUrlResolver($db, $options);
                $newUrl = $resolver->contentUrl($row, $catMids) ?? '';
                $newPath = $newUrl !== '' ? $resolver->toLocalPath($newUrl) ?? '' : '';

                if (
                    (int) $config['enableAutoRedirectOnSlugChange'] === 1
                    && $snapshot['wasPublic']
                    && $isPublic
                    && $snapshot['oldPath'] !== ''
                    && $newPath !== ''
                    && $snapshot['oldPath'] !== $newPath
                    && !RedirectManager::isProtectedPath($snapshot['oldPath'])
                ) {
                    // Ensure the live new path can never remain hijacked by any prior exact redirect rule.
                    $newHash = RedirectManager::pathHash('exact', $newPath);
                    $db->query(
                        $db->delete('table.' . DatabaseMigrator::TABLE_REDIRECTS)->where(
                            'match_type = ? AND path_hash = ?',
                            'exact',
                            $newHash
                        ),
                        Db::WRITE
                    );
                    $ruleRes = RedirectManager::saveRule(
                        $db,
                        $snapshot['oldPath'],
                        'exact',
                        $newPath,
                        301,
                        'Slug 变更自动生成',
                        false,
                        1
                    );
                    if (!$ruleRes['ok']) {
                        error_log('SEOKit auto-redirect skipped: ' . $ruleRes['error']);
                    }
                }

                // Explicit post-sync notification to SitemapExpert so hook load order never leaves stale XML.
                self::notifySitemapExpertIfActive($cid);

                // Optional push notifications only when SEOKit owns them (no duplicate pushes with SitemapExpert).
                if ($isPublic && $newUrl !== '') {
                    self::maybePushUrl($config, $resolver, $newUrl, $row);
                }
            }
        } catch (Throwable $e) {
            DiagnosticLogger::record('publish_sync', $e->getMessage(), self::extractCid($widget));
        }
    }

    /**
     * Hook: Widget\Contents\Post\Edit::finishMark & Page\Edit::finishMark
     *
     * @param mixed $status
     * @param mixed $cid
     */
    public static function onFinishMark($status, $cid): void
    {
        $intCid = (int) $cid;
        if ($intCid <= 0) {
            return;
        }
        try {
            $db = Db::get();
            DatabaseMigrator::ensureSchemaCurrent($db);
            $options = Options::alloc();
            $row = $db->fetchRow(
                $db
                    ->select('cid', 'slug', 'created', 'type', 'status', 'password', 'text')
                    ->from('table.contents')
                    ->where('cid = ?', $intCid)
                    ->limit(1)
            );
            if (!is_array($row)) {
                return;
            }
            $type = (string) ($row['type'] ?? 'post');
            if ($type !== 'post' && $type !== 'page') {
                return;
            }
            $row['status'] = (string) $status;
            $now = time();
            $isPublic = EligibilityPolicy::isStrictlyPublicContent($row, $now);
            UrlIndexService::syncOne($db, $options, $intCid, $row, null, $now);
            LinkGraphService::rebuildForSource($db, $options, $intCid, $type, (string) ($row['text'] ?? ''), $isPublic);
            PublicCache::bumpVersion();
            EcosystemBridge::purgeSpeedKitContents([$intCid], $options);
            self::notifySitemapExpertIfActive($intCid);
        } catch (Throwable $e) {
            DiagnosticLogger::record('mark_sync', $e->getMessage(), $intCid);
        }
    }

    /**
     * Hook: Widget\Contents\Post\Edit::delete & Page\Edit::delete
     *
     * @param mixed $cid
     */
    public static function onBeforeDelete($cid): void
    {
        $intCid = (int) $cid;
        if ($intCid <= 0) {
            return;
        }
        try {
            $db = Db::get();
            $draftCids = MetaRepository::findChildDraftCids($db, $intCid);
            self::$writeSnapshots[$intCid] = [
                'oldPath' => '',
                'wasPublic' => false,
                'oldDraftCids' => $draftCids
            ];
            LinkGraphService::removeForContent($db, $intCid);
        } catch (Throwable $e) {
            // Safely ignore.
        }
    }

    /**
     * Hook: Widget\Contents\Post\Edit::finishDelete & Page\Edit::finishDelete
     *
     * @param mixed $cid
     */
    public static function onFinishDelete($cid): void
    {
        $intCid = (int) $cid;
        if ($intCid <= 0) {
            return;
        }
        try {
            $db = Db::get();
            $snapshot = self::$writeSnapshots[$intCid] ?? ['oldDraftCids' => []];
            unset(self::$writeSnapshots[$intCid]);

            MetaRepository::delete($db, 'post', $intCid);
            MetaRepository::delete($db, 'page', $intCid);
            MetaRepository::delete($db, 'draft', $intCid);
            UrlIndexService::removeOne($db, $intCid);
            PublicCache::bumpVersion();
            EcosystemBridge::purgeSpeedKitContents([$intCid]);
            foreach ($snapshot['oldDraftCids'] as $draftCid) {
                MetaRepository::delete($db, 'draft', $draftCid);
            }
            // SitemapExpert handles its own finishDelete hook when active & registered; fall back otherwise.
            if (SynergyDetector::isSitemapExpertActive()) {
                $plugins = Options::alloc()->plugins;
                $handles = is_array($plugins) && isset($plugins['handles']) && is_array($plugins['handles'])
                    ? $plugins['handles']
                    : [];
                $postKey = 'Widget\\Contents\\Post\\Edit:finishDelete';
                $pageKey = 'Widget\\Contents\\Page\\Edit:finishDelete';
                $registered = false;
                foreach ([$postKey, $pageKey] as $hk) {
                    $callbacks = $handles[$hk] ?? null;
                    if (!is_array($callbacks)) {
                        continue;
                    }
                    foreach ($callbacks as $cb) {
                        if (
                            is_array($cb)
                            && isset($cb[0])
                            && $cb[0] === 'TypechoPlugin\\SitemapExpert\\Service\\LifecycleObserver'
                        ) {
                            $registered = true;
                            break 2;
                        }
                    }
                }
                if (!$registered) {
                    EcosystemBridge::invalidateSitemapExpert(true);
                }
            }
        } catch (Throwable $e) {
            DiagnosticLogger::record('delete_sync', $e->getMessage(), $intCid);
        }
    }

    /**
     * Extract `seokit[...]` payload from POST request ONLY when `seokit[_present]=1` marker is present.
     *
     * @return array<string, mixed>|null
     */
    private static function extractSeokitPostPayload(): ?array
    {
        if (!isset($_POST['seokit']) || !is_array($_POST['seokit'])) {
            return null;
        }
        $raw = $_POST['seokit'];
        if (($raw['_present'] ?? '') !== '1') {
            return null;
        }
        unset($raw['_present']);
        /** @var array<string, mixed> $out */
        $out = [];
        foreach ($raw as $k => $v) {
            if (is_string($k)) {
                $out[$k] = $v;
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function enrichWithScores(
        Db $db,
        Options $options,
        array $payload,
        array $row,
        int $excludeCid,
        ?bool $isPage = null
    ): array {
        $resolver = new TrustedUrlResolver($db, $options);
        $focusKw = isset($payload['focus_kw']) ? (string) $payload['focus_kw'] : '';
        $conflicts = $focusKw !== '' ? count(MetaRepository::findFocusKeywordConflicts($db, $focusKw, $excludeCid)) : 0;

        $config = ConfigManager::load($options);
        $resolvedIsPage = $isPage ?? in_array((string) ($row['type'] ?? 'post'), ['page', 'page_draft'], true);
        $tplKey = $resolvedIsPage ? 'pageTitleTemplate' : 'postTitleTemplate';

        $analysis = ContentAnalyzer::analyze([
            'title' => (string) ($row['title'] ?? ''),
            'seo_title' => (string) ($payload['seo_title'] ?? ''),
            'seo_desc' => (string) ($payload['seo_desc'] ?? ''),
            'slug' => (string) ($row['slug'] ?? ''),
            'text' => (string) ($row['text'] ?? ''),
            'focus_kw' => $focusKw,
            'is_cornerstone' => ConfigManager::toFlag($payload['is_cornerstone'] ?? 0),
            'geo_summary' => (string) ($payload['geo_summary'] ?? ''),
            'geo_takeaways' => (string) ($payload['geo_takeaways'] ?? ''),
            'site_url' => $resolver->siteUrl() ?? '',
            'kw_conflicts' => $conflicts,
            'default_title_template' => (string) ($config[$tplKey] ?? ''),
            'site_name' => (string) $options->title,
            'site_desc' => (string) $options->description,
            'sep' => (string) ($config['titleSeparator'] ?? '-')
        ]);

        $payload['seo_score'] = $analysis['seoScore'];
        $payload['readability_score'] = $analysis['readabilityScore'];

        return $payload;
    }

    public static function notifySitemapExpertIfActive(int $cid): void
    {
        $observerClass = 'TypechoPlugin\\SitemapExpert\\Service\\LifecycleObserver';
        if (SynergyDetector::isSitemapExpertActive() && class_exists($observerClass)) {
            try {
                $observerClass::reconcile($cid, false);
            } catch (Throwable $e) {
                DiagnosticLogger::record('sitemapexpert_sync', $e->getMessage(), $cid);
            }
        }
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $row
     */
    private static function maybePushUrl(array $config, TrustedUrlResolver $resolver, string $url, array $row): void
    {
        $seActive = SynergyDetector::isSitemapExpertActive();
        $metaType = (string) ($row['type'] ?? 'post') === 'page' ? 'page' : 'post';
        $cid = (int) ($row['cid'] ?? 0);
        $meta = MetaRepository::find(Db::get(), $metaType, $cid) ?? MetaRepository::emptyMeta($metaType, $cid);
        $fields = MetaRepository::loadContentFields(Db::get(), $cid);

        if (!EligibilityPolicy::isPubliclyIndexable($row, $meta, $fields, $url, time(), $resolver)) {
            return;
        }

        $synergy = SynergyDetector::inspect($config);
        $siteUrl = $resolver->siteUrl() ?? '';
        $host = (string) (parse_url($siteUrl, PHP_URL_HOST) ?? '');

        $tasks = [];

        if (
            (int) $config['enableIndexNow'] === 1
            && !($seActive && ($synergy['capabilities']['indexnow']['conflict'] ?? false) === true)
        ) {
            $key = (string) ($config['indexNowKey'] ?? '');
            if ($key !== '' && $host !== '') {
                $payload = json_encode([
                    'host' => $host,
                    'key' => $key,
                    'keyLocation' => $resolver->endpointUrl($key . '.txt') ?? '',
                    'urlList' => [$url]
                ]);
                if (is_string($payload)) {
                    $tasks[] = [
                        'url' => 'https://api.indexnow.org/indexnow',
                        'body' => $payload,
                        'headers' => ['Content-Type: application/json; charset=utf-8']
                    ];
                }
            }
        }

        if (
            (int) $config['enableBaiduPush'] === 1
            && !($seActive && ($synergy['capabilities']['baidu']['conflict'] ?? false) === true)
        ) {
            $token = (string) ($config['baiduPushToken'] ?? '');
            if ($token !== '' && $siteUrl !== '') {
                $tasks[] = [
                    'url' =>
                        'https://data.zz.baidu.com/urls?site='
                            . rawurlencode($siteUrl)
                            . '&token='
                            . rawurlencode($token),
                    'body' => $url . "\n",
                    'headers' => ['Content-Type: text/plain']
                ];
            }
        }

        if ($tasks === []) {
            return;
        }

        $runner = static function () use ($tasks): void {
            if (PHP_SAPI !== 'cli' && function_exists('fastcgi_finish_request')) {
                @fastcgi_finish_request();
            }
            foreach ($tasks as $task) {
                SafeHttpClient::post($task['url'], $task['body'], $task['headers'], 5, true);
            }
        };

        if (PHP_SAPI !== 'cli') {
            register_shutdown_function($runner);
        } else {
            $runner();
        }
    }

    /**
     * @return array<int, int>
     */
    private static function fetchCategoryMids(Db $db, int $cid): array
    {
        try {
            $rows = $db->fetchAll(
                $db
                    ->select('r.mid')
                    ->from('table.relationships AS r')
                    ->join('table.metas AS m', 'm.mid = r.mid')
                    ->where('r.cid = ? AND m.type = ?', $cid, 'category')
            );
            $mids = [];
            foreach ($rows as $row) {
                if (is_array($row) && isset($row['mid'])) {
                    $mids[] = (int) $row['mid'];
                }
            }

            return $mids;
        } catch (Throwable $e) {
            return [];
        }
    }

    private static function extractCid(object $widget): int
    {
        if (isset($widget->cid) && is_numeric($widget->cid) && (int) $widget->cid > 0) {
            return (int) $widget->cid;
        }
        $req = method_exists($widget, '___request') ? $widget->___request() : $widget->request ?? null;
        if (is_object($req) && method_exists($req, 'get')) {
            $raw = $req->get('cid');
            if (is_numeric($raw) && (int) $raw > 0) {
                return (int) $raw;
            }
        }

        return 0;
    }
}
