# 更新日志 (`SEOKit`)

本项目遵循语义化版本规范，兼容 PHP `7.4 ~ 8.6` 与 Typecho `v1.2.1` / `v1.3.0` / `master` (`1.3.1-rc`)。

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
