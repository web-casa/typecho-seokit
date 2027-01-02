# 更新日志 (`SEOKit`)

本项目遵循语义化版本规范，兼容 PHP `7.4 ~ 8.6` 与 Typecho `v1.2.1` / `v1.3.0` / `master` (`1.3.1-rc`)。

## v1.2.0 (2027-01-02)

### 爬虫治理与 RFC 9309 合规
- **2027.01 三层 AI 爬虫矩阵**：在 `FallbackSitemapGenerator` 中对齐 `AI_SEARCH_BOTS`（`OAI-SearchBot`、`Claude-SearchBot`、`PerplexityBot`、`Amazonbot`、`Amzn-SearchBot`）、`AI_TRAIN_BOTS`（`GPTBot`、`Google-Extended`、`GoogleOther`、`ClaudeBot`、`Applebot-Extended`、`Meta-ExternalAgent`、`Bytespider`、`CCBot`）与 `AI_USER_FETCH_BOTS`（`ChatGPT-User`、`Claude-User`、`Perplexity-User`、`Amzn-User`），明确提示 `Google-Extended` / `Applebot-Extended` 仅为 `robots.txt` 声明令牌。
- **RFC 9309 §2.2.1 命名组修复与 `Content-Signal`**：在每个命名 `User-agent:` 分组内重复受限后台与 `/action/` 路径屏蔽（保留 `/search/` 可抓取以便读取 `noindex, follow`）；新增可选 `robotsContentSignal` 声明与兜底 Sitemap 空分片短路防护。

### Schema 富结果防错、Canonical 与社交卡片
- **Schema 富结果合规**：移除文章侧栏裸 `QAPage` 选项（历史值优雅回退 `Article`）；`SoftwareApplication` 新增可选结构化字段（`app_category`、`app_os`、`app_price`、`app_currency`，存入新增 `seokit_meta.schema_data` 列，`SCHEMA_VERSION = 3`），填价（含免费 `0`）时输出有效 `Offer`，留空自动回退 `TechArticle` 以避免 GSC `Missing field "offers"` 报错；`ProfilePage` 挂载 `mainEntity`，个人站 `Person` 去重，`noindexSearch=1` 时省略 `SearchAction`，作者链接优先 `author->url`。
- **Robots 预览指令与冲突抑制**：默认可索引页面输出 `max-snippet:-1, max-image-preview:large, max-video-preview:-1`（`nosnippet` 时自动抑制并标注 AI Overviews / AI Mode 失格风险）；`noindex` 页面自动抑制异页 `<link rel="canonical">`（保留 `og:url` 与 Schema 自身 URL）。
- **社交图 Alt 属性**：`SocialCardBuilder` 输出 `og:image:alt` 与 `twitter:image:alt`。

### 中文内容分析、重定向与 Agentic Markdown
- **JS/PHP 双端同步分析器**：升级 `kw_slug`（中文焦点词 + 规范英文连字符别名判 `good`，下划线/超长判 `warn`）与 `kw_density`（600+ 字/词自然出现 `>= 2` 次判 `good`），并同步更新双端一致性语料库。
- **前缀重定向子路径保留与 Soft-404 告警**：`RedirectManager::resolveMatchedTarget()` 对 `prefix` 规则自动保留并拼接子路径（`/`、带 `?`/`#` 或文件后缀目标除外），并补齐跨规则循环检测；重定向目标为 `/` 时提示 Google 2026.11 Soft 404 风险。
- **结构化 HTML → Markdown 与可选内容协商**：新增零依赖 `Service/HtmlToMarkdownConverter.php`，完整保留标题、代码块、列表、引用、链接、图片与 GFM 表格；`PublicAction::markdown()` 启用单篇缓存与 `max-age=3600`；新增默认关闭的 `enableMarkdownNegotiation` 支持显式 `Accept: text/markdown` 协商（附 `Vary: Accept`、`X-Robots-Tag: noindex, follow` 与 `Link: <...>; rel="canonical"`）。

### `P0 → P1 → P2` 门禁体检、主题诊断与 SEO.Beer 情报雷达
- **18 项分级门禁体检**：`HealthAuditService` 升级为 `P0 → P1 → P2` 门禁模型与 `[Google 官方规范]` / `[启发式建议]` 证据徽章；新增 `canonical_noindex_conflict`、`schema_missing_required`、`nosnippet_on_public`、`fake_freshness_year`、`thin_indexable_terms`（支持 `tab=terms&filter=thin` 下钻）、`img_cls_or_lcp_risk`；重复标题/描述、关键词蚕食、薄内容、缺少描述与孤岛文章严格限定于可索引公开内容口径。
- **主题技术 SEO 与反后退键劫持诊断**：`SynergyDetector::inspectThemeTechnicalSeo()` 检测 `<meta name="viewport">`、硬编码 `robots` 标签与可疑 `history.pushState` + `popstate` 脚本（Google 2026.11 反垃圾政策 FAQ）。
- **手动按需 SEO.Beer 实时情报卡片**：`SafeHttpClient::get()` 复用 SSRF 防护能力，新增管理员手动 POST 触发（RBAC + CSRF + 10 秒冷却、**零后台自动外联**）的 `Service/SeoBeerClient.php`，在工作台「工具与备份」中展示活跃/预告算法更新、爬虫矩阵对齐状态与官方文档新规快照。

## v1.1.1 (2027-01-02)

### 生态协同与缓存可靠性
- **接入 `SitemapExpert v1.1.0` 公开门面**：在 `Service/EcosystemBridge.php` 中优先调用 `SitemapExpert::invalidate()` 与 `SitemapExpert::notifyCidsUpdated()`（并保留 `v1.0.x` 兼容回退、钩子存在性校验与停用 `finally` 保护），实现内容变更与批量操作后的精准 Sitemap 失效与去重推送。
- **统一生态桥接层**：收敛至 `Service/EcosystemBridge.php`（移除冗余 `CacheKitBridge.php` 与 `.php-cs-fixer.cache`），统一协同 `CacheKit`（`seokit_public` 分组）、`SpeedKit`、`SecurityKit` 与 `SitemapExpert`；修正 `SynergyDetector.php` 与 `panel.php` 的 `CacheKit` 驱动状态读取字段（`$ckStatus['driver']`）。
- **公共缓存与并发保护**：完善 `PublicCache::acquireLock()` 锁文件维护，`gc()` 自动跳过 `.lock` 与 `.tmp.*` 临时文件。

### GEO 优化、健康审计与架构拆分
- **GEO 与主题审查增强**：新增 GEO 摘要/要点（Summary / Takeaways）、可引用性（Citability）与内容新鲜度检查，以及主题输出转义审计。
- **游标分批健康扫描与冷启动保护**：`HealthAuditService` 支持游标分批扫描与快照缓存；小站（`<= $deferThreshold`）在快照陈旧时自动重扫而非返回过期数据。
- **入口类拆分与多桶内链召回**：拆分超千行入口类并新增多桶内链召回与推荐算法，完善 JS/PHP 评分一致性。

### QA 与 CI 升级
- **三库测试框架与静态门禁**：升级 MariaDB `11.4` / PostgreSQL `17` / SQLite 三库测试框架、边界测试与 Mago / PHPantom 静态门禁；完成三方交叉评审安全修复（包括 `panel.php` 输入类型防护、`LIKE ESCAPE` 修复与相对 Canonical 处理）。
- **CI 矩阵修复**：将 `tests/bootstrap.php` 第三方内核（`var/` / `vendor/`）弃用警告过滤阈值调整至 `PHP_VERSION_ID >= 80100`，修复 PHP `8.1–8.3` 矩阵误报。

## v1.1.0 (2026-12-30)

### 首发特性
- 双红绿灯实时 SEO 与可读性分析编辑器侧栏。
- Connected Schema `@graph` JSON-LD、Social (Open Graph / Twitter Card) 卡片与面包屑导航。
- 301/302 重定向管理、404 监控与 `/llms.txt` AI 索引支持。
- `SEOKit` 后台工作台、备份导出/导入与基础静态检查。
