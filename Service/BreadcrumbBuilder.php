<?php

declare(strict_types=1);

namespace TypechoPlugin\SEOKit\Service;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * Builds semantic Breadcrumb trail data & accessible HTML markup.
 */
final class BreadcrumbBuilder
{
    /**
     * @param array<int, array{name: string, url: string}> $items
     */
    public static function renderHtml(array $items, string $separator = '›'): string
    {
        if (count($items) < 2) {
            return '';
        }

        $sep = TextHelper::escHtml(TextHelper::trim($separator) !== '' ? TextHelper::trim($separator) : '›');
        $parts = [];
        $total = count($items);
        $index = 0;

        foreach ($items as $item) {
            $index++;
            $name = TextHelper::escHtml(TextHelper::trim((string) $item['name']));
            if ($name === '') {
                continue;
            }
            $isLast = $index === $total;
            $url = TextHelper::sanitizeUrl((string) $item['url'], true);

            if (!$isLast && $url !== '') {
                $parts[] =
                    '<li class="seokit-breadcrumb-item"><a href="'
                    . TextHelper::escHtml($url)
                    . '">'
                    . $name
                    . '</a></li>';
            } else {
                $parts[] = '<li class="seokit-breadcrumb-item" aria-current="page"><span>' . $name . '</span></li>';
            }
        }

        if (count($parts) < 2) {
            return '';
        }

        $glue = '<li class="seokit-breadcrumb-sep" aria-hidden="true">' . $sep . '</li>';

        return (
            '<nav class="seokit-breadcrumb" aria-label="面包屑导航">'
            . '<ol class="seokit-breadcrumb-list">'
            . implode($glue, $parts)
            . '</ol></nav>'
        );
    }

    /**
     * Minimal default horizontal flex stylesheet so themes without custom breadcrumb CSS
     * render a clean single-row trail instead of a vertical numbered <ol>.
     */
    public static function renderStyleTag(): string
    {
        return (
            '<style id="seokit-breadcrumb-css">'
            . '.seokit-breadcrumb{margin:0 0 14px;font-size:13px;line-height:1.5;color:#64748b}'
            . '.seokit-breadcrumb-list{display:flex;flex-wrap:wrap;align-items:center;gap:6px;list-style:none;margin:0;padding:0}'
            . '.seokit-breadcrumb-item,.seokit-breadcrumb-sep{margin:0;padding:0;list-style:none}'
            . '.seokit-breadcrumb-item a{color:inherit;text-decoration:none}'
            . '.seokit-breadcrumb-item a:hover{text-decoration:underline}'
            . '.seokit-breadcrumb-sep{opacity:.6;user-select:none}'
            . '</style>'
        );
    }
}
