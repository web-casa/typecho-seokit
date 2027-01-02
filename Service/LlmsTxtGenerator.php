<?php

declare(strict_types=1);

namespace TypechoPlugin\SEOKit\Service;

use Typecho\Db;
use Widget\Options;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * Generates standards-compliant /llms.txt canonical facts & cornerstone map,
 * and zero-trust public Markdown output for eligible published posts/pages.
 */
final class LlmsTxtGenerator
{
    /**
     * @param array<string, mixed> $config
     */
    public static function generateLlmsTxt(Db $db, Options $options, array $config): string
    {
        $resolver = new TrustedUrlResolver($db, $options);
        $siteUrl = $resolver->siteUrl();
        if ($siteUrl === null) {
            return '';
        }

        $siteName = TextHelper::trim((string) ($options->title ?? 'Site'));
        $siteDesc = TextHelper::collapseWhitespace((string) ($options->description ?? ''));
        if ($siteDesc === '') {
            $siteDesc = $siteName . ' 官方网站与内容归档。';
        }
        $siteDesc = TextHelper::truncate($siteDesc, 195);

        $lines = [
            '# ' . $siteName,
            '',
            '> ' . $siteDesc,
            ''
        ];

        $now = time();
        $catsByCid = self::fetchCategoryMidsMap($db);

        // Fetch published public pages and posts first so metadata/fields load in batched IN queries (no N+1).
        $pages = $db->fetchAll(
            $db
                ->select('cid', 'title', 'slug', 'created', 'modified', 'text', 'type', 'status', 'password')
                ->from('table.contents')
                ->where('type = ? AND status = ?', 'page', 'publish')
                ->where('created <= ?', $now)
                ->order('order', Db::SORT_ASC)
                ->order('cid', Db::SORT_ASC)
                ->limit(20)
        );
        $posts = $db->fetchAll(
            $db
                ->select('cid', 'title', 'slug', 'created', 'modified', 'text', 'type', 'status', 'password')
                ->from('table.contents')
                ->where('type = ? AND status = ?', 'post', 'publish')
                ->where('created <= ?', $now)
                ->order('modified', Db::SORT_DESC)
                ->limit(60)
        );

        $allCids = [];
        foreach (array_merge($pages, $posts) as $item) {
            if (is_array($item) && isset($item['cid'])) {
                $allCids[] = (int) $item['cid'];
            }
        }
        $metas = self::fetchContentMetasByIds($db, $allCids);
        $fieldsMap = MetaRepository::loadContentFieldsMap($db, $allCids);

        $pageEntries = [];
        foreach ($pages as $page) {
            if (!is_array($page)) {
                continue;
            }
            $cid = (int) $page['cid'];
            $url = $resolver->contentUrl($page, []) ?? '';
            $meta = $metas['page:' . $cid] ?? [];
            $fields = $fieldsMap[$cid] ?? [];
            if ($url === '' || !EligibilityPolicy::isLlmsTxtEligible($page, $meta, $fields, $url, $now, $resolver)) {
                continue;
            }
            $desc = self::entryDescription($meta, (string) ($page['text'] ?? ''));
            $pageEntries[] =
                '- ['
                . self::escapeMdLabel((string) $page['title'])
                . ']('
                . $url
                . ')'
                . ($desc !== '' ? ': ' . $desc : '');
        }
        if ($pageEntries !== []) {
            $lines[] = '## Pages';
            $lines[] = '';
            foreach ($pageEntries as $e) {
                $lines[] = $e;
            }
            $lines[] = '';
        }

        $cornerstoneEntries = [];
        $recentEntries = [];
        foreach ($posts as $post) {
            if (!is_array($post)) {
                continue;
            }
            $cid = (int) $post['cid'];
            $url = $resolver->contentUrl($post, $catsByCid[$cid] ?? []) ?? '';
            $meta = $metas['post:' . $cid] ?? [];
            $fields = $fieldsMap[$cid] ?? [];
            if ($url === '' || !EligibilityPolicy::isLlmsTxtEligible($post, $meta, $fields, $url, $now, $resolver)) {
                continue;
            }
            $desc = self::entryDescription($meta, (string) ($post['text'] ?? ''));
            $line =
                '- ['
                . self::escapeMdLabel((string) $post['title'])
                . ']('
                . $url
                . ')'
                . ($desc !== '' ? ': ' . $desc : '');
            if ((int) ($meta['is_cornerstone'] ?? 0) === 1 && count($cornerstoneEntries) < 15) {
                $cornerstoneEntries[] = $line;
            } elseif (count($recentEntries) < 15) {
                $recentEntries[] = $line;
            }
        }

        if ($cornerstoneEntries !== []) {
            $lines[] = '## Key Guides';
            $lines[] = '';
            foreach ($cornerstoneEntries as $e) {
                $lines[] = $e;
            }
            $lines[] = '';
        }

        if ($recentEntries !== []) {
            $lines[] = '## Recent Posts';
            $lines[] = '';
            foreach ($recentEntries as $e) {
                $lines[] = $e;
            }
            $lines[] = '';
        }

        $keyFacts = TextHelper::trim((string) ($config['llmsKeyFacts'] ?? ''));
        if ($keyFacts !== '') {
            $lines[] = '## Key Facts';
            $lines[] = '';
            foreach (explode("\n", $keyFacts) as $fact) {
                $clean = TextHelper::trim($fact);
                if ($clean !== '') {
                    $lines[] = strpos($clean, '- ') === 0 ? $clean : '- ' . $clean;
                }
            }
            $lines[] = '';
        }

        $contact = TextHelper::trim((string) ($config['llmsContact'] ?? ''));
        $lines[] = '## Contact';
        $lines[] = '';
        $lines[] = '- Website: ' . $siteUrl . '/';
        if ($contact !== '') {
            foreach (explode("\n", $contact) as $cLine) {
                $clean = TextHelper::trim($cLine);
                if ($clean !== '') {
                    $lines[] = strpos($clean, '- ') === 0 ? $clean : '- ' . $clean;
                }
            }
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * Render and cache Markdown for an eligible public post/page.
     * Ineligible posts (draft/private/password/future/noindex) always return null without caching.
     *
     * @param array<string, mixed> $config
     */
    public static function getCachedSingleMarkdown(
        Db $db,
        Options $options,
        array $config,
        int $cid,
        ?int $now = null
    ): ?string {
        if ($cid <= 0) {
            return null;
        }
        $now = $now ?? time();
        $metaRow = $db->fetchRow(
            $db
                ->select('cid', 'slug', 'created', 'modified', 'type', 'status', 'password')
                ->from('table.contents')
                ->where('cid = ?', $cid)
                ->where('type IN ?', ['post', 'page'])
                ->where('status = ?', 'publish')
                ->where('created <= ?', $now)
                ->limit(1)
        );
        if (!is_array($metaRow) || $metaRow === []) {
            return null;
        }
        if ((string) ($metaRow['password'] ?? '') !== '') {
            return null;
        }

        $resolver = new TrustedUrlResolver($db, $options);
        $relRows = $db->fetchAll(
            $db
                ->select('r.mid')
                ->from('table.relationships AS r')
                ->join('table.metas AS m', 'm.mid = r.mid')
                ->where('r.cid = ? AND m.type = ?', $cid, 'category')
        );
        $mids = [];
        foreach ($relRows as $rel) {
            if (is_array($rel) && isset($rel['mid'])) {
                $mids[] = (int) $rel['mid'];
            }
        }
        $selfUrl = $resolver->contentUrl($metaRow, $mids) ?? '';
        $objectType = (string) $metaRow['type'] === 'page' ? 'page' : 'post';
        $meta = MetaRepository::find($db, $objectType, $cid) ?? MetaRepository::emptyMeta($objectType, $cid);
        $fields = MetaRepository::loadContentFields($db, $cid);
        if (!EligibilityPolicy::isMarkdownEligible($metaRow, $meta, $fields, $selfUrl, $now, $resolver)) {
            return null;
        }

        $modified = max((int) ($metaRow['created'] ?? 0), (int) ($metaRow['modified'] ?? 0));
        $fp = hash('sha256', implode('|', [
            'v' . (string) PublicCache::currentVersion(),
            'cid:' . (string) $cid,
            'mod:' . (string) $modified,
            'url:' . $selfUrl,
            'mupd:' . (string) (int) ($meta['updated_at'] ?? 0),
            'geo:' . md5((string) ($meta['geo_summary'] ?? '') . '|' . (string) ($meta['geo_takeaways'] ?? '')),
            'fld:' . md5((string) json_encode($fields))
        ]));
        $md = PublicCache::remember('md', $fp, 3600, static function () use ($db, $options, $cid, $now): string {
            return self::renderSingleMarkdown($db, $options, $cid, $now) ?? '';
        });

        return $md !== '' ? $md : null;
    }

    /**
     * Render clean Markdown for a single strictly public, published, non-noindex, non-password post or page.
     * Returns null when ineligible (caller MUST emit HTTP 404 without leaking existence).
     */
    public static function renderSingleMarkdown(Db $db, Options $options, int $cid, ?int $now = null): ?string
    {
        if ($cid <= 0) {
            return null;
        }
        $now = $now ?? time();

        $row = $db->fetchRow(
            $db
                ->select(
                    'c.cid',
                    'c.title',
                    'c.slug',
                    'c.created',
                    'c.modified',
                    'c.text',
                    'c.type',
                    'c.status',
                    'c.password',
                    'u.screenName AS author_name'
                )
                ->from('table.contents AS c')
                ->join('table.users AS u', 'u.uid = c.authorId', Db::LEFT_JOIN)
                ->where('c.cid = ?', $cid)
                ->where('c.type IN ?', ['post', 'page'])
                ->where('c.status = ?', 'publish')
                ->where('c.created <= ?', $now)
                ->limit(1)
        );
        if (!is_array($row) || $row === []) {
            return null;
        }

        $password = isset($row['password']) ? (string) $row['password'] : '';
        if ($password !== '') {
            return null;
        }

        $resolver = new TrustedUrlResolver($db, $options);
        $relRows = $db->fetchAll(
            $db
                ->select('r.mid')
                ->from('table.relationships AS r')
                ->join('table.metas AS m', 'm.mid = r.mid')
                ->where('r.cid = ? AND m.type = ?', $cid, 'category')
        );
        $mids = [];
        foreach ($relRows as $rel) {
            if (is_array($rel) && isset($rel['mid'])) {
                $mids[] = (int) $rel['mid'];
            }
        }

        $selfUrl = $resolver->contentUrl($row, $mids) ?? '';
        $objectType = (string) $row['type'] === 'page' ? 'page' : 'post';
        $meta = MetaRepository::find($db, $objectType, $cid) ?? MetaRepository::emptyMeta($objectType, $cid);
        $fields = MetaRepository::loadContentFields($db, $cid);

        if (!EligibilityPolicy::isMarkdownEligible($row, $meta, $fields, $selfUrl, $now, $resolver)) {
            return null;
        }

        $offset = (int) $options->timezone;
        $published = TextHelper::formatW3cDatetime((int) $row['created'], $offset);
        $modified = TextHelper::formatW3cDatetime(max((int) $row['created'], (int) $row['modified']), $offset);
        $author = TextHelper::collapseWhitespace((string) ($row['author_name'] ?? ''));
        $rawBody = TextHelper::cleanUtf8((string) ($row['text'] ?? ''));
        if (strpos($rawBody, '<!--markdown-->') === 0) {
            $rawBody = substr($rawBody, 15);
        } elseif (preg_match('/<(?:p|div|h[1-6]|ul|ol|table|pre|blockquote|br|a|img)\b/i', $rawBody) === 1) {
            $rawBody = HtmlToMarkdownConverter::convert($rawBody, $selfUrl);
        }

        $safeTitle = TextHelper::collapseWhitespace((string) $row['title']);
        $out = [
            '# ' . $safeTitle,
            '',
            '> Canonical: ' . $selfUrl,
            '> Published: ' . $published,
            '> Modified: ' . $modified
        ];
        if ($author !== '') {
            $out[] = '> Author: ' . $author;
        }
        $geoSummary = TextHelper::trim((string) ($meta['geo_summary'] ?? ''));
        if ($geoSummary !== '') {
            $out[] = '';
            $out[] = '## TL;DR';
            $out[] = '';
            $out[] = $geoSummary;
        }
        $geoTakeaways = TextHelper::trim((string) ($meta['geo_takeaways'] ?? ''));
        if ($geoTakeaways !== '') {
            $bullets = [];
            foreach (explode("\n", $geoTakeaways) as $tkLine) {
                $tkClean = TextHelper::trim($tkLine);
                if ($tkClean !== '') {
                    $bullets[] = '- ' . $tkClean;
                }
            }
            if ($bullets !== []) {
                $out[] = '';
                $out[] = '## Key Takeaways';
                $out[] = '';
                foreach ($bullets as $b) {
                    $out[] = $b;
                }
            }
        }
        $out[] = '';
        $out[] = TextHelper::trim($rawBody);

        return implode("\n", $out) . "\n";
    }

    /**
     * @param array<string, mixed> $meta
     */
    private static function entryDescription(array $meta, string $rawText): string
    {
        $geoSummary = TextHelper::trim((string) ($meta['geo_summary'] ?? ''));
        if ($geoSummary !== '') {
            return TextHelper::truncate($geoSummary, 140);
        }
        $desc = TextHelper::trim((string) ($meta['seo_desc'] ?? ''));
        if ($desc !== '') {
            return TextHelper::truncate($desc, 120);
        }

        return TextHelper::truncate(TextHelper::markdownToPlainText($rawText), 100);
    }

    private static function escapeMdLabel(string $label): string
    {
        return str_replace(['[', ']', "\r", "\n"], ['(', ')', ' ', ' '], TextHelper::trim($label));
    }

    /**
     * @return array<int, array<int, int>>
     */
    private static function fetchCategoryMidsMap(Db $db): array
    {
        $rows = $db->fetchAll(
            $db
                ->select('r.cid', 'r.mid')
                ->from('table.relationships AS r')
                ->join('table.metas AS m', 'm.mid = r.mid')
                ->where('m.type = ?', 'category')
        );
        $map = [];
        foreach ($rows as $row) {
            if (is_array($row) && isset($row['cid'], $row['mid'])) {
                $map[(int) $row['cid']][] = (int) $row['mid'];
            }
        }

        return $map;
    }

    /**
     * @param array<int, int> $cids
     * @return array<string, array<string, mixed>>
     */
    private static function fetchContentMetasByIds(Db $db, array $cids): array
    {
        if ($cids === []) {
            return [];
        }
        $map = [];
        try {
            foreach (array_chunk(array_values(array_unique($cids)), 500) as $chunk) {
                $rows = $db->fetchAll(
                    $db
                        ->select()
                        ->from('table.' . DatabaseMigrator::TABLE_META)
                        ->where('object_type IN ?', ['post', 'page'])
                        ->where('object_id IN ?', $chunk)
                );
                foreach ($rows as $row) {
                    if (is_array($row) && isset($row['object_type'], $row['object_id'])) {
                        $map[(string) $row['object_type'] . ':' . (int) $row['object_id']] = $row;
                    }
                }
            }
        } catch (\Throwable $e) {
            return [];
        }

        return $map;
    }
}
