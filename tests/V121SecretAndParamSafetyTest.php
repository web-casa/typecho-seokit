<?php

declare(strict_types=1);

namespace TypechoPlugin\SEOKit\Tests;

use Typecho\Common;
use Typecho\Plugin as TypechoPlugin;
use Typecho\Widget\Helper\Form;
use TypechoPlugin\SEOKit\Plugin;
use TypechoPlugin\SEOKit\Service\ConfigManager;
use TypechoPlugin\SEOKit\Service\WriteOnlyPassword;
use TypechoPlugin\SEOKit\Tests\TestCase\TypechoSqliteTestCase;

final class V121SecretAndParamSafetyTest extends TypechoSqliteTestCase
{
    public function testWriteOnlyPasswordHydratedViaRealPluginsConfigNeverEchoesSecrets(): void
    {
        $aiSecret = 'sk-seokit-#param:0#-never-echo!';
        $baiduSecret = 'BdSecretValue987654';

        $tmpRoot = sys_get_temp_dir() . '/seokit-v121-cfg-' . bin2hex(random_bytes(6));
        $pluginDir = $tmpRoot . '/usr/plugins';
        $themeDir = $tmpRoot . '/usr/themes';
        $dbFile = $tmpRoot . '/test.sqlite';
        mkdir($pluginDir, 0777, true);
        mkdir($themeDir, 0777, true);
        symlink(dirname(__DIR__), $pluginDir . '/SEOKit');

        $coreRef = getenv('TYPECHO_CORE_REF');
        $coreRef = is_string($coreRef) && $coreRef !== '' ? $coreRef : 'v1.3.0';
        $coreRoot = getenv('TYPECHO_ROOT');
        $coreRoot = is_string($coreRoot) && $coreRoot !== ''
            ? $coreRoot
            : dirname(__DIR__) . '/.cache/typecho-cores/' . $coreRef;
        symlink($coreRoot . '/var', $tmpRoot . '/var');

        try {
            $script = <<<'PHP'
                <?php
                declare(strict_types=1);
                $tmpRoot = $argv[1];
                $coreRoot = $argv[2];
                $dbFile = $argv[3];
                $aiSecret = $argv[4];
                $baiduSecret = $argv[5];

                define('__TYPECHO_ROOT_DIR__', $tmpRoot);
                define('__TYPECHO_PLUGIN_DIR__', '/usr/plugins');
                define('__TYPECHO_THEME_DIR__', '/usr/themes');
                define('__TYPECHO_ADMIN_DIR__', '/admin/');

                require $coreRoot . '/var/Typecho/Common.php';
                require $tmpRoot . '/usr/plugins/SEOKit/vendor/autoload.php';
                \Typecho\Common::init();

                $db = new \Typecho\Db('Pdo_SQLite', 'typecho_');
                $db->addServer(['file' => $dbFile], \Typecho\Db::READ | \Typecho\Db::WRITE);
                \Typecho\Db::set($db);

                $db->query(
                    'CREATE TABLE typecho_options (name varchar(32) NOT NULL, user int(10) default 0, value text,'
                    . ' PRIMARY KEY (name, user))',
                    \Typecho\Db::WRITE
                );
                $db->query(
                    'CREATE TABLE typecho_users (uid integer PRIMARY KEY AUTOINCREMENT, name varchar(32),'
                    . ' password varchar(64), mail varchar(150), url varchar(150), screenName varchar(32),'
                    . ' created int(10) default 0, activated int(10) default 0, logged int(10) default 0,'
                    . ' "group" varchar(16) default \'visitor\', authCode varchar(64))',
                    \Typecho\Db::WRITE
                );

                $useJson = version_compare(\Typecho\Common::VERSION, '1.3.0', '>=');
                $encode = static function (array $val) use ($useJson): string {
                    return $useJson
                        ? (string) json_encode($val, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                        : serialize($val);
                };

                $pluginsVal = $encode([
                    'activated' => ['SEOKit' => ['handles' => []]],
                    'handles' => []
                ]);
                $pluginCfgVal = $encode([
                    'uiMode' => 'advanced',
                    'aiApiEndpoint' => 'https://api.openai.com/v1/chat/completions',
                    'aiApiKey' => $aiSecret,
                    'aiApiKeyOrigin' => 'https://api.openai.com:443',
                    'baiduPushToken' => $baiduSecret
                ]);

                $seed = [
                    'siteUrl' => 'https://example.com',
                    'title' => 'SEOKit V121 Test',
                    'description' => 'Test',
                    'rewrite' => '1',
                    'timezone' => '28800',
                    'charset' => 'UTF-8',
                    'contentType' => 'text/html',
                    'lang' => 'zh_CN',
                    'theme' => 'default',
                    'installed' => '1',
                    'secret' => '0123456789abcdef0123456789abcdef',
                    'routingTable' => $encode([]),
                    'actionTable' => $encode([]),
                    'panelTable' => $encode([]),
                    'plugins' => $pluginsVal,
                    'plugin:SEOKit' => $pluginCfgVal
                ];
                foreach ($seed as $k => $v) {
                    $q = $db->insert('table.options');
                    $q
                        ->expression('name', $q->quoteValue($k), false)
                        ->expression('value', $q->quoteValue($v), false)
                        ->expression('user', $q->quoteValue(0), false);
                    $db->query($q);
                }

                $db->query(
                    $db->insert('table.users')->rows([
                        'name' => 'admin',
                        'password' => 'hashed',
                        'mail' => 'admin@example.com',
                        'screenName' => 'Admin',
                        'group' => 'administrator',
                        'authCode' => 'auth-code-123'
                    ])
                );

                \Typecho\Plugin::init(['activated' => ['SEOKit' => ['handles' => []]], 'handles' => []]);
                \Typecho\Request::getInstance()->beginSandbox(new \Typecho\Config(['config' => 'SEOKit']));
                \Widget\User::alloc()->simpleLogin(1, true);

                /** @var \Widget\Plugins\Config $cfgWidget */
                $cfgWidget = \Widget\Plugins\Config::alloc();
                $form = $cfgWidget->config();

                $aiInput = $form->getInput('aiApiKey');
                $baiduInput = $form->getInput('baiduPushToken');

                ob_start();
                $form->render();
                $html = (string) ob_get_clean();

                echo json_encode([
                    'aiClass' => is_object($aiInput) ? get_class($aiInput) : null,
                    'baiduClass' => is_object($baiduInput) ? get_class($baiduInput) : null,
                    'html' => $html
                ], JSON_UNESCAPED_UNICODE);
                PHP;

            $scriptFile = $tmpRoot . '/run.php';
            file_put_contents($scriptFile, $script);

            $cmd =
                escapeshellarg(PHP_BINARY)
                . ' '
                . escapeshellarg($scriptFile)
                . ' '
                . escapeshellarg($tmpRoot)
                . ' '
                . escapeshellarg($coreRoot)
                . ' '
                . escapeshellarg($dbFile)
                . ' '
                . escapeshellarg($aiSecret)
                . ' '
                . escapeshellarg($baiduSecret)
                . ' 2>&1';

            $output = [];
            $exitCode = 0;
            exec($cmd, $output, $exitCode);
            $rawOut = implode("\n", $output);
            self::assertSame(0, $exitCode, 'Subprocess failed: ' . $rawOut);

            $decoded = json_decode($rawOut, true);
            self::assertIsArray($decoded, 'Unexpected JSON output: ' . $rawOut);
            self::assertSame(WriteOnlyPassword::class, $decoded['aiClass']);
            self::assertSame(WriteOnlyPassword::class, $decoded['baiduClass']);

            $html = (string) ($decoded['html'] ?? '');
            self::assertStringNotContainsString($aiSecret, $html);
            self::assertStringNotContainsString('sk-seokit-', $html);
            self::assertStringNotContainsString('#param:0#', $html);
            self::assertStringNotContainsString($baiduSecret, $html);
            self::assertStringNotContainsString('BdSecretValue', $html);
            self::assertSame(2, substr_count($html, 'autocomplete="new-password"'));
            self::assertStringContainsString('name="aiApiKey"', $html);
            self::assertStringContainsString('name="baiduPushToken"', $html);
            self::assertStringContainsString('value=""', $html);
        } finally {
            if (is_link($pluginDir . '/SEOKit')) {
                @unlink($pluginDir . '/SEOKit');
            }
            if (is_link($tmpRoot . '/var')) {
                @unlink($tmpRoot . '/var');
            }
            @unlink($tmpRoot . '/run.php');
            @unlink($dbFile);
            @rmdir($themeDir);
            @rmdir($pluginDir);
            @rmdir($tmpRoot . '/usr');
            @rmdir($tmpRoot);
        }
    }

    public function testSaveToDbAndConfigHandlePreserveParamZeroPayloadsLosslessly(): void
    {
        $aiKey = 'sk-alpha-#param:0#-beta';
        $llmsFacts = "站点名称：SEOKit #param:0#\n核心参数：#param:1# 与 #param:2#";
        $robotsExtra = "User-agent: *\n# literal #param:0# comment\nDisallow: /private-#param:0#/";

        // First write (INSERT branch via saveToDb).
        $initial = ConfigManager::normalize([
            'aiApiEndpoint' => 'https://api.openai.com/v1/chat/completions',
            'aiApiKey' => $aiKey,
            'aiApiKeyOrigin' => 'https://api.openai.com:443',
            'llmsKeyFacts' => $llmsFacts,
            'robotsExtra' => $robotsExtra
        ]);
        ConfigManager::saveToDb($initial);

        $decoded1 = $this->readRawPluginConfig();
        self::assertSame($aiKey, $decoded1['aiApiKey']);
        self::assertSame($llmsFacts, $decoded1['llmsKeyFacts']);
        self::assertSame($robotsExtra, $decoded1['robotsExtra']);

        // Second write (UPDATE branch via saveToDb) changing an unrelated field.
        $updated = ConfigManager::normalize(array_merge($initial, ['titleSeparator' => '|']));
        ConfigManager::saveToDb($updated);

        $decoded2 = $this->readRawPluginConfig();
        self::assertSame('|', $decoded2['titleSeparator']);
        self::assertSame($aiKey, $decoded2['aiApiKey']);
        self::assertSame($llmsFacts, $decoded2['llmsKeyFacts']);
        self::assertSame($robotsExtra, $decoded2['robotsExtra']);

        // In-memory Options::alloc() cache refresh check.
        $options = $this->reloadOptions();
        $loadedBefore = ConfigManager::load($options);
        self::assertSame('|', $loadedBefore['titleSeparator']);

        $updatedAgain = ConfigManager::normalize(array_merge($updated, ['titleSeparator' => '·']));
        ConfigManager::saveToDb($updatedAgain);
        $loadedAfter = ConfigManager::load($options);
        self::assertSame('·', $loadedAfter['titleSeparator']);
        self::assertSame($aiKey, $loadedAfter['aiApiKey']);
        self::assertSame($llmsFacts, $loadedAfter['llmsKeyFacts']);
        self::assertSame($robotsExtra, $loadedAfter['robotsExtra']);

        // Initial activation path Plugin::configHandle($settings, true) also uses saveToDb().
        $this->db->query($this->db->delete('table.options')->where('name = ? AND user = ?', 'plugin:SEOKit', 0));
        $this->reloadOptions();
        Plugin::configHandle($updatedAgain, true);
        $decoded3 = $this->readRawPluginConfig();
        self::assertSame($aiKey, $decoded3['aiApiKey']);
        self::assertSame($llmsFacts, $decoded3['llmsKeyFacts']);
        self::assertSame($robotsExtra, $decoded3['robotsExtra']);
    }

    public function testBlankSaveKeepsSecretsClearCheckboxesDeleteAndOriginChangeUnbinds(): void
    {
        TypechoPlugin::init(['activated' => ['SEOKit' => ['handles' => []]], 'handles' => []]);
        $aiKey = 'sk-keep-#param:0#-value';
        $baiduToken = 'BaiduKeep123456';
        $endpoint = 'https://api.openai.com/v1/chat/completions';

        // Seed initial config via Plugin::configHandle($settings, true).
        Plugin::configHandle([
            'aiApiEndpoint' => $endpoint,
            'aiApiKey' => $aiKey,
            'aiApiKeyOrigin' => ConfigManager::extractOrigin($endpoint),
            'baiduPushToken' => $baiduToken,
            'enableLlmsTxt' => '1'
        ], true);
        $this->reloadOptions();

        // Blank submit preserves both existing secrets.
        Plugin::configHandle([
            'aiApiEndpoint' => $endpoint,
            'aiApiKey' => '',
            'baiduPushToken' => '',
            'enableLlmsTxt' => '1',
            'titleSeparator' => '—'
        ], false);
        $afterBlank = $this->readRawPluginConfig();
        self::assertSame($aiKey, $afterBlank['aiApiKey']);
        self::assertSame(ConfigManager::extractOrigin($endpoint), $afterBlank['aiApiKeyOrigin']);
        self::assertSame($baiduToken, $afterBlank['baiduPushToken']);
        self::assertSame('—', $afterBlank['titleSeparator']);

        // Changing endpoint origin with blank key unbinds old API key.
        $this->reloadOptions();
        $newEndpoint = 'https://other.example.com/v1/chat/completions';
        $err = Plugin::configCheck([
            'enableAiAssistant' => '1',
            'aiApiEndpoint' => $newEndpoint,
            'aiApiKey' => ''
        ]);
        self::assertNotSame('', $err);

        Plugin::configHandle([
            'enableAiAssistant' => '0',
            'aiApiEndpoint' => $newEndpoint,
            'aiApiKey' => '',
            'baiduPushToken' => '',
            'enableLlmsTxt' => '1'
        ], false);
        $afterOriginChange = $this->readRawPluginConfig();
        self::assertSame('', $afterOriginChange['aiApiKey']);
        self::assertSame('', $afterOriginChange['aiApiKeyOrigin']);
        self::assertSame($baiduToken, $afterOriginChange['baiduPushToken']);

        // Re-save secrets then verify explicit clear checkboxes wipe them.
        $this->reloadOptions();
        Plugin::configHandle([
            'enableAiAssistant' => '0',
            'aiApiEndpoint' => $newEndpoint,
            'aiApiKey' => 'sk-new-secret-key',
            'baiduPushToken' => $baiduToken,
            'enableLlmsTxt' => '1'
        ], false);
        $this->reloadOptions();
        Plugin::configHandle([
            'enableAiAssistant' => '0',
            'aiApiEndpoint' => $newEndpoint,
            'aiApiKey' => '',
            'clearAiApiKey' => ['1'],
            'baiduPushToken' => '',
            'clearBaiduPushToken' => ['1'],
            'enableLlmsTxt' => '1'
        ], false);
        $afterClear = $this->readRawPluginConfig();
        self::assertSame('', $afterClear['aiApiKey']);
        self::assertSame('', $afterClear['aiApiKeyOrigin']);
        self::assertSame('', $afterClear['baiduPushToken']);
    }

    public function testDeactivationCopyClarifiesTableRetentionVsCoreOptionRemoval(): void
    {
        $this->reloadOptions();
        $form = new Form();
        Plugin::config($form);

        ob_start();
        $form->render();
        $html = (string) ob_get_clean();

        self::assertStringContainsString('seokit_* 数据表', $html);
        self::assertStringContainsString('plugin:SEOKit', $html);
        self::assertStringContainsString('Typecho 核心', $html);
        self::assertStringNotContainsString('保留全部数据表与 SEO 设置', $html);
    }

    /**
     * @return array<string, mixed>
     */
    private function readRawPluginConfig(): array
    {
        $row = $this->db->fetchRow(
            $this->db->select('value')->from('table.options')->where('name = ? AND user = ?', 'plugin:SEOKit', 0)
        );
        self::assertIsArray($row);
        $raw = (string) ($row['value'] ?? '');
        $decoded = version_compare(Common::VERSION, '1.3.0', '>=')
            ? json_decode($raw, true)
            : unserialize($raw, ['allowed_classes' => false]);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
