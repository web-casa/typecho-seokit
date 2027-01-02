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
 * Full SEO metadata, redirect rule, and safe-config backup/restore service,
 * plus one-step undo snapshot before bulk edits or backup restores.
 */
final class BackupRestoreService
{
    public const BACKUP_FORMAT = 'seokit-full-backup-v1';
    public const MAX_BACKUP_BYTES = 2097152;

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public static function exportFullBackup(Db $db, array $config): array
    {
        $contentSlugMap = [];
        $cRows = $db->fetchAll(
            $db->select('cid', 'slug', 'type')->from('table.contents')->where('type IN ?', ['post', 'page'])
        );
        foreach ($cRows as $cr) {
            if (is_array($cr) && isset($cr['cid'])) {
                $contentSlugMap[(string) ($cr['type'] ?? 'post') . ':' . (string) (int) $cr['cid']] = (string) (
                    $cr['slug'] ?? ''
                );
            }
        }

        $termSlugMap = [];
        $tRows = $db->fetchAll(
            $db->select('mid', 'slug', 'type')->from('table.metas')->where('type IN ?', ['category', 'tag'])
        );
        foreach ($tRows as $tr) {
            if (is_array($tr) && isset($tr['mid'])) {
                $termSlugMap[(string) ($tr['type'] ?? 'category') . ':' . (string) (int) $tr['mid']] = (string) (
                    $tr['slug'] ?? ''
                );
            }
        }

        $contentMeta = [];
        $termMeta = [];
        $allMetas = $db->fetchAll(
            $db
                ->select()
                ->from('table.' . DatabaseMigrator::TABLE_META)
                ->order('id', Db::SORT_ASC)
        );
        foreach ($allMetas as $row) {
            if (!is_array($row) || !isset($row['object_type'], $row['object_id'])) {
                continue;
            }
            $type = (string) $row['object_type'];
            $oid = (int) $row['object_id'];
            if ($type === 'draft') {
                continue;
            }
            unset($row['id'], $row['incoming_links'], $row['outgoing_links']);
            if ($type === 'post' || $type === 'page') {
                $row['slug'] = $contentSlugMap[$type . ':' . (string) $oid] ?? '';
                $contentMeta[] = $row;
            } elseif ($type === 'category' || $type === 'tag') {
                $row['slug'] = $termSlugMap[$type . ':' . (string) $oid] ?? '';
                $termMeta[] = $row;
            }
        }

        $redirects = $db->fetchAll(
            $db
                ->select('source_path', 'match_type', 'target_url', 'status_code', 'enabled', 'note')
                ->from('table.' . DatabaseMigrator::TABLE_REDIRECTS)
                ->order('id', Db::SORT_ASC)
        );

        return [
            'format' => self::BACKUP_FORMAT,
            'plugin' => ConfigManager::PLUGIN_NAME,
            'version' => ConfigManager::VERSION,
            'exported_at' => gmdate('c'),
            'config' => ConfigManager::exportSafe($config),
            'content_meta' => $contentMeta,
            'term_meta' => $termMeta,
            'redirects' => $redirects
        ];
    }

    /**
     * Restore a full backup JSON (strips secrets, AI endpoint, and dangerous flags).
     * Automatically saves an undo snapshot first.
     *
     * @return array{ok: bool, message: string}
     */
    public static function importFullBackup(Db $db, string $rawJson, string $mode = 'merge'): array
    {
        if (strlen($rawJson) > self::MAX_BACKUP_BYTES) {
            return ['ok' => false, 'message' => '备份文件过大（上限 2 MB）。'];
        }
        $decoded = json_decode($rawJson, true);
        if (!is_array($decoded)) {
            return ['ok' => false, 'message' => '备份 JSON 无法解析。'];
        }
        if (($decoded['format'] ?? '') !== self::BACKUP_FORMAT) {
            return ['ok' => false, 'message' => '不是有效的 SEOKit 全量备份格式（seokit-full-backup-v1）。'];
        }
        if (
            array_key_exists('version', $decoded)
            && (!is_string($decoded['version']) || preg_match('/^1\.\d+(?:\.\d+)?$/', $decoded['version']) !== 1)
        ) {
            return ['ok' => false, 'message' => '不支持的备份版本号，请确认来自 SEOKit v1.x。'];
        }

        DatabaseMigrator::ensureSchemaCurrent($db);
        $snap = self::saveUndoSnapshot($db, '导入全量备份前自动快照');
        if (!$snap['ok']) {
            return ['ok' => false, 'message' => '导入已中止：无法生成撤销快照（' . $snap['message'] . '）。'];
        }

        $metaRestored = 0;
        $metaFailed = 0;
        $redirRestored = 0;
        $configNote = '';

        // 1. Optional safe config import via unified ConfigManager::persistAndSyncRoutes()
        if (isset($decoded['config']) && is_array($decoded['config'])) {
            $current = ConfigManager::load();
            $incoming = $decoded['config'];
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
            $valErr = ConfigManager::validate($merged);
            if ($valErr === null) {
                try {
                    $saved = ConfigManager::persistAndSyncRoutes($merged, true, false);
                    if ($saved['skipped'] !== []) {
                        $configNote = '（部分冲突路由已保持关闭）';
                    }
                } catch (Throwable $e) {
                    DiagnosticLogger::record('backup_config_sync', $e->getMessage());
                    $configNote = '（配置路由同步出现异常，请检查诊断日志）';
                }
            } else {
                $configNote = '（全局配置未导入：' . $valErr . '）';
            }
        }

        // Build slug -> ID maps for portable restore across instances.
        $contentByTypeSlug = [];
        $contentExistsById = [];
        $cRows = $db->fetchAll(
            $db->select('cid', 'slug', 'type', 'status')->from('table.contents')->where('type IN ?', ['post', 'page'])
        );
        foreach ($cRows as $cr) {
            if (!is_array($cr) || !isset($cr['cid'])) {
                continue;
            }
            $cid = (int) $cr['cid'];
            $t = (string) ($cr['type'] ?? 'post');
            $contentExistsById[$t . ':' . (string) $cid] = (string) ($cr['status'] ?? '');
            $sl = (string) ($cr['slug'] ?? '');
            if ($sl !== '') {
                $contentByTypeSlug[$t . ':' . $sl] = $cid;
            }
        }

        $termByTypeSlug = [];
        $termExistsById = [];
        $tRows = $db->fetchAll(
            $db->select('mid', 'slug', 'type')->from('table.metas')->where('type IN ?', ['category', 'tag'])
        );
        foreach ($tRows as $tr) {
            if (!is_array($tr) || !isset($tr['mid'])) {
                continue;
            }
            $mid = (int) $tr['mid'];
            $t = (string) ($tr['type'] ?? 'category');
            $termExistsById[$t . ':' . (string) $mid] = true;
            $sl = (string) ($tr['slug'] ?? '');
            if ($sl !== '') {
                $termByTypeSlug[$t . ':' . $sl] = $mid;
            }
        }

        // 2. Restore content_meta
        if (isset($decoded['content_meta']) && is_array($decoded['content_meta'])) {
            foreach ($decoded['content_meta'] as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $type = (string) ($item['object_type'] ?? 'post');
                if ($type !== 'post' && $type !== 'page') {
                    continue;
                }
                $targetCid = 0;
                $oid = isset($item['object_id']) ? (int) $item['object_id'] : 0;
                $slug = isset($item['slug']) ? TextHelper::trim((string) $item['slug']) : '';
                if ($slug !== '' && isset($contentByTypeSlug[$type . ':' . $slug])) {
                    $targetCid = $contentByTypeSlug[$type . ':' . $slug];
                } elseif ($oid > 0 && isset($contentExistsById[$type . ':' . (string) $oid])) {
                    $targetCid = $oid;
                }
                if ($targetCid <= 0) {
                    continue;
                }
                unset(
                    $item['object_type'],
                    $item['object_id'],
                    $item['slug'],
                    $item['id'],
                    $item['incoming_links'],
                    $item['outgoing_links']
                );
                try {
                    MetaRepository::upsert($db, $type, $targetCid, $item);
                    if (($contentExistsById[$type . ':' . (string) $targetCid] ?? '') === 'publish') {
                        $savedMeta = MetaRepository::find($db, $type, $targetCid);
                        if ($savedMeta !== null) {
                            MetaRepository::syncSharedFieldsToLive($db, $targetCid, $savedMeta);
                        }
                    }
                    $metaRestored++;
                } catch (Throwable $e) {
                    $metaFailed++;
                    DiagnosticLogger::record('backup_meta_restore', $e->getMessage(), $targetCid);
                }
            }
        }

        // 3. Restore term_meta
        if (isset($decoded['term_meta']) && is_array($decoded['term_meta'])) {
            foreach ($decoded['term_meta'] as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $type = (string) ($item['object_type'] ?? 'category');
                if ($type !== 'category' && $type !== 'tag') {
                    continue;
                }
                $targetMid = 0;
                $oid = isset($item['object_id']) ? (int) $item['object_id'] : 0;
                $slug = isset($item['slug']) ? TextHelper::trim((string) $item['slug']) : '';
                if ($slug !== '' && isset($termByTypeSlug[$type . ':' . $slug])) {
                    $targetMid = $termByTypeSlug[$type . ':' . $slug];
                } elseif ($oid > 0 && isset($termExistsById[$type . ':' . (string) $oid])) {
                    $targetMid = $oid;
                }
                if ($targetMid <= 0) {
                    continue;
                }
                unset(
                    $item['object_type'],
                    $item['object_id'],
                    $item['slug'],
                    $item['id'],
                    $item['incoming_links'],
                    $item['outgoing_links']
                );
                try {
                    MetaRepository::upsert($db, $type, $targetMid, $item);
                    $metaRestored++;
                } catch (Throwable $e) {
                    $metaFailed++;
                    DiagnosticLogger::record('backup_term_restore', $e->getMessage(), $targetMid);
                }
            }
        }

        // 4. Restore redirects (never allows external redirects via backup import;
        //    pre-validate replace-mode batches in memory BEFORE deleting existing rules).
        if (isset($decoded['redirects']) && is_array($decoded['redirects'])) {
            $useFastBatch = false;
            if ($mode === 'replace') {
                $batchCandidates = [];
                foreach ($decoded['redirects'] as $r) {
                    if (!is_array($r)) {
                        continue;
                    }
                    $code = (int) ($r['status_code'] ?? 301);
                    if (!in_array($code, RedirectManager::VALID_STATUS_CODES, true)) {
                        continue;
                    }
                    $isGone = $code === 410 || $code === 451;
                    $sanTarget = $isGone ? '' : TextHelper::sanitizeUrl((string) ($r['target_url'] ?? ''), true);
                    if (!$isGone && ($sanTarget === '' || $sanTarget[0] !== '/')) {
                        continue;
                    }
                    $batchCandidates[] = [
                        'source_path' => (string) ($r['source_path'] ?? ''),
                        'match_type' => (string) ($r['match_type'] ?? 'exact'),
                        'target_url' => $sanTarget,
                        'status_code' => $code,
                        'enabled' => (int) ($r['enabled'] ?? 1)
                    ];
                }
                $useFastBatch = !RedirectManager::wouldRuleSetCycle($batchCandidates);
                $db->query($db->delete('table.' . DatabaseMigrator::TABLE_REDIRECTS), Db::WRITE);
            }
            foreach ($decoded['redirects'] as $r) {
                if (!is_array($r)) {
                    continue;
                }
                $res = RedirectManager::saveRule(
                    $db,
                    (string) ($r['source_path'] ?? ''),
                    (string) ($r['match_type'] ?? 'exact'),
                    (string) ($r['target_url'] ?? ''),
                    (int) ($r['status_code'] ?? 301),
                    (string) ($r['note'] ?? ''),
                    false,
                    (int) ($r['enabled'] ?? 1),
                    $useFastBatch
                );
                if ($res['ok']) {
                    $redirRestored++;
                }
            }
        }

        PublicCache::bumpVersion();
        EcosystemBridge::purgeSpeedKitAll();
        EcosystemBridge::invalidateSitemapExpert(true);
        try {
            UrlIndexService::rebuildChunk($db, Options::alloc(), 0, 500);
        } catch (Throwable $e) {
            DiagnosticLogger::record('backup_url_index', $e->getMessage());
        }

        $failNote = $metaFailed > 0 ? sprintf('（%d 条元数据写入失败，详见诊断日志）', $metaFailed) : '';

        return [
            'ok' => true,
            'message' => sprintf(
                '全量备份恢复完成：还原元数据 %d 条，重定向规则 %d 条%s%s。恢复前已自动生成可撤销快照。',
                $metaRestored,
                $redirRestored,
                $configNote,
                $failNote
            )
        ];
    }

    /**
     * Export all post/page/term SEO metadata as formula-safe UTF-8 CSV.
     */
    public static function exportMetaCsv(Db $db): string
    {
        $rows = $db->fetchAll(
            $db
                ->select(
                    'object_type',
                    'object_id',
                    'focus_kw',
                    'seo_title',
                    'seo_desc',
                    'canonical_url',
                    'robots_noindex',
                    'sitemap_exclude',
                    'is_cornerstone',
                    'seo_score',
                    'readability_score',
                    'incoming_links',
                    'outgoing_links'
                )
                ->from('table.' . DatabaseMigrator::TABLE_META)
                ->where('object_type IN ?', ['post', 'page', 'category', 'tag'])
                ->order('object_type', Db::SORT_ASC)
                ->order('object_id', Db::SORT_ASC)
        );
        $lines = [
            'object_type,object_id,focus_kw,seo_title,seo_desc,canonical_url,robots_noindex,sitemap_exclude,is_cornerstone,seo_score,readability_score,incoming_links,outgoing_links'
        ];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $cells = [
                TextHelper::escCsv((string) ($row['object_type'] ?? '')),
                (string) (int) ($row['object_id'] ?? 0),
                TextHelper::escCsv((string) ($row['focus_kw'] ?? '')),
                TextHelper::escCsv((string) ($row['seo_title'] ?? '')),
                TextHelper::escCsv((string) ($row['seo_desc'] ?? '')),
                TextHelper::escCsv((string) ($row['canonical_url'] ?? '')),
                (string) (int) ($row['robots_noindex'] ?? 0),
                (string) (int) ($row['sitemap_exclude'] ?? 0),
                (string) (int) ($row['is_cornerstone'] ?? 0),
                (string) (int) ($row['seo_score'] ?? -1),
                (string) (int) ($row['readability_score'] ?? -1),
                (string) (int) ($row['incoming_links'] ?? 0),
                (string) (int) ($row['outgoing_links'] ?? 0)
            ];
            $escaped = array_map(static function (string $c): string {
                return '"' . str_replace('"', '""', $c) . '"';
            }, $cells);
            $lines[] = implode(',', $escaped);
        }

        return "\xEF\xBB\xBF" . implode("\n", $lines) . "\n";
    }

    /**
     * Save a lightweight undo snapshot (mode 0600 outside webroot) before bulk edit or full restore.
     *
     * @param array<int, array{object_type: string, object_id: int}>|null $scopedTargets
     * @return array{ok: bool, message: string}
     */
    public static function saveUndoSnapshot(Db $db, string $reason, ?array $scopedTargets = null): array
    {
        try {
            $metaRows = [];
            if ($scopedTargets !== null && $scopedTargets !== []) {
                foreach ($scopedTargets as $target) {
                    $t = $target['object_type'];
                    $id = $target['object_id'];
                    $found = MetaRepository::find($db, $t, $id);
                    $metaRows[] = [
                        'object_type' => $t,
                        'object_id' => $id,
                        'existed' => $found !== null ? 1 : 0,
                        'meta' => $found ?? MetaRepository::seedFromLegacyFields($db, $t, $id)
                    ];
                }
            } else {
                $all = $db->fetchAll($db
                    ->select()
                    ->from('table.' . DatabaseMigrator::TABLE_META)
                    ->where('object_type IN ?', ['post', 'page', 'category', 'tag']));
                foreach ($all as $row) {
                    if (!is_array($row) || !isset($row['object_type'], $row['object_id'])) {
                        continue;
                    }
                    $metaRows[] = [
                        'object_type' => (string) $row['object_type'],
                        'object_id' => (int) $row['object_id'],
                        'existed' => 1,
                        'meta' => $row
                    ];
                }
            }

            $redirects = $scopedTargets === null
                ? $db->fetchAll($db->select(
                    'source_path',
                    'match_type',
                    'target_url',
                    'status_code',
                    'enabled',
                    'note'
                )->from('table.' . DatabaseMigrator::TABLE_REDIRECTS))
                : null;

            $slot = $scopedTargets === null ? 'global' : 'scoped';
            $otherSlot = $slot === 'global' ? 'scoped' : 'global';
            $otherPath = self::snapshotFilePath($otherSlot);
            $otherTsMs = is_file($otherPath) && !is_link($otherPath) ? self::readSnapshotTimestampMs($otherPath) : 0;
            $nowMs = max((int) round(microtime(true) * 1000), $otherTsMs + 1);
            $snapshot = [
                'ts' => time(),
                'ts_ms' => $nowMs,
                'reason' => TextHelper::substr(TextHelper::collapseWhitespace($reason), 0, 100),
                'scoped' => $scopedTargets !== null ? 1 : 0,
                'meta_rows' => $metaRows,
                'redirects' => is_array($redirects) ? $redirects : null
            ];
            $json = json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (!is_string($json)) {
                return ['ok' => false, 'message' => '快照 JSON 编码失败。'];
            }
            if (strlen($json) > 8388608) {
                return ['ok' => false, 'message' => '当前站点元数据超出本地快照上限（8 MB）。'];
            }
            $path = self::snapshotFilePath($slot);
            if (is_link($path)) {
                return ['ok' => false, 'message' => '快照路径异常（检测到符号链接）。'];
            }
            try {
                $suffix = bin2hex(random_bytes(8));
            } catch (Throwable $e) {
                $suffix = (string) getmypid() . '-' . (string) mt_rand();
            }
            $tmp = $path . '.tmp.' . $suffix;
            $fp = @fopen($tmp, 'xb');
            if ($fp === false) {
                return ['ok' => false, 'message' => '无法创建临时快照文件。'];
            }
            @chmod($tmp, 0600);
            $ok = fwrite($fp, $json) !== false;
            fclose($fp);
            if (!$ok || !@rename($tmp, $path)) {
                @unlink($tmp);

                return ['ok' => false, 'message' => '快照写入失败。'];
            }

            return ['ok' => true, 'message' => 'ok'];
        } catch (Throwable $e) {
            DiagnosticLogger::record('undo_snapshot_save', $e->getMessage());

            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * @return array{ts: int, reason: string, count: int, hasRedirects: bool}|null
     */
    public static function getUndoSnapshotInfo(): ?array
    {
        $path = self::snapshotFilePath();
        if (!is_file($path)) {
            return null;
        }
        $raw = @file_get_contents($path);
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !isset($decoded['ts'], $decoded['meta_rows']) || !is_array($decoded['meta_rows'])) {
            return null;
        }

        return [
            'ts' => (int) $decoded['ts'],
            'reason' => isset($decoded['reason']) ? (string) $decoded['reason'] : '',
            'count' => count($decoded['meta_rows']),
            'hasRedirects' => isset($decoded['redirects']) && is_array($decoded['redirects'])
        ];
    }

    /**
     * @return array{ok: bool, message: string}
     */
    public static function rollbackUndoSnapshot(Db $db): array
    {
        $path = self::snapshotFilePath();
        if (!is_file($path) || is_link($path)) {
            return ['ok' => false, 'message' => '当前没有可撤销的操作快照。'];
        }
        $raw = @file_get_contents($path);
        if (!is_string($raw) || $raw === '') {
            return ['ok' => false, 'message' => '快照文件不可读。'];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !isset($decoded['meta_rows']) || !is_array($decoded['meta_rows'])) {
            return ['ok' => false, 'message' => '快照数据格式无效。'];
        }

        $restored = 0;
        $deleted = 0;
        foreach ($decoded['meta_rows'] as $entry) {
            if (!is_array($entry) || !isset($entry['object_type'], $entry['object_id'])) {
                continue;
            }
            $type = (string) $entry['object_type'];
            $oid = (int) $entry['object_id'];
            $existed = (int) ($entry['existed'] ?? 1) === 1;
            $meta = isset($entry['meta']) && is_array($entry['meta']) ? $entry['meta'] : null;

            if (!$existed) {
                MetaRepository::delete($db, $type, $oid);
                if ($type === 'post' || $type === 'page') {
                    $seed = $meta ?? MetaRepository::emptyMeta($type, $oid);
                    MetaRepository::syncSharedFieldsToLive($db, $oid, $seed);
                }
                $deleted++;
            } elseif ($meta !== null) {
                unset($meta['id']);
                MetaRepository::upsert($db, $type, $oid, $meta);
                if ($type === 'post' || $type === 'page') {
                    MetaRepository::syncSharedFieldsToLive($db, $oid, $meta);
                }
                $restored++;
            }
        }

        $redirFailed = 0;
        if (isset($decoded['redirects']) && is_array($decoded['redirects'])) {
            $db->query($db->delete('table.' . DatabaseMigrator::TABLE_REDIRECTS), Db::WRITE);
            foreach ($decoded['redirects'] as $r) {
                if (!is_array($r)) {
                    continue;
                }
                // Preserve exact pre-mutation redirect rules (including previously approved external targets).
                $res = RedirectManager::saveRule(
                    $db,
                    (string) ($r['source_path'] ?? ''),
                    (string) ($r['match_type'] ?? 'exact'),
                    (string) ($r['target_url'] ?? ''),
                    (int) ($r['status_code'] ?? 301),
                    (string) ($r['note'] ?? ''),
                    true,
                    (int) ($r['enabled'] ?? 1),
                    true
                );
                if (!$res['ok']) {
                    $redirFailed++;
                }
            }
        }

        @unlink($path);
        PublicCache::bumpVersion();
        EcosystemBridge::purgeSpeedKitAll();
        EcosystemBridge::invalidateSitemapExpert(true);
        $redirNote = $redirFailed > 0 ? sprintf('（%d 条重定向规则未能恢复）', $redirFailed) : '';

        return [
            'ok' => true,
            'message' => sprintf(
                '已成功撤销上次操作：恢复 %d 条元数据，移除新增 %d 条%s。',
                $restored,
                $deleted,
                $redirNote
            )
        ];
    }

    public static function clearUndoSnapshot(): void
    {
        foreach (['scoped', 'global'] as $slot) {
            $path = self::snapshotFilePath($slot);
            if (is_file($path) && !is_link($path)) {
                @unlink($path);
            }
        }
    }

    private static function snapshotFilePath(string $slot = 'active'): string
    {
        $root = defined('__TYPECHO_ROOT_DIR__') ? (string) constant('__TYPECHO_ROOT_DIR__') : '';
        $hash = hash('sha256', $root . '|seokit-undo-v1');
        $base = rtrim(sys_get_temp_dir(), '/\\') . '/seokit-undo-' . substr($hash, 0, 16);
        // Preserve legacy <base>.json path for global snapshots so upgrades never lose an existing global backup snapshot.
        $globalPath = $base . '.json';
        $scopedPath = $base . '-scoped.json';

        if ($slot === 'global') {
            return $globalPath;
        }
        if ($slot === 'scoped') {
            return $scopedPath;
        }

        $hasScoped = is_file($scopedPath) && !is_link($scopedPath);
        $hasGlobal = is_file($globalPath) && !is_link($globalPath);
        if ($hasScoped && $hasGlobal) {
            $scopedTs = self::readSnapshotTimestampMs($scopedPath);
            $globalTs = self::readSnapshotTimestampMs($globalPath);

            return $globalTs > $scopedTs ? $globalPath : $scopedPath;
        }
        if ($hasScoped) {
            return $scopedPath;
        }

        return $globalPath;
    }

    private static function readSnapshotTimestampMs(string $path): int
    {
        // Only read the leading 256 bytes where ts / ts_ms live so large 8MB snapshots are never re-parsed.
        $fp = @fopen($path, 'rb');
        if ($fp !== false) {
            $head = fread($fp, 256);
            @fclose($fp);
            if (is_string($head)) {
                if (preg_match('/"ts_ms"\s*:\s*(\d+)/', $head, $m) === 1) {
                    return (int) $m[1];
                }
                if (preg_match('/"ts"\s*:\s*(\d+)/', $head, $m) === 1) {
                    return (int) $m[1] * 1000;
                }
            }
        }

        $mtime = @filemtime($path);

        return $mtime !== false ? $mtime * 1000 : 0;
    }
}
