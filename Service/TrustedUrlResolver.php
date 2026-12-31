<?php

declare(strict_types=1);

namespace TypechoPlugin\SEOKit\Service;

use Throwable;
use Typecho\Common;
use Typecho\Db;
use Typecho\Router;
use Widget\Options;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * Resolves trusted canonical site URL (immune to HTTP_HOST poisoning) and builds
 * stable absolute/relative permalinks for contents, categories, tags, and paginated views.
 */
final class TrustedUrlResolver
{
    /** @var Db */
    private Db $db;

    /** @var Options */
    private Options $options;

    /** @var string|null */
    private ?string $cachedBaseUrl = null;

    /** @var bool */
    private bool $baseUrlResolved = false;

    /** @var array<int, array<string, mixed>>|null */
    private ?array $categoriesByMid = null;

    public function __construct(Db $db, Options $options)
    {
        $this->db = $db;
        $this->options = $options;
    }

    /**
     * Resolve canonical site base URL (no trailing slash).
     * Never trusts $_SERVER['HTTP_HOST'] or Options::$index under __TYPECHO_DYNAMIC_SITE_URL__.
     */
    public function siteUrl(): ?string
    {
        if ($this->baseUrlResolved) {
            return $this->cachedBaseUrl;
        }
        $this->baseUrlResolved = true;

        $candidate = '';
        if (defined('__TYPECHO_SITE_URL__')) {
            $constUrl = constant('__TYPECHO_SITE_URL__');
            if (is_string($constUrl) && TextHelper::trim($constUrl) !== '') {
                $candidate = TextHelper::trim($constUrl);
            }
        }

        if ($candidate === '') {
            try {
                $row = $this->db->fetchRow(
                    $this->db
                        ->select('value')
                        ->from('table.options')
                        ->where('name = ? AND user = ?', 'siteUrl', 0)
                        ->limit(1)
                );
                if (is_array($row) && isset($row['value']) && is_string($row['value'])) {
                    $candidate = TextHelper::trim($row['value']);
                }
            } catch (Throwable $e) {
                $candidate = '';
            }
        }

        if ($candidate === '') {
            // Fail closed when dynamic site URL mode is active so Host headers cannot poison canonicals/sitemaps.
            if (defined('__TYPECHO_DYNAMIC_SITE_URL__') && constant('__TYPECHO_DYNAMIC_SITE_URL__') === true) {
                $this->cachedBaseUrl = null;

                return null;
            }
            $optUrl = $this->options->siteUrl;
            if (is_string($optUrl)) {
                $candidate = TextHelper::trim($optUrl);
            }
        }

        $sanitized = TextHelper::sanitizeUrl($candidate, false);
        if ($sanitized === '') {
            $this->cachedBaseUrl = null;

            return null;
        }

        $this->cachedBaseUrl = rtrim($sanitized, '/');

        return $this->cachedBaseUrl;
    }

    /**
     * Public index base URL respecting rewrite setting (no trailing slash).
     */
    public function indexBaseUrl(): ?string
    {
        $siteUrl = $this->siteUrl();
        if ($siteUrl === null) {
            return null;
        }

        return (int) $this->options->rewrite === 1 ? $siteUrl : $siteUrl . '/index.php';
    }

    /**
     * Build a trusted absolute URL for a site-relative path (e.g., `/about.html`).
     */
    public function absolutize(string $urlOrPath): string
    {
        $clean = TextHelper::sanitizeUrl($urlOrPath, true);
        if ($clean === '') {
            return '';
        }
        if ($clean[0] !== '/') {
            return $clean;
        }

        $siteUrl = $this->siteUrl();
        if ($siteUrl === null) {
            return '';
        }

        $parsed = parse_url($siteUrl);
        if (!is_array($parsed) || !isset($parsed['scheme'], $parsed['host'])) {
            return '';
        }
        $origin = strtolower((string) $parsed['scheme']) . '://' . (string) $parsed['host'];
        if (isset($parsed['port'])) {
            $origin .= ':' . (int) $parsed['port'];
        }

        $basePath = isset($parsed['path']) ? rtrim((string) $parsed['path'], '/') : '';
        if ($basePath !== '' && strpos($clean, $basePath . '/') === 0) {
            return $origin . $clean;
        }
        if ($basePath !== '' && $clean === $basePath) {
            return $origin . $clean;
        }

        return $siteUrl . $clean;
    }

    /**
     * Extract normalized site-relative path from an absolute URL belonging to this site.
     * Returns null when the URL points to an external host.
     */
    public function toLocalPath(string $url): ?string
    {
        $clean = TextHelper::sanitizeUrl($url, true);
        if ($clean === '') {
            return null;
        }

        $siteUrl = $this->siteUrl();
        $siteParts = $siteUrl !== null ? parse_url($siteUrl) : false;
        $sitePathPrefix = is_array($siteParts) && isset($siteParts['path'])
            ? rtrim((string) $siteParts['path'], '/')
            : '';

        if ($clean[0] === '/') {
            $path = TextHelper::normalizePath($clean);
            if ($sitePathPrefix !== '' && strpos($path, $sitePathPrefix . '/') === 0) {
                $path = TextHelper::normalizePath(substr($path, strlen($sitePathPrefix)));
            } elseif ($sitePathPrefix !== '' && $path === $sitePathPrefix) {
                $path = '/';
            }

            return $path;
        }

        if (!is_array($siteParts) || !isset($siteParts['host'])) {
            return null;
        }
        $parts = parse_url($clean);
        if (!is_array($parts) || !isset($parts['host'])) {
            return null;
        }
        if (strtolower((string) $parts['host']) !== strtolower((string) $siteParts['host'])) {
            return null;
        }

        $sitePort = isset($siteParts['port'])
            ? (int) $siteParts['port']
            : $this->defaultPort((string) ($siteParts['scheme'] ?? 'https'));
        $urlPort = isset($parts['port'])
            ? (int) $parts['port']
            : $this->defaultPort((string) ($parts['scheme'] ?? 'https'));
        if ($sitePort !== $urlPort) {
            return null;
        }

        $rawPath = isset($parts['path']) ? (string) $parts['path'] : '/';
        if ($sitePathPrefix !== '' && strpos($rawPath, $sitePathPrefix . '/') === 0) {
            $rawPath = substr($rawPath, strlen($sitePathPrefix));
        } elseif ($sitePathPrefix !== '' && $rawPath === $sitePathPrefix) {
            $rawPath = '/';
        }

        return TextHelper::normalizePath($rawPath);
    }

    /**
     * Build trusted site URL for a post/page row + attached category mids.
     *
     * @param array<string, mixed> $row
     * @param array<int, int> $categoryMids
     */
    public function contentUrl(array $row, array $categoryMids = []): ?string
    {
        $indexBase = $this->indexBaseUrl();
        if ($indexBase === null) {
            return null;
        }

        $type = isset($row['type']) ? (string) $row['type'] : 'post';
        $routeType = $type === 'page' || $type === 'page_draft' ? 'page' : 'post';

        $created = isset($row['created']) ? (int) $row['created'] : 0;
        $offset = (int) $this->options->timezone;
        $localTs = $created + $offset;

        $primaryCat = $this->resolvePrimaryCategory($categoryMids);
        $params = [
            'cid' => isset($row['cid']) ? (int) $row['cid'] : 0,
            'slug' => isset($row['slug']) ? (string) $row['slug'] : '',
            'category' => $primaryCat !== null ? (string) $primaryCat['slug'] : '',
            'directory' => $primaryCat !== null ? $this->categoryDirectory($primaryCat) : '',
            'year' => gmdate('Y', $localTs),
            'month' => gmdate('m', $localTs),
            'day' => gmdate('d', $localTs)
        ];

        try {
            $path = Router::url($routeType, $params, $indexBase);
        } catch (Throwable $e) {
            return null;
        }

        if ($path === '') {
            return null;
        }

        return TextHelper::sanitizeUrl($path, false) !== '' ? $path : null;
    }

    /**
     * Build trusted site URL for a category or tag row.
     *
     * @param array<string, mixed> $metaRow
     */
    public function termUrl(array $metaRow): ?string
    {
        $indexBase = $this->indexBaseUrl();
        if ($indexBase === null) {
            return null;
        }

        $type = isset($metaRow['type']) ? (string) $metaRow['type'] : 'category';
        if ($type !== 'category' && $type !== 'tag') {
            return null;
        }

        $params = [
            'mid' => isset($metaRow['mid']) ? (int) $metaRow['mid'] : 0,
            'slug' => isset($metaRow['slug']) ? (string) $metaRow['slug'] : '',
            'directory' => $type === 'category' ? $this->categoryDirectory($metaRow) : ''
        ];

        try {
            $url = Router::url($type, $params, $indexBase);
        } catch (Throwable $e) {
            return null;
        }

        return TextHelper::sanitizeUrl($url, false) !== '' ? $url : null;
    }

    /**
     * Build trusted home/root URL (handling static front-page cleanly).
     */
    public function homeUrl(): ?string
    {
        $siteUrl = $this->siteUrl();
        if ($siteUrl === null) {
            return null;
        }

        return $siteUrl . '/';
    }

    /**
     * Rewrite an arbitrary URL (possibly from HTTP_HOST-derived Archive::$archiveUrl) onto the trusted siteUrl origin.
     */
    public function rebaseToTrustedOrigin(string $rawUrl): ?string
    {
        $siteUrl = $this->siteUrl();
        if ($siteUrl === null) {
            return null;
        }

        $clean = TextHelper::sanitizeUrl($rawUrl, true);
        if ($clean === '') {
            return null;
        }

        $siteParts = parse_url($siteUrl);
        if (!is_array($siteParts) || !isset($siteParts['scheme'], $siteParts['host'])) {
            return null;
        }
        $origin = strtolower((string) $siteParts['scheme']) . '://' . (string) $siteParts['host'];
        if (isset($siteParts['port'])) {
            $origin .= ':' . (int) $siteParts['port'];
        }

        if ($clean[0] === '/') {
            return $origin . $clean;
        }

        $urlParts = parse_url($clean);
        if (!is_array($urlParts)) {
            return null;
        }
        $path = isset($urlParts['path']) ? (string) $urlParts['path'] : '/';
        if ($path === '') {
            $path = '/';
        }
        $query =
            isset($urlParts['query']) && is_string($urlParts['query']) && $urlParts['query'] !== ''
                ? '?' . $urlParts['query']
                : '';

        return $origin . $path . $query;
    }

    /**
     * Normalize an absolute or site-relative URL for canonical equality comparison.
     * Preserves meaningful query parameters, removes fragment, normalizes scheme/host/default port/trailing slash.
     */
    public function normalizeForComparison(string $urlOrPath): string
    {
        $abs = $this->absolutize($urlOrPath);
        if ($abs === '') {
            return '';
        }
        $parts = parse_url($abs);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return '';
        }

        $scheme = strtolower((string) $parts['scheme']);
        $host = strtolower(rtrim(trim((string) $parts['host'], '[]'), '.'));
        $port = isset($parts['port']) ? (int) $parts['port'] : $this->defaultPort($scheme);
        $authority = $port === $this->defaultPort($scheme) ? $host : $host . ':' . (string) $port;

        $path = isset($parts['path']) ? (string) $parts['path'] : '/';
        if ($path === '') {
            $path = '/';
        } else {
            $path = TextHelper::normalizePath($path);
            if ($path !== '/') {
                $path = rtrim($path, '/');
            }
        }

        $query = '';
        if (isset($parts['query']) && is_string($parts['query']) && $parts['query'] !== '') {
            $query = '?' . $parts['query'];
        }

        return $scheme . '://' . $authority . $path . $query;
    }

    /**
     * Compare a custom canonical URL (relative or absolute) against the content's self URL.
     */
    public function isSameCanonicalTarget(string $customCanonical, string $selfUrl): bool
    {
        $normCustom = $this->normalizeForComparison($customCanonical);
        $normSelf = $this->normalizeForComparison($selfUrl);
        if ($normCustom === '' || $normSelf === '') {
            return false;
        }

        return $normCustom === $normSelf;
    }

    /**
     * Build a trusted self-referencing URL for paginated archives (`/page/2/`, `/category/slug/2/`, etc.).
     * Typecho's Archive::$archiveUrl often points back to page 1 on paginated listings.
     *
     * @param object $archive
     */
    public function archivePaginatedUrl(object $archive, string $archiveType, int $currentPage): ?string
    {
        if ($currentPage <= 1) {
            return null;
        }
        $indexBase = $this->indexBaseUrl();
        if ($indexBase === null) {
            return null;
        }

        $pageRow = [];
        if (isset($archive->pageRow) && is_array($archive->pageRow)) {
            $pageRow = $archive->pageRow;
        }

        $routeName = '';
        $params = $pageRow;
        $params['page'] = $currentPage;

        if ($archiveType === 'index') {
            $routeName = 'index_page';
            $params = ['page' => $currentPage];
        } elseif ($archiveType === 'category' || $archiveType === 'tag') {
            $routeName = $archiveType . '_page';
            if (!isset($params['slug']) || $params['slug'] === '') {
                $slugVal = method_exists($archive, 'getArchiveSlug') ? $archive->getArchiveSlug() : '';
                $params['slug'] = is_string($slugVal) ? $slugVal : '';
            }
            if ($archiveType === 'category' && (!isset($params['directory']) || $params['directory'] === '')) {
                $catRow = $this->db->fetchRow(
                    $this->db
                        ->select('mid', 'slug', 'parent')
                        ->from('table.metas')
                        ->where('type = ? AND slug = ?', 'category', (string) ($params['slug'] ?? ''))
                        ->limit(1)
                );
                if (is_array($catRow)) {
                    $params['directory'] = $this->categoryDirectory($catRow);
                }
            }
        } elseif ($archiveType === 'author') {
            $routeName = 'author_page';
            if (!isset($params['uid'])) {
                $uidVal = method_exists($archive, 'getArchiveSlug') ? $archive->getArchiveSlug() : '';
                $params['uid'] = is_numeric($uidVal) ? (int) $uidVal : 0;
            }
        } elseif ($archiveType === 'date') {
            if (isset($params['day']) && (string) $params['day'] !== '') {
                $routeName = 'archive_day_page';
            } elseif (isset($params['month']) && (string) $params['month'] !== '') {
                $routeName = 'archive_month_page';
            } elseif (isset($params['year']) && (string) $params['year'] !== '') {
                $routeName = 'archive_year_page';
            }
        }

        if ($routeName === '') {
            return null;
        }

        try {
            $url = Router::url($routeName, $params, $indexBase);
        } catch (Throwable $e) {
            return null;
        }

        if ($url === '' || TextHelper::sanitizeUrl($url, false) === '') {
            return null;
        }

        return $this->rebaseToTrustedOrigin($url);
    }

    /**
     * Build trusted public URL for a SEOKit endpoint (e.g., `/llms.txt`).
     */
    public function endpointUrl(string $path): ?string
    {
        $base = $this->indexBaseUrl();
        if ($base === null) {
            return null;
        }

        return $base . '/' . ltrim($path, '/');
    }

    /**
     * Build ordered ancestor-to-self breadcrumb trail for a category mid (loop-safe).
     *
     * @return array<int, array{name: string, url: string}>
     */
    public function categoryTrail(int $mid): array
    {
        if ($mid <= 0) {
            return [];
        }

        $map = $this->loadCategories();
        if (!isset($map[$mid])) {
            return [];
        }

        $trail = [];
        $visited = [];
        $currentId = $mid;
        $guard = 0;

        while ($guard < 20 && $currentId > 0 && isset($map[$currentId]) && !isset($visited[$currentId])) {
            $guard++;
            $visited[$currentId] = true;
            $cat = $map[$currentId];
            $name = TextHelper::trim((string) ($cat['name'] ?? ''));
            $url = $this->termUrl([
                'mid' => $currentId,
                'slug' => (string) ($cat['slug'] ?? ''),
                'type' => 'category',
                'parent' => (int) ($cat['parent'] ?? 0)
            ]);
            if ($name !== '' && $url !== null) {
                array_unshift($trail, ['name' => $name, 'url' => $url]);
            }
            $currentId = isset($cat['parent']) ? (int) $cat['parent'] : 0;
        }

        return $trail;
    }

    /**
     * @param array<int, int> $categoryMids
     * @return array<string, mixed>|null
     */
    private function resolvePrimaryCategory(array $categoryMids): ?array
    {
        if ($categoryMids === []) {
            return null;
        }

        $map = $this->loadCategories();
        $found = [];
        foreach ($categoryMids as $mid) {
            if (isset($map[$mid])) {
                $found[] = $map[$mid];
            }
        }
        if ($found === []) {
            return null;
        }

        // Match Typecho 1.2.1 (order ASC, mid ASC) and 1.3.0+ (DFS tree order) predictably.
        $isV13 = version_compare(Common::VERSION, '1.3.0', '>=');
        if ($isV13) {
            $depthMap = $this->categoryOrderIndex($map);
            usort($found, static function (array $a, array $b) use ($depthMap): int {
                $oa = $depthMap[(int) $a['mid']] ?? PHP_INT_MAX;
                $ob = $depthMap[(int) $b['mid']] ?? PHP_INT_MAX;
                if ($oa !== $ob) {
                    return $oa <=> $ob;
                }

                return (int) $a['mid'] <=> (int) $b['mid'];
            });
        } else {
            usort($found, static function (array $a, array $b): int {
                $oa = (int) ($a['order'] ?? 0);
                $ob = (int) ($b['order'] ?? 0);
                if ($oa !== $ob) {
                    return $oa <=> $ob;
                }

                return (int) $a['mid'] <=> (int) $b['mid'];
            });
        }

        return $found[0];
    }

    /**
     * @param array<string, mixed> $cat
     */
    private function categoryDirectory(array $cat): string
    {
        $map = $this->loadCategories();
        $parts = [];
        $current = $cat;
        $guard = 0;

        while ($guard < 20) {
            $guard++;
            $slug = isset($current['slug']) ? (string) $current['slug'] : '';
            if ($slug !== '') {
                array_unshift($parts, $slug);
            }
            $parentId = isset($current['parent']) ? (int) $current['parent'] : 0;
            if ($parentId <= 0 || !isset($map[$parentId])) {
                break;
            }
            $current = $map[$parentId];
        }

        return implode('/', $parts);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function loadCategories(): array
    {
        if ($this->categoriesByMid !== null) {
            return $this->categoriesByMid;
        }

        $rows = $this->db->fetchAll(
            $this->db
                ->select('mid', 'name', 'slug', 'parent', 'order')
                ->from('table.metas')
                ->where('type = ?', 'category')
                ->order('order', Db::SORT_ASC)
                ->order('mid', Db::SORT_ASC)
        );

        $map = [];
        foreach ($rows as $row) {
            if (is_array($row) && isset($row['mid'])) {
                $map[(int) $row['mid']] = $row;
            }
        }

        $this->categoriesByMid = $map;

        return $map;
    }

    /**
     * @param array<int, array<string, mixed>> $map
     * @return array<int, int>
     */
    private function categoryOrderIndex(array $map): array
    {
        $children = [];
        foreach ($map as $mid => $row) {
            $parent = (int) ($row['parent'] ?? 0);
            if ($parent > 0 && !isset($map[$parent])) {
                $parent = 0;
            }
            $children[$parent][] = $mid;
        }

        $order = [];
        $counter = 0;
        $visit = static function (int $parent) use (&$visit, &$order, &$counter, $children): void {
            if (!isset($children[$parent])) {
                return;
            }
            foreach ($children[$parent] as $mid) {
                if (isset($order[$mid])) {
                    continue;
                }
                $order[$mid] = $counter++;
                $visit($mid);
            }
        };
        $visit(0);

        return $order;
    }

    private function defaultPort(string $scheme): int
    {
        return strtolower($scheme) === 'https' ? 443 : 80;
    }
}
