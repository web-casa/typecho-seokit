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
 * Maintains directed internal link graph ({prefix}seokit_links) and cached incoming/outgoing counts
 * on {prefix}seokit_meta. Self-links and duplicate edges per (source, target) pair are deduplicated.
 */
final class LinkGraphService
{
    /**
     * Extract unique local link targets (path => anchor text) from Markdown or HTML content.
     *
     * @return array<string, string>
     */
    public static function extractInternalLinks(string $rawContent, TrustedUrlResolver $resolver): array
    {
        $body = (string) preg_replace('/```[\s\S]*?```/u', ' ', $rawContent);
        $links = [];

        if (preg_match_all('/(?<!!)\[([^\]]*)\]\(\s*([^)\s]+)[^)]*\)/u', $body, $md, PREG_SET_ORDER) > 0) {
            foreach ($md as $match) {
                $path = $resolver->toLocalPath((string) $match[2]);
                if ($path !== null && $path !== '/') {
                    if (!isset($links[$path])) {
                        $links[$path] = TextHelper::substr(TextHelper::collapseWhitespace((string) $match[1]), 0, 191);
                    }
                }
            }
        }

        if (preg_match_all('/<a\b[^>]*\bhref\s*=\s*["\']([^"\']+)["\'][^>]*>(.*?)<\/a>/is', $body, $html, PREG_SET_ORDER) > 0) {
            foreach ($html as $match) {
                $path = $resolver->toLocalPath((string) $match[1]);
                if ($path !== null && $path !== '/') {
                    if (!isset($links[$path])) {
                        $anchor = TextHelper::collapseWhitespace(strip_tags((string) $match[2]));
                        $links[$path] = TextHelper::substr($anchor, 0, 191);
                    }
                }
            }
        }

        return $links;
    }

    /**
     * Rebuild outgoing edges for a single source post/page and refresh counts for all affected targets.
     *
     * @param array<string, int>|null $pathToCidMap Optional precomputed path => cid map for bulk rebuilds
     */
    public static function rebuildForSource(
        Db $db,
        Options $options,
        int $sourceCid,
        string $sourceType,
        string $rawContent,
        bool $sourceIsPublished,
        ?array $pathToCidMap = null
    ): void {
        if ($sourceCid <= 0) {
            return;
        }

        $oldTargets = self::getOutgoingTargets($db, $sourceCid);

        $db->query(
            $db->delete('table.' . DatabaseMigrator::TABLE_LINKS)->where('source_cid = ?', $sourceCid),
            Db::WRITE
        );

        $newTargets = [];
        if ($sourceIsPublished) {
            $resolver = new TrustedUrlResolver($db, $options);
            $extracted = self::extractInternalLinks($rawContent, $resolver);
            if ($extracted !== []) {
                $map = $pathToCidMap ?? UrlIndexService::resolvePublicPathsToCids($db, $options, array_keys($extracted));
                $now = time();
                foreach ($extracted as $path => $anchor) {
                    if (!isset($map[$path])) {
                        continue;
                    }
                    $targetCid = $map[$path];
                    if ($targetCid <= 0 || $targetCid === $sourceCid || isset($newTargets[$targetCid])) {
                        continue;
                    }
                    $newTargets[$targetCid] = $targetCid;
                    $db->query(
                        $db->insert('table.' . DatabaseMigrator::TABLE_LINKS)->rows([
                            'source_cid' => $sourceCid,
                            'target_cid' => $targetCid,
                            'anchor_text' => $anchor,
                            'created_at' => $now
                        ]),
                        Db::WRITE
                    );
                }
            }
        }

        $metaType = $sourceType === 'page' ? 'page' : 'post';
        self::updateMetaLinkCount($db, $metaType, $sourceCid, 'outgoing_links', count($newTargets));

        $affected = array_unique(array_merge($oldTargets, array_values($newTargets)));
        foreach ($affected as $targetCid) {
            self::refreshIncomingCount($db, (int) $targetCid);
        }
    }

    /**
     * Clean all link edges involving a deleted post/page and refresh impacted targets.
     */
    public static function removeForContent(Db $db, int $cid): void
    {
        if ($cid <= 0) {
            return;
        }

        $oldTargets = self::getOutgoingTargets($db, $cid);
        $oldSources = self::getIncomingSources($db, $cid);
        $db->query(
            $db->delete('table.' . DatabaseMigrator::TABLE_LINKS)->where('source_cid = ?', $cid),
            Db::WRITE
        );
        $db->query(
            $db->delete('table.' . DatabaseMigrator::TABLE_LINKS)->where('target_cid = ?', $cid),
            Db::WRITE
        );

        foreach ($oldTargets as $targetCid) {
            self::refreshIncomingCount($db, $targetCid);
        }
        foreach ($oldSources as $sourceCid) {
            if ($sourceCid !== $cid) {
                self::refreshOutgoingCount($db, $sourceCid);
            }
        }
    }

    /**
     * Refresh outgoing link count for a single source content row.
     */
    public static function refreshOutgoingCount(Db $db, int $sourceCid): void
    {
        if ($sourceCid <= 0) {
            return;
        }

        try {
            $cntRow = $db->fetchObject(
                $db->select(['COUNT(*)' => 'cnt'])
                    ->from('table.' . DatabaseMigrator::TABLE_LINKS)
                    ->where('source_cid = ?', $sourceCid)
            );
            $count = is_object($cntRow) ? (int) $cntRow->cnt : 0;
            $contentRow = $db->fetchRow(
                $db->select('type')->from('table.contents')->where('cid = ?', $sourceCid)->limit(1)
            );
            if (!is_array($contentRow)) {
                return;
            }
            $type = (string) ($contentRow['type'] ?? 'post');
            if ($type !== 'post' && $type !== 'page') {
                return;
            }
            self::updateMetaLinkCount($db, $type, $sourceCid, 'outgoing_links', $count);
        } catch (Throwable $e) {
            // Silently degrade.
        }
    }

    /**
     * @return array<int, int>
     */
    private static function getIncomingSources(Db $db, int $targetCid): array
    {
        try {
            $rows = $db->fetchAll(
                $db->select('source_cid')
                    ->from('table.' . DatabaseMigrator::TABLE_LINKS)
                    ->where('target_cid = ?', $targetCid)
            );
            $sources = [];
            foreach ($rows as $row) {
                if (is_array($row) && isset($row['source_cid'])) {
                    $sid = (int) $row['source_cid'];
                    $sources[$sid] = $sid;
                }
            }

            return array_values($sources);
        } catch (Throwable $e) {
            return [];
        }
    }

    /**
     * Build map of normalized local path => cid for all strictly public published posts and pages.
     *
     * @return array<string, int>
     */
    public static function buildPublishedPathMap(Db $db, Options $options, ?int $now = null): array
    {
        $now = $now ?? time();
        $resolver = new TrustedUrlResolver($db, $options);
        $rows = $db->fetchAll(
            $db->select('cid', 'slug', 'created', 'type', 'status', 'password')
                ->from('table.contents')
                ->where('type IN ?', ['post', 'page'])
                ->where('status = ?', 'publish')
                ->where('created <= ?', $now)
        );

        $relRows = $db->fetchAll(
            $db->select('r.cid', 'r.mid')
                ->from('table.relationships AS r')
                ->join('table.metas AS m', 'm.mid = r.mid')
                ->where('m.type = ?', 'category')
        );
        $catsByCid = [];
        foreach ($relRows as $rel) {
            if (is_array($rel) && isset($rel['cid'], $rel['mid'])) {
                $catsByCid[(int) $rel['cid']][] = (int) $rel['mid'];
            }
        }

        $map = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !isset($row['cid'])) {
                continue;
            }
            if (!EligibilityPolicy::isStrictlyPublicContent($row, $now)) {
                continue;
            }
            $cid = (int) $row['cid'];
            $url = $resolver->contentUrl($row, $catsByCid[$cid] ?? []);
            if ($url === null) {
                continue;
            }
            $path = $resolver->toLocalPath($url);
            if ($path !== null && $path !== '/') {
                $map[$path] = $cid;
            }
        }

        return $map;
    }

    /**
     * Remove dangling internal link edges whose source or target content row no longer exists.
     */
    public static function pruneOrphanEdges(Db $db): void
    {
        try {
            $prefix = $db->getPrefix();
            $linksTable = $prefix . DatabaseMigrator::TABLE_LINKS;
            $contentsTable = $prefix . 'contents';
            $driver = DatabaseMigrator::normalizeDriver($db->getAdapterName());
            $qL = $driver === 'mysql' ? "`{$linksTable}`" : "\"{$linksTable}\"";
            $qC = $driver === 'mysql' ? "`{$contentsTable}`" : "\"{$contentsTable}\"";
            $db->query(
                "DELETE FROM {$qL} WHERE source_cid NOT IN (SELECT cid FROM {$qC}) OR target_cid NOT IN (SELECT cid FROM {$qC})",
                Db::WRITE
            );
        } catch (Throwable $e) {
            DiagnosticLogger::record('links_prune', $e->getMessage());
        }
    }

    /**
     * Refresh incoming link count for a single target content row.
     */
    public static function refreshIncomingCount(Db $db, int $targetCid): void
    {
        if ($targetCid <= 0) {
            return;
        }

        try {
            $cntRow = $db->fetchObject(
                $db->select(['COUNT(DISTINCT source_cid)' => 'cnt'])
                    ->from('table.' . DatabaseMigrator::TABLE_LINKS)
                    ->where('target_cid = ?', $targetCid)
            );
            $count = is_object($cntRow) ? (int) $cntRow->cnt : 0;

            $contentRow = $db->fetchRow(
                $db->select('type')->from('table.contents')->where('cid = ?', $targetCid)->limit(1)
            );
            if (!is_array($contentRow)) {
                return;
            }
            $type = (string) ($contentRow['type'] ?? 'post');
            if ($type !== 'post' && $type !== 'page') {
                return;
            }

            self::updateMetaLinkCount($db, $type, $targetCid, 'incoming_links', $count);
        } catch (Throwable $e) {
            // Silently degrade if table missing.
        }
    }

    /**
     * @return array<int, int>
     */
    private static function getOutgoingTargets(Db $db, int $sourceCid): array
    {
        try {
            $rows = $db->fetchAll(
                $db->select('target_cid')
                    ->from('table.' . DatabaseMigrator::TABLE_LINKS)
                    ->where('source_cid = ?', $sourceCid)
            );
            $targets = [];
            foreach ($rows as $row) {
                if (is_array($row) && isset($row['target_cid'])) {
                    $targets[] = (int) $row['target_cid'];
                }
            }

            return $targets;
        } catch (Throwable $e) {
            return [];
        }
    }

    private static function updateMetaLinkCount(Db $db, string $objectType, int $cid, string $column, int $value): void
    {
        if ($column !== 'incoming_links' && $column !== 'outgoing_links') {
            return;
        }

        $exists = $db->fetchRow(
            $db->select('id')
                ->from('table.' . DatabaseMigrator::TABLE_META)
                ->where('object_type = ? AND object_id = ?', $objectType, $cid)
                ->limit(1)
        );

        if (is_array($exists) && $exists !== []) {
            $db->query(
                $db->update('table.' . DatabaseMigrator::TABLE_META)
                    ->rows([$column => max(0, $value)])
                    ->where('object_type = ? AND object_id = ?', $objectType, $cid),
                Db::WRITE
            );
        } elseif ($value > 0) {
            $base = MetaRepository::seedFromLegacyFields($db, $objectType, $cid);
            $base[$column] = max(0, $value);
            $base['updated_at'] = time();
            $db->query(
                $db->insert('table.' . DatabaseMigrator::TABLE_META)->rows($base),
                Db::WRITE
            );
        }
    }
}
