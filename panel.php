<?php

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

use Typecho\Db;
use Typecho\Widget\Helper\PageNavigator\Box;
use TypechoPlugin\SEOKit\Service\ContentAnalyzer;
use TypechoPlugin\SEOKit\Service\DatabaseMigrator;
use TypechoPlugin\SEOKit\Service\HealthAuditService;
use TypechoPlugin\SEOKit\Service\MetaRepository;
use TypechoPlugin\SEOKit\Service\TextHelper;
use TypechoPlugin\SEOKit\Service\WorkbenchContextBuilder;

// admin/extending.php already included common.php (do NOT include it again!).
// Mandatory secondary auth check: POST body panel=... bypasses Widget\Menu access matching.
if (!$user->hasLogin() || !$user->pass('editor', true)) {
    while (($lvl = ob_get_level()) > 0 && @ob_end_clean() && ob_get_level() < $lvl) {
        // Stop if a non-removable buffer exists.
    }
    if (!headers_sent()) {
        header('HTTP/1.1 403 Forbidden', true, 403);
        header('Status: 403 Forbidden', true, 403);
        header('Content-Type: text/plain; charset=UTF-8', true);
        http_response_code(403);
    }
    echo '403 Forbidden';
    exit;
}

$db = Db::get();
DatabaseMigrator::ensureSchemaCurrent($db);
$isAdmin = $user->pass('administrator', true);
$shell = WorkbenchContextBuilder::buildShellContext($db, $options, $request, $isAdmin);
$config = $shell['config'];
$activeTab = $shell['activeTab'];
$pageSize = $shell['pageSize'];
$page = $shell['page'];
$query = $shell['query'];
$adminBaseUrl = $shell['adminBaseUrl'];
$panelBase = $shell['panelBase'];
$cacheKitActive = $shell['cacheKitActive'];
$speedKitActive = $shell['speedKitActive'];
$securityKitActive = $shell['securityKitActive'];
$cssUrl = $shell['cssUrl'];
$tablesReady = $shell['tablesReady'];
$issueLabels = WorkbenchContextBuilder::ISSUE_LABELS;

include 'header.php';
include 'menu.php';
?>
<link rel="stylesheet" href="<?php echo TextHelper::escHtml($cssUrl); ?>" />
<main class="main">
    <div class="body container">
        <?php include 'page-title.php'; ?>
        <div class="row typecho-page-main" role="main">
            <div class="col-mb-12">
                <ul class="typecho-option-tabs clearfix">
                    <li<?php echo $activeTab === 'overview' ? ' class="current"' : ''; ?>><a href="<?php echo TextHelper::escHtml($panelBase . '&tab=overview'); ?>">体检大盘</a></li>
                    <li<?php echo $activeTab === 'terms' ? ' class="current"' : ''; ?>><a href="<?php echo TextHelper::escHtml($panelBase . '&tab=terms'); ?>">分类与标签 SEO</a></li>
                    <li<?php echo $activeTab === 'bulk' ? ' class="current"' : ''; ?>><a href="<?php echo TextHelper::escHtml($panelBase . '&tab=bulk'); ?>">批量编辑器</a></li>
                    <li<?php echo $activeTab === 'links' ? ' class="current"' : ''; ?>><a href="<?php echo TextHelper::escHtml($panelBase . '&tab=links'); ?>">内链与孤岛</a></li>
                    <li<?php echo $activeTab === 'redirects' ? ' class="current"' : ''; ?>><a href="<?php echo TextHelper::escHtml($panelBase . '&tab=redirects'); ?>">重定向与 404</a></li>
                    <li<?php echo $activeTab === 'tools' ? ' class="current"' : ''; ?>><a href="<?php echo TextHelper::escHtml($panelBase . '&tab=tools'); ?>">工具与备份</a></li>
                    <?php if ($isAdmin): ?>
                        <li><a href="<?php $options->adminUrl('options-plugin.php?config=SEOKit'); ?>">全局设置 ↗</a></li>
                        <?php if ($cacheKitActive): ?>
                            <li><a href="<?php echo TextHelper::escHtml($adminBaseUrl . '/extending.php?panel=' . rawurlencode('CacheKit/panel/console.php')); ?>">CacheKit 控制台 ↗</a></li>
                        <?php endif; ?>
                        <?php if ($speedKitActive): ?>
                            <li><a href="<?php echo TextHelper::escHtml($adminBaseUrl . '/extending.php?panel=' . rawurlencode('SpeedKit/panel/console.php')); ?>">SpeedKit 加速中心 ↗</a></li>
                        <?php endif; ?>
                        <?php if ($securityKitActive): ?>
                            <li><a href="<?php echo TextHelper::escHtml($adminBaseUrl . '/extending.php?panel=' . rawurlencode('SecurityKit/panel/console.php')); ?>">SecurityKit 安全中心 ↗</a></li>
                        <?php endif; ?>
                    <?php endif; ?>
                </ul>

                <?php if (!$tablesReady): ?>
                    <div class="seokit-notice-banner">
                        未检测到 SEOKit 完整数据表，请在「控制台 → 插件」中停用并重新启用 SEOKit 完成跨库表初始化。
                    </div>
                <?php elseif ($activeTab === 'overview'): ?>
                    <?php
                    $ovCtx = WorkbenchContextBuilder::buildOverviewTab($db, $options, $security, $config);
                    $overview = $ovCtx['overview'];
                    $synergy = $ovCtx['synergy'];
                    $healthBucket = $ovCtx['healthBucket'];
                    $chunkUrl = $ovCtx['chunkUrl'];
                    $refreshAuditUrl = $ovCtx['refreshAuditUrl'];
                    $lastScanLabel = $ovCtx['lastScanLabel'];
                    $cacheModeLabel = $ovCtx['cacheModeLabel'];
                    ?>
                    <div class="seokit-kpi-grid">
                        <div class="seokit-kpi-card">
                            <div class="seokit-kpi-label">公开内容 / SEO 优秀</div>
                            <div class="seokit-kpi-value"><?php echo (int) $overview['good']; ?> / <?php echo (int) $overview['totalPublic']; ?></div>
                            <div class="seokit-field-note"><?php echo $overview['deferred'] ? '点击下方生成快照后统计可索引数' : '可索引 ' . (int) $overview['indexable'] . ' 篇'; ?></div>
                        </div>
                        <div class="seokit-kpi-card">
                            <div class="seokit-kpi-label">待改进 / 存在问题 / 待分析</div>
                            <div class="seokit-kpi-value"><?php echo (int) $overview['warn']; ?> / <?php echo (int) $overview['bad']; ?> / <?php echo (int) $overview['unscored']; ?></div>
                            <div class="seokit-field-note">严格按公开内容口径合计 = <?php echo (int) $overview['totalPublic']; ?></div>
                        </div>
                        <div class="seokit-kpi-card">
                            <div class="seokit-kpi-label">零入链孤岛内容</div>
                            <div class="seokit-kpi-value"><?php echo $overview['deferred'] ? '—' : (int) $overview['orphans']; ?></div>
                            <div class="seokit-field-note"><a href="<?php echo TextHelper::escHtml($panelBase . '&tab=links&filter=orphans'); ?>">查看孤岛列表 →</a></div>
                        </div>
                        <div class="seokit-kpi-card">
                            <div class="seokit-kpi-label">重定向规则 / 404 记录</div>
                            <div class="seokit-kpi-value"><?php echo (int) $overview['redirects']; ?> / <?php echo (int) $overview['logs404']; ?></div>
                            <div class="seokit-field-note"><a href="<?php echo TextHelper::escHtml($panelBase . '&tab=redirects'); ?>">管理规则与日志 →</a></div>
                        </div>
                    </div>

                    <div class="seokit-card-box">
                        <div class="seokit-health-header">
                            <div>
                                <h3 style="margin:0;">全站 SEO 健康度体检（P0 → P1 → P2 分级门禁 · 18 项可下钻巡检）</h3>
                                <span class="seokit-field-note">
                                    上次体检：<?php echo TextHelper::escHtml($lastScanLabel); ?>
                                    · <?php echo TextHelper::escHtml($cacheModeLabel); ?>（每批 300 篇游标低内存扫描）
                                </span>
                            </div>
                            <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
                                <div class="seokit-health-score seokit-health-<?php echo TextHelper::escHtml($healthBucket); ?>">
                                    <?php if ($overview['deferred']): ?>
                                        待生成快照
                                    <?php else: ?>
                                        健康度 <strong class="seokit-tabular"><?php echo (int) $overview['healthScore']; ?></strong> / 100
                                    <?php endif; ?>
                                </div>
                                <?php if ($isAdmin): ?>
                                    <form method="post" action="<?php echo TextHelper::escHtml($refreshAuditUrl); ?>" style="margin:0;">
                                        <button type="submit" class="btn btn-s"><?php echo $overview['deferred'] ? '立即生成全站体检快照' : '立即重新体检'; ?></button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php if ($overview['deferred']): ?>
                            <div class="seokit-notice-banner" style="margin:12px 0 0;">
                                <?php if ($overview['stale']): ?>
                                    后台正在执行全站体检扫描，为避免重复扫描阻塞请求，请稍后刷新页面查看最新结果。
                                <?php else: ?>
                                    检测到本站公开内容超过 <?php echo (int) HealthAuditService::COLD_START_DEFER_THRESHOLD; ?> 篇且暂无历史体检快照：为保证后台首屏秒开，已跳过同步全站正文扫描。请管理员点击右上角「立即生成全站体检快照」按每批 300 篇游标同步扫描并写入缓存。
                                <?php endif; ?>
                            </div>
                        <?php else: ?>
                        <?php
                        $tierCounts = is_array($overview['tierCounts'] ?? null)
                            ? $overview['tierCounts']
                            : ['P0' => 0, 'P1' => 0, 'P2' => 0];
                        $p0Cnt = (int) ($tierCounts['P0'] ?? 0);
                        $p1Cnt = (int) ($tierCounts['P1'] ?? 0);
                        $p2Cnt = (int) ($tierCounts['P2'] ?? 0);
                        ?>
                        <div class="seokit-gate-bar">
                            <span class="seokit-gate-pill <?php echo $p0Cnt > 0 ? 'is-alert' : 'is-ok'; ?>">P0 阻断门禁：<strong class="seokit-tabular"><?php echo $p0Cnt; ?></strong></span>
                            <span class="seokit-gate-pill <?php echo $p1Cnt > 0 ? 'is-warn' : 'is-ok'; ?>">P1 架构质量：<strong class="seokit-tabular"><?php echo $p1Cnt; ?></strong></span>
                            <span class="seokit-gate-pill">P2 Agentic 与体验增强：<strong class="seokit-tabular"><?php echo $p2Cnt; ?></strong></span>
                        </div>
                        <div class="typecho-table-wrap">
                            <table class="typecho-list-table">
                                <thead><tr><th>检测项与证据来源</th><th>门禁 / 级别</th><th>影响数量</th><th>说明</th><th>操作</th></tr></thead>
                                <tbody>
                                <?php foreach ($overview['issues'] as $iss):
                                    $cnt = (int) $iss['count'];
                                    $sev = (string) $iss['severity'];
                                    $tier = (string) ($iss['tier'] ?? 'P2');
                                    $tierCls = strtolower($tier);
                                    $evidence = (string) ($iss['evidence'] ?? 'heuristic');
                                    $evLabel = $evidence === 'official' ? 'Google 官方规范' : '启发式建议';
                                    $sevText = $sev === 'high' ? '高' : ($sev === 'medium' ? '中' : '提示');
                                    if ($iss['key'] === 'broken_or_redirected_links') {
                                        $drillUrl = $panelBase . '&tab=links&filter=issues';
                                    } elseif ($iss['key'] === 'orphan_posts') {
                                        $drillUrl = $panelBase . '&tab=links&filter=orphans';
                                    } elseif ($iss['key'] === 'thin_indexable_terms') {
                                        $drillUrl = $panelBase . '&tab=terms&filter=thin';
                                    } else {
                                        $drillUrl = $panelBase . '&tab=bulk&issue=' . rawurlencode((string) $iss['key']);
                                    }
                                    ?>
                                    <tr>
                                        <td>
                                            <strong><?php echo TextHelper::escHtml((string) $iss['label']); ?></strong>
                                            <span class="seokit-ev-badge seokit-ev-<?php echo $evidence === 'official' ? 'official' : 'heuristic'; ?>"><?php echo TextHelper::escHtml($evLabel); ?></span>
                                        </td>
                                        <td>
                                            <span class="seokit-tier-badge seokit-tier-<?php echo TextHelper::escHtml($tierCls); ?>"><?php echo TextHelper::escHtml($tier); ?></span>
                                            <span class="seokit-sev seokit-sev-<?php echo TextHelper::escHtml($sev); ?>"><?php echo TextHelper::escHtml($sevText); ?></span>
                                        </td>
                                        <td class="seokit-tabular"><strong><?php echo $cnt; ?></strong></td>
                                        <td><?php echo TextHelper::escHtml((string) $iss['desc']); ?></td>
                                        <td>
                                            <?php if ($cnt > 0): ?>
                                                <a class="btn btn-xs" href="<?php echo TextHelper::escHtml($drillUrl); ?>">查看并修复 →</a>
                                            <?php else: ?>
                                                <span style="color:#16a34a;font-size:12px;">✅ 正常</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <?php endif; ?>
                    </div>

                    <div class="seokit-card-box">
                        <h3>环境与生态插件协同状态</h3>
                        <?php
                        $themeEsc = is_array($synergy['themeEscaping'] ?? null)
                            ? $synergy['themeEscaping']
                            : ['ok' => true, 'unescapedFiles' => []];
                        $themeEscFiles = is_array($themeEsc['unescapedFiles'] ?? null)
                            ? $themeEsc['unescapedFiles']
                            : [];
                        $themeTech = is_array($synergy['themeTechnicalSeo'] ?? null)
                            ? $synergy['themeTechnicalSeo']
                            : ['hasViewport' => true, 'staticRobotsFiles' => [], 'backButtonHijackFiles' => []];
                        $techWarnings = [];
                        if (empty($themeTech['hasViewport'])) {
                            $techWarnings[] = '缺少 viewport';
                        }
                        if (!empty($themeTech['staticRobotsFiles']) && is_array($themeTech['staticRobotsFiles'])) {
                            $techWarnings[] = '硬编码 robots（' . implode('、', array_map('strval', $themeTech['staticRobotsFiles'])) . '）';
                        }
                        if (!empty($themeTech['backButtonHijackFiles']) && is_array($themeTech['backButtonHijackFiles'])) {
                            $techWarnings[] = '启发式检出可疑后退键劫持脚本（' . implode('、', array_map('strval', $themeTech['backButtonHijackFiles'])) . '）';
                        }
                        ?>
                        <p>
                            当前主题：<strong><?php echo TextHelper::escHtml((string) $synergy['themeName']); ?></strong>
                            （<code>$this->header()</code> 调用：<?php echo $synergy['themeHeaderOk'] ? '✅ 正常' : '⚠️ 未检测到，依赖智能接管模式兜底'; ?>
                            · 模板转义：<?php echo !empty($themeEsc['ok'])
                                ? '✅ 未检出直接方法输出（6 个核心模板）'
                                : '⚠️ 启发式检出 '
                                    . TextHelper::escHtml(implode('、', array_map('strval', $themeEscFiles)))
                                    . ' 含 <code>-&gt;title()</code>/<code>-&gt;fields-&gt;*()</code> 调用，请确认外层已做转义'; ?>
                            · 技术与反劫持：<?php echo $techWarnings === []
                                ? '✅ Viewport 正常 · 未检出后退劫持脚本'
                                : '⚠️ ' . TextHelper::escHtml(implode('；', $techWarnings)); ?>）
                            · 伪静态：<?php echo $synergy['rewriteOn'] ? '✅ 已开启' : '⚠️ 未开启'; ?>
                            · HTTPS：<?php echo $synergy['isHttps'] ? '✅ 已启用' : '⚠️ 未启用'; ?>
                        </p>
                        <?php if (!empty($synergy['ecosystem']) && is_array($synergy['ecosystem'])): ?>
                            <table class="seokit-synergy-table" style="margin-bottom:12px;">
                                <thead><tr><th>生态插件</th><th>协同状态</th><th>控制台</th></tr></thead>
                                <tbody>
                                <?php foreach ($synergy['ecosystem'] as $eco):
                                    $ecoPanel = (string) ($eco['panel'] ?? '');
                                    $ecoActive = !empty($eco['active']);
                                    ?>
                                    <tr>
                                        <td><strong><?php echo TextHelper::escHtml((string) $eco['label']); ?></strong></td>
                                        <td><?php echo TextHelper::escHtml((string) $eco['detail']); ?></td>
                                        <td>
                                            <?php if ($isAdmin && $ecoActive && $ecoPanel !== ''): ?>
                                                <a class="btn btn-xs" href="<?php echo TextHelper::escHtml($adminBaseUrl . '/extending.php?panel=' . rawurlencode($ecoPanel)); ?>">打开控制台 ↗</a>
                                            <?php else: ?>
                                                <span class="seokit-field-note">—</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        <?php endif; ?>
                        <?php if ((int) $config['enableFallbackSitemap'] === 1 && $overview['totalPublic'] > 2000): ?>
                            <div class="seokit-notice-banner" style="margin:0 0 12px;">
                                检测到本站公开内容超过 2,000 篇：SEOKit 兜底 Sitemap 已自动启用 <code>&lt;sitemapindex&gt;</code> 分页；建议安装并启用专业兄弟插件 <strong>SitemapExpert</strong> 以获得静态同步与图片 Sitemap 能力。
                            </div>
                        <?php endif; ?>
                        <table class="seokit-synergy-table">
                            <thead><tr><th>能力模块</th><th>当前负责方</th><th>冲突检测</th></tr></thead>
                            <tbody>
                            <?php foreach ($synergy['capabilities'] as $cap): ?>
                                <tr>
                                    <td><?php echo TextHelper::escHtml((string) $cap['label']); ?></td>
                                    <td><?php echo TextHelper::escHtml((string) $cap['owner']); ?></td>
                                    <td><?php echo !empty($cap['conflict']) ? '❌ 发现冲突，请关闭其中一方' : '✅ 正常'; ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                        <?php if ($isAdmin): ?>
                            <form method="post" action="<?php echo TextHelper::escHtml($security->getIndex('/action/seokit-admin?do=rebuild_index')); ?>" class="seokit-action-row" id="seokit-rebuild-form" data-chunk-url="<?php echo TextHelper::escHtml($chunkUrl); ?>">
                                <button type="submit" class="btn primary" id="seokit-rebuild-start">一键分批重建 SEO 与 URL/内链索引</button>
                                <a class="btn" href="<?php echo TextHelper::escHtml(rtrim((string) $options->index, '/') . '/llms.txt'); ?>" target="_blank" rel="noopener noreferrer">预览 /llms.txt ↗</a>
                            </form>
                            <div class="seokit-progress-wrap" id="seokit-rebuild-progress" hidden>
                                <div class="seokit-progress-meta">
                                    <span id="seokit-rebuild-status">准备开始…</span>
                                    <div>
                                        <button type="button" class="btn btn-xs" id="seokit-rebuild-pause">暂停</button>
                                        <button type="button" class="btn btn-xs primary" id="seokit-rebuild-resume" hidden>继续</button>
                                    </div>
                                </div>
                                <div class="seokit-progress-track"><div class="seokit-progress-fill" id="seokit-rebuild-bar"></div></div>
                                <div class="seokit-progress-meta seokit-tabular">
                                    <span id="seokit-rebuild-counts">0 / 0</span>
                                    <span id="seokit-rebuild-pct">0%</span>
                                </div>
                            </div>
                            <script>
                            (function () {
                              var form = document.getElementById('seokit-rebuild-form');
                              var btnStart = document.getElementById('seokit-rebuild-start');
                              var wrap = document.getElementById('seokit-rebuild-progress');
                              var bar = document.getElementById('seokit-rebuild-bar');
                              var statusEl = document.getElementById('seokit-rebuild-status');
                              var countsEl = document.getElementById('seokit-rebuild-counts');
                              var pctEl = document.getElementById('seokit-rebuild-pct');
                              var btnPause = document.getElementById('seokit-rebuild-pause');
                              var btnResume = document.getElementById('seokit-rebuild-resume');
                              if (!form || !window.fetch) return;
                              var chunkUrl = form.getAttribute('data-chunk-url');
                              var phase = 'urls', afterCid = 0, doneCount = 0, total = 0, paused = false, running = false;
                              function updateUi(label) {
                                statusEl.textContent = label;
                                var pct = total > 0 ? Math.min(100, Math.round((doneCount / total) * 100)) : 100;
                                bar.style.width = pct + '%';
                                countsEl.textContent = doneCount + ' / ' + total;
                                pctEl.textContent = pct + '%';
                              }
                              function step() {
                                if (paused || !running) return;
                                var fd = new FormData();
                                fd.append('phase', phase);
                                fd.append('after_cid', String(afterCid));
                                fd.append('limit', '50');
                                fetch(chunkUrl, { method: 'POST', body: fd, credentials: 'same-origin' })
                                  .then(function (r) { return r.json(); })
                                  .then(function (res) {
                                    if (!res || !res.ok) {
                                      running = false; btnStart.disabled = false;
                                      statusEl.textContent = (res && res.error) ? ('重建中断：' + res.error) : '重建失败，请重试。';
                                      return;
                                    }
                                    total = Number(res.total || 0);
                                    afterCid = Number(res.last_cid || 0);
                                    if (res.phase === 'urls') {
                                      if (res.done) { phase = 'analyze'; afterCid = 0; doneCount = 0; updateUi('阶段 2/2：评分与内链图谱重建中…'); }
                                      else { doneCount += Number(res.processed || 0); updateUi('阶段 1/2：构建永久链接索引…'); }
                                      setTimeout(step, 30);
                                    } else {
                                      doneCount += Number(res.processed || 0);
                                      if (res.done) {
                                        running = false; doneCount = total; btnStart.disabled = false;
                                        btnPause.hidden = true; btnResume.hidden = true;
                                        updateUi('全站索引重建完成！正在刷新大盘数据…');
                                        setTimeout(function () { window.location.reload(); }, 800);
                                      } else { updateUi('阶段 2/2：评分与内链图谱重建中…'); setTimeout(step, 30); }
                                    }
                                  })
                                  .catch(function () {
                                    running = false; btnStart.disabled = false;
                                    statusEl.textContent = '网络请求中断，可点击「继续」恢复。';
                                    btnPause.hidden = true; btnResume.hidden = false;
                                  });
                              }
                              form.addEventListener('submit', function (e) {
                                e.preventDefault(); phase = 'urls'; afterCid = 0; doneCount = 0; total = 0;
                                paused = false; running = true; wrap.hidden = false; btnStart.disabled = true;
                                btnPause.hidden = false; btnResume.hidden = true;
                                updateUi('阶段 1/2：构建永久链接索引…'); step();
                              });
                              btnPause.addEventListener('click', function () {
                                paused = true; btnPause.hidden = true; btnResume.hidden = false;
                                statusEl.textContent = '已暂停（当前进度已保存于页面）。';
                              });
                              btnResume.addEventListener('click', function () {
                                paused = false; running = true; btnPause.hidden = false; btnResume.hidden = true; step();
                              });
                            })();
                            </script>
                        <?php endif; ?>
                    </div>

                <?php elseif ($activeTab === 'terms'): ?>
                    <?php
                    $rawTermFilter = $request->get('filter');
                    $termFilter = is_string($rawTermFilter) && $rawTermFilter === 'thin' ? 'thin' : '';
                    $termsCtx = WorkbenchContextBuilder::buildTermsTab(
                        $db,
                        $query,
                        $page,
                        $pageSize,
                        $termFilter,
                        $options
                    );
                    ?>
                    <div class="seokit-card-box">
                        <h3>分类与标签 SEO 元数据</h3>
                        <?php if ($termFilter === 'thin'): ?>
                            <div class="seokit-notice-banner" style="margin:0 0 12px;">
                                当前体检下钻：<strong>空/薄分类或强制索引薄标签（文章数 ≤ 1 且允许索引）</strong>（共 <?php echo (int) $termsCtx['total']; ?> 项）。建议设为 <code>noindex</code> 或补充内容。
                                <a class="btn btn-xs" style="margin-left:8px;" href="<?php echo TextHelper::escHtml($panelBase . '&tab=terms'); ?>">查看全部分类与标签</a>
                            </div>
                        <?php endif; ?>
                        <form method="get" action="<?php echo TextHelper::escHtml($adminBaseUrl . '/extending.php'); ?>" class="seokit-filter-bar">
                            <input type="hidden" name="panel" value="SEOKit/panel.php" />
                            <input type="hidden" name="tab" value="terms" />
                            <?php if ($termFilter !== ''): ?>
                                <input type="hidden" name="filter" value="<?php echo TextHelper::escHtml($termFilter); ?>" />
                            <?php endif; ?>
                            <input type="text" name="q" class="seokit-input" value="<?php echo TextHelper::escHtml($query); ?>" placeholder="搜索分类/标签名称或别名…" />
                            <button type="submit" class="btn btn-s">筛选</button>
                            <?php if ($query !== '' || $termFilter !== ''): ?>
                                <a class="btn btn-xs" href="<?php echo TextHelper::escHtml($panelBase . '&tab=terms'); ?>">重置</a>
                            <?php endif; ?>
                        </form>
                        <?php if ($termsCtx['items'] !== []): foreach ($termsCtx['items'] as $item):
                            $term = $item['term'];
                            $tMeta = $item['meta'];
                            $mid = (int) $term['mid'];
                            $tType = (string) $term['type'];
                            ?>
                            <form method="post" action="<?php echo TextHelper::escHtml($security->getIndex('/action/seokit-admin?do=save_term_meta')); ?>" class="seokit-term-form" style="padding:12px 0;border-bottom:1px solid #e2e8f0;">
                                <input type="hidden" name="mid" value="<?php echo $mid; ?>" />
                                <input type="hidden" name="term_type" value="<?php echo TextHelper::escHtml($tType); ?>" />
                                <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;margin-bottom:8px;">
                                    <div>
                                        <strong><?php echo TextHelper::escHtml((string) $term['name']); ?></strong>
                                        <span class="seokit-field-tip" style="display:inline;margin-left:8px;"><?php echo $tType === 'category' ? '分类' : '标签'; ?> · <?php echo (int) $term['count']; ?> 篇</span>
                                    </div>
                                    <button type="submit" class="btn btn-s primary">保存</button>
                                </div>
                                <div class="seokit-field-grid">
                                    <input type="text" name="seo_title" class="seokit-input" value="<?php echo TextHelper::escHtml((string) $tMeta['seo_title']); ?>" placeholder="自定义 SEO 标题" />
                                    <input type="text" name="seo_desc" class="seokit-input" value="<?php echo TextHelper::escHtml((string) $tMeta['seo_desc']); ?>" placeholder="自定义 Meta 描述" />
                                    <select name="robots_noindex" class="seokit-select">
                                        <option value="0"<?php echo (int) $tMeta['robots_noindex'] === 0 ? ' selected' : ''; ?>>默认索引策略</option>
                                        <option value="2"<?php echo (int) $tMeta['robots_noindex'] === 2 ? ' selected' : ''; ?>>强制允许 index</option>
                                        <option value="1"<?php echo (int) $tMeta['robots_noindex'] === 1 ? ' selected' : ''; ?>>禁止索引 noindex</option>
                                    </select>
                                    <input type="text" name="canonical_url" class="seokit-input" value="<?php echo TextHelper::escHtml((string) $tMeta['canonical_url']); ?>" placeholder="自定义 Canonical URL（可选）" />
                                </div>
                            </form>
                        <?php endforeach; else: ?>
                            <p>暂无匹配的分类或标签。</p>
                        <?php endif; ?>
                        <ul class="typecho-pager">
                            <?php (new Box($termsCtx['total'], $page, $pageSize, $panelBase . '&tab=terms' . ($termFilter !== '' ? '&filter=' . rawurlencode($termFilter) : '') . '&q=' . rawurlencode($query) . '&page={page}'))->render(); ?>
                        </ul>
                    </div>

                <?php elseif ($activeTab === 'bulk'): ?>
                    <?php
                    $bulkCtx = WorkbenchContextBuilder::buildBulkTab($db, $options, $request, $query, $page, $pageSize);
                    $issue = $bulkCtx['issue'];
                    $total = $bulkCtx['total'];
                    $contents = $bulkCtx['contents'];
                    $postMetas = $bulkCtx['postMetas'];
                    $pageMetas = $bulkCtx['pageMetas'];
                    ?>
                    <div class="seokit-card-box">
                        <h3>批量编辑 SEO 标题、描述与焦点关键词</h3>
                        <form method="get" action="<?php echo TextHelper::escHtml($adminBaseUrl . '/extending.php'); ?>" class="seokit-filter-bar">
                            <input type="hidden" name="panel" value="SEOKit/panel.php" />
                            <input type="hidden" name="tab" value="bulk" />
                            <select name="issue" class="seokit-select">
                                <option value="">全部公开内容</option>
                                <?php foreach ($issueLabels as $ik => $il):
                                    if ($ik === 'broken_or_redirected_links' || $ik === 'thin_indexable_terms') {
                                        continue;
                                    }
                                    ?>
                                    <option value="<?php echo TextHelper::escHtml($ik); ?>"<?php echo $issue === $ik ? ' selected' : ''; ?>><?php echo TextHelper::escHtml($il); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <input type="text" name="q" class="seokit-input" value="<?php echo TextHelper::escHtml($query); ?>" placeholder="搜索标题或别名…" />
                            <button type="submit" class="btn btn-s">筛选</button>
                            <?php if ($issue !== '' || $query !== ''): ?>
                                <a class="btn btn-xs" href="<?php echo TextHelper::escHtml($panelBase . '&tab=bulk'); ?>">重置筛选</a>
                            <?php endif; ?>
                        </form>
                        <?php if ($issue !== ''): ?>
                            <div class="seokit-notice-banner" style="margin:0 0 12px;">
                                当前体检下钻：<strong><?php echo TextHelper::escHtml($issueLabels[$issue] ?? $issue); ?></strong>（共 <?php echo (int) $total; ?> 篇）。仅修改发生变更的行，未变更字段与历史自定义字段将完整保留。
                            </div>
                        <?php endif; ?>
                        <form method="post" action="<?php echo TextHelper::escHtml($security->getIndex('/action/seokit-admin?do=bulk_save_post_meta')); ?>">
                            <div class="typecho-table-wrap">
                                <table class="typecho-list-table">
                                    <thead>
                                    <tr><th>内容</th><th>焦点关键词</th><th>SEO 标题</th><th>Meta 描述</th><th>索引</th></tr>
                                    </thead>
                                    <tbody>
                                    <?php if ($contents !== []): foreach ($contents as $c):
                                        $cid = (int) $c['cid'];
                                        $cType = (string) $c['type'];
                                        $m = ($cType === 'page' ? ($pageMetas[$cid] ?? null) : ($postMetas[$cid] ?? null))
                                            ?? MetaRepository::emptyMeta($cType, $cid);
                                        $score = (int) $m['seo_score'];
                                        ?>
                                        <tr>
                                            <td>
                                                <span class="seokit-dot seokit-dot-<?php echo TextHelper::escHtml(ContentAnalyzer::scoreBucket($score)); ?>"></span>
                                                <a href="<?php echo TextHelper::escHtml($adminBaseUrl . ($cType === 'page' ? '/write-page.php?cid=' : '/write-post.php?cid=') . $cid); ?>"><?php echo TextHelper::escHtml((string) $c['title']); ?></a>
                                            </td>
                                            <td><input type="text" name="items[<?php echo $cid; ?>][focus_kw]" class="seokit-input" value="<?php echo TextHelper::escHtml((string) $m['focus_kw']); ?>" /></td>
                                            <td><input type="text" name="items[<?php echo $cid; ?>][seo_title]" class="seokit-input" value="<?php echo TextHelper::escHtml((string) $m['seo_title']); ?>" /></td>
                                            <td><input type="text" name="items[<?php echo $cid; ?>][seo_desc]" class="seokit-input" value="<?php echo TextHelper::escHtml((string) $m['seo_desc']); ?>" /></td>
                                            <td>
                                                <select name="items[<?php echo $cid; ?>][robots_noindex]" class="seokit-select">
                                                    <option value="0"<?php echo (int) $m['robots_noindex'] === 0 ? ' selected' : ''; ?>>默认</option>
                                                    <option value="2"<?php echo (int) $m['robots_noindex'] === 2 ? ' selected' : ''; ?>>index</option>
                                                    <option value="1"<?php echo (int) $m['robots_noindex'] === 1 ? ' selected' : ''; ?>>noindex</option>
                                                </select>
                                            </td>
                                        </tr>
                                    <?php endforeach; else: ?>
                                        <tr><td colspan="5">暂无匹配的已公开内容。</td></tr>
                                    <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                            <div class="seokit-action-row">
                                <button type="submit" class="btn primary">保存本页变更（自动生成撤销快照）</button>
                            </div>
                        </form>
                        <ul class="typecho-pager">
                            <?php (new Box($total, $page, $pageSize, $panelBase . '&tab=bulk&issue=' . rawurlencode($issue) . '&q=' . rawurlencode($query) . '&page={page}'))->render(); ?>
                        </ul>
                    </div>

                <?php elseif ($activeTab === 'links'): ?>
                    <?php
                    $linksCtx = WorkbenchContextBuilder::buildLinksTab($db, $options, $request, $query, $page, $pageSize);
                    $filter = $linksCtx['filter'];
                    $total = $linksCtx['total'];
                    ?>
                    <div class="seokit-card-box">
                        <h3>内链图谱：孤岛文章、基石内容与死链/301 旧链</h3>
                        <div class="seokit-action-row" style="margin-bottom:12px;">
                            <a class="btn btn-s<?php echo $filter === 'orphans' ? ' primary seokit-inline-btn' : ''; ?>" href="<?php echo TextHelper::escHtml($panelBase . '&tab=links&filter=orphans'); ?>">孤岛内容（入链=0）</a>
                            <a class="btn btn-s<?php echo $filter === 'cornerstone' ? ' primary seokit-inline-btn' : ''; ?>" href="<?php echo TextHelper::escHtml($panelBase . '&tab=links&filter=cornerstone'); ?>">基石内容（Cornerstone）</a>
                            <a class="btn btn-s<?php echo $filter === 'issues' ? ' primary seokit-inline-btn' : ''; ?>" href="<?php echo TextHelper::escHtml($panelBase . '&tab=links&filter=issues'); ?>">死链与 301 陈旧内链</a>
                        </div>
                        <form method="get" action="<?php echo TextHelper::escHtml($adminBaseUrl . '/extending.php'); ?>" class="seokit-filter-bar">
                            <input type="hidden" name="panel" value="SEOKit/panel.php" />
                            <input type="hidden" name="tab" value="links" />
                            <input type="hidden" name="filter" value="<?php echo TextHelper::escHtml($filter); ?>" />
                            <input type="text" name="q" class="seokit-input" value="<?php echo TextHelper::escHtml($query); ?>" placeholder="搜索标题或链接路径…" />
                            <button type="submit" class="btn btn-s">筛选</button>
                            <?php if ($query !== ''): ?>
                                <a class="btn btn-xs" href="<?php echo TextHelper::escHtml($panelBase . '&tab=links&filter=' . rawurlencode($filter)); ?>">重置</a>
                            <?php endif; ?>
                        </form>
                        <?php if ($linksCtx['deferred'] === true): ?>
                            <div class="seokit-synergy-box seokit-synergy-warn" style="margin-bottom:12px;">
                                <strong>大型站点冷启动提示：</strong>当前站点尚未生成全站体检快照，为避免同步全表扫描拖慢页面，孤岛文章与死链诊断已延迟计算。
                                <a class="btn btn-xs primary" style="margin-left:8px;" href="<?php echo TextHelper::escHtml($panelBase . '&tab=overview'); ?>">前往概览生成全站体检快照</a>
                            </div>
                        <?php endif; ?>
                        <?php if ($filter === 'issues'): ?>
                            <div class="typecho-table-wrap">
                                <table class="typecho-list-table">
                                    <thead><tr><th>来源内容</th><th>目标路径</th><th>锚文本</th><th>诊断结果</th></tr></thead>
                                    <tbody>
                                    <?php if ($linksCtx['issueRows'] !== []): foreach ($linksCtx['issueRows'] as $ir): ?>
                                        <tr>
                                            <td><a href="<?php echo TextHelper::escHtml($adminBaseUrl . ($ir['source_type'] === 'page' ? '/write-page.php?cid=' : '/write-post.php?cid=') . (string) $ir['source_cid']); ?>"><?php echo TextHelper::escHtml($ir['source_title']); ?></a></td>
                                            <td><code><?php echo TextHelper::escHtml($ir['target_path']); ?></code></td>
                                            <td><?php echo TextHelper::escHtml($ir['anchor'] !== '' ? $ir['anchor'] : '—'); ?></td>
                                            <td><?php echo TextHelper::escHtml($ir['detail']); ?></td>
                                        </tr>
                                    <?php endforeach; else: ?>
                                        <tr><td colspan="4">未检测到指向 301 重定向或未匹配的站内旧链接。</td></tr>
                                    <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php else: ?>
                            <div class="typecho-table-wrap">
                                <table class="typecho-list-table">
                                    <thead><tr><th>标题</th><th>SEO</th><th>可读/GEO</th><th>站内入链</th><th>站内出链</th><th>基石</th></tr></thead>
                                    <tbody>
                                    <?php if ($linksCtx['linkRows'] !== []): foreach ($linksCtx['linkRows'] as $lr):
                                        $cid = (int) $lr['cid'];
                                        $cType = (string) $lr['type'];
                                        $s = isset($lr['seo_score']) ? (int) $lr['seo_score'] : -1;
                                        $r = isset($lr['readability_score']) ? (int) $lr['readability_score'] : -1;
                                        ?>
                                        <tr>
                                            <td><a href="<?php echo TextHelper::escHtml($adminBaseUrl . ($cType === 'page' ? '/write-page.php?cid=' : '/write-post.php?cid=') . $cid); ?>"><?php echo TextHelper::escHtml((string) $lr['title']); ?></a></td>
                                            <td class="seokit-tabular"><span class="seokit-dot seokit-dot-<?php echo TextHelper::escHtml(ContentAnalyzer::scoreBucket($s)); ?>"></span> <?php echo $s >= 0 ? $s : '--'; ?></td>
                                            <td class="seokit-tabular"><span class="seokit-dot seokit-dot-<?php echo TextHelper::escHtml(ContentAnalyzer::scoreBucket($r)); ?>"></span> <?php echo $r >= 0 ? $r : '--'; ?></td>
                                            <td class="seokit-tabular"><?php echo (int) ($lr['incoming_links'] ?? 0); ?></td>
                                            <td class="seokit-tabular"><?php echo (int) ($lr['outgoing_links'] ?? 0); ?></td>
                                            <td><?php echo (int) ($lr['is_cornerstone'] ?? 0) === 1 ? '★ 是' : '—'; ?></td>
                                        </tr>
                                    <?php endforeach; else: ?>
                                        <tr><td colspan="6">暂无匹配内容。</td></tr>
                                    <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                        <ul class="typecho-pager">
                            <?php (new Box($total, $page, $pageSize, $panelBase . '&tab=links&filter=' . rawurlencode($filter) . '&q=' . rawurlencode($query) . '&page={page}'))->render(); ?>
                        </ul>
                    </div>

                <?php elseif ($activeTab === 'redirects'): ?>
                    <?php
                    $rCtx = WorkbenchContextBuilder::buildRedirectsTab($db, $request, $page, $pageSize);
                    $rq = $rCtx['rq'];
                    $lq = $rCtx['lq'];
                    ?>
                    <div class="seokit-card-box">
                        <h3>新增 / 更新重定向规则</h3>
                        <form method="post" action="<?php echo TextHelper::escHtml($security->getIndex('/action/seokit-admin?do=save_redirect')); ?>">
                            <div class="seokit-field-grid">
                                <div class="seokit-field">
                                    <label for="sk-r-src">源路径（同站相对路径）</label>
                                    <input id="sk-r-src" type="text" name="source_path" class="seokit-input" value="<?php echo TextHelper::escHtml($rCtx['prefillSource']); ?>" placeholder="/old-slug.html" required />
                                </div>
                                <div class="seokit-field">
                                    <label for="sk-r-tgt">目标 URL（410/451 可留空）</label>
                                    <input id="sk-r-tgt" type="text" name="target_url" class="seokit-input" placeholder="/new-slug.html" />
                                </div>
                                <div class="seokit-field">
                                    <label for="sk-r-type">匹配模式</label>
                                    <select id="sk-r-type" name="match_type" class="seokit-select">
                                        <option value="exact">精确匹配（exact）</option>
                                        <option value="prefix">路径段前缀（prefix）</option>
                                    </select>
                                </div>
                                <div class="seokit-field">
                                    <label for="sk-r-code">HTTP 状态码</label>
                                    <select id="sk-r-code" name="status_code" class="seokit-select">
                                        <option value="301">301 永久重定向</option>
                                        <option value="308">308 永久重定向（保方法）</option>
                                        <option value="302">302 临时重定向</option>
                                        <option value="307">307 临时重定向（保方法）</option>
                                        <option value="410">410 内容已永久删除</option>
                                        <option value="451">451 因法律原因不可用</option>
                                    </select>
                                </div>
                            </div>
                            <div class="seokit-action-row">
                                <input type="text" name="note" class="seokit-input" style="max-width:360px;" placeholder="备注（可选）" />
                                <button type="submit" class="btn primary">保存规则</button>
                            </div>
                            <p class="seokit-field-note" style="margin:8px 0 0;">
                                提示：<code>prefix</code> 目录重定向会自动保留并拼接子路径（如 <code>/old/post-1</code> → <code>/new/post-1</code>）；Google 2026.11 指南提醒勿将大量无等价替代页的 404 盲目 301 至首页 <code>/</code>（易被判为 Soft 404），永久删除建议返回 <code>410 Gone</code>。
                            </p>
                        </form>
                    </div>

                    <div class="seokit-card-box">
                        <div class="seokit-label-row" style="margin-bottom:10px;">
                            <h3 style="margin:0;">当前重定向规则（共 <?php echo (int) $rCtx['rTotal']; ?> 条）</h3>
                            <form method="post" action="<?php echo TextHelper::escHtml($security->getIndex('/action/seokit-admin?do=export_redirects_csv')); ?>">
                                <button type="submit" class="btn btn-s">导出 CSV</button>
                            </form>
                        </div>
                        <form method="get" action="<?php echo TextHelper::escHtml($adminBaseUrl . '/extending.php'); ?>" class="seokit-filter-bar">
                            <input type="hidden" name="panel" value="SEOKit/panel.php" />
                            <input type="hidden" name="tab" value="redirects" />
                            <input type="text" name="rq" class="seokit-input" value="<?php echo TextHelper::escHtml($rq); ?>" placeholder="搜索源路径、目标或备注…" />
                            <button type="submit" class="btn btn-s">筛选</button>
                            <?php if ($rq !== ''): ?>
                                <a class="btn btn-xs" href="<?php echo TextHelper::escHtml($panelBase . '&tab=redirects'); ?>">重置</a>
                            <?php endif; ?>
                        </form>
                        <div class="typecho-table-wrap">
                            <table class="typecho-list-table">
                                <thead><tr><th>源路径</th><th>模式</th><th>目标</th><th>状态码</th><th>命中</th><th>操作</th></tr></thead>
                                <tbody>
                                <?php if ($rCtx['redirects'] !== []): foreach ($rCtx['redirects'] as $r): ?>
                                    <tr>
                                        <td><code><?php echo TextHelper::escHtml((string) $r['source_path']); ?></code></td>
                                        <td><?php echo TextHelper::escHtml((string) $r['match_type']); ?></td>
                                        <td><code><?php echo TextHelper::escHtml((string) $r['target_url']); ?></code></td>
                                        <td class="seokit-tabular"><?php echo (int) $r['status_code']; ?></td>
                                        <td class="seokit-tabular"><?php echo (int) $r['hits']; ?></td>
                                        <td>
                                            <form method="post" action="<?php echo TextHelper::escHtml($security->getIndex('/action/seokit-admin?do=toggle_redirect')); ?>" style="display:inline;">
                                                <input type="hidden" name="id" value="<?php echo (int) $r['id']; ?>" />
                                                <input type="hidden" name="enabled" value="<?php echo (int) $r['enabled'] === 1 ? 0 : 1; ?>" />
                                                <button type="submit" class="btn btn-xs"><?php echo (int) $r['enabled'] === 1 ? '停用' : '启用'; ?></button>
                                            </form>
                                            <form method="post" action="<?php echo TextHelper::escHtml($security->getIndex('/action/seokit-admin?do=delete_redirect')); ?>" style="display:inline;">
                                                <input type="hidden" name="id" value="<?php echo (int) $r['id']; ?>" />
                                                <button type="submit" class="btn btn-xs btn-warn">删除</button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; else: ?>
                                    <tr><td colspan="6">暂无重定向规则。</td></tr>
                                <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                        <ul class="typecho-pager">
                            <?php (new Box($rCtx['rTotal'], $rCtx['redirPage'], $pageSize, $panelBase . '&tab=redirects&rq=' . rawurlencode($rq) . '&lq=' . rawurlencode($lq) . '&rpage={page}'))->render(); ?>
                        </ul>
                    </div>

                    <div class="seokit-card-box">
                        <div class="seokit-label-row" style="margin-bottom:10px;">
                            <h3 style="margin:0;">404 监控日志（自动剥离 Query 参数，共 <?php echo (int) $rCtx['lTotal']; ?> 条）</h3>
                            <?php if ($isAdmin): ?>
                                <form method="post" action="<?php echo TextHelper::escHtml($security->getIndex('/action/seokit-admin?do=clear_404')); ?>">
                                    <button type="submit" class="btn btn-s btn-warn">清空日志</button>
                                </form>
                            <?php endif; ?>
                        </div>
                        <form method="get" action="<?php echo TextHelper::escHtml($adminBaseUrl . '/extending.php'); ?>" class="seokit-filter-bar">
                            <input type="hidden" name="panel" value="SEOKit/panel.php" />
                            <input type="hidden" name="tab" value="redirects" />
                            <input type="text" name="lq" class="seokit-input" value="<?php echo TextHelper::escHtml($lq); ?>" placeholder="搜索 404 路径或来源…" />
                            <button type="submit" class="btn btn-s">筛选</button>
                            <?php if ($lq !== ''): ?>
                                <a class="btn btn-xs" href="<?php echo TextHelper::escHtml($panelBase . '&tab=redirects'); ?>">重置</a>
                            <?php endif; ?>
                        </form>
                        <div class="typecho-table-wrap">
                            <table class="typecho-list-table">
                                <thead><tr><th>404 路径</th><th>命中次数</th><th>最近访问</th><th>来源</th><th>操作</th></tr></thead>
                                <tbody>
                                <?php if ($rCtx['logs404'] !== []): foreach ($rCtx['logs404'] as $log): ?>
                                    <tr>
                                        <td><code><?php echo TextHelper::escHtml((string) $log['request_path']); ?></code></td>
                                        <td class="seokit-tabular"><?php echo (int) $log['hits']; ?></td>
                                        <td class="seokit-tabular"><?php echo gmdate('Y-m-d H:i', (int) $log['last_seen_at'] + (int) $options->timezone); ?></td>
                                        <td><?php echo TextHelper::escHtml((string) $log['referer']); ?></td>
                                        <td><a class="btn btn-xs" href="<?php echo TextHelper::escHtml($panelBase . '&tab=redirects&prefill_source=' . rawurlencode((string) $log['request_path'])); ?>">转为 301</a></td>
                                    </tr>
                                <?php endforeach; else: ?>
                                    <tr><td colspan="5">暂无 404 记录。</td></tr>
                                <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                        <ul class="typecho-pager">
                            <?php (new Box($rCtx['lTotal'], $rCtx['logPage'], $pageSize, $panelBase . '&tab=redirects&rq=' . rawurlencode($rq) . '&lq=' . rawurlencode($lq) . '&lpage={page}'))->render(); ?>
                        </ul>
                    </div>

                <?php elseif ($activeTab === 'tools'): ?>
                    <?php
                    $toolsCtx = WorkbenchContextBuilder::buildToolsTab();
                    $snap = $toolsCtx['snap'];
                    $cacheStatus = $toolsCtx['cacheStatus'];
                    $ckStatus = $toolsCtx['ckStatus'];
                    $diagLogs = $toolsCtx['diagLogs'];
                    ?>
                    <div class="seokit-card-box">
                        <h3>SEO 元数据与重定向全量备份 / 恢复</h3>
                        <p class="seokit-field-note" style="margin:0 0 10px;">
                            导出文件（<code>seokit-full-backup-v1</code>）包含脱敏全局配置、全部文章/页面/分类/标签 SEO 元数据（含 slug 便携映射）及重定向规则；恢复时自动剥离密钥、AI 服务地址与危险选项，并自动生成可撤销快照。
                        </p>
                        <div class="seokit-action-row" style="margin-bottom:14px;">
                            <?php if ($isAdmin): ?>
                                <form method="post" action="<?php echo TextHelper::escHtml($security->getIndex('/action/seokit-admin?do=export_full_backup')); ?>" style="display:inline;">
                                    <button type="submit" class="btn primary">导出全量备份 JSON</button>
                                </form>
                            <?php endif; ?>
                            <form method="post" action="<?php echo TextHelper::escHtml($security->getIndex('/action/seokit-admin?do=export_meta_csv')); ?>" style="display:inline;">
                                <button type="submit" class="btn btn-s">导出 SEO 元数据 CSV</button>
                            </form>
                        </div>
                        <?php if ($isAdmin): ?>
                            <form method="post" action="<?php echo TextHelper::escHtml($security->getIndex('/action/seokit-admin?do=import_full_backup')); ?>">
                                <textarea name="backup_json" rows="5" class="seokit-textarea" placeholder='粘贴 seokit-full-backup-v1 JSON 内容…'></textarea>
                                <div class="seokit-action-row">
                                    <select name="backup_mode" class="seokit-select" style="max-width:240px;">
                                        <option value="merge">合并恢复重定向规则（推荐）</option>
                                        <option value="replace">替换全部现有重定向规则</option>
                                    </select>
                                    <button type="submit" class="btn">恢复全量备份</button>
                                </div>
                            </form>
                        <?php endif; ?>
                    </div>

                    <?php if ($isAdmin): ?>
                        <?php $sbIntel = is_array($toolsCtx['seoBeerIntel'] ?? null) ? $toolsCtx['seoBeerIntel'] : null; ?>
                        <div class="seokit-card-box">
                            <div class="seokit-label-row" style="margin-bottom:8px;">
                                <h3 style="margin:0;">SEO.Beer 实时搜索算法与官方政策雷达（手动按需查询 · 零后台自动外联）</h3>
                                <form method="post" action="<?php echo TextHelper::escHtml($security->getIndex('/action/seokit-admin?do=check_seobeer_intel')); ?>" style="display:inline;">
                                    <button type="submit" class="btn btn-s primary">手动检查 SEO.Beer 最新动态</button>
                                </form>
                            </div>
                            <p class="seokit-field-note" style="margin:0 0 10px;">
                                严格遵循零后台自动联网原则：仅当管理员点击上方按钮时，通过 SSRF 防护客户端只读拉取 <code>seo.beer</code> 公开匿名 JSON 接口（算法更新、爬虫矩阵与官方文档变更），绝不上传任何站点数据。
                            </p>
                            <?php if ($sbIntel === null): ?>
                                <p class="seokit-field-note">尚未保存本地情报快照，点击右上角按钮即可按需同步一次（本地缓存 7 天）。</p>
                            <?php else:
                                $sbFetched = (int) ($sbIntel['fetchedAt'] ?? 0);
                                $sbAlerts = is_array($sbIntel['activeAlerts'] ?? null) ? $sbIntel['activeAlerts'] : [];
                                $sbRecent = is_array($sbIntel['recentUpdates'] ?? null) ? $sbIntel['recentUpdates'] : [];
                                $sbRules = is_array($sbIntel['newRules'] ?? null) ? $sbIntel['newRules'] : [];
                                $sbCrawler = is_array($sbIntel['crawlerAudit'] ?? null)
                                    ? $sbIntel['crawlerAudit']
                                    : ['remoteCount' => 0, 'localSynced' => false, 'newRemoteTokens' => []];
                                $sbNewTokens = is_array($sbCrawler['newRemoteTokens'] ?? null) ? $sbCrawler['newRemoteTokens'] : [];
                                ?>
                                <p style="margin:0 0 8px;font-size:12.5px;">
                                    上次手动同步：<strong><?php echo $sbFetched > 0 ? gmdate('Y-m-d H:i', $sbFetched + (int) $options->timezone) : '未知'; ?></strong>
                                    · 爬虫矩阵对齐：
                                    <?php if (!empty($sbCrawler['localSynced'])): ?>
                                        ✅ 本地内置三层爬虫矩阵已完全覆盖 SEO.Beer 最新库（<?php echo (int) ($sbCrawler['remoteCount'] ?? 0); ?> 个令牌）
                                    <?php elseif ($sbNewTokens !== []): ?>
                                        ⚠️ 远端新增 <?php echo count($sbNewTokens); ?> 个爬虫令牌：
                                        <?php foreach ($sbNewTokens as $nt):
                                            if (!is_array($nt)) {
                                                continue;
                                            }
                                            ?>
                                            <code><?php echo TextHelper::escHtml((string) ($nt['token'] ?? '')); ?></code>
                                        <?php endforeach; ?>
                                    <?php else: ?>
                                        ℹ️ 暂未获取到远端爬虫列表
                                    <?php endif; ?>
                                </p>
                                <?php if ($sbAlerts !== []): ?>
                                    <div class="seokit-notice-banner" style="margin:0 0 10px;">
                                        <strong>当前活跃 / 预告算法更新：</strong>
                                        <ul class="seokit-intel-list">
                                            <?php foreach ($sbAlerts as $al):
                                                if (!is_array($al)) {
                                                    continue;
                                                }
                                                $alUrl = (string) ($al['officialUrl'] ?? '');
                                                ?>
                                                <li>
                                                    <span class="seokit-sev seokit-sev-high"><?php echo TextHelper::escHtml((string) ($al['status'] ?? '')); ?></span>
                                                    <strong><?php echo TextHelper::escHtml((string) ($al['title'] ?? '')); ?></strong>
                                                    <?php if ($alUrl !== '' && strpos(strtolower($alUrl), 'https://') === 0): ?>
                                                        <a href="<?php echo TextHelper::escHtml($alUrl); ?>" target="_blank" rel="noopener noreferrer">官方状态 ↗</a>
                                                    <?php endif; ?>
                                                    <div class="seokit-field-note"><?php echo TextHelper::escHtml((string) ($al['summary'] ?? '')); ?></div>
                                                </li>
                                            <?php endforeach; ?>
                                        </ul>
                                    </div>
                                <?php endif; ?>
                                <?php if ($sbRules !== []): ?>
                                    <div style="margin-bottom:10px;">
                                        <strong style="font-size:12.5px;">最近官方政策新规（Top 5）：</strong>
                                        <ul class="seokit-intel-list">
                                            <?php foreach ($sbRules as $rl):
                                                if (!is_array($rl)) {
                                                    continue;
                                                }
                                                $rlUrl = (string) ($rl['targetUrl'] ?? '');
                                                ?>
                                                <li>
                                                    <code><?php echo TextHelper::escHtml((string) ($rl['vendor'] ?? '')); ?></code>
                                                    <strong><?php echo TextHelper::escHtml((string) ($rl['title'] ?? '')); ?></strong>
                                                    <?php if ($rlUrl !== '' && strpos(strtolower($rlUrl), 'https://') === 0): ?>
                                                        <a href="<?php echo TextHelper::escHtml($rlUrl); ?>" target="_blank" rel="noopener noreferrer">原文 ↗</a>
                                                    <?php endif; ?>
                                                </li>
                                            <?php endforeach; ?>
                                        </ul>
                                    </div>
                                <?php endif; ?>
                                <?php if ($sbRecent !== []): ?>
                                    <div>
                                        <strong style="font-size:12.5px;">近期算法更新台账（Top 5）：</strong>
                                        <ul class="seokit-intel-list">
                                            <?php foreach ($sbRecent as $ru):
                                                if (!is_array($ru)) {
                                                    continue;
                                                }
                                                $ruUrl = (string) ($ru['officialUrl'] ?? '');
                                                ?>
                                                <li>
                                                    <code><?php echo TextHelper::escHtml((string) ($ru['status'] ?? '')); ?></code>
                                                    <?php echo TextHelper::escHtml((string) ($ru['title'] ?? '')); ?>
                                                    <?php if ($ruUrl !== '' && strpos(strtolower($ruUrl), 'https://') === 0): ?>
                                                        <a href="<?php echo TextHelper::escHtml($ruUrl); ?>" target="_blank" rel="noopener noreferrer">链接 ↗</a>
                                                    <?php endif; ?>
                                                </li>
                                            <?php endforeach; ?>
                                        </ul>
                                    </div>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div>

                        <div class="seokit-card-box">
                            <h3>最近一次操作撤销快照</h3>
                            <?php if ($snap !== null): ?>
                                <p>
                                    快照来源：<strong><?php echo TextHelper::escHtml($snap['reason']); ?></strong>
                                    · 记录数：<?php echo (int) $snap['count']; ?> 条
                                    <?php echo $snap['hasRedirects'] ? '（含重定向规则）' : ''; ?>
                                    · 时间：<?php echo gmdate('Y-m-d H:i', (int) $snap['ts'] + (int) $options->timezone); ?>
                                </p>
                                <form method="post" action="<?php echo TextHelper::escHtml($security->getIndex('/action/seokit-admin?do=rollback_snapshot')); ?>">
                                    <button type="submit" class="btn btn-warn">一键撤销并恢复此快照</button>
                                </form>
                            <?php else: ?>
                                <p class="seokit-field-note">暂无待撤销快照。执行批量编辑或全量备份恢复后将自动生成。</p>
                            <?php endif; ?>
                        </div>

                        <div class="seokit-card-box">
                            <h3>仅全局配置 JSON 导入导出（不含密钥与 AI 地址）</h3>
                            <form method="post" action="<?php echo TextHelper::escHtml($security->getIndex('/action/seokit-admin?do=export_json')); ?>" style="margin-bottom:10px;">
                                <button type="submit" class="btn btn-s">导出配置 JSON</button>
                            </form>
                            <form method="post" action="<?php echo TextHelper::escHtml($security->getIndex('/action/seokit-admin?do=import_json')); ?>">
                                <textarea name="import_json" rows="4" class="seokit-textarea" placeholder='粘贴 SEOKit 导出的配置 JSON 内容…'></textarea>
                                <div class="seokit-action-row">
                                    <button type="submit" class="btn btn-s">导入并同步路由</button>
                                </div>
                            </form>
                        </div>

                        <div class="seokit-card-box">
                            <div class="seokit-label-row" style="margin-bottom:8px;">
                                <h3 style="margin:0;">公开接口缓存与脱敏诊断日志</h3>
                                <form method="post" action="<?php echo TextHelper::escHtml($security->getIndex('/action/seokit-admin?do=clear_cache')); ?>" style="display:inline;">
                                    <button type="submit" class="btn btn-s">清空缓存（v<?php echo (int) $cacheStatus['version']; ?> · <?php echo (int) $cacheStatus['files']; ?> 个文件<?php echo $ckStatus['available'] ? ' · CacheKit: ' . TextHelper::escHtml(strtoupper($ckStatus['driver'])) : ''; ?>）</button>
                                </form>
                            </div>
                            <div class="seokit-label-row" style="margin-bottom:8px;">
                                <span class="seokit-field-note" style="margin:0;">最近 30 条异常摘要（已自动脱敏密钥、Token 与密码）：</span>
                                <?php if ($diagLogs !== []): ?>
                                    <form method="post" action="<?php echo TextHelper::escHtml($security->getIndex('/action/seokit-admin?do=clear_diag_logs')); ?>" style="display:inline;">
                                        <button type="submit" class="btn btn-xs btn-warn">清空日志</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                            <?php if ($diagLogs !== []): ?>
                                <div class="typecho-table-wrap">
                                    <table class="typecho-list-table">
                                        <thead><tr><th>时间</th><th>操作</th><th>CID</th><th>摘要</th></tr></thead>
                                        <tbody>
                                        <?php foreach ($diagLogs as $dl): ?>
                                            <tr>
                                                <td class="seokit-tabular"><?php echo gmdate('Y-m-d H:i', (int) $dl['ts'] + (int) $options->timezone); ?></td>
                                                <td><code><?php echo TextHelper::escHtml($dl['op']); ?></code></td>
                                                <td class="seokit-tabular"><?php echo $dl['cid'] > 0 ? (int) $dl['cid'] : '—'; ?></td>
                                                <td><?php echo TextHelper::escHtml($dl['msg']); ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            <?php else: ?>
                                <p class="seokit-field-note">✅ 暂无异常诊断记录。</p>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
</main>
<?php
include 'copyright.php';
include 'common-js.php';
include 'table-js.php';
include 'footer.php';
