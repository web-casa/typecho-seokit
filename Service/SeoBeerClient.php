<?php

declare(strict_types=1);

namespace TypechoPlugin\SEOKit\Service;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * Manual, admin-only client for SEO.Beer's anonymous read-only public intelligence JSON APIs.
 * ZERO automatic/background requests: fetchLatestIntel() runs exclusively on explicit admin POST.
 */
final class SeoBeerClient
{
    public const API_ALGO_UPDATES = 'https://seo.beer/api/v1/algo-updates?lang=zh';
    public const API_CRAWLERS = 'https://seo.beer/api/v1/crawlers?lang=zh';
    public const API_DOCS_CHANGES = 'https://seo.beer/api/v1/docs-watch/changes?lang=zh&severity=new_rule';

    public const CACHE_NS = 'seobeer_intel';
    public const CACHE_KEY = 'latest';
    public const CACHE_TTL_SECONDS = 604800; // 7 days
    public const COOLDOWN_NS = 'seobeer_cooldown';
    public const COOLDOWN_KEY = 'lock';
    public const COOLDOWN_SECONDS = 10;
    public const MAX_RESPONSE_BYTES = 524288; // 512 KiB

    /**
     * Read cached manual snapshot only. Never triggers network requests.
     *
     * @return array<string, mixed>|null
     */
    public static function getCachedIntel(): ?array
    {
        $raw = PublicCache::get(self::CACHE_NS, self::CACHE_KEY, self::CACHE_TTL_SECONDS, true);
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) && isset($decoded['fetchedAt']) ? $decoded : null;
    }

    /**
     * Fetch latest public SEO/GEO intelligence from SEO.Beer (administrator POST action only).
     *
     * @return array{ok: bool, error: string, data: array<string, mixed>|null, partialErrors: array<int, string>}
     */
    public static function fetchLatestIntel(?int $now = null): array
    {
        $now = $now ?? time();
        $headers = ['Accept: application/json'];
        $partialErrors = [];
        $algoJson = [];
        $crawlersJson = [];
        $docsJson = [];
        $successCount = 0;

        $rAlgo = SafeHttpClient::get(self::API_ALGO_UPDATES, $headers, 5, true, self::MAX_RESPONSE_BYTES);
        if ($rAlgo['ok']) {
            $d = json_decode($rAlgo['body'], true);
            if (is_array($d) && isset($d['updates']) && is_array($d['updates'])) {
                $algoJson = $d;
                $successCount++;
            } else {
                $partialErrors[] = '算法更新接口返回数据结构异常';
            }
        } else {
            $partialErrors[] = '算法更新接口请求失败：' . $rAlgo['error'];
        }

        $rCrawlers = SafeHttpClient::get(self::API_CRAWLERS, $headers, 5, true, self::MAX_RESPONSE_BYTES);
        if ($rCrawlers['ok']) {
            $d = json_decode($rCrawlers['body'], true);
            if (is_array($d) && isset($d['crawlers']) && is_array($d['crawlers'])) {
                $crawlersJson = $d;
                $successCount++;
            } else {
                $partialErrors[] = '爬虫矩阵接口返回数据结构异常';
            }
        } else {
            $partialErrors[] = '爬虫矩阵接口请求失败：' . $rCrawlers['error'];
        }

        $rDocs = SafeHttpClient::get(self::API_DOCS_CHANGES, $headers, 5, true, self::MAX_RESPONSE_BYTES);
        if ($rDocs['ok']) {
            $d = json_decode($rDocs['body'], true);
            if (is_array($d) && isset($d['changes']) && is_array($d['changes'])) {
                $docsJson = $d;
                $successCount++;
            } else {
                $partialErrors[] = '官方文档变更接口返回数据结构异常';
            }
        } else {
            $partialErrors[] = '官方文档变更接口请求失败：' . $rDocs['error'];
        }

        if ($successCount === 0) {
            $summary = implode('；', $partialErrors);
            DiagnosticLogger::record('seobeer_intel', $summary);

            return [
                'ok' => false,
                'error' => $summary !== '' ? $summary : 'SEO.Beer 公开接口暂时不可达。',
                'data' => null,
                'partialErrors' => $partialErrors
            ];
        }

        $parsed = self::parseIntelPayloads($algoJson, $crawlersJson, $docsJson, $now);
        // Preserve previous cached slices for any endpoint that failed on this partial refresh.
        $prev = self::getCachedIntel();
        if (is_array($prev)) {
            if ($algoJson === [] && (bool) ($prev['hasAlgoData'] ?? false)) {
                $parsed['hasAlgoData'] = true;
                $parsed['activeAlerts'] = is_array($prev['activeAlerts'] ?? null) ? $prev['activeAlerts'] : [];
                $parsed['recentUpdates'] = is_array($prev['recentUpdates'] ?? null) ? $prev['recentUpdates'] : [];
            }
            if ($crawlersJson === [] && (bool) ($prev['hasCrawlerData'] ?? false)) {
                $parsed['hasCrawlerData'] = true;
                if (is_array($prev['crawlerAudit'] ?? null)) {
                    $parsed['crawlerAudit'] = $prev['crawlerAudit'];
                }
            }
            if ($docsJson === [] && (bool) ($prev['hasDocsData'] ?? false)) {
                $parsed['hasDocsData'] = true;
                $parsed['newRules'] = is_array($prev['newRules'] ?? null) ? $prev['newRules'] : [];
            }
        }
        $parsed['partialErrors'] = $partialErrors;
        $json = json_encode($parsed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (is_string($json)) {
            PublicCache::put(self::CACHE_NS, self::CACHE_KEY, $json, self::CACHE_TTL_SECONDS, true);
        }

        return [
            'ok' => true,
            'error' => '',
            'data' => $parsed,
            'partialErrors' => $partialErrors
        ];
    }

    /**
     * Pure offline parser & local crawler-matrix comparator (unit-testable with fixture JSON).
     *
     * @param array<string, mixed> $algoJson
     * @param array<string, mixed> $crawlersJson
     * @param array<string, mixed> $docsJson
     * @return array<string, mixed>
     */
    public static function parseIntelPayloads(
        array $algoJson,
        array $crawlersJson,
        array $docsJson,
        ?int $now = null
    ): array {
        $now = $now ?? time();

        $activeAlerts = [];
        $recentUpdates = [];
        $rawUpdates = isset($algoJson['updates']) && is_array($algoJson['updates']) ? $algoJson['updates'] : [];
        foreach ($rawUpdates as $item) {
            if (!is_array($item)) {
                continue;
            }
            $status = self::sanitizeText($item['status'] ?? '', 40);
            $title = self::sanitizeText($item['titleZh'] ?? $item['title'] ?? '', 160);
            if ($title === '') {
                continue;
            }
            $entry = [
                'vendor' => self::sanitizeText($item['vendor'] ?? '', 40),
                'updateType' => self::sanitizeText($item['updateType'] ?? '', 40),
                'status' => $status,
                'title' => $title,
                'summary' => self::sanitizeText($item['summaryZh'] ?? $item['summary'] ?? '', 320),
                'startedAt' => self::sanitizeText($item['startedAt'] ?? '', 40),
                'officialUrl' => self::sanitizeHttpsUrl($item['officialUrl'] ?? '')
            ];
            if (($status === 'rolling_out' || $status === 'announced') && count($activeAlerts) < 10) {
                $activeAlerts[] = $entry;
            }
            if (count($recentUpdates) < 5) {
                $recentUpdates[] = $entry;
            }
        }

        $knownTokens = [];
        $allLocal = array_merge(
            FallbackSitemapGenerator::AI_SEARCH_BOTS,
            FallbackSitemapGenerator::AI_TRAIN_BOTS,
            FallbackSitemapGenerator::AI_USER_FETCH_BOTS,
            ['Googlebot', 'Bingbot', 'Applebot', 'Baiduspider', 'Google-Agent']
        );
        foreach ($allLocal as $lt) {
            $knownTokens[strtolower($lt)] = true;
        }

        $remoteCount = 0;
        $newRemoteTokens = [];
        $rawCrawlers = isset($crawlersJson['crawlers']) && is_array($crawlersJson['crawlers'])
            ? $crawlersJson['crawlers']
            : [];
        foreach ($rawCrawlers as $c) {
            if (!is_array($c)) {
                continue;
            }
            $token = self::sanitizeText($c['token'] ?? '', 64);
            if ($token === '' || preg_match('/^[A-Za-z0-9._\-]{2,64}$/', $token) !== 1) {
                continue;
            }
            $remoteCount++;
            if (!isset($knownTokens[strtolower($token)]) && count($newRemoteTokens) < 20) {
                $newRemoteTokens[] = [
                    'token' => $token,
                    'vendor' => self::sanitizeText($c['vendor'] ?? '', 40),
                    'purpose' => self::sanitizeText($c['purpose'] ?? '', 40),
                    'respectsRobotsTxt' => ConfigManager::toFlag($c['respectsRobotsTxt'] ?? 0) === 1
                ];
            }
        }

        $newRules = [];
        $rawChanges = isset($docsJson['changes']) && is_array($docsJson['changes']) ? $docsJson['changes'] : [];
        foreach ($rawChanges as $ch) {
            if (!is_array($ch)) {
                continue;
            }
            $title = self::sanitizeText($ch['titleZh'] ?? $ch['title'] ?? '', 160);
            if ($title === '') {
                continue;
            }
            $newRules[] = [
                'vendor' => self::sanitizeText($ch['vendor'] ?? '', 40),
                'title' => $title,
                'summary' => self::sanitizeText($ch['summaryZh'] ?? $ch['summary'] ?? '', 280),
                'detectedAt' => self::sanitizeText($ch['detectedAt'] ?? '', 40),
                'targetUrl' => self::sanitizeHttpsUrl($ch['targetUrl'] ?? '')
            ];
            if (count($newRules) >= 5) {
                break;
            }
        }

        return [
            'fetchedAt' => $now,
            'hasAlgoData' => $rawUpdates !== [],
            'hasCrawlerData' => $rawCrawlers !== [],
            'hasDocsData' => $rawChanges !== [],
            'activeAlerts' => $activeAlerts,
            'recentUpdates' => $recentUpdates,
            'crawlerAudit' => [
                'remoteCount' => $remoteCount,
                'localCount' => count($knownTokens),
                'localSynced' => $remoteCount > 0 && $newRemoteTokens === [],
                'newRemoteTokens' => $newRemoteTokens
            ],
            'newRules' => $newRules
        ];
    }

    /**
     * @param mixed $value
     */
    private static function sanitizeText($value, int $maxLen): string
    {
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            return '';
        }

        return TextHelper::substr(TextHelper::collapseWhitespace(TextHelper::cleanUtf8((string) $value)), 0, $maxLen);
    }

    /**
     * Only permit strictly valid https:// URLs from external intelligence responses.
     *
     * @param mixed $value
     */
    private static function sanitizeHttpsUrl($value): string
    {
        if (!is_string($value)) {
            return '';
        }
        $clean = TextHelper::sanitizeUrl($value, false);
        if ($clean === '' || strpos(strtolower($clean), 'https://') !== 0) {
            return '';
        }

        return $clean;
    }
}
