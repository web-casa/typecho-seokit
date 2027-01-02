<?php

declare(strict_types=1);

namespace TypechoPlugin\SEOKit\Tests\Seo;

use TypechoPlugin\SEOKit\Service\ConfigManager;
use TypechoPlugin\SEOKit\Service\ContentAnalyzer;
use TypechoPlugin\SEOKit\Service\DiagnosticLogger;
use TypechoPlugin\SEOKit\Service\EligibilityPolicy;
use TypechoPlugin\SEOKit\Service\FallbackSitemapGenerator;
use TypechoPlugin\SEOKit\Service\HeadManager;
use TypechoPlugin\SEOKit\Service\HealthAuditService;
use TypechoPlugin\SEOKit\Service\HtmlToMarkdownConverter;
use TypechoPlugin\SEOKit\Service\LlmsTxtGenerator;
use TypechoPlugin\SEOKit\Service\MetaRepository;
use TypechoPlugin\SEOKit\Service\PublicCache;
use TypechoPlugin\SEOKit\Service\SafeHttpClient;
use TypechoPlugin\SEOKit\Service\SchemaGraphBuilder;
use TypechoPlugin\SEOKit\Service\SeoBeerClient;
use TypechoPlugin\SEOKit\Service\SocialCardBuilder;
use TypechoPlugin\SEOKit\Service\SynergyDetector;
use TypechoPlugin\SEOKit\Service\WorkbenchContextBuilder;
use TypechoPlugin\SEOKit\Tests\TestCase\TypechoSqliteTestCase;
use Widget\Archive;

final class SeoBeerAnd2027PolicyTest extends TypechoSqliteTestCase
{
    public function testRobotsRfc9309ContentSignalAndEmptySitemapGuard(): void
    {
        $options = $this->reloadOptions();
        $cfg = ConfigManager::defaults();
        $cfg['robotsAiSearchPolicy'] = 'allow';
        $cfg['robotsAiTrainPolicy'] = 'disallow';
        $cfg['robotsContentSignal'] = 1;

        $robots = FallbackSitemapGenerator::generateRobotsTxt($this->db, $options, $cfg);
        self::assertStringContainsString(
            "User-agent: OAI-SearchBot\nDisallow: /admin/\nDisallow: /action/\nContent-Signal: search=yes, ai-input=yes, ai-train=no\nAllow: /",
            $robots
        );
        self::assertStringContainsString(
            "User-agent: GPTBot\nContent-Signal: search=yes, ai-input=yes, ai-train=no\nDisallow: /\n",
            $robots
        );
        self::assertStringNotContainsString('Disallow: /search/', $robots);

        // When AI search is disallowed, Tier 3 user-fetch bots (including Amzn-User) are disallowed too.
        $cfgDisallow = $cfg;
        $cfgDisallow['robotsAiSearchPolicy'] = 'disallow';
        $robotsDis = FallbackSitemapGenerator::generateRobotsTxt($this->db, $options, $cfgDisallow);
        self::assertStringContainsString("User-agent: Amzn-User\n", $robotsDis);
        self::assertStringContainsString("Disallow: /\n", $robotsDis);

        // Empty sitemap chunk must return null (404) instead of emitting empty <urlset>.
        self::assertNull(FallbackSitemapGenerator::generateSitemapPageXml($this->db, $options, 99));
    }

    public function testSchemaRichResultGuardsAndSocialImageAlt(): void
    {
        $freeApp = SchemaGraphBuilder::buildGraph([
            'site_url' => 'https://example.com',
            'page_url' => 'https://example.com/app/',
            'entity_type' => 'person',
            'entity_name' => '张三',
            'archive_type' => 'post',
            'schema_type' => 'SoftwareApplication',
            'schema_data' => json_encode([
                'app_category' => 'DeveloperApplication',
                'app_os' => 'Linux',
                'app_price' => '0',
                'app_currency' => 'USD'
            ]),
            'title' => 'SEOKit 插件',
            'headline' => 'SEOKit 插件',
            'author_name' => '张三',
            'search_target' => ''
        ]);
        $types = array_column($freeApp['@graph'], '@type');
        self::assertContains('SoftwareApplication', $types);
        $personCount = count(array_keys($types, 'Person', true));
        self::assertSame(1, $personCount, 'Personal-site Person entity must be deduplicated');

        $swNode = null;
        $webSiteNode = null;
        foreach ($freeApp['@graph'] as $node) {
            if (($node['@type'] ?? '') === 'SoftwareApplication') {
                $swNode = $node;
            }
            if (($node['@type'] ?? '') === 'WebSite') {
                $webSiteNode = $node;
            }
        }
        self::assertIsArray($swNode);
        self::assertSame('0', $swNode['offers']['price'] ?? null);
        self::assertSame('USD', $swNode['offers']['priceCurrency'] ?? null);
        self::assertIsArray($webSiteNode);
        self::assertArrayNotHasKey('potentialAction', $webSiteNode);

        // Missing price must fall back to TechArticle to prevent GSC Missing field "offers".
        $noPriceApp = SchemaGraphBuilder::buildGraph([
            'site_url' => 'https://example.com',
            'page_url' => 'https://example.com/app2/',
            'archive_type' => 'post',
            'schema_type' => 'SoftwareApplication',
            'schema_data' => '',
            'title' => '无价格工具'
        ]);
        self::assertContains('TechArticle', array_column($noPriceApp['@graph'], '@type'));
        self::assertNotContains('SoftwareApplication', array_column($noPriceApp['@graph'], '@type'));

        // Legacy QAPage falls back to Article.
        $legacyQa = SchemaGraphBuilder::buildGraph([
            'site_url' => 'https://example.com',
            'page_url' => 'https://example.com/qa/',
            'archive_type' => 'post',
            'schema_type' => 'QAPage',
            'title' => '历史问答文章'
        ]);
        self::assertContains('Article', array_column($legacyQa['@graph'], '@type'));
        self::assertNotContains('QAPage', array_column($legacyQa['@graph'], '@type'));

        // ProfilePage must attach mainEntity pointing to publisher entity @id.
        $profile = SchemaGraphBuilder::buildGraph([
            'site_url' => 'https://example.com',
            'page_url' => 'https://example.com/about/',
            'entity_type' => 'organization',
            'entity_name' => 'Example Org',
            'archive_type' => 'page',
            'schema_type' => 'ProfilePage',
            'title' => '关于我们'
        ]);
        $profileNode = null;
        foreach ($profile['@graph'] as $node) {
            if (($node['@type'] ?? '') === 'ProfilePage') {
                $profileNode = $node;
            }
        }
        self::assertIsArray($profileNode);
        self::assertSame('https://example.com/#organization', $profileNode['mainEntity']['@id'] ?? null);

        // Social tags emit og:image:alt and twitter:image:alt.
        $socialTags = SocialCardBuilder::buildTags([
            'og_type' => 'article',
            'og_title' => '测试文章标题',
            'og_desc' => '测试描述',
            'url' => 'https://example.com/post/',
            'site_name' => 'Test Site',
            'og_image' => 'https://example.com/cover.png'
        ]);
        $socialHtml = implode("\n", $socialTags);
        self::assertStringContainsString('<meta property="og:image:alt" content="测试文章标题" />', $socialHtml);
        self::assertStringContainsString('<meta name="twitter:image:alt" content="测试文章标题" />', $socialHtml);
    }

    public function testRobotsMaxSnippetNosnippetAndHeadCanonicalSuppression(): void
    {
        $cfg = ConfigManager::defaults();
        self::assertSame('index, follow, max-snippet:-1, max-image-preview:large, max-video-preview:-1', EligibilityPolicy::resolveRobotsDirective(
            'post',
            1,
            $cfg,
            []
        ));
        self::assertSame('index, follow, nosnippet', EligibilityPolicy::resolveRobotsDirective('post', 1, $cfg, [
            'robots_nosnippet' => 1
        ]));

        $this->insertUser();
        $options = $this->reloadOptions();
        $cid = $this->insertContent([
            'title' => '冲突 Canonical 测试',
            'slug' => 'conflict-canon',
            'status' => 'publish',
            'text' => '<!--markdown-->' . str_repeat('正文内容用于测试冲突规范地址。', 20)
        ]);
        MetaRepository::upsert($this->db, 'post', $cid, [
            'robots_noindex' => 1,
            'canonical_url' => 'https://example.com/other-target/'
        ]);

        $archive = $this->createArchiveStub(
            'post',
            $cid,
            'conflict-canon',
            1,
            'https://example.com/archives/' . $cid . '/'
        );
        $payload = HeadManager::buildHeadPayload($archive, $options, $this->db);
        self::assertStringNotContainsString('<link rel="canonical"', $payload['block']);
        self::assertStringContainsString(
            '<meta property="og:url" content="https://example.com/archives/' . $cid . '/" />',
            $payload['block']
        );
        $lastCrumb = end($payload['breadcrumbs']);
        self::assertIsArray($lastCrumb);
        self::assertSame('https://example.com/archives/' . $cid . '/', $lastCrumb['url']);

        // Paginated noindex tag archive must keep its paginated self-canonical (never suppressed by page-1 compare).
        $mid = $this->insertTaxonomyTerm('测试标签', 'test-tag', 'tag');
        $tagArchive = $this->createArchiveStub('tag', 0, 'test-tag', 2, 'https://example.com/tag/test-tag/2/');
        $tagPayload = HeadManager::buildHeadPayload($tagArchive, $options, $this->db);
        self::assertGreaterThan(0, $mid);
        self::assertStringContainsString('rel="canonical"', $tagPayload['block']);
        self::assertStringContainsString('/tag/test-tag/2/', $tagPayload['block']);
    }

    public function testAnalyzerCjkSlugAndLongformDensityAndP0P2HealthAudit(): void
    {
        $longText =
            'SEOKit 是一款专业插件。'
            . str_repeat('这里是与焦点词无关的详尽技术配置讲解与步骤说明。', 40)
            . '最后再提一次 SEOKit。';
        $res = ContentAnalyzer::analyze([
            'title' => 'SEOKit 完整配置教程',
            'slug' => 'typecho-seo-plugin-guide',
            'text' => $longText,
            'focus_kw' => '中文优化词',
            'seo_desc' => '详尽介绍中文站点如何配置 SEO 插件。'
        ]);
        $checks = [];
        foreach ($res['seoChecks'] as $ck) {
            $checks[$ck['id']] = $ck['status'];
        }
        self::assertSame('good', $checks['kw_slug'] ?? null);

        $resDensity = ContentAnalyzer::analyze([
            'title' => 'SEOKit 完整配置教程',
            'slug' => 'seokit-guide',
            'text' => $longText,
            'focus_kw' => 'SEOKit',
            'seo_desc' => '详尽介绍 SEOKit 插件。'
        ]);
        $densityStatus = '';
        foreach ($resDensity['seoChecks'] as $ck) {
            if ($ck['id'] === 'kw_density') {
                $densityStatus = $ck['status'];
            }
        }
        self::assertSame('good', $densityStatus);

        $this->insertUser();
        $options = $this->reloadOptions();
        $now = time();

        $cidConflict = $this->insertContent([
            'title' => '冲突文章',
            'slug' => 'c-conflict',
            'status' => 'publish',
            'created' => $now - 3600,
            'modified' => $now - 3600,
            'text' => '<!--markdown-->' . str_repeat('内容充实的一篇文章。', 20)
        ]);
        MetaRepository::upsert($this->db, 'post', $cidConflict, [
            'robots_noindex' => 1,
            'canonical_url' => 'https://example.com/somewhere-else/'
        ]);

        $cidSw = $this->insertContent([
            'title' => '开源工具',
            'slug' => 'c-sw',
            'status' => 'publish',
            'created' => $now - 3600,
            'modified' => $now - 3600,
            'text' => '<!--markdown-->' . str_repeat('工具说明文档。', 20)
        ]);
        MetaRepository::upsert($this->db, 'post', $cidSw, [
            'schema_type' => 'SoftwareApplication',
            'robots_nosnippet' => 1
        ]);

        $cidImgRisk = $this->insertContent([
            'title' => '图片风险文章',
            'slug' => 'c-img',
            'status' => 'publish',
            'created' => $now - 3600,
            'modified' => $now - 3600,
            'text' =>
                '<p><img src="/a.jpg" data-width="800" data-height="600" alt="示例" /></p>'
                    . str_repeat('充足正文描述。', 25)
        ]);

        $cidImgSafe = $this->insertContent([
            'title' => '图片正常文章',
            'slug' => 'c-img-ok',
            'status' => 'publish',
            'created' => $now - 3600,
            'modified' => $now - 3600,
            'text' =>
                '<p><img src="/b.jpg" width="800" height="600" data-loading="lazy" alt="示例" /></p>'
                    . str_repeat('充足正文描述。', 25)
        ]);

        $this->insertTaxonomyTerm('空分类', 'empty-cat', 'category');

        $ov = HealthAuditService::computeOverview($this->db, $options, $now, true, false);
        self::assertArrayHasKey('tierCounts', $ov);
        self::assertContains($cidConflict, $ov['issueCids']['canonical_noindex_conflict']);
        self::assertContains($cidSw, $ov['issueCids']['schema_missing_required']);
        self::assertContains($cidSw, $ov['issueCids']['nosnippet_on_public']);
        self::assertContains($cidImgRisk, $ov['issueCids']['img_cls_or_lcp_risk']);
        self::assertNotContains($cidImgSafe, $ov['issueCids']['img_cls_or_lcp_risk']);
        self::assertNotEmpty($ov['issueCids']['thin_indexable_terms']);

        // thin_indexable_terms stores term mids, so queryBulkContents must safely return empty rows.
        $bulkThin = HealthAuditService::queryBulkContents($this->db, $options, 'thin_indexable_terms', '', 1, 20, $now);
        self::assertSame(0, $bulkThin['total']);
        self::assertSame([], $bulkThin['rows']);

        $termsThin = WorkbenchContextBuilder::buildTermsTab($this->db, '', 1, 20, 'thin', $options);
        self::assertGreaterThanOrEqual(1, $termsThin['total']);
    }

    public function testHtmlToMarkdownAndCachingAndNegotiation(): void
    {
        $html =
            '<script>alert(1)</script>'
            . '<h1>主标题</h1>'
            . '<p>包含 <strong>加粗</strong>、<a href="javascript:alert(1)">危险链</a> 与 <a href="https://example.com">安全链</a>。</p>'
            . '<pre><code class="language-php">function demo() {'
            . "\n"
            . '    return 42;'
            . "\n"
            . '}</code></pre>'
            . '<ul><li>项目一</li><li>项目二</li></ul>'
            . '<blockquote>引用行一<br>引用行二</blockquote>'
            . '<img src="/pic.webp" alt="图注" />'
            . '<table><tr><th>列A</th><th>列B</th></tr><tr><td>值1</td><td>值2|转义</td></tr></table>';
        $md = HtmlToMarkdownConverter::convert($html);
        self::assertStringNotContainsString('alert(1)', $md);
        self::assertStringNotContainsString('javascript:', $md);
        self::assertStringContainsString('# 主标题', $md);
        self::assertStringContainsString('**加粗**', $md);
        self::assertStringContainsString('[安全链](https://example.com)', $md);
        self::assertStringContainsString("```php\nfunction demo() {\n    return 42;\n}\n```", $md);
        self::assertStringContainsString("- 项目一\n- 项目二", $md);
        self::assertStringContainsString("> 引用行一\n> 引用行二", $md);
        self::assertStringContainsString('![图注](/pic.webp)', $md);
        self::assertStringContainsString('| 列A | 列B |', $md);
        self::assertStringContainsString('| --- | --- |', $md);
        self::assertStringContainsString('| 值1 | 值2\\|转义 |', $md);

        // Cached single Markdown vs ineligible post.
        PublicCache::clearAll();
        $this->insertUser();
        $options = $this->reloadOptions();
        $cfg = ConfigManager::defaults();
        $cfg['enableMarkdownDelivery'] = 1;
        $cfg['enableMarkdownNegotiation'] = 1;
        ConfigManager::persistAndSyncRoutes($cfg, true, false);
        $options = $this->reloadOptions();

        $pubCid = $this->insertContent([
            'title' => '公开 HTML 文章',
            'slug' => 'pub-html',
            'status' => 'publish',
            'text' => '<h2>小节</h2><p>段落正文。</p>'
        ]);
        $privCid = $this->insertContent([
            'title' => '私密文章',
            'slug' => 'priv-html',
            'status' => 'private',
            'text' => '<p>机密内容</p>'
        ]);

        $rendered = LlmsTxtGenerator::getCachedSingleMarkdown($this->db, $options, $cfg, $pubCid);
        self::assertNotNull($rendered);
        self::assertStringContainsString('## 小节', $rendered);
        self::assertNull(LlmsTxtGenerator::getCachedSingleMarkdown($this->db, $options, $cfg, $privCid));

        // Accept negotiation parser strict RFC 9110 checks (including wildcard HTML specificity).
        self::assertTrue(HeadManager::wantsNegotiatedMarkdown('text/markdown'));
        self::assertTrue(HeadManager::wantsNegotiatedMarkdown('text/html;q=0.8, text/markdown;q=0.9'));
        self::assertFalse(HeadManager::wantsNegotiatedMarkdown('text/html,application/xhtml+xml,*/*;q=0.8'));
        self::assertFalse(HeadManager::wantsNegotiatedMarkdown('text/markdown;q=0, text/html;q=1'));
        self::assertFalse(HeadManager::wantsNegotiatedMarkdown('text/markdown;q=0.3, */*;q=0.9'));
        self::assertFalse(HeadManager::wantsNegotiatedMarkdown('text/*'));

        // Converter edge cases: code comment preserved, escaped entity kept literal, data-src ignored,
        // table preserves inline links, nested list indented, relative URL resolved.
        $edgeHtml =
            '<h2>使用 &lt;div&gt; 标签</h2>'
            . '<pre><code class="language-html">&lt;!-- keep --&gt;'
            . "\n"
            . '&lt;script&gt;x&lt;/script&gt;</code></pre>'
            . '<p><img data-src="/lazy-fake.png" src="/real.png" alt="图" /> '
            . '<a href="guide.html?v=2#sec">指南</a> '
            . '<a href="mailto:hi@example.com">邮件</a> '
            . '<a href="tel:+8613800138000">电话</a> '
            . '<a href="ftp://files.example.com/a.zip">FTP</a> '
            . '<a href="#part-2">跳转</a></p>'
            . '<table><tr><th>项</th><th>代码</th></tr><tr><td><a href="https://example.com/ref">参考</a></td><td><code>&lt;div&gt;</code></td></tr></table>'
            . '<ol><li>第一项<ul><li>子项</li></ul></li><li>第二项</li></ol>';
        $edgeMd = HtmlToMarkdownConverter::convert($edgeHtml, 'https://example.com/docs/intro.html');
        self::assertStringContainsString('## 使用 <div> 标签', $edgeMd);
        self::assertStringContainsString('<!-- keep -->', $edgeMd);
        self::assertStringContainsString('![图](/real.png)', $edgeMd);
        self::assertStringNotContainsString('/lazy-fake.png', $edgeMd);
        self::assertStringContainsString('[指南](https://example.com/docs/guide.html?v=2#sec)', $edgeMd);
        self::assertStringContainsString('[邮件](mailto:hi@example.com)', $edgeMd);
        self::assertStringContainsString('[电话](tel:+8613800138000)', $edgeMd);
        self::assertStringNotContainsString('docs/mailto:', $edgeMd);
        self::assertStringNotContainsString('ftp://', $edgeMd);
        self::assertStringContainsString('[跳转](https://example.com/docs/intro.html#part-2)', $edgeMd);
        self::assertStringContainsString('[参考](https://example.com/ref)', $edgeMd);
        self::assertStringContainsString('| `<div>` |', $edgeMd);
        self::assertStringContainsString("1. 第一项\n  - 子项\n2. 第二项", $edgeMd);

        $archive = $this->createArchiveStub(
            'post',
            $pubCid,
            'pub-html',
            1,
            'https://example.com/archives/' . $pubCid . '/'
        );
        $negResp = HeadManager::buildNegotiatedMarkdownResponse($archive, $options, $this->db);
        self::assertIsArray($negResp);
        $headerLine = implode("\n", $negResp['headers']);
        self::assertStringContainsString('Cache-Control: public, max-age=0, must-revalidate', $headerLine);
        self::assertStringContainsString('Vary: Accept', $headerLine);
        self::assertStringContainsString('X-Robots-Tag: noindex, follow', $headerLine);
        self::assertStringContainsString(
            'Link: <https://example.com/archives/' . $pubCid . '/>; rel="canonical"',
            $headerLine
        );
    }

    public function testThemeTechnicalAuditAndSeoBeerOfflineParser(): void
    {
        $tmpTheme = sys_get_temp_dir() . '/seokit_theme_test_' . bin2hex(random_bytes(4));
        @mkdir($tmpTheme, 0700, true);
        file_put_contents($tmpTheme . '/header.php', '<html><head><meta name="robots" content="index"></head><body>');
        file_put_contents(
            $tmpTheme . '/footer.php',
            '<script>history.pushState({}, "", "#x"); window.addEventListener("popstate", function(){});</script>'
        );

        try {
            $options = $this->reloadOptions();
            $mockOpts = $this
                ->getMockBuilder(get_class($options))
                ->disableOriginalConstructor()
                ->onlyMethods(['themeFile'])
                ->getMock();
            $mockOpts->theme = 'mock-theme';
            $mockOpts
                ->method('themeFile')
                ->willReturnCallback(static function (string $theme, string $file) use ($tmpTheme): string {
                    return $tmpTheme . '/' . $file;
                });

            $tech = SynergyDetector::inspectThemeTechnicalSeo($mockOpts);
            self::assertFalse($tech['hasViewport']);
            self::assertSame(['header.php'], $tech['staticRobotsFiles']);
            self::assertSame(['footer.php'], $tech['backButtonHijackFiles']);
        } finally {
            @unlink($tmpTheme . '/header.php');
            @unlink($tmpTheme . '/footer.php');
            @rmdir($tmpTheme);
        }

        // Offline fixture parsing for SeoBeerClient.
        $parsed = SeoBeerClient::parseIntelPayloads(
            [
                'updates' => [
                    [
                        'vendor' => 'Google',
                        'updateType' => 'core',
                        'status' => 'announced',
                        'titleZh' => 'Google 2027 年 1 月核心更新',
                        'summaryZh' => '关注时效性与复杂问题。',
                        'officialUrl' => 'https://status.search.google.com/incidents/abc'
                    ],
                    [
                        'vendor' => 'Bad',
                        'status' => 'rolling_out',
                        'titleZh' => '恶意链接测试',
                        'officialUrl' => 'javascript:alert(1)'
                    ]
                ]
            ],
            [
                'crawlers' => [
                    [
                        'token' => 'Googlebot',
                        'vendor' => 'Google',
                        'purpose' => 'search_index',
                        'respectsRobotsTxt' => true
                    ],
                    [
                        'token' => 'OAI-SearchBot',
                        'vendor' => 'OpenAI',
                        'purpose' => 'search_index',
                        'respectsRobotsTxt' => true
                    ],
                    [
                        'token' => 'FutureBot-2027',
                        'vendor' => 'Future',
                        'purpose' => 'search_index',
                        'respectsRobotsTxt' => 'false'
                    ]
                ]
            ],
            [
                'changes' => [
                    [
                        'vendor' => 'OpenAI',
                        'titleZh' => '新增爬虫说明',
                        'summaryZh' => '文档更新。',
                        'targetUrl' => 'https://platform.openai.com/docs/bots'
                    ]
                ]
            ],
            1700000000
        );

        self::assertSame(1700000000, $parsed['fetchedAt']);
        self::assertCount(2, $parsed['activeAlerts']);
        self::assertSame('', $parsed['activeAlerts'][1]['officialUrl']);
        self::assertFalse($parsed['crawlerAudit']['localSynced']);
        self::assertCount(1, $parsed['crawlerAudit']['newRemoteTokens']);
        self::assertSame('FutureBot-2027', $parsed['crawlerAudit']['newRemoteTokens'][0]['token']);
        self::assertFalse($parsed['crawlerAudit']['newRemoteTokens'][0]['respectsRobotsTxt']);
        self::assertCount(1, $parsed['newRules']);

        // V1.2.1 hardening checks: trailing-dot FQDN rejected, Base64 Bearer redacted,
        // search page Schema @id distinct from homepage, template %%date%%/%%currentyear%% populated.
        $dotRes = SafeHttpClient::validateTargetUrl('https://api.openai.com./v1/chat', true);
        self::assertFalse($dotRes['ok']);
        $redacted = DiagnosticLogger::redact('Authorization: Bearer abc+def/ghi==1234');
        self::assertSame('Authorization: Bearer [REDACTED]', $redacted);

        $searchArchive = $this->createArchiveStub('search', 0, 'php', 1, 'https://example.com/search/php/');
        $searchPayload = HeadManager::buildHeadPayload($searchArchive, $this->reloadOptions(), $this->db);
        self::assertStringContainsString('https://example.com/search/php/#webpage', $searchPayload['block']);
        self::assertStringNotContainsString('"@id":"https://example.com/#webpage"', $searchPayload['block']);

        $this->insertUser();
        $dateCid = $this->insertContent([
            'title' => '日期模板测试',
            'slug' => 'date-tpl',
            'status' => 'publish',
            'created' => 1767225600,
            'modified' => 1767312000,
            'text' => '<!--markdown-->![封面](https://example.com/cover.png)'
        ]);
        MetaRepository::upsert($this->db, 'post', $dateCid, [
            'seo_title' => '%%title%% %%date%% %%currentyear%%'
        ]);
        $cfgNoSocial = ConfigManager::defaults();
        $cfgNoSocial['enableSocialCards'] = 0;
        $cfgNoSocial['enableSchema'] = 1;
        ConfigManager::persistAndSyncRoutes($cfgNoSocial, true, false);
        $dateArchive = $this->createArchiveStub(
            'post',
            $dateCid,
            'date-tpl',
            1,
            'https://example.com/archives/' . $dateCid . '/'
        );
        $dateArchive->created = 1767225600;
        $dateArchive->modified = 1767312000;
        $datePayload = HeadManager::buildHeadPayload($dateArchive, $this->reloadOptions(), $this->db);
        self::assertStringContainsString('2026-01-01', $datePayload['title']);
        self::assertStringContainsString('https://example.com/cover.png', $datePayload['block']);
    }

    private function createArchiveStub(string $type, int $cid, string $slug, int $page, string $url): Archive
    {
        $archive = $this
            ->getMockBuilder(Archive::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getArchiveType', 'getArchiveSlug', 'getCurrentPage', 'getArchiveUrl', 'is'])
            ->getMock();
        $archive->method('getArchiveType')->willReturn($type);
        $archive->method('getArchiveSlug')->willReturn($slug);
        $archive->method('getCurrentPage')->willReturn($page);
        $archive->method('getArchiveUrl')->willReturn($url);
        $archive
            ->method('is')
            ->willReturnCallback(static function (string $t) use ($type): bool {
                return $t === $type;
            });
        $archive->cid = $cid;
        $archive->slug = $slug;
        $archive->title = '测试标题';
        $archive->permalink = $url;
        $archive->hidden = false;
        $archive->password = '';
        $archive->categories = [];
        $archive->created = time() - 3600;
        $archive->modified = time() - 1800;

        return $archive;
    }

    private function insertTaxonomyTerm(string $name, string $slug, string $type): int
    {
        $prefix = $this->db->getPrefix();
        $this->db->query(
            $this->db
                ->insert('table.metas')
                ->rows([
                    'name' => $name,
                    'slug' => $slug,
                    'type' => $type,
                    'description' => '',
                    'count' => 0,
                    'order' => 0,
                    'parent' => 0
                ]),
            \Typecho\Db::WRITE
        );
        $row = $this->db->fetchRow(
            $this->db
                ->select('mid')
                ->from($prefix . 'metas')
                ->where('slug = ? AND type = ?', $slug, $type)
                ->limit(1)
        );

        return is_array($row) ? (int) $row['mid'] : 0;
    }
}
