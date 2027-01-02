<?php

declare(strict_types=1);

namespace TypechoPlugin\SEOKit\Service;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * Evaluates effective robots meta directives and public indexability across
 * posts, pages, archives, search results, and shared custom fields.
 */
final class EligibilityPolicy
{
    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $fields
     */
    public static function resolveRobotsDirective(
        string $archiveType,
        int $currentPage,
        array $config,
        array $meta,
        array $fields = [],
        bool $isPasswordProtected = false
    ): string {
        $noindex = false;
        $nofollow = (int) ($meta['robots_nofollow'] ?? 0) === 1;
        $noarchive = (int) ($meta['robots_noarchive'] ?? 0) === 1;
        $nosnippet = (int) ($meta['robots_nosnippet'] ?? 0) === 1;

        if ($isPasswordProtected || $archiveType === '404') {
            $noindex = true;
            $nofollow = true;
        } elseif ($archiveType === 'search') {
            // Guardrail: internal search result pages always default to noindex, follow.
            $noindex = (int) ($config['noindexSearch'] ?? 1) === 1;
        } elseif ($archiveType === 'tag') {
            $noindex = (int) ($config['noindexTags'] ?? 1) === 1;
        } elseif ($archiveType === 'author' || $archiveType === 'date') {
            $noindex = (int) ($config['noindexAuthorDate'] ?? 1) === 1;
        } elseif ($archiveType === 'attachment') {
            $noindex = true;
        }

        if ($currentPage > 1 && (int) ($config['noindexSubpages'] ?? 0) === 1) {
            $noindex = true;
        }

        // Shared custom field `robots` / `noindex` fallback when seokit_meta uses default (0).
        $metaMode = (int) ($meta['robots_noindex'] ?? 0);
        if ($metaMode === 1) {
            $noindex = true;
        } elseif ($metaMode === 2 && $archiveType !== 'search' && $archiveType !== '404' && !$isPasswordProtected) {
            $noindex = false;
        } elseif ($metaMode === 0) {
            if (self::fieldsIndicateNoindex($fields)) {
                $noindex = true;
            }
        }

        $parts = [
            $noindex ? 'noindex' : 'index',
            $nofollow ? 'nofollow' : 'follow'
        ];
        if ($noarchive) {
            $parts[] = 'noarchive';
        }
        if ($nosnippet) {
            $parts[] = 'nosnippet';
        }
        if (!$noindex && !$nosnippet) {
            $parts[] = 'max-snippet:-1';
            $parts[] = 'max-image-preview:large';
            $parts[] = 'max-video-preview:-1';
        }

        return implode(', ', $parts);
    }

    /**
     * Check whether a content row is strictly public (post/page, publish, no password, created <= now).
     *
     * @param array<string, mixed> $row
     */
    public static function isStrictlyPublicContent(array $row, int $now): bool
    {
        $type = isset($row['type']) ? (string) $row['type'] : '';
        if ($type !== 'post' && $type !== 'page') {
            return false;
        }
        if ((string) ($row['status'] ?? '') !== 'publish') {
            return false;
        }
        $password = isset($row['password']) ? (string) $row['password'] : '';
        if ($password !== '') {
            return false;
        }
        if ((int) ($row['created'] ?? 0) > $now) {
            return false;
        }

        return true;
    }

    /**
     * Check whether a content row is allowed to be indexed by search engines
     * (strictly public + not noindex + canonical is empty or points to self).
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $fields
     */
    public static function isSearchIndexable(
        array $row,
        array $meta,
        array $fields,
        string $selfUrl,
        int $now,
        ?TrustedUrlResolver $resolver = null
    ): bool {
        if (!self::isStrictlyPublicContent($row, $now)) {
            return false;
        }

        $metaNoindex = (int) ($meta['robots_noindex'] ?? 0);
        if ($metaNoindex === 1) {
            return false;
        }
        if ($metaNoindex === 0 && self::fieldsIndicateNoindex($fields)) {
            return false;
        }

        $canonical = self::resolveEffectiveCanonical($meta, $fields);
        if ($canonical !== '') {
            $safeCanonical = TextHelper::sanitizeUrl($canonical, true);
            if ($safeCanonical === '') {
                return false;
            }
            if ($selfUrl !== '') {
                if ($resolver !== null) {
                    if (!$resolver->isSameCanonicalTarget($safeCanonical, $selfUrl)) {
                        return false;
                    }
                } elseif (self::normalizeFallbackUrl($safeCanonical) !== self::normalizeFallbackUrl($selfUrl)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Check whether a content row is eligible for XML Sitemap inclusion.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $fields
     */
    public static function isSitemapEligible(
        array $row,
        array $meta,
        array $fields,
        string $selfUrl,
        int $now,
        ?TrustedUrlResolver $resolver = null
    ): bool {
        if (!self::isSearchIndexable($row, $meta, $fields, $selfUrl, $now, $resolver)) {
            return false;
        }
        if ((int) ($meta['sitemap_exclude'] ?? 0) === 1) {
            return false;
        }
        if (isset($fields['sitemap_exclude']) && TextHelper::isTruthyFlag($fields['sitemap_exclude'])) {
            return false;
        }

        return true;
    }

    /**
     * Check whether a content row is eligible for zero-trust public Markdown delivery.
     * Decoupled from `sitemap_exclude` so excluding from Sitemap alone does not break Markdown links.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $fields
     */
    public static function isMarkdownEligible(
        array $row,
        array $meta,
        array $fields,
        string $selfUrl,
        int $now,
        ?TrustedUrlResolver $resolver = null
    ): bool {
        return self::isSearchIndexable($row, $meta, $fields, $selfUrl, $now, $resolver);
    }

    /**
     * Check whether a content row is eligible for /llms.txt listing.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $fields
     */
    public static function isLlmsTxtEligible(
        array $row,
        array $meta,
        array $fields,
        string $selfUrl,
        int $now,
        ?TrustedUrlResolver $resolver = null
    ): bool {
        return self::isSitemapEligible($row, $meta, $fields, $selfUrl, $now, $resolver);
    }

    /**
     * Backwards-compatible alias for full public sitemap/llms/push eligibility.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $fields
     */
    public static function isPubliclyIndexable(
        array $row,
        array $meta,
        array $fields,
        string $selfUrl,
        int $now,
        ?TrustedUrlResolver $resolver = null
    ): bool {
        return self::isSitemapEligible($row, $meta, $fields, $selfUrl, $now, $resolver);
    }

    /**
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $fields
     */
    public static function resolveEffectiveCanonical(array $meta, array $fields): string
    {
        $canonical = TextHelper::trim((string) ($meta['canonical_url'] ?? ''));
        if ($canonical === '' && isset($fields['canonical']) && is_string($fields['canonical'])) {
            $canonical = TextHelper::trim($fields['canonical']);
        }

        return $canonical;
    }

    /**
     * Map `table.fields` DB rows into key => scalar value array.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<string, string|int|float>
     */
    public static function mapFieldRows(array $rows): array
    {
        $mapped = [];
        foreach ($rows as $row) {
            $name = isset($row['name']) ? strtolower(TextHelper::trim((string) $row['name'])) : '';
            if ($name === '') {
                continue;
            }
            $type = isset($row['type']) ? (string) $row['type'] : 'str';
            if ($type === 'int') {
                $mapped[$name] = (int) ($row['int_value'] ?? 0);
            } elseif ($type === 'float') {
                $mapped[$name] = (float) ($row['float_value'] ?? 0.0);
            } else {
                $mapped[$name] = isset($row['str_value']) ? (string) $row['str_value'] : '';
            }
        }

        return $mapped;
    }

    /**
     * @param array<string, mixed> $fields
     */
    public static function fieldsIndicateNoindex(array $fields): bool
    {
        if (isset($fields['noindex']) && TextHelper::isTruthyFlag($fields['noindex'])) {
            return true;
        }
        if (isset($fields['robots']) && is_string($fields['robots'])) {
            if (preg_match('/(?:^|[\s,;])noindex(?:$|[\s,;])/i', $fields['robots']) === 1) {
                return true;
            }
        }

        return false;
    }

    private static function normalizeFallbackUrl(string $url): string
    {
        $h = strpos($url, '#');
        if ($h !== false) {
            $url = substr($url, 0, $h);
        }
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['path'])) {
            return rtrim($url, '/');
        }
        $path = (string) $parts['path'];
        if ($path !== '/') {
            $path = rtrim($path, '/');
        }
        $prefix = '';
        if (isset($parts['scheme'], $parts['host'])) {
            $scheme = strtolower((string) $parts['scheme']);
            $host = strtolower(rtrim(trim((string) $parts['host'], '[]'), '.'));
            $defaultPort = $scheme === 'https' ? 443 : 80;
            $port = isset($parts['port']) ? (int) $parts['port'] : $defaultPort;
            $prefix = $scheme . '://' . ($port === $defaultPort ? $host : $host . ':' . (string) $port);
        }
        $query =
            isset($parts['query']) && is_string($parts['query']) && $parts['query'] !== '' ? '?' . $parts['query'] : '';

        return $prefix . $path . $query;
    }
}
