<?php

declare(strict_types=1);

namespace TypechoPlugin\SEOKit;

use Typecho\Db;
use Typecho\Widget;
use TypechoPlugin\SEOKit\Service\ConfigManager;
use TypechoPlugin\SEOKit\Service\FallbackSitemapGenerator;
use TypechoPlugin\SEOKit\Service\LlmsTxtGenerator;
use TypechoPlugin\SEOKit\Service\PublicCache;
use Widget\ActionInterface;
use Widget\Options;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * Public read-only endpoints served by SEOKit:
 * - /llms.txt (enabled by default, cached with ETag/304)
 * - /seokit-md/[cid].md (optional, default OFF, zero-trust public eligibility checks)
 * - /sitemap.xml & /sitemap-seokit-[page].xml, /robots.txt, /<key>.txt (optional fallbacks, default OFF)
 */
final class PublicAction extends Widget implements ActionInterface
{
    public function action(): void
    {
        $this->llms();
    }

    public function llms(): void
    {
        $config = ConfigManager::load();
        if ((int) $config['enableLlmsTxt'] !== 1) {
            $this->emit(404, 'text/plain', 'Not Found');

            return;
        }

        $db = Db::get();
        $options = Options::alloc();
        $fp = PublicCache::buildFingerprint($db, $config, 'llms');
        $body = PublicCache::remember('llms', $fp, 3600, static function () use ($db, $options, $config): string {
            return LlmsTxtGenerator::generateLlmsTxt($db, $options, $config);
        });
        if ($body === '') {
            $this->emit(503, 'text/plain', 'Site URL is not configured.');

            return;
        }

        $this->emit(200, 'text/plain', $body, ['Cache-Control: public, max-age=3600'], true);
    }

    public function markdown(): void
    {
        $config = ConfigManager::load();
        if ((int) $config['enableMarkdownDelivery'] !== 1) {
            $this->emit(404, 'text/plain', 'Not Found');

            return;
        }

        $rawCid = $this->request->get('cid');
        $cid = is_numeric($rawCid) ? (int) $rawCid : 0;
        if ($cid <= 0) {
            $this->emit(404, 'text/plain', 'Not Found');

            return;
        }

        $md = LlmsTxtGenerator::getCachedSingleMarkdown(Db::get(), Options::alloc(), $config, $cid);
        if ($md === null) {
            $this->emit(404, 'text/plain', 'Not Found');

            return;
        }

        $this->emit(
            200,
            'text/markdown',
            $md,
            [
                'Cache-Control: public, max-age=0, must-revalidate',
                'Vary: Accept',
                'X-Robots-Tag: noindex, follow',
                'X-Content-Type-Options: nosniff'
            ],
            true
        );
    }

    public function sitemap(): void
    {
        $config = ConfigManager::load();
        if ((int) $config['enableFallbackSitemap'] !== 1) {
            $this->emit(404, 'text/plain', 'Not Found');

            return;
        }

        $db = Db::get();
        $options = Options::alloc();
        $fp = PublicCache::buildFingerprint($db, $config, 'sitemap_index');
        $xml = PublicCache::remember('sitemap', $fp, 1800, static function () use ($db, $options): string {
            return FallbackSitemapGenerator::generateSitemapXml($db, $options);
        });
        if ($xml === '') {
            $this->emit(503, 'text/plain', 'Site URL is not configured.');

            return;
        }

        $this->emit(200, 'application/xml', $xml, ['Cache-Control: public, max-age=1800'], true);
    }

    public function sitemapPage(): void
    {
        $config = ConfigManager::load();
        if ((int) $config['enableFallbackSitemap'] !== 1) {
            $this->emit(404, 'text/plain', 'Not Found');

            return;
        }

        $rawPage = $this->request->get('page');
        $page = is_numeric($rawPage) ? (int) $rawPage : 0;
        if ($page < 1) {
            $this->emit(404, 'text/plain', 'Not Found');

            return;
        }

        $db = Db::get();
        $options = Options::alloc();
        $fp = PublicCache::buildFingerprint($db, $config, 'sitemap_p_' . (string) $page);
        $xml = PublicCache::remember('sitemap_p', $fp, 1800, static function () use ($db, $options, $page): string {
            $res = FallbackSitemapGenerator::generateSitemapPageXml($db, $options, $page);

            return $res ?? '';
        });
        if ($xml === '') {
            $this->emit(404, 'text/plain', 'Not Found');

            return;
        }

        $this->emit(200, 'application/xml', $xml, ['Cache-Control: public, max-age=1800'], true);
    }

    public function robots(): void
    {
        $config = ConfigManager::load();
        if ((int) $config['enableRobotsRoute'] !== 1) {
            $this->emit(404, 'text/plain', 'Not Found');

            return;
        }

        $db = Db::get();
        $options = Options::alloc();
        $fp = PublicCache::buildFingerprint($db, $config, 'robots');
        $txt = PublicCache::remember('robots', $fp, 3600, static function () use ($db, $options, $config): string {
            return FallbackSitemapGenerator::generateRobotsTxt($db, $options, $config);
        });
        $this->emit(200, 'text/plain', $txt, ['Cache-Control: public, max-age=3600'], true);
    }

    public function indexnowKey(): void
    {
        $config = ConfigManager::load();
        $key = (string) ($config['indexNowKey'] ?? '');
        if ((int) $config['enableIndexNow'] !== 1 || preg_match('/^[a-f0-9]{32}$/', $key) !== 1) {
            $this->emit(404, 'text/plain', 'Not Found');

            return;
        }

        $this->emit(200, 'text/plain', $key, ['Cache-Control: public, max-age=86400'], true);
    }

    /**
     * @param array<int, string> $extraHeaders
     */
    private function emit(
        int $status,
        string $contentType,
        string $body,
        array $extraHeaders = [],
        bool $enableEtag = false
    ): void {
        if ($status === 200 && $enableEtag) {
            $etag = PublicCache::computeEtag($body);
            $extraHeaders[] = 'ETag: ' . $etag;
            $ifNoneMatch = isset($_SERVER['HTTP_IF_NONE_MATCH']) ? (string) $_SERVER['HTTP_IF_NONE_MATCH'] : '';
            if ($ifNoneMatch !== '' && PublicCache::matchesIfNoneMatch($etag, $ifNoneMatch)) {
                if (PHP_SAPI !== 'cli') {
                    while (($lvl = ob_get_level()) > 0 && @ob_end_clean() && ob_get_level() < $lvl) {
                        // Drain buffers before emitting 304.
                    }
                    if (!headers_sent()) {
                        header('HTTP/1.1 304 Not Modified', true, 304);
                        header('Status: 304 Not Modified', true, 304);
                        foreach ($extraHeaders as $h) {
                            header($h, true);
                        }
                        http_response_code(304);
                    }
                    exit;
                }
                $this->response->setHeader('ETag', $etag);
                $this->response->setStatus(304)->throwContent('', 'text/plain');

                return;
            }
        }

        if (PHP_SAPI !== 'cli') {
            if (ob_get_level() > 0) {
                @ob_clean();
            }
            if (!headers_sent()) {
                @header_remove('Pragma');
                header('Content-Type: ' . $contentType . '; charset=UTF-8', true);
                foreach ($extraHeaders as $h) {
                    header($h, true);
                }
            }
        } else {
            foreach ($extraHeaders as $h) {
                $parts = explode(':', $h, 2);
                if (count($parts) === 2) {
                    $this->response->setHeader(trim($parts[0], " \t"), trim($parts[1], " \t"));
                }
            }
        }

        $this->response->setStatus($status)->setCharset('UTF-8')->throwContent($body, $contentType);
    }
}
