<?php

declare(strict_types=1);

namespace TypechoPlugin\SEOKit\Tests\Unit;

use PHPUnit\Framework\TestCase;
use TypechoPlugin\SEOKit\Service\HeadRewriter;

final class HeadRewriterTest extends TestCase
{
    public function testRewritesTitleAndDeduplicatesTagsOutsideSeokitBlock(): void
    {
        $seokitBlock =
            "<!-- SEOKit -->\n"
            . '<meta name="robots" content="index, follow" />'
            . "\n"
            . '<meta name="description" content="SEOKit Desc" />'
            . "\n"
            . '<link rel="canonical" href="https://example.com/post.html" />'
            . "\n"
            . '<meta property="og:title" content="SEOKit OG" />'
            . "\n"
            . '<!-- /SEOKit -->';

        $html =
            "<!doctype html><html><head>\n"
            . "<meta charset=\"utf-8\">\n"
            . "<title>Old Theme Title</title>\n"
            . '<meta name="description" content="Theme Dup Desc" />'
            . "\n"
            . '<link rel="canonical" href="https://old.example/dup" />'
            . "\n"
            . '<meta property="og:title" content="Old OG" />'
            . "\n"
            . '<script>var x = "<title>Keep Script</title>";</script>'
            . "\n"
            . $seokitBlock
            . "\n"
            . '</head><body><title>Body Untouched</title><p>Hello</p></body></html>';

        $out = HeadRewriter::rewrite($html, 'New SEO Title', '', ['Content-Type: text/html; charset=UTF-8'], true);

        self::assertSame(1, substr_count($out, 'New SEO Title'));
        self::assertStringNotContainsString('Old Theme Title', $out);
        self::assertStringNotContainsString('Theme Dup Desc', $out);
        self::assertStringNotContainsString('https://old.example/dup', $out);
        self::assertStringNotContainsString('Old OG', $out);
        self::assertStringContainsString('SEOKit Desc', $out);
        self::assertStringContainsString('https://example.com/post.html', $out);
        self::assertStringContainsString('<script>var x = "<title>Keep Script</title>";</script>', $out);
        self::assertStringContainsString('<body><title>Body Untouched</title><p>Hello</p></body>', $out);
    }

    public function testFailOpenOnNonHtmlMalformedAndOversizedBuffers(): void
    {
        $json = '{"ok":true,"html":"<head><title>no</title></head>"}';
        self::assertSame($json, HeadRewriter::rewrite($json, 'X', '', ['Content-Type: application/json'], true));

        $encoded = '<html><head><title>Old</title></head><body>Hi</body></html>';
        self::assertSame($encoded, HeadRewriter::rewrite($encoded, 'New', '', ['Content-Encoding: gzip'], true));

        $dupHead = '<html><head><head><title>Old</title></head><body>Hi</body></html>';
        self::assertSame($dupHead, HeadRewriter::rewrite($dupHead, 'New', '', [], true));

        $noClose = '<html><head><title>Old</title><body>Hi</body></html>';
        self::assertSame($noClose, HeadRewriter::rewrite($noClose, 'New', '', [], true));

        $big =
            '<html><head><title>Old</title></head><body>'
            . str_repeat('a', HeadRewriter::MAX_BUFFER_BYTES + 10)
            . '</body></html>';
        self::assertSame($big, HeadRewriter::rewrite($big, 'New', '', [], true));
    }

    public function testPreservesThemeTagsForDisabledSeokitFamilies(): void
    {
        // Only robots & canonical emitted by SEOKit (Social Cards & Keywords disabled).
        $seokitBlock =
            "<!-- SEOKit -->\n"
            . '<meta name="robots" content="index, follow" />'
            . "\n"
            . '<link rel="canonical" href="https://example.com/post.html" />'
            . "\n"
            . '<!-- /SEOKit -->';

        $html =
            "<!doctype html><html><head>\n"
            . "<title>Old</title>\n"
            . '<link rel="canonical" href="https://dup.example/old" />'
            . "\n"
            . '<meta name="robots" content="noindex" />'
            . "\n"
            . '<meta name="keywords" content="theme,kw" />'
            . "\n"
            . '<meta property="og:title" content="Theme OG" />'
            . "\n"
            . '<meta name="twitter:card" content="summary" />'
            . "\n"
            . $seokitBlock
            . "\n"
            . '</head><body></body></html>';

        $out = HeadRewriter::rewrite($html, 'New Title', '', ['Content-Type: text/html; charset=UTF-8'], true);

        self::assertStringNotContainsString('https://dup.example/old', $out);
        self::assertStringNotContainsString('content="noindex"', $out);
        self::assertStringContainsString('<meta name="keywords" content="theme,kw" />', $out);
        self::assertStringContainsString('<meta property="og:title" content="Theme OG" />', $out);
        self::assertStringContainsString('<meta name="twitter:card" content="summary" />', $out);
    }
}
