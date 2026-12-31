<?php

declare(strict_types=1);

namespace TypechoPlugin\SEOKit\Tests\Seo;

use TypechoPlugin\SEOKit\Service\BackupRestoreService;
use TypechoPlugin\SEOKit\Service\ConfigManager;
use TypechoPlugin\SEOKit\Service\DatabaseMigrator;
use TypechoPlugin\SEOKit\Service\EligibilityPolicy;
use TypechoPlugin\SEOKit\Service\FallbackSitemapGenerator;
use TypechoPlugin\SEOKit\Service\HeadManager;
use TypechoPlugin\SEOKit\Service\HealthAuditService;
use TypechoPlugin\SEOKit\Service\InternalLinkRecommender;
use TypechoPlugin\SEOKit\Service\LinkGraphService;
use TypechoPlugin\SEOKit\Service\MetaRepository;
use TypechoPlugin\SEOKit\Service\PublicCache;
use TypechoPlugin\SEOKit\Service\RedirectManager;
use TypechoPlugin\SEOKit\Service\TrustedUrlResolver;
use TypechoPlugin\SEOKit\Service\UrlIndexService;
use TypechoPlugin\SEOKit\Tests\TestCase\TypechoSqliteTestCase;

final class AuditAndLinkAssistantTest extends TypechoSqliteTestCase
{
    public function testLegacyCustomFieldsPreservedOnFirstUpsertAndLinkCountInsert(): void
    {
        $cid = $this->insertContent(['title' => '老站历史文章', 'slug' => 'legacy-post', 'status' => 'publish']);
        $this->db->query($this->db
            ->insert('table.fields')
            ->rows([
                'cid' => $cid,
                'name' => 'canonical',
                'type' => 'str',
                'str_value' => 'https://example.org/a',
                'int_value' => 0,
                'float_value' => 0.0
            ]));
        $this->db->query($this->db
            ->insert('table.fields')
            ->rows([
                'cid' => $cid,
                'name' => 'noindex',
                'type' => 'str',
                'str_value' => '1',
                'int_value' => 0,
                'float_value' => 0.0
            ]));
        $this->db->query($this->db
            ->insert('table.fields')
            ->rows([
                'cid' => $cid,
                'name' => 'sitemap_exclude',
                'type' => 'str',
                'str_value' => '1',
                'int_value' => 0,
                'float_value' => 0.0
            ]));
        $this->db->query($this->db
            ->insert('table.fields')
            ->rows([
                'cid' => $cid,
                'name' => 'og_image',
                'type' => 'str',
                'str_value' => 'https://example.org/og.jpg',
                'int_value' => 0,
                'float_value' => 0.0
            ]));

        // Simulate bulk edit only modifying SEO title on a post with NO existing seokit_meta row.
        MetaRepository::upsert($this->db, 'post', $cid, ['seo_title' => '新标题']);
        $saved = MetaRepository::find($this->db, 'post', $cid);
        self::assertNotNull($saved);
        self::assertSame('新标题', $saved['seo_title']);
        self::assertSame('https://example.org/a', $saved['canonical_url']);
        self::assertSame(1, $saved['robots_noindex']);
        self::assertSame(1, $saved['sitemap_exclude']);
        self::assertSame('https://example.org/og.jpg', $saved['og_image']);

        // Syncing shared fields back MUST keep all legacy values intact!
        MetaRepository::syncSharedFieldsToLive($this->db, $cid, $saved);
        $fieldsAfter = MetaRepository::loadContentFields($this->db, $cid);
        self::assertSame('https://example.org/a', $fieldsAfter['canonical']);
        self::assertSame('1', $fieldsAfter['noindex']);
        self::assertSame('1', $fieldsAfter['sitemap_exclude']);
        self::assertSame('https://example.org/og.jpg', $fieldsAfter['og_image']);
    }

    public function testRelativeCanonicalDecoupledEligibilityAndPaginatedArchiveCanonical(): void
    {
        $options = $this->reloadOptions();
        $resolver = new TrustedUrlResolver($this->db, $options);
        $now = time();

        $row = ['type' => 'post', 'status' => 'publish', 'password' => '', 'created' => $now - 60];
        $self = 'https://example.com/archives/1/';

        // Relative self canonical MUST be accepted as indexable!
        self::assertTrue(EligibilityPolicy::isSearchIndexable(
            $row,
            ['canonical_url' => '/archives/1/'],
            [],
            $self,
            $now,
            $resolver
        ));
        // Different canonical MUST be rejected.
        self::assertFalse(EligibilityPolicy::isSearchIndexable(
            $row,
            ['canonical_url' => 'https://example.com/archives/2/'],
            [],
            $self,
            $now,
            $resolver
        ));
        // Query string differences MUST be preserved during comparison.
        self::assertFalse(EligibilityPolicy::isSearchIndexable(
            $row,
            ['canonical_url' => 'https://example.com/archives/1/?lang=en'],
            [],
            $self,
            $now,
            $resolver
        ));

        // sitemap_exclude=1 excludes from Sitemap & llms.txt but NOT from Markdown delivery!
        self::assertFalse(EligibilityPolicy::isSitemapEligible(
            $row,
            ['sitemap_exclude' => 1],
            [],
            $self,
            $now,
            $resolver
        ));
        self::assertFalse(EligibilityPolicy::isLlmsTxtEligible(
            $row,
            ['sitemap_exclude' => 1],
            [],
            $self,
            $now,
            $resolver
        ));
        self::assertTrue(EligibilityPolicy::isMarkdownEligible(
            $row,
            ['sitemap_exclude' => 1],
            [],
            $self,
            $now,
            $resolver
        ));

        // Paginated archive self-referencing canonical & automatic page title suffix.
        $this->insertUser();
        $this->insertContent(['title' => '分页文章1', 'slug' => 'p1', 'status' => 'publish', 'created' => $now - 10]);
        $archive = \Widget\Archive::alloc('type=index');
        $refPage = new \ReflectionProperty($archive, 'currentPage');
        if (PHP_VERSION_ID < 80100) {
            $refPage->setAccessible(true);
        }
        $refPage->setValue($archive, 2);
        $pagedUrl = $resolver->archivePaginatedUrl($archive, 'index', 2);
        self::assertIsString($pagedUrl);
        self::assertStringContainsString('/page/2/', $pagedUrl);
        $payload = HeadManager::buildHeadPayload($archive, $options, $this->db);
        self::assertStringContainsString('/page/2/', $payload['block']);
        self::assertStringContainsString('第 2 页', $payload['title']);
    }

    public function testUrlIndexExclusionAndSitemapPaginationAndCacheEtag(): void
    {
        foreach (['mysql', 'pgsql', 'sqlite'] as $driver) {
            $joined = implode("\n", DatabaseMigrator::buildCreateStatements($driver, 'typecho_'));
            self::assertStringContainsString('seokit_url_index', $joined);
        }

        $options = $this->reloadOptions();
        $now = time();
        $c1 = $this->insertContent([
            'title' => '公开一',
            'slug' => 'pub1',
            'status' => 'publish',
            'created' => $now - 120
        ]);
        $c2 = $this->insertContent([
            'title' => '公开二',
            'slug' => 'pub2',
            'status' => 'publish',
            'created' => $now - 90
        ]);
        $cFut = $this->insertContent([
            'title' => '定时文章',
            'slug' => 'fut',
            'status' => 'publish',
            'created' => $now + 3600
        ]);
        $cPw = $this->insertContent([
            'title' => '密码文章',
            'slug' => 'pw',
            'status' => 'publish',
            'created' => $now - 60,
            'password' => 'secret'
        ]);

        $step = UrlIndexService::rebuildChunk($this->db, $options, 0, 50, $now);
        self::assertTrue($step['done']);
        $resolved = UrlIndexService::resolvePublicPathsToCids(
            $this->db,
            $options,
            [
                '/archives/' . $c1 . '/',
                '/archives/' . $cFut . '/',
                '/archives/' . $cPw . '/'
            ],
            $now
        );
        self::assertSame($c1, $resolved['/archives/' . $c1]);
        self::assertArrayNotHasKey('/archives/' . $cFut, $resolved);
        self::assertArrayNotHasKey('/archives/' . $cPw, $resolved);

        // Fallback Sitemap pagination beyond pageSize=1 outputs <sitemapindex>.
        $indexXml = FallbackSitemapGenerator::generateSitemapXml($this->db, $options, $now, 1);
        self::assertStringContainsString('<sitemapindex', $indexXml);
        self::assertStringContainsString('sitemap-seokit-1.xml', $indexXml);
        self::assertStringContainsString('sitemap-seokit-2.xml', $indexXml);
        $page1 = FallbackSitemapGenerator::generateSitemapPageXml($this->db, $options, 1, 1, $now);
        self::assertIsString($page1);
        self::assertStringContainsString('<urlset', $page1);
        self::assertNull(FallbackSitemapGenerator::generateSitemapPageXml($this->db, $options, 99, 1, $now));

        // Cache + ETag / 304 helper
        PublicCache::clearAll();
        $calls = 0;
        $fp = PublicCache::buildFingerprint($this->db, ConfigManager::defaults(), 't');
        $v1 = PublicCache::remember('unit', $fp, 60, static function () use (&$calls): string {
            $calls++;

            return 'hello-' . (string) $calls;
        });
        $v2 = PublicCache::remember('unit', $fp, 60, static function () use (&$calls): string {
            $calls++;

            return 'hello-' . (string) $calls;
        });
        self::assertSame('hello-1', $v1);
        self::assertSame('hello-1', $v2);
        $etag = PublicCache::computeEtag($v1);
        self::assertTrue(PublicCache::matchesIfNoneMatch($etag, 'W/' . $etag));
        PublicCache::clearAll();
        self::assertGreaterThan(0, $c2);
    }

    public function testHealthAuditLinkRecommenderAndBackupRestoreUndo(): void
    {
        $options = $this->reloadOptions();
        $now = time();

        $cPillar = $this->insertContent([
            'title' => 'Linux 服务器安全加固指南',
            'slug' => 'linux-security',
            'status' => 'publish',
            'created' => $now - (200 * 86400),
            'modified' => $now - (200 * 86400),
            'text' => '<!--markdown-->' . str_repeat('服务器安全配置是运维核心任务。', 15) . ' ![](/a.png)'
        ]);
        $cChild = $this->insertContent([
            'title' => 'Nginx 性能调优与服务器安全',
            'slug' => 'nginx-tuning',
            'status' => 'publish',
            'created' => $now - 100,
            'text' => '<!--markdown-->本文探讨 Linux 服务器安全 与 [旧地址](/old-moved.html) 以及 [死链](/no-such-post.html)。'
        ]);
        $cUnrelatedOrphan = $this->insertContent([
            'title' => '周末烘焙松饼食谱',
            'slug' => 'baking-pancake',
            'status' => 'publish',
            'created' => $now - 50,
            'text' => '<!--markdown-->低筋面粉鸡蛋牛奶混合煎至金黄。'
        ]);
        $this->insertContent([
            'title' => '私密文章不计入公开口径',
            'slug' => 'private-one',
            'status' => 'private',
            'created' => $now - 100
        ]);

        MetaRepository::upsert($this->db, 'post', $cPillar, [
            'focus_kw' => '服务器安全',
            'is_cornerstone' => 1,
            'seo_score' => 82
        ]);
        MetaRepository::upsert($this->db, 'post', $cChild, [
            'focus_kw' => '服务器安全',
            'seo_score' => 60
        ]);
        RedirectManager::saveRule($this->db, '/old-moved.html', 'exact', '/archives/' . $cPillar . '/', 301);

        // Strict public KPI reconciliation: good + warn + bad + unscored === totalPublic === 3 (excludes private).
        $ov = HealthAuditService::computeOverview($this->db, $options, $now);
        self::assertSame(3, $ov['totalPublic']);
        self::assertSame($ov['totalPublic'], $ov['good'] + $ov['warn'] + $ov['bad'] + $ov['unscored']);
        self::assertContains($cPillar, $ov['issueCids']['stale_cornerstone']);
        self::assertContains($cPillar, $ov['issueCids']['missing_img_alt']);
        self::assertContains($cPillar, $ov['issueCids']['kw_cannibalization']);
        self::assertContains($cChild, $ov['issueCids']['broken_or_redirected_links']);

        $linkIssues = HealthAuditService::queryLinkIssues($this->db, $options, '', 1, 20, $now);
        self::assertSame(2, $linkIssues['total']);

        // Regression: queryBulkContents() MUST handle SQL LIKE wildcards without quoted ESCAPE keyword errors.
        $cWild = $this->insertContent([
            'title' => '100%_safe 调优记录',
            'slug' => 'safe-pct-guide',
            'status' => 'publish',
            'created' => $now - 40
        ]);
        $wildRes = HealthAuditService::queryBulkContents($this->db, $options, '', '100%_safe', 1, 20, $now);
        self::assertSame(1, $wildRes['total']);
        self::assertSame($cWild, (int) $wildRes['rows'][0]['cid']);
        $wildMiss = HealthAuditService::queryBulkContents($this->db, $options, '', '100X_safe', 1, 20, $now);
        self::assertSame(0, $wildMiss['total']);

        // InternalLinkRecommender must recommend cornerstone post matching focus keyword & body,
        // and MUST NOT recommend unrelated orphan posts solely from the orphan boost.
        $recs = InternalLinkRecommender::recommend(
            $this->db,
            $options,
            [
                'cid' => $cChild,
                'title' => 'Nginx 性能调优与服务器安全',
                'text' => '本文探讨服务器安全最佳实践。',
                'focus_kw' => '服务器安全'
            ],
            5,
            $now
        );
        self::assertNotEmpty($recs);
        self::assertSame($cPillar, $recs[0]['cid']);
        self::assertSame('服务器安全', $recs[0]['anchor']);
        self::assertNotContains($cUnrelatedOrphan, array_column($recs, 'cid'));

        // Ensure LinkGraph uses URL index cleanly.
        LinkGraphService::rebuildForSource(
            $this->db,
            $options,
            $cChild,
            'post',
            '[安全指南](/archives/' . $cPillar . '/)',
            true
        );
        $edges = InternalLinkRecommender::inspectLinksForPost($this->db, $options, $cPillar);
        self::assertCount(1, $edges['incoming']);
        self::assertSame($cChild, $edges['incoming'][0]['cid']);

        // Full backup export -> mutate -> restore -> rollback undo snapshot.
        $backup = BackupRestoreService::exportFullBackup($this->db, ConfigManager::defaults());
        self::assertSame(BackupRestoreService::BACKUP_FORMAT, $backup['format']);
        $backupJson = (string) json_encode($backup);

        MetaRepository::upsert($this->db, 'post', $cPillar, ['seo_title' => '已改坏的标题']);
        $restoreRes = BackupRestoreService::importFullBackup($this->db, $backupJson, 'merge');
        self::assertTrue($restoreRes['ok']);
        $restoredMeta = MetaRepository::find($this->db, 'post', $cPillar);
        self::assertNotNull($restoredMeta);
        self::assertSame('', $restoredMeta['seo_title']);
        self::assertNotNull(BackupRestoreService::getUndoSnapshotInfo());

        $undoRes = BackupRestoreService::rollbackUndoSnapshot($this->db);
        self::assertTrue($undoRes['ok']);
        $afterUndo = MetaRepository::find($this->db, 'post', $cPillar);
        self::assertNotNull($afterUndo);
        self::assertSame('已改坏的标题', $afterUndo['seo_title']);

        // Formula-safe CSV export check (including direct leading-whitespace bypass test on TextHelper::escCsv).
        self::assertSame("' =1+1", \TypechoPlugin\SEOKit\Service\TextHelper::escCsv(" \x0C=1+1"));
        self::assertSame("' =cmd()", \TypechoPlugin\SEOKit\Service\TextHelper::escCsv(' =cmd()'));
        MetaRepository::upsert($this->db, 'post', $cChild, ['seo_title' => '=cmd()', 'seo_desc' => " \x0C=1+1"]);
        $csv = BackupRestoreService::exportMetaCsv($this->db);
        self::assertStringContainsString("'=cmd()", $csv);
        self::assertStringContainsString("'=1+1", $csv);

        // Strict backup format check rejects JSON missing format header.
        self::assertFalse(BackupRestoreService::importFullBackup($this->db, '{"content_meta":[]}')['ok']);

        // Undo snapshot MUST preserve existing approved external redirect rules.
        RedirectManager::saveRule($this->db, '/ext-old', 'exact', 'https://partner.example/dest', 301, '', true);
        $snapRes = BackupRestoreService::saveUndoSnapshot($this->db, 'test external redirect undo');
        self::assertTrue($snapRes['ok']);
        $this->db->query($this->db->delete('table.' . DatabaseMigrator::TABLE_REDIRECTS), \Typecho\Db::WRITE);
        $undoExt = BackupRestoreService::rollbackUndoSnapshot($this->db);
        self::assertTrue($undoExt['ok']);
        self::assertStringNotContainsString('未能恢复', $undoExt['message']);
        $extAfter = RedirectManager::matchRule($this->db, '/ext-old');
        self::assertIsArray($extAfter);
        self::assertSame('https://partner.example/dest', $extAfter['target_url']);
    }

    public function testHealthAuditSnapshotCachingInvalidationAndColdStartDefer(): void
    {
        $options = $this->seedDefaultOptions();
        $now = 1767225600;
        \TypechoPlugin\SEOKit\Service\PublicCache::clearAll();

        $c1 = $this->insertContent([
            'title' => '缓存测试文章一',
            'slug' => 'cache-post-1',
            'text' => str_repeat('这是足够长的中文测试内容用于体检快照缓存验证。', 12),
            'status' => 'publish',
            'created' => $now - 300,
            'modified' => $now - 300
        ]);
        $c2 = $this->insertContent([
            'title' => '缓存测试文章二',
            'slug' => 'cache-post-2',
            'text' => str_repeat('第二篇中文内容确保公开总数超过冷启动阈值。', 12),
            'status' => 'publish',
            'created' => $now - 200,
            'modified' => $now - 200
        ]);
        $c3 = $this->insertContent([
            'title' => '缓存测试文章三',
            'slug' => 'cache-post-3',
            'text' => str_repeat('第三篇中文内容确保冷启动延后分支触发。', 12),
            'status' => 'publish',
            'created' => $now - 100,
            'modified' => $now - 100
        ]);
        MetaRepository::upsert($this->db, 'post', $c1, ['seo_score' => 88]);
        MetaRepository::upsert($this->db, 'post', $c2, ['seo_score' => 60]);
        MetaRepository::upsert($this->db, 'post', $c3, ['seo_score' => 30]);

        // Cold-start defer triggers before any snapshot exists when totalPublic > threshold.
        $deferred = HealthAuditService::computeOverview($this->db, $options, $now, false, true, 2);
        self::assertTrue($deferred['deferred']);
        self::assertFalse($deferred['fromCache']);
        self::assertSame(3, $deferred['totalPublic']);
        self::assertSame(1, $deferred['good']);
        self::assertSame(1, $deferred['warn']);
        self::assertSame(1, $deferred['bad']);
        self::assertSame(0, $deferred['unscored']);
        self::assertSame([], $deferred['issues']);

        // Full scan builds snapshot; second read hits cache even when cold-start defer is enabled.
        $first = HealthAuditService::computeOverview($this->db, $options, $now, false, false, 2);
        self::assertFalse($first['deferred']);
        self::assertFalse($first['fromCache']);
        self::assertSame($now, $first['generatedAt']);

        $second = HealthAuditService::computeOverview($this->db, $options, $now, false, true, 2);
        self::assertFalse($second['deferred']);
        self::assertTrue($second['fromCache']);
        self::assertSame($first['healthScore'], $second['healthScore']);

        // Adding a new redirect rule invalidates fingerprint automatically.
        RedirectManager::saveRule($this->db, '/old-cache-link', 'exact', '/archives/' . $c1 . '/', 301);
        $afterRedir = HealthAuditService::computeOverview($this->db, $options, $now, false, false, 2);
        self::assertFalse($afterRedir['fromCache']);
        self::assertSame(1, $afterRedir['redirects']);

        // Explicit forceRefresh bypasses cache hit.
        $forced = HealthAuditService::computeOverview($this->db, $options, $now + 5, true, false, 2);
        self::assertFalse($forced['fromCache']);
        self::assertSame($now + 5, $forced['generatedAt']);
        self::assertTrue($forced['cacheSaved']);

        // When fingerprint changes on a >threshold site, stale-while-revalidate preserves last snapshot.
        RedirectManager::saveRule($this->db, '/old-cache-link', 'exact', '/archives/' . $c2 . '/', 302);
        $stale = HealthAuditService::computeOverview($this->db, $options, $now + 5, false, true, 2);
        self::assertFalse($stale['deferred']);
        self::assertTrue($stale['stale']);
        self::assertSame($now + 5, $stale['generatedAt']);
        self::assertNotEmpty($stale['issues']);

        // When totalPublic <= deferThreshold, fingerprint change triggers synchronous recompute
        // instead of serving the older 7-day stale snapshot.
        MetaRepository::upsert($this->db, 'post', $c3, ['seo_score' => 90]);
        $smallRecomputed = HealthAuditService::computeOverview($this->db, $options, $now + 10, false, true, 3);
        self::assertFalse($smallRecomputed['deferred']);
        self::assertFalse($smallRecomputed['stale']);
        self::assertFalse($smallRecomputed['fromCache']);
        self::assertSame($now + 10, $smallRecomputed['generatedAt']);
        self::assertSame(2, $smallRecomputed['good']);
        self::assertSame(0, $smallRecomputed['bad']);
        self::assertTrue($smallRecomputed['cacheSaved']);

        // In-place table.fields mutation changes audit fingerprint without adding/removing rows.
        $fpBeforeField = HealthAuditService::buildAuditFingerprint($this->db, $options, $now + 5);
        $this->db->query(
            $this->db
                ->insert('table.fields')
                ->rows([
                    'cid' => $c1,
                    'name' => 'canonical',
                    'type' => 'str',
                    'str_value' => 'https://example.org/a',
                    'int_value' => 0,
                    'float_value' => 0.0
                ]),
            \Typecho\Db::WRITE
        );
        $fpAfterFieldInsert = HealthAuditService::buildAuditFingerprint($this->db, $options, $now + 5);
        self::assertNotSame($fpBeforeField, $fpAfterFieldInsert);
        $this->db->query(
            $this->db
                ->update('table.fields')
                ->rows(['str_value' => 'https://example.org/longer-path'])
                ->where('cid = ? AND name = ?', $c1, 'canonical'),
            \Typecho\Db::WRITE
        );
        $fpAfterFieldUpdate = HealthAuditService::buildAuditFingerprint($this->db, $options, $now + 5);
        self::assertNotSame($fpAfterFieldInsert, $fpAfterFieldUpdate);

        // Scheduled post crossing $now cutoff produces a different fingerprint & accurate count.
        $cSched = $this->insertContent([
            'title' => '定时发布文章',
            'slug' => 'scheduled-audit-post',
            'text' => str_repeat('未来定时发布的文章用于边界校验。', 10),
            'status' => 'publish',
            'created' => $now + 60,
            'modified' => $now + 60
        ]);
        self::assertGreaterThan(0, $cSched);
        \TypechoPlugin\SEOKit\Service\PublicCache::clearAll();
        $beforePub = HealthAuditService::computeOverview($this->db, $options, $now, false, false, 100);
        $afterPub = HealthAuditService::computeOverview($this->db, $options, $now + 120, false, false, 100);
        self::assertSame(3, $beforePub['totalPublic']);
        self::assertSame(4, $afterPub['totalPublic']);
        self::assertFalse($afterPub['fromCache']);

        // Cold-start summary with zero seokit_meta rows reports all content as unscored.
        $this->db->query($this->db->delete('table.' . DatabaseMigrator::TABLE_META), \Typecho\Db::WRITE);
        \TypechoPlugin\SEOKit\Service\PublicCache::clearAll();
        $coldNoMeta = HealthAuditService::computeOverview($this->db, $options, $now, false, true, 1);
        self::assertTrue($coldNoMeta['deferred']);
        self::assertSame(3, $coldNoMeta['totalPublic']);
        self::assertSame(3, $coldNoMeta['unscored']);
        self::assertSame(0, $coldNoMeta['good']);

        \TypechoPlugin\SEOKit\Service\PublicCache::clearAll();
    }

    public function testInternalLinkRecommenderRecallsOldCornerstoneAndKeywordPostBeyond500RecentLimit(): void
    {
        $options = $this->reloadOptions();
        $now = 1767225600;

        $oldCornerCid = $this->insertContent([
            'title' => 'Kubernetes 容器网络深度排障指南',
            'slug' => 'old-k8s-network',
            'status' => 'publish',
            'created' => $now - (900 * 86400),
            'modified' => $now - (900 * 86400),
            'text' => '<!--markdown-->深入剖析 Kubernetes 网络插件与 CNI 排障。'
        ]);
        MetaRepository::upsert($this->db, 'post', $oldCornerCid, [
            'focus_kw' => 'kubernetes 网络',
            'is_cornerstone' => 1,
            'incoming_links' => 0
        ]);

        $oldKeywordOnlyCid = $this->insertContent([
            'title' => '内核可观测入门笔记',
            'slug' => 'old-ebpf-kw-only',
            'status' => 'publish',
            'created' => $now - (860 * 86400),
            'modified' => $now - (860 * 86400),
            'text' => '<!--markdown-->追踪容器 TCP 重传与延迟抖动。'
        ]);
        MetaRepository::upsert($this->db, 'post', $oldKeywordOnlyCid, [
            'focus_kw' => 'ebpf 观测',
            'is_cornerstone' => 0,
            'incoming_links' => 0
        ]);

        $oldTitleOnlyCid = $this->insertContent([
            'title' => 'ZFS 存储快照恢复实战',
            'slug' => 'old-zfs-title-only',
            'status' => 'publish',
            'created' => $now - (840 * 86400),
            'modified' => $now - (840 * 86400),
            'text' => '<!--markdown-->演练数据集快照与回滚流程。'
        ]);

        $oldUnderscoreCid = $this->insertContent([
            'title' => '框架配置详解',
            'slug' => 'old-underscore-kw',
            'status' => 'publish',
            'created' => $now - (830 * 86400),
            'modified' => $now - (830 * 86400),
            'text' => '<!--markdown-->介绍 seo_tool 参数约定。'
        ]);
        MetaRepository::upsert($this->db, 'post', $oldUnderscoreCid, [
            'focus_kw' => 'seo_tool',
            'is_cornerstone' => 0,
            'incoming_links' => 0
        ]);

        // 150 private cornerstones with incoming_links=0 must NOT displace public cornerstone (incoming_links=1).
        $privateCornerCid = 0;
        for ($p = 1; $p <= 150; $p++) {
            $priv = $this->insertContent([
                'title' => $p === 1 ? 'Kubernetes 网络内部未公开基石草稿' : '私有基石 ' . (string) $p,
                'slug' => 'priv-corner-' . (string) $p,
                'status' => 'private',
                'created' => $now - (800 * 86400),
                'modified' => $now - (800 * 86400),
                'text' => '<!--markdown-->私有基石文章绝不应被内链推荐召回。'
            ]);
            if ($p === 1) {
                $privateCornerCid = $priv;
            }
            MetaRepository::upsert($this->db, 'post', $priv, [
                'focus_kw' => $p === 1 ? 'kubernetes 网络' : '',
                'is_cornerstone' => 1,
                'incoming_links' => 0
            ]);
        }
        $publicCorner1Link = $this->insertContent([
            'title' => '分布式追踪原理与实践',
            'slug' => 'pub-corner-1link',
            'status' => 'publish',
            'created' => $now - (820 * 86400),
            'modified' => $now - (820 * 86400),
            'text' => '<!--markdown-->讲解 span 与 trace 上下文传播。'
        ]);
        MetaRepository::upsert($this->db, 'post', $publicCorner1Link, [
            'focus_kw' => 'opentelemetry',
            'is_cornerstone' => 1,
            'incoming_links' => 1
        ]);

        // Body-only match placed 270 posts back must stay inside the 500-post recent fallback.
        $bodyOnlyCid = $this->insertContent([
            'title' => '调优总结',
            'slug' => 'recent-body-match',
            'status' => 'publish',
            'created' => $now - 300,
            'modified' => $now - 300,
            'text' => '<!--markdown-->针对冷门术语的调优笔记。'
        ]);
        MetaRepository::upsert($this->db, 'post', $bodyOnlyCid, [
            'focus_kw' => 'platinum-needle',
            'is_cornerstone' => 0,
            'incoming_links' => 0
        ]);

        // Bulk insert 515 newer unrelated public posts so old posts fall outside modified DESC LIMIT 500.
        $tagA = $this->insertMeta(['name' => 'tag-a', 'slug' => 'tag-a', 'type' => 'tag']);
        $tagB = $this->insertMeta(['name' => 'tag-b', 'slug' => 'tag-b', 'type' => 'tag']);
        // Old post shares tagA & tagB with incoming_links=0 (scores higher than newer posts with incoming_links=5).
        $oldTagCid = $this->insertContent([
            'title' => '早期共享标签参考',
            'slug' => 'old-shared-tag',
            'status' => 'publish',
            'created' => $now - (810 * 86400),
            'modified' => $now - (810 * 86400),
            'text' => '<!--markdown-->旧文章共享两个标签。'
        ]);
        $this->attachMeta($oldTagCid, $tagA);
        $this->attachMeta($oldTagCid, $tagB);

        for ($i = 1; $i <= 515; $i++) {
            $newCid = $this->insertContent([
                'title' => '日常记录第 ' . (string) $i . ' 篇',
                'slug' => 'daily-note-' . (string) $i,
                'status' => 'publish',
                'created' => $now - ($i <= 270 ? $i : 600 + $i),
                'modified' => $now - ($i <= 270 ? $i : 600 + $i),
                'text' => '<!--markdown-->无关日常杂记内容。'
            ]);
            // First 100 newer posts share BOTH tagA & tagB (200 relationship rows, only 100 distinct CIDs).
            if ($i <= 100) {
                $this->attachMeta($newCid, $tagA);
                $this->attachMeta($newCid, $tagB);
                MetaRepository::upsert($this->db, 'post', $newCid, ['incoming_links' => 5]);
            }
        }
        $currentDraftCid = $this->insertContent([
            'title' => '全新草稿文章',
            'slug' => 'current-draft-tags',
            'status' => 'publish',
            'created' => $now,
            'modified' => $now,
            'text' => '<!--markdown-->正在撰写且包含 platinum-needle 术语。'
        ]);
        $this->attachMeta($currentDraftCid, $tagA);
        $this->attachMeta($currentDraftCid, $tagB);

        $cornerRecs = InternalLinkRecommender::recommend(
            $this->db,
            $options,
            [
                'cid' => 0,
                'title' => '集群 Kubernetes 网络性能评估',
                'text' => '本文围绕 kubernetes 网络 进行压测与调优。',
                'focus_kw' => 'kubernetes 网络'
            ],
            5,
            $now
        );
        self::assertNotEmpty($cornerRecs);
        self::assertSame($oldCornerCid, $cornerRecs[0]['cid']);
        self::assertNotContains($privateCornerCid, array_column($cornerRecs, 'cid'));

        // Isolated focus_kw-only match (title does not contain keyword).
        $kwRecs = InternalLinkRecommender::recommend(
            $this->db,
            $options,
            [
                'cid' => 0,
                'title' => '云原生观测体系',
                'text' => '我们采用 ebpf 观测 方案定位生产尾延迟。',
                'focus_kw' => 'ebpf 观测'
            ],
            5,
            $now
        );
        self::assertNotEmpty($kwRecs);
        self::assertSame($oldKeywordOnlyCid, $kwRecs[0]['cid']);

        // Isolated title-only match (target has empty focus_kw).
        $titleRecs = InternalLinkRecommender::recommend(
            $this->db,
            $options,
            [
                'cid' => 0,
                'title' => 'ZFS 存储备份策略',
                'text' => '探讨 ZFS 快照与异地复制。',
                'focus_kw' => 'ZFS 存储'
            ],
            5,
            $now
        );
        self::assertNotEmpty($titleRecs);
        self::assertSame($oldTitleOnlyCid, $titleRecs[0]['cid']);

        // Underscore keyword match preserves literal fragment matching.
        $usRecs = InternalLinkRecommender::recommend(
            $this->db,
            $options,
            [
                'cid' => 0,
                'title' => '自动化配置',
                'text' => '本文演示 seo_tool 的集成方法。',
                'focus_kw' => 'seo_tool'
            ],
            5,
            $now
        );
        self::assertNotEmpty($usRecs);
        self::assertSame($oldUnderscoreCid, $usRecs[0]['cid']);

        // Public cornerstone with incoming_links=1 is not displaced by 150 private cornerstones.
        $pubCornerRecs = InternalLinkRecommender::recommend(
            $this->db,
            $options,
            [
                'cid' => 0,
                'title' => '可观测性标准',
                'text' => '结合 opentelemetry 采集指标与链路。',
                'focus_kw' => ''
            ],
            5,
            $now
        );
        self::assertContains($publicCorner1Link, array_column($pubCornerRecs, 'cid'));

        // Body-only match (270 posts back) AND old shared-tag post (beyond 200 raw relationship rows) are both recalled.
        $relAndBodyRecs = InternalLinkRecommender::recommend(
            $this->db,
            $options,
            [
                'cid' => $currentDraftCid,
                'title' => '全新草稿文章',
                'text' => '正在撰写且包含 platinum-needle 术语。',
                'focus_kw' => ''
            ],
            15,
            $now
        );
        self::assertContains($bodyOnlyCid, array_column($relAndBodyRecs, 'cid'));

        $relOnlyRecs = InternalLinkRecommender::recommend(
            $this->db,
            $options,
            [
                'cid' => $currentDraftCid,
                'title' => '全新草稿文章',
                'text' => '纯标签匹配测试。',
                'focus_kw' => ''
            ],
            5,
            $now
        );
        self::assertNotEmpty($relOnlyRecs);
        self::assertSame($oldTagCid, $relOnlyRecs[0]['cid']);
    }
}
