<?php

declare(strict_types=1);

namespace TypechoPlugin\SEOKit\Service;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * Builds Open Graph & Twitter/X Cards tags with multi-source cover fallback:
 * seokit_meta.og_image -> shared fields (og_image/thumb/thumbnail/cover/banner)
 * -> image attachment URLs -> first content <img> -> global defaultOgImage.
 */
final class SocialCardBuilder
{
    public const SHARED_COVER_FIELDS = ['og_image', 'thumb', 'thumbnail', 'cover', 'banner'];

    /**
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $fields
     * @param array<int, string> $attachmentImageUrls
     * @param array<string, mixed> $config
     */
    public static function resolveCoverImage(
        array $meta,
        array $fields,
        array $attachmentImageUrls,
        string $rawContent,
        array $config,
        TrustedUrlResolver $urlResolver
    ): string {
        $candidates = [];

        $ogMeta = isset($meta['og_image']) ? (string) $meta['og_image'] : '';
        if (TextHelper::trim($ogMeta) !== '') {
            $candidates[] = $ogMeta;
        }

        foreach (self::SHARED_COVER_FIELDS as $fieldKey) {
            if (isset($fields[$fieldKey]) && is_string($fields[$fieldKey])) {
                foreach (TextHelper::extractUrlsFromFieldValue($fields[$fieldKey]) as $url) {
                    $candidates[] = $url;
                }
            }
        }

        foreach ($attachmentImageUrls as $attUrl) {
            if ($attUrl !== '') {
                $candidates[] = $attUrl;
            }
        }

        $firstImg = self::extractFirstContentImage($rawContent);
        if ($firstImg !== '') {
            $candidates[] = $firstImg;
        }

        $defaultImg = isset($config['defaultOgImage']) ? (string) $config['defaultOgImage'] : '';
        if ($defaultImg !== '') {
            $candidates[] = $defaultImg;
        }

        foreach ($candidates as $candidate) {
            $abs = $urlResolver->absolutize($candidate);
            if ($abs !== '' && TextHelper::sanitizeUrl($abs, false) !== '') {
                return $abs;
            }
        }

        return '';
    }

    /**
     * @param array<string, mixed> $ctx
     * @return array<int, string>
     */
    public static function buildTags(array $ctx): array
    {
        $title = TextHelper::trim((string) ($ctx['og_title'] ?? $ctx['title'] ?? ''));
        $desc = TextHelper::trim((string) ($ctx['og_desc'] ?? $ctx['description'] ?? ''));
        $url = TextHelper::sanitizeUrl((string) ($ctx['url'] ?? ''), false);
        $siteName = TextHelper::trim((string) ($ctx['site_name'] ?? ''));
        $type = (string) ($ctx['og_type'] ?? 'website');
        if ($type !== 'article' && $type !== 'website') {
            $type = 'website';
        }
        $image = TextHelper::sanitizeUrl((string) ($ctx['og_image'] ?? ''), false);
        $twitterCard = (string) ($ctx['twitter_card'] ?? '');
        if ($twitterCard !== 'summary' && $twitterCard !== 'summary_large_image') {
            $twitterCard = $image !== '' ? 'summary_large_image' : 'summary';
        }
        $twitterHandle = TextHelper::trim((string) ($ctx['twitter_handle'] ?? ''));
        $published = TextHelper::trim((string) ($ctx['published_iso'] ?? ''));
        $modified = TextHelper::trim((string) ($ctx['modified_iso'] ?? ''));
        $author = TextHelper::trim((string) ($ctx['author_name'] ?? ''));
        $locale = TextHelper::trim((string) ($ctx['locale'] ?? 'zh_CN'));

        $tags = [];
        $tags[] = '<meta property="og:type" content="' . TextHelper::escHtml($type) . '" />';
        if ($siteName !== '') {
            $tags[] = '<meta property="og:site_name" content="' . TextHelper::escHtml($siteName) . '" />';
        }
        if ($title !== '') {
            $tags[] = '<meta property="og:title" content="' . TextHelper::escHtml($title) . '" />';
        }
        if ($desc !== '') {
            $tags[] = '<meta property="og:description" content="' . TextHelper::escHtml($desc) . '" />';
        }
        if ($url !== '') {
            $tags[] = '<meta property="og:url" content="' . TextHelper::escHtml($url) . '" />';
        }
        if ($locale !== '') {
            $tags[] = '<meta property="og:locale" content="' . TextHelper::escHtml($locale) . '" />';
        }
        if ($image !== '') {
            $imageAlt = TextHelper::trim((string) ($ctx['og_image_alt'] ?? $title));
            $tags[] = '<meta property="og:image" content="' . TextHelper::escHtml($image) . '" />';
            if ($imageAlt !== '') {
                $tags[] = '<meta property="og:image:alt" content="' . TextHelper::escHtml($imageAlt) . '" />';
            }
        }
        if ($type === 'article') {
            if ($published !== '') {
                $tags[] =
                    '<meta property="article:published_time" content="' . TextHelper::escHtml($published) . '" />';
            }
            if ($modified !== '') {
                $tags[] = '<meta property="article:modified_time" content="' . TextHelper::escHtml($modified) . '" />';
            }
            if ($author !== '') {
                $tags[] = '<meta property="article:author" content="' . TextHelper::escHtml($author) . '" />';
            }
        }

        $tags[] = '<meta name="twitter:card" content="' . TextHelper::escHtml($twitterCard) . '" />';
        if ($twitterHandle !== '') {
            $tags[] = '<meta name="twitter:site" content="' . TextHelper::escHtml($twitterHandle) . '" />';
        }
        if ($title !== '') {
            $tags[] = '<meta name="twitter:title" content="' . TextHelper::escHtml($title) . '" />';
        }
        if ($desc !== '') {
            $tags[] = '<meta name="twitter:description" content="' . TextHelper::escHtml($desc) . '" />';
        }
        if ($image !== '') {
            $imageAlt = TextHelper::trim((string) ($ctx['og_image_alt'] ?? $title));
            $tags[] = '<meta name="twitter:image" content="' . TextHelper::escHtml($image) . '" />';
            if ($imageAlt !== '') {
                $tags[] = '<meta name="twitter:image:alt" content="' . TextHelper::escHtml($imageAlt) . '" />';
            }
        }

        return $tags;
    }

    public static function extractFirstContentImage(string $raw): string
    {
        if ($raw === '') {
            return '';
        }

        if (preg_match('/!\[[^\]]*\]\(\s*([^)\s]+)(?:\s+["\'][^"\']*["\'])?\s*\)/u', $raw, $mdMatch) === 1) {
            $url = TextHelper::sanitizeUrl($mdMatch[1], true);
            if ($url !== '' && !self::isTrackerOrInlineImage($url)) {
                return $url;
            }
        }

        if (
            preg_match_all('/<img\b[^>]*\b(?:data-src|src)\s*=\s*["\']([^"\']+)["\'][^>]*>/i', $raw, $htmlMatches) > 0
        ) {
            foreach ($htmlMatches[1] as $src) {
                $url = TextHelper::sanitizeUrl((string) $src, true);
                if ($url !== '' && !self::isTrackerOrInlineImage($url)) {
                    return $url;
                }
            }
        }

        return '';
    }

    private static function isTrackerOrInlineImage(string $url): bool
    {
        $lower = strtolower($url);
        if (strpos($lower, 'data:') === 0) {
            return true;
        }
        if (preg_match('/(1x1|pixel|spacer|blank\.gif|gravatar\.com\/avatar)/i', $lower) === 1) {
            return true;
        }

        return false;
    }
}
