<?php

declare(strict_types=1);

namespace TypechoPlugin\SEOKit\Tests\Unit;

use PHPUnit\Framework\TestCase;
use TypechoPlugin\SEOKit\Service\ContentAnalyzer;
use TypechoPlugin\SEOKit\Service\TemplateVars;
use TypechoPlugin\SEOKit\Service\TextHelper;

final class JsPhpAnalyzerParityTest extends TestCase
{
    public function testJsAndPhpAnalyzersMatchAcrossSharedCorpus(): void
    {
        $nodeBin = trim((string) shell_exec('command -v node 2>/dev/null'));
        if ($nodeBin === '') {
            if (getenv('CI') === 'true') {
                self::fail('node runtime is required in CI for JS/PHP analyzer parity test.');
            }
            self::markTestSkipped('node runtime is required for JS/PHP analyzer parity test.');
        }

        $corpusPath = dirname(__DIR__) . '/Fixtures/analyzer-parity-corpus.json';
        $corpusJson = (string) file_get_contents($corpusPath);
        /** @var array<int, array{name: string, input: array<string, mixed>}> $corpus */
        $corpus = json_decode($corpusJson, true);
        self::assertIsArray($corpus);
        self::assertGreaterThanOrEqual(8, count($corpus));

        $editorJsPath = dirname(__DIR__, 2) . '/assets/editor.js';
        $runnerCode =
            'const fs = require("fs");'
            . 'const vm = require("vm");'
            . 'const code = fs.readFileSync(process.argv[1], "utf8");'
            . 'const corpus = JSON.parse(fs.readFileSync(process.argv[2], "utf8"));'
            . 'const ctx = { console, URL, RegExp, Math, Object, Array, String, Number, Date, JSON, parseInt, parseFloat, isNaN };'
            . 'ctx.globalThis = ctx;'
            . 'vm.runInNewContext(code, ctx, { filename: "editor.js" });'
            . 'if (typeof ctx.__SEOKIT_ANALYZE__ !== "function") { throw new Error("Missing __SEOKIT_ANALYZE__"); }'
            . 'const out = corpus.map((item) => ({ name: item.name, result: ctx.__SEOKIT_ANALYZE__(item.input) }));'
            . 'process.stdout.write(JSON.stringify(out));';

        $cmd =
            escapeshellarg($nodeBin)
            . ' -e '
            . escapeshellarg($runnerCode)
            . ' '
            . escapeshellarg($editorJsPath)
            . ' '
            . escapeshellarg($corpusPath);
        $rawOut = shell_exec($cmd);
        self::assertIsString($rawOut);
        /** @var array<int, array{name: string, result: array<string, mixed>}> $jsResults */
        $jsResults = json_decode($rawOut, true);
        self::assertIsArray($jsResults);
        self::assertCount(count($corpus), $jsResults);

        foreach ($corpus as $idx => $case) {
            $name = $case['name'];
            $phpRes = ContentAnalyzer::analyze($case['input']);
            $jsRes = $jsResults[$idx]['result'];

            $inp = $case['input'];
            $rawTitle = TextHelper::collapseWhitespace((string) ($inp['title'] ?? ''));
            $rawSeoTitle = TextHelper::collapseWhitespace((string) ($inp['seo_title'] ?? ''));
            $defaultTpl = TextHelper::trim((string) ($inp['default_title_template'] ?? ''));
            if ($defaultTpl === '' && strpos($rawSeoTitle, '%%') === false) {
                $expectedTitle = $rawSeoTitle !== '' ? $rawSeoTitle : $rawTitle;
            } else {
                $tpl = $rawSeoTitle !== '' ? $rawSeoTitle : $defaultTpl;
                $sep = TextHelper::trim((string) ($inp['sep'] ?? '-'));
                $expectedTitle = TemplateVars::render($tpl, [
                    'title' => $rawTitle,
                    'sitename' => (string) ($inp['site_name'] ?? ''),
                    'sitedesc' => (string) ($inp['site_desc'] ?? ''),
                    'sep' => $sep !== '' ? $sep : '-',
                    'current_year' => TextHelper::trim((string) ($inp['current_year'] ?? ''))
                ]);
            }
            $expectedTitlePx = TextHelper::estimateSerpPixelWidth($expectedTitle, true);
            $expectedDescPx = TextHelper::estimateSerpPixelWidth(
                TextHelper::collapseWhitespace((string) ($inp['seo_desc'] ?? '')),
                false
            );
            self::assertSame(
                $expectedTitle,
                (string) ($jsRes['effectiveTitle'] ?? ''),
                sprintf('[%s] effectiveTitle mismatch', $name)
            );
            self::assertSame(
                $expectedTitlePx,
                (int) ($jsRes['titlePx'] ?? -1),
                sprintf('[%s] titlePx mismatch', $name)
            );
            self::assertSame($expectedDescPx, (int) ($jsRes['descPx'] ?? -1), sprintf('[%s] descPx mismatch', $name));

            self::assertSame(
                $phpRes['wordCount'],
                (int) $jsRes['wordCount'],
                sprintf('[%s] wordCount mismatch', $name)
            );
            self::assertSame($phpRes['seoScore'], (int) $jsRes['seoScore'], sprintf('[%s] seoScore mismatch', $name));
            self::assertSame(
                $phpRes['readabilityScore'],
                (int) $jsRes['readabilityScore'],
                sprintf('[%s] readabilityScore mismatch', $name)
            );

            $phpSeoMap = [];
            foreach ($phpRes['seoChecks'] as $chk) {
                $phpSeoMap[$chk['id']] = $chk['status'];
            }
            $jsSeoMap = [];
            foreach ((array) ($jsRes['seoChecks'] ?? []) as $chk) {
                if (is_array($chk)) {
                    $jsSeoMap[(string) $chk['id']] = (string) $chk['status'];
                }
            }
            self::assertSame($phpSeoMap, $jsSeoMap, sprintf('[%s] seoChecks status mismatch', $name));

            $phpReadMap = [];
            foreach ($phpRes['readabilityChecks'] as $chk) {
                $phpReadMap[$chk['id']] = $chk['status'];
            }
            $jsReadMap = [];
            foreach ((array) ($jsRes['readabilityChecks'] ?? []) as $chk) {
                if (is_array($chk)) {
                    $jsReadMap[(string) $chk['id']] = (string) $chk['status'];
                }
            }
            self::assertSame($phpReadMap, $jsReadMap, sprintf('[%s] readabilityChecks status mismatch', $name));
        }
    }
}
