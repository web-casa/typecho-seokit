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
 * Persistent local-path hash index ({prefix}seokit_url_index) eliminating O(N) full-table
 * scans during post/page save and internal link resolution.
 */
final class UrlIndexService
{
    public static function pathHash(string $localPath): string
    {
        return hash('sha256', TextHelper::normalizePath($localPath));
    }

    /**
     * Upsert or remove a single post/page URL index record.
     *
     * @param array<string, mixed>|null $row
     * @param array<int, int>|null $categoryMids
     */
    public static function syncOne(
        Db $db,
        Options $options,
        int $cid,
        ?array $row = null,
        ?array $categoryMids = null,
        ?int $now = null
    ): void {
        if ($cid <= 0) {
            return;
        }
        $now = $now ?? time();

        try {
            if ($row === null) {
                $fetched = $db->fetchRow(
                    $db
                        ->select('cid', 'slug', 'created', 'type', 'status', 'password')
                        ->from('table.contents')
                        ->where('cid = ?', $cid)
                        ->limit(1)
                );
                $row = is_array($fetched) && $fetched !== [] ? $fetched : null;
            }
            if ($row === null) {
                self::removeOne($db, $cid);

                return;
            }

            $type = (string) ($row['type'] ?? '');
            if ($type !== 'post' && $type !== 'page') {
                self::removeOne($db, $cid);

                return;
            }

            if ($categoryMids === null && $type === 'post') {
                $categoryMids = self::fetchCategoryMids($db, $cid);
            }

            $resolver = new TrustedUrlResolver($db, $options);
            $url = $resolver->contentUrl($row, $categoryMids ?? []);
            if ($url === null) {
                self::removeOne($db, $cid);

                return;
            }

            $localPath = $resolver->toLocalPath($url);
            if ($localPath === null || $localPath === '/') {
                self::removeOne($db, $cid);

                return;
            }

            $isPublic = EligibilityPolicy::isStrictlyPublicContent($row, $now) ? 1 : 0;
            $hash = self::pathHash($localPath);

            $existing = $db->fetchRow(
                $db
                    ->select('id')
                    ->from('table.' . DatabaseMigrator::TABLE_URL_INDEX)
                    ->where('object_type = ? AND object_id = ?', $type, $cid)
                    ->limit(1)
            );
            $payload = [
                'local_path' => TextHelper::substr($localPath, 0, 500),
                'path_hash' => $hash,
                'is_public' => $isPublic,
                'updated_at' => $now
            ];

            if (is_array($existing) && $existing !== []) {
                $db->query(
                    $db
                        ->update('table.' . DatabaseMigrator::TABLE_URL_INDEX)
                        ->rows($payload)
                        ->where('object_type = ? AND object_id = ?', $type, $cid),
                    Db::WRITE
                );
            } else {
                $insertPayload = $payload;
                $insertPayload['object_type'] = $type;
                $insertPayload['object_id'] = $cid;
                try {
                    $db->query(
                        $db->insert('table.' . DatabaseMigrator::TABLE_URL_INDEX)->rows($insertPayload),
                        Db::WRITE
                    );
                } catch (Throwable $e) {
                    // Retry as update if a concurrent save inserted the unique (object_type, object_id) row first.
                    $db->query(
                        $db
                            ->update('table.' . DatabaseMigrator::TABLE_URL_INDEX)
                            ->rows($payload)
                            ->where('object_type = ? AND object_id = ?', $type, $cid),
                        Db::WRITE
                    );
                }
            }
        } catch (Throwable $e) {
            DiagnosticLogger::record('url_index_sync', $e->getMessage(), $cid);
        }
    }

    public static function removeOne(Db $db, int $cid): void
    {
        if ($cid <= 0) {
            return;
        }
        try {
            $db->query(
                $db
                    ->delete('table.' . DatabaseMigrator::TABLE_URL_INDEX)
                    ->where('object_id = ?', $cid)
                    ->where('object_type IN ?', ['post', 'page']),
                Db::WRITE
            );
        } catch (Throwable $e) {
            DiagnosticLogger::record('url_index_remove', $e->getMessage(), $cid);
        }
    }

    /**
     * Incrementally rebuild URL index rows using a cid cursor (reads metadata only, never post body).
     *
     * @return array{processed: int, lastCid: int, done: bool}
     */
    public static function rebuildChunk(
        Db $db,
        Options $options,
        int $afterCid = 0,
        int $limit = 200,
        ?int $now = null
    ): array {
        $now = $now ?? time();
        $limit = max(1, min(1000, $limit));

        $rows = $db->fetchAll(
            $db
                ->select('cid', 'slug', 'created', 'type', 'status', 'password')
                ->from('table.contents')
                ->where('type IN ?', ['post', 'page'])
                ->where('cid > ?', max(0, $afterCid))
                ->order('cid', Db::SORT_ASC)
                ->limit($limit)
        );

        if ($rows === []) {
            return ['processed' => 0, 'lastCid' => $afterCid, 'done' => true];
        }

        $cids = [];
        foreach ($rows as $row) {
            if (is_array($row) && isset($row['cid'])) {
                $cids[] = (int) $row['cid'];
            }
        }

        $catsByCid = [];
        if ($cids !== []) {
            $relRows = $db->fetchAll(
                $db
                    ->select('r.cid', 'r.mid')
                    ->from('table.relationships AS r')
                    ->join('table.metas AS m', 'm.mid = r.mid')
                    ->where('m.type = ?', 'category')
                    ->where('r.cid IN ?', $cids)
            );
            foreach ($relRows as $rel) {
                if (is_array($rel) && isset($rel['cid'], $rel['mid'])) {
                    $catsByCid[(int) $rel['cid']][] = (int) $rel['mid'];
                }
            }
        }

        $lastCid = $afterCid;
        $processed = 0;
        foreach ($rows as $row) {
            if (!is_array($row) || !isset($row['cid'])) {
                continue;
            }
            $cid = (int) $row['cid'];
            self::syncOne($db, $options, $cid, $row, $catsByCid[$cid] ?? [], $now);
            $lastCid = $cid;
            $processed++;
        }

        return [
            'processed' => $processed,
            'lastCid' => $lastCid,
            'done' => count($rows) < $limit
        ];
    }

    /**
     * Resolve a set of normalized local paths to strictly public content CIDs via O(1) path_hash lookups.
     *
     * @param array<int, string> $localPaths
     * @return array<string, int> normalizedPath => cid
     */
    public static function resolvePublicPathsToCids(
        Db $db,
        Options $options,
        array $localPaths,
        ?int $now = null
    ): array {
        $now = $now ?? time();
        $hashToPath = [];
        foreach ($localPaths as $rawPath) {
            $norm = TextHelper::normalizePath($rawPath);
            if ($norm === '/') {
                continue;
            }
            $hashToPath[self::pathHash($norm)] = $norm;
        }
        if ($hashToPath === []) {
            return [];
        }

        DatabaseMigrator::ensureSchemaCurrent($db);
        self::warmIfEmpty($db, $options, $now);

        $map = [];
        $hashes = array_keys($hashToPath);
        foreach (array_chunk($hashes, 100) as $chunk) {
            try {
                $rows = $db->fetchAll(
                    $db
                        ->select(
                            'u.path_hash',
                            'u.local_path',
                            'c.cid',
                            'c.type',
                            'c.status',
                            'c.created',
                            'c.password'
                        )
                        ->from('table.' . DatabaseMigrator::TABLE_URL_INDEX . ' AS u')
                        ->join('table.contents AS c', 'c.cid = u.object_id AND c.type = u.object_type', Db::INNER_JOIN)
                        ->where('u.path_hash IN ?', $chunk)
                );
                foreach ($rows as $row) {
                    if (!is_array($row) || !isset($row['path_hash'], $row['cid'])) {
                        continue;
                    }
                    if (!EligibilityPolicy::isStrictlyPublicContent($row, $now)) {
                        continue;
                    }
                    $h = (string) $row['path_hash'];
                    if (isset($hashToPath[$h])) {
                        $map[$hashToPath[$h]] = (int) $row['cid'];
                    }
                }
            } catch (Throwable $e) {
                DiagnosticLogger::record('url_index_lookup', $e->getMessage());
            }
        }

        return $map;
    }

    /**
     * Bounded auto-warmup if URL index table is empty while published contents exist (e.g., right after upgrade).
     */
    private static function warmIfEmpty(Db $db, Options $options, int $now): void
    {
        try {
            $pubObj = $db->fetchObject(
                $db
                    ->select(['COUNT(*)' => 'cnt'])
                    ->from('table.contents')
                    ->where('type IN ?', ['post', 'page'])
                    ->where('status = ?', 'publish')
            );
            $pubCount = is_object($pubObj) ? (int) $pubObj->cnt : 0;
            if ($pubCount <= 0) {
                return;
            }
            $idxObj = $db->fetchObject($db->select(['COUNT(*)' => 'cnt'])->from('table.'
            . DatabaseMigrator::TABLE_URL_INDEX));
            $idxCount = is_object($idxObj) ? (int) $idxObj->cnt : 0;
            if ($idxCount >= $pubCount) {
                return;
            }

            $cursor = 0;
            if ($idxCount > 0) {
                $maxObj = $db->fetchObject($db->select(['MAX(object_id)' => 'max_id'])->from('table.'
                . DatabaseMigrator::TABLE_URL_INDEX)->where('object_type IN ?', ['post', 'page']));
                $cursor = is_object($maxObj) ? max(0, (int) $maxObj->max_id) : 0;
            }

            // Advance in bounded 200-row chunks (up to 5 chunks = 1000 rows per call) so sites <=1000
            // finish completely in one pass and larger sites resume incrementally without permanent gaps.
            for ($step = 0; $step < 5; $step++) {
                $res = self::rebuildChunk($db, $options, $cursor, 200, $now);
                $cursor = $res['lastCid'];
                if ($res['done'] || $res['processed'] === 0) {
                    break;
                }
            }
        } catch (Throwable $e) {
            DiagnosticLogger::record('url_index_warm', $e->getMessage());
        }
    }

    /**
     * @return array<int, int>
     */
    private static function fetchCategoryMids(Db $db, int $cid): array
    {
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
    }
}
