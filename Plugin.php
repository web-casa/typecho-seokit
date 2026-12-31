<?php

declare(strict_types=1);

namespace TypechoPlugin\SEOKit;

use Throwable;
use Typecho\Db;
use Typecho\Plugin as TypechoPlugin;
use Typecho\Plugin\Exception as PluginException;
use Typecho\Plugin\PluginInterface;
use Typecho\Widget\Helper\Form;
use Typecho\Widget\Helper\Form\Element\Checkbox;
use Typecho\Widget\Helper\Form\Element\Hidden;
use Typecho\Widget\Helper\Form\Element\Password;
use Typecho\Widget\Helper\Form\Element\Radio;
use Typecho\Widget\Helper\Form\Element\Select;
use Typecho\Widget\Helper\Form\Element\Text;
use Typecho\Widget\Helper\Form\Element\Textarea;
use Typecho\Widget\Helper\Layout;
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
use TypechoPlugin\SEOKit\Service\SynergyDetector;
use TypechoPlugin\SEOKit\Service\TextHelper;
use Utils\Helper;
use Widget\Archive;
use Widget\Base\Contents;
use Widget\Contents\Page\Edit as PageEdit;
use Widget\Contents\Post\Edit as PostEdit;
use Widget\Notice;
use Widget\Options;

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
            }

            return _t('SEOKit 已停用，并已按设置移除插件数据表。');
        }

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
        $options = Options::alloc();
        $config = ConfigManager::load($options);
        $uiMode = (string) $config['uiMode'];
        $activeAdvCount = ConfigManager::countActiveAdvanced($config);
        $synergy = SynergyDetector::inspect($config, $options);
        $cssUrl =
            rtrim((string) $options->pluginUrl, '/')
            . '/SEOKit/assets/admin.css?v='
            . rawurlencode(ConfigManager::VERSION);
        $panelUrl = rtrim((string) $options->adminUrl, '/') . '/extending.php?panel=' . rawurlencode(self::PANEL_FILE);
        $hasAiKey = (string) ($config['aiApiKey'] ?? '') !== '';

        $form->setAttribute('data-seokit-mode', $uiMode);
        $form->addInput(new Hidden('uiMode', null, $uiMode));
        $form->addInput(new Hidden('aiApiKeyOrigin', null, (string) ($config['aiApiKeyOrigin'] ?? '')));

        $speedKitActive = (bool) ($synergy['speedKitActive'] ?? false);
        $securityKitActive = (bool) ($synergy['securityKitActive'] ?? false);
        $ckInfo = is_array($synergy['cacheKit'] ?? null)
            ? $synergy['cacheKit']
            : ['active' => false, 'available' => false, 'driver' => 'none'];
        $adminBase = rtrim((string) $options->adminUrl, '/');
        $siblingTabs =
            '<ul class="typecho-option-tabs clearfix" style="margin-bottom:12px;">'
            . '<li><a href="'
            . TextHelper::escHtml($panelUrl)
            . '">SEOKit 工作台</a></li>'
            . '<li class="current"><a href="'
            . TextHelper::escHtml($adminBase . '/options-plugin.php?config=SEOKit')
            . '">插件设置</a></li>';
        if ($speedKitActive) {
            $siblingTabs .=
                '<li><a href="'
                . TextHelper::escHtml($adminBase . '/extending.php?panel=' . rawurlencode('SpeedKit/panel/console.php'))
                . '">SpeedKit 加速中心 ↗</a></li>';
        }
        if ((bool) ($ckInfo['active'] ?? false)) {
            $siblingTabs .=
                '<li><a href="'
                . TextHelper::escHtml($adminBase . '/extending.php?panel=' . rawurlencode('CacheKit/panel/console.php'))
                . '">CacheKit 控制台 ↗</a></li>';
        }
        if ($securityKitActive) {
            $siblingTabs .=
                '<li><a href="'
                . TextHelper::escHtml(
                    $adminBase . '/extending.php?panel=' . rawurlencode('SecurityKit/panel/console.php')
                )
                . '">安全中心 ↗</a></li>';
        }
        $siblingTabs .= '</ul>';

        $ckLabel = (bool) ($ckInfo['available'] ?? false)
            ? '✅ 已接入（' . TextHelper::escHtml((string) ($ckInfo['driver'] ?? 'file')) . '）'
            : ((bool) ($ckInfo['active'] ?? false) ? '⚠️ 已启用但不可用（回退文件缓存）' : 'ℹ️ 未启用（独立文件缓存）');
        $skLabel = $speedKitActive ? '✅ 已联动失效' : 'ℹ️ 未启用';
        $secLabel = $securityKitActive ? '✅ 已共存' : 'ℹ️ 未启用';

        // Stylesheet & diagnostic synergy card
        $diagHtml =
            '<link rel="stylesheet" href="'
            . TextHelper::escHtml($cssUrl)
            . '" />'
            . $siblingTabs
            . '<div class="seokit-diag-card">'
            . '<div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;">'
            . '<strong>SEOKit v'
            . TextHelper::escHtml(ConfigManager::VERSION)
            . ' 环境与协同诊断</strong>'
            . '<a class="btn btn-s primary seokit-inline-btn" href="'
            . TextHelper::escHtml($panelUrl)
            . '">打开 SEOKit 工作台 ↗</a>'
            . '</div>'
            . '<div class="seokit-diag-grid">'
            . '<div>PHP 环境：'
            . TextHelper::escHtml((string) $synergy['phpVersion'])
            . '（cURL：'
            . ((bool) $synergy['hasCurl'] ? '✅' : '⚠️ 未启用')
            . '）</div>'
            . '<div>站点协议：'
            . ((bool) $synergy['isHttps'] ? '✅ HTTPS 规范地址' : '⚠️ 非 HTTPS')
            . '</div>'
            . '<div>伪静态：'
            . ((bool) $synergy['rewriteOn'] ? '✅ 已开启' : '⚠️ 未开启')
            . '</div>'
            . '<div>当前主题：'
            . TextHelper::escHtml((string) $synergy['themeName'])
            . '（header()：'
            . ((bool) $synergy['themeHeaderOk'] ? '✅' : '⚠️ 智能兜底')
            . '）</div>'
            . '<div>CacheKit 对象缓存：'
            . $ckLabel
            . '</div>'
            . '<div>SpeedKit 页面缓存：'
            . $skLabel
            . '</div>'
            . '<div>SecurityKit 防护：'
            . $secLabel
            . '</div>'
            . '</div>'
            . '<table class="seokit-synergy-table"><thead><tr><th>能力模块</th><th>当前负责方</th><th>状态</th></tr></thead><tbody>';
        $capabilities = is_array($synergy['capabilities'] ?? null) ? $synergy['capabilities'] : [];
        foreach ($capabilities as $cap) {
            if (!is_array($cap)) {
                continue;
            }
            $diagHtml .=
                '<tr><td>'
                . TextHelper::escHtml((string) ($cap['label'] ?? ''))
                . '</td>'
                . '<td>'
                . TextHelper::escHtml((string) ($cap['owner'] ?? ''))
                . '</td>'
                . '<td>'
                . (($cap['conflict'] ?? false) === true ? '❌ 冲突' : '✅ 正常')
                . '</td></tr>';
        }
        $diagHtml .= '</tbody></table></div>';
        self::addHtmlBlock($form, $diagHtml);

        // Mode switcher bar
        $capsuleHtml = $activeAdvCount > 0
            ? '<button type="button" class="seokit-adv-capsule" data-seokit-switch="advanced">已保留 '
            . $activeAdvCount
            . ' 项高级配置生效中（点击查看）</button>'
            : '<span style="font-size:12px;color:#64748b;">开箱即用 · 冲突路由默认安全关闭</span>';
        $modeBarHtml =
            '<div class="seokit-mode-bar">'
            . '<div class="seokit-mode-tabs" role="tablist" aria-label="配置模式">'
            . '<button type="button" class="seokit-mode-tab'
            . ($uiMode === 'simple' ? ' is-active' : '')
            . '" role="tab" aria-selected="'
            . ($uiMode === 'simple' ? 'true' : 'false')
            . '" data-seokit-switch="simple">简单模式 · 核心推荐</button>'
            . '<button type="button" class="seokit-mode-tab'
            . ($uiMode === 'advanced' ? ' is-active' : '')
            . '" role="tab" aria-selected="'
            . ($uiMode === 'advanced' ? 'true' : 'false')
            . '" data-seokit-switch="advanced">高级模式 · 专家调优</button>'
            . '</div>'
            . $capsuleHtml
            . '</div>';
        self::addHtmlBlock($form, $modeBarHtml);

        // === Simple Mode: 8 zero-barrier core options ===
        $sepOptions = [];
        foreach (ConfigManager::TITLE_SEPARATORS as $s) {
            $sepOptions[$s] = $s;
        }
        $form->addInput(
            new Radio(
                'titleSeparator',
                $sepOptions,
                (string) $config['titleSeparator'],
                '标题分隔符',
                self::fieldIntro(
                    '用于 Search Appearance 模板变量 %%sep%% 的全局连接符。',
                    '默认 "-" 清晰简洁，与 Google / Bing 展示习惯一致。'
                )
            )
        );

        $form->addInput(
            new Radio(
                'siteEntityType',
                ['organization' => '组织 / 品牌（Organization）', 'person' => '个人站长（Person）'],
                (string) $config['siteEntityType'],
                '知识图谱主体类型',
                self::fieldIntro(
                    '用于 Schema.org @graph 的核心发布者实体类型。',
                    '企业/项目站选组织，个人独立博客选个人。'
                )
            )
        );

        $form->addInput(
            new Text(
                'siteEntityName',
                null,
                (string) $config['siteEntityName'],
                '主体名称（可选）',
                self::fieldIntro('留空默认使用站点标题。', '填写品牌或作者真实名称有助于实体消歧。')
            )
        );

        $form->addInput(
            new Text(
                'siteEntityLogo',
                null,
                (string) $config['siteEntityLogo'],
                '主体 Logo / 头像 URL（可选）',
                self::fieldIntro(
                    '用于 Organization.logo 或 Person.image 结构化数据。',
                    '支持站内绝对路径（如 /logo.png）或完整 HTTPS URL。'
                )
            )
        );

        $form->addInput(
            new Radio(
                'headMode',
                [
                    'smart' => '智能 <head> 接管（推荐，免改主题生效）',
                    'hook_only' => '纯原生 Hook 模式（仅注入 Meta/Schema，不重写 <title>）'
                ],
                (string) $config['headMode'],
                '前台头部标签接管模式',
                self::fieldIntro(
                    '智能模式仅在 </head> 之前有界重写 <title> 并清理重复 canonical/og/description（超 2MB 或畸形 HTML 自动透传）。',
                    '纯 Hook 模式不启动输出缓冲，仅输出 Meta/Schema/Social 标签；若需模板控制 <title> 请保留智能模式。'
                )
            )
        );

        $form->addInput(
            new Radio(
                'enableSchema',
                ['1' => '启用', '0' => '关闭'],
                (string) $config['enableSchema'],
                'Schema.org @graph 结构化数据',
                self::fieldIntro(
                    '输出互联 JSON-LD 实体图谱（WebSite、Organization/Person、WebPage、BlogPosting、BreadcrumbList）。',
                    '建议保持启用。'
                )
            )
        );

        $form->addInput(
            new Radio(
                'enableSocialCards',
                ['1' => '启用', '0' => '关闭'],
                (string) $config['enableSocialCards'],
                'Open Graph 与 X（Twitter）社交卡片',
                self::fieldIntro(
                    '自动按 seokit → 共享封面字段 → 附件图片 → 正文首图 → 全局默认图 回退。',
                    '提升微信、Telegram、X 等分享预览点击率。'
                )
            )
        );

        $form->addInput(
            new Text(
                'defaultOgImage',
                null,
                (string) $config['defaultOgImage'],
                '全局默认社交分享图（可选）',
                self::fieldIntro('当文章/首页无封面图时使用此兜底图片。', '推荐 1200×630 横版图片 URL。')
            )
        );

        $form->addInput(
            new Radio(
                'noindexSearch',
                ['1' => 'noindex, follow（推荐）', '0' => '允许索引'],
                (string) $config['noindexSearch'],
                '站内搜索结果页索引策略',
                self::fieldIntro('防止大量无价值搜索结果页稀释整站权重。', '强烈建议保持 noindex, follow。')
            )
        );

        $form->addInput(
            new Radio(
                'noindexTags',
                ['1' => 'noindex, follow（推荐）', '0' => '允许索引'],
                (string) $config['noindexTags'],
                '标签归档页索引策略',
                self::fieldIntro('防止薄标签页造成索引膨胀。', '若你精细运营少量专题标签，可改为允许索引或单标签覆盖。')
            )
        );

        $form->addInput(
            new Radio(
                'noindexAuthorDate',
                ['1' => 'noindex, follow（推荐）', '0' => '允许索引'],
                (string) $config['noindexAuthorDate'],
                '作者与日期归档页索引策略',
                self::fieldIntro('单作者博客中作者/日期页往往与首页高度重复。', '建议保持 noindex, follow。')
            )
        );

        $form->addInput(
            new Radio(
                'noindexSubpages',
                ['0' => '保持索引 + 自引用 canonical（推荐）', '1' => '第 2 页起 noindex'],
                (string) $config['noindexSubpages'],
                '分页归档（第 2 页起）策略',
                self::fieldIntro(
                    '遵循 Google 2026 分页最佳实践，默认保持可抓取与自引用规范链接。',
                    '仅在大型站出现严重重复收录时考虑开启。'
                )
            )
        );

        $form->addInput(
            new Radio(
                'enableEditorMetabox',
                ['1' => '启用', '0' => '关闭'],
                (string) $config['enableEditorMetabox'],
                '撰写页 Yoast 4-Tab 分析面板与列表徽章',
                self::fieldIntro(
                    '提供实时双红绿灯评分、SERP 像素预览、GEO 引用度检查及管理列表评分点。',
                    '零第三方依赖，秒开无闪烁。'
                )
            )
        );

        $form->addInput(
            new Radio(
                'enableLlmsTxt',
                ['1' => '启用', '0' => '关闭'],
                (string) $config['enableLlmsTxt'],
                '启用 /llms.txt 站点事实清单',
                self::fieldIntro(
                    '在站点根目录提供规范 Markdown 清单，聚合重要页面与基石文章。',
                    '定位为防 AI 幻觉事实清单，不作为 Google 排名手段。'
                )
            )
        );

        self::addHtmlBlock(
            $form,
            '<div class="seokit-simple-cta">需要调整标题模板、抓取净化、面包屑、重定向/404、Markdown 交付、AI 草案助手或兜底 Sitemap/Robots/推送？<div class="seokit-action-row"><button type="button" class="btn btn-s" data-seokit-switch="advanced">切换到高级模式 →</button></div></div>'
        );

        // === Advanced Modules A-E ===
        self::addAdvModuleBanner(
            $form,
            '模块 A：Search Appearance 标题与摘要模板',
            '支持变量：%%title%%、%%sep%%、%%sitename%%、%%sitedesc%%、%%category%%、%%tag%%、%%excerpt%%、%%page%%、%%currentyear%%。'
        );

        self::addAdvInput(
            $form,
            new Text('homeTitleTemplate', null, (string) $config['homeTitleTemplate'], '首页标题模板', '')
        );
        self::addAdvInput(
            $form,
            new Textarea(
                'homeDescription',
                null,
                (string) $config['homeDescription'],
                '首页 Meta 描述',
                self::fieldIntro('留空默认使用 Typecho 站点描述。', '建议 60-120 字。')
            )
        );
        self::addAdvInput(
            $form,
            new Text('homeKeywords', null, (string) $config['homeKeywords'], '首页 Meta 关键词（可选）', '')
        );
        self::addAdvInput(
            $form,
            new Text('postTitleTemplate', null, (string) $config['postTitleTemplate'], '文章默认标题模板', '')
        );
        self::addAdvInput(
            $form,
            new Text('pageTitleTemplate', null, (string) $config['pageTitleTemplate'], '独立页面默认标题模板', '')
        );
        self::addAdvInput(
            $form,
            new Text('categoryTitleTemplate', null, (string) $config['categoryTitleTemplate'], '分类页默认标题模板', '')
        );
        self::addAdvInput(
            $form,
            new Text('tagTitleTemplate', null, (string) $config['tagTitleTemplate'], '标签页默认标题模板', '')
        );
        self::addAdvInput(
            $form,
            new Text('archiveTitleTemplate', null, (string) $config['archiveTitleTemplate'], '其他归档页标题模板', '')
        );
        self::addAdvInput(
            $form,
            new Text('searchTitleTemplate', null, (string) $config['searchTitleTemplate'], '搜索结果页标题模板', '')
        );
        self::addAdvInput(
            $form,
            new Radio(
                'enableMetaKeywords',
                ['0' => '关闭（推荐）', '1' => '开启'],
                (string) $config['enableMetaKeywords'],
                '输出传统 Meta Keywords 标签',
                self::fieldIntro('现代搜索引擎已忽略此标签；如有旧习惯可按需开启。', '')
            )
        );
        self::addAdvInput(
            $form,
            new Textarea(
                'sameAsLinks',
                null,
                (string) $config['sameAsLinks'],
                '实体社交主页 sameAs（每行一个 HTTPS URL）',
                self::fieldIntro('如 GitHub、X、YouTube、维基百科等官方主页，增强实体可信度。', '')
            )
        );
        self::addAdvInput(
            $form,
            new Text(
                'twitterHandle',
                null,
                (string) $config['twitterHandle'],
                'X（Twitter）账号（可选）',
                self::fieldIntro('例如：@webcasa。', '')
            )
        );

        self::addAdvModuleBanner(
            $form,
            '模块 B：Crawl Optimization 抓取净化与面包屑',
            '清理无 SEO 价值的头部信息暴露，并提供语义化面包屑模板助手。'
        );

        self::addAdvInput(
            $form,
            new Radio(
                'stripGenerator',
                ['1' => '移除', '0' => '保留'],
                (string) $config['stripGenerator'],
                '移除 generator 版本标记',
                ''
            )
        );
        self::addAdvInput(
            $form,
            new Radio(
                'stripTemplate',
                ['1' => '移除', '0' => '保留'],
                (string) $config['stripTemplate'],
                '移除 template 主题名标记',
                ''
            )
        );
        self::addAdvInput(
            $form,
            new Radio(
                'stripXmlRpc',
                ['1' => '移除', '0' => '保留'],
                (string) $config['stripXmlRpc'],
                '移除 EditURI (RSD/XML-RPC) 链接',
                ''
            )
        );
        self::addAdvInput(
            $form,
            new Radio(
                'stripWlw',
                ['1' => '移除', '0' => '保留'],
                (string) $config['stripWlw'],
                '移除 wlwmanifest 链接',
                ''
            )
        );
        self::addAdvInput(
            $form,
            new Radio(
                'stripPingback',
                ['0' => '保留', '1' => '移除'],
                (string) $config['stripPingback'],
                '移除 pingback 链接',
                ''
            )
        );
        self::addAdvInput(
            $form,
            new Radio(
                'stripExtraFeeds',
                ['0' => '保留', '1' => '移除'],
                (string) $config['stripExtraFeeds'],
                '移除冗余 RSS1 / Atom 链接（保留 RSS2）',
                ''
            )
        );
        self::addAdvInput(
            $form,
            new Text('breadcrumbSeparator', null, (string) $config['breadcrumbSeparator'], '面包屑分隔符', '')
        );
        self::addAdvInput(
            $form,
            new Text('breadcrumbHomeLabel', null, (string) $config['breadcrumbHomeLabel'], '面包屑首页文案', '')
        );
        self::addAdvInput(
            $form,
            new Radio(
                'autoPrependBreadcrumbs',
                ['0' => '关闭（手动调用模板函数）', '1' => '自动插入文章/页面顶部'],
                (string) $config['autoPrependBreadcrumbs'],
                '自动前置面包屑导航',
                self::fieldIntro('主题也可手动调用 \\TypechoPlugin\\SEOKit\\Plugin::renderBreadcrumbs($this);', '')
            )
        );

        self::addAdvModuleBanner(
            $form,
            '模块 C：重定向引擎与 404 监控',
            '默认仅允许同站相对路径重定向，自动放行后台/Action/Sitemap 端点防止锁死。'
        );

        self::addAdvInput(
            $form,
            new Radio(
                'enableRedirects',
                ['1' => '启用', '0' => '关闭'],
                (string) $config['enableRedirects'],
                '启用前端重定向拦截',
                ''
            )
        );
        self::addAdvInput(
            $form,
            new Radio(
                'enableAutoRedirectOnSlugChange',
                ['1' => '启用', '0' => '关闭'],
                (string) $config['enableAutoRedirectOnSlugChange'],
                '已发布文章改 Slug 自动创建 301',
                self::fieldIntro('自动扁平化多跳链并消除 A→B→A 死循环。', '')
            )
        );
        self::addAdvInput(
            $form,
            new Radio(
                'allowExternalRedirects',
                ['0' => '禁止（推荐）', '1' => '允许管理员创建站外跳转'],
                (string) $config['allowExternalRedirects'],
                '允许外链重定向目标',
                self::fieldIntro('防范开放重定向滥用，仅管理员可操作。', '')
            )
        );
        self::addAdvInput(
            $form,
            new Radio(
                'enable404Monitor',
                ['1' => '启用', '0' => '关闭'],
                (string) $config['enable404Monitor'],
                '启用轻量 404 监控',
                self::fieldIntro('强制剥离 Query String 与常见静态资源扫描噪音。', '')
            )
        );
        self::addAdvInput(
            $form,
            new Text('max404Logs', null, (string) $config['max404Logs'], '404 日志容量上限（50-5000）', '')
        );

        self::addAdvModuleBanner(
            $form,
            '模块 D：AI / Agentic 与可选 AI 写作草案助手',
            'Markdown 交付严格执行零信任公开校验（私密/密码/未来发布/noindex 全部返回 404）。AI 接口强制 HTTPS 与公网 IP 校验（防 SSRF）。'
        );

        self::addAdvInput(
            $form,
            new Textarea('llmsKeyFacts', null, (string) $config['llmsKeyFacts'], '/llms.txt 核心事实（每行一条）', '')
        );
        self::addAdvInput(
            $form,
            new Textarea('llmsContact', null, (string) $config['llmsContact'], '/llms.txt 联系方式（每行一条）', '')
        );
        self::addAdvInput(
            $form,
            new Radio(
                'enableMarkdownDelivery',
                ['0' => '关闭（默认）', '1' => '启用（/seokit-md/[cid].md）'],
                (string) $config['enableMarkdownDelivery'],
                '公开文章纯净 Markdown 交付',
                ''
            )
        );
        self::addAdvInput(
            $form,
            new Radio(
                'enableAiAssistant',
                ['0' => '关闭（默认）', '1' => '启用'],
                (string) $config['enableAiAssistant'],
                '可选 AI 标题/摘要草案助手',
                self::fieldIntro('开启后编辑者点击按钮才会将标题与前 1500 字发往您配置的 HTTPS 接口。', '')
            )
        );
        self::addAdvInput(
            $form,
            new Text(
                'aiApiEndpoint',
                null,
                (string) $config['aiApiEndpoint'],
                'AI 接口 URL（OpenAI 兼容 HTTPS）',
                self::fieldIntro('例如：https://api.openai.com/v1/chat/completions', '禁止 http:// 或私网地址。')
            )
        );
        self::addAdvInput(
            $form,
            new Password(
                'aiApiKey',
                null,
                '',
                'AI API Key（' . ($hasAiKey ? '已保存，留空保持不变' : '未配置') . '）',
                self::fieldIntro('密钥绝不会下发至浏览器编辑页或导出 JSON。', '')
            )
        );
        if ($hasAiKey) {
            self::addAdvInput(
                $form,
                new Checkbox('clearAiApiKey', ['1' => '清除已保存的 AI API Key'], [], '清除密钥', '')
            );
        }
        self::addAdvInput($form, new Text('aiModel', null, (string) $config['aiModel'], 'AI 模型 ID', ''));

        self::addAdvModuleBanner(
            $form,
            '模块 E：兜底 Sitemap / Robots / 主动推送与卸载策略',
            '若站点已启用 SitemapExpert，请保持下方兜底开关关闭，避免路由冲突或重复推送！'
        );

        self::addAdvInput(
            $form,
            new Radio(
                'enableFallbackSitemap',
                ['0' => '关闭（推荐，配合 SitemapExpert）', '1' => '启用基础兜底 /sitemap.xml'],
                (string) $config['enableFallbackSitemap'],
                '内置兜底 XML Sitemap',
                ''
            )
        );
        self::addAdvInput(
            $form,
            new Radio(
                'enableRobotsRoute',
                ['0' => '关闭', '1' => '启用动态 /robots.txt'],
                (string) $config['enableRobotsRoute'],
                '内置动态 /robots.txt',
                ''
            )
        );
        self::addAdvInput(
            $form,
            new Radio(
                'robotsAiSearchPolicy',
                ['allow' => '允许（推荐，保障 AI 搜索引用）', 'disallow' => '禁止'],
                (string) $config['robotsAiSearchPolicy'],
                'AI 搜索引用爬虫策略',
                self::fieldIntro('控制 OAI-SearchBot、Claude-SearchBot、PerplexityBot。', '与模型训练爬虫独立配置。')
            )
        );
        self::addAdvInput(
            $form,
            new Radio(
                'robotsAiTrainPolicy',
                ['allow' => '允许', 'disallow' => '禁止（不影响搜索收录）'],
                (string) $config['robotsAiTrainPolicy'],
                'AI 模型训练爬虫策略',
                self::fieldIntro('控制 GPTBot、ClaudeBot、Google-Extended、Bytespider、CCBot、Applebot-Extended。', '')
            )
        );
        self::addAdvInput(
            $form,
            new Textarea('robotsExtra', null, (string) $config['robotsExtra'], '额外 robots.txt 指令', '')
        );
        self::addAdvInput(
            $form,
            new Radio(
                'enableIndexNow',
                ['0' => '关闭', '1' => '启用'],
                (string) $config['enableIndexNow'],
                '启用 IndexNow 推送',
                ''
            )
        );
        self::addAdvInput(
            $form,
            new Text('indexNowKey', null, (string) $config['indexNowKey'], 'IndexNow Key（32 位小写十六进制）', '')
        );
        self::addAdvInput(
            $form,
            new Radio(
                'enableBaiduPush',
                ['0' => '关闭', '1' => '启用'],
                (string) $config['enableBaiduPush'],
                '启用百度主动推送',
                ''
            )
        );
        $hasBaiduToken = (string) ($config['baiduPushToken'] ?? '') !== '';
        self::addAdvInput(
            $form,
            new Password(
                'baiduPushToken',
                null,
                '',
                '百度推送 Token（' . ($hasBaiduToken ? '已保存，留空保持不变' : '未配置') . '）',
                ''
            )
        );
        if ($hasBaiduToken) {
            self::addAdvInput(
                $form,
                new Checkbox('clearBaiduPushToken', ['1' => '清除已保存的百度推送 Token'], [], '清除百度 Token', '')
            );
        }
        self::addAdvInput(
            $form,
            new Select(
                'dropDataOnDeactivate',
                ['0' => '保留全部数据表与 SEO 设置（推荐）', '1' => '停用时删除全部 SEOKit 数据表'],
                (string) $config['dropDataOnDeactivate'],
                '停用插件时的数据策略',
                ''
            )
        );

        // Mode switcher script (CSS-only toggling, never destroys DOM or clears values)
        $scriptHtml =
            '<script>(function(){'
            . 'var form=document.querySelector("form[data-seokit-mode]");if(!form)return;'
            . 'var hidden=form.querySelector("input[name=uiMode]");'
            . 'function setMode(m){'
            . 'if(m!=="simple"&&m!=="advanced")return;'
            . 'form.setAttribute("data-seokit-mode",m);if(hidden)hidden.value=m;'
            . 'form.querySelectorAll(".seokit-mode-tab").forEach(function(b){'
            . 'var a=b.getAttribute("data-seokit-switch")===m;b.classList.toggle("is-active",a);b.setAttribute("aria-selected",a?"true":"false");'
            . '});}'
            . 'form.querySelectorAll("[data-seokit-switch]").forEach(function(b){'
            . 'b.addEventListener("click",function(){setMode(b.getAttribute("data-seokit-switch"));});'
            . '});'
            . '})();</script>';
        self::addHtmlBlock($form, $scriptHtml);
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

    private static function addHtmlBlock(Form $form, string $html, bool $advOnly = false): void
    {
        $attrs = $advOnly ? ['class' => 'seokit-adv-only'] : [];
        $layout = new Layout('div', $attrs);
        $layout->html($html);
        $form->addItem($layout);
    }

    private static function addAdvModuleBanner(Form $form, string $title, string $desc): void
    {
        $html =
            '<div class="seokit-module-intro"><strong>'
            . TextHelper::escHtml($title)
            . '</strong>'
            . TextHelper::escHtml($desc)
            . '</div>';
        self::addHtmlBlock($form, $html, true);
    }

    /**
     * @param \Typecho\Widget\Helper\Form\Element $element
     */
    private static function addAdvInput(Form $form, $element): void
    {
        $element->setAttribute('data-seokit-tier', 'advanced');
        $form->addInput($element);
    }

    private static function fieldIntro(string $purpose, string $tip): string
    {
        $html = '<span class="seokit-field-purpose">' . TextHelper::escHtml($purpose) . '</span>';
        if ($tip !== '') {
            $html .= '<span class="seokit-field-tip">' . TextHelper::escHtml($tip) . '</span>';
        }

        return $html;
    }

    /**
     * @param callable $callback
     */
    private static function registerHook(string $handle, string $hook, callable $callback): void
    {
        TypechoPlugin::factory($handle)->__set($hook, $callback);
    }
}
