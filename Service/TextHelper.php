<?php

declare(strict_types=1);

namespace TypechoPlugin\SEOKit\Service;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * PHP 7.4-8.6 safe string, UTF-8, escaping, URL validation, and SERP pixel-width helpers.
 */
final class TextHelper
{
    public const WHITESPACE = " \f\n\r\t\v\x00";

    public static function trim(string $value): string
    {
        return trim($value, self::WHITESPACE);
    }

    public static function ltrim(string $value): string
    {
        return ltrim($value, self::WHITESPACE);
    }

    public static function rtrim(string $value): string
    {
        return rtrim($value, self::WHITESPACE);
    }

    public static function cleanUtf8(string $value): string
    {
        if ($value === '') {
            return '';
        }

        if (function_exists('mb_check_encoding') && !mb_check_encoding($value, 'UTF-8')) {
            if (function_exists('mb_convert_encoding')) {
                $converted = mb_convert_encoding($value, 'UTF-8', 'UTF-8');
                $value = is_string($converted) ? $converted : '';
            } elseif (function_exists('iconv')) {
                $converted = @iconv('UTF-8', 'UTF-8//IGNORE', $value);
                $value = is_string($converted) ? $converted : '';
            }
        }

        $cleaned = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value);

        return is_string($cleaned) ? $cleaned : '';
    }

    public static function strlen(string $value): int
    {
        return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
    }

    public static function strtolower(string $value): string
    {
        return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
    }

    public static function substr(string $value, int $start, ?int $length = null): string
    {
        if (function_exists('mb_substr')) {
            return mb_substr($value, $start, $length, 'UTF-8');
        }

        return $length === null ? substr($value, $start) : substr($value, $start, $length);
    }

    public static function truncate(string $value, int $maxChars, string $suffix = '…'): string
    {
        $clean = self::collapseWhitespace(self::cleanUtf8($value));
        if ($clean === '' || $maxChars <= 0) {
            return '';
        }

        if (self::strlen($clean) <= $maxChars) {
            return $clean;
        }

        $suffixLen = self::strlen($suffix);
        if ($maxChars <= $suffixLen) {
            return self::substr($clean, 0, $maxChars);
        }

        return self::rtrim(self::substr($clean, 0, $maxChars - $suffixLen)) . $suffix;
    }

    public static function collapseWhitespace(string $value): string
    {
        $normalized = str_replace(["\xC2\xA0", "\xE3\x80\x80"], ' ', $value);
        $replaced = preg_replace('/\s+/u', ' ', $normalized);

        return self::trim(is_string($replaced) ? $replaced : $normalized);
    }

    public static function escHtml(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function escXml(string $value): string
    {
        return htmlspecialchars(self::cleanUtf8($value), ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function escCsv(string $value): string
    {
        $clean = self::cleanUtf8($value);
        if ($clean !== '') {
            $trimmed = ltrim($clean, " \t\r\n\0\x0B\x0C");
            $first = $clean[0];
            $lead = $trimmed !== '' ? $trimmed[0] : '';
            if (
                $first === '='
                || $first === '+'
                || $first === '-'
                || $first === '@'
                || $first === "\t"
                || $first === "\r"
                || $lead === '='
                || $lead === '+'
                || $lead === '-'
                || $lead === '@'
            ) {
                return "'" . $clean;
            }
        }

        return $clean;
    }

    /**
     * Validate href/src URL against dangerous schemes, control chars, backslashes, and protocol-relative URLs.
     * Allows only http/https absolute URLs OR single-slash same-origin relative paths.
     */
    public static function sanitizeUrl(string $raw, bool $allowRelative = true): string
    {
        $clean = str_replace(["\r", "\n", "\t", "\0"], '', self::cleanUtf8($raw));
        $clean = self::trim($clean);
        if ($clean === '' || strpos($clean, '\\') !== false) {
            return '';
        }

        if ($clean[0] === '/') {
            if (!$allowRelative) {
                return '';
            }
            if (isset($clean[1]) && $clean[1] === '/') {
                return '';
            }

            return $clean;
        }

        $parts = parse_url($clean);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return '';
        }

        $scheme = strtolower((string) $parts['scheme']);
        if ($scheme !== 'http' && $scheme !== 'https') {
            return '';
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return '';
        }

        $host = strtolower(rtrim((string) $parts['host'], '.'));
        if ($host === '' || preg_match('/^[a-z0-9.\-:\[\]]+$/', $host) !== 1) {
            return '';
        }

        return $clean;
    }

    /**
     * Normalize a site-relative path for redirects and 404 tracking.
     * Strips query string, fragment, control chars, and backslashes.
     */
    public static function normalizePath(string $raw): string
    {
        $clean = str_replace(["\r", "\n", "\t", "\0"], '', self::cleanUtf8($raw));
        $clean = self::trim($clean);
        if ($clean === '') {
            return '/';
        }

        if (strpos($clean, '://') !== false) {
            $parsed = parse_url($clean, PHP_URL_PATH);
            $clean = is_string($parsed) ? $parsed : '/';
        } else {
            $qPos = strpos($clean, '?');
            if ($qPos !== false) {
                $clean = substr($clean, 0, $qPos);
            }
            $hPos = strpos($clean, '#');
            if ($hPos !== false) {
                $clean = substr($clean, 0, $hPos);
            }
        }

        $clean = str_replace('\\', '/', $clean);
        if (strpos($clean, '..') !== false) {
            $segments = [];
            foreach (explode('/', $clean) as $seg) {
                if ($seg === '' || $seg === '.') {
                    continue;
                }
                if ($seg === '..') {
                    array_pop($segments);
                    continue;
                }
                $segments[] = $seg;
            }
            $clean = '/' . implode('/', $segments);
        }

        $collapsed = preg_replace('#/+#', '/', '/' . ltrim($clean, '/'));
        $path = is_string($collapsed) ? $collapsed : '/';
        if ($path !== '/') {
            $path = rtrim($path, '/');
            if ($path === '') {
                $path = '/';
            }
        }

        return $path;
    }

    /**
     * Encode an array into JSON safe for embedding inside <script> tags.
     * Returns empty string on encoding failure.
     *
     * @param array<int|string, mixed> $data
     */
    public static function encodeJsonForScript(array $data): string
    {
        $flags =
            JSON_UNESCAPED_UNICODE
            | JSON_UNESCAPED_SLASHES
            | JSON_HEX_TAG
            | JSON_HEX_AMP
            | JSON_HEX_APOS
            | JSON_HEX_QUOT;
        $json = json_encode($data, $flags);

        return is_string($json) ? $json : '';
    }

    /**
     * Format Unix timestamp as W3C ISO-8601 datetime in explicit site timezone offset.
     */
    public static function formatW3cDatetime(int $timestamp, int $siteOffsetSeconds): string
    {
        $localTs = $timestamp + $siteOffsetSeconds;
        $dateTime = gmdate('Y-m-d\TH:i:s', $localTs);
        if ($siteOffsetSeconds === 0) {
            return $dateTime . 'Z';
        }

        $sign = $siteOffsetSeconds >= 0 ? '+' : '-';
        $abs = abs($siteOffsetSeconds);

        return sprintf('%s%s%02d:%02d', $dateTime, $sign, intdiv($abs, 3600), intdiv($abs % 3600, 60));
    }

    /**
     * Strip Markdown/HTML to clean plain text for summaries, analysis, and pixel measurement.
     */
    public static function markdownToPlainText(string $raw): string
    {
        $text = self::cleanUtf8($raw);
        if (strpos($text, '<!--markdown-->') === 0) {
            $text = substr($text, 15);
        }

        // Remove fenced code blocks and script/style contents to avoid skewing SEO analysis.
        $text = (string) preg_replace('/```[\s\S]*?```/u', ' ', $text);
        $text = (string) preg_replace('/~~~[\s\S]*?~~~/u', ' ', $text);
        $text = (string) preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', ' ', $text);
        $text = (string) preg_replace('/<!--[\s\S]*?-->/u', ' ', $text);
        // Convert Markdown images ![alt](url) to alt text, links [text](url) to text.
        $text = (string) preg_replace('/!\[([^\]]*)\]\([^)]*\)/u', ' $1 ', $text);
        $text = (string) preg_replace('/\[([^\]]+)\]\([^)]*\)/u', ' $1 ', $text);
        // Strip inline code ticks and heading/list/quote markers.
        $text = (string) preg_replace('/`([^`]*)`/u', '$1', $text);
        $text = (string) preg_replace('/^[ \t]*#{1,6}[ \t]+/mu', '', $text);
        $text = (string) preg_replace('/^[ \t]*>[ \t]?/mu', '', $text);
        $text = (string) preg_replace('/^[ \t]*[-*+][ \t]+/mu', '', $text);
        $text = (string) preg_replace('/^[ \t]*\d+\.[ \t]+/mu', '', $text);
        $text = (string) preg_replace('/[*_~]{1,3}/u', '', $text);
        $text = strip_tags($text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // Normalize non-breaking spaces (U+00A0) to ASCII spaces so JS/PHP regexes agree.
        $text = str_replace("\xC2\xA0", ' ', $text);

        return self::collapseWhitespace($text);
    }

    /**
     * Approximate Google SERP rendered pixel width for CJK + Latin strings.
     * Mirrors editor.js pixel-width estimator.
     */
    public static function estimateSerpPixelWidth(string $text, bool $isTitle = true): int
    {
        $clean = self::collapseWhitespace($text);
        if ($clean === '') {
            return 0;
        }

        $scale = $isTitle ? 1.0 : 0.72;
        $width = 0.0;
        $chars = preg_split('//u', $clean, -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($chars)) {
            return (int) round(strlen($clean) * 8.5 * $scale);
        }

        foreach ($chars as $ch) {
            $ord = self::utf8Ord($ch);
            if ($ord >= 0x2E80) {
                // CJK ideographs, fullwidth punctuation, kana, hangul.
                $width += 19.5;
            } elseif (strpos('ilIjtf.,:;|!()[]\'` ', $ch) !== false) {
                $width += 5.2;
            } elseif (strpos('mMwWQGOD@%&', $ch) !== false) {
                $width += 14.5;
            } elseif ($ord >= 65 && $ord <= 90) {
                $width += 12.2;
            } elseif ($ord >= 48 && $ord <= 57) {
                $width += 10.6;
            } elseif ($ord > 127) {
                $width += 11.5;
            } else {
                $width += 9.8;
            }
        }

        return (int) round($width * $scale);
    }

    /**
     * Count content units for CJK + English mixed writing (1 CJK char = 1 unit, 1 Latin word = 1 unit).
     */
    public static function countContentUnits(string $plainText): int
    {
        $clean = self::trim($plainText);
        if ($clean === '') {
            return 0;
        }

        $cjkCount = preg_match_all('/[\x{4E00}-\x{9FFF}\x{3400}-\x{4DBF}\x{3040}-\x{30FF}\x{AC00}-\x{D7AF}]/u', $clean);
        $withoutCjk = (string) preg_replace(
            '/[\x{4E00}-\x{9FFF}\x{3400}-\x{4DBF}\x{3040}-\x{30FF}\x{AC00}-\x{D7AF}]/u',
            ' ',
            $clean
        );
        $wordCount = preg_match_all('/[A-Za-z0-9]+(?:[\'-][A-Za-z0-9]+)*/u', $withoutCjk);

        return (is_int($cjkCount) ? $cjkCount : 0) + (is_int($wordCount) ? $wordCount : 0);
    }

    /**
     * Convert single UTF-8 character to Unicode code point (PHP 7.4+ safe).
     */
    private static function utf8Ord(string $ch): int
    {
        if (function_exists('mb_ord')) {
            $ord = mb_ord($ch, 'UTF-8');

            return is_int($ord) ? $ord : 0;
        }

        $len = strlen($ch);
        if ($len === 0) {
            return 0;
        }
        $c0 = ord($ch[0]);
        if ($len === 1) {
            return $c0;
        }
        if ($len === 2) {
            return (($c0 & 0x1F) << 6) | (ord($ch[1]) & 0x3F);
        }
        if ($len === 3) {
            return (($c0 & 0x0F) << 12) | ((ord($ch[1]) & 0x3F) << 6) | (ord($ch[2]) & 0x3F);
        }

        return (($c0 & 0x07) << 18) | ((ord($ch[1]) & 0x3F) << 12) | ((ord($ch[2]) & 0x3F) << 6) | (ord($ch[3]) & 0x3F);
    }

    public static function parseMultilineUrls(string $raw): string
    {
        $lines = preg_split('/\r\n|\r|\n/', $raw);
        if (!is_array($lines)) {
            return '';
        }

        $valid = [];
        foreach ($lines as $line) {
            $url = self::sanitizeUrl($line, false);
            if ($url !== '') {
                $valid[$url] = $url;
            }
        }

        return implode("\n", array_values($valid));
    }

    /**
     * Parse field string that may contain a single URL, comma/newline list, or JSON array of URLs.
     *
     * @return array<int, string>
     */
    public static function extractUrlsFromFieldValue(string $raw): array
    {
        $trimmed = self::trim($raw);
        if ($trimmed === '') {
            return [];
        }

        $candidates = [];
        if ($trimmed[0] === '[') {
            $decoded = json_decode($trimmed, true);
            if (is_array($decoded)) {
                foreach ($decoded as $item) {
                    if (is_string($item)) {
                        $candidates[] = $item;
                    }
                }
            }
        } else {
            $parts = preg_split('/[\r\n,]+/', $trimmed);
            if (is_array($parts)) {
                $candidates = $parts;
            }
        }

        $urls = [];
        foreach ($candidates as $candidate) {
            $url = self::sanitizeUrl($candidate, true);
            if ($url !== '') {
                $urls[] = $url;
            }
        }

        return $urls;
    }

    /**
     * @param mixed $value
     */
    public static function isTruthyFlag($value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (float) $value !== 0.0;
        }
        if (is_string($value)) {
            $lower = strtolower(self::trim($value));
            if (in_array($lower, ['1', 'true', 'yes', 'on'], true)) {
                return true;
            }
            if (is_numeric($lower) && (float) $lower !== 0.0) {
                return true;
            }
        }

        return false;
    }
}
