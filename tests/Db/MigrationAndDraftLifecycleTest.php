<?php

declare(strict_types=1);

namespace TypechoPlugin\SEOKit\Tests\Db;

use TypechoPlugin\SEOKit\Service\ContentLifecycle;
use TypechoPlugin\SEOKit\Service\DatabaseMigrator;
use TypechoPlugin\SEOKit\Service\MetaRepository;
use TypechoPlugin\SEOKit\Tests\TestCase\TypechoSqliteTestCase;

final class MigrationAndDraftLifecycleTest extends TypechoSqliteTestCase
{
    public function testCrossDbDdlGenerationAndIdempotentSqliteMigration(): void
    {
        foreach (['mysql', 'pgsql', 'sqlite'] as $driver) {
            $sqls = DatabaseMigrator::buildCreateStatements($driver, 'typecho_');
            self::assertNotEmpty($sqls);
            $joined = implode("\n", $sqls);
            self::assertStringContainsString('seokit_meta', $joined);
            self::assertStringContainsString('path_hash', $joined);
            self::assertStringNotContainsString('MYISAM', strtoupper($joined));
        }

        // Running migrate twice must be 100% idempotent.
        DatabaseMigrator::migrate($this->db);
        self::assertTrue(DatabaseMigrator::tablesExist($this->db));
    }

    public function testDraftRevisionSaveDoesNotMutatePublishedSeoMeta(): void
    {
        $postCid = $this->insertContent([
            'title' => '已发布文章',
            'slug' => 'live-post',
            'type' => 'post',
            'status' => 'publish'
        ]);
        MetaRepository::upsert($this->db, 'post', $postCid, [
            'focus_kw' => 'live-keyword',
            'seo_title' => '线上正式标题',
            'robots_noindex' => 0
        ]);

        // Simulate Typecho 1.3 revision row (and 1.2.1 post_draft row)
        $revisionCid = $this->insertContent([
            'title' => '修订草稿',
            'slug' => null,
            'type' => version_compare(\Typecho\Common::VERSION, '1.3.0', '>=') ? 'revision' : 'post_draft',
            'status' => 'publish',
            'parent' => $postCid
        ]);

        $widget = (object) ['cid' => $postCid];
        $_POST['seokit'] = [
            '_present' => '1',
            'focus_kw' => 'draft-keyword',
            'seo_title' => '未发布修订标题',
            'robots_noindex' => '1'
        ];
        ContentLifecycle::onFinishSave([], $widget);

        // Live published SEO meta MUST stay untouched!
        $liveMeta = MetaRepository::find($this->db, 'post', $postCid);
        self::assertNotNull($liveMeta);
        self::assertSame('线上正式标题', $liveMeta['seo_title']);
        self::assertSame(0, $liveMeta['robots_noindex']);

        // Editor MUST prefer revision draft meta.
        $loaded = MetaRepository::loadForEditor($this->db, 'post', $postCid);
        self::assertTrue($loaded['isFromDraft']);
        self::assertSame($revisionCid, $loaded['draftCid']);
        self::assertSame('未发布修订标题', $loaded['meta']['seo_title']);

        // Publishing without seokit[_present] MUST preserve live meta.
        unset($_POST['seokit']);
        ContentLifecycle::onFinishPublish([], $widget);
        $afterNoPayload = MetaRepository::find($this->db, 'post', $postCid);
        self::assertNotNull($afterNoPayload);
        self::assertSame('线上正式标题', $afterNoPayload['seo_title']);

        // Delete revision row and verify orphan cleanup.
        $this->db->query($this->db->delete('table.contents')->where('cid = ?', $revisionCid));
        $pruned = MetaRepository::pruneOrphanDrafts($this->db);
        self::assertSame(1, $pruned);
        $afterDelete = MetaRepository::loadForEditor($this->db, 'post', $postCid);
        self::assertFalse($afterDelete['isFromDraft']);
        self::assertSame('线上正式标题', $afterDelete['meta']['seo_title']);
    }

    public function testLivePublishSyncsSharedCustomFields(): void
    {
        $postCid = $this->insertContent([
            'title' => '共享字段同步测试',
            'slug' => 'sync-test',
            'type' => 'post',
            'status' => 'publish'
        ]);
        $_POST['seokit'] = [
            '_present' => '1',
            'canonical_url' => 'https://example.com/canonical-target',
            'robots_noindex' => '1',
            'sitemap_exclude' => '1',
            'og_image' => 'https://example.com/cover.jpg'
        ];
        ContentLifecycle::onFinishPublish([], (object) ['cid' => $postCid]);

        $fields = MetaRepository::loadContentFields($this->db, $postCid);
        self::assertSame('https://example.com/canonical-target', $fields['canonical']);
        self::assertSame('1', $fields['noindex']);
        self::assertSame('1', $fields['sitemap_exclude']);
        self::assertSame('https://example.com/cover.jpg', $fields['og_image']);

        // Regression: unchecking robots_nofollow/noarchive/nosnippet submits hidden '0' and clears persisted '1'.
        MetaRepository::upsert($this->db, 'post', $postCid, [
            'robots_nofollow' => 1,
            'robots_noarchive' => 1,
            'robots_nosnippet' => 1
        ]);
        $_POST['seokit'] = [
            '_present' => '1',
            'robots_nofollow' => '0',
            'robots_noarchive' => '0',
            'robots_nosnippet' => '0'
        ];
        ContentLifecycle::onFinishPublish([], (object) ['cid' => $postCid]);
        $cleared = MetaRepository::find($this->db, 'post', $postCid);
        self::assertNotNull($cleared);
        self::assertSame(0, $cleared['robots_nofollow']);
        self::assertSame(0, $cleared['robots_noarchive']);
        self::assertSame(0, $cleared['robots_nosnippet']);
    }

    public function testAllConfigDefaultsAreRegisteredInPluginForm(): void
    {
        $form = new \Typecho\Widget\Helper\Form();
        ob_start();
        try {
            \TypechoPlugin\SEOKit\Plugin::config($form);
        } finally {
            ob_end_clean();
        }

        $inputs = $form->getInputs();
        $missing = [];
        foreach (array_keys(\TypechoPlugin\SEOKit\Service\ConfigManager::defaults()) as $key) {
            if (!array_key_exists($key, $inputs)) {
                $missing[] = $key;
            }
        }

        self::assertSame(
            [],
            $missing,
            'ConfigManager::defaults() keys missing from Plugin::config(): ' . implode(', ', $missing)
        );
    }
}
