<?php

declare(strict_types=1);

namespace TypechoPlugin\SEOKit\Tests\Db;

use TypechoPlugin\SEOKit\Service\BackupRestoreService;
use TypechoPlugin\SEOKit\Service\ContentLifecycle;
use TypechoPlugin\SEOKit\Service\LinkGraphService;
use TypechoPlugin\SEOKit\Service\MetaRepository;
use TypechoPlugin\SEOKit\Service\RedirectManager;
use TypechoPlugin\SEOKit\Tests\TestCase\TypechoSqliteTestCase;

final class LinkGraphAndRedirectTest extends TypechoSqliteTestCase
{
    public function testInternalLinkGraphCountsAndCleanup(): void
    {
        $options = $this->reloadOptions();
        $cidTarget = $this->insertContent([
            'title' => '目标文章',
            'slug' => 'target',
            'text' => '<!--markdown-->目标正文'
        ]);
        $cidSource = $this->insertContent([
            'title' => '来源文章',
            'slug' => 'source',
            'text' => sprintf(
                '<!--markdown-->请查看 [目标](/archives/%d/) 和 [重复链接](/archives/%d/) 以及自链 [自身](/archives/%d/)',
                $cidTarget,
                $cidTarget,
                999
            )
        ]);

        LinkGraphService::rebuildForSource(
            $this->db,
            $options,
            $cidSource,
            'post',
            sprintf(
                '<!--markdown-->[目标](/archives/%d/) [重复](/archives/%d/) [自链](/archives/%d/)',
                $cidTarget,
                $cidTarget,
                $cidSource
            ),
            true
        );

        $srcMeta = MetaRepository::find($this->db, 'post', $cidSource);
        $tgtMeta = MetaRepository::find($this->db, 'post', $cidTarget);
        self::assertNotNull($srcMeta);
        self::assertNotNull($tgtMeta);
        self::assertSame(1, $srcMeta['outgoing_links']);
        self::assertSame(1, $tgtMeta['incoming_links']);

        // Removing source must refresh target incoming_links back to 0.
        LinkGraphService::removeForContent($this->db, $cidSource);
        $tgtAfter = MetaRepository::find($this->db, 'post', $cidTarget);
        self::assertNotNull($tgtAfter);
        self::assertSame(0, $tgtAfter['incoming_links']);

        // Regression [P2-3]: deleting target must refresh source outgoing_links back to 0.
        LinkGraphService::rebuildForSource(
            $this->db,
            $options,
            $cidSource,
            'post',
            sprintf('<!--markdown-->[目标](/archives/%d/)', $cidTarget),
            true
        );
        LinkGraphService::removeForContent($this->db, $cidTarget);
        $srcAfter = MetaRepository::find($this->db, 'post', $cidSource);
        self::assertNotNull($srcAfter);
        self::assertSame(0, $srcAfter['outgoing_links']);
    }

    public function testRedirectChainFlatteningCycleBreakAndSegmentBoundary(): void
    {
        $r1 = RedirectManager::saveRule($this->db, '/a', 'exact', '/b', 301);
        self::assertTrue($r1['ok']);
        $r2 = RedirectManager::saveRule($this->db, '/b', 'exact', '/c', 301);
        self::assertTrue($r2['ok']);

        // /a must now flatten directly to /c.
        $mA = RedirectManager::matchRule($this->db, '/a');
        self::assertNotNull($mA);
        self::assertSame('/c', $mA['target_url']);

        // Adding /c -> /a detects cycle and rejects cleanly.
        $cycle = RedirectManager::saveRule($this->db, '/c', 'exact', '/a', 301);
        self::assertFalse($cycle['ok']);

        // Protected endpoints must never be redirected.
        self::assertFalse(RedirectManager::saveRule($this->db, '/admin/login.php', 'exact', '/x', 301)['ok']);
        self::assertFalse(RedirectManager::saveRule($this->db, '/action/seokit-admin', 'exact', '/x', 301)['ok']);

        // Prefix rule respects path-segment boundary: /old matches /old and /old/sub, never /older.
        $prefixRule = RedirectManager::saveRule($this->db, '/old', 'prefix', '/new', 301);
        self::assertTrue($prefixRule['ok']);
        self::assertNotNull(RedirectManager::matchRule($this->db, '/old'));
        $prefixMatch = RedirectManager::matchRule($this->db, '/old/post');
        self::assertNotNull($prefixMatch);
        self::assertSame('/new/post', RedirectManager::resolveMatchedTarget($prefixMatch, '/old/post'));
        self::assertSame('/new', RedirectManager::resolveMatchedTarget($prefixMatch, '/old'));
        self::assertNull(RedirectManager::matchRule($this->db, '/older'));

        // Cross-rule redirect loop & self-nested prefix growth must be rejected.
        self::assertFalse(RedirectManager::saveRule($this->db, '/new/post', 'exact', '/old/post', 301)['ok']);
        self::assertFalse(RedirectManager::saveRule($this->db, '/old', 'prefix', '/old/sub', 301)['ok']);
        self::assertFalse(RedirectManager::saveRule($this->db, '/new', 'prefix', '/old/sub', 301)['ok']);

        // Terminal 410 rule breaks potential cycle and must NOT be rejected falsely.
        self::assertTrue(RedirectManager::saveRule($this->db, '/term-old', 'prefix', '/term-new', 301)['ok']);
        self::assertTrue(RedirectManager::saveRule($this->db, '/term-old', 'exact', '', 410)['ok']);
        self::assertTrue(RedirectManager::saveRule($this->db, '/term-new', 'exact', '/term-old', 301)['ok']);

        // Query-string prefix target keeps its query string and avoids suffix concatenation.
        self::assertTrue(RedirectManager::saveRule($this->db, '/qs-old', 'prefix', '/qs-new?lang=zh', 301)['ok']);
        $qsMatch = RedirectManager::matchRule($this->db, '/qs-old/post-1');
        self::assertNotNull($qsMatch);
        self::assertSame('/qs-new?lang=zh', RedirectManager::resolveMatchedTarget($qsMatch, '/qs-old/post-1'));

        // File-targeted prefix rule keeps fixed destination (no suffix appended).
        self::assertTrue(RedirectManager::saveRule($this->db, '/legacy', 'prefix', '/archive.html', 301)['ok']);
        $fileMatch = RedirectManager::matchRule($this->db, '/legacy/item-1');
        self::assertNotNull($fileMatch);
        self::assertSame('/archive.html', RedirectManager::resolveMatchedTarget($fileMatch, '/legacy/item-1'));

        // Redirecting to '/' emits Google Soft 404 warning notice.
        $homeRule = RedirectManager::saveRule($this->db, '/gone-to-home', 'exact', '/', 301);
        self::assertTrue($homeRule['ok']);
        self::assertArrayHasKey('warning', $homeRule);
        self::assertStringContainsString('Soft 404', $homeRule['warning']);

        // Slug rename auto-301 via ContentLifecycle, then revert A -> B -> A (regression [P1-1]).
        $pageCid = $this->insertContent([
            'title' => '关于页',
            'slug' => 'about-old',
            'type' => 'page',
            'status' => 'publish'
        ]);
        ContentLifecycle::onBeforeWrite([], (object) ['cid' => $pageCid]);
        $this->db->query(
            $this->db->update('table.contents')->rows(['slug' => 'about-new'])->where('cid = ?', $pageCid)
        );
        ContentLifecycle::onFinishPublish([], (object) ['cid' => $pageCid]);
        $autoRedir = RedirectManager::matchRule($this->db, '/about-old.html');
        self::assertNotNull($autoRedir);
        self::assertSame('/about-new.html', $autoRedir['target_url']);
        self::assertSame(301, (int) $autoRedir['status_code']);

        // Revert slug back to about-old: old rule about-old -> about-new MUST be removed, and about-new -> about-old created!
        ContentLifecycle::onBeforeWrite([], (object) ['cid' => $pageCid]);
        $this->db->query(
            $this->db->update('table.contents')->rows(['slug' => 'about-old'])->where('cid = ?', $pageCid)
        );
        ContentLifecycle::onFinishPublish([], (object) ['cid' => $pageCid]);
        self::assertNull(RedirectManager::matchRule($this->db, '/about-old.html'));
        $revertedRedir = RedirectManager::matchRule($this->db, '/about-new.html');
        self::assertNotNull($revertedRedir);
        self::assertSame('/about-old.html', $revertedRedir['target_url']);
    }

    public function test404LogStripsQueryAndEnforcesCap(): void
    {
        for ($i = 1; $i <= 15; $i++) {
            RedirectManager::log404(
                $this->db,
                '/missing-' . $i . '?secret_token=xyz',
                'https://ref.example/?email=a@b.com',
                'Bot',
                10
            );
        }
        $rows = $this->db->fetchAll($this->db->select()->from('table.seokit_404_logs'));
        self::assertCount(10, $rows);
        foreach ($rows as $row) {
            self::assertStringNotContainsString('secret_token', (string) $row['request_path']);
            self::assertStringNotContainsString('email=', (string) $row['referer']);
        }
    }

    public function testRedirectReasonPhrasesCoverAllSupportedCodes(): void
    {
        self::assertSame('Moved Permanently', RedirectManager::redirectReason(301));
        self::assertSame('Found', RedirectManager::redirectReason(302));
        self::assertSame('Temporary Redirect', RedirectManager::redirectReason(307));
        self::assertSame('Permanent Redirect', RedirectManager::redirectReason(308));
        self::assertSame('Gone', RedirectManager::redirectReason(410));
        self::assertSame('Unavailable For Legal Reasons', RedirectManager::redirectReason(451));
    }

    public function testOverlappingPrefixCycleQueryFlatteningAndBackupReplaceCycleGuard(): void
    {
        // Overlapping prefix + prefix cycle: /b/x -> /a/x and /a -> /b must be rejected.
        self::assertTrue(RedirectManager::saveRule($this->db, '/b/x', 'prefix', '/a/x', 301)['ok']);
        $overlapLoop = RedirectManager::saveRule($this->db, '/a', 'prefix', '/b', 301);
        self::assertFalse($overlapLoop['ok']);

        // Exact chain flattening must preserve target ?query#fragment.
        self::assertTrue(RedirectManager::saveRule($this->db, '/chain-c', 'exact', '/chain-d?lang=zh#top', 301)['ok']);
        self::assertTrue(RedirectManager::saveRule($this->db, '/chain-e', 'exact', '/chain-c', 301)['ok']);
        $flattened = RedirectManager::matchRule($this->db, '/chain-e');
        self::assertNotNull($flattened);
        self::assertSame('/chain-d?lang=zh#top', $flattened['target_url']);

        // Full backup import in replace mode must reject cyclic redirects instead of writing them blindly.
        $cyclicBackup = json_encode([
            'format' => BackupRestoreService::BACKUP_FORMAT,
            'version' => '1.2.1',
            'redirects' => [
                [
                    'source_path' => '/loop-a',
                    'match_type' => 'exact',
                    'target_url' => '/loop-b',
                    'status_code' => 301,
                    'enabled' => 1
                ],
                [
                    'source_path' => '/loop-b',
                    'match_type' => 'exact',
                    'target_url' => '/loop-a',
                    'status_code' => 301,
                    'enabled' => 1
                ]
            ]
        ]);
        self::assertIsString($cyclicBackup);
        $importRes = BackupRestoreService::importFullBackup($this->db, $cyclicBackup, 'replace');
        self::assertTrue($importRes['ok']);
        $ruleA = RedirectManager::matchRule($this->db, '/loop-a');
        $ruleB = RedirectManager::matchRule($this->db, '/loop-b');
        self::assertFalse($ruleA !== null && $ruleB !== null);

        // Dual-slot undo snapshot: scoped bulk snapshot must not overwrite underlying global backup snapshot.
        $cid = $this->insertContent(['title' => '双槽快照文章', 'slug' => 'dual-slot']);
        $scopedRes = BackupRestoreService::saveUndoSnapshot($this->db, '批量编辑', [
            ['object_type' => 'post', 'object_id' => $cid]
        ]);
        self::assertTrue($scopedRes['ok']);
        $info1 = BackupRestoreService::getUndoSnapshotInfo();
        self::assertNotNull($info1);
        self::assertSame('批量编辑', $info1['reason']);
        $rb1 = BackupRestoreService::rollbackUndoSnapshot($this->db);
        self::assertTrue($rb1['ok']);
        // After consuming scoped snapshot, global backup snapshot remains available!
        $info2 = BackupRestoreService::getUndoSnapshotInfo();
        self::assertNotNull($info2);
        self::assertTrue($info2['hasRedirects']);
        BackupRestoreService::clearUndoSnapshot();
        self::assertNull(BackupRestoreService::getUndoSnapshotInfo());
    }
}
