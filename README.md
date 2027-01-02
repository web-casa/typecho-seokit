# SEOKit (`SEOKit`)

[![Release](https://img.shields.io/github/v/release/web-casa/typecho-seokit?label=release)](https://github.com/web-casa/typecho-seokit/releases/latest)
[![QA](https://img.shields.io/github/actions/workflow/status/web-casa/typecho-seokit/qa.yml?label=QA)](https://github.com/web-casa/typecho-seokit/actions/workflows/qa.yml)
![Typecho](https://img.shields.io/badge/Typecho-1.2.1%20~%201.3.1--rc-467b96)
![PHP](https://img.shields.io/badge/PHP-7.4%20~%208.6-777bb4)
[![License: MIT](https://img.shields.io/badge/License-MIT-green.svg)](LICENSE)

Yoast SEO 质感的 Typecho 专业 SEO & GEO 优化插件，**运行时零第三方依赖**，内置「简单模式 / 高级模式」双视图与独立 `SEOKit 工作台`。

[官网主页](https://web.casa/typecho) · [下载安装包 `SEOKit.zip`](https://github.com/web-casa/typecho-seokit/releases/latest) · [反馈问题](https://github.com/web-casa/typecho-seokit/issues)

## 核心亮点

- **Yoast 质感 5-Tab 实时编辑器面板**：提供「SEO 分析与预览」「可读性与 GEO」「Schema 结构化数据」「Social 社交卡片」「内链助手（零依赖本地推荐 + 一键插入 Markdown 链接 + 入出链明细）」与右侧栏双红绿灯评分胶囊，深度适配中文（CJK）与英文混排字数、真实 SERP 像素宽度截断、过渡词、段落墙、首段直答与打开即检的焦点词蚕食预警。
- **免改主题智能 `<head>` 接管**：默认在 `</head>` 之前有界重写 `<title>` 并按 SEOKit 实际输出族类精准去重（关闭社交卡片等模块时保留主题原有标签；超 2MB 或异常 HTML 自动 Fail-Open 透传），支持分页归档自引用 Canonical 与自动页码标题、横排默认面包屑 CSS。
- **Connected Schema `@graph` 与多源社交卡片**：按 `@id` 串联 `Organization`/`Person` ↔ `WebSite` ↔ `WebPage` ↔ `BlogPosting`/`Article`/`TechArticle`/`NewsArticle`/`SoftwareApplication`（支持可选 `app_category`/`app_os`/`app_price`/`app_currency`，无价格自动回退 `TechArticle` 防 GSC 报错；历史 `QAPage` 优雅回退 `Article`）↔ `BreadcrumbList`（站点时区 W3C 时间戳）；Open Graph 与 X 卡片输出 `og:image:alt` / `twitter:image:alt` 并支持多级封面回退。
- **独立 5 表跨库 Indexables 与 `O(1)` 路径索引**：统一支持 MySQL / MariaDB、PostgreSQL、SQLite 三库幂等自动升级（`SCHEMA_VERSION = 3`，含 `{prefix}seokit_meta.schema_data` 与 `{prefix}seokit_url_index` 哈希路径索引，消除发文全表扫表）；隔离 Typecho `1.2.1` / `1.3.0+` 草稿与修订版 SEO 数据不污染线上版本；维护有向内链边并支持死链/指向 301 旧链检查。
- **6-Tab 工作台、`P0 → P1 → P2` 门禁体检与全量备份撤销**：提供「体检大盘（18 项 `P0/P1/P2` 分级门禁与 `[Google 官方规范]`/`[启发式建议]` 证据徽章可下钻巡检 + 游标分批进度条重建索引 + 分片缓存快照 + 主题转义/Viewport/反后退键劫持启发式诊断）」「分类与标签 SEO（支持薄分类/标签 `filter=thin` 下钻）」「批量编辑器（老站字段无损继承 + 增量评分 + 问题筛选）」「内链与孤岛」「重定向与 404（前缀子路径保留拼接与 Soft-404 提醒 + 搜索分页）」「工具与备份（`seokit-full-backup-v1` 全量备份恢复 + CSV 导出 + 一键撤销快照 + 手动按需 SEO.Beer 实时情报诊断卡片 + 缓存与脱敏诊断日志）」。
- **`/llms.txt` 缓存、RFC 9309 三层 AI 爬虫矩阵与 `SitemapExpert` 零冲突智能协同**：默认开启 `/llms.txt`（内置版本号缓存与 `ETag` / `304` 条件请求）；可选解耦的零信任结构化 HTML→Markdown 交付（含缓存与默认关闭的 `Accept: text/markdown` 协商）；内置 `/robots.txt` 遵循 RFC 9309 在命名 AI 分组内重复受限路径并区分搜索/训练/用户触发三层爬虫（支持可选 `Content-Signal`）；默认关闭可能冲突的 `/sitemap.xml`（兜底超 2,000 篇自动输出 `<sitemapindex>` 分页与空分片短路防护）、`/robots.txt` 与主动推送路由，并与 [SitemapExpert](https://github.com/web-casa/typecho-sitemap-expert) 无缝协同。

## 产品截图

### 撰写页 Yoast 4-Tab 实时分析与 SERP 预览
![撰写页 Yoast 4-Tab 实时分析](docs/screenshots/02-editor-metabox.png)

### 社交分享卡片（Open Graph / X）预览
![Social 社交卡片预览](docs/screenshots/03-editor-social.png)

### 插件设置（简单模式与 SitemapExpert 协同诊断）
![插件设置简单模式](docs/screenshots/01-settings-simple.png)

### SEOKit 工作台体检大盘
![SEOKit 工作台体检大盘](docs/screenshots/04-workbench.png)

## 快速安装

1. 从 [GitHub Releases](https://github.com/web-casa/typecho-seokit/releases/latest) 下载 `SEOKit.zip`，解压 `SEOKit/` 目录至 Typecho 站点的 `usr/plugins/SEOKit/`。
2. 登录 Typecho 后台 **控制台 → 插件**，启用 **SEOKit**。
3. 前往 **设置插件** 查看环境与协同诊断，并在 **管理 → SEOKit 工作台** 一键扫描历史文章建立 SEO 与内链索引。

## 主题面包屑调用（可选）

若未开启「自动前置面包屑导航」，可在主题模板 `post.php` / `page.php` / `archive.php` 中手动调用：

```php
<?php if (class_exists('\TypechoPlugin\SEOKit\Plugin')) {
    \TypechoPlugin\SEOKit\Plugin::renderBreadcrumbs($this, true);
} ?>
```

## 常见问题

- **支持哪些环境？** Typecho `1.2.1` / `1.3.0` / `1.3.1-rc`，PHP `7.4 ~ 8.6`，MySQL / MariaDB / PostgreSQL / SQLite3，无需安装 Composer 运行时依赖。
- **与 `SitemapExpert` 一起使用会冲突吗？** 不会。`SEOKit` 默认不注册 `/sitemap.xml`、`/robots.txt` 与主动推送路由，保存正式文章时会同步共享字段并通知 `SitemapExpert` 刷新缓存。
- **停用插件会丢失 SEO 数据吗？** 默认保留全部数据表与 SEO 元数据；仅在高级设置显式选择「停用时删除全部 SEOKit 数据表」时才会清理。
- **本地开发与测试**：运行 `composer install && bash scripts/qa.sh` 执行 L1–L5 全量静态检查、多核心 PHPUnit、白名单打包与安全审计。

## 开源协议

[MIT License](LICENSE) © [web.casa](https://web.casa/typecho)
