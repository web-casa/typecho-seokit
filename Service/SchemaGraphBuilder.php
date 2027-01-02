<?php

declare(strict_types=1);

namespace TypechoPlugin\SEOKit\Service;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * Connected Schema.org JSON-LD @graph builder following active rich-result types:
 * Organization/Person <-> WebSite <-> WebPage <-> Article/BlogPosting/... <-> BreadcrumbList.
 * Excludes retired or unsupported bare types (HowTo, SpecialAnnouncement, CourseInfo, bare QAPage).
 */
final class SchemaGraphBuilder
{
    public const POST_SCHEMA_TYPES = [
        '' => '默认（跟随系统：BlogPosting）',
        'BlogPosting' => 'BlogPosting（博客文章）',
        'Article' => 'Article（通用文章）',
        'TechArticle' => 'TechArticle（技术教程/文档）',
        'NewsArticle' => 'NewsArticle（新闻资讯）',
        'SoftwareApplication' => 'SoftwareApplication（软件/应用介绍）',
        'none' => '不输出正文 Schema'
    ];

    public const PAGE_SCHEMA_TYPES = [
        '' => '默认（WebPage）',
        'WebPage' => 'WebPage（普通网页）',
        'AboutPage' => 'AboutPage（关于页面）',
        'ContactPage' => 'ContactPage（联系页面）',
        'ProfilePage' => 'ProfilePage（个人主页）',
        'CollectionPage' => 'CollectionPage（聚合目录页）',
        'none' => '不输出页面 Schema'
    ];

    public const APP_CATEGORIES = [
        'UtilitiesApplication' => 'UtilitiesApplication（实用工具）',
        'DeveloperApplication' => 'DeveloperApplication（开发工具）',
        'WebApplication' => 'WebApplication（Web 应用）',
        'BusinessApplication' => 'BusinessApplication（商业/效率）',
        'MobileApplication' => 'MobileApplication（移动应用）',
        'GameApplication' => 'GameApplication（游戏）'
    ];

    public const APP_CURRENCIES = ['CNY', 'USD', 'EUR', 'JPY', 'HKD', 'GBP'];

    /**
     * Decode and validate software structured-data JSON payload.
     *
     * @param mixed $raw
     * @return array<string, string>
     */
    public static function normalizeSchemaData($raw): array
    {
        if (is_string($raw)) {
            $trimmed = TextHelper::trim($raw);
            if ($trimmed === '') {
                return [];
            }
            $decoded = json_decode($trimmed, true);
            $raw = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($raw)) {
            return [];
        }

        $category = TextHelper::trim((string) ($raw['app_category'] ?? ''));
        if ($category !== '' && !array_key_exists($category, self::APP_CATEGORIES)) {
            $category = 'UtilitiesApplication';
        }
        $os = TextHelper::substr(
            TextHelper::collapseWhitespace(strip_tags(TextHelper::cleanUtf8((string) ($raw['app_os'] ?? '')))),
            0,
            120
        );
        $price = TextHelper::trim((string) ($raw['app_price'] ?? ''));
        if ($price !== '' && preg_match('/^\d{1,9}(?:\.\d{1,2})?$/', $price) !== 1) {
            $price = '';
        }
        $currency = strtoupper(TextHelper::trim((string) ($raw['app_currency'] ?? '')));
        if ($currency !== '' && !in_array($currency, self::APP_CURRENCIES, true)) {
            $currency = 'CNY';
        }

        if ($os === '' && $price === '') {
            return [];
        }

        return [
            'app_category' => $category !== '' ? $category : 'UtilitiesApplication',
            'app_os' => $os,
            'app_price' => $price,
            'app_currency' => $currency !== '' ? $currency : 'CNY'
        ];
    }

    /**
     * @param array<string, mixed> $ctx
     * @return array<string, mixed>
     */
    public static function buildGraph(array $ctx): array
    {
        $siteUrl = rtrim((string) ($ctx['site_url'] ?? ''), '/');
        if ($siteUrl === '' || TextHelper::sanitizeUrl($siteUrl, false) === '') {
            return [];
        }

        $pageUrl = TextHelper::sanitizeUrl((string) ($ctx['page_url'] ?? $siteUrl . '/'), false);
        if ($pageUrl === '') {
            $pageUrl = $siteUrl . '/';
        }

        $siteName = TextHelper::trim((string) ($ctx['site_name'] ?? ''));
        $siteDesc = TextHelper::trim((string) ($ctx['site_desc'] ?? ''));
        $entityType = (string) ($ctx['entity_type'] ?? 'organization') === 'person' ? 'Person' : 'Organization';
        $entityName = TextHelper::trim((string) ($ctx['entity_name'] ?? ''));
        if ($entityName === '') {
            $entityName = $siteName;
        }
        $entityLogo = TextHelper::sanitizeUrl((string) ($ctx['entity_logo'] ?? ''), false);
        $sameAsRaw = isset($ctx['same_as']) && is_array($ctx['same_as']) ? $ctx['same_as'] : [];
        $sameAs = [];
        foreach ($sameAsRaw as $link) {
            if (is_string($link)) {
                $safe = TextHelper::sanitizeUrl($link, false);
                if ($safe !== '') {
                    $sameAs[] = $safe;
                }
            }
        }

        $entityId = $siteUrl . ($entityType === 'Person' ? '/#person' : '/#organization');
        $websiteId = $siteUrl . '/#website';
        $webpageId = $pageUrl . '#webpage';
        $breadcrumbId = $pageUrl . '#breadcrumb';
        $inLanguage = TextHelper::trim((string) ($ctx['in_language'] ?? 'zh-CN'));

        $graph = [];

        // 1. Organization / Person entity
        $publisher = [
            '@type' => $entityType,
            '@id' => $entityId,
            'name' => $entityName,
            'url' => $siteUrl . '/'
        ];
        if ($entityLogo !== '') {
            $logoObj = [
                '@type' => 'ImageObject',
                '@id' => $siteUrl . '/#logo',
                'url' => $entityLogo,
                'contentUrl' => $entityLogo
            ];
            $publisher[$entityType === 'Person' ? 'image' : 'logo'] = $logoObj;
        }
        if ($sameAs !== []) {
            $publisher['sameAs'] = $sameAs;
        }
        $graph[] = $publisher;

        // 2. WebSite entity
        $website = [
            '@type' => 'WebSite',
            '@id' => $websiteId,
            'url' => $siteUrl . '/',
            'name' => $siteName,
            'publisher' => ['@id' => $entityId],
            'inLanguage' => $inLanguage
        ];
        if ($siteDesc !== '') {
            $website['description'] = $siteDesc;
        }
        $searchTarget = TextHelper::trim((string) ($ctx['search_target'] ?? ''));
        if ($searchTarget !== '') {
            $website['potentialAction'] = [
                '@type' => 'SearchAction',
                'target' => $searchTarget,
                'query-input' => 'required name=search_term_string'
            ];
        }
        $graph[] = $website;

        // 3. BreadcrumbList (when items exist)
        $breadcrumbs = isset($ctx['breadcrumbs']) && is_array($ctx['breadcrumbs']) ? $ctx['breadcrumbs'] : [];
        $hasBreadcrumb = false;
        if (count($breadcrumbs) >= 2) {
            $listItems = [];
            $pos = 1;
            foreach ($breadcrumbs as $crumb) {
                if (!is_array($crumb)) {
                    continue;
                }
                $cName = TextHelper::trim((string) ($crumb['name'] ?? ''));
                $cUrl = TextHelper::sanitizeUrl((string) ($crumb['url'] ?? ''), false);
                if ($cName === '') {
                    continue;
                }
                $item = [
                    '@type' => 'ListItem',
                    'position' => $pos,
                    'name' => $cName
                ];
                if ($cUrl !== '') {
                    $item['item'] = $cUrl;
                }
                $listItems[] = $item;
                $pos++;
            }
            if (count($listItems) >= 2) {
                $graph[] = [
                    '@type' => 'BreadcrumbList',
                    '@id' => $breadcrumbId,
                    'itemListElement' => $listItems
                ];
                $hasBreadcrumb = true;
            }
        }

        // 4. WebPage / CollectionPage / SearchResultsPage / ProfilePage
        $archiveType = (string) ($ctx['archive_type'] ?? 'index');
        $customSchema = TextHelper::trim((string) ($ctx['schema_type'] ?? ''));
        if ($customSchema === 'none') {
            return [
                '@context' => 'https://schema.org',
                '@graph' => $graph
            ];
        }
        // Gracefully downgrade legacy bare QAPage selections to Article (avoids missing mainEntity errors).
        if ($archiveType === 'post' && $customSchema === 'QAPage') {
            $customSchema = 'Article';
        }

        $pageType = 'WebPage';
        if ($archiveType === 'search') {
            $pageType = 'SearchResultsPage';
        } elseif (
            $archiveType === 'category'
            || $archiveType === 'tag'
            || $archiveType === 'author'
            || $archiveType === 'date'
        ) {
            $pageType = 'CollectionPage';
        } elseif (
            $archiveType === 'page'
            && isset(self::PAGE_SCHEMA_TYPES[$customSchema])
            && $customSchema !== ''
            && $customSchema !== 'none'
        ) {
            $pageType = $customSchema;
        }

        $pageTitle = TextHelper::trim((string) ($ctx['title'] ?? $siteName));
        $pageDesc = TextHelper::trim((string) ($ctx['description'] ?? ''));
        $imageUrl = TextHelper::sanitizeUrl((string) ($ctx['image'] ?? ''), false);
        $publishedIso = TextHelper::trim((string) ($ctx['published_iso'] ?? ''));
        $modifiedIso = TextHelper::trim((string) ($ctx['modified_iso'] ?? ''));

        $webPage = [
            '@type' => $pageType,
            '@id' => $webpageId,
            'url' => $pageUrl,
            'name' => $pageTitle,
            'isPartOf' => ['@id' => $websiteId],
            'inLanguage' => $inLanguage
        ];
        if ($pageType === 'ProfilePage') {
            $webPage['mainEntity'] = ['@id' => $entityId];
        }
        if ($pageDesc !== '') {
            $webPage['description'] = $pageDesc;
        }
        $abstract = TextHelper::trim((string) ($ctx['abstract'] ?? ''));
        if ($archiveType === 'page' && $abstract !== '') {
            $webPage['abstract'] = TextHelper::substr($abstract, 0, 300);
        }
        if ($hasBreadcrumb) {
            $webPage['breadcrumb'] = ['@id' => $breadcrumbId];
        }
        if ($publishedIso !== '') {
            $webPage['datePublished'] = $publishedIso;
        }
        if ($modifiedIso !== '') {
            $webPage['dateModified'] = $modifiedIso;
        }
        if ($imageUrl !== '') {
            $webPage['primaryImageOfPage'] = [
                '@type' => 'ImageObject',
                '@id' => $pageUrl . '#primaryimage',
                'url' => $imageUrl,
                'contentUrl' => $imageUrl
            ];
        }
        $graph[] = $webPage;

        // 5. Article / BlogPosting / TechArticle / NewsArticle / SoftwareApplication for single posts
        if ($archiveType === 'post') {
            $articleType = 'BlogPosting';
            if (in_array(
                $customSchema,
                ['Article', 'BlogPosting', 'TechArticle', 'NewsArticle', 'SoftwareApplication'],
                true
            )) {
                $articleType = $customSchema;
            }

            $schemaData = self::normalizeSchemaData(
                $ctx['schema_data'] ?? [
                    'app_category' => $ctx['app_category'] ?? '',
                    'app_os' => $ctx['app_os'] ?? '',
                    'app_price' => $ctx['app_price'] ?? '',
                    'app_currency' => $ctx['app_currency'] ?? ''
                ]
            );
            $appPrice = $schemaData['app_price'] ?? '';

            // Avoid GSC "Missing field 'offers'" errors when SoftwareApplication lacks a verified price.
            if ($articleType === 'SoftwareApplication' && $appPrice === '') {
                $articleType = 'TechArticle';
            }

            $authorName = TextHelper::trim((string) ($ctx['author_name'] ?? ''));
            $authorUrl = TextHelper::sanitizeUrl((string) ($ctx['author_url'] ?? ''), false);
            $reuseSitePerson =
                $entityType === 'Person'
                && ($authorName === '' || TextHelper::strtolower($authorName) === TextHelper::strtolower($entityName));
            $authorRefId = '';
            if ($reuseSitePerson) {
                $authorRefId = $entityId;
            } elseif ($authorName !== '') {
                $authorRefId = $siteUrl . '/#author-' . md5($authorName);
                $authorNode = [
                    '@type' => 'Person',
                    '@id' => $authorRefId,
                    'name' => $authorName
                ];
                if ($authorUrl !== '') {
                    $authorNode['url'] = $authorUrl;
                }
                $graph[] = $authorNode;
            }

            $headline = TextHelper::trim((string) ($ctx['headline'] ?? $pageTitle));
            if ($articleType === 'SoftwareApplication') {
                $node = [
                    '@type' => 'SoftwareApplication',
                    '@id' => $pageUrl . '#software',
                    'name' => $headline,
                    'url' => $pageUrl,
                    'mainEntityOfPage' => ['@id' => $webpageId],
                    'applicationCategory' => $schemaData['app_category'] ?? 'UtilitiesApplication',
                    'publisher' => ['@id' => $entityId],
                    'offers' => [
                        '@type' => 'Offer',
                        'price' => $appPrice,
                        'priceCurrency' => $schemaData['app_currency'] ?? 'CNY'
                    ]
                ];
                if (($schemaData['app_os'] ?? '') !== '') {
                    $node['operatingSystem'] = $schemaData['app_os'];
                }
                if ($pageDesc !== '') {
                    $node['description'] = $pageDesc;
                }
                if ($abstract !== '') {
                    $node['abstract'] = TextHelper::substr($abstract, 0, 300);
                }
                if ($imageUrl !== '') {
                    $node['image'] = $imageUrl;
                }
                $graph[] = $node;
            } else {
                $article = [
                    '@type' => $articleType,
                    '@id' => $pageUrl . '#article',
                    'isPartOf' => ['@id' => $webpageId],
                    'mainEntityOfPage' => ['@id' => $webpageId],
                    'headline' => TextHelper::substr($headline, 0, 110),
                    'publisher' => ['@id' => $entityId],
                    'inLanguage' => $inLanguage
                ];
                if ($authorRefId !== '') {
                    $article['author'] = ['@id' => $authorRefId];
                }
                if ($publishedIso !== '') {
                    $article['datePublished'] = $publishedIso;
                }
                if ($modifiedIso !== '') {
                    $article['dateModified'] = $modifiedIso;
                }
                if ($pageDesc !== '') {
                    $article['description'] = $pageDesc;
                }
                if ($abstract !== '') {
                    $article['abstract'] = TextHelper::substr($abstract, 0, 300);
                }
                if ($imageUrl !== '') {
                    $article['image'] = [$imageUrl];
                }
                $categoryName = TextHelper::trim((string) ($ctx['category_name'] ?? ''));
                if ($categoryName !== '') {
                    $article['articleSection'] = [$categoryName];
                }
                $wordCount = isset($ctx['word_count']) ? (int) $ctx['word_count'] : 0;
                if ($wordCount > 0) {
                    $article['wordCount'] = $wordCount;
                }
                $graph[] = $article;
            }
        }

        return [
            '@context' => 'https://schema.org',
            '@graph' => $graph
        ];
    }

    /**
     * @param array<string, mixed> $graph
     */
    public static function renderScriptTag(array $graph): string
    {
        if ($graph === []) {
            return '';
        }
        $json = TextHelper::encodeJsonForScript($graph);
        if ($json === '') {
            return '';
        }

        return '<script type="application/ld+json">' . $json . '</script>';
    }
}
