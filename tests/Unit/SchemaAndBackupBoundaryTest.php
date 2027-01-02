<?php

declare(strict_types=1);

namespace TypechoPlugin\SEOKit\Tests\Unit;

use TypechoPlugin\SEOKit\Service\BackupRestoreService;
use TypechoPlugin\SEOKit\Service\ConfigManager;
use TypechoPlugin\SEOKit\Service\DatabaseMigrator;
use TypechoPlugin\SEOKit\Service\MetaRepository;
use TypechoPlugin\SEOKit\Service\SchemaGraphBuilder;
use TypechoPlugin\SEOKit\Service\TextHelper;
use TypechoPlugin\SEOKit\Tests\TestCase\TypechoSqliteTestCase;

final class SchemaAndBackupBoundaryTest extends TypechoSqliteTestCase
{
    public function testSchemaGraphHandlesAllTypesInvalidSameAsAndScriptEscaping(): void
    {
        $commonCtx = [
            'site_url' => 'https://example.com',
            'site_name' => '测试站点',
            'site_desc' => '测试描述',
            'entity_type' => 'organization',
            'entity_name' => 'SEOKit </script><script>alert(1)</script>',
            'same_as' => ['https://github.com/example/seokit', 'javascript:alert(1)', 'data:text/html,<script>'],
            'page_url' => 'https://example.com/archives/1/',
            'title' => '标题 </script>',
            'description' => '描述文本',
            'image' => 'https://example.com/cover.png',
            'published_iso' => '2026-01-01T00:00:00+08:00',
            'modified_iso' => '2026-01-02T00:00:00+08:00',
            'author_name' => '作者',
            'author_url' => 'https://example.com/author/1/',
            'breadcrumbs' => [
                ['name' => '首页', 'url' => 'https://example.com/'],
                ['name' => '文章', 'url' => 'https://example.com/archives/1/']
            ]
        ];

        // schema_type = none omits WebPage & Article nodes.
        $noneGraph = SchemaGraphBuilder::buildGraph(array_merge($commonCtx, [
            'archive_type' => 'post',
            'schema_type' => 'none'
        ]));
        $noneTypes = array_column((array) $noneGraph['@graph'], '@type');
        self::assertNotContains('WebPage', $noneTypes);
        self::assertNotContains('BlogPosting', $noneTypes);

        // Organization same_as strips javascript:/data: URLs and JSON script encoding escapes </script>.
        $encoded = TextHelper::encodeJsonForScript($noneGraph);
        self::assertStringNotContainsString('</script>', strtolower($encoded));
        self::assertStringNotContainsString('javascript:alert', $encoded);
        self::assertStringNotContainsString('data:text/html', $encoded);
        self::assertStringContainsString('https://github.com/example/seokit', $encoded);

        foreach ([
            ['post', 'TechArticle', 'TechArticle'],
            ['post', 'SoftwareApplication', 'TechArticle'],
            ['post', 'QAPage', 'Article'],
            ['category', '', 'CollectionPage'],
            ['search', '', 'SearchResultsPage'],
            ['page', 'AboutPage', 'AboutPage'],
            ['page', 'ProfilePage', 'ProfilePage']
        ] as [$archiveType, $customSchema, $expectedType]) {
            $g = SchemaGraphBuilder::buildGraph(array_merge($commonCtx, [
                'archive_type' => $archiveType,
                'schema_type' => $customSchema
            ]));
            $types = array_column((array) $g['@graph'], '@type');
            self::assertContains(
                $expectedType,
                $types,
                sprintf('Missing %s for %s/%s', $expectedType, $archiveType, $customSchema)
            );
            if ($customSchema === 'ProfilePage') {
                foreach ($g['@graph'] as $node) {
                    if (is_array($node) && ($node['@type'] ?? '') === 'ProfilePage') {
                        self::assertSame(['@id' => 'https://example.com/#organization'], $node['mainEntity'] ?? null);
                    }
                }
            }
        }

        // SoftwareApplication with verified price (0 = free) emits Offer; personal site reuses #person entity.
        $swOk = SchemaGraphBuilder::buildGraph(array_merge($commonCtx, [
            'entity_type' => 'person',
            'entity_name' => '作者',
            'archive_type' => 'post',
            'schema_type' => 'SoftwareApplication',
            'schema_data' => (string) json_encode([
                'app_category' => 'DeveloperApplication',
                'app_os' => 'Linux, macOS',
                'app_price' => '0',
                'app_currency' => 'USD'
            ])
        ]));
        $swTypes = array_column((array) $swOk['@graph'], '@type');
        self::assertContains('SoftwareApplication', $swTypes);
        foreach ($swOk['@graph'] as $node) {
            if (is_array($node) && ($node['@type'] ?? '') === 'SoftwareApplication') {
                self::assertSame('DeveloperApplication', $node['applicationCategory']);
                self::assertSame('Linux, macOS', $node['operatingSystem']);
                self::assertSame('0', $node['offers']['price'] ?? null);
                self::assertSame('USD', $node['offers']['priceCurrency'] ?? null);
            }
        }

        $personPost = SchemaGraphBuilder::buildGraph(array_merge($commonCtx, [
            'entity_type' => 'person',
            'entity_name' => '作者',
            'archive_type' => 'post',
            'schema_type' => 'BlogPosting',
            'search_target' => ''
        ]));
        $personNodes = array_filter($personPost['@graph'], static function ($n): bool {
            return is_array($n) && ($n['@type'] ?? '') === 'Person';
        });
        self::assertCount(1, $personNodes);
        foreach ($personPost['@graph'] as $node) {
            if (is_array($node) && ($node['@type'] ?? '') === 'WebSite') {
                self::assertArrayNotHasKey('potentialAction', $node);
            }
            if (is_array($node) && ($node['@type'] ?? '') === 'BlogPosting') {
                self::assertSame(['@id' => 'https://example.com/#person'], $node['author'] ?? null);
            }
        }

        // Oversized price string is rejected before JSON encoding (never truncates JSON into invalid payload).
        $badPrice = SchemaGraphBuilder::normalizeSchemaData([
            'app_category' => 'DeveloperApplication',
            'app_os' => 'Web',
            'app_price' => str_repeat('9', 1000),
            'app_currency' => 'USD'
        ]);
        self::assertSame('', $badPrice['app_price'] ?? '');
        self::assertSame('Web', $badPrice['app_os'] ?? '');
    }

    public function testBackupRestoreRejectsMalformedPayloadsAndRollbackIsIdempotent(): void
    {
        self::assertFalse(BackupRestoreService::importFullBackup($this->db, 'not-json')['ok']);
        self::assertFalse(BackupRestoreService::importFullBackup($this->db, '[]')['ok']);
        self::assertFalse(
            BackupRestoreService::importFullBackup(
                $this->db,
                (string) json_encode([
                    'format' => 'other-plugin-backup',
                    'version' => 1
                ])
            )['ok']
        );
        self::assertFalse(
            BackupRestoreService::importFullBackup(
                $this->db,
                (string) json_encode([
                    'format' => BackupRestoreService::BACKUP_FORMAT,
                    'version' => 999
                ])
            )['ok']
        );
        self::assertFalse(
            BackupRestoreService::importFullBackup(
                $this->db,
                (string) json_encode([
                    'format' => BackupRestoreService::BACKUP_FORMAT,
                    'version' => '2.0.0'
                ])
            )['ok']
        );
        self::assertFalse(
            BackupRestoreService::importFullBackup(
                $this->db,
                (string) json_encode([
                    'format' => BackupRestoreService::BACKUP_FORMAT,
                    'version' => 'invalid'
                ])
            )['ok']
        );
        self::assertFalse(
            BackupRestoreService::importFullBackup(
                $this->db,
                (string) json_encode([
                    'format' => BackupRestoreService::BACKUP_FORMAT,
                    'version' => null
                ])
            )['ok']
        );
        self::assertTrue(
            BackupRestoreService::importFullBackup(
                $this->db,
                (string) json_encode([
                    'format' => BackupRestoreService::BACKUP_FORMAT,
                    'version' => '1.1.1'
                ])
            )['ok']
        );
        self::assertTrue(
            BackupRestoreService::importFullBackup(
                $this->db,
                (string) json_encode([
                    'format' => BackupRestoreService::BACKUP_FORMAT
                ])
            )['ok']
        );

        $cid = $this->insertContent(['title' => '备份边界测试', 'slug' => 'backup-boundary']);
        MetaRepository::upsert($this->db, 'post', $cid, ['seo_title' => '原始标题']);
        $exportJson = (string) json_encode(BackupRestoreService::exportFullBackup(
            $this->db,
            ConfigManager::defaults()
        ));

        MetaRepository::upsert($this->db, 'post', $cid, ['seo_title' => '修改后标题']);
        $importRes = BackupRestoreService::importFullBackup($this->db, $exportJson, 'merge');
        self::assertTrue($importRes['ok']);
        $restored = MetaRepository::find($this->db, 'post', $cid);
        self::assertNotNull($restored);
        self::assertSame('原始标题', $restored['seo_title']);

        // First rollback restores '修改后标题' and clears/consumes snapshot.
        $undo1 = BackupRestoreService::rollbackUndoSnapshot($this->db);
        self::assertTrue($undo1['ok']);
        $afterUndo = MetaRepository::find($this->db, 'post', $cid);
        self::assertNotNull($afterUndo);
        self::assertSame('修改后标题', $afterUndo['seo_title']);

        // Repeating rollback with no snapshot fails cleanly without mutating DB state.
        BackupRestoreService::clearUndoSnapshot();
        $undo2 = BackupRestoreService::rollbackUndoSnapshot($this->db);
        self::assertFalse($undo2['ok']);
        $afterUndo2 = MetaRepository::find($this->db, 'post', $cid);
        self::assertNotNull($afterUndo2);
        self::assertSame('修改后标题', $afterUndo2['seo_title']);

        self::assertTrue(DatabaseMigrator::tablesExist($this->db));
    }
}
