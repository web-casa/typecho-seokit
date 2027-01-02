<?php

declare(strict_types=1);

namespace TypechoPlugin\SEOKit;

use Typecho\Db;
use Typecho\Widget;
use TypechoPlugin\SEOKit\Service\AdminMaintenanceService;
use TypechoPlugin\SEOKit\Service\BackupRestoreService;
use TypechoPlugin\SEOKit\Service\ConfigManager;
use TypechoPlugin\SEOKit\Service\ContentAnalyzer;
use TypechoPlugin\SEOKit\Service\DatabaseMigrator;
use TypechoPlugin\SEOKit\Service\EcosystemBridge;
use TypechoPlugin\SEOKit\Service\InternalLinkRecommender;
use TypechoPlugin\SEOKit\Service\MetaRepository;
use TypechoPlugin\SEOKit\Service\PublicCache;
use TypechoPlugin\SEOKit\Service\RedirectManager;
use TypechoPlugin\SEOKit\Service\SafeHttpClient;
use TypechoPlugin\SEOKit\Service\SeoBeerClient;
use TypechoPlugin\SEOKit\Service\TextHelper;
use TypechoPlugin\SEOKit\Service\TrustedUrlResolver;
use Widget\ActionInterface;
use Widget\Notice;
use Widget\Options;
use Widget\Security;
use Widget\User;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * Strictly protected admin POST-only action handler (/action/seokit-admin?do=...).
 * Enforces login, role-per-operation RBAC, HTTP POST (405), and constant-time CSRF check (403).
 */
final class AdminAction extends Widget implements ActionInterface
{
    public function action(): void
    {
        $user = User::alloc();
        if ($user->hasLogin() !== true || $user->pass('contributor', true) !== true) {
            $this->emitJson(403, ['ok' => false, 'error' => '无权访问此接口。']);

            return;
        }

        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if ($method !== 'POST') {
            $this->emitMethodNotAllowed();

            return;
        }

        $security = Security::alloc();
        $referer = (string) $this->request->getReferer();
        $expectedToken = $security->getToken($referer);
        $rawToken = $this->request->get('_');
        $providedToken = is_string($rawToken) ? $rawToken : '';

        if ($providedToken === '' || $expectedToken === '' || !hash_equals($expectedToken, $providedToken)) {
            $this->emitJson(403, ['ok' => false, 'error' => 'CSRF 安全令牌校验失败，请刷新页面后重试。']);

            return;
        }

        DatabaseMigrator::ensureSchemaCurrent(Db::get());

        $rawDo = $this->request->get('do');
        $do = is_string($rawDo) ? $rawDo : '';

        switch ($do) {
            case 'check_cannibalization':
                $this->handleCheckCannibalization();
                break;
            case 'recommend_links':
                $this->handleRecommendLinks($user);
                break;
            case 'ai_draft':
                $this->handleAiDraft($user);
                break;
            case 'bulk_save_post_meta':
                $this->requireRole($user, 'editor');
                $this->handleBulkSavePostMeta($user);
                break;
            case 'save_term_meta':
                $this->requireRole($user, 'editor');
                $this->handleSaveTermMeta();
                break;
            case 'save_redirect':
                $this->requireRole($user, 'editor');
                $this->handleSaveRedirect($user);
                break;
            case 'delete_redirect':
                $this->requireRole($user, 'editor');
                $this->handleDeleteRedirect();
                break;
            case 'toggle_redirect':
                $this->requireRole($user, 'editor');
                $this->handleToggleRedirect();
                break;
            case 'export_redirects_csv':
                $this->requireRole($user, 'editor');
                $this->handleExportRedirectsCsv();
                break;
            case 'export_meta_csv':
                $this->requireRole($user, 'editor');
                $this->handleExportMetaCsv();
                break;
            case 'clear_404':
                $this->requireRole($user, 'administrator');
                $this->handleClear404();
                break;
            case 'rebuild_index':
                $this->requireRole($user, 'administrator');
                $this->handleRebuildIndex();
                break;
            case 'rebuild_index_chunk':
                $this->requireRole($user, 'administrator');
                $this->handleRebuildIndexChunk();
                break;
            case 'export_json':
                $this->requireRole($user, 'administrator');
                $this->handleExportJson();
                break;
            case 'import_json':
                $this->requireRole($user, 'administrator');
                $this->handleImportJson();
                break;
            case 'export_full_backup':
                $this->requireRole($user, 'administrator');
                $this->handleExportFullBackup();
                break;
            case 'import_full_backup':
                $this->requireRole($user, 'administrator');
                $this->handleImportFullBackup();
                break;
            case 'rollback_snapshot':
                $this->requireRole($user, 'administrator');
                $this->handleRollbackSnapshot();
                break;
            case 'clear_cache':
                $this->requireRole($user, 'administrator');
                $this->handleClearCache();
                break;
            case 'clear_diag_logs':
                $this->requireRole($user, 'administrator');
                $this->handleClearDiagLogs();
                break;
            case 'refresh_health_audit':
                $this->requireRole($user, 'administrator');
                $this->handleRefreshHealthAudit();
                break;
            case 'check_seobeer_intel':
                $this->requireRole($user, 'administrator');
                $this->handleCheckSeoBeerIntel();
                break;
            default:
                $this->emitJson(400, ['ok' => false, 'error' => '未知操作类型。']);
                break;
        }
    }

    private function handleRecommendLinks(User $user): void
    {
        $rawCid = $this->request->get('cid');
        $cid = is_numeric($rawCid) ? (int) $rawCid : 0;
        if ($cid > 0 && !$this->canEditContent($user, $cid)) {
            $this->emitJson(403, ['ok' => false, 'error' => '无权访问该文章的内链信息。']);

            return;
        }

        $db = Db::get();
        $options = Options::alloc();
        $rawTitle = $this->request->get('title');
        $rawText = $this->request->get('text');
        $rawFocusKw = $this->request->get('focus_kw');
        $title = is_string($rawTitle) ? $rawTitle : '';
        $text = is_string($rawText) ? $rawText : '';
        $focusKw = is_string($rawFocusKw) ? $rawFocusKw : '';

        $recommendations = InternalLinkRecommender::recommend(
            $db,
            $options,
            [
                'cid' => $cid,
                'title' => $title,
                'text' => $text,
                'focus_kw' => $focusKw
            ],
            6
        );
        $edges = $cid > 0
            ? InternalLinkRecommender::inspectLinksForPost($db, $options, $cid)
            : ['incoming' => [], 'outgoing' => []];

        $this->emitJson(200, [
            'ok' => true,
            'recommendations' => $recommendations,
            'incoming' => $edges['incoming'],
            'outgoing' => $edges['outgoing']
        ]);
    }

    private function handleCheckCannibalization(): void
    {
        $rawKw = $this->request->get('focus_kw');
        $rawCid = $this->request->get('cid');
        $kw = is_string($rawKw) ? $rawKw : '';
        $cid = is_numeric($rawCid) ? (int) $rawCid : 0;

        $conflicts = MetaRepository::findFocusKeywordConflicts(Db::get(), $kw, $cid);
        $this->emitJson(200, ['ok' => true, 'conflicts' => $conflicts]);
    }

    private function handleAiDraft(User $user): void
    {
        $config = ConfigManager::load();
        if (
            (int) $config['enableAiAssistant'] !== 1
            || (string) $config['aiApiEndpoint'] === ''
            || (string) $config['aiApiKey'] === ''
        ) {
            $this->emitJson(400, ['ok' => false, 'error' => '管理员尚未启用或完整配置 AI 标题/摘要助手。']);

            return;
        }
        $keyOrigin = (string) ($config['aiApiKeyOrigin'] ?? '');
        if ($keyOrigin !== '' && ConfigManager::extractOrigin((string) $config['aiApiEndpoint']) !== $keyOrigin) {
            $this->emitJson(400, [
                'ok' => false,
                'error' => 'AI 接口域名与已保存密钥的绑定域名不一致，请重新填写密钥。'
            ]);

            return;
        }

        $rawCid = $this->request->get('cid');
        $cid = is_numeric($rawCid) ? (int) $rawCid : 0;
        if ($cid > 0 && !$this->canEditContent($user, $cid)) {
            $this->emitJson(403, ['ok' => false, 'error' => '无权读取该文章内容。']);

            return;
        }

        // Per-user atomic 5s rate-limit cooldown file stored outside webroot (mode 0600, symlink-safe).
        $root = defined('__TYPECHO_ROOT_DIR__') ? (string) constant('__TYPECHO_ROOT_DIR__') : '';
        $cooldownFile =
            rtrim(sys_get_temp_dir(), '/\\')
            . '/seokit-ai-cd-'
            . substr(hash('sha256', $root . '|' . (string) $user->uid), 0, 24);
        $now = time();
        if (!is_link($cooldownFile)) {
            $fp = @fopen($cooldownFile, 'c+');
            if ($fp !== false) {
                @chmod($cooldownFile, 0600);
                if (@flock($fp, LOCK_EX)) {
                    $raw = stream_get_contents($fp);
                    $last = is_string($raw) ? (int) TextHelper::trim($raw) : 0;
                    if ($last > 0 && ($now - $last) < 5) {
                        @flock($fp, LOCK_UN);
                        @fclose($fp);
                        $this->emit429(5 - ($now - $last), '请求过于频繁，请稍后再试。');

                        return;
                    }
                    ftruncate($fp, 0);
                    rewind($fp);
                    fwrite($fp, (string) $now);
                    fflush($fp);
                    @flock($fp, LOCK_UN);
                }
                @fclose($fp);
            }
        }

        $title = TextHelper::substr(
            TextHelper::collapseWhitespace((string) ($this->request->get('title') ?? '')),
            0,
            200
        );
        $text = TextHelper::substr(
            TextHelper::markdownToPlainText((string) ($this->request->get('text') ?? '')),
            0,
            1500
        );
        $kw = TextHelper::substr(
            TextHelper::collapseWhitespace((string) ($this->request->get('focus_kw') ?? '')),
            0,
            60
        );

        $prompt =
            "请基于以下文章内容，输出严格 JSON：{\"seo_title\":\"...\",\"seo_desc\":\"...\"}。\n"
            . "要求：使用中文；seo_title 控制在 28 字内；seo_desc 控制在 80-110 字内；自然融入焦点词（如有）。\n"
            . "焦点词：{$kw}\n标题：{$title}\n正文节选：{$text}";

        $payload = json_encode([
            'model' => (string) $config['aiModel'],
            'messages' => [
                ['role' => 'system', 'content' => '你是专业中文 SEO 编辑助手，只输出 JSON 对象。'],
                ['role' => 'user', 'content' => $prompt]
            ],
            'temperature' => 0.4
        ]);
        if (!is_string($payload)) {
            $this->emitJson(500, ['ok' => false, 'error' => '构建请求体失败。']);

            return;
        }

        $res = SafeHttpClient::post(
            (string) $config['aiApiEndpoint'],
            $payload,
            [
                'Content-Type: application/json',
                'Authorization: Bearer ' . (string) $config['aiApiKey']
            ],
            15,
            true,
            65536
        );
        if (!$res['ok']) {
            $this->emitJson(502, ['ok' => false, 'error' => $res['error']]);

            return;
        }

        $decoded = json_decode($res['body'], true);
        $content = '';
        if (
            is_array($decoded)
            && isset($decoded['choices'][0]['message']['content'])
            && is_string($decoded['choices'][0]['message']['content'])
        ) {
            $content = $decoded['choices'][0]['message']['content'];
        }
        if (preg_match('/\{[\s\S]*\}/', $content, $m) === 1) {
            $content = $m[0];
        }
        $parsed = json_decode($content, true);
        if (!is_array($parsed)) {
            $this->emitJson(502, ['ok' => false, 'error' => 'AI 返回内容不是有效的 JSON 草案。']);

            return;
        }

        $this->emitJson(200, [
            'ok' => true,
            'seo_title' => TextHelper::substr(
                TextHelper::collapseWhitespace((string) ($parsed['seo_title'] ?? '')),
                0,
                120
            ),
            'seo_desc' => TextHelper::substr(
                TextHelper::collapseWhitespace((string) ($parsed['seo_desc'] ?? '')),
                0,
                260
            )
        ]);
    }

    private function handleBulkSavePostMeta(User $user): void
    {
        $items = $_POST['items'] ?? null;
        if (!is_array($items)) {
            $this->redirectPanel('bulk', '未提交可保存的条目。', 'notice');

            return;
        }

        $db = Db::get();
        $options = Options::alloc();
        $resolver = new TrustedUrlResolver($db, $options);
        $siteUrl = $resolver->siteUrl() ?? '';

        $allowedRows = [];
        $denied = 0;

        foreach ($items as $cidKey => $item) {
            $cid = (int) $cidKey;
            if ($cid <= 0 || !is_array($item)) {
                continue;
            }
            if (!$this->canEditContent($user, $cid)) {
                $denied++;
                continue;
            }
            $row = $db->fetchRow(
                $db
                    ->select('cid', 'title', 'slug', 'text', 'type', 'status', 'password', 'created')
                    ->from('table.contents')
                    ->where('cid = ?', $cid)
                    ->limit(1)
            );
            if (!is_array($row)) {
                continue;
            }
            $type = (string) ($row['type'] ?? '');
            if ($type !== 'post' && $type !== 'page') {
                continue;
            }
            $allowedRows[] = ['cid' => $cid, 'type' => $type, 'row' => $row, 'item' => $item];
        }

        $pendingWrites = [];
        $snapshotTargets = [];
        $unchanged = 0;
        foreach ($allowedRows as $entry) {
            $cid = $entry['cid'];
            $type = $entry['type'];
            $row = $entry['row'];
            $item = $entry['item'];

            $before = MetaRepository::find($db, $type, $cid) ?? MetaRepository::seedFromLegacyFields($db, $type, $cid);
            $patch = [];
            foreach (['focus_kw', 'seo_title', 'seo_desc'] as $strField) {
                if (array_key_exists($strField, $item)) {
                    $newVal = (string) $item[$strField];
                    $normNew = $strField === 'focus_kw'
                        ? TextHelper::substr(
                            TextHelper::strtolower(TextHelper::collapseWhitespace(TextHelper::cleanUtf8($newVal))),
                            0,
                            191
                        )
                        : TextHelper::substr(
                            TextHelper::collapseWhitespace(TextHelper::cleanUtf8($newVal)),
                            0,
                            $strField === 'seo_title' ? 255 : 500
                        );
                    if ($normNew !== (string) $before[$strField]) {
                        $patch[$strField] = $newVal;
                    }
                }
            }
            if (array_key_exists('robots_noindex', $item)) {
                $rawNoindex = is_numeric($item['robots_noindex']) ? (int) $item['robots_noindex'] : 0;
                $normNoindex = in_array($rawNoindex, [0, 1, 2], true) ? $rawNoindex : 0;
                if ($normNoindex !== (int) $before['robots_noindex']) {
                    $patch['robots_noindex'] = $normNoindex;
                }
            }

            if ($patch === []) {
                $unchanged++;
                continue;
            }

            $pendingWrites[] = [
                'cid' => $cid,
                'type' => $type,
                'row' => $row,
                'before' => $before,
                'patch' => $patch
            ];
            $snapshotTargets[] = ['object_type' => $type, 'object_id' => $cid];
        }

        if ($snapshotTargets !== []) {
            $snap = BackupRestoreService::saveUndoSnapshot($db, '批量编辑 SEO 元数据', $snapshotTargets);
            if (!$snap['ok']) {
                $this->redirectPanel('bulk', '无法生成撤销快照，已中止批量保存：' . $snap['message'], 'error');

                return;
            }
        }

        $saved = 0;
        $updatedCids = [];
        $config = ConfigManager::load($options);
        foreach ($pendingWrites as $pending) {
            $cid = $pending['cid'];
            $type = $pending['type'];
            $row = $pending['row'];
            $before = $pending['before'];
            $patch = $pending['patch'];

            $mergedMeta = array_merge($before, $patch);
            $focusKw = (string) ($mergedMeta['focus_kw'] ?? '');
            $conflicts = $focusKw !== '' ? count(MetaRepository::findFocusKeywordConflicts($db, $focusKw, $cid)) : 0;
            $tplKey = $type === 'page' ? 'pageTitleTemplate' : 'postTitleTemplate';
            $analysis = ContentAnalyzer::analyze([
                'title' => (string) ($row['title'] ?? ''),
                'seo_title' => (string) ($mergedMeta['seo_title'] ?? ''),
                'seo_desc' => (string) ($mergedMeta['seo_desc'] ?? ''),
                'slug' => (string) ($row['slug'] ?? ''),
                'text' => (string) ($row['text'] ?? ''),
                'focus_kw' => $focusKw,
                'is_cornerstone' => (int) ($mergedMeta['is_cornerstone'] ?? 0),
                'geo_summary' => (string) ($mergedMeta['geo_summary'] ?? ''),
                'geo_takeaways' => (string) ($mergedMeta['geo_takeaways'] ?? ''),
                'site_url' => $siteUrl,
                'kw_conflicts' => $conflicts,
                'default_title_template' => (string) ($config[$tplKey] ?? ''),
                'site_name' => (string) $options->title,
                'site_desc' => (string) $options->description,
                'sep' => (string) ($config['titleSeparator'] ?? '-')
            ]);
            $patch['seo_score'] = $analysis['seoScore'];
            $patch['readability_score'] = $analysis['readabilityScore'];

            MetaRepository::upsert($db, $type, $cid, $patch);
            if ((string) ($row['status'] ?? '') === 'publish') {
                $meta = MetaRepository::find($db, $type, $cid);
                if ($meta !== null) {
                    MetaRepository::syncSharedFieldsToLive($db, $cid, $meta);
                }
            }
            $updatedCids[] = $cid;
            $saved++;
        }

        if ($saved > 0) {
            PublicCache::bumpVersion();
            EcosystemBridge::purgeSpeedKitContents($updatedCids, $options);
            EcosystemBridge::invalidateSitemapExpert(true, $options);
            EcosystemBridge::notifySitemapExpertUpdatedCids($updatedCids, $options);
        }

        $parts = [sprintf('已更新 %d 条 SEO 元数据', $saved)];
        if ($unchanged > 0) {
            $parts[] = sprintf('未变更跳过 %d 条', $unchanged);
        }
        if ($denied > 0) {
            $parts[] = sprintf('无权跳过 %d 条', $denied);
        }
        $suffix = $saved > 0 ? '（可在「工具与备份」一键撤销）。' : '。';
        $msg = implode('，', $parts) . $suffix;
        $this->redirectPanel('bulk', $msg, $denied > 0 && $saved === 0 ? 'error' : 'success');
    }

    private function handleSaveTermMeta(): void
    {
        $mid = is_numeric($this->request->get('mid')) ? (int) $this->request->get('mid') : 0;
        $type = (string) ($this->request->get('term_type') ?? '');
        if ($mid <= 0 || $type !== 'category' && $type !== 'tag') {
            $this->redirectPanel('terms', '分类/标签参数无效。', 'error');

            return;
        }

        $db = Db::get();
        $exists = $db->fetchRow(
            $db->select('mid')->from('table.metas')->where('mid = ? AND type = ?', $mid, $type)->limit(1)
        );
        if (!is_array($exists) || $exists === []) {
            $this->redirectPanel('terms', '未找到对应的分类或标签。', 'error');

            return;
        }

        $update = [
            'seo_title' => (string) ($this->request->get('seo_title') ?? ''),
            'seo_desc' => (string) ($this->request->get('seo_desc') ?? ''),
            'canonical_url' => (string) ($this->request->get('canonical_url') ?? ''),
            'robots_noindex' => (int) ($this->request->get('robots_noindex') ?? 0)
        ];
        // Only overwrite optional fields when actually submitted so existing values are preserved.
        if (array_key_exists('og_image', $_POST)) {
            $update['og_image'] = (string) ($_POST['og_image'] ?? '');
        }
        if (array_key_exists('sitemap_exclude', $_POST)) {
            $update['sitemap_exclude'] = (int) ($_POST['sitemap_exclude'] ?? 0);
        }
        MetaRepository::upsert($db, $type, $mid, $update);
        PublicCache::bumpVersion();
        EcosystemBridge::purgeSpeedKitTerm($type, $mid);
        EcosystemBridge::invalidateSitemapExpert(true);

        $this->redirectPanel('terms', '已更新分类/标签 SEO 设置。', 'success');
    }

    private function handleSaveRedirect(User $user): void
    {
        $config = ConfigManager::load();
        $allowExternal = (int) $config['allowExternalRedirects'] === 1 && $user->pass('administrator', true);

        $rawSource = (string) ($this->request->get('source_path') ?? '');
        $matchType = (string) ($this->request->get('match_type') ?? 'exact');
        $rawTarget = (string) ($this->request->get('target_url') ?? '');
        $statusCode = is_numeric($this->request->get('status_code')) ? (int) $this->request->get('status_code') : 301;
        $note = (string) ($this->request->get('note') ?? '');

        $res = RedirectManager::saveRule(
            Db::get(),
            $rawSource,
            $matchType,
            $rawTarget,
            $statusCode,
            $note,
            $allowExternal,
            1
        );
        if ($res['ok']) {
            EcosystemBridge::purgeSpeedKitAll();
            $warning = (string) ($res['warning'] ?? '');
            if ($warning !== '') {
                $this->redirectPanel('redirects', '重定向规则已保存。' . $warning, 'notice');

                return;
            }
        }
        $this->redirectPanel(
            'redirects',
            $res['ok'] ? '重定向规则已保存。' : $res['error'],
            $res['ok'] ? 'success' : 'error'
        );
    }

    private function handleDeleteRedirect(): void
    {
        $id = is_numeric($this->request->get('id')) ? (int) $this->request->get('id') : 0;
        if ($id > 0) {
            Db::get()->query(
                Db::get()->delete('table.' . DatabaseMigrator::TABLE_REDIRECTS)->where('id = ?', $id),
                Db::WRITE
            );
            PublicCache::bumpVersion();
            EcosystemBridge::purgeSpeedKitAll();
        }
        $this->redirectPanel('redirects', '已删除重定向规则。', 'success');
    }

    private function handleToggleRedirect(): void
    {
        $id = is_numeric($this->request->get('id')) ? (int) $this->request->get('id') : 0;
        $enabled = (int) ($this->request->get('enabled') ?? 0) === 1 ? 1 : 0;
        if ($id > 0) {
            Db::get()->query(
                Db::get()
                    ->update('table.' . DatabaseMigrator::TABLE_REDIRECTS)
                    ->rows(['enabled' => $enabled])
                    ->where('id = ?', $id),
                Db::WRITE
            );
            PublicCache::bumpVersion();
            EcosystemBridge::purgeSpeedKitAll();
        }
        $this->redirectPanel('redirects', $enabled === 1 ? '规则已启用。' : '规则已停用。', 'success');
    }

    private function handleExportRedirectsCsv(): void
    {
        $csv = AdminMaintenanceService::exportRedirectsCsv(Db::get());
        $this->emitDownload('seokit-redirects.csv', 'text/csv', $csv);
    }

    private function handleClear404(): void
    {
        Db::get()->query(Db::get()->delete('table.' . DatabaseMigrator::TABLE_LOGS_404), Db::WRITE);
        $this->redirectPanel('redirects', '已清空 404 监控日志。', 'success');
    }

    private function handleRefreshHealthAudit(): void
    {
        $res = AdminMaintenanceService::refreshHealthAudit(Db::get(), Options::alloc());
        if ((string) ($this->request->get('format') ?? '') === 'json') {
            $this->emitJson($res['status'], $res['json']);

            return;
        }
        $this->redirectPanel($res['tab'], $res['message'], $res['noticeType']);
    }

    private function handleRebuildIndex(): void
    {
        $res = AdminMaintenanceService::rebuildFullIndex(Db::get(), Options::alloc());
        $this->redirectPanel(
            'overview',
            sprintf(
                '全站索引重建完成：已重新评分并计算内链 %d 篇内容，清理孤儿草稿 %d 条。',
                $res['processed'],
                $res['pruned']
            ),
            'success'
        );
    }

    private function handleRebuildIndexChunk(): void
    {
        $phase = (string) ($this->request->get('phase') ?? 'urls');
        $afterCid = is_numeric($this->request->get('after_cid')) ? (int) $this->request->get('after_cid') : 0;
        $limit = is_numeric($this->request->get('limit')) ? (int) $this->request->get('limit') : 50;
        $payload = AdminMaintenanceService::rebuildIndexChunk(Db::get(), Options::alloc(), $phase, $afterCid, $limit);
        $this->emitJson(200, $payload);
    }

    private function handleExportJson(): void
    {
        $json = AdminMaintenanceService::exportConfigJson();
        $this->emitDownload('seokit-config-export.json', 'application/json', $json);
    }

    private function handleImportJson(): void
    {
        $raw = (string) ($this->request->get('import_json') ?? '');
        $res = AdminMaintenanceService::importConfigJson($raw);
        $this->redirectPanel($res['tab'], $res['message'], $res['noticeType']);
    }

    private function handleExportFullBackup(): void
    {
        $json = AdminMaintenanceService::exportFullBackupJson(Db::get());
        $this->emitDownload('seokit-full-backup.json', 'application/json', $json);
    }

    private function handleImportFullBackup(): void
    {
        $raw = (string) ($this->request->get('backup_json') ?? '');
        $mode = (string) ($this->request->get('backup_mode') ?? 'merge');
        $res = AdminMaintenanceService::importFullBackup(Db::get(), $raw, $mode);
        $this->redirectPanel('tools', $res['message'], $res['ok'] ? 'success' : 'error');
    }

    private function handleExportMetaCsv(): void
    {
        $csv = AdminMaintenanceService::exportMetaCsv(Db::get());
        $this->emitDownload('seokit-meta.csv', 'text/csv', $csv);
    }

    private function handleRollbackSnapshot(): void
    {
        $res = AdminMaintenanceService::rollbackSnapshot(Db::get());
        $this->redirectPanel('tools', $res['message'], $res['ok'] ? 'success' : 'error');
    }

    private function handleClearCache(): void
    {
        $removed = AdminMaintenanceService::clearCaches();
        $this->redirectPanel(
            'tools',
            sprintf('已清理 %d 个公开输出缓存文件并刷新缓存版本号（已同步通知 SpeedKit）。', $removed),
            'success'
        );
    }

    private function handleClearDiagLogs(): void
    {
        AdminMaintenanceService::clearDiagnosticLogs();
        $this->redirectPanel('tools', '已清空脱敏诊断日志。', 'success');
    }

    private function handleCheckSeoBeerIntel(): void
    {
        $cool = PublicCache::get(
            SeoBeerClient::COOLDOWN_NS,
            SeoBeerClient::COOLDOWN_KEY,
            SeoBeerClient::COOLDOWN_SECONDS,
            true
        );
        if ($cool !== null) {
            $this->redirectPanel('tools', '操作过于频繁，请在 10 秒后重试手动同步 SEO.Beer 情报。', 'notice');

            return;
        }
        PublicCache::put(
            SeoBeerClient::COOLDOWN_NS,
            SeoBeerClient::COOLDOWN_KEY,
            (string) time(),
            SeoBeerClient::COOLDOWN_SECONDS,
            true
        );

        $res = SeoBeerClient::fetchLatestIntel();
        if ($res['ok']) {
            $msg = $res['partialErrors'] !== []
                ? '已部分同步 SEO.Beer 最新情报快照（部分接口暂不可用：' . implode('；', $res['partialErrors']) . '）。'
                : '已从 SEO.Beer 同步最新搜索算法、爬虫矩阵与官方文档变更快照。';
            $this->redirectPanel('tools', $msg, $res['partialErrors'] !== [] ? 'notice' : 'success');

            return;
        }

        $this->redirectPanel(
            'tools',
            '手动查询 SEO.Beer 失败：' . $res['error'] . '（已保留原有本地快照）。',
            'notice'
        );
    }

    private function emitDownload(string $filename, string $contentType, string $body): void
    {
        if (PHP_SAPI !== 'cli' && !headers_sent()) {
            if (ob_get_level() > 0) {
                @ob_clean();
            }
            header('Content-Type: ' . $contentType . '; charset=UTF-8', true);
            header('Content-Disposition: attachment; filename="' . $filename . '"', true);
        }
        $this->response->setStatus(200)->setCharset('UTF-8')->throwContent($body, $contentType);
    }

    private function canEditContent(User $user, int $cid): bool
    {
        if ($user->pass('editor', true)) {
            return true;
        }
        $row = Db::get()->fetchRow(
            Db::get()->select('authorId')->from('table.contents')->where('cid = ?', $cid)->limit(1)
        );

        return is_array($row) && isset($row['authorId']) && (int) $row['authorId'] === (int) $user->uid;
    }

    private function requireRole(User $user, string $role): void
    {
        if (!$user->pass($role, true)) {
            $this->emitJson(403, ['ok' => false, 'error' => '当前账号权限不足。']);
            exit;
        }
    }

    private function redirectPanel(string $tab, string $message, string $type): void
    {
        Notice::alloc()->set($message, $type);
        $options = Options::alloc();
        $target =
            rtrim((string) $options->adminUrl, '/')
            . '/extending.php?panel='
            . rawurlencode('SEOKit/panel.php')
            . '&tab='
            . rawurlencode($tab);
        $this->response->redirect($target);
    }

    private function emitMethodNotAllowed(): void
    {
        if (PHP_SAPI !== 'cli') {
            if (ob_get_level() > 0) {
                @ob_clean();
            }
            if (!headers_sent()) {
                header('Allow: POST', true);
                header('Content-Type: application/json; charset=UTF-8', true);
            }
        } else {
            $this->response->setHeader('Allow', 'POST');
        }
        $this->response
            ->setStatus(405)
            ->setCharset('UTF-8')
            ->throwContent(
                (string) json_encode(['ok' => false, 'error' => 'Method Not Allowed'], JSON_UNESCAPED_UNICODE),
                'application/json'
            );
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function emitJson(int $status, array $payload): void
    {
        $body = (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (PHP_SAPI !== 'cli') {
            if (ob_get_level() > 0) {
                @ob_clean();
            }
            if (!headers_sent()) {
                header('Content-Type: application/json; charset=UTF-8', true);
            }
        }
        $this->response->setStatus($status)->setCharset('UTF-8')->throwContent($body, 'application/json');
    }

    private function emit429(int $retryAfter, string $message): void
    {
        $body = (string) json_encode(['ok' => false, 'error' => $message], JSON_UNESCAPED_UNICODE);
        if (PHP_SAPI !== 'cli') {
            while (($lvl = ob_get_level()) > 0 && @ob_end_clean() && ob_get_level() < $lvl) {
                // Stop if a non-removable buffer exists.
            }
            if (!headers_sent()) {
                header('HTTP/1.1 429 Too Many Requests', true, 429);
                header('Status: 429 Too Many Requests', true, 429);
                header('Retry-After: ' . max(1, $retryAfter), true);
                header('Content-Type: application/json; charset=UTF-8', true);
                http_response_code(429);
            }
            echo $body;
            exit;
        }
        $this->response->setStatus(429)->setCharset('UTF-8')->throwContent($body, 'application/json');
    }
}
