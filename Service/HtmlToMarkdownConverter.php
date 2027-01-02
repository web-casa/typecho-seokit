<?php

declare(strict_types=1);

namespace TypechoPlugin\SEOKit\Service;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * Zero-dependency HTML-to-Markdown converter for Agentic Markdown delivery.
 * Preserves headings, fenced/inline code blocks, lists, blockquotes, links, images, and GFM tables.
 * Compatible with PHP 7.4-8.6.
 */
final class HtmlToMarkdownConverter
{
    public static function convert(string $html): string
    {
        $src = TextHelper::cleanUtf8($html);
        if (TextHelper::trim($src) === '') {
            return '';
        }

        // Remove scripts, styles, noscript blocks, and HTML comments first.
        $src = (string) preg_replace('/<(script|style|noscript)\b[^>]*>.*?<\/\1>/is', '', $src);
        $src = (string) preg_replace('/<!--.*?-->/s', '', $src);

        // Protect fenced <pre><code>...</code></pre> blocks before whitespace/tag transforms.
        $codeBlocks = [];
        $placeholderPrefix = '%%SEOKIT_CODE_' . bin2hex(random_bytes(6)) . '_';
        $src = (string) preg_replace_callback(
            '/<pre\b[^>]*>\s*(?:<code\b([^>]*)>(.*?)<\/code>|(.*?))\s*<\/pre>/is',
            static function (array $m) use (&$codeBlocks, $placeholderPrefix): string {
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
                $fence = strpos($decoded, '```') !== false ? '````' : '```';
                $token = $placeholderPrefix . (string) count($codeBlocks) . '%%';
                $codeBlocks[$token] = "\n\n" . $fence . $lang . "\n" . $decoded . "\n" . $fence . "\n\n";

                return $token;
            },
            $src
        );

        // Protect inline <code>...</code> spans.
        $src = (string) preg_replace_callback(
            '/<code\b[^>]*>(.*?)<\/code>/is',
            static function (array $m) use (&$codeBlocks, $placeholderPrefix): string {
                $decoded = html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $decoded = TextHelper::collapseWhitespace($decoded);
                if ($decoded === '') {
                    return '';
                }
                $delim = strpos($decoded, '`') !== false ? '``' : '`';
                $pad = $delim === '``' ? ' ' : '';
                $token = $placeholderPrefix . (string) count($codeBlocks) . '%%';
                $codeBlocks[$token] = $delim . $pad . $decoded . $pad . $delim;

                return $token;
            },
            $src
        );

        // Convert HTML tables to GFM pipe tables.
        $src = (string) preg_replace_callback(
            '/<table\b[^>]*>(.*?)<\/table>/is',
            static function (array $m): string {
                return self::convertTable($m[1]);
            },
            $src
        );

        // Convert images before links so linked images keep Markdown image syntax.
        $src = (string) preg_replace_callback(
            '/<img\b([^>]*)>/is',
            static function (array $m): string {
                $attrs = $m[1];
                $rawSrc = self::extractAttr($attrs, 'src');
                $safeSrc = TextHelper::sanitizeUrl($rawSrc, true);
                if ($safeSrc === '') {
                    return '';
                }
                $alt = self::escapeMdInline(html_entity_decode(
                    self::extractAttr($attrs, 'alt'),
                    ENT_QUOTES | ENT_HTML5,
                    'UTF-8'
                ));

                return '![' . $alt . '](' . $safeSrc . ')';
            },
            $src
        );

        // Convert anchor links, stripping dangerous schemes while keeping readable link text.
        $src = (string) preg_replace_callback(
            '/<a\b([^>]*)>(.*?)<\/a>/is',
            static function (array $m): string {
                $attrs = $m[1];
                $inner = $m[2];
                $rawHref = self::extractAttr($attrs, 'href');
                $safeHref = TextHelper::sanitizeUrl($rawHref, true);
                $label = TextHelper::trim((string) preg_replace('/\s+/', ' ', strip_tags($inner)));
                $label = html_entity_decode($label, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                if ($safeHref === '') {
                    return $label;
                }
                if ($label === '') {
                    return $safeHref;
                }
                // Preserve nested Markdown image syntax without double-escaping brackets.
                if (strpos($label, '![') === 0 && strpos($label, '](') !== false) {
                    return '[' . $label . '](' . $safeHref . ')';
                }

                return '[' . self::escapeMdInline($label) . '](' . $safeHref . ')';
            },
            $src
        );

        // Headings h1-h6.
        $src = (string) preg_replace_callback(
            '/<h([1-6])\b[^>]*>(.*?)<\/h\1>/is',
            static function (array $m): string {
                $level = max(1, min(6, (int) $m[1]));
                $text = TextHelper::collapseWhitespace(html_entity_decode(
                    strip_tags($m[2]),
                    ENT_QUOTES | ENT_HTML5,
                    'UTF-8'
                ));
                if ($text === '') {
                    return '';
                }

                return "\n\n" . str_repeat('#', $level) . ' ' . $text . "\n\n";
            },
            $src
        );

        // Ordered and unordered lists.
        $src = (string) preg_replace_callback(
            '/<(ol|ul)\b[^>]*>(.*?)<\/\1>/is',
            static function (array $m): string {
                $isOrdered = strtolower($m[1]) === 'ol';
                $inner = $m[2];
                if (preg_match_all('/<li\b[^>]*>(.*?)<\/li>/is', $inner, $items) <= 0) {
                    return '';
                }
                $lines = [];
                $num = 1;
                foreach ($items[1] as $itemHtml) {
                    $itemText = TextHelper::collapseWhitespace(html_entity_decode(
                        strip_tags((string) $itemHtml),
                        ENT_QUOTES | ENT_HTML5,
                        'UTF-8'
                    ));
                    if ($itemText === '') {
                        continue;
                    }
                    $prefix = $isOrdered ? $num . '. ' : '- ';
                    $lines[] = $prefix . $itemText;
                    $num++;
                }

                return $lines === [] ? '' : "\n\n" . implode("\n", $lines) . "\n\n";
            },
            $src
        );

        // Blockquotes.
        $src = (string) preg_replace_callback(
            '/<blockquote\b[^>]*>(.*?)<\/blockquote>/is',
            static function (array $m): string {
                $inner = (string) preg_replace('/<br\s*\/?>/i', "\n", $m[1]);
                $inner = (string) preg_replace('/<\/p\s*>/i', "\n", $inner);
                $text = html_entity_decode(strip_tags($inner), ENT_QUOTES | ENT_HTML5, 'UTF-8');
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

        // Emphasis and horizontal rule.
        $src = (string) preg_replace('/<(?:strong|b)\b[^>]*>(.*?)<\/(?:strong|b)>/is', '**$1**', $src);
        $src = (string) preg_replace('/<(?:em|i)\b[^>]*>(.*?)<\/(?:em|i)>/is', '*$1*', $src);
        $src = (string) preg_replace('/<hr\s*\/?>/i', "\n\n---\n\n", $src);

        // Paragraphs, divs, sections, and line breaks.
        $src = (string) preg_replace('/<br\s*\/?>/i', "\n", $src);
        $src = (string) preg_replace('/<\/(?:p|div|section|article|header|footer|figure|figcaption)>/i', "\n\n", $src);
        $src = (string) preg_replace(
            '/<(?:p|div|section|article|header|footer|figure|figcaption)\b[^>]*>/i',
            "\n\n",
            $src
        );

        // Strip remaining tags and decode HTML entities.
        $src = strip_tags($src);
        $src = html_entity_decode($src, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $src = str_replace(["\r\n", "\r"], "\n", $src);

        // Collapse excessive spaces per line without touching protected code placeholders yet.
        $lines = explode("\n", $src);
        $normalizedLines = [];
        foreach ($lines as $line) {
            $trimmed = trim($line, " \t");
            $normalizedLines[] = $trimmed;
        }
        $src = implode("\n", $normalizedLines);
        $src = (string) preg_replace("/\n{3,}/", "\n\n", $src);

        // Restore protected fenced and inline code blocks.
        if ($codeBlocks !== []) {
            $src = strtr($src, $codeBlocks);
        }
        $src = (string) preg_replace("/\n{3,}/", "\n\n", $src);

        return TextHelper::trim($src);
    }

    private static function convertTable(string $tableHtml): string
    {
        if (preg_match_all('/<tr\b[^>]*>(.*?)<\/tr>/is', $tableHtml, $trMatches) <= 0) {
            return '';
        }
        $rows = [];
        $maxCols = 0;
        foreach ($trMatches[1] as $trHtml) {
            if (preg_match_all('/<(th|td)\b[^>]*>(.*?)<\/\1>/is', (string) $trHtml, $cellMatches) <= 0) {
                continue;
            }
            $cells = [];
            foreach ($cellMatches[2] as $cellHtml) {
                $cell = TextHelper::collapseWhitespace(html_entity_decode(
                    strip_tags((string) $cellHtml),
                    ENT_QUOTES | ENT_HTML5,
                    'UTF-8'
                ));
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

        return "\n\n" . implode("\n", $out) . "\n\n";
    }

    private static function extractAttr(string $attrs, string $name): string
    {
        $pattern = '/\b' . preg_quote($name, '/') . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i';
        if (preg_match($pattern, $attrs, $m) !== 1) {
            return '';
        }
        if (isset($m[1]) && $m[1] !== '') {
            return html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        if (isset($m[2]) && $m[2] !== '') {
            return html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        return isset($m[3]) ? html_entity_decode($m[3], ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';
    }

    private static function escapeMdInline(string $text): string
    {
        return str_replace(['[', ']', "\r", "\n"], ['(', ')', ' ', ' '], TextHelper::trim($text));
    }
}
