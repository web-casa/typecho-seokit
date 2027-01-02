<?php

declare(strict_types=1);

namespace TypechoPlugin\SEOKit\Service;

use Throwable;
use Typecho\Db;
use Widget\Archive;
use Widget\Options;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * Orchestrates front-end SEO metadata output across Typecho 1.2.1, 1.3.0, and master:
 * - Archive::headerOptions filter (suppresses native duplicate description/keywords/social + Crawl Optimization)
 * - Archive::header output (<!-- SEOKit -->...<!-- /SEOKit -->)
 * - Archive::beforeRender / afterRender bounded fail-open <head> rewriter (smart mode only)
 */
final class HeadManager
{
    /** @var bool */
    private static bool $headerHookFired = false;

    /** @var int|null */
    private static ?int $ownBufferLevel = null;

    /** @var string */
    private static string $pendingTitle = '';

    /** @var string */
    private static string $pendingHeadBlock = '';

    /**
     * Hook: Widget\Archive::headerOptions (compatible with both 1.2.1 magic call & 1.3.0 filter())
     *
     * @param array<string, mixed> $allows
     * @param object $archive
     * @param mixed $lastResult
     * @return array<string, mixed>
     */
    public static function filterHeaderOptions(array $allows, object $archive, $lastResult = null): array
    {
        $current = is_array($lastResult) ? $lastResult : $allows;
        $options = Options::alloc();
        $config = ConfigManager::load($options);
        $willEmitSeokit = (string) $config['headMode'] === 'smart' || SynergyDetector::checkThemeCallsHeader($options);

        // Only suppress native tags when SEOKit is actually enabled to replace them.
        if ($willEmitSeokit) {
            $current['description'] = '';
            if ((int) $config['enableMetaKeywords'] === 1) {
                $current['keywords'] = '';
            }
            if ((int) $config['enableSocialCards'] === 1 && array_key_exists('social', $current)) {
                $current['social'] = 0;
            }
        }

        // Crawl Optimization cleanup
        if ((int) $config['stripGenerator'] === 1) {
            $current['generator'] = '';
        }
        if ((int) $config['stripTemplate'] === 1) {
            $current['template'] = '';
        }
        if ((int) $config['stripXmlRpc'] === 1) {
            $current['xmlrpc'] = '';
        }
        if ((int) $config['stripWlw'] === 1) {
            $current['wlw'] = '';
        }
        if ((int) $config['stripPingback'] === 1) {
            $current['pingback'] = '';
        }
        if ((int) $config['stripExtraFeeds'] === 1) {
            $current['rss1'] = '';
            $current['atom'] = '';
        }

        return $current;
    }

    /**
     * Hook: Widget\Archive::header
     *
     * @param string $header
     * @param object $archive
     */
    public static function renderHeader(string $header, object $archive): void
    {
        self::$headerHookFired = true;
        if (!$archive instanceof Archive || $archive->is('feed')) {
            return;
        }

        try {
            $built = self::buildHeadPayload($archive);
            self::$pendingTitle = $built['title'];
            self::$pendingHeadBlock = $built['block'];
            if ($built['block'] !== '') {
                echo "\n" . $built['block'] . "\n";
            }
        } catch (Throwable $e) {
            // Never break page rendering.
        }
    }

    /**
     * Hook: Widget\Archive::beforeRender
     *
     * @param object $archive
     */
    public static function beforeRender(object $archive): void
    {
        self::$headerHookFired = false;
        self::$ownBufferLevel = null;
        self::$pendingTitle = '';
        self::$pendingHeadBlock = '';

        if (PHP_SAPI === 'cli' || !$archive instanceof Archive) {
            return;
        }
        if ($archive->is('feed')) {
            return;
        }
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if ($method !== 'GET' && $method !== 'HEAD') {
            return;
        }

        $options = Options::alloc();
        $config = ConfigManager::load($options);
        if ((string) $config['headMode'] !== 'smart') {
            return;
        }

        // Typecho buffers headers in an outer ob_start callback, so inspect Response/Options directly.
        $optCt = strtolower(is_string($options->contentType) ? $options->contentType : 'text/html');
        if (
            $optCt !== ''
            && strpos($optCt, 'text/html') === false
            && strpos($optCt, 'application/xhtml+xml') === false
        ) {
            return;
        }

        try {
            $built = self::buildHeadPayload($archive);
            self::$pendingTitle = $built['title'];
            self::$pendingHeadBlock = $built['block'];
        } catch (Throwable $e) {
            return;
        }

        ob_start(static function (string $buffer): string {
            $headers = !headers_sent() ? headers_list() : [];
            $headers = array_merge($headers, self::collectResponseHeaders());

            return HeadRewriter::rewrite(
                $buffer,
                self::$pendingTitle,
                self::$pendingHeadBlock,
                $headers,
                self::$headerHookFired
            );
        });
        self::$ownBufferLevel = ob_get_level();
    }

    /**
     * Read pending headers stored on Typecho\Response before outer buffer flushes them.
     *
     * @return array<int, string>
     */
    private static function collectResponseHeaders(): array
    {
        $out = [];
        try {
            $response = \Typecho\Response::getInstance();
            $ref = new \ReflectionProperty($response, 'headers');
            if (PHP_VERSION_ID < 80100) {
                $ref->setAccessible(true);
            }
            $raw = $ref->getValue($response);
            if (is_array($raw)) {
                foreach ($raw as $k => $v) {
                    if (is_string($k) && is_string($v)) {
                        $out[] = $k . ': ' . $v;
                    }
                }
            }
        } catch (Throwable $e) {
            return [];
        }

        return $out;
    }

    /**
     * Hook: Widget\Archive::afterRender
     *
     * @param object $archive
     */
    public static function afterRender(object $archive): void
    {
        if (self::$ownBufferLevel !== null && ob_get_level() === self::$ownBufferLevel) {
            @ob_end_flush();
        }
        self::$ownBufferLevel = null;
    }

    /**
     * Build complete SEO head payload (computed title + wrapped HTML meta/OG/JSON-LD block) for an Archive widget.
     *
     * @return array{title: string, block: string, breadcrumbs: array<int, array{name: string, url: string}>}
     */
    public static function buildHeadPayload(Archive $archive, ?Options $options = null, ?Db $db = null): array
    {
        $options = $options ?? Options::alloc();
        $db = $db ?? Db::get();
        $config = ConfigManager::load($options);
        $urlResolver = new TrustedUrlResolver($db, $options);
        $siteUrl = $urlResolver->siteUrl() ?? '';
        $siteName = is_string($options->title) ? TextHelper::trim($options->title) : '';
        $siteDesc = is_string($options->description) ? TextHelper::trim($options->description) : '';
        $siteOffset = (int) $options->timezone;
        $sep = (string) $config['titleSeparator'];

        $archiveType = self::detectArchiveType($archive);
        $currentPage = max(1, $archive->getCurrentPage());
        $objectId = 0;
        $meta = MetaRepository::emptyMeta($archiveType === 'page' ? 'page' : 'post', 0);
        $fields = [];
        $rawContent = '';
        $attachmentImages = [];
        $isPasswordProtected = false;
        $publishedIso = '';
        $modifiedIso = '';
        $authorName = '';
        $authorUrl = '';
        $categoryName = '';
        $primaryTitle = self::safeArchiveTitle($archive);
        $termDesc = '';
        $breadcrumbs = [
            ['name' => (string) $config['breadcrumbHomeLabel'], 'url' => $siteUrl !== '' ? $siteUrl . '/' : '/']
        ];

        if ($archiveType === 'post' || $archiveType === 'page') {
            $objectId = isset($archive->cid) ? (int) $archive->cid : 0;
            $meta = MetaRepository::find($db, $archiveType, $objectId) ?? MetaRepository::emptyMeta(
                $archiveType,
                $objectId
            );
            $fields = MetaRepository::loadContentFields($db, $objectId);
            $isPasswordProtected = $archive->hidden || isset($archive->password) && (string) $archive->password !== '';
            if (!$isPasswordProtected) {
                $rawContent = self::fetchRawContentText($db, $objectId);
                $attachmentImages = self::fetchImageAttachmentUrls($archive);
            }
            $created = isset($archive->created) ? (int) $archive->created : 0;
            $modified = isset($archive->modified) ? (int) $archive->modified : $created;
            if ($created > 0) {
                $publishedIso = TextHelper::formatW3cDatetime($created, $siteOffset);
                $modifiedIso = TextHelper::formatW3cDatetime(max($created, $modified), $siteOffset);
            }
            if (is_object($archive->author)) {
                $authorName = TextHelper::trim((string) ($archive->author->screenName ?? ''));
                $authorWebsite = TextHelper::sanitizeUrl((string) ($archive->author->url ?? ''), false);
                if ($authorWebsite !== '') {
                    $authorUrl = $authorWebsite;
                } elseif ((int) $config['noindexAuthorDate'] === 0) {
                    $rawAuthorUrl = (string) ($archive->author->permalink ?? '');
                    if ($rawAuthorUrl !== '') {
                        $authorUrl = $urlResolver->rebaseToTrustedOrigin($rawAuthorUrl) ?? '';
                    }
                }
            }

            if ($archiveType === 'post') {
                $cats = $archive->categories;
                if ($cats !== [] && is_array($cats[0])) {
                    $categoryName = TextHelper::trim((string) ($cats[0]['name'] ?? ''));
                    $catMid = (int) ($cats[0]['mid'] ?? 0);
                    foreach ($urlResolver->categoryTrail($catMid) as $crumb) {
                        $breadcrumbs[] = $crumb;
                    }
                }
            }

            $crumbTitle = TextHelper::trim((string) $meta['breadcrumb_title']);
            $postTitle = TextHelper::trim((string) ($archive->title ?? $primaryTitle));
            $selfTrusted = self::resolveCanonical($archive, $archiveType, $meta, $fields, $urlResolver, $objectId);
            $breadcrumbs[] = ['name' => $crumbTitle !== '' ? $crumbTitle : $postTitle, 'url' => $selfTrusted];
            $primaryTitle = $postTitle;
        } elseif ($archiveType === 'category' || $archiveType === 'tag') {
            $slug = self::safeArchiveSlug($archive);
            $termRow = self::fetchTermRow($db, $archiveType, $slug);
            if ($termRow !== null) {
                $objectId = (int) $termRow['mid'];
                $primaryTitle = TextHelper::trim((string) $termRow['name']);
                $termDesc = TextHelper::collapseWhitespace(strip_tags((string) ($termRow['description'] ?? '')));
                $meta = MetaRepository::find($db, $archiveType, $objectId) ?? MetaRepository::emptyMeta(
                    $archiveType,
                    $objectId
                );
                if ($archiveType === 'category') {
                    foreach ($urlResolver->categoryTrail($objectId) as $crumb) {
                        $breadcrumbs[] = $crumb;
                    }
                } else {
                    $termUrl = $urlResolver->termUrl($termRow) ?? '';
                    $breadcrumbs[] = ['name' => $primaryTitle, 'url' => $termUrl];
                }
            }
        } elseif ($archiveType === 'search') {
            $breadcrumbs[] = ['name' => '搜索：' . $primaryTitle, 'url' => ''];
        } elseif ($archiveType === 'index') {
            $breadcrumbs = [];
        }

        $plainText = TextHelper::markdownToPlainText($rawContent);
        $autoExcerpt = $plainText !== '' ? TextHelper::truncate($plainText, 155) : '';
        $wordCount = TextHelper::countContentUnits($plainText);

        $vars = [
            'title' => $primaryTitle,
            'sitename' => $siteName,
            'sitedesc' => $siteDesc,
            'sep' => $sep,
            'category' => $archiveType === 'category' ? $primaryTitle : $categoryName,
            'tag' => $archiveType === 'tag' ? $primaryTitle : '',
            'excerpt' => $autoExcerpt,
            'author' => $authorName,
            'page' => $currentPage
        ];

        $titleTemplate = self::pickTitleTemplate($archiveType, $config);
        $customTitle = TextHelper::trim((string) $meta['seo_title']);
        if ($customTitle !== '') {
            $finalTitle = TemplateVars::render($customTitle, $vars);
        } elseif ($archiveType === 'index' && $currentPage === 1 && $siteName !== '') {
            $finalTitle = TemplateVars::render((string) $config['homeTitleTemplate'], $vars);
        } else {
            $finalTitle = TemplateVars::render($titleTemplate, $vars);
        }
        if ($finalTitle === '') {
            $finalTitle = $siteName;
        }
        if (
            $currentPage > 1
            && strpos($customTitle !== '' ? $customTitle : $titleTemplate, '%%page%%') === false
            && strpos($finalTitle, '第 ' . (string) $currentPage . ' 页') === false
        ) {
            $finalTitle = TextHelper::collapseWhitespace(
                $finalTitle . ' ' . $sep . ' 第 ' . (string) $currentPage . ' 页'
            );
        }

        // Description resolution
        $customDesc = TextHelper::trim((string) $meta['seo_desc']);
        if ($customDesc !== '') {
            $finalDesc = TemplateVars::render($customDesc, $vars);
        } elseif ($archiveType === 'index') {
            $homeDesc = TextHelper::trim((string) $config['homeDescription']);
            $finalDesc = $homeDesc !== '' ? $homeDesc : $siteDesc;
        } elseif ($archiveType === 'category' || $archiveType === 'tag') {
            $finalDesc = $termDesc !== '' ? TextHelper::truncate($termDesc, 160) : '';
        } elseif ($archiveType === 'post' || $archiveType === 'page') {
            $finalDesc = $isPasswordProtected ? '' : $autoExcerpt;
        } else {
            $finalDesc = $siteDesc;
        }
        if ($currentPage > 1 && $customDesc === '' && $finalDesc !== '') {
            $finalDesc = TextHelper::truncate($finalDesc . '（第 ' . (string) $currentPage . ' 页）', 170);
        }

        // Robots directive
        $robots = EligibilityPolicy::resolveRobotsDirective(
            $archiveType,
            $currentPage,
            $config,
            $meta,
            $fields,
            $isPasswordProtected
        );

        // Canonical URL (strictly derived from trusted siteUrl)
        $canonicalUrl = '';
        if ($archiveType !== '404' && $archiveType !== 'search' && $siteUrl !== '') {
            $canonicalUrl = self::resolveCanonical($archive, $archiveType, $meta, $fields, $urlResolver, $objectId);
        }

        $tags = [];
        $tags[] = '<meta name="robots" content="' . TextHelper::escHtml($robots) . '" />';
        if ($finalDesc !== '') {
            $tags[] = '<meta name="description" content="' . TextHelper::escHtml($finalDesc) . '" />';
        }

        if ((int) $config['enableMetaKeywords'] === 1 && !$isPasswordProtected) {
            $kw = '';
            if ($archiveType === 'index') {
                $kw = TextHelper::trim((string) $config['homeKeywords']);
            } elseif ($meta['focus_kw'] !== '') {
                $kwParts = [(string) $meta['focus_kw']];
                if ($meta['secondary_kw'] !== '') {
                    $kwParts[] = (string) $meta['secondary_kw'];
                }
                $kw = implode(', ', $kwParts);
            }
            if ($kw !== '') {
                $tags[] = '<meta name="keywords" content="' . TextHelper::escHtml($kw) . '" />';
            }
        }

        if ($canonicalUrl !== '') {
            $tags[] = '<link rel="canonical" href="' . TextHelper::escHtml($canonicalUrl) . '" />';
        }

        // Optional alternate Markdown link: strictly shares EligibilityPolicy::isMarkdownEligible()
        // with PublicAction::markdown() so <head> never advertises a 404 Markdown URL.
        if (
            (int) $config['enableMarkdownDelivery'] === 1
            && ($archiveType === 'post' || $archiveType === 'page')
            && $objectId > 0
        ) {
            $mdRow = $db->fetchRow(
                $db
                    ->select('cid', 'slug', 'created', 'type', 'status', 'password')
                    ->from('table.contents')
                    ->where('cid = ?', $objectId)
                    ->limit(1)
            );
            if (is_array($mdRow)) {
                $mdCatMids = [];
                if ($archiveType === 'post' && is_array($archive->categories)) {
                    foreach ($archive->categories as $cItem) {
                        if (is_array($cItem) && isset($cItem['mid'])) {
                            $mdCatMids[] = (int) $cItem['mid'];
                        }
                    }
                }
                $selfUrlForMd = $urlResolver->contentUrl($mdRow, $mdCatMids) ?? '';
                if (
                    $selfUrlForMd !== ''
                    && EligibilityPolicy::isMarkdownEligible(
                        $mdRow,
                        $meta,
                        $fields,
                        $selfUrlForMd,
                        time(),
                        $urlResolver
                    )
                ) {
                    $mdUrl = $urlResolver->endpointUrl('seokit-md/' . $objectId . '.md');
                    if ($mdUrl !== null) {
                        $tags[] =
                            '<link rel="alternate" type="text/markdown" href="' . TextHelper::escHtml($mdUrl) . '" />';
                    }
                }
            }
        }

        // Open Graph & Twitter/X Cards
        $coverImage = '';
        if ((int) $config['enableSocialCards'] === 1 && !$isPasswordProtected && $archiveType !== '404') {
            $coverImage = SocialCardBuilder::resolveCoverImage(
                $meta,
                $fields,
                $attachmentImages,
                $rawContent,
                $config,
                $urlResolver
            );
            $socialTags = SocialCardBuilder::buildTags([
                'og_type' => $archiveType === 'post' || $archiveType === 'page' ? 'article' : 'website',
                'og_title' => TextHelper::trim((string) $meta['og_title']) !== ''
                    ? (string) $meta['og_title']
                    : $finalTitle,
                'og_desc' => TextHelper::trim((string) $meta['og_desc']) !== ''
                    ? (string) $meta['og_desc']
                    : $finalDesc,
                'url' => $canonicalUrl !== '' ? $canonicalUrl : ($siteUrl !== '' ? $siteUrl . '/' : ''),
                'site_name' => $siteName,
                'og_image' => $coverImage,
                'twitter_card' => (string) $meta['twitter_card'],
                'twitter_handle' => (string) $config['twitterHandle'],
                'published_iso' => $publishedIso,
                'modified_iso' => $modifiedIso,
                'author_name' => $authorName
            ]);
            foreach ($socialTags as $st) {
                $tags[] = $st;
            }
        }

        // Connected Schema.org @graph
        if ((int) $config['enableSchema'] === 1 && !$isPasswordProtected && $archiveType !== '404' && $siteUrl !== '') {
            $sameAsRaw = (string) $config['sameAsLinks'];
            $sameAs = $sameAsRaw !== ''
                ? array_values(array_filter(explode("\n", $sameAsRaw), static function (string $s): bool {
                    return $s !== '';
                }))
                : [];
            $logoAbs = (string) $config['siteEntityLogo'] !== ''
                ? $urlResolver->absolutize((string) $config['siteEntityLogo'])
                : '';
            $searchBase = $urlResolver->indexBaseUrl();
            $searchTarget = $searchBase !== null ? $searchBase . '/search/{search_term_string}/' : '';

            $graph = SchemaGraphBuilder::buildGraph([
                'site_url' => $siteUrl,
                'page_url' => $canonicalUrl !== '' ? $canonicalUrl : $siteUrl . '/',
                'site_name' => $siteName,
                'site_desc' => $siteDesc,
                'entity_type' => (string) $config['siteEntityType'],
                'entity_name' => (string) $config['siteEntityName'],
                'entity_logo' => $logoAbs,
                'same_as' => $sameAs,
                'search_target' =>
                    $archiveType === 'index' && (int) $config['noindexSearch'] === 0 ? $searchTarget : '',
                'archive_type' => $archiveType,
                'schema_type' => (string) $meta['schema_type'],
                'schema_data' => (string) ($meta['schema_data'] ?? ''),
                'title' => $finalTitle,
                'headline' => $primaryTitle,
                'description' => $finalDesc,
                'abstract' => TextHelper::trim((string) ($meta['geo_summary'] ?? '')),
                'image' => $coverImage,
                'published_iso' => $publishedIso,
                'modified_iso' => $modifiedIso,
                'author_name' => $authorName,
                'author_url' => $authorUrl,
                'category_name' => $categoryName,
                'word_count' => $wordCount,
                'breadcrumbs' => $breadcrumbs
            ]);
            $script = SchemaGraphBuilder::renderScriptTag($graph);
            if ($script !== '') {
                $tags[] = $script;
            }
        }

        if ((int) $config['autoPrependBreadcrumbs'] === 1 && count($breadcrumbs) >= 2) {
            $tags[] = BreadcrumbBuilder::renderStyleTag();
        }

        $block = HeadRewriter::MARKER_START . "\n" . implode("\n", $tags) . "\n" . HeadRewriter::MARKER_END;

        return [
            'title' => $finalTitle,
            'block' => $block,
            'breadcrumbs' => $breadcrumbs
        ];
    }

    /**
     * Optional content filter to prepend breadcrumb HTML onto single posts.
     *
     * @param mixed $archive
     * @param mixed $lastResult
     */
    public static function filterContentBreadcrumbs(string $text, $archive, $lastResult = null): string
    {
        $input = $lastResult === null ? $text : (string) $lastResult;
        if (!$archive instanceof Archive || !$archive->is('single')) {
            return $input;
        }
        $config = ConfigManager::load();
        if ((int) $config['autoPrependBreadcrumbs'] !== 1) {
            return $input;
        }
        try {
            $built = self::buildHeadPayload($archive);
            $html = BreadcrumbBuilder::renderHtml($built['breadcrumbs'], (string) $config['breadcrumbSeparator']);

            return $html !== '' ? $html . "\n" . $input : $input;
        } catch (Throwable $e) {
            return $input;
        }
    }

    /**
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $fields
     */
    private static function resolveCanonical(
        Archive $archive,
        string $archiveType,
        array $meta,
        array $fields,
        TrustedUrlResolver $resolver,
        int $objectId
    ): string {
        $currentPage = max(1, $archive->getCurrentPage());
        if ($currentPage > 1 && in_array($archiveType, ['index', 'category', 'tag', 'author', 'date'], true)) {
            $pagedUrl = $resolver->archivePaginatedUrl($archive, $archiveType, $currentPage);
            if ($pagedUrl !== null) {
                return $pagedUrl;
            }
        }

        $custom = TextHelper::trim((string) ($meta['canonical_url'] ?? ''));
        if ($custom === '' && isset($fields['canonical']) && is_string($fields['canonical'])) {
            $custom = TextHelper::trim($fields['canonical']);
        }
        if ($custom !== '') {
            $abs = $resolver->absolutize($custom);
            if ($abs !== '' && TextHelper::sanitizeUrl($abs, false) !== '') {
                return $abs;
            }
        }

        if ($archiveType === 'index' && $currentPage === 1) {
            return $resolver->homeUrl() ?? '';
        }

        $rawUrl = '';
        $archiveUrlVal = $archive->getArchiveUrl();
        if (is_string($archiveUrlVal) && $archiveUrlVal !== '') {
            $rawUrl = $archiveUrlVal;
        } elseif ($archiveType === 'post' || $archiveType === 'page') {
            $perm = $archive->permalink;
            if (is_string($perm) && $perm !== '') {
                $rawUrl = $perm;
            }
        }

        if ($rawUrl !== '') {
            $rebased = $resolver->rebaseToTrustedOrigin($rawUrl);
            if ($rebased !== null) {
                return $rebased;
            }
        }

        if (($archiveType === 'post' || $archiveType === 'page') && $objectId > 0) {
            $row = Db::get()->fetchRow(
                Db::get()
                    ->select('cid', 'slug', 'created', 'type')
                    ->from('table.contents')
                    ->where('cid = ?', $objectId)
                    ->limit(1)
            );
            if (is_array($row)) {
                return $resolver->contentUrl($row) ?? '';
            }
        }

        return $resolver->homeUrl() ?? '';
    }

    private static function detectArchiveType(Archive $archive): string
    {
        if ($archive->is('index')) {
            return 'index';
        }
        foreach (['post', 'page', 'category', 'tag', 'author', 'date', 'search', 'attachment', '404'] as $type) {
            if ($archive->is($type)) {
                return $type;
            }
        }

        // During Archive::singleHandle(), plainExcerpt triggers contentEx while archiveType is still 'single'.
        if ($archive->is('single')) {
            $rowType = is_string($archive->type) ? $archive->type : '';
            if ($rowType === 'page' || $rowType === 'page_draft') {
                return 'page';
            }
            if ($rowType === 'attachment') {
                return 'attachment';
            }

            return 'post';
        }

        return 'index';
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function pickTitleTemplate(string $archiveType, array $config): string
    {
        switch ($archiveType) {
            case 'post':
                return (string) $config['postTitleTemplate'];
            case 'page':
                return (string) $config['pageTitleTemplate'];
            case 'category':
                return (string) $config['categoryTitleTemplate'];
            case 'tag':
                return (string) $config['tagTitleTemplate'];
            case 'search':
                return (string) $config['searchTitleTemplate'];
            case 'index':
                return (string) $config['homeTitleTemplate'];
            default:
                return (string) $config['archiveTitleTemplate'];
        }
    }

    private static function safeArchiveTitle(Archive $archive): string
    {
        try {
            $t = $archive->getArchiveTitle();

            return is_string($t) ? TextHelper::trim($t) : '';
        } catch (Throwable $e) {
            return '';
        }
    }

    private static function safeArchiveSlug(Archive $archive): string
    {
        try {
            $s = $archive->getArchiveSlug();

            return is_string($s) ? TextHelper::trim($s) : '';
        } catch (Throwable $e) {
            return '';
        }
    }

    private static function fetchRawContentText(Db $db, int $cid): string
    {
        if ($cid <= 0) {
            return '';
        }
        $row = $db->fetchRow($db->select('text')->from('table.contents')->where('cid = ?', $cid)->limit(1));

        return is_array($row) && isset($row['text']) ? (string) $row['text'] : '';
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function fetchTermRow(Db $db, string $type, string $slug): ?array
    {
        if ($slug === '') {
            return null;
        }
        $row = $db->fetchRow(
            $db
                ->select('mid', 'name', 'slug', 'type', 'description', 'parent')
                ->from('table.metas')
                ->where('type = ? AND slug = ?', $type, $slug)
                ->limit(1)
        );

        return is_array($row) && $row !== [] ? $row : null;
    }

    /**
     * @return array<int, string>
     */
    private static function fetchImageAttachmentUrls(Archive $archive): array
    {
        $urls = [];
        try {
            $attachments = $archive->attachments(10);
            while ($attachments->next()) {
                $att = $attachments->attachment;
                if (is_object($att) && isset($att->isImage) && (bool) $att->isImage && isset($att->url)) {
                    $u = TextHelper::sanitizeUrl((string) $att->url, true);
                    if ($u !== '') {
                        $urls[] = $u;
                    }
                }
            }
        } catch (Throwable $e) {
            return [];
        }

        return $urls;
    }
}
