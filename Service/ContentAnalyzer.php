<?php

declare(strict_types=1);

namespace TypechoPlugin\SEOKit\Service;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * Bilingual CJK + English SEO, Readability, and GEO Citability analyzer.
 * Mirrors the client-side rules in assets/editor.js so server-persisted scores match live editor badges.
 */
final class ContentAnalyzer
{
    private const TRANSITION_WORDS_ZH = [
        '因此',
        '所以',
        '然而',
        '但是',
        '此外',
        '另外',
        '而且',
        '同时',
        '例如',
        '比如',
        '譬如',
        '换言之',
        '也就是说',
        '具体来说',
        '综上所述',
        '总之',
        '总结',
        '首先',
        '其次',
        '最后',
        '第一',
        '第二',
        '相比之下',
        '相反',
        '尽管',
        '虽然',
        '因为',
        '由于',
        '从而',
        '进而',
        '值得注意的是',
        '事实上',
        '实际上',
        '尤其是',
        '特别是'
    ];

    private const TRANSITION_WORDS_EN = [
        'however',
        'therefore',
        'moreover',
        'furthermore',
        'additionally',
        'for example',
        'for instance',
        'in contrast',
        'consequently',
        'meanwhile',
        'otherwise',
        'specifically',
        'finally',
        'firstly',
        'secondly',
        'because',
        'although',
        'instead',
        'similarly'
    ];

    /**
     * @param array<string, mixed> $input
     * @return array{
     *   seoScore: int,
     *   readabilityScore: int,
     *   seoChecks: array<int, array{id: string, status: string, label: string, detail: string}>,
     *   readabilityChecks: array<int, array{id: string, status: string, label: string, detail: string}>,
     *   wordCount: int
     * }
     */
    public static function analyze(array $input): array
    {
        $title = TextHelper::collapseWhitespace((string) ($input['title'] ?? ''));
        $seoTitle = TextHelper::collapseWhitespace((string) ($input['seo_title'] ?? ''));
        $seoDesc = TextHelper::collapseWhitespace((string) ($input['seo_desc'] ?? ''));
        $slug = TextHelper::trim((string) ($input['slug'] ?? ''));
        $rawText = (string) ($input['text'] ?? '');
        $geoSummary = TextHelper::trim((string) ($input['geo_summary'] ?? ''));
        $geoTakeaways = TextHelper::trim((string) ($input['geo_takeaways'] ?? ''));
        $focusKw = TextHelper::strtolower(TextHelper::collapseWhitespace((string) ($input['focus_kw'] ?? '')));
        $isCornerstone = (int) ($input['is_cornerstone'] ?? 0) === 1;
        $siteUrl = rtrim((string) ($input['site_url'] ?? ''), '/');
        $kwConflicts = isset($input['kw_conflicts']) ? (int) $input['kw_conflicts'] : 0;

        $effectiveTitle = self::resolveEffectiveTitle($title, $seoTitle, $input);
        $plainText = TextHelper::markdownToPlainText($rawText);
        $plainLower = TextHelper::strtolower($plainText);
        $wordCount = TextHelper::countContentUnits($plainText);

        $seoChecks = [];

        // 1. Focus keyword presence
        if ($focusKw === '') {
            $seoChecks[] = self::check(
                'focus_kw',
                'warn',
                '未设置焦点关键词',
                '填写 1 个核心焦点关键词以开启完整关键词覆盖检查。'
            );
        } elseif (TextHelper::strlen($focusKw) > 40) {
            $seoChecks[] = self::check('focus_kw', 'warn', '焦点关键词偏长', '建议精简为 2-12 个字的核心主题词。');
        } else {
            $seoChecks[] = self::check('focus_kw', 'good', '已设置焦点关键词', sprintf('当前焦点词：%s', $focusKw));
        }

        // 2. Focus keyword uniqueness (cannibalization)
        if ($focusKw !== '') {
            if ($kwConflicts > 0) {
                $seoChecks[] = self::check(
                    'kw_unique',
                    'bad',
                    '存在关键词蚕食风险',
                    sprintf('站内已有 %d 篇其他公开内容使用相同的焦点关键词。', $kwConflicts)
                );
            } else {
                $seoChecks[] = self::check('kw_unique', 'good', '焦点关键词站内唯一', '未发现其他文章争抢相同焦点词。');
            }
        }

        // 3. SEO Title width & keyword
        $titlePx = TextHelper::estimateSerpPixelWidth($effectiveTitle, true);
        if ($effectiveTitle === '') {
            $seoChecks[] = self::check('title_len', 'bad', '缺少 SEO 标题', '请填写文章标题或自定义 SEO 标题。');
        } elseif ($titlePx < 220) {
            $seoChecks[] = self::check(
                'title_len',
                'warn',
                '标题宽度偏短',
                sprintf('当前估算宽度约 %dpx（推荐 280-580px）。', $titlePx)
            );
        } elseif ($titlePx > 600) {
            $seoChecks[] = self::check(
                'title_len',
                'warn',
                '标题可能被搜索结果截断',
                sprintf('当前估算宽度约 %dpx（桌面端建议 ≤ 600px）。', $titlePx)
            );
        } else {
            $seoChecks[] = self::check(
                'title_len',
                'good',
                '标题宽度理想',
                sprintf('当前估算宽度约 %dpx，完整展示于 SERP。', $titlePx)
            );
        }

        if ($focusKw !== '') {
            $inTitle = strpos(TextHelper::strtolower($effectiveTitle), $focusKw) !== false;
            $seoChecks[] = self::check(
                'kw_title',
                $inTitle ? 'good' : 'bad',
                $inTitle ? 'SEO 标题包含焦点词' : 'SEO 标题缺少焦点词',
                $inTitle ? '有助于提升搜索相关性与点击率。' : '建议将焦点关键词前置放入 SEO 标题中。'
            );
        }

        // 4. Meta description length & keyword
        $descPx = TextHelper::estimateSerpPixelWidth($seoDesc, false);
        if ($seoDesc === '') {
            $seoChecks[] = self::check(
                'desc_len',
                'warn',
                '未填写 Meta 描述',
                '留空将自动截取正文摘要；手写摘要通常能带来更高点击率。'
            );
        } elseif ($descPx < 360) {
            $seoChecks[] = self::check(
                'desc_len',
                'warn',
                'Meta 描述偏短',
                sprintf('当前估算约 %dpx（建议 520-920px）。', $descPx)
            );
        } elseif ($descPx > 960) {
            $seoChecks[] = self::check(
                'desc_len',
                'warn',
                'Meta 描述可能被截断',
                sprintf('当前估算约 %dpx（桌面端建议 ≤ 960px）。', $descPx)
            );
        } else {
            $seoChecks[] = self::check('desc_len', 'good', 'Meta 描述长度理想', sprintf('当前估算约 %dpx。', $descPx));
        }

        if ($focusKw !== '' && $seoDesc !== '') {
            $inDesc = strpos(TextHelper::strtolower($seoDesc), $focusKw) !== false;
            $seoChecks[] = self::check(
                'kw_desc',
                $inDesc ? 'good' : 'warn',
                $inDesc ? 'Meta 描述包含焦点词' : 'Meta 描述未包含焦点词',
                $inDesc ? '搜索引擎可能会加粗高亮匹配的关键词。' : '建议在摘要中自然融入一次焦点关键词。'
            );
        }

        // 5. Content length (stricter for cornerstone articles; thin-content guardrail)
        $minWords = $isCornerstone ? 800 : 350;
        if ($wordCount < 150) {
            $seoChecks[] = self::check(
                'word_count',
                'bad',
                '正文内容过短（薄内容风险）',
                sprintf('当前约 %d 字/词，低质量短页易陷入“已抓取未编入索引”。', $wordCount)
            );
        } elseif ($wordCount < $minWords) {
            $seoChecks[] = self::check(
                'word_count',
                'warn',
                '正文偏短',
                sprintf(
                    '当前约 %d 字/词（%s建议 ≥ %d 字/词）。',
                    $wordCount,
                    $isCornerstone ? '基石文章' : '常规文章',
                    $minWords
                )
            );
        } else {
            $seoChecks[] = self::check('word_count', 'good', '正文篇幅充足', sprintf('当前约 %d 字/词。', $wordCount));
        }

        // 6. Focus keyword in first paragraph, density, slug & headings
        if ($focusKw !== '') {
            $intro = TextHelper::strtolower(TextHelper::substr($plainText, 0, 160));
            $inIntro = strpos($intro, $focusKw) !== false;
            $seoChecks[] = self::check(
                'kw_intro',
                $inIntro ? 'good' : 'warn',
                $inIntro ? '首段前部出现焦点词' : '首段未出现焦点词',
                $inIntro ? '开篇点题，有利于读者与 AI 引擎快速识别主题。' : '建议在前 150 字内自然引入焦点词。'
            );

            $kwHits = substr_count($plainLower, $focusKw);
            $kwUnits = max(1, TextHelper::countContentUnits($focusKw));
            $density = $wordCount > 0 ? (($kwHits * $kwUnits) / $wordCount) * 100.0 : 0.0;
            if ($kwHits === 0) {
                $seoChecks[] = self::check('kw_density', 'bad', '正文未出现焦点词', '正文出现 0 次。');
            } elseif ($density > 3.5) {
                $seoChecks[] = self::check(
                    'kw_density',
                    'warn',
                    '关键词密度偏高（警惕堆砌）',
                    sprintf('出现 %d 次（约 %.2f%%），建议适当使用同义表达。', $kwHits, $density)
                );
            } elseif ($density < 0.4 && !($wordCount >= 600 && $kwHits >= 2)) {
                $seoChecks[] = self::check(
                    'kw_density',
                    'warn',
                    '关键词出现偏少',
                    sprintf('出现 %d 次（约 %.2f%%），建议自然融入主题词。', $kwHits, $density)
                );
            } else {
                $seoChecks[] = self::check(
                    'kw_density',
                    'good',
                    '关键词分布自然',
                    sprintf('出现 %d 次（约 %.2f%%）。', $kwHits, $density)
                );
            }

            if ($slug !== '') {
                $hasUnderscoreOrLong = strpos($slug, '_') !== false || TextHelper::strlen($slug) > 80;
                $slugHit = strpos(TextHelper::strtolower($slug), $focusKw) !== false;
                $kwHasCjk =
                    preg_match('/[\x{4E00}-\x{9FFF}\x{3400}-\x{4DBF}\x{3040}-\x{30FF}\x{AC00}-\x{D7AF}]/u', $focusKw)
                    === 1;
                $isCleanAsciiSlug =
                    TextHelper::strlen($slug) >= 3 && preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/i', $slug) === 1;
                if ($hasUnderscoreOrLong) {
                    $seoChecks[] = self::check(
                        'kw_slug',
                        'warn',
                        'URL 别名建议优化（优先使用连字符并控制长度）',
                        sprintf('当前别名：%s（Google 建议使用连字符“-”替代下划线“_”，且长度 ≤ 80）', $slug)
                    );
                } elseif ($slugHit || $kwHasCjk && $isCleanAsciiSlug) {
                    $seoChecks[] = self::check(
                        'kw_slug',
                        'good',
                        $slugHit ? 'URL 别名包含焦点词' : 'URL 别名规范（英文连字符语义别名）',
                        sprintf('当前别名：%s', $slug)
                    );
                } else {
                    $seoChecks[] = self::check(
                        'kw_slug',
                        'warn',
                        'URL 别名不含焦点词（中文关键词可使用英文语义别名）',
                        sprintf('当前别名：%s', $slug)
                    );
                }
            }
        }

        // 7. Image Alt attributes
        $images = self::extractImages($rawText);
        if ($images !== []) {
            $missingAlt = 0;
            foreach ($images as $alt) {
                if (TextHelper::trim($alt) === '') {
                    $missingAlt++;
                }
            }
            if ($missingAlt > 0) {
                $seoChecks[] = self::check(
                    'img_alt',
                    'warn',
                    '部分图片缺少 Alt 文本',
                    sprintf('共 %d 张图片，其中 %d 张未填写替代文本。', count($images), $missingAlt)
                );
            } else {
                $seoChecks[] = self::check(
                    'img_alt',
                    'good',
                    '所有图片均含 Alt 文本',
                    sprintf('共检测 %d 张图片。', count($images))
                );
            }
        } else {
            $seoChecks[] = self::check(
                'img_alt',
                'warn',
                '正文暂无配图',
                '添加说明性截图或图表有助于多模态呈现与阅读体验。'
            );
        }

        // 8. Internal & external links
        $linkStats = self::countLinks($rawText, $siteUrl);
        $seoChecks[] = self::check(
            'internal_links',
            $linkStats['internal'] > 0 ? 'good' : 'warn',
            $linkStats['internal'] > 0 ? '包含站内链接' : '缺少站内链接',
            $linkStats['internal'] > 0
                ? sprintf('检测约 %d 条站内链接。', $linkStats['internal'])
                : '建议链接到相关文章以强化主题集群与权重传递。'
        );
        $seoChecks[] = self::check(
            'external_links',
            $linkStats['external'] > 0 ? 'good' : 'warn',
            $linkStats['external'] > 0 ? '包含外部权威引用' : '缺少外部来源引用',
            $linkStats['external'] > 0
                ? sprintf('检测约 %d 条外部链接。', $linkStats['external'])
                : '引用官方文档或一手研究可增强 E-E-A-T 与可信度。'
        );

        // === Readability & GEO Citability Checks ===
        $readChecks = [];
        $bodyNoCode = (string) preg_replace('/```[\s\S]*?```/u', "\n", $rawText);
        if (strpos($bodyNoCode, '<!--markdown-->') === 0) {
            $bodyNoCode = substr($bodyNoCode, 15);
        }

        $headingsCount = preg_match_all('/^(?:[ \t]*#{2,4}[ \t]+\S|<h[2-4]\b[^>]*>)/imu', $bodyNoCode);
        $headingsCount = is_int($headingsCount) ? $headingsCount : 0;

        if ($wordCount >= 350 && $headingsCount === 0) {
            $readChecks[] = self::check(
                'subheadings',
                'bad',
                '缺少二级/三级小标题',
                '长文缺少 H2/H3 层级拆解，不利于扫读与 AI 提取答案块。'
            );
        } elseif ($wordCount >= 600 && ($wordCount / max(1, $headingsCount)) > 450) {
            $readChecks[] = self::check(
                'subheadings',
                'warn',
                '小标题分布偏稀',
                sprintf('共 %d 个 H2-H4 小标题，建议每 300-400 字设置一个层级锚点。', $headingsCount)
            );
        } else {
            $readChecks[] = self::check(
                'subheadings',
                'good',
                '标题层级结构清晰',
                sprintf('检测到 %d 个 H2-H4 小标题。', $headingsCount)
            );
        }

        // Paragraph wall-of-text check
        $paragraphs = self::extractParagraphs($bodyNoCode);
        $longParas = 0;
        foreach ($paragraphs as $para) {
            if (TextHelper::countContentUnits($para) > 160) {
                $longParas++;
            }
        }
        if ($longParas > 0) {
            $readChecks[] = self::check(
                'para_len',
                'warn',
                '存在过长段落',
                sprintf('有 %d 个段落超过 160 字/词，建议拆分为 2-4 句的短段落。', $longParas)
            );
        } elseif ($paragraphs !== []) {
            $readChecks[] = self::check('para_len', 'good', '段落长度舒适', '未检测到压抑的长文字墙。');
        }

        // Sentence length check (CJK + Latin punctuation)
        $sentences = self::extractSentences($plainText);
        $longSentences = 0;
        foreach ($sentences as $sent) {
            if (TextHelper::countContentUnits($sent) > 55) {
                $longSentences++;
            }
        }
        $sentRatio = $sentences !== [] ? ($longSentences / count($sentences)) * 100.0 : 0.0;
        if (count($sentences) >= 3 && $sentRatio > 25.0) {
            $readChecks[] = self::check(
                'sent_len',
                'warn',
                '超长句比例偏高',
                sprintf('约 %.0f%% 的句子超过 55 字/词，建议拆短提升可读性。', $sentRatio)
            );
        } elseif ($sentences !== []) {
            $readChecks[] = self::check(
                'sent_len',
                'good',
                '句子长短适中',
                sprintf('长句占比约 %.0f%%（≤ 25%%）。', $sentRatio)
            );
        }

        // Transition words ratio
        $transitionHits = 0;
        foreach ($sentences as $sent) {
            if (self::sentenceHasTransition($sent)) {
                $transitionHits++;
            }
        }
        $transRatio = $sentences !== [] ? ($transitionHits / count($sentences)) * 100.0 : 0.0;
        if (count($sentences) >= 4 && $transRatio < 15.0) {
            $readChecks[] = self::check(
                'transitions',
                'warn',
                '逻辑过渡词偏少',
                sprintf('约 %.0f%% 句子含逻辑衔接词（如“因此/此外/例如”），建议增强行文连贯性。', $transRatio)
            );
        } elseif (count($sentences) >= 4) {
            $readChecks[] = self::check(
                'transitions',
                'good',
                '逻辑连接自然',
                sprintf('约 %.0f%% 的句子包含过渡连接词。', $transRatio)
            );
        }

        // GEO: Front-loaded direct answer check (first ~160 chars)
        $firstPara = $paragraphs[0] ?? '';
        $firstParaUnits = TextHelper::countContentUnits($firstPara);
        if ($firstParaUnits >= 30 && $firstParaUnits <= 170) {
            $readChecks[] = self::check(
                'geo_lead',
                'good',
                'GEO：开篇信息密度良好',
                '首段长度适中，适合作为 AI 搜索摘要或独立引用块。'
            );
        } else {
            $readChecks[] = self::check(
                'geo_lead',
                'warn',
                'GEO：建议优化首段直答',
                '页面前 30% 区域贡献高比例 AI 引用，建议开篇 40-150 字直接给出核心结论或定义。'
            );
        }

        // GEO: Structured formatting (lists or tables)
        $hasListOrTable =
            preg_match('/^(?:[ \t]*(?:[-*+]|\d+\.)[ \t]+\S|[ \t]*\|.+\|)/mu', $bodyNoCode) === 1
            || preg_match('/<(?:ul|ol|table)\b/i', $bodyNoCode) === 1;
        $readChecks[] = self::check(
            'geo_struct',
            $hasListOrTable ? 'good' : 'warn',
            $hasListOrTable ? 'GEO：包含列表或对比表格' : 'GEO：缺少列表或对比表格',
            $hasListOrTable
                ? '结构化步骤与表格更易于搜索引擎和回答引擎提取要点。'
                : '建议用有序/无序列表或 Markdown 表格呈现对比与步骤。'
        );

        // GEO: Heuristic AI citability check (aligned strictly with assets/editor.js)
        $hasAnswerSignal = $geoSummary !== '' || $geoTakeaways !== '';
        if (!$hasAnswerSignal) {
            foreach ([
                '是指',
                '定义为',
                '核心结论',
                '总结来说',
                '简而言之',
                '一句话总结',
                '核心要点',
                '关键在于'
            ] as $cue) {
                if (strpos($plainText, $cue) !== false) {
                    $hasAnswerSignal = true;
                    break;
                }
            }
        }
        if (
            !$hasAnswerSignal
            && preg_match(
                '/(?:^|[^a-zA-Z])(?:is defined as|in summary|key takeaways?|tl;dr|in short|to summarize)(?![a-zA-Z])/i',
                $plainText
            ) === 1
        ) {
            $hasAnswerSignal = true;
        }
        $hasDataSignal =
            preg_match('/\d+(?:\.\d+)?\s*%/', $plainText) === 1
            || preg_match(
                '/(?:^|[^a-zA-Z0-9])(?:\d+(?:\.\d+)?\s*(?:ms|kb|mb|gb|tb|px|qps|rps)(?![a-zA-Z])|v\d+\.\d+(?:\.\d+)?(?![a-zA-Z0-9]))/i',
                $plainText
            ) === 1
            || preg_match('/\d+(?:\.\d+)?\s*(?:倍|篇|条|项|个|秒|毫秒|分钟|小时|天|年)/u', $plainText) === 1;
        $hasSourceSignal = $linkStats['external'] > 0;
        $citSignals = ($hasAnswerSignal ? 1 : 0) + ($hasDataSignal ? 1 : 0) + ($hasSourceSignal ? 1 : 0);
        if ($citSignals >= 2) {
            $readChecks[] = self::check(
                'geo_citability',
                'good',
                'GEO：AI 可引用性信号充足（启发式）',
                '同时具备明确结论/摘要、量化数据或外部来源中的多项信号。'
            );
        } elseif ($citSignals === 1) {
            $readChecks[] = self::check(
                'geo_citability',
                'warn',
                'GEO：可补充摘要、量化数据或来源引用（启发式）',
                '当前仅满足 1 项启发式信号（不承诺 AI 引用率或排名提升）。'
            );
        } elseif ($wordCount >= 350) {
            $readChecks[] = self::check(
                'geo_citability',
                'bad',
                'GEO：长文缺少摘要结论、量化数据与来源（启发式）',
                '建议补充 TL;DR 摘要、核心要点、真实数据或权威来源链接。'
            );
        } else {
            $readChecks[] = self::check(
                'geo_citability',
                'warn',
                'GEO：建议补充一句话摘要或量化事实（启发式）',
                '启发式分析：补充明确结论与一手出处有助于信息抽取。'
            );
        }

        return [
            'seoScore' => self::computeScore($seoChecks),
            'readabilityScore' => self::computeScore($readChecks),
            'seoChecks' => $seoChecks,
            'readabilityChecks' => $readChecks,
            'wordCount' => $wordCount
        ];
    }

    public static function scoreBucket(int $score): string
    {
        if ($score < 0) {
            return 'unscored';
        }
        if ($score >= 75) {
            return 'good';
        }
        if ($score >= 45) {
            return 'warn';
        }

        return 'bad';
    }

    /**
     * Resolve effective SERP title identically to assets/editor.js.
     * Falls back to raw title when no default_title_template is supplied (preserving legacy callers).
     *
     * @param array<string, mixed> $input
     */
    private static function resolveEffectiveTitle(string $title, string $seoTitle, array $input): string
    {
        $defaultTpl = TextHelper::trim((string) ($input['default_title_template'] ?? ''));
        if ($defaultTpl === '' && strpos($seoTitle, '%%') === false) {
            return $seoTitle !== '' ? $seoTitle : $title;
        }

        $tpl = $seoTitle !== '' ? $seoTitle : $defaultTpl;
        $sep = TextHelper::trim((string) ($input['sep'] ?? '-'));
        $rawYear = isset($input['current_year']) ? TextHelper::trim((string) $input['current_year']) : '';

        return TemplateVars::render($tpl, [
            'title' => $title,
            'sitename' => (string) ($input['site_name'] ?? ''),
            'sitedesc' => (string) ($input['site_desc'] ?? ''),
            'sep' => $sep !== '' ? $sep : '-',
            'current_year' => $rawYear
        ]);
    }

    /**
     * @param array<int, array{id: string, status: string, label: string, detail: string}> $checks
     */
    private static function computeScore(array $checks): int
    {
        if ($checks === []) {
            return 0;
        }
        $sum = 0;
        foreach ($checks as $item) {
            if ($item['status'] === 'good') {
                $sum += 100;
            } elseif ($item['status'] === 'warn') {
                $sum += 55;
            } else {
                $sum += 15;
            }
        }

        return (int) round($sum / count($checks));
    }

    /**
     * @return array{id: string, status: string, label: string, detail: string}
     */
    private static function check(string $id, string $status, string $label, string $detail): array
    {
        return ['id' => $id, 'status' => $status, 'label' => $label, 'detail' => $detail];
    }

    /**
     * @return array<int, string>
     */
    private static function extractImages(string $raw): array
    {
        $alts = [];
        if (preg_match_all('/!\[([^\]]*)\]\([^)]+\)/u', $raw, $md) > 0) {
            foreach ($md[1] as $alt) {
                $alts[] = (string) $alt;
            }
        }
        if (preg_match_all('/<img\b([^>]*)>/i', $raw, $html) > 0) {
            foreach ($html[1] as $attrs) {
                if (preg_match('/\balt\s*=\s*"([^"]*)"/i', (string) $attrs, $am) === 1) {
                    $alts[] = $am[1];
                } elseif (preg_match("/\balt\s*=\s*'([^']*)'/i", (string) $attrs, $am) === 1) {
                    $alts[] = $am[1];
                } else {
                    $alts[] = '';
                }
            }
        }

        return $alts;
    }

    /**
     * @return array{internal: int, external: int}
     */
    private static function countLinks(string $raw, string $siteUrl): array
    {
        $urls = [];
        if (preg_match_all('/(?<!!)\[[^\]]+\]\(\s*([^)\s]+)[^)]*\)/u', $raw, $md) > 0) {
            foreach ($md[1] as $u) {
                $urls[] = (string) $u;
            }
        }
        if (preg_match_all('/<a\b[^>]*\bhref\s*=\s*["\']([^"\']+)["\']/i', $raw, $html) > 0) {
            foreach ($html[1] as $u) {
                $urls[] = (string) $u;
            }
        }

        $siteHost = '';
        if ($siteUrl !== '') {
            $parsedHost = parse_url($siteUrl, PHP_URL_HOST);
            $siteHost = is_string($parsedHost) ? strtolower($parsedHost) : '';
        }

        $internal = 0;
        $external = 0;
        foreach ($urls as $u) {
            $trim = TextHelper::trim($u);
            if ($trim === '' || $trim[0] === '#') {
                continue;
            }
            if ($trim[0] === '/' && (!isset($trim[1]) || $trim[1] !== '/')) {
                $internal++;
                continue;
            }
            $host = parse_url($trim, PHP_URL_HOST);
            if (is_string($host) && $host !== '') {
                if ($siteHost !== '' && strtolower($host) === $siteHost) {
                    $internal++;
                } else {
                    $external++;
                }
            }
        }

        return ['internal' => $internal, 'external' => $external];
    }

    /**
     * @return array<int, string>
     */
    private static function extractParagraphs(string $body): array
    {
        $blocks = preg_split('/\R{2,}/u', $body);
        if (!is_array($blocks)) {
            return [];
        }

        $out = [];
        foreach ($blocks as $block) {
            $trimmed = TextHelper::trim($block);
            if ($trimmed === '' || preg_match('/^(?:#{1,6}\s|>|\||[-*+]\s|\d+\.\s)/u', $trimmed) === 1) {
                continue;
            }
            $plain = TextHelper::markdownToPlainText($trimmed);
            if (TextHelper::countContentUnits($plain) >= 5) {
                $out[] = $plain;
            }
        }

        return $out;
    }

    /**
     * @return array<int, string>
     */
    private static function extractSentences(string $plain): array
    {
        $parts = preg_split('/[。！？!?]+|\.(?:\s+|$)/u', $plain);
        if (!is_array($parts)) {
            return [];
        }

        $out = [];
        foreach ($parts as $part) {
            $trimmed = TextHelper::trim($part);
            if (TextHelper::countContentUnits($trimmed) >= 4) {
                $out[] = $trimmed;
            }
        }

        return $out;
    }

    private static function sentenceHasTransition(string $sentence): bool
    {
        foreach (self::TRANSITION_WORDS_ZH as $word) {
            if (strpos($sentence, $word) !== false) {
                return true;
            }
        }
        $lower = strtolower($sentence);
        foreach (self::TRANSITION_WORDS_EN as $word) {
            if (preg_match('/\b' . preg_quote($word, '/') . '\b/', $lower) === 1) {
                return true;
            }
        }

        return false;
    }
}
