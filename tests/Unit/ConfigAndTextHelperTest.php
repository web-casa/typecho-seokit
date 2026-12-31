<?php

declare(strict_types=1);

namespace TypechoPlugin\SEOKit\Tests\Unit;

use PHPUnit\Framework\TestCase;
use TypechoPlugin\SEOKit\Service\ConfigManager;
use TypechoPlugin\SEOKit\Service\TextHelper;

final class ConfigAndTextHelperTest extends TestCase
{
    public function testSafeDefaultsNeverClaimConflictingRoutes(): void
    {
        $d = ConfigManager::defaults();
        self::assertSame('simple', $d['uiMode']);
        self::assertSame('smart', $d['headMode']);
        self::assertSame(1, $d['enableLlmsTxt']);
        self::assertSame(0, $d['enableFallbackSitemap']);
        self::assertSame(0, $d['enableRobotsRoute']);
        self::assertSame(0, $d['enableIndexNow']);
        self::assertSame(0, $d['enableBaiduPush']);
        self::assertSame(0, $d['enableMarkdownDelivery']);
        self::assertSame(0, $d['enableAiAssistant']);
        self::assertSame(0, $d['dropDataOnDeactivate']);
        self::assertSame(0, ConfigManager::countActiveAdvanced($d));
    }

    public function testConfigValidationRejectsUnsafeValues(): void
    {
        self::assertNotNull(ConfigManager::validate(['enableIndexNow' => 1, 'indexNowKey' => 'invalid']));
        self::assertNotNull(ConfigManager::validate(['enableBaiduPush' => 1, 'baiduPushToken' => '']));
        self::assertNotNull(ConfigManager::validate([
            'enableAiAssistant' => 1,
            'aiApiEndpoint' => 'http://api.openai.com/v1'
        ]));
        self::assertNotNull(ConfigManager::validate(['max404Logs' => 10]));
        self::assertNull(ConfigManager::validate([
            'enableIndexNow' => 1,
            'indexNowKey' => str_repeat('a', 32),
            'enableAiAssistant' => 1,
            'aiApiEndpoint' => 'https://api.openai.com/v1/chat/completions',
            'max404Logs' => 500
        ]));
    }

    public function testExportSafeStripsAllSecrets(): void
    {
        $safe = ConfigManager::exportSafe([
            'titleSeparator' => '|',
            'aiApiKey' => 'sk-secret',
            'indexNowKey' => 'abc',
            'baiduPushToken' => 'tok'
        ]);
        self::assertArrayNotHasKey('aiApiKey', $safe);
        self::assertArrayNotHasKey('indexNowKey', $safe);
        self::assertArrayNotHasKey('baiduPushToken', $safe);
        self::assertSame('|', $safe['titleSeparator']);
    }

    public function testTextHelperEscapingAndSanitization(): void
    {
        self::assertSame("'=SUM(A1:A2)", TextHelper::escCsv('=SUM(A1:A2)'));
        self::assertSame("'+cmd", TextHelper::escCsv('+cmd'));
        self::assertSame('normal', TextHelper::escCsv('normal'));

        self::assertSame('', TextHelper::sanitizeUrl('javascript:alert(1)'));
        self::assertSame('', TextHelper::sanitizeUrl('//evil.example/x'));
        self::assertSame('', TextHelper::sanitizeUrl('/\\evil.example/x'));
        self::assertSame('', TextHelper::sanitizeUrl('https://user:pass@example.com/'));
        self::assertSame('/about.html', TextHelper::sanitizeUrl('/about.html'));
        self::assertSame('https://example.com/a', TextHelper::sanitizeUrl('https://example.com/a'));

        self::assertSame('/old/path', TextHelper::normalizePath('/old//path/?token=secret#frag'));
        self::assertSame('/safe', TextHelper::normalizePath('/a/../safe/'));
        self::assertSame('hello', TextHelper::trim("\f hello \t\n"));
        self::assertSame('2026-06-01T08:00:00+08:00', TextHelper::formatW3cDatetime(1780272000, 28800));
    }
}
