<?php

declare(strict_types=1);

namespace TypechoPlugin\SEOKit\Service;

use Throwable;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * Bounded, fail-open HTML <head> rewriter.
 * - Strictly inspects content BEFORE the first </head>; never mutates <body>.
 * - Skips buffers > 2 MB, non-HTML Content-Type, Content-Encoding responses,
 *   or ambiguous/missing/duplicate <head> tags.
 * - Protects <!-- SEOKit -->...<!-- /SEOKit -->, <script>, <style>, <noscript>, and HTML comments.
 */
final class HeadRewriter
{
    public const MAX_BUFFER_BYTES = 2097152;
    public const MARKER_START = '<!-- SEOKit -->';
    public const MARKER_END = '<!-- /SEOKit -->';

    /**
     * @param array<int, string> $headersList
     */
    public static function rewrite(
        string $buffer,
        string $targetTitle,
        string $fallbackHeadBlock = '',
        array $headersList = [],
        bool $headerHookFired = true
    ): string {
        if ($buffer === '' || strlen($buffer) > self::MAX_BUFFER_BYTES) {
            return $buffer;
        }

        try {
            if (self::shouldSkipByHeaders($headersList)) {
                return $buffer;
            }

            $headStart = stripos($buffer, '<head');
            if ($headStart === false) {
                return $buffer;
            }
            $headOpenEnd = strpos($buffer, '>', max(0, $headStart));
            if ($headOpenEnd === false) {
                return $buffer;
            }
            $afterOpenChar = substr($buffer, $headStart + 5, 1);
            if (
                $afterOpenChar !== '>'
                && $afterOpenChar !== ' '
                && $afterOpenChar !== "\t"
                && $afterOpenChar !== "\n"
                && $afterOpenChar !== "\r"
            ) {
                return $buffer;
            }

            $headClosePos = stripos($buffer, '</head>', $headOpenEnd + 1);
            if ($headClosePos === false) {
                return $buffer;
            }

            $prefix = substr($buffer, 0, $headOpenEnd + 1);
            $headInner = substr($buffer, $headOpenEnd + 1, $headClosePos - ($headOpenEnd + 1));
            $suffix = substr($buffer, $headClosePos);

            // Fail-open if a second <head> tag appears before </head>.
            if (preg_match('/<head(?:\s|>)/i', $headInner) === 1) {
                return $buffer;
            }

            // Protect SEOKit block, script, style, noscript, and comments with unique placeholders.
            $placeholders = [];
            $counter = 0;
            $protected = preg_replace_callback(
                '#<!-- SEOKit -->.*?<!-- /SEOKit -->|<script\b[^>]*>.*?</script>|<style\b[^>]*>.*?</style>|<noscript\b[^>]*>.*?</noscript>|<!--.*?-->#is',
                static function (array $m) use (&$placeholders, &$counter): string {
                    $token = "\x00SEOKIT_HOLD_" . $counter . "\x00";
                    $counter++;
                    $placeholders[$token] = $m[0];

                    return $token;
                },
                $headInner
            );
            if (!is_string($protected)) {
                return $buffer;
            }

            // Determine which tag families SEOKit actually emitted so disabled modules
            // never wipe out the theme's own tags (e.g., OG/Twitter when Social Cards are OFF).
            $activeSeokitBlock = self::extractSeokitBlock($placeholders, $fallbackHeadBlock);
            $hasCanonical =
                $activeSeokitBlock !== ''
                && preg_match('/\brel\s*=\s*(?:"canonical"|\'canonical\'|canonical(?=[\s\/>]))/i', $activeSeokitBlock)
                    === 1;
            $hasDescription =
                $activeSeokitBlock !== ''
                && preg_match(
                    '/\bname\s*=\s*(?:"description"|\'description\'|description(?=[\s\/>]))/i',
                    $activeSeokitBlock
                ) === 1;
            $hasKeywords =
                $activeSeokitBlock !== ''
                && preg_match('/\bname\s*=\s*(?:"keywords"|\'keywords\'|keywords(?=[\s\/>]))/i', $activeSeokitBlock)
                    === 1;
            $hasRobots =
                $activeSeokitBlock !== ''
                && preg_match('/\bname\s*=\s*(?:"robots"|\'robots\'|robots(?=[\s\/>]))/i', $activeSeokitBlock) === 1;
            $hasOg =
                $activeSeokitBlock !== ''
                && preg_match('/\b(?:property|name)\s*=\s*(?:"og:|\'og:|og:)/i', $activeSeokitBlock) === 1;
            $hasTwitter =
                $activeSeokitBlock !== ''
                && preg_match('/\bname\s*=\s*(?:"twitter:|\'twitter:|twitter:)/i', $activeSeokitBlock) === 1;

            // Strip duplicate SEO tags outside protected blocks ONLY for families SEOKit emitted.
            $stripPatterns = [];
            if ($hasCanonical) {
                $stripPatterns[] = '/<link\b[^>]*\brel\s*=\s*(?:"canonical"|\'canonical\'|canonical(?=[\s\/>]))[^>]*\/?>\s*/is';
            }
            if ($hasDescription) {
                $stripPatterns[] = '/<meta\b[^>]*\bname\s*=\s*(?:"description"|\'description\'|description(?=[\s\/>]))[^>]*\/?>\s*/is';
            }
            if ($hasKeywords) {
                $stripPatterns[] = '/<meta\b[^>]*\bname\s*=\s*(?:"keywords"|\'keywords\'|keywords(?=[\s\/>]))[^>]*\/?>\s*/is';
            }
            if ($hasRobots) {
                $stripPatterns[] = '/<meta\b[^>]*\bname\s*=\s*(?:"robots"|\'robots\'|robots(?=[\s\/>]))[^>]*\/?>\s*/is';
            }
            if ($hasOg) {
                $stripPatterns[] = '/<meta\b[^>]*\b(?:property|name)\s*=\s*(?:"og:[^"]+"|\'og:[^\']+\'|og:[^\s>\/]+)[^>]*\/?>\s*/is';
            }
            if ($hasTwitter) {
                $stripPatterns[] = '/<meta\b[^>]*\bname\s*=\s*(?:"twitter:[^"]+"|\'twitter:[^\']+\'|twitter:[^\s>\/]+)[^>]*\/?>\s*/is';
            }
            foreach ($stripPatterns as $pattern) {
                $next = preg_replace($pattern, '', $protected);
                if (is_string($next)) {
                    $protected = $next;
                }
            }

            // Replace first unprotected <title>...</title> (or prepend when absent).
            $cleanTitle = TextHelper::collapseWhitespace(TextHelper::cleanUtf8($targetTitle));
            if ($cleanTitle !== '') {
                $titleTag = '<title>' . TextHelper::escHtml($cleanTitle) . '</title>';
                $replacedCount = 0;
                $next = preg_replace_callback(
                    '/<title\b[^>]*>.*?<\/title>/is',
                    static function (array $m) use (&$replacedCount, $titleTag): string {
                        $replacedCount++;

                        return $replacedCount === 1 ? $titleTag : '';
                    },
                    $protected
                );
                if (is_string($next)) {
                    $protected = $next;
                }
                if ($replacedCount === 0) {
                    $protected = "\n" . $titleTag . "\n" . $protected;
                }
            }

            // Inject fallback SEOKit block only when theme failed to invoke $this->header().
            if (!$headerHookFired && $fallbackHeadBlock !== '' && !self::placeholdersContainMarker($placeholders)) {
                $protected .= "\n" . $fallbackHeadBlock . "\n";
            }

            $restored = strtr($protected, $placeholders);

            return $prefix . $restored . $suffix;
        } catch (Throwable $e) {
            return $buffer;
        }
    }

    /**
     * @param array<int, string> $headersList
     */
    private static function shouldSkipByHeaders(array $headersList): bool
    {
        foreach ($headersList as $header) {
            $lower = strtolower($header);
            if (strpos($lower, 'content-encoding:') === 0) {
                return true;
            }
            if (strpos($lower, 'content-type:') === 0) {
                if (strpos($lower, 'text/html') === false && strpos($lower, 'application/xhtml+xml') === false) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<string, string> $placeholders
     */
    private static function placeholdersContainMarker(array $placeholders): bool
    {
        foreach ($placeholders as $value) {
            if (strpos($value, self::MARKER_START) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, string> $placeholders
     */
    private static function extractSeokitBlock(array $placeholders, string $fallbackHeadBlock): string
    {
        $parts = [];
        foreach ($placeholders as $value) {
            if (strpos($value, self::MARKER_START) === 0) {
                $parts[] = $value;
            }
        }
        if ($parts !== []) {
            return implode("\n", $parts);
        }

        return $fallbackHeadBlock;
    }
}
