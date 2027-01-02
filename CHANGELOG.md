# 更新日志 (`SEOKit`)

本项目遵循语义化版本规范，兼容 PHP `7.4 ~ 8.6` 与 Typecho `v1.2.1` / `v1.3.0` / `master` (`1.3.1-rc`)。

## v1.2.1 (2027-01-02)

### 安全与数据可靠性修复
- **只写密码输入与防 `#param:0#` 二次替换损坏**：新增 `Service/WriteOnlyPassword.php`（继承 `Password`，覆盖 `input()` / `value()` / `inputValue()` 强制输出 `value=""` 与 `autocomplete="new-password"`），将 `aiApiKey` 与 `baiduPushToken` 替换为只写密码框，消除后台设置页回显密钥的风险；新增 `ConfigManager::saveToDb()` 改用 `Query::expression()` + `quoteValue()` 并在内存中同步更新 `Options::alloc()` 缓存，同时替换 `persistAndSyncRoutes()` 与 `Plugin::configHandle($isInit)` 中的 `Helper::configPlugin()`，彻底消除字面量 `#param:0#` 引发的二次替换损坏。
- **停用数据策略提示文案修正**：更新 `SettingsFormRenderer` 中 `dropDataOnDeactivate` 标签与说明，明确区分“保留 `seokit_*` 数据表（元数据、内链、重定向与 404 日志）”与“Typecho 核心在禁用插件时会按原生机制清除 `plugin:SEOKit` 插件选项行”。
- **全量备份 `replace` 模式环路预检与重叠前缀死循环拦截**：`RedirectManager::wouldRuleSetCycle()` 引入重叠前缀子路径投影与记忆化函数图遍历，拦截 `/b/x → /a/x` + `/a → /b` 等重叠 `prefix` 死循环；`BackupRestoreService::importFullBackup()` 在 `replace` 模式下先整批内存无环预检，检测到环路自动回退逐条校验；`dispatch()` 单跳回环兜底扩展至任意反向匹配规则；`resolveChainTarget()` 链扁平化完整保留目标 `?query#fragment`。
- **HTML → Markdown 协议白名单与表格实体保护**：`HtmlToMarkdownConverter::sanitizeResolvedUrl()` 在相对路径拼接前显式识别全部 URI Scheme，正确保留 `mailto:` / `tel:` 并拒绝 `ftp:` 等非白名单协议，同时完整保留相对 URL 的 `?query#fragment` 与纯页内 `#anchor`；GFM 表格转换结果纳入占位符保护，避免单元格内 `<code>&lt;div&gt;</code>` 被二次剥离。
- **批量编辑权限与双槽位撤销快照**：`AdminAction` 为 `bulk_save_post_meta` 补齐 `editor` 角色门禁，仅针对实际变更行生成快照并在快照失败时中止入库；`BackupRestoreService` 拆分全局备份与局部批量编辑双槽位快照，防止批量编辑覆盖未消费的全局恢复快照。

### 性能与前台/工作台打磨
- **默认批量编辑 SQL 分页与非阻塞体检读锁**：`HealthAuditService::queryBulkContents()` 默认列表改走 SQL `COUNT(*) + page()` 分页；体检与死链读路径统一改为非阻塞 `flock`，锁忙时立即返回 7 天旧快照或降级摘要；大站冷启动时「内链与孤岛」页签展示明确的待扫描引导。
- **单篇 Markdown $O(1)$ 缓存指纹**：`LlmsTxtGenerator::getCachedSingleMarkdown()` 改用 `PublicCache::currentVersion()` + 单篇维度指纹，消除全表聚合查询；作者 Frontmatter 折叠换行符。
- **前台 `<head>` 与基础健壮性**：`HeadManager` 补齐 `%%date%%` / `%%modified%%` / 站点时区 `%%currentyear%%` 变量、修复 `/{directory}.html` 独立页 `noindex` 自检基准 URL、解耦 Schema 封面图与 `enableSocialCards` 开关，并避免搜索页 Schema `@id` 与首页碰撞；`Plugin::activate()` 恢复已保存配置路由；`SafeHttpClient` 拒绝尾点主机名；`UrlIndexService::warmIfEmpty()` 首次预热上限降至 200；`SeoBeerClient` 修正 `respectsRobotsTxt` 布尔解析；`DiagnosticLogger` 扩展 Base64 Bearer Token 脱敏字符集。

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
