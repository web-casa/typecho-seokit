<?php

declare(strict_types=1);

namespace TypechoPlugin\SEOKit\Service;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * SSRF-hardened HTTPS client compatible with PHP 7.4-8.6 (never calls curl_close()).
 * Used for IndexNow, Baidu Push, and optional admin-configured AI draft endpoints.
 */
final class SafeHttpClient
{
    public const MAX_RESPONSE_BYTES = 65536;
    public const DEFAULT_TIMEOUT_SEC = 10;

    /**
     * Validate URL scheme, reject userinfo/localhost/private/reserved IPs,
     * and return resolved public IPs for DNS pinning.
     *
     * @return array{ok: bool, error: string, host: string, port: int, ips: array<int, string>}
     */
    public static function validateTargetUrl(string $url, bool $httpsOnly = true): array
    {
        $clean = TextHelper::sanitizeUrl($url, false);
        if ($clean === '') {
            return [
                'ok' => false,
                'error' => '目标 URL 格式无效或包含非法字符。',
                'host' => '',
                'port' => 0,
                'ips' => []
            ];
        }

        $parts = parse_url($clean);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return ['ok' => false, 'error' => '目标 URL 缺少协议或主机名。', 'host' => '', 'port' => 0, 'ips' => []];
        }

        $scheme = strtolower((string) $parts['scheme']);
        if ($httpsOnly && $scheme !== 'https') {
            return ['ok' => false, 'error' => '仅允许 HTTPS 协议端点。', 'host' => '', 'port' => 0, 'ips' => []];
        }
        if (!$httpsOnly && $scheme !== 'https' && $scheme !== 'http') {
            return ['ok' => false, 'error' => '仅允许 HTTP/HTTPS 协议端点。', 'host' => '', 'port' => 0, 'ips' => []];
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return ['ok' => false, 'error' => '禁止在 URL 中携带用户信息。', 'host' => '', 'port' => 0, 'ips' => []];
        }

        $rawHost = trim((string) $parts['host'], '[]');
        if ($rawHost !== '' && substr($rawHost, -1) === '.') {
            return ['ok' => false, 'error' => '禁止使用带尾点的非规范主机名。', 'host' => '', 'port' => 0, 'ips' => []];
        }
        $host = strtolower($rawHost);
        if ($host === '' || $host === 'localhost' || substr($host, -10) === '.localhost') {
            return ['ok' => false, 'error' => '禁止访问本地或保留域名。', 'host' => '', 'port' => 0, 'ips' => []];
        }
        if (preg_match('/^[\x20-\x7E]+$/', $host) !== 1) {
            return ['ok' => false, 'error' => '禁止使用非 ASCII 主机名。', 'host' => '', 'port' => 0, 'ips' => []];
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);
        if ($port <= 0 || $port > 65535) {
            return ['ok' => false, 'error' => '目标端口无效。', 'host' => '', 'port' => 0, 'ips' => []];
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if (!self::isPublicIp($host)) {
                return [
                    'ok' => false,
                    'error' => '禁止访问私网或保留 IP 地址。',
                    'host' => '',
                    'port' => 0,
                    'ips' => []
                ];
            }

            return ['ok' => true, 'error' => '', 'host' => $host, 'port' => $port, 'ips' => [$host]];
        }

        // Reject decimal/hex/octal obfuscated IPv4 literals.
        if (preg_match('/^(0x[0-9a-f]+|\d+)$/i', $host) === 1) {
            return ['ok' => false, 'error' => '禁止使用非规范 IP 字面量。', 'host' => '', 'port' => 0, 'ips' => []];
        }

        $ips = self::resolveHostIps($host);
        if ($ips === []) {
            return ['ok' => false, 'error' => '无法解析目标域名 IP。', 'host' => '', 'port' => 0, 'ips' => []];
        }

        foreach ($ips as $ip) {
            if (!self::isPublicIp($ip)) {
                return [
                    'ok' => false,
                    'error' => '目标域名解析到了私网或保留 IP 地址，已拦截。',
                    'host' => '',
                    'port' => 0,
                    'ips' => []
                ];
            }
        }

        return ['ok' => true, 'error' => '', 'host' => $host, 'port' => $port, 'ips' => $ips];
    }

    /**
     * Check whether an IPv4/IPv6 literal is strictly globally routable.
     */
    public static function isPublicIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        $packed = @inet_pton($ip);
        if (!is_string($packed)) {
            return false;
        }

        if (strlen($packed) === 4) {
            $num = unpack('N', $packed);
            if (!is_array($num) || !isset($num[1])) {
                return false;
            }
            $u32 = (int) $num[1];
            // Additional blocks: 0.0.0.0/8, 100.64.0.0/10 (CGNAT), 127.0.0.0/8, 169.254.0.0/16
            if (($u32 & 0xFF000000) === 0x00000000) {
                return false;
            }
            if (($u32 & 0xFFC00000) === 0x64400000) {
                return false;
            }
            if (($u32 & 0xFF000000) === 0x7F000000) {
                return false;
            }
            if (($u32 & 0xFFFF0000) === 0xA9FE0000) {
                return false;
            }

            return true;
        }

        if (strlen($packed) === 16) {
            $hex = bin2hex($packed);
            // Block loopback ::1, unspecified ::, IPv4-mapped ::ffff:0:0/96, NAT64 64:ff9b::/96,
            // Teredo 2001:0000::/32, 6to4 2002::/16, ULA fc00::/7, link-local fe80::/10.
            if ($hex === str_repeat('0', 32) || $hex === str_repeat('0', 31) . '1') {
                return false;
            }
            if (strpos($hex, '00000000000000000000ffff') === 0) {
                return false;
            }
            if (strpos($hex, '0064ff9b') === 0 || strpos($hex, '20010000') === 0 || strpos($hex, '2002') === 0) {
                return false;
            }
            $firstByte = ord($packed[0]);
            $secondByte = ord($packed[1]);
            if (($firstByte & 0xFE) === 0xFC) {
                return false;
            }
            if ($firstByte === 0xFE && ($secondByte & 0xC0) === 0x80) {
                return false;
            }

            return true;
        }

        return false;
    }

    /**
     * Send an SSRF-guarded GET request (reuses DNS pinning, primary-IP check, no redirects, gzip decode, size cap).
     *
     * @param array<int, string> $headers
     * @return array{ok: bool, status: int, body: string, error: string}
     */
    public static function get(
        string $url,
        array $headers = [],
        int $timeoutSec = self::DEFAULT_TIMEOUT_SEC,
        bool $httpsOnly = true,
        int $maxBytes = self::MAX_RESPONSE_BYTES
    ): array {
        return self::request('GET', $url, '', $headers, $timeoutSec, $httpsOnly, $maxBytes);
    }

    /**
     * Send an SSRF-guarded POST request.
     *
     * @param array<int, string> $headers
     * @return array{ok: bool, status: int, body: string, error: string}
     */
    public static function post(
        string $url,
        string $body,
        array $headers = [],
        int $timeoutSec = self::DEFAULT_TIMEOUT_SEC,
        bool $httpsOnly = true,
        int $maxBytes = self::MAX_RESPONSE_BYTES
    ): array {
        return self::request('POST', $url, $body, $headers, $timeoutSec, $httpsOnly, $maxBytes);
    }

    /**
     * @param array<int, string> $headers
     * @return array{ok: bool, status: int, body: string, error: string}
     */
    private static function request(
        string $method,
        string $url,
        string $body,
        array $headers,
        int $timeoutSec,
        bool $httpsOnly,
        int $maxBytes
    ): array {
        if (!function_exists('curl_init')) {
            return ['ok' => false, 'status' => 0, 'body' => '', 'error' => '服务器未启用 cURL 扩展。'];
        }

        $cleanUrl = TextHelper::sanitizeUrl($url, false);
        $check = self::validateTargetUrl($cleanUrl, $httpsOnly);
        if (!$check['ok']) {
            return ['ok' => false, 'status' => 0, 'body' => '', 'error' => $check['error']];
        }

        $formattedIps = [];
        foreach ($check['ips'] as $resolvedIp) {
            $formattedIps[] = strpos($resolvedIp, ':') !== false ? '[' . $resolvedIp . ']' : $resolvedIp;
        }
        $resolveEntry = $check['host'] . ':' . $check['port'] . ':' . implode(',', $formattedIps);

        $ch = curl_init();
        if ($ch === false) {
            return ['ok' => false, 'status' => 0, 'body' => '', 'error' => '无法初始化 cURL。'];
        }

        $responseBody = '';
        $overflow = false;
        $protocols = $httpsOnly ? CURLPROTO_HTTPS : CURLPROTO_HTTP | CURLPROTO_HTTPS;

        /** @var array<int, mixed> $opts */
        $opts = [
            CURLOPT_URL => $cleanUrl,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_CONNECTTIMEOUT => min(8, max(2, $timeoutSec)),
            CURLOPT_TIMEOUT => max(3, min(20, $timeoutSec)),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FRESH_CONNECT => true,
            CURLOPT_FORBID_REUSE => true,
            CURLOPT_ENCODING => '',
            CURLOPT_USERAGENT => 'SEOKit-Typecho/' . ConfigManager::VERSION,
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (
                &$responseBody,
                &$overflow,
                $maxBytes
            ): int {
                $len = strlen($chunk);
                if ((strlen($responseBody) + $len) > $maxBytes) {
                    $overflow = true;

                    return 0;
                }
                $responseBody .= $chunk;

                return $len;
            }
        ];

        if ($method === 'POST') {
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = $body;
        } else {
            $opts[CURLOPT_HTTPGET] = true;
        }

        if (defined('CURLOPT_PROTOCOLS')) {
            $opts[CURLOPT_PROTOCOLS] = $protocols;
        }
        if (filter_var($check['host'], FILTER_VALIDATE_IP) === false && defined('CURLOPT_RESOLVE')) {
            $opts[CURLOPT_RESOLVE] = [$resolveEntry];
        }

        curl_setopt_array($ch, $opts);
        $execOk = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $primaryIp = curl_getinfo($ch, CURLINFO_PRIMARY_IP);
        $curlErrno = curl_errno($ch);
        // Never call curl_close() (deprecated in PHP 8.5+).
        unset($ch);

        if (is_string($primaryIp) && $primaryIp !== '' && !in_array($primaryIp, $check['ips'], true)) {
            return [
                'ok' => false,
                'status' => 0,
                'body' => '',
                'error' => '连接目标 IP 与预校验结果不一致，已丢弃响应。'
            ];
        }
        if ($overflow) {
            return ['ok' => false, 'status' => $status, 'body' => '', 'error' => '上游响应体超出安全上限。'];
        }
        if ($execOk === false || $curlErrno !== 0) {
            return ['ok' => false, 'status' => $status, 'body' => '', 'error' => '网络请求失败或超时。'];
        }

        return [
            'ok' => $status >= 200 && $status < 300,
            'status' => $status,
            'body' => $responseBody,
            'error' => $status >= 200 && $status < 300 ? '' : sprintf('上游接口返回 HTTP %d。', $status)
        ];
    }

    /**
     * @return array<int, string>
     */
    private static function resolveHostIps(string $host): array
    {
        $ips = [];
        if (function_exists('dns_get_record')) {
            $records = @dns_get_record($host, DNS_A | DNS_AAAA);
            if (is_array($records)) {
                foreach ($records as $record) {
                    if (isset($record['ip']) && is_string($record['ip'])) {
                        $ips[$record['ip']] = $record['ip'];
                    } elseif (isset($record['ipv6']) && is_string($record['ipv6'])) {
                        $ips[$record['ipv6']] = $record['ipv6'];
                    }
                }
            }
        }
        if ($ips === []) {
            $fallback = @gethostbynamel($host);
            if (is_array($fallback)) {
                foreach ($fallback as $ip) {
                    $ips[$ip] = $ip;
                }
            }
        }

        return array_values($ips);
    }
}
