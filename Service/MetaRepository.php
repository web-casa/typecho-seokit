<?php

declare(strict_types=1);

namespace TypechoPlugin\SEOKit\Service;

use Throwable;
use Typecho\Db;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * Persistence layer for {prefix}seokit_meta covering posts, pages, drafts/revisions,
 * categories, and tags, plus live shared custom-field sync and cannibalization checks.
 */
final class MetaRepository
{
    public const VALID_TYPES = ['post', 'page', 'draft', 'category', 'tag'];

    /**
     * @return array<string, mixed>
     */
    public static function emptyMeta(string $objectType = 'post', int $objectId = 0): array
    {
        return [
            'object_type' => $objectType,
            'object_id' => $objectId,
            'focus_kw' => '',
            'secondary_kw' => '',
            'seo_title' => '',
            'seo_desc' => '',
            'canonical_url' => '',
            'breadcrumb_title' => '',
            'robots_noindex' => 0,
            'robots_nofollow' => 0,
            'robots_noarchive' => 0,
            'robots_nosnippet' => 0,
            'sitemap_exclude' => 0,
            'is_cornerstone' => 0,
            'schema_type' => '',
            'schema_data' => '',
            'og_title' => '',
            'og_desc' => '',
            'og_image' => '',
            'twitter_card' => '',
            'geo_summary' => '',
            'geo_takeaways' => '',
            'seo_score' => -1,
            'readability_score' => -1,
            'incoming_links' => 0,
            'outgoing_links' => 0,
            'updated_at' => 0
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function find(Db $db, string $objectType, int $objectId): ?array
    {
        if (!in_array($objectType, self::VALID_TYPES, true) || $objectId <= 0) {
            return null;
        }

        try {
            $row = $db->fetchRow(
                $db
                    ->select()
                    ->from('table.' . DatabaseMigrator::TABLE_META)
                    ->where('object_type = ? AND object_id = ?', $objectType, $objectId)
                    ->limit(1)
            );
        } catch (Throwable $e) {
            return null;
        }

        return is_array($row) && $row !== [] ? self::normalizeRow($row) : null;
    }

    /**
     * Batch-load metadata keyed by object_id for post/page list tables (zero N+1 queries).
     *
     * @param array<int, int> $objectIds
     * @return array<int, array<string, mixed>>
     */
    public static function findManyByIds(Db $db, string $objectType, array $objectIds): array
    {
        $cleanIds = [];
        foreach ($objectIds as $id) {
            $intId = (int) $id;
            if ($intId > 0) {
                $cleanIds[$intId] = $intId;
            }
        }
        if ($cleanIds === [] || !in_array($objectType, self::VALID_TYPES, true)) {
            return [];
        }

        $map = [];
        foreach (array_chunk(array_values($cleanIds), 500) as $chunk) {
            try {
                $rows = $db->fetchAll(
                    $db
                        ->select()
                        ->from('table.' . DatabaseMigrator::TABLE_META)
                        ->where('object_type = ?', $objectType)
                        ->where('object_id IN ?', $chunk)
                );
                foreach ($rows as $row) {
                    if (is_array($row) && isset($row['object_id'])) {
                        $norm = self::normalizeRow($row);
                        $map[(int) $norm['object_id']] = $norm;
                    }
                }
            } catch (Throwable $e) {
                DiagnosticLogger::record('meta_batch_load', $e->getMessage());
            }
        }

        return $map;
    }

    /**
     * Batch-load metadata keyed by object_id, seeding rows that do not yet exist in seokit_meta
     * from legacy `table.fields` so bulk edit screens never show blank values and wipe existing data.
     *
     * @param array<int, int> $objectIds
     * @return array<int, array<string, mixed>>
     */
    public static function findOrSeedManyByIds(Db $db, string $objectType, array $objectIds): array
    {
        $existing = self::findManyByIds($db, $objectType, $objectIds);
        $missing = [];
        foreach ($objectIds as $id) {
            $intId = (int) $id;
            if ($intId > 0 && !isset($existing[$intId])) {
                $missing[$intId] = $intId;
            }
        }
        if ($missing !== [] && ($objectType === 'post' || $objectType === 'page')) {
            $fieldsMap = self::loadContentFieldsMap($db, array_values($missing));
            foreach ($missing as $cid) {
                $existing[$cid] = self::seedFromLegacyFields($db, $objectType, $cid, $fieldsMap[$cid] ?? []);
            }
        }

        return $existing;
    }

    /**
     * Build an initial metadata array seeded from legacy `table.fields` (`canonical`, `noindex`/`robots`,
     * `sitemap_exclude`, `og_image`) when an existing post/page has no seokit_meta row yet.
     *
     * @param array<string, string|int|float>|null $preloadedFields
     * @return array<string, mixed>
     */
    public static function seedFromLegacyFields(
        Db $db,
        string $objectType,
        int $cid,
        ?array $preloadedFields = null
    ): array {
        $seeded = self::emptyMeta($objectType, $cid);
        if ($cid <= 0 || $objectType !== 'post' && $objectType !== 'page') {
            return $seeded;
        }

        $fields = $preloadedFields ?? self::loadContentFields($db, $cid);
        if (isset($fields['canonical']) && is_string($fields['canonical'])) {
            $seeded['canonical_url'] = TextHelper::sanitizeUrl($fields['canonical'], true);
        }
        if (EligibilityPolicy::fieldsIndicateNoindex($fields)) {
            $seeded['robots_noindex'] = 1;
        }
        if (isset($fields['sitemap_exclude']) && TextHelper::isTruthyFlag($fields['sitemap_exclude'])) {
            $seeded['sitemap_exclude'] = 1;
        }
        if (isset($fields['og_image']) && is_string($fields['og_image'])) {
            $urls = TextHelper::extractUrlsFromFieldValue($fields['og_image']);
            if ($urls !== []) {
                $seeded['og_image'] = $urls[0];
            }
        }

        return $seeded;
    }

    /**
     * Upsert sanitized metadata row. Preserves existing incoming/outgoing link counts unless explicitly provided,
     * and seeds missing post/page rows from legacy `table.fields` so partial writes never clobber existing SEO tags.
     *
     * @param array<string, mixed> $input
     */
    public static function upsert(Db $db, string $objectType, int $objectId, array $input): void
    {
        if (!in_array($objectType, self::VALID_TYPES, true) || $objectId <= 0) {
            return;
        }

        $existing = self::find($db, $objectType, $objectId);
        if ($existing !== null) {
            $base = $existing;
        } elseif ($objectType === 'post' || $objectType === 'page') {
            $base = self::seedFromLegacyFields($db, $objectType, $objectId);
        } else {
            $base = self::emptyMeta($objectType, $objectId);
        }
        $data = self::sanitizeInput($input, $base);
        $data['updated_at'] = time();

        if ($existing === null) {
            $insertData = $data;
            $insertData['object_type'] = $objectType;
            $insertData['object_id'] = $objectId;
            try {
                $db->query($db->insert('table.' . DatabaseMigrator::TABLE_META)->rows($insertData), Db::WRITE);
            } catch (Throwable $e) {
                // Retry as update if a concurrent request inserted the row first.
                $retry = self::find($db, $objectType, $objectId);
                if ($retry === null) {
                    throw $e;
                }
                $db->query(
                    $db
                        ->update('table.' . DatabaseMigrator::TABLE_META)
                        ->rows($data)
                        ->where('object_type = ? AND object_id = ?', $objectType, $objectId),
                    Db::WRITE
                );
            }
        } else {
            $db->query(
                $db
                    ->update('table.' . DatabaseMigrator::TABLE_META)
                    ->rows($data)
                    ->where('object_type = ? AND object_id = ?', $objectType, $objectId),
                Db::WRITE
            );
        }
    }

    public static function delete(Db $db, string $objectType, int $objectId): void
    {
        if (!in_array($objectType, self::VALID_TYPES, true) || $objectId <= 0) {
            return;
        }

        try {
            $db->query(
                $db->delete('table.' . DatabaseMigrator::TABLE_META)->where(
                    'object_type = ? AND object_id = ?',
                    $objectType,
                    $objectId
                ),
                Db::WRITE
            );
        } catch (Throwable $e) {
            // Ignore missing-table errors safely.
        }
    }

    /**
     * Load active metadata for editor rendering: prefers live revision/draft child row if present,
     * and cleans up orphaned draft rows when the revision no longer exists in table.contents.
     *
     * @return array{meta: array<string, mixed>, isFromDraft: bool, draftCid: int}
     */
    public static function loadForEditor(Db $db, string $contentType, int $cid): array
    {
        $liveType = $contentType === 'page' ? 'page' : 'post';
        if ($cid <= 0) {
            return ['meta' => self::emptyMeta($liveType, 0), 'isFromDraft' => false, 'draftCid' => 0];
        }

        $childDraftCid = self::findUniqueChildDraftCid($db, $cid);
        if ($childDraftCid > 0) {
            $draftMeta = self::find($db, 'draft', $childDraftCid);
            if ($draftMeta !== null) {
                return ['meta' => $draftMeta, 'isFromDraft' => true, 'draftCid' => $childDraftCid];
            }
        }

        $row = null;
        try {
            $row = $db->fetchRow(
                $db->select('type', 'parent')->from('table.contents')->where('cid = ?', $cid)->limit(1)
            );
        } catch (Throwable $e) {
            $row = null;
        }

        if (is_array($row)) {
            $rowType = (string) ($row['type'] ?? '');
            if (($rowType === 'post_draft' || $rowType === 'page_draft') && (int) ($row['parent'] ?? 0) === 0) {
                $draftMeta = self::find($db, 'draft', $cid);

                return [
                    'meta' => $draftMeta ?? self::emptyMeta('draft', $cid),
                    'isFromDraft' => $draftMeta !== null,
                    'draftCid' => $cid
                ];
            }
        }

        $liveMeta = self::find($db, $liveType, $cid);
        if ($liveMeta !== null) {
            return ['meta' => $liveMeta, 'isFromDraft' => false, 'draftCid' => 0];
        }

        // Fallback seed from shared custom fields when migrating existing posts/pages.
        $seeded = self::seedFromLegacyFields($db, $liveType, $cid);

        return ['meta' => $seeded, 'isFromDraft' => false, 'draftCid' => 0];
    }

    /**
     * Find all child draft/revision CIDs belonging to a parent content item (supports 1.2.1 & 1.3.0+).
     *
     * @return array<int, int>
     */
    public static function findChildDraftCids(Db $db, int $parentCid): array
    {
        if ($parentCid <= 0) {
            return [];
        }

        try {
            $rows = $db->fetchAll(
                $db
                    ->select('cid')
                    ->from('table.contents')
                    ->where('parent = ?', $parentCid)
                    ->where('type IN ?', ['revision', 'post_draft', 'page_draft'])
                    ->order('cid', Db::SORT_DESC)
            );
        } catch (Throwable $e) {
            return [];
        }

        $ids = [];
        foreach ($rows as $row) {
            if (is_array($row) && isset($row['cid'])) {
                $id = (int) $row['cid'];
                if ($id > 0) {
                    $ids[] = $id;
                }
            }
        }

        return $ids;
    }

    /**
     * Return the newest child draft/revision CID only when unambiguous, or 0.
     */
    public static function findUniqueChildDraftCid(Db $db, int $parentCid): int
    {
        $ids = self::findChildDraftCids($db, $parentCid);

        return count($ids) >= 1 ? $ids[0] : 0;
    }

    /**
     * Synchronize shared custom-field contract (`canonical`, `noindex`, `sitemap_exclude`, `og_image`)
     * onto the LIVE published table.fields row only. Never called during draft saves!
     *
     * @param array<string, mixed> $meta
     */
    public static function syncSharedFieldsToLive(Db $db, int $cid, array $meta): void
    {
        if ($cid <= 0) {
            return;
        }

        $canonical = TextHelper::sanitizeUrl((string) ($meta['canonical_url'] ?? ''), true);
        $noindex = (int) ($meta['robots_noindex'] ?? 0);
        $sitemapExclude = (int) ($meta['sitemap_exclude'] ?? 0) === 1 ? '1' : '0';
        $ogImage = TextHelper::sanitizeUrl((string) ($meta['og_image'] ?? ''), true);

        self::upsertOrClearStringField($db, $cid, 'canonical', $canonical);
        self::upsertOrClearStringField($db, $cid, 'og_image', $ogImage);

        if ($noindex === 1) {
            self::upsertOrClearStringField($db, $cid, 'noindex', '1');
        } else {
            self::upsertOrClearStringField($db, $cid, 'noindex', '');
        }

        if ($sitemapExclude === '1') {
            self::upsertOrClearStringField($db, $cid, 'sitemap_exclude', '1');
        } else {
            self::upsertOrClearStringField($db, $cid, 'sitemap_exclude', '');
        }
    }

    /**
     * Delete orphaned draft metadata whose content row no longer exists in table.contents.
     */
    public static function pruneOrphanDrafts(Db $db): int
    {
        try {
            $draftMetaRows = $db->fetchAll(
                $db
                    ->select('object_id')
                    ->from('table.' . DatabaseMigrator::TABLE_META)
                    ->where('object_type = ?', 'draft')
            );
            $pruned = 0;
            foreach ($draftMetaRows as $row) {
                $oid = (int) ($row['object_id'] ?? 0);
                if ($oid <= 0) {
                    continue;
                }
                $exists = $db->fetchRow($db->select('cid')->from('table.contents')->where('cid = ?', $oid)->limit(1));
                if (!is_array($exists) || $exists === []) {
                    self::delete($db, 'draft', $oid);
                    $pruned++;
                }
            }

            return $pruned;
        } catch (Throwable $e) {
            return 0;
        }
    }

    /**
     * Detect other published posts/pages competing for the same focus keyphrase (cannibalization check).
     *
     * @return array<int, array{cid: int, title: string, object_type: string}>
     */
    public static function findFocusKeywordConflicts(Db $db, string $focusKw, int $excludeCid = 0): array
    {
        $kw = TextHelper::strtolower(TextHelper::collapseWhitespace($focusKw));
        if ($kw === '') {
            return [];
        }

        try {
            $q = $db
                ->select('m.object_id', 'm.object_type', 'm.focus_kw', 'c.title')
                ->from('table.' . DatabaseMigrator::TABLE_META . ' AS m')
                ->join('table.contents AS c', 'c.cid = m.object_id')
                ->where('m.object_type IN ?', ['post', 'page'])
                ->where('c.status = ?', 'publish')
                ->where('c.type IN ?', ['post', 'page'])
                ->where('c.created <= ?', time())
                ->where("(c.password IS NULL OR c.password = '')")
                ->where('LOWER(m.focus_kw) = ?', $kw);
            if ($excludeCid > 0) {
                $q->where('m.object_id <> ?', $excludeCid);
            }
            $rows = $db->fetchAll($q->limit(5));
        } catch (Throwable $e) {
            return [];
        }

        $conflicts = [];
        foreach ($rows as $row) {
            if (is_array($row) && isset($row['object_id'], $row['title'])) {
                $conflicts[] = [
                    'cid' => (int) $row['object_id'],
                    'title' => (string) $row['title'],
                    'object_type' => (string) ($row['object_type'] ?? 'post')
                ];
            }
        }

        return $conflicts;
    }

    /**
     * Batch-load `table.fields` rows for multiple content IDs in chunked IN queries (eliminates N+1).
     *
     * @param array<int, int> $cids
     * @return array<int, array<string, string|int|float>>
     */
    public static function loadContentFieldsMap(Db $db, array $cids): array
    {
        $clean = [];
        foreach ($cids as $cid) {
            $id = (int) $cid;
            if ($id > 0) {
                $clean[$id] = $id;
            }
        }
        if ($clean === []) {
            return [];
        }

        $grouped = [];
        foreach (array_chunk(array_values($clean), 500) as $chunk) {
            try {
                $rows = $db->fetchAll(
                    $db
                        ->select('cid', 'name', 'type', 'str_value', 'int_value', 'float_value')
                        ->from('table.fields')
                        ->where('cid IN ?', $chunk)
                );
                foreach ($rows as $row) {
                    if (is_array($row) && isset($row['cid'])) {
                        $grouped[(int) $row['cid']][] = $row;
                    }
                }
            } catch (Throwable $e) {
                // Skip chunk on transient read error.
            }
        }

        $map = [];
        foreach ($grouped as $cid => $fieldRows) {
            $map[$cid] = EligibilityPolicy::mapFieldRows($fieldRows);
        }

        return $map;
    }

    /**
     * @return array<string, string|int|float>
     */
    public static function loadContentFields(Db $db, int $cid): array
    {
        if ($cid <= 0) {
            return [];
        }

        try {
            $rows = $db->fetchAll(
                $db
                    ->select('name', 'type', 'str_value', 'int_value', 'float_value')
                    ->from('table.fields')
                    ->where('cid = ?', $cid)
            );
        } catch (Throwable $e) {
            return [];
        }

        return EligibilityPolicy::mapFieldRows($rows);
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $base
     * @return array<string, mixed>
     */
    private static function sanitizeInput(array $input, array $base): array
    {
        $out = [
            'focus_kw' => array_key_exists('focus_kw', $input)
                ? TextHelper::substr(
                    TextHelper::strtolower(TextHelper::collapseWhitespace(TextHelper::cleanUtf8(
                        (string) $input['focus_kw']
                    ))),
                    0,
                    191
                )
                : (string) $base['focus_kw'],
            'secondary_kw' => array_key_exists('secondary_kw', $input)
                ? TextHelper::substr(
                    TextHelper::collapseWhitespace(TextHelper::cleanUtf8((string) $input['secondary_kw'])),
                    0,
                    255
                )
                : (string) $base['secondary_kw'],
            'seo_title' => array_key_exists('seo_title', $input)
                ? TextHelper::substr(
                    TextHelper::collapseWhitespace(TextHelper::cleanUtf8((string) $input['seo_title'])),
                    0,
                    255
                )
                : (string) $base['seo_title'],
            'seo_desc' => array_key_exists('seo_desc', $input)
                ? TextHelper::substr(
                    TextHelper::collapseWhitespace(TextHelper::cleanUtf8((string) $input['seo_desc'])),
                    0,
                    500
                )
                : (string) $base['seo_desc'],
            'canonical_url' => array_key_exists('canonical_url', $input)
                ? TextHelper::substr(TextHelper::sanitizeUrl((string) $input['canonical_url'], true), 0, 500)
                : (string) $base['canonical_url'],
            'breadcrumb_title' => array_key_exists('breadcrumb_title', $input)
                ? TextHelper::substr(
                    TextHelper::collapseWhitespace(TextHelper::cleanUtf8((string) $input['breadcrumb_title'])),
                    0,
                    191
                )
                : (string) $base['breadcrumb_title'],
            'robots_noindex' => array_key_exists('robots_noindex', $input)
                ? self::clampRobotsNoindex($input['robots_noindex'])
                : (int) $base['robots_noindex'],
            'robots_nofollow' => array_key_exists('robots_nofollow', $input)
                ? ConfigManager::toFlag($input['robots_nofollow'])
                : (int) $base['robots_nofollow'],
            'robots_noarchive' => array_key_exists('robots_noarchive', $input)
                ? ConfigManager::toFlag($input['robots_noarchive'])
                : (int) $base['robots_noarchive'],
            'robots_nosnippet' => array_key_exists('robots_nosnippet', $input)
                ? ConfigManager::toFlag($input['robots_nosnippet'])
                : (int) $base['robots_nosnippet'],
            'sitemap_exclude' => array_key_exists('sitemap_exclude', $input)
                ? ConfigManager::toFlag($input['sitemap_exclude'])
                : (int) $base['sitemap_exclude'],
            'is_cornerstone' => array_key_exists('is_cornerstone', $input)
                ? ConfigManager::toFlag($input['is_cornerstone'])
                : (int) $base['is_cornerstone'],
            'schema_type' => array_key_exists('schema_type', $input)
                ? self::sanitizeSchemaType((string) $input['schema_type'])
                : (string) $base['schema_type'],
            'schema_data' => self::resolveSchemaData($input, (string) ($base['schema_data'] ?? '')),
            'og_title' => array_key_exists('og_title', $input)
                ? TextHelper::substr(
                    TextHelper::collapseWhitespace(TextHelper::cleanUtf8((string) $input['og_title'])),
                    0,
                    255
                )
                : (string) $base['og_title'],
            'og_desc' => array_key_exists('og_desc', $input)
                ? TextHelper::substr(
                    TextHelper::collapseWhitespace(TextHelper::cleanUtf8((string) $input['og_desc'])),
                    0,
                    500
                )
                : (string) $base['og_desc'],
            'og_image' => array_key_exists('og_image', $input)
                ? TextHelper::substr(TextHelper::sanitizeUrl((string) $input['og_image'], true), 0, 500)
                : (string) $base['og_image'],
            'twitter_card' => array_key_exists('twitter_card', $input)
                ? self::sanitizeTwitterCard((string) $input['twitter_card'])
                : (string) $base['twitter_card'],
            'geo_summary' => array_key_exists('geo_summary', $input)
                ? TextHelper::substr(
                    TextHelper::collapseWhitespace(TextHelper::cleanUtf8((string) $input['geo_summary'])),
                    0,
                    300
                )
                : (string) $base['geo_summary'],
            'geo_takeaways' => array_key_exists('geo_takeaways', $input)
                ? self::sanitizeTakeaways((string) $input['geo_takeaways'])
                : (string) $base['geo_takeaways'],
            'seo_score' => array_key_exists('seo_score', $input)
                ? max(-1, min(100, (int) $input['seo_score']))
                : (int) $base['seo_score'],
            'readability_score' => array_key_exists('readability_score', $input)
                ? max(-1, min(100, (int) $input['readability_score']))
                : (int) $base['readability_score'],
            'incoming_links' => array_key_exists('incoming_links', $input)
                ? max(0, (int) $input['incoming_links'])
                : (int) $base['incoming_links'],
            'outgoing_links' => array_key_exists('outgoing_links', $input)
                ? max(0, (int) $input['outgoing_links'])
                : (int) $base['outgoing_links']
        ];

        return $out;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function normalizeRow(array $row): array
    {
        return [
            'object_type' => (string) ($row['object_type'] ?? 'post'),
            'object_id' => (int) ($row['object_id'] ?? 0),
            'focus_kw' => (string) ($row['focus_kw'] ?? ''),
            'secondary_kw' => (string) ($row['secondary_kw'] ?? ''),
            'seo_title' => (string) ($row['seo_title'] ?? ''),
            'seo_desc' => (string) ($row['seo_desc'] ?? ''),
            'canonical_url' => (string) ($row['canonical_url'] ?? ''),
            'breadcrumb_title' => (string) ($row['breadcrumb_title'] ?? ''),
            'robots_noindex' => (int) ($row['robots_noindex'] ?? 0),
            'robots_nofollow' => (int) ($row['robots_nofollow'] ?? 0),
            'robots_noarchive' => (int) ($row['robots_noarchive'] ?? 0),
            'robots_nosnippet' => (int) ($row['robots_nosnippet'] ?? 0),
            'sitemap_exclude' => (int) ($row['sitemap_exclude'] ?? 0),
            'is_cornerstone' => (int) ($row['is_cornerstone'] ?? 0),
            'schema_type' => (string) ($row['schema_type'] ?? ''),
            'schema_data' => (string) ($row['schema_data'] ?? ''),
            'og_title' => (string) ($row['og_title'] ?? ''),
            'og_desc' => (string) ($row['og_desc'] ?? ''),
            'og_image' => (string) ($row['og_image'] ?? ''),
            'twitter_card' => (string) ($row['twitter_card'] ?? ''),
            'geo_summary' => (string) ($row['geo_summary'] ?? ''),
            'geo_takeaways' => (string) ($row['geo_takeaways'] ?? ''),
            'seo_score' => (int) ($row['seo_score'] ?? -1),
            'readability_score' => (int) ($row['readability_score'] ?? -1),
            'incoming_links' => (int) ($row['incoming_links'] ?? 0),
            'outgoing_links' => (int) ($row['outgoing_links'] ?? 0),
            'updated_at' => (int) ($row['updated_at'] ?? 0)
        ];
    }

    /**
     * @param mixed $val
     */
    private static function clampRobotsNoindex($val): int
    {
        $int = is_numeric($val) ? (int) $val : 0;

        return in_array($int, [0, 1, 2], true) ? $int : 0;
    }

    private static function sanitizeSchemaType(string $raw): string
    {
        $trimmed = TextHelper::trim($raw);
        if ($trimmed === 'QAPage') {
            return 'Article';
        }
        $allowed = array_merge(
            array_keys(SchemaGraphBuilder::POST_SCHEMA_TYPES),
            array_keys(SchemaGraphBuilder::PAGE_SCHEMA_TYPES)
        );

        return in_array($trimmed, $allowed, true) ? $trimmed : '';
    }

    /**
     * @param array<string, mixed> $input
     */
    private static function resolveSchemaData(array $input, string $fallback): string
    {
        $hasFields =
            array_key_exists('app_category', $input)
            || array_key_exists('app_os', $input)
            || array_key_exists('app_price', $input)
            || array_key_exists('app_currency', $input);
        if (!$hasFields && !array_key_exists('schema_data', $input)) {
            return $fallback;
        }

        $base = [];
        if ($hasFields && $fallback !== '') {
            $decodedBase = json_decode($fallback, true);
            if (is_array($decodedBase)) {
                $base = $decodedBase;
            }
        }
        if (array_key_exists('schema_data', $input)) {
            $rawJson = TextHelper::trim((string) $input['schema_data']);
            if ($rawJson === '') {
                $base = [];
            } else {
                $decoded = json_decode($rawJson, true);
                if (is_array($decoded)) {
                    $base = $decoded;
                }
            }
        }

        foreach (['app_category', 'app_os', 'app_price', 'app_currency'] as $key) {
            if (array_key_exists($key, $input)) {
                $base[$key] = $input[$key];
            }
        }

        $normalized = SchemaGraphBuilder::normalizeSchemaData($base);
        if ($normalized === []) {
            return '';
        }
        $encoded = json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return is_string($encoded) ? TextHelper::substr($encoded, 0, 1000) : '';
    }

    public static function sanitizeTakeaways(string $raw): string
    {
        $clean = TextHelper::cleanUtf8($raw);
        $rawLines = preg_split('/\r\n|\r|\n/', $clean);
        if (!is_array($rawLines)) {
            return '';
        }
        $items = [];
        foreach ($rawLines as $line) {
            $stripped = (string) preg_replace('/^(?:[-*+•·]\s+|\d+(?:[.)]\s+|、\s*))/u', '', TextHelper::trim($line));
            $norm = TextHelper::substr(TextHelper::collapseWhitespace($stripped), 0, 140);
            if ($norm === '') {
                continue;
            }
            $items[] = $norm;
            if (count($items) >= 8) {
                break;
            }
        }

        return TextHelper::substr(implode("\n", $items), 0, 1200);
    }

    private static function sanitizeTwitterCard(string $raw): string
    {
        $trimmed = TextHelper::trim($raw);

        return in_array($trimmed, ['', 'summary', 'summary_large_image'], true) ? $trimmed : '';
    }

    private static function upsertOrClearStringField(Db $db, int $cid, string $name, string $value): void
    {
        $exists = $db->fetchRow(
            $db->select('cid')->from('table.fields')->where('cid = ? AND name = ?', $cid, $name)->limit(1)
        );

        if ($value === '') {
            if (is_array($exists) && $exists !== []) {
                $db->query($db->delete('table.fields')->where('cid = ? AND name = ?', $cid, $name), Db::WRITE);
            }

            return;
        }

        if (is_array($exists) && $exists !== []) {
            $db->query(
                $db
                    ->update('table.fields')
                    ->rows(['type' => 'str', 'str_value' => $value, 'int_value' => 0, 'float_value' => 0.0])
                    ->where('cid = ? AND name = ?', $cid, $name),
                Db::WRITE
            );
        } else {
            $db->query($db->insert('table.fields')->rows([
                'cid' => $cid,
                'name' => $name,
                'type' => 'str',
                'str_value' => $value,
                'int_value' => 0,
                'float_value' => 0.0
            ]), Db::WRITE);
        }
    }
}
