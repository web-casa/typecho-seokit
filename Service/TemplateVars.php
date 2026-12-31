<?php

declare(strict_types=1);

namespace TypechoPlugin\SEOKit\Service;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * Search Appearance template variable engine.
 * Supports: %%title%%, %%sitename%%, %%sitedesc%%, %%sep%%, %%category%%, %%tag%%,
 * %%excerpt%%, %%author%%, %%date%%, %%modified%%, %%page%%, %%currentyear%%.
 */
final class TemplateVars
{
    /**
     * @param array<string, string|int> $vars
     */
    public static function render(string $template, array $vars): string
    {
        if (TextHelper::trim($template) === '') {
            return '';
        }

        $sep = isset($vars['sep']) ? TextHelper::trim((string) $vars['sep']) : '-';
        if ($sep === '') {
            $sep = '-';
        }

        $page = isset($vars['page']) ? (int) $vars['page'] : 1;
        $pageLabel = $page > 1 ? sprintf('第 %d 页', $page) : '';

        $rawYear = isset($vars['current_year']) ? TextHelper::trim((string) $vars['current_year']) : '';
        $currentYear = $rawYear !== '' ? $rawYear : sprintf('%d', (int) gmdate('Y'));

        $replacements = [
            '%%title%%' => TextHelper::trim((string) ($vars['title'] ?? '')),
            '%%sitename%%' => TextHelper::trim((string) ($vars['sitename'] ?? '')),
            '%%sitedesc%%' => TextHelper::trim((string) ($vars['sitedesc'] ?? '')),
            '%%sep%%' => $sep,
            '%%category%%' => TextHelper::trim((string) ($vars['category'] ?? '')),
            '%%tag%%' => TextHelper::trim((string) ($vars['tag'] ?? '')),
            '%%excerpt%%' => TextHelper::trim((string) ($vars['excerpt'] ?? '')),
            '%%author%%' => TextHelper::trim((string) ($vars['author'] ?? '')),
            '%%date%%' => TextHelper::trim((string) ($vars['date'] ?? '')),
            '%%modified%%' => TextHelper::trim((string) ($vars['modified'] ?? '')),
            '%%page%%' => $pageLabel,
            '%%currentyear%%' => $currentYear
        ];

        $rendered = strtr($template, $replacements);
        $rendered = TextHelper::collapseWhitespace($rendered);

        // Collapse orphan separators when a variable (e.g. %%sitedesc%% or %%category%%) resolves empty.
        $quotedSep = preg_quote($sep, '/');
        $rendered = (string) preg_replace('/(?:\s*' . $quotedSep . '\s*){2,}/u', ' ' . $sep . ' ', $rendered);
        $rendered = (string) preg_replace('/^' . $quotedSep . '\s*/u', '', $rendered);
        $rendered = (string) preg_replace('/\s*' . $quotedSep . '\s*$/u', '', $rendered);

        return TextHelper::collapseWhitespace($rendered);
    }

    /**
     * @return array<int, array{token: string, label: string}>
     */
    public static function availableTokens(): array
    {
        return [
            ['token' => '%%title%%', 'label' => '标题'],
            ['token' => '%%sep%%', 'label' => '分隔符'],
            ['token' => '%%sitename%%', 'label' => '站点名'],
            ['token' => '%%sitedesc%%', 'label' => '副标题'],
            ['token' => '%%category%%', 'label' => '分类'],
            ['token' => '%%page%%', 'label' => '页码'],
            ['token' => '%%currentyear%%', 'label' => '年份']
        ];
    }
}
