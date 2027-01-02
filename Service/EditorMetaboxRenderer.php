<?php

declare(strict_types=1);

namespace TypechoPlugin\SEOKit\Service;

use Throwable;
use Typecho\Db;
use Widget\Options;
use Widget\Security;
use Widget\User;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * Renders the Yoast-style 4-tab SEO Metabox, compact sidebar Traffic-Light status card,
 * and post/page management list score/internal-link badges.
 */
final class EditorMetaboxRenderer
{
    /** @var bool */
    private static bool $assetsPrinted = false;

    /**
     * Hook: admin/write-post.php:content & admin/write-page.php:content
     *
     * @param object $widget
     */
    public static function renderPostMetabox($widget): void
    {
        self::renderMetabox($widget, 'post');
    }

    /**
     * @param object $widget
     */
    public static function renderPageMetabox($widget): void
    {
        self::renderMetabox($widget, 'page');
    }

    /**
     * Hook: admin/write-post.php:option & admin/write-page.php:option
     *
     * @param object $widget
     */
    public static function renderSidebarCard($widget): void
    {
        try {
            $options = Options::alloc();
            $config = ConfigManager::load($options);
            if ((int) $config['enableEditorMetabox'] !== 1) {
                return;
            }
            $cid = self::extractCid($widget);
            $type = self::detectWidgetType($widget);
            $loaded = MetaRepository::loadForEditor(Db::get(), $type, $cid);
            $meta = $loaded['meta'];
            $isCorner = (int) ($meta['is_cornerstone'] ?? 0) === 1;
            $seoScore = (int) ($meta['seo_score'] ?? -1);
            $readScore = (int) ($meta['readability_score'] ?? -1);

            $seoBucket = ContentAnalyzer::scoreBucket($seoScore);
            $readBucket = ContentAnalyzer::scoreBucket($readScore);
            $seoLabel = $seoScore >= 0 ? (string) $seoScore : '--';
            $readLabel = $readScore >= 0 ? (string) $readScore : '--';
            ?>
            <section class="typecho-post-option seokit-sidebar-card" id="seokit-sidebar-card">
                <label class="typecho-label">SEOKit 实时评分</label>
                <div class="seokit-sidebar-scores">
                    <button type="button" class="seokit-score-pill" data-seokit-jump="seo">
                        <span class="seokit-dot seokit-dot-<?php echo TextHelper::escHtml(
                            $seoBucket
                        ); ?>" id="seokit-side-seo-dot"></span>
                        <span>SEO</span>
                        <strong class="seokit-tabular" id="seokit-side-seo-score"><?php echo TextHelper::escHtml(
                            $seoLabel
                        ); ?></strong>
                    </button>
                    <button type="button" class="seokit-score-pill" data-seokit-jump="readability">
                        <span class="seokit-dot seokit-dot-<?php echo TextHelper::escHtml(
                            $readBucket
                        ); ?>" id="seokit-side-read-dot"></span>
                        <span>可读/GEO</span>
                        <strong class="seokit-tabular" id="seokit-side-read-score"><?php echo TextHelper::escHtml(
                            $readLabel
                        ); ?></strong>
                    </button>
                </div>
                <label class="seokit-corner-toggle">
                    <input type="checkbox" id="seokit-side-cornerstone" value="1"<?php echo
                        $isCorner ? ' checked' : ''; ?> />
                    <span>设为基石内容（Cornerstone）</span>
                </label>
            </section>
            <?php
        } catch (Throwable $e) {
            // Never break editor sidebar rendering.
        }
    }

    /**
     * Hook: admin/footer.php:end — scoped strictly to manage-posts.php & manage-pages.php.
     */
    public static function injectListBadges(): void
    {
        try {
            $script = strtolower(basename((string) ($_SERVER['SCRIPT_NAME'] ?? '')));
            if ($script !== 'manage-posts.php' && $script !== 'manage-pages.php') {
                return;
            }
            $user = User::alloc();
            if ($user->hasLogin() !== true || $user->pass('contributor', true) !== true) {
                return;
            }
            $options = Options::alloc();
            $config = ConfigManager::load($options);
            if ((int) $config['enableEditorMetabox'] !== 1) {
                return;
            }

            $objectType = $script === 'manage-pages.php' ? 'page' : 'post';
            $db = Db::get();
            $rows = $db->fetchAll(
                $db
                    ->select(
                        'object_id',
                        'seo_score',
                        'readability_score',
                        'incoming_links',
                        'outgoing_links',
                        'robots_noindex',
                        'is_cornerstone'
                    )
                    ->from('table.' . DatabaseMigrator::TABLE_META)
                    ->where('object_type = ?', $objectType)
                    ->order('object_id', Db::SORT_DESC)
                    ->limit(1000)
            );
            $map = [];
            foreach ($rows as $row) {
                if (!is_array($row) || !isset($row['object_id'])) {
                    continue;
                }
                $oid = (int) $row['object_id'];
                if ($oid <= 0) {
                    continue;
                }
                $map[(string) $oid] = [
                    's' => (int) ($row['seo_score'] ?? -1),
                    'r' => (int) ($row['readability_score'] ?? -1),
                    'i' => (int) ($row['incoming_links'] ?? 0),
                    'o' => (int) ($row['outgoing_links'] ?? 0),
                    'n' => (int) ($row['robots_noindex'] ?? 0),
                    'c' => (int) ($row['is_cornerstone'] ?? 0)
                ];
            }

            $json = TextHelper::encodeJsonForScript($map);
            if ($json === '') {
                return;
            }

            $cssUrl = self::assetUrl($options, 'admin.css');
            echo '<link rel="stylesheet" href="' . TextHelper::escHtml($cssUrl) . '" />' . "\n";
            ?>
            <script>
            (function () {
              var map = <?php echo $json; ?>;
              var rows = document.querySelectorAll('.typecho-list-table tbody tr');
              function dotClass(score) {
                if (score < 0) return 'unscored';
                if (score >= 75) return 'good';
                if (score >= 45) return 'warn';
                return 'bad';
              }
              rows.forEach(function (tr) {
                var cb = tr.querySelector('input[type="checkbox"][name="cid[]"]');
                if (!cb) return;
                var cid = String(cb.value || '');
                var d = map[cid];
                var titleCell = tr.querySelector('td:nth-child(3)') || tr.querySelector('td:nth-child(2)');
                if (!titleCell || titleCell.querySelector('.seokit-list-badges')) return;
                if (!d) return;
                var wrap = document.createElement('span');
                wrap.className = 'seokit-list-badges';
                var sDot = document.createElement('span');
                sDot.className = 'seokit-list-pill';
                sDot.title = 'SEO 评分: ' + (d.s >= 0 ? d.s : '未评分') + ' | 可读/GEO: ' + (d.r >= 0 ? d.r : '未评分');
                var sd = document.createElement('i');
                sd.className = 'seokit-dot seokit-dot-' + dotClass(d.s);
                sDot.appendChild(sd);
                sDot.appendChild(document.createTextNode(d.s >= 0 ? (' ' + d.s) : ' --'));
                wrap.appendChild(sDot);
                var rd = document.createElement('span');
                rd.className = 'seokit-list-pill';
                rd.title = '可读性与 GEO 评分';
                var rdi = document.createElement('i');
                rdi.className = 'seokit-dot seokit-dot-' + dotClass(d.r);
                rd.appendChild(rdi);
                rd.appendChild(document.createTextNode(d.r >= 0 ? (' ' + d.r) : ' --'));
                wrap.appendChild(rd);
                if (d.i > 0 || d.o > 0) {
                  var lnk = document.createElement('span');
                  lnk.className = 'seokit-list-pill seokit-list-links';
                  lnk.title = '站内入链 / 出链';
                  lnk.textContent = '↙' + d.i + ' ↗' + d.o;
                  wrap.appendChild(lnk);
                }
                if (d.c === 1) {
                  var cs = document.createElement('span');
                  cs.className = 'seokit-list-pill seokit-list-corner';
                  cs.textContent = '★ 基石';
                  wrap.appendChild(cs);
                }
                if (d.n === 1) {
                  var ni = document.createElement('span');
                  ni.className = 'seokit-list-pill seokit-list-noindex';
                  ni.textContent = 'noindex';
                  wrap.appendChild(ni);
                }
                titleCell.appendChild(wrap);
              });
            })();
            </script>
            <?php
        } catch (Throwable $e) {
            // Keep admin lists resilient.
        }
    }

    /**
     * Hook: admin/write-post.php:bottom & admin/write-page.php:bottom
     */
    public static function printEditorAssets(): void
    {
        if (self::$assetsPrinted) {
            return;
        }
        try {
            $options = Options::alloc();
            $config = ConfigManager::load($options);
            if ((int) $config['enableEditorMetabox'] !== 1) {
                return;
            }
            self::$assetsPrinted = true;
            $cssUrl = self::assetUrl($options, 'admin.css');
            $jsUrl = self::assetUrl($options, 'editor.js');
            echo '<link rel="stylesheet" href="' . TextHelper::escHtml($cssUrl) . '" />' . "\n";
            echo '<script src="' . TextHelper::escHtml($jsUrl) . '"></script>' . "\n";
        } catch (Throwable $e) {
            // Never crash editor footer.
        }
    }

    /**
     * @param object $widget
     */
    private static function renderMetabox($widget, string $objectType): void
    {
        try {
            $options = Options::alloc();
            $config = ConfigManager::load($options);
            if ((int) $config['enableEditorMetabox'] !== 1) {
                return;
            }
            $db = Db::get();
            $security = Security::alloc();
            $cid = self::extractCid($widget);
            $loaded = MetaRepository::loadForEditor($db, $objectType, $cid);
            $meta = $loaded['meta'];
            $isFromDraft = $loaded['isFromDraft'];

            $resolver = new TrustedUrlResolver($db, $options);
            $siteUrl = $resolver->siteUrl() ?? '';
            $siteName = is_string($options->title) ? TextHelper::trim($options->title) : '';
            $siteDesc = is_string($options->description) ? TextHelper::trim($options->description) : '';
            $sep = (string) $config['titleSeparator'];
            $defaultTitleTpl = $objectType === 'page'
                ? (string) $config['pageTitleTemplate']
                : (string) $config['postTitleTemplate'];
            $schemaOptions = $objectType === 'page'
                ? SchemaGraphBuilder::PAGE_SCHEMA_TYPES
                : SchemaGraphBuilder::POST_SCHEMA_TYPES;
            $attachmentImages = self::fetchContentImageAttachments($db, $options, $cid);

            $hasAi =
                (int) $config['enableAiAssistant'] === 1
                && (string) $config['aiApiEndpoint'] !== ''
                && (string) $config['aiApiKey'] !== '';

            $bootstrapData = [
                'cid' => $cid,
                'objectType' => $objectType,
                'siteUrl' => $siteUrl,
                'siteName' => $siteName,
                'siteDesc' => $siteDesc,
                'sep' => $sep,
                'defaultTitleTemplate' => $defaultTitleTpl,
                'defaultOgImage' => (string) $config['defaultOgImage'],
                'cannibalizationUrl' => $security->getIndex('/action/seokit-admin?do=check_cannibalization'),
                'recommendLinksUrl' => $security->getIndex('/action/seokit-admin?do=recommend_links'),
                'aiDraftUrl' => $hasAi ? $security->getIndex('/action/seokit-admin?do=ai_draft') : '',
                'hasAi' => $hasAi
            ];
            $bootstrapJson = TextHelper::encodeJsonForScript($bootstrapData);
            $robotsVal = (int) ($meta['robots_noindex'] ?? 0);
            $ogHost = parse_url($siteUrl, PHP_URL_HOST);
            $ogDomain = is_string($ogHost) && $ogHost !== '' ? $ogHost : 'example.com';
            $tokens = TemplateVars::availableTokens();
            $seoScore = (int) ($meta['seo_score'] ?? -1);
            $readScore = (int) ($meta['readability_score'] ?? -1);
            ?>
            <section class="seokit-metabox" id="seokit-metabox" data-seokit-config="<?php echo TextHelper::escHtml(
                $bootstrapJson
            ); ?>">
                <input type="hidden" name="seokit[_present]" value="1" />
                <input type="hidden" name="seokit[is_cornerstone]" id="seokit-cornerstone" value="<?php echo
                    (int) ($meta['is_cornerstone'] ?? 0); ?>" />
                <div class="seokit-metabox-head">
                    <div class="seokit-brand">
                        <span class="seokit-brand-mark" aria-hidden="true">S</span>
                        <div>
                            <strong class="seokit-brand-title">SEOKit</strong>
                            <span class="seokit-brand-sub">搜索与 AI 引用优化分析</span>
                        </div>
                    </div>
                    <div class="seokit-head-badges">
                        <span class="seokit-head-badge" id="seokit-top-seo-badge">
                            <span class="seokit-dot seokit-dot-<?php echo TextHelper::escHtml(ContentAnalyzer::scoreBucket(
                                $seoScore
                            )); ?>" id="seokit-top-seo-dot"></span>
                            SEO <strong class="seokit-tabular" id="seokit-top-seo-score"><?php echo
                                $seoScore >= 0 ? $seoScore : '--'; ?></strong>
                        </span>
                        <span class="seokit-head-badge" id="seokit-top-read-badge">
                            <span class="seokit-dot seokit-dot-<?php echo TextHelper::escHtml(ContentAnalyzer::scoreBucket(
                                $readScore
                            )); ?>" id="seokit-top-read-dot"></span>
                            可读/GEO <strong class="seokit-tabular" id="seokit-top-read-score"><?php echo
                                $readScore >= 0 ? $readScore : '--'; ?></strong>
                        </span>
                    </div>
                </div>

                <?php if ($isFromDraft): ?>
                    <div class="seokit-notice-banner">
                        当前展示的是未发布修订草稿的 SEO 设置；保存草稿不会影响线上已发布版本，正式发布后才会合并生效。
                    </div>
                <?php endif; ?>

                <div class="seokit-tabs" role="tablist" aria-label="SEOKit 面板">
                    <button type="button" class="seokit-tab is-active" role="tab" aria-selected="true" data-seokit-tab="seo">SEO 分析与预览</button>
                    <button type="button" class="seokit-tab" role="tab" aria-selected="false" data-seokit-tab="readability">可读性与 GEO</button>
                    <button type="button" class="seokit-tab" role="tab" aria-selected="false" data-seokit-tab="schema">Schema 结构化数据</button>
                    <button type="button" class="seokit-tab" role="tab" aria-selected="false" data-seokit-tab="social">Social 社交卡片</button>
                    <button type="button" class="seokit-tab" role="tab" aria-selected="false" data-seokit-tab="links">内链助手</button>
                </div>

                <!-- Tab 1: SEO Analysis & SERP Preview -->
                <div class="seokit-panel is-active" role="tabpanel" data-seokit-panel="seo">
                    <div class="seokit-field-grid">
                        <div class="seokit-field">
                            <label for="seokit-focus-kw">焦点关键词（Focus Keyphrase）</label>
                            <input type="text" id="seokit-focus-kw" name="seokit[focus_kw]" class="seokit-input"
                                   value="<?php echo TextHelper::escHtml((string) $meta['focus_kw']); ?>"
                                   placeholder="例如：Typecho SEO 优化" autocomplete="off" />
                            <div id="seokit-kw-conflict" class="seokit-inline-warn" hidden></div>
                        </div>
                        <div class="seokit-field">
                            <label for="seokit-secondary-kw">辅助关键词（可选，逗号分隔）</label>
                            <input type="text" id="seokit-secondary-kw" name="seokit[secondary_kw]" class="seokit-input"
                                   value="<?php echo TextHelper::escHtml((string) $meta['secondary_kw']); ?>"
                                   placeholder="例如：Schema 图谱, Open Graph" autocomplete="off" />
                        </div>
                    </div>

                    <div class="seokit-serp-box">
                        <div class="seokit-serp-toolbar">
                            <span class="seokit-serp-heading">Google 搜索结果预览（SERP）</span>
                            <div class="seokit-device-switch" role="group" aria-label="预览设备">
                                <button type="button" class="seokit-device-btn is-active" data-seokit-device="mobile">移动视图</button>
                                <button type="button" class="seokit-device-btn" data-seokit-device="desktop">桌面视图</button>
                            </div>
                        </div>
                        <div class="seokit-serp-card is-mobile" id="seokit-serp-preview">
                            <div class="seokit-serp-cite">
                                <span class="seokit-serp-favicon" aria-hidden="true">G</span>
                                <div class="seokit-serp-site-meta">
                                    <span class="seokit-serp-sitename" id="seokit-serp-sitename"><?php echo TextHelper::escHtml(
                                        $siteName !== '' ? $siteName : '站点名称'
                                    ); ?></span>
                                    <span class="seokit-serp-url" id="seokit-serp-url"><?php echo TextHelper::escHtml(
                                        $siteUrl !== '' ? $siteUrl : 'https://example.com'
                                    ); ?></span>
                                </div>
                            </div>
                            <div class="seokit-serp-title" id="seokit-serp-title"></div>
                            <div class="seokit-serp-desc" id="seokit-serp-desc"></div>
                        </div>
                    </div>

                    <div class="seokit-field">
                        <div class="seokit-label-row">
                            <label for="seokit-seo-title">SEO 标题</label>
                            <span class="seokit-px-meta seokit-tabular" id="seokit-title-px">0px / 600px</span>
                        </div>
                        <div class="seokit-pill-bar" data-target="seokit-seo-title">
                            <?php foreach ($tokens as $tk): ?>
                                <button type="button" class="seokit-var-pill" data-token="<?php echo TextHelper::escHtml(
                                    $tk['token']
                                ); ?>">+ <?php echo TextHelper::escHtml($tk['label']); ?></button>
                            <?php endforeach; ?>
                        </div>
                        <input type="text" id="seokit-seo-title" name="seokit[seo_title]" class="seokit-input"
                               value="<?php echo TextHelper::escHtml((string) $meta['seo_title']); ?>"
                               placeholder="留空默认使用模板：<?php echo TextHelper::escHtml(
                                   $defaultTitleTpl
                               ); ?>" autocomplete="off" />
                        <div class="seokit-meter"><span class="seokit-meter-fill" id="seokit-title-meter"></span></div>
                    </div>

                    <div class="seokit-field">
                        <div class="seokit-label-row">
                            <label for="seokit-seo-desc">Meta 描述摘要</label>
                            <span class="seokit-px-meta seokit-tabular" id="seokit-desc-px">0px / 960px</span>
                        </div>
                        <textarea id="seokit-seo-desc" name="seokit[seo_desc]" rows="3" class="seokit-textarea"
                                  placeholder="建议 50-120 字，直截了当说明核心价值并自然融入焦点关键词。留空自动截取正文摘要。"><?php echo TextHelper::escHtml(
                                      (string) $meta['seo_desc']
                                  ); ?></textarea>
                        <div class="seokit-meter"><span class="seokit-meter-fill" id="seokit-desc-meter"></span></div>
                        <?php if ($hasAi): ?>
                            <div class="seokit-ai-row">
                                <button type="button" class="seokit-btn-ghost" id="seokit-ai-draft-btn">✨ AI 生成标题与摘要草案</button>
                                <span class="seokit-ai-hint" id="seokit-ai-status" aria-live="polite">将发送当前标题与正文前 1500 字至管理员配置的 HTTPS AI 服务。</span>
                            </div>
                        <?php endif; ?>
                    </div>

                    <div class="seokit-analysis-box">
                        <div class="seokit-analysis-head">SEO 检查清单</div>
                        <div id="seokit-seo-checks" class="seokit-checks-list"></div>
                    </div>

                    <details class="seokit-advanced-details">
                        <summary>高级索引控制（Robots / Canonical / 面包屑短标题）</summary>
                        <div class="seokit-field-grid">
                            <div class="seokit-field">
                                <label for="seokit-robots-noindex">搜索引擎收录指令</label>
                                <select id="seokit-robots-noindex" name="seokit[robots_noindex]" class="seokit-select">
                                    <option value="0"<?php echo
                                        $robotsVal === 0 ? ' selected' : ''; ?>>跟随全局默认</option>
                                    <option value="2"<?php echo
                                        $robotsVal === 2 ? ' selected' : ''; ?>>强制允许索引（index）</option>
                                    <option value="1"<?php echo
                                        $robotsVal === 1 ? ' selected' : ''; ?>>禁止索引（noindex）</option>
                                </select>
                            </div>
                            <div class="seokit-field">
                                <label for="seokit-sitemap-exclude">Sitemap 收录联动</label>
                                <select id="seokit-sitemap-exclude" name="seokit[sitemap_exclude]" class="seokit-select">
                                    <option value="0"<?php echo
                                        (int) ($meta['sitemap_exclude'] ?? 0) === 0
                                            ? ' selected'
                                            : ''; ?>>允许进入 Sitemap</option>
                                    <option value="1"<?php echo
                                        (int) ($meta['sitemap_exclude'] ?? 0) === 1
                                            ? ' selected'
                                            : ''; ?>>从 Sitemap 排除</option>
                                </select>
                            </div>
                        </div>
                        <div class="seokit-check-row">
                            <label><input type="hidden" name="seokit[robots_nofollow]" value="0" /><input type="checkbox" name="seokit[robots_nofollow]" value="1"<?php echo
                                (int) ($meta['robots_nofollow'] ?? 0) === 1
                                    ? ' checked'
                                    : ''; ?> /> nofollow（不传递页面链接权重）</label>
                            <label><input type="hidden" name="seokit[robots_noarchive]" value="0" /><input type="checkbox" name="seokit[robots_noarchive]" value="1"<?php echo
                                (int) ($meta['robots_noarchive'] ?? 0) === 1
                                    ? ' checked'
                                    : ''; ?> /> noarchive（不展示快照）</label>
                            <label><input type="hidden" name="seokit[robots_nosnippet]" value="0" /><input type="checkbox" name="seokit[robots_nosnippet]" value="1"<?php echo
                                (int) ($meta['robots_nosnippet'] ?? 0) === 1
                                    ? ' checked'
                                    : ''; ?> /> nosnippet（不展示摘要片段；Google 官方规定勾选后将同时失去 AI Overviews / AI Mode 引用资格）</label>
                        </div>
                        <div class="seokit-field-grid">
                            <div class="seokit-field">
                                <label for="seokit-canonical">自定义 Canonical URL</label>
                                <input type="text" id="seokit-canonical" name="seokit[canonical_url]" class="seokit-input"
                                       value="<?php echo TextHelper::escHtml((string) $meta['canonical_url']); ?>"
                                       placeholder="留空默认指向当前页面规范 URL" autocomplete="off" spellcheck="false" />
                                <span class="seokit-field-note" id="seokit-sync-note" hidden>已自动与下方自定义字段双向联动。</span>
                            </div>
                            <div class="seokit-field">
                                <label for="seokit-breadcrumb-title">面包屑短标题（可选）</label>
                                <input type="text" id="seokit-breadcrumb-title" name="seokit[breadcrumb_title]" class="seokit-input"
                                       value="<?php echo TextHelper::escHtml((string) $meta['breadcrumb_title']); ?>"
                                       placeholder="用于 BreadcrumbList 的简短标题" autocomplete="off" />
                            </div>
                        </div>
                    </details>
                </div>

                <!-- Tab 2: Readability & GEO Citability -->
                <div class="seokit-panel" role="tabpanel" data-seokit-panel="readability" hidden>
                    <div class="seokit-info-banner">
                        针对中文（CJK）与英文混排深度调优：同时检查段落墙、超长句占比、过渡连接词、小标题间隔，以及适合 AI 搜索（ChatGPT / Perplexity / Google AIO）提取的<strong>首段直答与结构化列表/表格</strong>。
                    </div>
                    <div class="seokit-field">
                        <label for="seokit-geo-summary">一句话核心摘要 / TL;DR（可选，用于 /seokit-md、/llms.txt 与 Schema abstract）</label>
                        <textarea id="seokit-geo-summary" name="seokit[geo_summary]" rows="2" class="seokit-textarea"
                                  placeholder="用 1-2 句话直接概括本文核心结论或定义（最多 300 字）"><?php echo TextHelper::escHtml(
                                      (string) ($meta['geo_summary'] ?? '')
                                  ); ?></textarea>
                    </div>
                    <div class="seokit-field">
                        <label for="seokit-geo-takeaways">核心结论要点 / Key Takeaways（可选，每行一条，最多 8 条）</label>
                        <textarea id="seokit-geo-takeaways" name="seokit[geo_takeaways]" rows="3" class="seokit-textarea"
                                  placeholder="例如：&#10;开启 FastCGI 缓存可将 TTFB 降至 2ms 内&#10;务必绕过登录态 Cookie 与后台路径"><?php echo TextHelper::escHtml(
                                      (string) ($meta['geo_takeaways'] ?? '')
                                  ); ?></textarea>
                    </div>
                    <div class="seokit-analysis-box">
                        <div class="seokit-analysis-head">可读性与 GEO 引用度检查清单</div>
                        <div id="seokit-read-checks" class="seokit-checks-list"></div>
                    </div>
                </div>

                <!-- Tab 3: Schema.org @graph -->
                <?php

                $schemaData = SchemaGraphBuilder::normalizeSchemaData($meta['schema_data'] ?? '');
                $curSchemaType = (string) ($meta['schema_type'] ?? '');
                if ($objectType === 'post' && $curSchemaType === 'QAPage') {
                    $curSchemaType = 'Article';
                }
                $isSwSchema = $curSchemaType === 'SoftwareApplication';
                $appCatVal = $schemaData['app_category'] ?? 'UtilitiesApplication';
                $appCurVal = $schemaData['app_currency'] ?? 'CNY';
                ?>
                <div class="seokit-panel" role="tabpanel" data-seokit-panel="schema" hidden>
                    <div class="seokit-info-banner">
                        SEOKit 自动输出通过 <code>@id</code> 串联的 <strong>Schema.org JSON-LD <code>@graph</code></strong>（WebSite ↔ Organization/Person ↔ WebPage ↔ Article/BlogPosting ↔ BreadcrumbList）。仅提供当前受搜索引擎支持且需正文真实匹配的类型。
                    </div>
                    <div class="seokit-field">
                        <label for="seokit-schema-type">本页 Schema 内容类型</label>
                        <select id="seokit-schema-type" name="seokit[schema_type]" class="seokit-select">
                            <?php foreach ($schemaOptions as $val => $label): ?>
                                <option value="<?php echo TextHelper::escHtml($val); ?>"<?php echo
                                    $curSchemaType === $val ? ' selected' : ''; ?>>
                                    <?php echo TextHelper::escHtml($label); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <span class="seokit-field-note">提示：Google 已停用 HowTo 与 FAQPage 富结果，且单作者文章严禁使用裸 QAPage；选择 SoftwareApplication 时请填写下方价格（免费/开源请填 0），否则前台将自动回退为 TechArticle 以避免富结果报错。</span>
                    </div>
                    <?php if ($objectType === 'post'): ?>
                        <div class="seokit-field-grid" id="seokit-sw-schema-fields"<?php echo
                            $isSwSchema ? '' : ' hidden'; ?>>
                            <div class="seokit-field">
                                <label for="seokit-app-category">应用类别（applicationCategory）</label>
                                <select id="seokit-app-category" name="seokit[app_category]" class="seokit-select">
                                    <?php foreach (SchemaGraphBuilder::APP_CATEGORIES as $catKey => $catLabel): ?>
                                        <option value="<?php echo TextHelper::escHtml($catKey); ?>"<?php echo
                                            $appCatVal === $catKey ? ' selected' : ''; ?>>
                                            <?php echo TextHelper::escHtml($catLabel); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="seokit-field">
                                <label for="seokit-app-os">运行平台（operatingSystem，可选）</label>
                                <input type="text" id="seokit-app-os" name="seokit[app_os]" class="seokit-input"
                                       value="<?php echo TextHelper::escHtml($schemaData['app_os'] ?? ''); ?>"
                                       placeholder="例如：Web, Windows, macOS, Linux" autocomplete="off" />
                            </div>
                            <div class="seokit-field">
                                <label for="seokit-app-price">价格（Offer.price，免费/开源填 0）</label>
                                <input type="text" id="seokit-app-price" name="seokit[app_price]" class="seokit-input"
                                       value="<?php echo TextHelper::escHtml($schemaData['app_price'] ?? ''); ?>"
                                       placeholder="例如：0 或 29.00" autocomplete="off" inputmode="decimal" />
                            </div>
                            <div class="seokit-field">
                                <label for="seokit-app-currency">货币（Offer.priceCurrency）</label>
                                <select id="seokit-app-currency" name="seokit[app_currency]" class="seokit-select">
                                    <?php foreach (SchemaGraphBuilder::APP_CURRENCIES as $curCode): ?>
                                        <option value="<?php echo TextHelper::escHtml($curCode); ?>"<?php echo
                                            $appCurVal === $curCode ? ' selected' : ''; ?>>
                                            <?php echo TextHelper::escHtml($curCode); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- Tab 4: Social Open Graph & X Card -->
                <div class="seokit-panel" role="tabpanel" data-seokit-panel="social" hidden>
                    <div class="seokit-social-grid">
                        <div class="seokit-social-preview">
                            <div class="seokit-social-label">社交分享卡片预览（Open Graph / X）</div>
                            <div class="seokit-og-card">
                                <div class="seokit-og-img-wrap" id="seokit-og-img-wrap">
                                    <img id="seokit-og-img-preview" alt="分享图预览" hidden />
                                    <span id="seokit-og-img-empty">未设置分享图（将自动回退正文首图或全局默认图）</span>
                                </div>
                                <div class="seokit-og-body">
                                    <div class="seokit-og-domain" id="seokit-og-domain"><?php echo TextHelper::escHtml(
                                        $ogDomain
                                    ); ?></div>
                                    <div class="seokit-og-title" id="seokit-og-title-preview"></div>
                                    <div class="seokit-og-desc" id="seokit-og-desc-preview"></div>
                                </div>
                            </div>
                        </div>
                        <div class="seokit-social-fields">
                            <div class="seokit-field">
                                <label for="seokit-og-image">社交分享图 URL（留空自动回退）</label>
                                <input type="text" id="seokit-og-image" name="seokit[og_image]" class="seokit-input"
                                       value="<?php echo TextHelper::escHtml((string) $meta['og_image']); ?>"
                                       placeholder="https://...（推荐 1200×630）" autocomplete="off" spellcheck="false" />
                                <?php if ($attachmentImages !== []): ?>
                                    <div class="seokit-att-picker">
                                        <span>从本文附件选择：</span>
                                        <?php foreach ($attachmentImages as $att): ?>
                                            <button type="button" class="seokit-att-thumb" data-url="<?php echo TextHelper::escHtml(
                                                $att['url']
                                            ); ?>" title="<?php echo TextHelper::escHtml($att['name']); ?>">
                                                <img src="<?php echo TextHelper::escHtml(
                                                    $att['url']
                                                ); ?>" alt="<?php echo TextHelper::escHtml($att['name']); ?>" />
                                            </button>
                                        <?php endforeach; ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                            <div class="seokit-field">
                                <label for="seokit-og-title">自定义社交标题（可选）</label>
                                <input type="text" id="seokit-og-title" name="seokit[og_title]" class="seokit-input"
                                       value="<?php echo TextHelper::escHtml((string) $meta['og_title']); ?>"
                                       placeholder="留空默认复用 SEO 标题" autocomplete="off" />
                            </div>
                            <div class="seokit-field">
                                <label for="seokit-og-desc">自定义社交描述（可选）</label>
                                <textarea id="seokit-og-desc" name="seokit[og_desc]" rows="2" class="seokit-textarea"
                                          placeholder="留空默认复用 Meta 描述"><?php echo TextHelper::escHtml(
                                              (string) $meta['og_desc']
                                          ); ?></textarea>
                            </div>
                            <div class="seokit-field">
                                <label for="seokit-twitter-card">X（Twitter）卡片类型</label>
                                <select id="seokit-twitter-card" name="seokit[twitter_card]" class="seokit-select">
                                    <option value=""<?php echo
                                        (string) ($meta['twitter_card'] ?? '') === ''
                                            ? ' selected'
                                            : ''; ?>>自动（有图大图 / 无图摘要）</option>
                                    <option value="summary_large_image"<?php echo
                                        (string) ($meta['twitter_card'] ?? '') === 'summary_large_image'
                                            ? ' selected'
                                            : ''; ?>>大图卡片（summary_large_image）</option>
                                    <option value="summary"<?php echo
                                        (string) ($meta['twitter_card'] ?? '') === 'summary'
                                            ? ' selected'
                                            : ''; ?>>小图摘要（summary）</option>
                                </select>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Tab 5: Zero-dependency Local Internal Link Assistant -->
                <div class="seokit-panel" role="tabpanel" data-seokit-panel="links" hidden>
                    <div class="seokit-info-banner">
                        纯本地算法根据同分类、同标签、焦点词与标题语义推荐站内关联文章，并优先扶持基石长文与零入链孤岛内容；插入后实时刷新 SEO 评分。
                    </div>
                    <div class="seokit-analysis-box">
                        <div class="seokit-analysis-head seokit-label-row">
                            <span>智能内链推荐</span>
                            <button type="button" class="seokit-btn-ghost" id="seokit-links-refresh-btn">刷新推荐</button>
                        </div>
                        <div id="seokit-link-recs" class="seokit-link-list">
                            <div class="seokit-link-empty">打开此选项卡或点击「刷新推荐」加载关联文章建议。</div>
                        </div>
                    </div>
                    <div class="seokit-field-grid" style="margin-top:14px;">
                        <div class="seokit-analysis-box">
                            <div class="seokit-analysis-head">站内入链来源（<span id="seokit-inlinks-count">0</span>）</div>
                            <div id="seokit-inlinks-list" class="seokit-link-list">
                                <div class="seokit-link-empty">暂无记录。</div>
                            </div>
                        </div>
                        <div class="seokit-analysis-box">
                            <div class="seokit-analysis-head">本文站内出链（<span id="seokit-outlinks-count">0</span>）</div>
                            <div id="seokit-outlinks-list" class="seokit-link-list">
                                <div class="seokit-link-empty">暂无记录。</div>
                            </div>
                        </div>
                    </div>
                </div>
            </section>
            <?php
        } catch (Throwable $e) {
            // Keep editor resilient on unexpected errors.
        }
    }

    /**
     * @return array<int, array{name: string, url: string}>
     */
    private static function fetchContentImageAttachments(Db $db, Options $options, int $cid): array
    {
        if ($cid <= 0) {
            return [];
        }
        $rows = $db->fetchAll(
            $db
                ->select('title', 'text')
                ->from('table.contents')
                ->where('type = ? AND parent = ?', 'attachment', $cid)
                ->order('order', Db::SORT_ASC)
                ->limit(12)
        );
        $resolver = new TrustedUrlResolver($db, $options);
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !isset($row['text'])) {
                continue;
            }
            $raw = (string) $row['text'];
            $data = json_decode($raw, true);
            if (!is_array($data)) {
                $data = @unserialize($raw, ['allowed_classes' => false]);
            }
            if (!is_array($data)) {
                continue;
            }
            $mime = strtolower((string) ($data['mime'] ?? ''));
            $path = (string) ($data['path'] ?? '');
            if ($path === '' || strpos($mime, 'image/') !== 0) {
                continue;
            }
            $abs = $resolver->absolutize($path);
            if ($abs !== '') {
                $out[] = ['name' => (string) ($row['title'] ?? basename($path)), 'url' => $abs];
            }
        }

        return $out;
    }

    private static function assetUrl(Options $options, string $filename): string
    {
        $pluginBase = rtrim((string) $options->pluginUrl, '/');
        $mtime = @filemtime(dirname(__DIR__) . '/assets/' . $filename);
        $ver = is_int($mtime) ? (string) $mtime : ConfigManager::VERSION;

        return $pluginBase . '/SEOKit/assets/' . $filename . '?v=' . rawurlencode($ver);
    }

    /**
     * @param object $widget
     */
    private static function extractCid($widget): int
    {
        if (isset($widget->cid) && is_numeric($widget->cid) && (int) $widget->cid > 0) {
            return (int) $widget->cid;
        }
        $req = method_exists($widget, '___request') ? $widget->___request() : $widget->request ?? null;
        if (is_object($req) && method_exists($req, 'get')) {
            $raw = $req->get('cid');
            if (is_numeric($raw) && (int) $raw > 0) {
                return (int) $raw;
            }
        }

        return 0;
    }

    /**
     * @param object $widget
     */
    private static function detectWidgetType($widget): string
    {
        $cls = strtolower(get_class($widget));

        return strpos($cls, 'page') !== false ? 'page' : 'post';
    }
}
