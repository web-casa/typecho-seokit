<?php

declare(strict_types=1);

namespace TypechoPlugin\SEOKit\Tests\Unit;

use PHPUnit\Framework\TestCase;
use TypechoPlugin\SEOKit\Service\ContentAnalyzer;
use TypechoPlugin\SEOKit\Service\TemplateVars;

final class ContentAnalyzerAndVarsTest extends TestCase
{
    public function testTemplateVarsRendersAndCollapsesOrphanSeparators(): void
    {
        $out = TemplateVars::render('%%title%% %%sep%% %%category%% %%sep%% %%sitename%%', [
            'title' => 'Typecho SEO 指南',
            'category' => '',
            'sep' => '|',
            'sitename' => '示例博客'
        ]);
        self::assertSame('Typecho SEO 指南 | 示例博客', $out);

        $paged = TemplateVars::render('%%title%% %%sep%% %%page%% %%sep%% %%sitename%%', [
            'title' => '技术分类',
            'page' => 2,
            'sep' => '-',
            'sitename' => '示例博客'
        ]);
        self::assertSame('技术分类 - 第 2 页 - 示例博客', $paged);
    }

    public function testBilingualAnalyzerScoresRichArticleHigherThanThinContent(): void
    {
        $thin = ContentAnalyzer::analyze([
            'title' => '测试',
            'text' => '很短的内容。',
            'focus_kw' => 'Typecho SEO',
            'site_url' => 'https://example.com'
        ]);
        self::assertLessThan(60, $thin['seoScore']);

        $paragraph =
            'Typecho SEO 实战指南是一套系统化优化方法，帮助独立博客提升自然搜索流量与 AI 搜索引用率。'
            . '因此，我们在文章开篇直接给出核心定义与实施步骤。此外，通过合理的内部链接与结构化数据图谱，搜索引擎可以更准确地理解站点实体关系。';
        $richBody =
            "## 什么是 Typecho SEO 优化？\n\n"
            . $paragraph
            . "\n\n"
            . "![Typecho SEO 架构示意图](https://example.com/demo.png)\n\n"
            . "## 核心实施步骤\n\n"
            . "- 第一，完善标题模板与摘要描述，例如前置 Typecho SEO 核心主题词。\n"
            . "- 第二，补充[相关教程](/archives/2/)并引用[Google 官方文档](https://developers.google.com/search/docs)。\n"
            . "- 第三，建立清晰的 H2 与 H3 层级结构，从而兼顾人类可读性与回答引擎引用。\n\n"
            . str_repeat($paragraph . "\n\n", 4);

        $rich = ContentAnalyzer::analyze([
            'title' => 'Typecho SEO 实战优化完全指南',
            'seo_title' => 'Typecho SEO 实战优化完全指南 - 提升收录与 AI 引用',
            'seo_desc' => '全面介绍 Typecho SEO 的标题模板、Schema 图谱、Open Graph 卡片与 GEO 引用优化方法，助你快速提升收录质量。',
            'slug' => 'typecho-seo-guide',
            'text' => $richBody,
            'focus_kw' => 'Typecho SEO',
            'site_url' => 'https://example.com'
        ]);

        self::assertGreaterThanOrEqual(80, $rich['seoScore']);
        self::assertGreaterThanOrEqual(80, $rich['readabilityScore']);
    }
}
