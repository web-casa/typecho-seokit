<?php

declare(strict_types=1);

namespace TypechoPlugin\SEOKit\Tests\Seo;

use TypechoPlugin\SEOKit\Service\ConfigManager;
use TypechoPlugin\SEOKit\Service\EligibilityPolicy;
use TypechoPlugin\SEOKit\Service\FallbackSitemapGenerator;
use TypechoPlugin\SEOKit\Service\LlmsTxtGenerator;
use TypechoPlugin\SEOKit\Service\MetaRepository;
use TypechoPlugin\SEOKit\Service\RouteRegistrar;
use TypechoPlugin\SEOKit\Service\SchemaGraphBuilder;
use TypechoPlugin\SEOKit\Service\SocialCardBuilder;
use TypechoPlugin\SEOKit\Service\SynergyDetector;
use TypechoPlugin\SEOKit\Service\TrustedUrlResolver;
use TypechoPlugin\SEOKit\Tests\TestCase\TypechoSqliteTestCase;

final class FrontendSeoAndSynergyTest extends TypechoSqliteTestCase
{
    public function testConnectedSchemaGraphUsesSiteTimezoneAndActiveTypes(): void
    {
        $graph = SchemaGraphBuilder::buildGraph([
            'site_url' => 'https://example.com',
            'page_url' => 'https://example.com/archives/1/',
            'site_name' => 'SEOKit 测试站',
            'site_desc' => '技术博客',
            'entity_type' => 'organization',
            'entity_name' => 'web.casa',
            'entity_logo' => 'https://example.com/logo.png',
            'same_as' => ['https://github.com/web-casa'],
            'archive_type' => 'post',
            'schema_type' => 'TechArticle',
            'title' => 'Typecho SEO 指南',
            'headline' => 'Typecho SEO 指南',
            'description' => '详细指南',
            'image' => 'https://example.com/cover.png',
            'published_iso' => '2026-06-01T08:00:00+08:00',
            'modified_iso' => '2026-06-02T08:00:00+08:00',
            'author_name' => 'Admin',
            'category_name' => 'SEO',
            'word_count' => 1200,
            'breadcrumbs' => [
                ['name' => '首页', 'url' => 'https://example.com/'],
                ['name' => 'SEO', 'url' => 'https://example.com/category/seo/'],
                ['name' => 'Typecho SEO 指南', 'url' => 'https://example.com/archives/1/']
            ]
        ]);

        self::assertSame('https://schema.org', $graph['@context']);
        $types = array_column($graph['@graph'], '@type');
        self::assertContains('Organization', $types);
        self::assertContains('WebSite', $types);
        self::assertContains('BreadcrumbList', $types);
        self::assertContains('WebPage', $types);
        self::assertContains('TechArticle', $types);
        self::assertContains('Person', $types);

        $script = SchemaGraphBuilder::renderScriptTag($graph);
        self::assertStringContainsString('application/ld+json', $script);
        self::assertStringContainsString('+08:00', $script);
    }

    public function testRobotsGuardrailsAndSocialCoverFallback(): void
    {
        $cfg = ConfigManager::defaults();
        self::assertSame('noindex, follow', EligibilityPolicy::resolveRobotsDirective('search', 1, $cfg, []));
        self::assertSame('noindex, follow', EligibilityPolicy::resolveRobotsDirective('tag', 1, $cfg, []));
        self::assertSame('index, follow, max-snippet:-1, max-image-preview:large, max-video-preview:-1', EligibilityPolicy::resolveRobotsDirective(
            'post',
            1,
            $cfg,
            []
        ));
        self::assertSame('noindex, nofollow', EligibilityPolicy::resolveRobotsDirective('post', 1, $cfg, [], [], true));

        $options = $this->reloadOptions();
        $resolver = new TrustedUrlResolver($this->db, $options);
        $cover = SocialCardBuilder::resolveCoverImage(
            [],
            ['thumb' => '/img/thumb.webp'],
            ['https://example.com/att.png'],
            '![alt](/img/body.png)',
            ['defaultOgImage' => 'https://example.com/default.png'],
            $resolver
        );
        self::assertSame('https://example.com/img/thumb.webp', $cover);
    }

    public function testLlmsTxtAndFallbackRobotsAndSitemapExpertCoexistence(): void
    {
        $this->insertUser();
        $options = $this->reloadOptions();
        $cid = $this->insertContent([
            'title' => '基石指南',
            'slug' => 'cornerstone',
            'text' => '<!--markdown-->这是基石内容。'
        ]);
        MetaRepository::upsert($this->db, 'post', $cid, ['is_cornerstone' => 1, 'seo_desc' => '核心 SEO 指南摘要']);

        $cfg = ConfigManager::defaults();
        $cfg['llmsKeyFacts'] = 'Founded in 2026';
        $llms = LlmsTxtGenerator::generateLlmsTxt($this->db, $options, $cfg);
        self::assertStringContainsString('# SEOKit 测试博客', $llms);
        self::assertStringContainsString('## Key Guides', $llms);
        self::assertStringContainsString('基石指南', $llms);
        self::assertStringContainsString('Founded in 2026', $llms);

        $cfg['robotsAiTrainPolicy'] = 'disallow';
        $robots = FallbackSitemapGenerator::generateRobotsTxt($this->db, $options, $cfg);
        self::assertStringContainsString(
            "User-agent: OAI-SearchBot\nDisallow: /admin/\nDisallow: /action/\nAllow: /",
            $robots
        );
        self::assertStringContainsString('User-agent: Amazonbot', $robots);
        self::assertStringContainsString('User-agent: Amzn-SearchBot', $robots);
        self::assertStringContainsString("User-agent: GPTBot\nDisallow: /", $robots);
        self::assertStringContainsString("User-agent: GoogleOther\nDisallow: /", $robots);
        self::assertStringContainsString("User-agent: Meta-ExternalAgent\nDisallow: /", $robots);
        self::assertStringNotContainsString("User-agent: Amazonbot\nDisallow: /\n", $robots);
        self::assertStringNotContainsString('Disallow: /search/', $robots);

        // Simulate SitemapExpert already owning /sitemap.xml and /robots.txt.
        $existingRoutes = [
            'index' => ['url' => '/', 'widget' => '\Widget\Archive', 'action' => 'render'],
            'sitemap_xml_index' => [
                'url' => '/sitemap.xml',
                'widget' => '\TypechoPlugin\SitemapExpert\PublicAction',
                'action' => 'index'
            ],
            'sitemap_txt_robots' => [
                'url' => '/robots.txt',
                'widget' => '\TypechoPlugin\SitemapExpert\PublicAction',
                'action' => 'robots'
            ]
        ];
        $encode = version_compare(\Typecho\Common::VERSION, '1.3.0', '>=') ? 'json_encode' : 'serialize';
        $this->seedDefaultOptions([
            'routingTable' => (string) $encode($existingRoutes),
            'plugins' => (string) $encode(['activated' => ['SitemapExpert' => ['handles' => []]], 'handles' => []])
        ]);

        // With default SEOKit config, ZERO route conflicts!
        self::assertSame([], RouteRegistrar::detectConflicts(ConfigManager::defaults(), $existingRoutes));

        // If user explicitly tries to enable fallback sitemap while SitemapExpert owns it, detect conflict cleanly.
        $conflictCfg = ConfigManager::defaults();
        $conflictCfg['enableFallbackSitemap'] = 1;
        $conflicts = RouteRegistrar::detectConflicts($conflictCfg, $existingRoutes);
        self::assertArrayHasKey(RouteRegistrar::ROUTE_SITEMAP, $conflicts);

        // Unregistering SEOKit MUST never remove SitemapExpert's route.
        RouteRegistrar::unregisterAll();
        $after = $this->reloadOptions()->routingTable;
        self::assertArrayHasKey('sitemap_xml_index', $after);
        self::assertTrue(SynergyDetector::isSitemapExpertActive($this->reloadOptions()));
    }

    public function testCategoryTrailExpandsAncestorHierarchySafely(): void
    {
        $this->db->query(
            $this->db
                ->insert('table.metas')
                ->rows([
                    'name' => '技术架构',
                    'slug' => 'tech',
                    'type' => 'category',
                    'description' => '',
                    'count' => 0,
                    'order' => 1,
                    'parent' => 0
                ]),
            \Typecho\Db::WRITE
        );
        $parentRow = $this->db->fetchRow(
            $this->db->select('mid')->from('table.metas')->where('slug = ?', 'tech')->limit(1)
        );
        $parentMid = is_array($parentRow) ? (int) $parentRow['mid'] : 0;

        $this->db->query(
            $this->db
                ->insert('table.metas')
                ->rows([
                    'name' => '云原生部署',
                    'slug' => 'cloud-native',
                    'type' => 'category',
                    'description' => '',
                    'count' => 0,
                    'order' => 1,
                    'parent' => $parentMid
                ]),
            \Typecho\Db::WRITE
        );
        $childRow = $this->db->fetchRow(
            $this->db->select('mid')->from('table.metas')->where('slug = ?', 'cloud-native')->limit(1)
        );
        $childMid = is_array($childRow) ? (int) $childRow['mid'] : 0;

        $resolver = new TrustedUrlResolver($this->db, $this->reloadOptions());
        $trail = $resolver->categoryTrail($childMid);
        self::assertSame(['技术架构', '云原生部署'], array_column($trail, 'name'));
        self::assertStringContainsString('/category/tech/', $trail[0]['url']);
        self::assertStringContainsString('/category/cloud-native/', $trail[1]['url']);
    }

    public function testBreadcrumbsGeneratedDuringSingleHandleEarlyState(): void
    {
        $this->insertUser();
        $cid = $this->insertContent([
            'title' => '早期 single 态面包屑测试',
            'slug' => 'early-single-bc',
            'text' => '<!--markdown-->测试内容。',
            'type' => 'post'
        ]);
        $options = $this->reloadOptions();
        $archive = \Widget\Archive::alloc('type=post&slug=early-single-bc');
        // Force the exact early singleHandle() state before archiveType is narrowed from 'single' to 'post'.
        $archive->setArchiveType('single');
        $ref = new \ReflectionProperty($archive, 'archiveSingle');
        if (PHP_VERSION_ID < 80100) {
            $ref->setAccessible(true);
        }
        $ref->setValue($archive, true);
        self::assertTrue($cid > 0);
        self::assertTrue($archive->is('single'));
        self::assertFalse($archive->is('post'));

        $payload = \TypechoPlugin\SEOKit\Service\HeadManager::buildHeadPayload($archive, $options, $this->db);
        self::assertGreaterThanOrEqual(2, count($payload['breadcrumbs']));
        $html = \TypechoPlugin\SEOKit\Service\BreadcrumbBuilder::renderHtml($payload['breadcrumbs']);
        self::assertStringContainsString('class="seokit-breadcrumb"', $html);
        self::assertStringContainsString('早期 single 态面包屑测试', $html);
        $style = \TypechoPlugin\SEOKit\Service\BreadcrumbBuilder::renderStyleTag();
        self::assertStringContainsString('.seokit-breadcrumb-list', $style);
        self::assertStringContainsString('display:flex', $style);
    }
}
