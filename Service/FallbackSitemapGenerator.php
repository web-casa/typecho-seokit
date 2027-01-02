<?php

declare(strict_types=1);

namespace TypechoPlugin\SEOKit\Service;

use Typecho\Db;
use Widget\Options;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * Lightweight fallback XML Sitemap (with pagination & empty-chunk guard beyond 2,000 items)
 * and RFC 9309-compliant 2027.01 three-tier AI-crawler robots.txt generator.
 * Disabled by default so SEOKit never steals routes from SitemapExpert.
 */
final class FallbackSitemapGenerator
{
    public const DEFAULT_PAGE_SIZE = 2000;

    public const AI_SEARCH_BOTS = [
        'OAI-SearchBot',
        'Claude-SearchBot',
        'PerplexityBot',
        'Amazonbot',
        'Amzn-SearchBot'
    ];
    public const AI_TRAIN_BOTS = [
        'GPTBot',
        'Google-Extended',
        'GoogleOther',
        'ClaudeBot',
        'Applebot-Extended',
        'Meta-ExternalAgent',
        'Bytespider',
        'CCBot'
    ];
    public const AI_USER_FETCH_BOTS = [
        'ChatGPT-User',
        'Claude-User',
        'Perplexity-User',
        'Amzn-User'
    ];

    public static function generateSitemapXml(
        Db $db,
        Options $options,
        ?int $now = null,
        int $pageSize = self::DEFAULT_PAGE_SIZE
    ): string {
        $now = $now ?? time();
        $pageSize = max(1, min(10000, $pageSize));
        $resolver = new TrustedUrlResolver($db, $options);
        $siteUrl = $resolver->siteUrl();
        if ($siteUrl === null) {
            return '';
        }

        $totalPublic = self::countPublicCandidates($db, $now);
        if ($totalPublic > $pageSize) {
            $pages = (int) ceil($totalPublic / $pageSize);
            $validPages = [];
            $singlePageEntries = null;
            for ($i = 1; $i <= $pages; $i++) {
                if (count($validPages) === 0) {
                    $firstEntries = self::collectEntries($db, $options, $resolver, $i, $pageSize, $now, $i === 1);
                    if ($firstEntries !== []) {
                        $validPages[] = $i;
                        $singlePageEntries = $firstEntries;
                    }
                } elseif (self::pageHasEligibleEntry($db, $options, $resolver, $i, $pageSize, $now)) {
                    $validPages[] = $i;
                    $singlePageEntries = null;
                }
            }
            if (count($validPages) === 1 && $singlePageEntries !== null) {
                return self::renderUrlset($singlePageEntries);
            }
            if ($validPages !== []) {
                $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
                $xml .= '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
                foreach ($validPages as $i) {
                    $loc = $resolver->endpointUrl('sitemap-seokit-' . (string) $i . '.xml') ?? '';
                    if ($loc === '') {
                        continue;
                    }
                    $xml .= "  <sitemap>\n";
                    $xml .= '    <loc>' . TextHelper::escXml($loc) . "</loc>\n";
                    $xml .= "  </sitemap>\n";
                }
                $xml .= "</sitemapindex>\n";

                return $xml;
            }
        }

        $entries = self::collectEntries($db, $options, $resolver, 1, $pageSize, $now, true);

        return self::renderUrlset($entries);
    }

    /**
     * Render a paginated child sitemap (/sitemap-seokit-[page].xml).
     * Returns null when $page is out of bounds or yields zero eligible URLs.
     */
    public static function generateSitemapPageXml(
        Db $db,
        Options $options,
        int $page,
        int $pageSize = self::DEFAULT_PAGE_SIZE,
        ?int $now = null
    ): ?string {
        if ($page < 1) {
            return null;
        }
        $now = $now ?? time();
        $pageSize = max(1, min(10000, $pageSize));
        $resolver = new TrustedUrlResolver($db, $options);
        $siteUrl = $resolver->siteUrl();
        if ($siteUrl === null) {
            return null;
        }

        $totalPublic = self::countPublicCandidates($db, $now);
        $totalPages = max(1, (int) ceil($totalPublic / $pageSize));
        if ($page > $totalPages) {
            return null;
        }

        $entries = self::collectEntries($db, $options, $resolver, $page, $pageSize, $now, $page === 1);
        if ($entries === []) {
            return null;
        }

        return self::renderUrlset($entries);
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function generateRobotsTxt(Db $db, Options $options, array $config): string
    {
        $resolver = new TrustedUrlResolver($db, $options);
        $sitemapUrl = '';
        if (SynergyDetector::isSitemapExpertActive($options) || (int) ($config['enableFallbackSitemap'] ?? 0) === 1) {
            $sitemapUrl = $resolver->endpointUrl('sitemap.xml') ?? '';
        }

        $adminDir = defined('__TYPECHO_ADMIN_DIR__') ? (string) constant('__TYPECHO_ADMIN_DIR__') : '/admin/';
        $adminNorm = self::normalizeAdminDir($adminDir);
        $siteUrl = $resolver->siteUrl() ?? '';
        $sitePath = $siteUrl !== '' ? parse_url(rtrim($siteUrl, '/') . '/', PHP_URL_PATH) : '/';
        $siteSubPath = is_string($sitePath) ? rtrim($sitePath, '/') : '';
        if ($siteSubPath === '/') {
            $siteSubPath = '';
        }
        $adminRule = $siteSubPath . $adminNorm;
        $actionRule = $siteSubPath . '/action/';

        $searchPolicy = (string) ($config['robotsAiSearchPolicy'] ?? 'allow');
        $trainPolicy = (string) ($config['robotsAiTrainPolicy'] ?? 'allow');
        $emitSignal = (int) ($config['robotsContentSignal'] ?? 0) === 1;
        $signalLine =
            'Content-Signal: search=yes, ai-input='
            . ($searchPolicy === 'disallow' ? 'no' : 'yes')
            . ', ai-train='
            . ($trainPolicy === 'disallow' ? 'no' : 'yes');

        $lines = [
            'User-agent: *',
            'Disallow: ' . $adminRule,
            'Disallow: ' . $actionRule
        ];
        if ($emitSignal) {
            $lines[] = $signalLine;
        }
        $lines[] = 'Allow: /';
        $lines[] = '';

        $lines[] = '# Tier 1: AI Search Citation Crawlers (decoupled from model training; RFC 9309 compliant)';
        if ($searchPolicy === 'disallow') {
            foreach (array_merge(self::AI_SEARCH_BOTS, self::AI_USER_FETCH_BOTS) as $bot) {
                $lines[] = 'User-agent: ' . $bot;
                if ($emitSignal) {
                    $lines[] = $signalLine;
                }
                $lines[] = 'Disallow: /';
                $lines[] = '';
            }
        } else {
            // Repeat restricted paths inside every named group so RFC 9309 crawlers never lose /admin/ protection.
            foreach (self::AI_SEARCH_BOTS as $bot) {
                $lines[] = 'User-agent: ' . $bot;
                $lines[] = 'Disallow: ' . $adminRule;
                $lines[] = 'Disallow: ' . $actionRule;
                if ($emitSignal) {
                    $lines[] = $signalLine;
                }
                $lines[] = 'Allow: /';
                $lines[] = '';
            }
        }

        if ($trainPolicy === 'disallow') {
            $lines[] = '# Tier 2: AI Model Training Tokens & Crawlers (does not affect Google Search / AI Overviews)';
            foreach (self::AI_TRAIN_BOTS as $bot) {
                $lines[] = 'User-agent: ' . $bot;
                if ($emitSignal) {
                    $lines[] = $signalLine;
                }
                $lines[] = 'Disallow: /';
                $lines[] = '';
            }
        }

        $extra = TextHelper::trim((string) ($config['robotsExtra'] ?? ''));
        if ($extra !== '') {
            $lines[] = $extra;
            $lines[] = '';
        }

        if ($sitemapUrl !== '') {
            $lines[] = 'Sitemap: ' . $sitemapUrl;
        }

        return implode("\n", $lines) . "\n";
    }

    public static function countPublicCandidates(Db $db, int $now): int
    {
        $row = $db->fetchObject(
            $db
                ->select(['COUNT(*)' => 'cnt'])
                ->from('table.contents')
                ->where('type IN ?', ['post', 'page'])
                ->where('status = ?', 'publish')
                ->where('created <= ?', $now)
                ->where("(password IS NULL OR password = '')")
        );

        return is_object($row) ? (int) $row->cnt : 0;
    }

    /**
     * @return array<int, array{loc: string, lastmod: string}>
     */
    private static function collectEntries(
        Db $db,
        Options $options,
        TrustedUrlResolver $resolver,
        int $page,
        int $pageSize,
        int $now,
        bool $includeHomeAndCategories
    ): array {
        $siteUrl = $resolver->siteUrl() ?? '';
        $offset = (int) $options->timezone;
        $entries = [];
        if ($includeHomeAndCategories && $siteUrl !== '') {
            $entries[] = ['loc' => $siteUrl . '/', 'lastmod' => ''];
        }

        $contents = $db->fetchAll(
            $db
                ->select('cid', 'slug', 'created', 'modified', 'type', 'status', 'password')
                ->from('table.contents')
                ->where('type IN ?', ['post', 'page'])
                ->where('status = ?', 'publish')
                ->where('created <= ?', $now)
                ->where("(password IS NULL OR password = '')")
                ->order('cid', Db::SORT_DESC)
                ->page($page, $pageSize)
        );

        $contentCids = [];
        foreach ($contents as $row) {
            if (is_array($row) && isset($row['cid'])) {
                $contentCids[] = (int) $row['cid'];
            }
        }

        $catsByCid = [];
        if ($contentCids !== []) {
            foreach (array_chunk($contentCids, 500) as $chunk) {
                $relRows = $db->fetchAll(
                    $db
                        ->select('r.cid', 'r.mid')
                        ->from('table.relationships AS r')
                        ->join('table.metas AS m', 'm.mid = r.mid')
                        ->where('m.type = ?', 'category')
                        ->where('r.cid IN ?', $chunk)
                );
                foreach ($relRows as $rel) {
                    if (is_array($rel) && isset($rel['cid'], $rel['mid'])) {
                        $catsByCid[(int) $rel['cid']][] = (int) $rel['mid'];
                    }
                }
            }
        }

        $postMetas = MetaRepository::findManyByIds($db, 'post', $contentCids);
        $pageMetas = MetaRepository::findManyByIds($db, 'page', $contentCids);
        $fieldsMap = MetaRepository::loadContentFieldsMap($db, $contentCids);
        $indexableCatMids = [];

        foreach ($contents as $row) {
            if (!is_array($row)) {
                continue;
            }
            $cid = (int) $row['cid'];
            $type = (string) $row['type'];
            $mids = $catsByCid[$cid] ?? [];
            $url = $resolver->contentUrl($row, $mids) ?? '';
            if ($url === '') {
                continue;
            }
            $meta = $type === 'page' ? $pageMetas[$cid] ?? [] : $postMetas[$cid] ?? [];
            $fields = $fieldsMap[$cid] ?? [];
            if (!EligibilityPolicy::isSitemapEligible($row, $meta, $fields, $url, $now, $resolver)) {
                continue;
            }
            $lm = max((int) $row['created'], (int) $row['modified']);
            $entries[] = ['loc' => $url, 'lastmod' => TextHelper::formatW3cDatetime($lm, $offset)];
            if ($includeHomeAndCategories && $type === 'post') {
                foreach ($mids as $mid) {
                    $indexableCatMids[$mid] = true;
                }
            }
        }

        if ($includeHomeAndCategories && $indexableCatMids !== []) {
            $catMids = array_keys($indexableCatMids);
            $catMetas = MetaRepository::findManyByIds($db, 'category', $catMids);
            $cats = $db->fetchAll(
                $db
                    ->select('mid', 'slug', 'type', 'parent')
                    ->from('table.metas')
                    ->where('type = ?', 'category')
                    ->where('mid IN ?', $catMids)
            );
            foreach ($cats as $cat) {
                if (!is_array($cat)) {
                    continue;
                }
                $mid = (int) $cat['mid'];
                $catMeta = $catMetas[$mid] ?? [];
                if ((int) ($catMeta['robots_noindex'] ?? 0) === 1 || (int) ($catMeta['sitemap_exclude'] ?? 0) === 1) {
                    continue;
                }
                $catUrl = $resolver->termUrl($cat);
                if ($catUrl !== null) {
                    $entries[] = ['loc' => $catUrl, 'lastmod' => ''];
                }
            }
        }

        return $entries;
    }

    /**
     * Lightweight short-circuiting probe returning true as soon as one eligible entry exists in $page.
     */
    private static function pageHasEligibleEntry(
        Db $db,
        Options $options,
        TrustedUrlResolver $resolver,
        int $page,
        int $pageSize,
        int $now
    ): bool {
        $contents = $db->fetchAll(
            $db
                ->select('cid', 'slug', 'created', 'type', 'status', 'password')
                ->from('table.contents')
                ->where('type IN ?', ['post', 'page'])
                ->where('status = ?', 'publish')
                ->where('created <= ?', $now)
                ->where("(password IS NULL OR password = '')")
                ->order('cid', Db::SORT_DESC)
                ->page($page, $pageSize)
        );
        if ($contents === []) {
            return false;
        }
        $contentCids = [];
        foreach ($contents as $row) {
            if (is_array($row) && isset($row['cid'])) {
                $contentCids[] = (int) $row['cid'];
            }
        }
        $postMetas = MetaRepository::findManyByIds($db, 'post', $contentCids);
        $pageMetas = MetaRepository::findManyByIds($db, 'page', $contentCids);
        $fieldsMap = MetaRepository::loadContentFieldsMap($db, $contentCids);

        foreach ($contents as $row) {
            if (!is_array($row) || !isset($row['cid'])) {
                continue;
            }
            $cid = (int) $row['cid'];
            $type = (string) $row['type'];
            $meta = $type === 'page' ? $pageMetas[$cid] ?? [] : $postMetas[$cid] ?? [];
            $fields = $fieldsMap[$cid] ?? [];
            if ((int) ($meta['robots_noindex'] ?? 0) === 1 || (int) ($meta['sitemap_exclude'] ?? 0) === 1) {
                continue;
            }
            if ((int) ($meta['robots_noindex'] ?? 0) === 0 && EligibilityPolicy::fieldsIndicateNoindex($fields)) {
                continue;
            }
            if (isset($fields['sitemap_exclude']) && TextHelper::isTruthyFlag($fields['sitemap_exclude'])) {
                continue;
            }
            // Only compute full permalink (with category query) for candidate rows that pass meta/field checks.
            $mids = [];
            if ($type === 'post') {
                $relRows = $db->fetchAll(
                    $db
                        ->select('r.mid')
                        ->from('table.relationships AS r')
                        ->join('table.metas AS m', 'm.mid = r.mid')
                        ->where('m.type = ?', 'category')
                        ->where('r.cid = ?', $cid)
                );
                foreach ($relRows as $rel) {
                    if (is_array($rel) && isset($rel['mid'])) {
                        $mids[] = (int) $rel['mid'];
                    }
                }
            }
            $url = $resolver->contentUrl($row, $mids) ?? '';
            if ($url !== '' && EligibilityPolicy::isSitemapEligible($row, $meta, $fields, $url, $now, $resolver)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<int, array{loc: string, lastmod: string}> $entries
     */
    private static function renderUrlset(array $entries): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        foreach ($entries as $entry) {
            $xml .= "  <url>\n";
            $xml .= '    <loc>' . TextHelper::escXml($entry['loc']) . "</loc>\n";
            if ($entry['lastmod'] !== '') {
                $xml .= '    <lastmod>' . TextHelper::escXml($entry['lastmod']) . "</lastmod>\n";
            }
            $xml .= "  </url>\n";
        }
        $xml .= "</urlset>\n";

        return $xml;
    }

    private static function normalizeAdminDir(string $rawAdminDir): string
    {
        $clean = str_replace(['\\', "\r", "\n", "\0"], ['/', '', '', ''], TextHelper::trim($rawAdminDir));
        while (strpos($clean, './') === 0) {
            $clean = substr($clean, 2);
        }
        $collapsed = preg_replace('#/+#', '/', '/' . ltrim($clean, '/'));
        $norm = is_string($collapsed) ? $collapsed : '/admin/';
        $trimmed = trim($norm, '/');
        if ($trimmed === '' || preg_match('/[\s\x00-\x1F\x7F#?*]/', $trimmed) === 1) {
            return '/admin/';
        }
        if (function_exists('mb_check_encoding') && !mb_check_encoding($trimmed, 'UTF-8')) {
            return '/admin/';
        }
        $encodedSegments = [];
        foreach (explode('/', $trimmed) as $seg) {
            if ($seg === '' || $seg === '.' || $seg === '..') {
                return '/admin/';
            }
            if (strpos($seg, '%') !== false && preg_match('/%(?![0-9A-Fa-f]{2})/', $seg) === 1) {
                return '/admin/';
            }
            $encodedSegments[] = preg_match('/^[A-Za-z0-9._~\-]+$/', $seg) === 1
                ? $seg
                : rawurlencode(rawurldecode($seg));
        }

        return '/' . implode('/', $encodedSegments) . '/';
    }
}
