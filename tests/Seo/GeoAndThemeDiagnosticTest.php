<?php

declare(strict_types=1);

namespace TypechoPlugin\SEOKit\Tests\Seo;

use Typecho\Db;
use TypechoPlugin\SEOKit\Service\BackupRestoreService;
use TypechoPlugin\SEOKit\Service\ConfigManager;
use TypechoPlugin\SEOKit\Service\ContentAnalyzer;
use TypechoPlugin\SEOKit\Service\DatabaseMigrator;
use TypechoPlugin\SEOKit\Service\HealthAuditService;
use TypechoPlugin\SEOKit\Service\LlmsTxtGenerator;
use TypechoPlugin\SEOKit\Service\MetaRepository;
use TypechoPlugin\SEOKit\Service\PublicCache;
use TypechoPlugin\SEOKit\Service\SchemaGraphBuilder;
use TypechoPlugin\SEOKit\Service\SynergyDetector;
use TypechoPlugin\SEOKit\Tests\TestCase\TypechoSqliteTestCase;

final class GeoAndThemeDiagnosticTest extends TypechoSqliteTestCase
{
    public function testOverwriteUpgradeAutoAddsGeoColumnsAndPersistsRoundTrip(): void
    {
        $driver = DatabaseMigrator::normalizeDriver($this->db->getAdapterName());
        $prefix = $this->db->getPrefix();
        $metaTable = $prefix . DatabaseMigrator::TABLE_META;

        // Simulate a legacy v1.1.1 seokit_meta table missing geo_summary and geo_takeaways.
        if ($driver === 'mysql') {
            $this->db->query("DROP TABLE IF EXISTS `{$metaTable}`", Db::WRITE);
            $this->db->query("CREATE TABLE `{$metaTable}` (
                    `id` int unsigned NOT NULL AUTO_INCREMENT,
                    `object_type` varchar(16) NOT NULL DEFAULT 'post',
                    `object_id` int unsigned NOT NULL DEFAULT 0,
                    `focus_kw` varchar(191) NOT NULL DEFAULT '',
                    `secondary_kw` varchar(255) NOT NULL DEFAULT '',
                    `seo_title` varchar(255) NOT NULL DEFAULT '',
                    `seo_desc` varchar(500) NOT NULL DEFAULT '',
                    `canonical_url` varchar(500) NOT NULL DEFAULT '',
                    `breadcrumb_title` varchar(191) NOT NULL DEFAULT '',
                    `robots_noindex` tinyint NOT NULL DEFAULT 0,
                    `robots_nofollow` tinyint NOT NULL DEFAULT 0,
                    `robots_noarchive` tinyint NOT NULL DEFAULT 0,
                    `robots_nosnippet` tinyint NOT NULL DEFAULT 0,
                    `sitemap_exclude` tinyint NOT NULL DEFAULT 0,
                    `is_cornerstone` tinyint NOT NULL DEFAULT 0,
                    `schema_type` varchar(48) NOT NULL DEFAULT '',
                    `og_title` varchar(255) NOT NULL DEFAULT '',
                    `og_desc` varchar(500) NOT NULL DEFAULT '',
                    `og_image` varchar(500) NOT NULL DEFAULT '',
                    `twitter_card` varchar(32) NOT NULL DEFAULT '',
                    `seo_score` tinyint NOT NULL DEFAULT -1,
                    `readability_score` tinyint NOT NULL DEFAULT -1,
                    `incoming_links` int unsigned NOT NULL DEFAULT 0,
                    `outgoing_links` int unsigned NOT NULL DEFAULT 0,
                    `updated_at` int unsigned NOT NULL DEFAULT 0,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `uniq_seokit_obj` (`object_type`, `object_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4", Db::WRITE);
        } else {
            $this->db->query("DROP TABLE IF EXISTS \"{$metaTable}\"", Db::WRITE);
            $idDef = $driver === 'pgsql' ? 'serial PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
            $intDef = $driver === 'pgsql' ? 'integer' : 'INTEGER';
            $txtDef = $driver === 'pgsql' ? 'varchar(500)' : 'TEXT';
            $smDef = $driver === 'pgsql' ? 'smallint' : 'INTEGER';
            $this->db->query("CREATE TABLE \"{$metaTable}\" (
                    \"id\" {$idDef},
                    \"object_type\" {$txtDef} NOT NULL DEFAULT 'post',
                    \"object_id\" {$intDef} NOT NULL DEFAULT 0,
                    \"focus_kw\" {$txtDef} NOT NULL DEFAULT '',
                    \"secondary_kw\" {$txtDef} NOT NULL DEFAULT '',
                    \"seo_title\" {$txtDef} NOT NULL DEFAULT '',
                    \"seo_desc\" {$txtDef} NOT NULL DEFAULT '',
                    \"canonical_url\" {$txtDef} NOT NULL DEFAULT '',
                    \"breadcrumb_title\" {$txtDef} NOT NULL DEFAULT '',
                    \"robots_noindex\" {$smDef} NOT NULL DEFAULT 0,
                    \"robots_nofollow\" {$smDef} NOT NULL DEFAULT 0,
                    \"robots_noarchive\" {$smDef} NOT NULL DEFAULT 0,
                    \"robots_nosnippet\" {$smDef} NOT NULL DEFAULT 0,
                    \"sitemap_exclude\" {$smDef} NOT NULL DEFAULT 0,
                    \"is_cornerstone\" {$smDef} NOT NULL DEFAULT 0,
                    \"schema_type\" {$txtDef} NOT NULL DEFAULT '',
                    \"og_title\" {$txtDef} NOT NULL DEFAULT '',
                    \"og_desc\" {$txtDef} NOT NULL DEFAULT '',
                    \"og_image\" {$txtDef} NOT NULL DEFAULT '',
                    \"twitter_card\" {$txtDef} NOT NULL DEFAULT '',
                    \"seo_score\" {$smDef} NOT NULL DEFAULT -1,
                    \"readability_score\" {$smDef} NOT NULL DEFAULT -1,
                    \"incoming_links\" {$intDef} NOT NULL DEFAULT 0,
                    \"outgoing_links\" {$intDef} NOT NULL DEFAULT 0,
                    \"updated_at\" {$intDef} NOT NULL DEFAULT 0
                )", Db::WRITE);
            $this->db->query(
                "CREATE UNIQUE INDEX \"uniq_{$metaTable}_obj\" ON \"{$metaTable}\" (\"object_type\", \"object_id\")",
                Db::WRITE
            );
        }

        DatabaseMigrator::resetSchemaCheckCache();
        DatabaseMigrator::ensureSchemaCurrent($this->db);

        $cid = $this->insertContent([
            'title' => 'GEO 摘要测试文章',
            'slug' => 'geo-summary-post',
            'status' => 'publish',
            'text' => '<!--markdown-->这是完整正文内容。'
        ]);
        MetaRepository::upsert($this->db, 'post', $cid, [
            'seo_desc' => '传统 Meta 描述',
            'geo_summary' => "  一句话核心结论：\n  缓存可将 TTFB 降到 2ms 内。  ",
            'geo_takeaways' => "- 第一条要点\n* 第二条要点\n1. 第三条要点\n\n• 第四条要点\n5、第五条要点\n第六条\n第七条\n第八条\n第九条应被截断"
        ]);

        $saved = MetaRepository::find($this->db, 'post', $cid);
        self::assertNotNull($saved);
        self::assertSame('一句话核心结论： 缓存可将 TTFB 降到 2ms 内。', $saved['geo_summary']);
        $takeawayLines = explode("\n", (string) $saved['geo_takeaways']);
        self::assertCount(8, $takeawayLines);
        self::assertSame('第一条要点', $takeawayLines[0]);
        self::assertSame('第二条要点', $takeawayLines[1]);
        self::assertSame('第三条要点', $takeawayLines[2]);
        self::assertSame('第四条要点', $takeawayLines[3]);
        self::assertSame('第五条要点', $takeawayLines[4]);

        // Backup/restore & undo snapshot round-trip preserve geo_summary and geo_takeaways.
        $backup = BackupRestoreService::exportFullBackup($this->db, ConfigManager::defaults());
        $backupJson = (string) json_encode($backup);
        MetaRepository::upsert($this->db, 'post', $cid, [
            'geo_summary' => '被改写的摘要',
            'geo_takeaways' => '被改写的要点'
        ]);
        $restoreRes = BackupRestoreService::importFullBackup($this->db, $backupJson, 'merge');
        self::assertTrue($restoreRes['ok']);
        $restored = MetaRepository::find($this->db, 'post', $cid);
        self::assertNotNull($restored);
        self::assertSame('一句话核心结论： 缓存可将 TTFB 降到 2ms 内。', $restored['geo_summary']);
        self::assertSame($saved['geo_takeaways'], $restored['geo_takeaways']);

        $undoRes = BackupRestoreService::rollbackUndoSnapshot($this->db);
        self::assertTrue($undoRes['ok']);
        $afterUndo = MetaRepository::find($this->db, 'post', $cid);
        self::assertNotNull($afterUndo);
        self::assertSame('被改写的摘要', $afterUndo['geo_summary']);
        self::assertSame('被改写的要点', $afterUndo['geo_takeaways']);
    }

    public function testMarkdownLlmsSchemaAndCitabilityAndOutdatedAuditAndThemeEscaping(): void
    {
        $options = $this->reloadOptions();
        $now = 1767225600; // 2026-01-01 UTC
        PublicCache::clearAll();

        $cidGeo = $this->insertContent([
            'title' => 'Typecho 缓存优化指南',
            'slug' => 'typecho-cache-guide',
            'status' => 'publish',
            'created' => $now - 86400,
            'modified' => $now - 86400,
            'text' => '<!--markdown-->缓存能大幅降低数据库压力。'
        ]);
        MetaRepository::upsert($this->db, 'post', $cidGeo, [
            'seo_desc' => '传统摘要兜底文案',
            'geo_summary' => 'TL;DR 摘要：对象缓存配合页缓存可将延迟降低 90%。',
            'geo_takeaways' => "使用 Redis 对象缓存\n绕过登录态请求"
        ]);

        $md = LlmsTxtGenerator::renderSingleMarkdown($this->db, $options, $cidGeo, $now);
        self::assertIsString($md);
        self::assertStringContainsString('## TL;DR', $md);
        self::assertStringContainsString('TL;DR 摘要：对象缓存配合页缓存可将延迟降低 90%。', $md);
        self::assertStringContainsString('## Key Takeaways', $md);
        self::assertStringContainsString('- 使用 Redis 对象缓存', $md);
        self::assertStringContainsString('- 绕过登录态请求', $md);

        $llms = LlmsTxtGenerator::generateLlmsTxt($this->db, $options, ConfigManager::defaults());
        self::assertStringContainsString('TL;DR 摘要：对象缓存配合页缓存可将延迟降低 90%。', $llms);

        // Schema.org abstract emitted when non-empty, omitted when empty.
        $graphWith = SchemaGraphBuilder::buildGraph([
            'site_url' => 'https://example.com',
            'page_url' => 'https://example.com/archives/1/',
            'archive_type' => 'post',
            'title' => 'Test Post',
            'abstract' => 'Concise GEO summary for abstract.'
        ]);
        $articleWith = null;
        foreach ($graphWith['@graph'] as $node) {
            if (is_array($node) && ($node['@type'] ?? '') === 'BlogPosting') {
                $articleWith = $node;
            }
        }
        self::assertIsArray($articleWith);
        self::assertSame('Concise GEO summary for abstract.', $articleWith['abstract']);

        $graphWithout = SchemaGraphBuilder::buildGraph([
            'site_url' => 'https://example.com',
            'page_url' => 'https://example.com/archives/1/',
            'archive_type' => 'post',
            'title' => 'Test Post'
        ]);
        $articleWithout = null;
        foreach ($graphWithout['@graph'] as $node) {
            if (is_array($node) && ($node['@type'] ?? '') === 'BlogPosting') {
                $articleWithout = $node;
            }
        }
        self::assertIsArray($articleWithout);
        self::assertArrayNotHasKey('abstract', $articleWithout);

        // ContentAnalyzer geo_citability check signals.
        $citGood = ContentAnalyzer::analyze([
            'title' => '性能评测',
            'text' => '实测延迟降低 45%，平均 12 ms。',
            'geo_summary' => '核心摘要说明。'
        ]);
        $citGoodMap = array_column($citGood['readabilityChecks'], 'status', 'id');
        self::assertSame('good', $citGoodMap['geo_citability']);

        $citBad = ContentAnalyzer::analyze([
            'title' => '随笔',
            'text' => str_repeat('窗外的雨安静地下着，桌上的茶慢慢凉了下来，屋里没有任何声音。', 20)
        ]);
        $citBadMap = array_column($citBad['readabilityChecks'], 'status', 'id');
        self::assertSame('bad', $citBadMap['geo_citability']);

        // 12th health audit check: outdated_year_or_stale.
        $cidOutdated = $this->insertContent([
            'title' => '2023年Typecho配置指南',
            'slug' => 'typecho-2023-old',
            'status' => 'publish',
            'created' => $now - (400 * 86400),
            'modified' => $now - (400 * 86400),
            'text' => '<!--markdown-->' . str_repeat('旧版配置说明内容。', 20)
        ]);
        $cidDynamicYear = $this->insertContent([
            'title' => 'Typecho 年度配置指南',
            'slug' => 'typecho-dynamic-year',
            'status' => 'publish',
            'created' => $now - (400 * 86400),
            'modified' => $now - (400 * 86400),
            'text' => '<!--markdown-->' . str_repeat('动态年份模板说明。', 20)
        ]);
        MetaRepository::upsert($this->db, 'post', $cidDynamicYear, [
            'seo_title' => 'Typecho 配置指南 %%currentyear%%'
        ]);
        $cidFreshOldYear = $this->insertContent([
            'title' => '2023年事件回顾',
            'slug' => 'event-2023-fresh',
            'status' => 'publish',
            'created' => $now - (400 * 86400),
            'modified' => $now - (30 * 86400),
            'text' => '<!--markdown-->' . str_repeat('近期已复核更新的回顾文章。', 20)
        ]);

        $ov = HealthAuditService::computeOverview($this->db, $options, $now, true, false);
        self::assertCount(12, $ov['issues']);
        self::assertContains($cidOutdated, $ov['issueCids']['outdated_year_or_stale']);
        self::assertNotContains($cidDynamicYear, $ov['issueCids']['outdated_year_or_stale']);
        self::assertNotContains($cidFreshOldYear, $ov['issueCids']['outdated_year_or_stale']);

        $drill = HealthAuditService::queryBulkContents($this->db, $options, 'outdated_year_or_stale', '', 1, 20, $now);
        self::assertSame(1, $drill['total']);
        self::assertSame($cidOutdated, (int) $drill['rows'][0]['cid']);

        // Theme output escaping token scanner.
        self::assertTrue(SynergyDetector::scanTemplateForUnescapedOutput('<?php $this->title(); ?>'));
        self::assertTrue(SynergyDetector::scanTemplateForUnescapedOutput('<?php $this->fields->subtitle(); ?>'));
        self::assertFalse(SynergyDetector::scanTemplateForUnescapedOutput('<?php // $this->title(); ?>'));
        self::assertFalse(SynergyDetector::scanTemplateForUnescapedOutput(
            '<?php echo htmlspecialchars((string) $this->title, ENT_QUOTES, "UTF-8"); ?>'
        ));
        self::assertFalse(SynergyDetector::scanTemplateForUnescapedOutput(
            '<?php /** @see $this->fields->cover() */ echo "ok"; ?>'
        ));
    }
}
