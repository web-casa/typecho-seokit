<?php

declare(strict_types=1);

namespace TypechoPlugin\SEOKit;

use Throwable;
use Typecho\Db;
use Typecho\Plugin as TypechoPlugin;
use Typecho\Plugin\Exception as PluginException;
use Typecho\Plugin\PluginInterface;
use Typecho\Widget\Helper\Form;
use TypechoPlugin\SEOKit\Service\BackupRestoreService;
use TypechoPlugin\SEOKit\Service\BreadcrumbBuilder;
use TypechoPlugin\SEOKit\Service\ConfigManager;
use TypechoPlugin\SEOKit\Service\ContentLifecycle;
use TypechoPlugin\SEOKit\Service\DatabaseMigrator;
use TypechoPlugin\SEOKit\Service\DiagnosticLogger;
use TypechoPlugin\SEOKit\Service\EcosystemBridge;
use TypechoPlugin\SEOKit\Service\EditorMetaboxRenderer;
use TypechoPlugin\SEOKit\Service\HeadManager;
use TypechoPlugin\SEOKit\Service\PublicCache;
use TypechoPlugin\SEOKit\Service\RedirectManager;
use TypechoPlugin\SEOKit\Service\RouteRegistrar;
use TypechoPlugin\SEOKit\Service\SettingsFormRenderer;
use TypechoPlugin\SEOKit\Service\TextHelper;
use Utils\Helper;
use Widget\Archive;
use Widget\Base\Contents;
use Widget\Contents\Page\Edit as PageEdit;
use Widget\Contents\Post\Edit as PostEdit;
use Widget\Notice;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * Yoast SEO 质感的 Typecho 专业 SEO & GEO 优化插件（双红绿灯实时分析、Connected Schema @graph、Social 卡片、重定向与 404 监控、/llms.txt）
 *
 * @package SEOKit
 * @author web.casa
 * @version 1.1.1
 * @since 1.2.1
 * @link https://web.casa/typecho
 */
class Plugin implements PluginInterface
{
    public const ACTION_NAME = 'seokit-admin';
    public const PANEL_FILE = 'SEOKit/panel.php';

    /** @var bool */
    private static bool $breadcrumbStyleEmitted = false;

    /**
     * @throws PluginException
     */
    public static function activate(): string
    {
        DatabaseMigrator::migrate(Db::get());
        $config = ConfigManager::defaults();
        $skipped = RouteRegistrar::syncRoutes($config, true);

        Helper::addAction(self::ACTION_NAME, AdminAction::class);
        Helper::addPanel(3, self::PANEL_FILE, 'SEOKit 工作台', 'SEOKit 体检、批量编辑、内链与重定向工作台', 'editor');

        // Front-end redirect interception & head engine
        self::registerHook('index.php', 'begin', [RedirectManager::class, 'dispatch']);
        self::registerHook(Archive::class, 'headerOptions', [HeadManager::class, 'filterHeaderOptions']);
        self::registerHook(Archive::class, 'header', [HeadManager::class, 'renderHeader']);
        self::registerHook(Archive::class, 'beforeRender', [HeadManager::class, 'beforeRender']);
        self::registerHook(Archive::class, 'afterRender', [HeadManager::class, 'afterRender']);
        self::registerHook(Archive::class, 'error404Handle', [RedirectManager::class, 'onError404']);
        self::registerHook(Contents::class, 'contentEx', [HeadManager::class, 'filterContentBreadcrumbs']);

        // Content lifecycle (1.2.1 / 1.3.0 / master safe draft isolation, link graph, auto-301)
        self::registerHook(PostEdit::class, 'write', [ContentLifecycle::class, 'onBeforeWrite']);
        self::registerHook(PostEdit::class, 'finishSave', [ContentLifecycle::class, 'onFinishSave']);
        self::registerHook(PostEdit::class, 'finishPublish', [ContentLifecycle::class, 'onFinishPublish']);
        self::registerHook(PostEdit::class, 'finishMark', [ContentLifecycle::class, 'onFinishMark']);
        self::registerHook(PostEdit::class, 'delete', [ContentLifecycle::class, 'onBeforeDelete']);
        self::registerHook(PostEdit::class, 'finishDelete', [ContentLifecycle::class, 'onFinishDelete']);

        self::registerHook(PageEdit::class, 'write', [ContentLifecycle::class, 'onBeforeWrite']);
        self::registerHook(PageEdit::class, 'finishSave', [ContentLifecycle::class, 'onFinishSave']);
        self::registerHook(PageEdit::class, 'finishPublish', [ContentLifecycle::class, 'onFinishPublish']);
        self::registerHook(PageEdit::class, 'finishMark', [ContentLifecycle::class, 'onFinishMark']);
        self::registerHook(PageEdit::class, 'delete', [ContentLifecycle::class, 'onBeforeDelete']);
        self::registerHook(PageEdit::class, 'finishDelete', [ContentLifecycle::class, 'onFinishDelete']);

        // Admin Yoast-style editor metabox, sidebar status card, and list badges
        self::registerHook('admin/write-post.php', 'content', [EditorMetaboxRenderer::class, 'renderPostMetabox']);
        self::registerHook('admin/write-post.php', 'option', [EditorMetaboxRenderer::class, 'renderSidebarCard']);
        self::registerHook('admin/write-post.php', 'bottom', [EditorMetaboxRenderer::class, 'printEditorAssets']);
        self::registerHook('admin/write-page.php', 'content', [EditorMetaboxRenderer::class, 'renderPageMetabox']);
        self::registerHook('admin/write-page.php', 'option', [EditorMetaboxRenderer::class, 'renderSidebarCard']);
        self::registerHook('admin/write-page.php', 'bottom', [EditorMetaboxRenderer::class, 'printEditorAssets']);
        self::registerHook('admin/footer.php', 'end', [EditorMetaboxRenderer::class, 'injectListBadges']);

        if ($skipped !== []) {
            return _t('SEOKit 已启用；部分路由被其他插件占用已自动跳过：%s', implode('、', array_values($skipped)));
        }

        return _t('SEOKit 已启用。请前往「管理 → SEOKit 工作台」或插件设置查看体检与协同状态。');
    }

    public static function deactivate(): string
    {
        $dropData = false;
        try {
            $config = ConfigManager::load();
            $dropData = (int) ($config['dropDataOnDeactivate'] ?? 0) === 1;
        } catch (Throwable $e) {
            $dropData = false;
        }

        RouteRegistrar::unregisterAll();
        Helper::removeAction(self::ACTION_NAME);
        Helper::removePanel(3, self::PANEL_FILE);
        PublicCache::clearAll(true);
        EcosystemBridge::purgeSpeedKitAll();

        if ($dropData) {
            DiagnosticLogger::clear();
            BackupRestoreService::clearUndoSnapshot();
            try {
                DatabaseMigrator::dropAll(Db::get());
            } catch (Throwable $e) {
                return _t('SEOKit 已停用（清理数据表时出现异常）。');
            } finally {
                EcosystemBridge::invalidateSitemapExpert(true);
            }

            return _t('SEOKit 已停用，并已按设置移除插件数据表。');
        }

        EcosystemBridge::invalidateSitemapExpert(true);

        return _t('SEOKit 已停用，已安全保留全部 SEO 元数据、内链与重定向规则。');
    }

    /**
     * Public template helper for themes: `\TypechoPlugin\SEOKit\Plugin::renderBreadcrumbs($this, true);`
     *
     * @param object|null $archive
     */
    public static function renderBreadcrumbs($archive = null, bool $echo = false): string
    {
        if (!$archive instanceof Archive) {
            return '';
        }
        try {
            $config = ConfigManager::load();
            $built = HeadManager::buildHeadPayload($archive);
            $html = BreadcrumbBuilder::renderHtml($built['breadcrumbs'], (string) $config['breadcrumbSeparator']);
            if ($html !== '' && (int) $config['autoPrependBreadcrumbs'] !== 1 && !self::$breadcrumbStyleEmitted) {
                $html = BreadcrumbBuilder::renderStyleTag() . $html;
                self::$breadcrumbStyleEmitted = true;
            }
            if ($echo && $html !== '') {
                echo $html;
            }

            return $html;
        } catch (Throwable $e) {
            return '';
        }
    }

    public static function config(Form $form): void
    {
        SettingsFormRenderer::render($form);
    }

    /**
     * Typecho pre-save validation hook. Returning a non-empty string sets
     * Widget\Plugins\Edit::$configNoticed = true so Typecho does not overwrite
     * our rejection notice with a false green "插件设置已经保存" banner.
     *
     * @param array<string, mixed> $settings
     */
    public static function configCheck(array $settings): string
    {
        $prepared = self::prepareSubmittedSettings($settings);
        $error = ConfigManager::validate($prepared);
        if ($error !== null) {
            return 'SEOKit 设置未保存：' . $error;
        }

        return '';
    }

    /**
     * @param array<string, mixed> $settings
     */
    public static function configHandle(array $settings, bool $isInit): void
    {
        // On initial activation ($isInit === true), let Typecho persist defaults from $form->getValues().
        if ($isInit) {
            Helper::configPlugin(ConfigManager::PLUGIN_NAME, ConfigManager::normalize($settings));

            return;
        }

        $settings = self::prepareSubmittedSettings($settings);

        $error = ConfigManager::validate($settings);
        if ($error !== null) {
            Notice::alloc()->set('SEOKit 设置未保存：' . $error, 'error');

            return;
        }

        $normalized = ConfigManager::normalize($settings);

        try {
            $saved = ConfigManager::persistAndSyncRoutes($normalized, true);
            if ($saved['skipped'] !== []) {
                Notice::alloc()->set(
                    '部分路由因冲突已保持关闭：' . implode('；', array_values($saved['skipped'])),
                    'notice'
                );
            }
            if (
                isset($settings['_aiKeyUnboundByOriginChange'])
                && (int) $settings['_aiKeyUnboundByOriginChange'] === 1
            ) {
                Notice::alloc()->set(
                    '检测到 AI 接口域名已变更，已自动解绑旧 API Key，请在启用前重新填写新密钥。',
                    'notice'
                );
            }
        } catch (PluginException $e) {
            DiagnosticLogger::record('config_save', $e->getMessage());
            Notice::alloc()->set('SEOKit 路由更新失败：' . $e->getMessage(), 'error');
        }
    }

    public static function personalConfig(Form $form): void {}

    /**
     * Preserve existing secrets when password fields are submitted blank unless explicit clear checkbox is set.
     *
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    private static function prepareSubmittedSettings(array $settings): array
    {
        $current = self::loadCurrentConfig();

        $oldEndpoint = (string) ($current['aiApiEndpoint'] ?? '');
        $oldKey = (string) ($current['aiApiKey'] ?? '');
        $oldKeyOrigin = (string) ($current['aiApiKeyOrigin'] ?? '');
        // Fail-closed: if POST omits aiApiEndpoint, treat as cleared so origin-change unbinding cannot be bypassed.
        $newEndpointRaw = array_key_exists('aiApiEndpoint', $settings)
            ? TextHelper::trim((string) $settings['aiApiEndpoint'])
            : '';
        $newOrigin = $newEndpointRaw !== '' ? ConfigManager::extractOrigin($newEndpointRaw) : '';
        $submittedKey = isset($settings['aiApiKey'])
            ? (string) preg_replace('/[\r\n\t ]+/', '', TextHelper::trim((string) $settings['aiApiKey']))
            : '';
        $clearKey = isset($settings['clearAiApiKey']) && ConfigManager::toFlag($settings['clearAiApiKey']) === 1;
        unset($settings['clearAiApiKey']);

        if ($clearKey) {
            $settings['aiApiKey'] = '';
            $settings['aiApiKeyOrigin'] = '';
        } elseif ($submittedKey !== '') {
            $settings['aiApiKey'] = $submittedKey;
            $settings['aiApiKeyOrigin'] = $newOrigin;
        } elseif ($oldKey !== '') {
            $originMismatch =
                $oldKeyOrigin !== '' && $newOrigin !== $oldKeyOrigin
                || ConfigManager::hasEndpointOriginChanged($oldEndpoint, $newEndpointRaw);
            if ($originMismatch) {
                // Security: never send a saved API key to a newly changed endpoint origin.
                $settings['aiApiKey'] = '';
                $settings['aiApiKeyOrigin'] = '';
                $settings['_aiKeyUnboundByOriginChange'] = 1;
            } else {
                $settings['aiApiKey'] = $oldKey;
                $settings['aiApiKeyOrigin'] = $oldKeyOrigin !== '' ? $oldKeyOrigin : $newOrigin;
            }
        } else {
            $settings['aiApiKey'] = '';
            $settings['aiApiKeyOrigin'] = '';
        }

        $clearBaidu =
            isset($settings['clearBaiduPushToken']) && ConfigManager::toFlag($settings['clearBaiduPushToken']) === 1;
        unset($settings['clearBaiduPushToken']);
        if ($clearBaidu) {
            $settings['baiduPushToken'] = '';
        } elseif (
            !isset($settings['baiduPushToken'])
            || TextHelper::trim((string) $settings['baiduPushToken']) === ''
        ) {
            $settings['baiduPushToken'] = (string) ($current['baiduPushToken'] ?? '');
        }

        return $settings;
    }

    /**
     * @return array<string, mixed>
     */
    private static function loadCurrentConfig(): array
    {
        try {
            return ConfigManager::load();
        } catch (Throwable $e) {
            return ConfigManager::defaults();
        }
    }

    /**
     * @param callable $callback
     */
    private static function registerHook(string $handle, string $hook, callable $callback): void
    {
        TypechoPlugin::factory($handle)->__set($hook, $callback);
    }
}
