<?php

declare(strict_types=1);

namespace TypechoPlugin\SEOKit\Service;

use Throwable;
use Typecho\Common;
use Typecho\Config;
use Typecho\Db;
use Typecho\Plugin\Exception as PluginException;
use Widget\Options;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

final class ConfigManager
{
    public const PLUGIN_NAME = 'SEOKit';
    public const VERSION = '1.2.1';
    public const SCHEMA_VERSION = 3;

    public const UI_MODES = ['simple', 'advanced'];
    public const HEAD_MODES = ['smart', 'hook_only'];
    public const ENTITY_TYPES = ['organization', 'person'];
    public const TITLE_SEPARATORS = ['-', '–', '—', '|', '·', '»', '•'];
    public const ROBOTS_SEARCH_POLICIES = ['allow', 'disallow'];
    public const ROBOTS_TRAIN_POLICIES = ['allow', 'disallow'];

    /**
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return [
            // UI & Simple Mode (8 core zero-barrier settings)
            'uiMode' => 'simple',
            'titleSeparator' => '-',
            'siteEntityType' => 'organization',
            'siteEntityName' => '',
            'siteEntityLogo' => '',
            'headMode' => 'smart',
            'enableSchema' => 1,
            'enableSocialCards' => 1,
            'defaultOgImage' => '',
            'noindexSearch' => 1,
            'noindexTags' => 1,
            'noindexAuthorDate' => 1,
            'noindexSubpages' => 0,
            'enableEditorMetabox' => 1,
            'enableLlmsTxt' => 1,

            // Module A: Search Appearance Templates
            'homeTitleTemplate' => '%%sitename%% %%sep%% %%sitedesc%%',
            'homeDescription' => '',
            'homeKeywords' => '',
            'postTitleTemplate' => '%%title%% %%sep%% %%sitename%%',
            'pageTitleTemplate' => '%%title%% %%sep%% %%sitename%%',
            'categoryTitleTemplate' => '%%category%% %%sep%% %%sitename%%',
            'tagTitleTemplate' => '%%tag%% %%sep%% %%sitename%%',
            'archiveTitleTemplate' => '%%title%% %%sep%% %%sitename%%',
            'searchTitleTemplate' => '搜索 "%%title%%" 的结果 %%sep%% %%sitename%%',
            'enableMetaKeywords' => 0,
            'sameAsLinks' => '',
            'twitterHandle' => '',

            // Module B: Crawl Optimization & Breadcrumbs
            'stripGenerator' => 1,
            'stripTemplate' => 1,
            'stripXmlRpc' => 1,
            'stripWlw' => 1,
            'stripPingback' => 0,
            'stripExtraFeeds' => 0,
            'breadcrumbSeparator' => '›',
            'breadcrumbHomeLabel' => '首页',
            'autoPrependBreadcrumbs' => 0,

            // Module C: Redirects & 404 Monitor
            'enableRedirects' => 1,
            'enableAutoRedirectOnSlugChange' => 1,
            'allowExternalRedirects' => 0,
            'enable404Monitor' => 1,
            'max404Logs' => 500,

            // Module D: AI / Agentic & Optional AI Draft Assistant
            'llmsKeyFacts' => '',
            'llmsContact' => '',
            'enableMarkdownDelivery' => 0,
            'enableMarkdownNegotiation' => 0,
            'enableAiAssistant' => 0,
            'aiApiEndpoint' => '',
            'aiApiKey' => '',
            'aiApiKeyOrigin' => '',
            'aiModel' => 'gpt-4o-mini',

            // Module E: Fallback Sitemap, Robots, Push & Data Retention (all route-conflicting OFF by default!)
            'enableFallbackSitemap' => 0,
            'enableRobotsRoute' => 0,
            'robotsAiSearchPolicy' => 'allow',
            'robotsAiTrainPolicy' => 'allow',
            'robotsContentSignal' => 0,
            'robotsExtra' => '',
            'enableIndexNow' => 0,
            'indexNowKey' => '',
            'enableBaiduPush' => 0,
            'baiduPushToken' => '',
            'dropDataOnDeactivate' => 0
        ];
    }

    /**
     * Safely load normalized plugin config.
     * Falls back to defaults only when config row is missing or unreadable (e.g., during first activate).
     *
     * @return array<string, mixed>
     */
    public static function load(?Options $options = null): array
    {
        $options = $options ?? Options::alloc();

        set_error_handler(static function (int $errno): bool {
            return $errno === E_WARNING || $errno === E_NOTICE;
        });
        try {
            $pluginConfig = $options->plugin(self::PLUGIN_NAME);
            $raw = is_object($pluginConfig) && method_exists($pluginConfig, 'toArray')
                ? $pluginConfig->toArray()
                : (array) $pluginConfig;
        } catch (PluginException $e) {
            return self::defaults();
        } finally {
            restore_error_handler();
        }

        if (!is_array($raw)) {
            return self::defaults();
        }
        /** @var array<string, mixed> $clean */
        $clean = [];
        foreach ($raw as $k => $v) {
            if (is_string($k)) {
                $clean[$k] = $v;
            }
        }

        return self::normalize($clean);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function normalize(array $input): array
    {
        $d = self::defaults();

        $uiMode = strtolower(TextHelper::trim(self::toString($input['uiMode'] ?? $d['uiMode'])));
        if (!in_array($uiMode, self::UI_MODES, true)) {
            $uiMode = 'simple';
        }

        $sep = TextHelper::trim(self::toString($input['titleSeparator'] ?? $d['titleSeparator']));
        if (!in_array($sep, self::TITLE_SEPARATORS, true)) {
            $sep = '-';
        }

        $entityType = strtolower(TextHelper::trim(self::toString($input['siteEntityType'] ?? $d['siteEntityType'])));
        if (!in_array($entityType, self::ENTITY_TYPES, true)) {
            $entityType = 'organization';
        }

        $headMode = strtolower(TextHelper::trim(self::toString($input['headMode'] ?? $d['headMode'])));
        if (!in_array($headMode, self::HEAD_MODES, true)) {
            $headMode = 'smart';
        }

        $max404Logs = self::toInt($input['max404Logs'] ?? $d['max404Logs'], 500);
        if ($max404Logs < 50) {
            $max404Logs = 50;
        } elseif ($max404Logs > 5000) {
            $max404Logs = 5000;
        }

        $robotsSearch = strtolower(TextHelper::trim(self::toString(
            $input['robotsAiSearchPolicy'] ?? $d['robotsAiSearchPolicy']
        )));
        if (!in_array($robotsSearch, self::ROBOTS_SEARCH_POLICIES, true)) {
            $robotsSearch = 'allow';
        }

        $robotsTrain = strtolower(TextHelper::trim(self::toString(
            $input['robotsAiTrainPolicy'] ?? $d['robotsAiTrainPolicy']
        )));
        if (!in_array($robotsTrain, self::ROBOTS_TRAIN_POLICIES, true)) {
            $robotsTrain = 'allow';
        }

        $indexNowKey = strtolower(TextHelper::trim(self::toString($input['indexNowKey'] ?? '')));
        if ($indexNowKey !== '' && preg_match('/^[a-f0-9]{32}$/', $indexNowKey) !== 1) {
            $indexNowKey = '';
        }

        $baiduToken = TextHelper::trim(self::toString($input['baiduPushToken'] ?? ''));
        if ($baiduToken !== '' && preg_match('/^[a-zA-Z0-9]{6,64}$/', $baiduToken) !== 1) {
            $baiduToken = '';
        }

        $twitter = TextHelper::trim(self::toString($input['twitterHandle'] ?? ''));
        if ($twitter !== '') {
            $twitter = '@' . ltrim($twitter, '@');
            if (preg_match('/^@[A-Za-z0-9_]{1,30}$/', $twitter) !== 1) {
                $twitter = '';
            }
        }

        $aiEndpoint = TextHelper::sanitizeUrl(self::toString($input['aiApiEndpoint'] ?? ''), false);
        if ($aiEndpoint !== '' && strpos(strtolower($aiEndpoint), 'https://') !== 0) {
            $aiEndpoint = '';
        }

        $aiModel = TextHelper::trim(self::toString($input['aiModel'] ?? $d['aiModel']));
        if ($aiModel === '' || preg_match('/^[A-Za-z0-9._:\/\-]{1,128}$/', $aiModel) !== 1) {
            $aiModel = 'gpt-4o-mini';
        }

        $breadcrumbSep = TextHelper::substr(
            TextHelper::trim(self::toString($input['breadcrumbSeparator'] ?? $d['breadcrumbSeparator'])),
            0,
            8
        );
        if ($breadcrumbSep === '') {
            $breadcrumbSep = '›';
        }

        $breadcrumbHome = TextHelper::substr(
            TextHelper::trim(self::toString($input['breadcrumbHomeLabel'] ?? $d['breadcrumbHomeLabel'])),
            0,
            32
        );
        if ($breadcrumbHome === '') {
            $breadcrumbHome = '首页';
        }

        return [
            'uiMode' => $uiMode,
            'titleSeparator' => $sep,
            'siteEntityType' => $entityType,
            'siteEntityName' => TextHelper::substr(
                TextHelper::cleanUtf8(TextHelper::trim(self::toString($input['siteEntityName'] ?? ''))),
                0,
                120
            ),
            'siteEntityLogo' => TextHelper::sanitizeUrl(self::toString($input['siteEntityLogo'] ?? ''), true),
            'headMode' => $headMode,
            'enableSchema' => self::toFlag($input['enableSchema'] ?? $d['enableSchema']),
            'enableSocialCards' => self::toFlag($input['enableSocialCards'] ?? $d['enableSocialCards']),
            'defaultOgImage' => TextHelper::sanitizeUrl(self::toString($input['defaultOgImage'] ?? ''), true),
            'noindexSearch' => self::toFlag($input['noindexSearch'] ?? $d['noindexSearch']),
            'noindexTags' => self::toFlag($input['noindexTags'] ?? $d['noindexTags']),
            'noindexAuthorDate' => self::toFlag($input['noindexAuthorDate'] ?? $d['noindexAuthorDate']),
            'noindexSubpages' => self::toFlag($input['noindexSubpages'] ?? $d['noindexSubpages']),
            'enableEditorMetabox' => self::toFlag($input['enableEditorMetabox'] ?? $d['enableEditorMetabox']),
            'enableLlmsTxt' => self::toFlag($input['enableLlmsTxt'] ?? $d['enableLlmsTxt']),

            'homeTitleTemplate' => self::normalizeTemplate(
                $input['homeTitleTemplate'] ?? $d['homeTitleTemplate'],
                (string) $d['homeTitleTemplate']
            ),
            'homeDescription' => TextHelper::substr(
                TextHelper::collapseWhitespace(TextHelper::cleanUtf8(self::toString($input['homeDescription'] ?? ''))),
                0,
                320
            ),
            'homeKeywords' => TextHelper::substr(
                TextHelper::collapseWhitespace(TextHelper::cleanUtf8(self::toString($input['homeKeywords'] ?? ''))),
                0,
                200
            ),
            'postTitleTemplate' => self::normalizeTemplate(
                $input['postTitleTemplate'] ?? $d['postTitleTemplate'],
                (string) $d['postTitleTemplate']
            ),
            'pageTitleTemplate' => self::normalizeTemplate(
                $input['pageTitleTemplate'] ?? $d['pageTitleTemplate'],
                (string) $d['pageTitleTemplate']
            ),
            'categoryTitleTemplate' => self::normalizeTemplate(
                $input['categoryTitleTemplate'] ?? $d['categoryTitleTemplate'],
                (string) $d['categoryTitleTemplate']
            ),
            'tagTitleTemplate' => self::normalizeTemplate(
                $input['tagTitleTemplate'] ?? $d['tagTitleTemplate'],
                (string) $d['tagTitleTemplate']
            ),
            'archiveTitleTemplate' => self::normalizeTemplate(
                $input['archiveTitleTemplate'] ?? $d['archiveTitleTemplate'],
                (string) $d['archiveTitleTemplate']
            ),
            'searchTitleTemplate' => self::normalizeTemplate(
                $input['searchTitleTemplate'] ?? $d['searchTitleTemplate'],
                (string) $d['searchTitleTemplate']
            ),
            'enableMetaKeywords' => self::toFlag($input['enableMetaKeywords'] ?? $d['enableMetaKeywords']),
            'sameAsLinks' => TextHelper::parseMultilineUrls(self::toString($input['sameAsLinks'] ?? '')),
            'twitterHandle' => $twitter,

            'stripGenerator' => self::toFlag($input['stripGenerator'] ?? $d['stripGenerator']),
            'stripTemplate' => self::toFlag($input['stripTemplate'] ?? $d['stripTemplate']),
            'stripXmlRpc' => self::toFlag($input['stripXmlRpc'] ?? $d['stripXmlRpc']),
            'stripWlw' => self::toFlag($input['stripWlw'] ?? $d['stripWlw']),
            'stripPingback' => self::toFlag($input['stripPingback'] ?? $d['stripPingback']),
            'stripExtraFeeds' => self::toFlag($input['stripExtraFeeds'] ?? $d['stripExtraFeeds']),
            'breadcrumbSeparator' => $breadcrumbSep,
            'breadcrumbHomeLabel' => $breadcrumbHome,
            'autoPrependBreadcrumbs' => self::toFlag($input['autoPrependBreadcrumbs'] ?? $d['autoPrependBreadcrumbs']),

            'enableRedirects' => self::toFlag($input['enableRedirects'] ?? $d['enableRedirects']),
            'enableAutoRedirectOnSlugChange' => self::toFlag(
                $input['enableAutoRedirectOnSlugChange'] ?? $d['enableAutoRedirectOnSlugChange']
            ),
            'allowExternalRedirects' => self::toFlag($input['allowExternalRedirects'] ?? $d['allowExternalRedirects']),
            'enable404Monitor' => self::toFlag($input['enable404Monitor'] ?? $d['enable404Monitor']),
            'max404Logs' => $max404Logs,

            'llmsKeyFacts' => self::normalizeMultiline(self::toString($input['llmsKeyFacts'] ?? '')),
            'llmsContact' => self::normalizeMultiline(self::toString($input['llmsContact'] ?? '')),
            'enableMarkdownDelivery' => self::toFlag($input['enableMarkdownDelivery'] ?? $d['enableMarkdownDelivery']),
            'enableMarkdownNegotiation' => self::toFlag(
                $input['enableMarkdownNegotiation'] ?? $d['enableMarkdownNegotiation']
            ),
            'enableAiAssistant' => self::toFlag($input['enableAiAssistant'] ?? $d['enableAiAssistant']),
            'aiApiEndpoint' => $aiEndpoint,
            'aiApiKey' => (string) preg_replace(
                '/[\r\n\t ]+/',
                '',
                TextHelper::trim(self::toString($input['aiApiKey'] ?? ''))
            ),
            'aiApiKeyOrigin' => TextHelper::trim(self::toString($input['aiApiKeyOrigin'] ?? '')),
            'aiModel' => $aiModel,

            'enableFallbackSitemap' => self::toFlag($input['enableFallbackSitemap'] ?? $d['enableFallbackSitemap']),
            'enableRobotsRoute' => self::toFlag($input['enableRobotsRoute'] ?? $d['enableRobotsRoute']),
            'robotsAiSearchPolicy' => $robotsSearch,
            'robotsAiTrainPolicy' => $robotsTrain,
            'robotsContentSignal' => self::toFlag($input['robotsContentSignal'] ?? $d['robotsContentSignal']),
            'robotsExtra' => self::normalizeMultiline(self::toString($input['robotsExtra'] ?? '')),
            'enableIndexNow' => self::toFlag($input['enableIndexNow'] ?? $d['enableIndexNow']),
            'indexNowKey' => $indexNowKey,
            'enableBaiduPush' => self::toFlag($input['enableBaiduPush'] ?? $d['enableBaiduPush']),
            'baiduPushToken' => $baiduToken,
            'dropDataOnDeactivate' => self::toFlag($input['dropDataOnDeactivate'] ?? $d['dropDataOnDeactivate'])
        ];
    }

    /**
     * Validate user-submitted config values. Returns Chinese error message or null when valid.
     *
     * @param array<string, mixed> $input
     */
    public static function validate(array $input): ?string
    {
        if (isset($input['uiMode']) && $input['uiMode'] !== '') {
            $mode = strtolower(TextHelper::trim(self::toString($input['uiMode'])));
            if (!in_array($mode, self::UI_MODES, true)) {
                return '界面模式参数无效。';
            }
        }

        if (isset($input['headMode']) && $input['headMode'] !== '') {
            $headMode = strtolower(TextHelper::trim(self::toString($input['headMode'])));
            if (!in_array($headMode, self::HEAD_MODES, true)) {
                return '头部接管模式参数无效。';
            }
        }

        $max404 = self::toInt($input['max404Logs'] ?? 500, -1);
        if (isset($input['max404Logs']) && $input['max404Logs'] !== '' && ($max404 < 50 || $max404 > 5000)) {
            return '404 日志保留上限必须在 50 到 5000 之间。';
        }

        $enableIndexNow = self::toFlag($input['enableIndexNow'] ?? 0) === 1;
        $key = strtolower(TextHelper::trim(self::toString($input['indexNowKey'] ?? '')));
        if ($key !== '' && preg_match('/^[a-f0-9]{32}$/', $key) !== 1) {
            return 'IndexNow Key 必须是 32 位小写十六进制字符（a-f0-9）。';
        }
        if ($enableIndexNow && $key === '') {
            return '启用 IndexNow 推送时必须填写有效的 32 位十六进制 Key。';
        }

        $enableBaidu = self::toFlag($input['enableBaiduPush'] ?? 0) === 1;
        $baiduToken = TextHelper::trim(self::toString($input['baiduPushToken'] ?? ''));
        if ($baiduToken !== '' && preg_match('/^[a-zA-Z0-9]{6,64}$/', $baiduToken) !== 1) {
            return '百度推送 Token 格式无效（仅允许 6-64 位字母与数字）。';
        }
        if ($enableBaidu && $baiduToken === '') {
            return '启用百度主动推送时必须填写有效的 Token。';
        }

        $enableAi = self::toFlag($input['enableAiAssistant'] ?? 0) === 1;
        $aiEndpoint = TextHelper::trim(self::toString($input['aiApiEndpoint'] ?? ''));
        if ($aiEndpoint !== '') {
            $safe = TextHelper::sanitizeUrl($aiEndpoint, false);
            if ($safe === '' || strpos(strtolower($safe), 'https://') !== 0) {
                return 'AI 接口地址必须为合法的 HTTPS URL（禁止 http:// 与 userinfo；请求期还将执行 DNS 公网 IP 防 SSRF 校验）。';
            }
            $host = strtolower(rtrim(trim((string) (parse_url($safe, PHP_URL_HOST) ?? ''), '[]'), '.'));
            if (
                $host === 'localhost'
                || substr($host, -10) === '.localhost'
                || filter_var($host, FILTER_VALIDATE_IP) !== false && !SafeHttpClient::isPublicIp($host)
            ) {
                return 'AI 接口地址禁止指向 localhost 或私网/保留 IP 地址。';
            }
        }
        if (
            isset($input['_aiKeyUnboundByOriginChange'])
            && self::toFlag($input['_aiKeyUnboundByOriginChange']) === 1
            && $enableAi
        ) {
            return '检测到 AI 接口域名已变更，旧 API Key 已自动解绑；请重新填写新服务地址对应的 API Key 后再启用。';
        }
        if ($enableAi && $aiEndpoint === '') {
            return '启用 AI 标题/摘要助手时必须填写合法的 HTTPS 接口地址。';
        }
        $aiKey = (string) preg_replace('/[\r\n\t ]+/', '', TextHelper::trim(self::toString($input['aiApiKey'] ?? '')));
        $aiKeyOrigin = TextHelper::trim(self::toString($input['aiApiKeyOrigin'] ?? ''));
        if ($enableAi && $aiKey !== '' && $aiKeyOrigin !== '' && self::extractOrigin($aiEndpoint) !== $aiKeyOrigin) {
            return '检测到 AI 接口域名与已保存 API Key 的绑定域名不一致，请重新填写 API Key。';
        }

        return null;
    }

    /**
     * Check whether two API endpoint URLs differ in scheme, host, or effective port.
     * Treats adding or clearing an endpoint as a change (fail-closed) so clearing then
     * re-setting an endpoint can never bypass key unbinding.
     */
    public static function hasEndpointOriginChanged(string $oldEndpoint, string $newEndpoint): bool
    {
        $oldClean = TextHelper::trim($oldEndpoint);
        $newClean = TextHelper::trim($newEndpoint);
        if ($oldClean === '' && $newClean === '') {
            return false;
        }
        if ($oldClean === '' || $newClean === '') {
            return true;
        }
        $oldOrigin = self::extractOrigin($oldClean);
        $newOrigin = self::extractOrigin($newClean);
        if ($oldOrigin === '' || $newOrigin === '') {
            return strtolower($oldClean) !== strtolower($newClean);
        }

        return $oldOrigin !== $newOrigin;
    }

    /**
     * Persist normalized plugin config safely without Typecho Query::rows() #param:N# double substitution.
     *
     * @param array<string, mixed> $normalized
     * @throws PluginException
     */
    public static function saveToDb(array $normalized): void
    {
        $useJson = version_compare(Common::VERSION, '1.3.0', '>=');
        $encoded = $useJson
            ? json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : serialize($normalized);
        if (!is_string($encoded) || $encoded === '') {
            throw new PluginException('无法编码 SEOKit 插件配置。');
        }

        $db = Db::get();
        $name = 'plugin:' . self::PLUGIN_NAME;
        $row = $db->fetchRow(
            $db->select('name')->from('table.options')->where('name = ? AND user = ?', $name, 0)->limit(1)
        );
        if (is_array($row)) {
            $q = $db->update('table.options');
            $q
                ->expression('value', $q->quoteValue($encoded), false)
                ->where('name = ? AND user = ?', $name, 0);
            $db->query($q);
        } else {
            $q = $db->insert('table.options');
            $q
                ->expression('name', $q->quoteValue($name), false)
                ->expression('value', $q->quoteValue($encoded), false)
                ->expression('user', $q->quoteValue(0), false);
            $db->query($q);
        }

        try {
            $pluginConfig = Options::alloc()->plugin(self::PLUGIN_NAME);
            if ($pluginConfig instanceof Config) {
                $pluginConfig->setDefault($normalized, true);
            }
        } catch (Throwable $e) {
            // Options widget may not be initialized or may not have loaded plugin:SEOKit yet.
        }
    }

    /**
     * Unified configuration persistence path shared by normal save, JSON import, and full backup restore.
     * Synchronizes routes, disables conflicting optional flags so config reflects actual ownership,
     * persists options, and bumps the public output cache version.
     *
     * @param array<string, mixed> $normalized
     * @return array{normalized: array<string, mixed>, skipped: array<string, string>}
     * @throws PluginException
     */
    public static function persistAndSyncRoutes(
        array $normalized,
        bool $skipConflicts = true,
        bool $invalidateEcosystem = true
    ): array {
        $skipped = RouteRegistrar::syncRoutes($normalized, $skipConflicts);
        if ($skipped !== []) {
            $conflictMap = [
                RouteRegistrar::ROUTE_LLMS => 'enableLlmsTxt',
                RouteRegistrar::ROUTE_MARKDOWN => 'enableMarkdownDelivery',
                RouteRegistrar::ROUTE_SITEMAP => 'enableFallbackSitemap',
                RouteRegistrar::ROUTE_SITEMAP_PAGE => 'enableFallbackSitemap',
                RouteRegistrar::ROUTE_ROBOTS => 'enableRobotsRoute',
                RouteRegistrar::ROUTE_INDEXNOW => 'enableIndexNow'
            ];
            foreach (array_keys($skipped) as $routeName) {
                if (isset($conflictMap[$routeName])) {
                    $normalized[$conflictMap[$routeName]] = 0;
                }
            }
        }
        self::saveToDb($normalized);
        PublicCache::bumpVersion();
        if ($invalidateEcosystem) {
            EcosystemBridge::purgeSpeedKitAll();
            EcosystemBridge::invalidateSitemapExpert(true);
        }

        return [
            'normalized' => $normalized,
            'skipped' => $skipped
        ];
    }

    public static function extractOrigin(string $url): string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return '';
        }
        $scheme = strtolower((string) $parts['scheme']);
        $host = strtolower(rtrim(trim((string) $parts['host'], '[]'), '.'));
        $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'http' ? 80 : 443);

        return $scheme . '://' . $host . ':' . (string) $port;
    }

    /**
     * Count active non-default top-level advanced configuration items for Simple Mode badge.
     *
     * @param array<string, mixed> $config
     */
    public static function countActiveAdvanced(array $config): int
    {
        $defaults = self::defaults();
        $keys = [
            'homeTitleTemplate',
            'homeDescription',
            'homeKeywords',
            'postTitleTemplate',
            'pageTitleTemplate',
            'categoryTitleTemplate',
            'tagTitleTemplate',
            'archiveTitleTemplate',
            'searchTitleTemplate',
            'enableMetaKeywords',
            'sameAsLinks',
            'twitterHandle',
            'stripGenerator',
            'stripTemplate',
            'stripXmlRpc',
            'stripWlw',
            'stripPingback',
            'stripExtraFeeds',
            'breadcrumbSeparator',
            'breadcrumbHomeLabel',
            'autoPrependBreadcrumbs',
            'enableRedirects',
            'enableAutoRedirectOnSlugChange',
            'allowExternalRedirects',
            'enable404Monitor',
            'max404Logs',
            'llmsKeyFacts',
            'llmsContact',
            'enableMarkdownDelivery',
            'enableMarkdownNegotiation',
            'enableAiAssistant',
            'enableFallbackSitemap',
            'enableRobotsRoute',
            'robotsAiSearchPolicy',
            'robotsAiTrainPolicy',
            'robotsContentSignal',
            'robotsExtra',
            'enableIndexNow',
            'enableBaiduPush',
            'dropDataOnDeactivate'
        ];

        $count = 0;
        foreach ($keys as $key) {
            if (($config[$key] ?? null) !== ($defaults[$key] ?? null)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Export config safely excluding secrets (AI API key, IndexNow key, Baidu token).
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public static function exportSafe(array $config): array
    {
        $safe = $config;
        unset(
            $safe['aiApiKey'],
            $safe['aiApiKeyOrigin'],
            $safe['aiApiEndpoint'],
            $safe['indexNowKey'],
            $safe['baiduPushToken']
        );

        return $safe;
    }

    /**
     * @param mixed $value
     */
    public static function toFlag($value): int
    {
        if (is_bool($value)) {
            return $value ? 1 : 0;
        }
        if (is_int($value) || is_float($value)) {
            return (int) $value !== 0 ? 1 : 0;
        }
        if (is_array($value)) {
            return in_array('1', $value, true) || in_array(1, $value, true) ? 1 : 0;
        }
        if (is_string($value)) {
            $lower = strtolower(TextHelper::trim($value));

            return in_array($lower, ['1', 'true', 'yes', 'on'], true) ? 1 : 0;
        }

        return 0;
    }

    /**
     * @param mixed $value
     */
    private static function toInt($value, int $fallback): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?[0-9]+$/', TextHelper::trim($value)) === 1) {
            return (int) TextHelper::trim($value);
        }
        if (is_float($value)) {
            return (int) $value;
        }

        return $fallback;
    }

    /**
     * @param mixed $value
     */
    private static function toString($value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return '';
    }

    /**
     * @param mixed $raw
     */
    private static function normalizeTemplate($raw, string $fallback): string
    {
        $str = TextHelper::substr(TextHelper::collapseWhitespace(TextHelper::cleanUtf8(self::toString($raw))), 0, 200);

        return $str === '' ? $fallback : $str;
    }

    private static function normalizeMultiline(string $raw): string
    {
        $raw = str_replace(["\r\n", "\r"], "\n", $raw);

        return TextHelper::trim(TextHelper::cleanUtf8($raw));
    }
}
