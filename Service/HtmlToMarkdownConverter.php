<?php

declare(strict_types=1);

namespace TypechoPlugin\SEOKit\Service;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * Zero-dependency HTML-to-Markdown converter for Agentic Markdown delivery.
 * Protects code blocks before cleanup, preserves inline formatting inside headings/lists/tables,
 * handles nested lists recursively, resolves relative URLs against optional $baseUrl,
 * avoids double HTML-entity decoding, and strips unsafe schemes. Compatible with PHP 7.4-8.6.
 */
final class HtmlToMarkdownConverter
{
    public static function convert(string $html, string $baseUrl = ''): string
    {
        $src = TextHelper::cleanUtf8($html);
        if (TextHelper::trim($src) === '') {
            return '';
        }

        // 1. Protect <pre><code>...</code></pre> and inline <code>...</code> BEFORE removing scripts/comments.
        $placeholders = [];
        $prefix = '%%SEOKIT_MD_' . bin2hex(random_bytes(6)) . '_';
        $saveToken = static function (string $value) use (&$placeholders, $prefix): string {
            $token = $prefix . (string) count($placeholders) . '%%';
            $placeholders[$token] = $value;

            return $token;
        };

        $src = (string) preg_replace_callback(
            '/<pre\b[^>]*>\s*(?:<code\b([^>]*)>(.*?)<\/code>|(.*?))\s*<\/pre>/is',
            static function (array $m) use ($saveToken): string {
                $attrs = $m[1];
                $rawCode = $m[2] !== '' ? $m[2] : (isset($m[3]) ? $m[3] : '');
                $lang = '';
                if (
                    $attrs !== ''
                    && preg_match(
                        '/class\s*=\s*["\'][^"\']*\b(?:language|lang)-([a-zA-Z0-9_+#.\-]+)[^"\']*["\']/i',
                        $attrs,
                        $lm
                    ) === 1
                ) {
                    $lang = strtolower($lm[1]);
                }
                $decoded = html_entity_decode(strip_tags($rawCode), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $decoded = str_replace(["\r\n", "\r"], "\n", $decoded);
                $decoded = trim($decoded, "\n");
                $maxTicks = 2;
                if (preg_match_all('/`+/', $decoded, $tm) > 0) {
                    foreach ($tm[0] as $run) {
                        $maxTicks = max($maxTicks, strlen($run));
                    }
                }
                $fence = str_repeat('`', $maxTicks + 1);

                return "\n\n" . $saveToken($fence . $lang . "\n" . $decoded . "\n" . $fence) . "\n\n";
            },
            $src
        );

        $src = (string) preg_replace_callback(
            '/<code\b[^>]*>(.*?)<\/code>/is',
            static function (array $m) use ($saveToken): string {
                $decoded = html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $decoded = TextHelper::collapseWhitespace($decoded);
                if ($decoded === '') {
                    return '';
                }
                $maxTicks = 0;
                if (preg_match_all('/`+/', $decoded, $tm) > 0) {
                    foreach ($tm[0] as $run) {
                        $maxTicks = max($maxTicks, strlen($run));
                    }
                }
                $delim = str_repeat('`', $maxTicks + 1);
                $pad = $maxTicks > 0 ? ' ' : '';

                return $saveToken($delim . $pad . $decoded . $pad . $delim);
            },
            $src
        );

        // 2. Remove scripts, styles, noscript blocks, and HTML comments.
        $src = (string) preg_replace('/<(script|style|noscript)\b[^>]*>.*?<\/\1>/is', '', $src);
        $src = (string) preg_replace('/<!--.*?-->/s', '', $src);

        // 3. Convert inline elements BEFORE block elements so headings/lists/tables/quotes preserve them.
        $src = (string) preg_replace_callback(
            '/<img\b([^>]*)>/is',
            static function (array $m) use ($baseUrl, $saveToken): string {
                $attrs = $m[1];
                $rawSrc = html_entity_decode(self::extractAttr($attrs, 'src'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $safeSrc = self::sanitizeResolvedUrl($rawSrc, $baseUrl);
                if ($safeSrc === '') {
                    return '';
                }
                $altRaw = html_entity_decode(self::extractAttr($attrs, 'alt'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $alt = self::escapeMdInline($altRaw);

                return $saveToken('![' . $alt . '](' . $safeSrc . ')');
            },
            $src
        );

        $src = (string) preg_replace_callback(
            '/<a\b([^>]*)>(.*?)<\/a>/is',
            static function (array $m) use ($baseUrl, $saveToken): string {
                $attrs = $m[1];
                $inner = $m[2];
                $rawHref = html_entity_decode(self::extractAttr($attrs, 'href'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $safeHref = self::sanitizeResolvedUrl($rawHref, $baseUrl);
                $inner = self::convertEmphasis($inner);
                $label = TextHelper::collapseWhitespace(strip_tags($inner));
                if ($safeHref === '') {
                    return $label;
                }
                if ($label === '') {
                    return $saveToken($safeHref);
                }

                return $saveToken('[' . $label . '](' . $safeHref . ')');
            },
            $src
        );

        $src = self::convertEmphasis($src);

        // 4. Convert tables (now preserving inline Markdown tokens and protecting the rendered GFM table from global strip_tags).
        $src = (string) preg_replace_callback(
            '/<table\b[^>]*>(.*?)<\/table>/is',
            static function (array $m) use ($placeholders, $saveToken): string {
                return self::convertTable($m[1], $placeholders, $saveToken);
            },
            $src
        );

        // 5. Headings h1-h6 (keep raw entities encoded until final step to prevent strip_tags from eating &lt;tag&gt;).
        $src = (string) preg_replace_callback(
            '/<h([1-6])\b[^>]*>(.*?)<\/h\1>/is',
            static function (array $m): string {
                $level = max(1, min(6, (int) $m[1]));
                $text = TextHelper::collapseWhitespace(strip_tags($m[2]));
                if ($text === '') {
                    return '';
                }

                return "\n\n" . str_repeat('#', $level) . ' ' . $text . "\n\n";
            },
            $src
        );

        // 6. Recursively convert nested ordered/unordered lists.
        $src = self::convertNestedLists($src);

        // 7. Blockquotes and horizontal rules.
        $src = (string) preg_replace_callback(
            '/<blockquote\b[^>]*>(.*?)<\/blockquote>/is',
            static function (array $m): string {
                $inner = (string) preg_replace('/<br\s*\/?>/i', "\n", $m[1]);
                $inner = (string) preg_replace('/<\/p\s*>/i', "\n", $inner);
                $text = strip_tags($inner);
                $rawLines = explode("\n", str_replace(["\r\n", "\r"], "\n", $text));
                $quoted = [];
                foreach ($rawLines as $rl) {
                    $clean = TextHelper::trim($rl);
                    if ($clean !== '') {
                        $quoted[] = '> ' . $clean;
                    }
                }

                return $quoted === [] ? '' : "\n\n" . implode("\n", $quoted) . "\n\n";
            },
            $src
        );
        $src = (string) preg_replace('/<hr\s*\/?>/i', "\n\n---\n\n", $src);

        // 8. Paragraphs, divs, sections, and line breaks.
        $src = (string) preg_replace('/<br\s*\/?>/i', "\n", $src);
        $src = (string) preg_replace('/<\/(?:p|div|section|article|header|footer|figure|figcaption)>/i', "\n\n", $src);
        $src = (string) preg_replace(
            '/<(?:p|div|section|article|header|footer|figure|figcaption)\b[^>]*>/i',
            "\n\n",
            $src
        );

        // 9. Strip remaining HTML tags BEFORE single final entity decode so escaped &lt;div&gt; stays literal.
        $src = strip_tags($src);
        $src = html_entity_decode($src, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $src = str_replace(["\r\n", "\r"], "\n", $src);

        $lines = explode("\n", $src);
        $normalizedLines = [];
        foreach ($lines as $line) {
            // Preserve leading list indentation spaces while stripping trailing whitespace.
            $normalizedLines[] = rtrim($line, " \t");
        }
        $src = implode("\n", $normalizedLines);
        $src = (string) preg_replace("/\n{3,}/", "\n\n", $src);

        // 10. Restore protected code blocks, inline links, and images last (never re-decoded or stripped).
        if ($placeholders !== []) {
            // Restore twice in case a link wraps an image token.
            $src = strtr($src, $placeholders);
            $src = strtr($src, $placeholders);
        }
        $src = (string) preg_replace("/\n{3,}/", "\n\n", $src);

        return TextHelper::trim($src);
    }

    private static function convertEmphasis(string $html): string
    {
        $html = (string) preg_replace('/<(?:strong|b)\b[^>]*>(.*?)<\/(?:strong|b)>/is', '**$1**', $html);

        return (string) preg_replace('/<(?:em|i)\b[^>]*>(.*?)<\/(?:em|i)>/is', '*$1*', $html);
    }

    /**
     * Recursively convert <ul>/<ol> lists, preserving nested list indentation.
     */
    private static function convertNestedLists(string $html): string
    {
        if (stripos($html, '<ul') === false && stripos($html, '<ol') === false) {
            return $html;
        }
        $offset = 0;
        $out = '';
        $len = strlen($html);
        while ($offset < $len) {
            if (preg_match('/<(ol|ul)\b[^>]*>/i', $html, $m, PREG_OFFSET_CAPTURE, $offset) !== 1) {
                $out .= substr($html, $offset);
                break;
            }
            $startPos = $m[0][1];
            $tagLen = strlen($m[0][0]);
            $listType = strtolower($m[1][0]);
            $endPair = self::findMatchingTagEnd($html, $listType, $startPos + $tagLen);
            if ($endPair === null) {
                $out .= substr($html, $offset);
                break;
            }
            $out .= substr($html, $offset, $startPos - $offset);
            $inner = substr($html, $startPos + $tagLen, $endPair[0] - ($startPos + $tagLen));
            $lines = self::renderListLines($inner, $listType === 'ol', 0);
            $out .= $lines === [] ? '' : "\n\n" . implode("\n", $lines) . "\n\n";
            $offset = $endPair[1];
        }

        return $out;
    }

    /**
     * @return array<int, string>
     */
    private static function renderListLines(string $innerHtml, bool $isOrdered, int $depth): array
    {
        $lines = [];
        $offset = 0;
        $len = strlen($innerHtml);
        $num = 1;
        $indent = str_repeat('  ', $depth);
        while ($offset < $len) {
            if (preg_match('/<li\b[^>]*>/i', $innerHtml, $m, PREG_OFFSET_CAPTURE, $offset) !== 1) {
                break;
            }
            $startPos = $m[0][1];
            $tagLen = strlen($m[0][0]);
            $endPair = self::findMatchingTagEnd($innerHtml, 'li', $startPos + $tagLen);
            if ($endPair === null) {
                break;
            }
            $itemHtml = substr($innerHtml, $startPos + $tagLen, $endPair[0] - ($startPos + $tagLen));
            $offset = $endPair[1];

            $nestedLines = [];
            $itemClean = '';
            $subPos = 0;
            $itemLen = strlen($itemHtml);
            while ($subPos < $itemLen) {
                if (preg_match('/<(ol|ul)\b[^>]*>/i', $itemHtml, $sm, PREG_OFFSET_CAPTURE, $subPos) !== 1) {
                    $itemClean .= substr($itemHtml, $subPos);
                    break;
                }
                $subStart = $sm[0][1];
                $subTagLen = strlen($sm[0][0]);
                $subType = strtolower($sm[1][0]);
                $subEnd = self::findMatchingTagEnd($itemHtml, $subType, $subStart + $subTagLen);
                if ($subEnd === null) {
                    $itemClean .= substr($itemHtml, $subPos);
                    break;
                }
                $itemClean .= substr($itemHtml, $subPos, $subStart - $subPos);
                $subInner = substr($itemHtml, $subStart + $subTagLen, $subEnd[0] - ($subStart + $subTagLen));
                foreach (self::renderListLines($subInner, $subType === 'ol', $depth + 1) as $nl) {
                    $nestedLines[] = $nl;
                }
                $subPos = $subEnd[1];
            }

            $itemText = TextHelper::collapseWhitespace(strip_tags($itemClean));
            if ($itemText !== '') {
                $marker = $isOrdered ? $num . '. ' : '- ';
                $lines[] = $indent . $marker . $itemText;
                $num++;
            }
            foreach ($nestedLines as $nl) {
                $lines[] = $nl;
            }
        }

        return $lines;
    }

    /**
     * Find [innerEndOffset, afterCloseTagOffset] for a balanced HTML tag starting after its opening tag.
     *
     * @return array{0: int, 1: int}|null
     */
    private static function findMatchingTagEnd(string $html, string $tag, int $searchFrom): ?array
    {
        $pattern = '/<(\/?)' . preg_quote($tag, '/') . '\b[^>]*>/i';
        $depth = 1;
        $pos = $searchFrom;
        while (preg_match($pattern, $html, $m, PREG_OFFSET_CAPTURE, $pos) === 1) {
            $matchStart = $m[0][1];
            $matchLen = strlen($m[0][0]);
            $isClose = $m[1][0] === '/';
            if ($isClose) {
                $depth--;
                if ($depth === 0) {
                    return [$matchStart, $matchStart + $matchLen];
                }
            } else {
                $depth++;
            }
            $pos = $matchStart + $matchLen;
        }

        return null;
    }

    /**
     * @param array<string, string> $placeholders
     * @param callable(string): string $saveToken
     */
    private static function convertTable(string $tableHtml, array $placeholders, callable $saveToken): string
    {
        if (preg_match_all('/<tr\b[^>]*>(.*?)<\/tr>/is', $tableHtml, $trMatches) <= 0) {
            return '';
        }
        $rows = [];
        $maxCols = 0;
        foreach ($trMatches[1] as $trHtml) {
            if (preg_match_all('/<(th|td)\b[^>]*>(.*?)<\/\1>/is', $trHtml, $cellMatches) <= 0) {
                continue;
            }
            $cells = [];
            foreach ($cellMatches[2] as $cellHtml) {
                $cell = html_entity_decode(strip_tags($cellHtml), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $cell = TextHelper::collapseWhitespace($cell);
                if ($placeholders !== []) {
                    $cell = strtr($cell, $placeholders);
                    $cell = strtr($cell, $placeholders);
                }
                $cell = str_replace('|', '\\|', $cell);
                $cells[] = $cell;
            }
            if ($cells !== []) {
                $maxCols = max($maxCols, count($cells));
                $rows[] = $cells;
            }
        }
        if ($rows === [] || $maxCols === 0) {
            return '';
        }

        $out = [];
        foreach ($rows as $idx => $cells) {
            while (count($cells) < $maxCols) {
                $cells[] = '';
            }
            $out[] = '| ' . implode(' | ', $cells) . ' |';
            if ($idx === 0) {
                $out[] = '| ' . implode(' | ', array_fill(0, $maxCols, '---')) . ' |';
            }
        }

        return "\n\n" . $saveToken(implode("\n", $out)) . "\n\n";
    }

    private static function sanitizeResolvedUrl(string $rawUrl, string $baseUrl): string
    {
        $clean = TextHelper::trim($rawUrl);
        if ($clean === '') {
            return '';
        }

        // Pure in-page fragment (#section)
        if ($clean[0] === '#') {
            if (preg_match('/^#[A-Za-z0-9._\-:%]+$/', $clean) !== 1) {
                return '';
            }
            if ($baseUrl !== '') {
                $baseNoFrag = (string) preg_replace('/#.*$/', '', $baseUrl);
                $safeBase = TextHelper::sanitizeUrl($baseNoFrag, false);
                if ($safeBase !== '') {
                    return $safeBase . $clean;
                }
            }

            return $clean;
        }

        // Explicit URI scheme MUST be classified before relative URL resolution so mailto:/tel:/ftp:/javascript:
        // are never concatenated onto $baseUrl.
        if (preg_match('/^([a-zA-Z][a-zA-Z0-9+.\-]*):/', $clean, $sm) === 1) {
            $scheme = strtolower($sm[1]);
            if ($scheme === 'http' || $scheme === 'https') {
                return TextHelper::sanitizeUrl($clean, false);
            }
            if ($scheme === 'mailto' || $scheme === 'tel') {
                if (preg_match('/^[\x21-\x7E]+$/', $clean) === 1 && strpbrk($clean, '<>"\'()\\') === false) {
                    return $clean;
                }

                return '';
            }

            return '';
        }

        // Protocol-relative URL (//cdn.example.com/path)
        if (strpos($clean, '//') === 0) {
            if ($baseUrl !== '') {
                $baseScheme = parse_url($baseUrl, PHP_URL_SCHEME);
                if (is_string($baseScheme) && ($baseScheme === 'http' || $baseScheme === 'https')) {
                    return TextHelper::sanitizeUrl($baseScheme . ':' . $clean, false);
                }
            }

            return '';
        }

        // Reject whitespace, control chars, and Markdown/HTML injection characters in relative references.
        if (preg_match('/[\x00-\x20\x7F<>"\'()\\\\]/', $clean) === 1) {
            return '';
        }

        // Root-relative (/path) without baseUrl or when $baseUrl is empty.
        if ($baseUrl === '') {
            return TextHelper::sanitizeUrl($clean, true);
        }

        // Root-relative (/path) with no base-resolution needed beyond preserving existing behavior when clean.
        $parts = parse_url($baseUrl);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return TextHelper::sanitizeUrl($clean, true);
        }
        $origin = $parts['scheme'] . '://' . $parts['host'];
        if (isset($parts['port'])) {
            $origin .= ':' . (string) $parts['port'];
        }
        $basePath = isset($parts['path']) ? (string) $parts['path'] : '/';

        $qPos = strpos($clean, '?');
        $hPos = strpos($clean, '#');
        $cutPos = false;
        if ($qPos !== false && $hPos !== false) {
            $cutPos = min($qPos, $hPos);
        } elseif ($qPos !== false) {
            $cutPos = $qPos;
        } elseif ($hPos !== false) {
            $cutPos = $hPos;
        }
        $relPath = $cutPos === false ? $clean : substr($clean, 0, $cutPos);
        $relSuffix = $cutPos === false ? '' : substr($clean, $cutPos);

        if ($relPath !== '' && $relPath[0] === '/') {
            return TextHelper::sanitizeUrl($clean, true);
        }
        if ($relPath === '') {
            $resolvedPath = TextHelper::normalizePath($basePath);
        } else {
            $dir = substr($basePath, -1) === '/'
                ? $basePath
                : rtrim(str_replace('\\', '/', dirname($basePath)), '/') . '/';
            $resolvedPath = TextHelper::normalizePath($dir . $relPath);
        }

        $safeBaseResolved = TextHelper::sanitizeUrl($origin . $resolvedPath, false);
        if ($safeBaseResolved === '') {
            return '';
        }

        return $safeBaseResolved . $relSuffix;
    }

    private static function extractAttr(string $attrs, string $name): string
    {
        // Use (?:\A|\s) prefix boundary so data-src / data-href / data-alt never match src / href / alt.
        $pattern = '/(?:\A|\s)' . preg_quote($name, '/') . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i';
        if (preg_match($pattern, $attrs, $m) !== 1) {
            return '';
        }
        if (isset($m[1]) && $m[1] !== '') {
            return $m[1];
        }
        if (isset($m[2]) && $m[2] !== '') {
            return $m[2];
        }

        return isset($m[3]) ? $m[3] : '';
    }

    private static function escapeMdInline(string $text): string
    {
        return str_replace(['[', ']', "\r", "\n"], ['(', ')', ' ', ' '], TextHelper::trim($text));
    }
}
