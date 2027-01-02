<?php

declare(strict_types=1);

namespace TypechoPlugin\SEOKit\Service;

use Throwable;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * Lightweight bounded ring-buffer diagnostic logger stored outside webroot (mode 0600).
 * Keeps the last 30 redacted exception summaries so silent fail-open paths stay observable
 * without exposing API keys, tokens, passwords, or raw request payloads.
 */
final class DiagnosticLogger
{
    public const MAX_ENTRIES = 30;
    public const MAX_MESSAGE_LEN = 220;

    public static function record(string $op, string $message, int $cid = 0): void
    {
        try {
            $path = self::logFilePath();
            if (is_link($path)) {
                return;
            }
            $entries = self::readEntries($path);
            $cleanOp = TextHelper::substr(TextHelper::collapseWhitespace($op), 0, 64);
            $cleanMsg = self::redact($message);
            array_unshift($entries, [
                'ts' => time(),
                'op' => $cleanOp !== '' ? $cleanOp : 'general',
                'cid' => max(0, $cid),
                'msg' => $cleanMsg
            ]);
            if (count($entries) > self::MAX_ENTRIES) {
                $entries = array_slice($entries, 0, self::MAX_ENTRIES);
            }
            $encoded = json_encode($entries, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (!is_string($encoded)) {
                return;
            }
            try {
                $suffix = bin2hex(random_bytes(8));
            } catch (Throwable $e) {
                $suffix = (string) getmypid() . '-' . (string) mt_rand();
            }
            $tmp = $path . '.tmp.' . $suffix;
            $fp = @fopen($tmp, 'xb');
            if ($fp !== false) {
                @chmod($tmp, 0600);
                $ok = fwrite($fp, $encoded) !== false;
                fclose($fp);
                if (!$ok || !@rename($tmp, $path)) {
                    @unlink($tmp);
                }
            }
        } catch (Throwable $e) {
            // Diagnostic logging must never disrupt core requests.
        }
    }

    /**
     * @return array<int, array{ts: int, op: string, cid: int, msg: string}>
     */
    public static function all(): array
    {
        try {
            return self::readEntries(self::logFilePath());
        } catch (Throwable $e) {
            return [];
        }
    }

    public static function clear(): void
    {
        try {
            $path = self::logFilePath();
            if (is_file($path) && !is_link($path)) {
                @unlink($path);
            }
        } catch (Throwable $e) {
            // Ignore cleanup failure.
        }
    }

    public static function redact(string $message): string
    {
        $clean = TextHelper::collapseWhitespace(TextHelper::cleanUtf8($message));
        $patterns = [
            '/Bearer\s+[A-Za-z0-9._~+\/=\-]{8,}/i' => 'Bearer [REDACTED]',
            '/\bsk-[A-Za-z0-9_\-]{8,}\b/i' => '[REDACTED_KEY]',
            '/\bAIza[0-9A-Za-z\-_]{20,}\b/' => '[REDACTED_KEY]',
            '/\bxox[baprs]-[0-9A-Za-z\-]{10,}\b/' => '[REDACTED_KEY]',
            '/\bgh[pousr]_[A-Za-z0-9]{20,}\b/' => '[REDACTED_KEY]',
            '/\bAKIA[0-9A-Z]{16}\b/' => '[REDACTED_KEY]',
            '/(api[_-]?key|token|password|secret)\s*([:=])\s*([^\s,&;"\']+)/i' => '$1$2[REDACTED]'
        ];
        foreach ($patterns as $regex => $replacement) {
            $next = preg_replace($regex, $replacement, $clean);
            if (is_string($next)) {
                $clean = $next;
            }
        }

        return TextHelper::substr($clean, 0, self::MAX_MESSAGE_LEN);
    }

    /**
     * @return array<int, array{ts: int, op: string, cid: int, msg: string}>
     */
    private static function readEntries(string $path): array
    {
        if (!is_file($path)) {
            return [];
        }
        $raw = @file_get_contents($path);
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }
        $out = [];
        foreach ($decoded as $item) {
            if (!is_array($item)) {
                continue;
            }
            $out[] = [
                'ts' => isset($item['ts']) ? (int) $item['ts'] : 0,
                'op' => isset($item['op']) ? (string) $item['op'] : 'general',
                'cid' => isset($item['cid']) ? (int) $item['cid'] : 0,
                'msg' => isset($item['msg']) ? (string) $item['msg'] : ''
            ];
        }

        return $out;
    }

    private static function logFilePath(): string
    {
        $root = defined('__TYPECHO_ROOT_DIR__') ? (string) constant('__TYPECHO_ROOT_DIR__') : '';
        $hash = hash('sha256', $root . '|seokit-diag-v1');

        return rtrim(sys_get_temp_dir(), '/\\') . '/seokit-diag-' . substr($hash, 0, 16) . '.json';
    }
}
