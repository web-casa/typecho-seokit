<?php

declare(strict_types=1);

namespace TypechoPlugin\SEOKit\Tests\Security;

use TypechoPlugin\SEOKit\Plugin;
use TypechoPlugin\SEOKit\Service\ConfigManager;
use TypechoPlugin\SEOKit\Service\DiagnosticLogger;
use TypechoPlugin\SEOKit\Service\LlmsTxtGenerator;
use TypechoPlugin\SEOKit\Service\MetaRepository;
use TypechoPlugin\SEOKit\Service\SafeHttpClient;
use TypechoPlugin\SEOKit\Service\TrustedUrlResolver;
use TypechoPlugin\SEOKit\Tests\TestCase\TypechoSqliteTestCase;

final class SecurityAndIsolationTest extends TypechoSqliteTestCase
{
    public function testSafeHttpClientBlocksSsrfTargets(): void
    {
        self::assertFalse(SafeHttpClient::validateTargetUrl('http://example.com/api', true)['ok']);
        self::assertFalse(SafeHttpClient::validateTargetUrl('https://127.0.0.1/admin', true)['ok']);
        self::assertFalse(SafeHttpClient::validateTargetUrl('https://169.254.169.254/latest/meta-data/', true)['ok']);
        self::assertFalse(SafeHttpClient::validateTargetUrl('https://10.0.0.5/v1', true)['ok']);
        self::assertFalse(SafeHttpClient::validateTargetUrl('https://[::1]/v1', true)['ok']);
        self::assertFalse(SafeHttpClient::validateTargetUrl('https://localhost/v1', true)['ok']);
        self::assertFalse(SafeHttpClient::validateTargetUrl('https://user:pass@8.8.8.8/', true)['ok']);
        self::assertFalse(SafeHttpClient::isPublicIp('100.64.0.1'));
        self::assertFalse(SafeHttpClient::isPublicIp('::ffff:127.0.0.1'));
        self::assertTrue(SafeHttpClient::isPublicIp('8.8.8.8'));
    }

    public function testTrustedUrlResolverResistsHostHeaderPoisoning(): void
    {
        $prevHost = $_SERVER['HTTP_HOST'] ?? null;
        $_SERVER['HTTP_HOST'] = 'evil.attacker.example';
        try {
            $options = $this->reloadOptions();
            $resolver = new TrustedUrlResolver($this->db, $options);
            self::assertSame('https://example.com', $resolver->siteUrl());
            self::assertSame(
                'https://example.com/post.html',
                $resolver->rebaseToTrustedOrigin('https://evil.attacker.example/post.html')
            );
        } finally {
            if ($prevHost === null) {
                unset($_SERVER['HTTP_HOST']);
            } else {
                $_SERVER['HTTP_HOST'] = $prevHost;
            }
        }
    }

    public function testMarkdownDeliveryZeroTrustIsolation(): void
    {
        $this->insertUser();
        $options = $this->reloadOptions();
        $now = time();

        $pubCid = $this->insertContent([
            'title' => '公开文章',
            'status' => 'publish',
            'created' => $now - 60,
            'password' => null,
            'text' => '<!--markdown-->公开正文'
        ]);
        $pwdCid = $this->insertContent([
            'title' => '密码文章',
            'status' => 'publish',
            'created' => $now - 60,
            'password' => 'secret123',
            'text' => '<!--markdown-->机密'
        ]);
        $privCid = $this->insertContent([
            'title' => '私密文章',
            'status' => 'private',
            'created' => $now - 60,
            'password' => null,
            'text' => '<!--markdown-->私密'
        ]);
        $futureCid = $this->insertContent([
            'title' => '未来文章',
            'status' => 'publish',
            'created' => $now + 3600,
            'password' => null,
            'text' => '<!--markdown-->未发布'
        ]);
        $noindexCid = $this->insertContent([
            'title' => '不索引文章',
            'status' => 'publish',
            'created' => $now - 60,
            'password' => null,
            'text' => '<!--markdown-->不索引'
        ]);
        MetaRepository::upsert($this->db, 'post', $noindexCid, ['robots_noindex' => 1]);

        $md = LlmsTxtGenerator::renderSingleMarkdown($this->db, $options, $pubCid, $now);
        self::assertIsString($md);
        self::assertStringContainsString('# 公开文章', $md);
        self::assertStringContainsString('公开正文', $md);

        self::assertNull(LlmsTxtGenerator::renderSingleMarkdown($this->db, $options, $pwdCid, $now));
        self::assertNull(LlmsTxtGenerator::renderSingleMarkdown($this->db, $options, $privCid, $now));
        self::assertNull(LlmsTxtGenerator::renderSingleMarkdown($this->db, $options, $futureCid, $now));
        self::assertNull(LlmsTxtGenerator::renderSingleMarkdown($this->db, $options, $noindexCid, $now));
    }

    public function testAdminActionAndPanelEnforceAuthAndMethod(): void
    {
        $code = <<<'PHP'
            <?php
            $root = getenv('TYPECHO_ROOT');
            define('__TYPECHO_ROOT_DIR__', $root);
            define('__TYPECHO_PLUGIN_DIR__', '/usr/plugins');
            define('__TYPECHO_THEME_DIR__', '/usr/themes');
            define('__TYPECHO_ADMIN_DIR__', '/admin/');
            require $root . '/var/Typecho/Common.php';
            require getcwd() . '/vendor/autoload.php';
            $_SERVER['REQUEST_METHOD'] = 'GET';
            $user = new class {
                public function hasLogin(): bool { return false; }
                public function pass(string $role, bool $return = false): bool { return false; }
            };
            $request = new class {
                public function get(string $k, $d = null) { return $d; }
            };
            $options = new class {
                public string $adminUrl = 'https://example.com/admin/';
                public string $pluginUrl = 'https://example.com/usr/plugins';
            };
            require getcwd() . '/panel.php';
            PHP;
        $tmp = (string) tempnam(sys_get_temp_dir(), 'seokit-sec-');
        file_put_contents($tmp, $code);
        try {
            $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
            $proc = proc_open([PHP_BINARY, $tmp], $descriptors, $pipes, dirname(__DIR__, 2), [
                'TYPECHO_ROOT' => __TYPECHO_ROOT_DIR__
            ]);
            self::assertIsResource($proc);
            $stdout = (string) stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($proc);
            self::assertStringContainsString('403 Forbidden', $stdout);
        } finally {
            @unlink($tmp);
        }
    }

    public function testPluginConfigCheckSuppressesFalseSuccessBannerOnInvalidInput(): void
    {
        $error = Plugin::configCheck([
            'enableAiAssistant' => 1,
            'aiApiEndpoint' => 'https://10.20.0.1/v1/chat/completions'
        ]);
        self::assertStringContainsString('SEOKit 设置未保存：', $error);
        self::assertSame('', Plugin::configCheck(ConfigManager::defaults()));
    }

    public function testAiEndpointOriginChangeAndDiagnosticLoggerRedaction(): void
    {
        self::assertTrue(ConfigManager::hasEndpointOriginChanged(
            'https://api.openai.com/v1/chat/completions',
            'https://attacker.example/v1/chat/completions'
        ));
        // Clear-then-reset bypass MUST fail-closed (treat empty<->non-empty as origin change).
        self::assertTrue(ConfigManager::hasEndpointOriginChanged('https://api.openai.com/v1/chat/completions', ''));
        self::assertTrue(ConfigManager::hasEndpointOriginChanged('', 'https://attacker.example/v1/chat/completions'));
        self::assertFalse(ConfigManager::hasEndpointOriginChanged('', ''));
        self::assertFalse(ConfigManager::hasEndpointOriginChanged(
            'https://api.openai.com/v1/chat/completions',
            'https://api.openai.com/v2/responses'
        ));
        self::assertNotNull(ConfigManager::validate([
            'enableAiAssistant' => 1,
            'aiApiEndpoint' => 'https://new.example/v1',
            '_aiKeyUnboundByOriginChange' => 1
        ]));
        self::assertNotNull(ConfigManager::validate([
            'enableAiAssistant' => 1,
            'aiApiEndpoint' => 'https://new.example/v1',
            'aiApiKey' => 'sk-test-12345',
            'aiApiKeyOrigin' => 'https://api.openai.com:443'
        ]));

        // exportSafe MUST exclude secrets and AI endpoint/origin.
        $safe = ConfigManager::exportSafe([
            'aiApiKey' => 'sk-secret',
            'aiApiKeyOrigin' => 'https://api.openai.com:443',
            'aiApiEndpoint' => 'https://private-proxy.example/v1',
            'indexNowKey' => 'abc',
            'baiduPushToken' => 'xyz',
            'enableSchema' => 1
        ]);
        self::assertArrayNotHasKey('aiApiKey', $safe);
        self::assertArrayNotHasKey('aiApiKeyOrigin', $safe);
        self::assertArrayNotHasKey('aiApiEndpoint', $safe);
        self::assertArrayNotHasKey('indexNowKey', $safe);
        self::assertArrayNotHasKey('baiduPushToken', $safe);
        self::assertSame(1, $safe['enableSchema']);

        DiagnosticLogger::clear();
        DiagnosticLogger::record(
            'ai_draft',
            'Failed with Bearer secret_token_123456 and sk-abcdefghijkl1234 password=mypass AIzaSyDummyKey1234567890123'
        );
        $logs = DiagnosticLogger::all();
        self::assertCount(1, $logs);
        self::assertStringNotContainsString('secret_token_123456', $logs[0]['msg']);
        self::assertStringNotContainsString('sk-abcdefghijkl1234', $logs[0]['msg']);
        self::assertStringNotContainsString('mypass', $logs[0]['msg']);
        self::assertStringNotContainsString('AIzaSyDummyKey1234567890123', $logs[0]['msg']);
        self::assertStringContainsString('[REDACTED]', $logs[0]['msg']);
        DiagnosticLogger::clear();
    }
}
