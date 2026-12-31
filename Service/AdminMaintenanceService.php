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
 * Pure maintenance, export/import, backup/restore, cache, and chunked rebuild operations
 * delegated by AdminAction after authentication, RBAC, POST, and CSRF verification.
 */
final class AdminMaintenanceService
{
    /**
     * @return array{
     *   status: int,
     *   json: array<string, mixed>,
     *   tab: string,
     *   message: string,
     *   noticeType: string
     * }
     */
    public static function refreshHealthAudit(Db $db, Options $options): array
    {
        $overview = HealthAuditService::computeOverview($db, $options, null, true, false);
        $saved = $overview['cacheSaved'];
        $busy = $overview['stale'] && !$saved;
        $status = $busy ? 409 : ($saved ? 200 : 500);
        $json = [
            'ok' => !$busy && $saved,
            'healthScore' => $overview['healthScore'],
            'totalPublic' => $overview['totalPublic'],
            'generatedAt' => $overview['generatedAt'],
            'cacheSaved' => $saved,
            'stale' => $overview['stale'],
            'cacheBackend' => $overview['cacheBackend']
        ];

        if ($busy) {
            return [
                'status' => $status,
                'json' => $json,
                'tab' => 'overview',
                'message' => '另一体检任务正在执行中，请稍候刷新查看最新快照。',
                'noticeType' => 'notice'
            ];
        }
        if (!$saved) {
            return [
                'status' => $status,
                'json' => $json,
                'tab' => 'overview',
                'message' => '体检已完成，但快照写入缓存失败，请检查缓存目录权限或诊断日志。',
                'noticeType' => 'notice'
            ];
        }

        return [
            'status' => $status,
            'json' => $json,
            'tab' => 'overview',
            'message' => sprintf(
                '全站 SEO 体检已完成并写入缓存：共扫描 %d 篇公开内容，健康度 %d / 100。',
                $overview['totalPublic'],
                $overview['healthScore']
            ),
            'noticeType' => 'success'
        ];
    }

    /**
     * @return array{processed: int, pruned: int}
     */
    public static function rebuildFullIndex(Db $db, Options $options, ?int $now = null): array
    {
        $now = $now ?? time();
        $pruned = MetaRepository::pruneOrphanDrafts($db);

        // Phase 1: rebuild lightweight URL path index in cursor batches (no post body read).
        $urlCursor = 0;
        do {
            $urlStep = UrlIndexService::rebuildChunk($db, $options, $urlCursor, 200, $now);
            $urlCursor = $urlStep['lastCid'];
        } while (!$urlStep['done']);

        // Phase 2: analyze SEO & rebuild internal links in bounded 50-row cursor batches (no OOM).
        $cursor = 0;
        $count = 0;
        do {
            $batch = self::processRebuildBatch($db, $options, $cursor, 50, $now);
            $count += $batch['processed'];
            $cursor = $batch['lastCid'];
        } while (!$batch['done']);

        PublicCache::bumpVersion();

        return ['processed' => $count, 'pruned' => $pruned];
    }

    /**
     * @return array<string, mixed>
     */
    public static function rebuildIndexChunk(
        Db $db,
        Options $options,
        string $phase,
        int $afterCid,
        int $limit,
        ?int $now = null
    ): array {
        $now = $now ?? time();
        $afterCid = max(0, $afterCid);
        $limit = max(10, min(200, $limit));

        $totalObj = $db->fetchObject($db->select(['COUNT(*)' => 'cnt'])->from('table.contents')->where('type IN ?', [
            'post',
            'page'
        ]));
        $total = is_object($totalObj) ? (int) $totalObj->cnt : 0;

        if ($phase === 'urls') {
            $pruned = $afterCid === 0 ? MetaRepository::pruneOrphanDrafts($db) : 0;
            $step = UrlIndexService::rebuildChunk($db, $options, $afterCid, 200, $now);

            return [
                'ok' => true,
                'phase' => 'urls',
                'processed' => $step['processed'],
                'last_cid' => $step['lastCid'],
                'done' => $step['done'],
                'next_phase' => $step['done'] ? 'analyze' : 'urls',
                'total' => $total,
                'pruned' => $pruned
            ];
        }

        $step = self::processRebuildBatch($db, $options, $afterCid, $limit, $now);
        if ($step['done']) {
            PublicCache::bumpVersion();
        }

        return [
            'ok' => true,
            'phase' => 'analyze',
            'processed' => $step['processed'],
            'last_cid' => $step['lastCid'],
            'done' => $step['done'],
            'next_phase' => $step['done'] ? 'complete' : 'analyze',
            'total' => $total,
            'pruned' => 0
        ];
    }

    /**
     * @return array{processed: int, lastCid: int, done: bool}
     */
    private static function processRebuildBatch(Db $db, Options $options, int $afterCid, int $limit, int $now): array
    {
        $resolver = new TrustedUrlResolver($db, $options);
        $siteUrl = $resolver->siteUrl() ?? '';
        $config = ConfigManager::load($options);
        if ($afterCid === 0) {
            LinkGraphService::pruneOrphanEdges($db);
        }

        $contents = $db->fetchAll(
            $db
                ->select('cid', 'title', 'slug', 'created', 'text', 'type', 'status', 'password')
                ->from('table.contents')
                ->where('type IN ?', ['post', 'page'])
                ->where('cid > ?', max(0, $afterCid))
                ->order('cid', Db::SORT_ASC)
                ->limit($limit)
        );
        if ($contents === []) {
            return ['processed' => 0, 'lastCid' => $afterCid, 'done' => true];
        }

        $count = 0;
        $lastCid = $afterCid;
        foreach ($contents as $row) {
            if (!is_array($row) || !isset($row['cid'])) {
                continue;
            }
            $cid = (int) $row['cid'];
            $type = (string) $row['type'];
            $existing = MetaRepository::find($db, $type, $cid) ?? MetaRepository::seedFromLegacyFields(
                $db,
                $type,
                $cid
            );
            $focusKw = (string) $existing['focus_kw'];
            $conflicts = $focusKw !== '' ? count(MetaRepository::findFocusKeywordConflicts($db, $focusKw, $cid)) : 0;

            $tplKey = $type === 'page' ? 'pageTitleTemplate' : 'postTitleTemplate';
            $analysis = ContentAnalyzer::analyze([
                'title' => (string) ($row['title'] ?? ''),
                'seo_title' => (string) $existing['seo_title'],
                'seo_desc' => (string) $existing['seo_desc'],
                'slug' => (string) ($row['slug'] ?? ''),
                'text' => (string) ($row['text'] ?? ''),
                'focus_kw' => $focusKw,
                'is_cornerstone' => (int) $existing['is_cornerstone'],
                'geo_summary' => (string) ($existing['geo_summary'] ?? ''),
                'geo_takeaways' => (string) ($existing['geo_takeaways'] ?? ''),
                'site_url' => $siteUrl,
                'kw_conflicts' => $conflicts,
                'default_title_template' => (string) ($config[$tplKey] ?? ''),
                'site_name' => (string) $options->title,
                'site_desc' => (string) $options->description,
                'sep' => (string) ($config['titleSeparator'] ?? '-')
            ]);

            MetaRepository::upsert($db, $type, $cid, [
                'seo_score' => $analysis['seoScore'],
                'readability_score' => $analysis['readabilityScore']
            ]);

            $isPublic = EligibilityPolicy::isStrictlyPublicContent($row, $now);
            LinkGraphService::rebuildForSource($db, $options, $cid, $type, (string) ($row['text'] ?? ''), $isPublic);
            $lastCid = $cid;
            $count++;
        }

        return [
            'processed' => $count,
            'lastCid' => $lastCid,
            'done' => count($contents) < $limit
        ];
    }

    public static function exportRedirectsCsv(Db $db): string
    {
        $rows = $db->fetchAll(
            $db
                ->select('source_path', 'match_type', 'target_url', 'status_code', 'hits', 'enabled', 'note')
                ->from('table.' . DatabaseMigrator::TABLE_REDIRECTS)
                ->order('id', Db::SORT_DESC)
        );
        $lines = ['source_path,match_type,target_url,status_code,hits,enabled,note'];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $cells = [
                TextHelper::escCsv((string) ($row['source_path'] ?? '')),
                TextHelper::escCsv((string) ($row['match_type'] ?? 'exact')),
                TextHelper::escCsv((string) ($row['target_url'] ?? '')),
                (string) (int) ($row['status_code'] ?? 301),
                (string) (int) ($row['hits'] ?? 0),
                (string) (int) ($row['enabled'] ?? 1),
                TextHelper::escCsv((string) ($row['note'] ?? ''))
            ];
            $escaped = array_map(static function (string $c): string {
                return '"' . str_replace('"', '""', $c) . '"';
            }, $cells);
            $lines[] = implode(',', $escaped);
        }

        return "\xEF\xBB\xBF" . implode("\n", $lines) . "\n";
    }

    public static function exportConfigJson(): string
    {
        $config = ConfigManager::load();
        $export = [
            'plugin' => ConfigManager::PLUGIN_NAME,
            'version' => ConfigManager::VERSION,
            'exported_at' => gmdate('c'),
            'config' => ConfigManager::exportSafe($config)
        ];

        return (string) json_encode($export, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @return array{tab: string, message: string, noticeType: string}
     */
    public static function importConfigJson(string $rawJson): array
    {
        if (strlen($rawJson) > 131072) {
            return ['tab' => 'overview', 'message' => '导入 JSON 过大（上限 128 KB）。', 'noticeType' => 'error'];
        }
        $decoded = json_decode($rawJson, true);
        if (!is_array($decoded) || !isset($decoded['config']) || !is_array($decoded['config'])) {
            return ['tab' => 'overview', 'message' => 'JSON 格式无效，缺少 config 对象。', 'noticeType' => 'error'];
        }
        $current = ConfigManager::load();
        $incoming = $decoded['config'];
        // Security: never allow JSON import to overwrite secrets, AI endpoint binding, or dangerous flags.
        unset(
            $incoming['aiApiKey'],
            $incoming['aiApiEndpoint'],
            $incoming['enableAiAssistant'],
            $incoming['indexNowKey'],
            $incoming['baiduPushToken'],
            $incoming['dropDataOnDeactivate'],
            $incoming['allowExternalRedirects']
        );
        $merged = ConfigManager::normalize(array_merge($current, $incoming));
        $validationError = ConfigManager::validate($merged);
        if ($validationError !== null) {
            return [
                'tab' => 'tools',
                'message' => '导入校验未通过：' . $validationError,
                'noticeType' => 'error'
            ];
        }

        try {
            $saved = ConfigManager::persistAndSyncRoutes($merged, true);
            $extra = $saved['skipped'] !== []
                ? '；冲突路由已保持关闭：' . implode('；', array_values($saved['skipped']))
                : '';

            return [
                'tab' => 'tools',
                'message' => '配置导入成功并已同步路由（AI 连接与敏感密钥保持不变）' . $extra . '。',
                'noticeType' => 'success'
            ];
        } catch (Throwable $e) {
            DiagnosticLogger::record('config_import', $e->getMessage());

            return ['tab' => 'tools', 'message' => '写入配置或同步路由失败。', 'noticeType' => 'error'];
        }
    }

    public static function exportFullBackupJson(Db $db): string
    {
        $backup = BackupRestoreService::exportFullBackup($db, ConfigManager::load());

        return (string) json_encode($backup, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @return array{ok: bool, message: string}
     */
    public static function importFullBackup(Db $db, string $rawJson, string $mode): array
    {
        $safeMode = $mode === 'replace' ? 'replace' : 'merge';

        return BackupRestoreService::importFullBackup($db, $rawJson, $safeMode);
    }

    public static function exportMetaCsv(Db $db): string
    {
        return BackupRestoreService::exportMetaCsv($db);
    }

    /**
     * @return array{ok: bool, message: string}
     */
    public static function rollbackSnapshot(Db $db): array
    {
        return BackupRestoreService::rollbackUndoSnapshot($db);
    }

    public static function clearCaches(): int
    {
        $removed = PublicCache::clearAll();
        EcosystemBridge::purgeSpeedKitAll();

        return $removed;
    }

    public static function clearDiagnosticLogs(): void
    {
        DiagnosticLogger::clear();
    }
}
