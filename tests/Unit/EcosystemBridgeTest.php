<?php

declare(strict_types=1);

namespace TypechoPlugin\SEOKit\Tests\Unit;

use TypechoPlugin\SEOKit\Service\ConfigManager;
use TypechoPlugin\SEOKit\Service\EcosystemBridge;
use TypechoPlugin\SEOKit\Service\PublicCache;
use TypechoPlugin\SEOKit\Service\SynergyDetector;
use TypechoPlugin\SEOKit\Tests\TestCase\TypechoSqliteTestCase;

final class EcosystemBridgeTest extends TypechoSqliteTestCase
{
    public function testForcedUnavailableDegradesCleanly(): void
    {
        EcosystemBridge::setForcedUnavailable(true);
        try {
            self::assertFalse(EcosystemBridge::isCacheKitAvailable());
            $st = EcosystemBridge::cacheKitStatus();
            self::assertFalse($st['available']);
            self::assertSame('none', $st['driver']);

            $hit = true;
            self::assertNull(EcosystemBridge::cacheGet('k1', $hit));
            self::assertFalse($hit);
            self::assertFalse(EcosystemBridge::cacheSet('k1', 'value', 60));
            EcosystemBridge::cacheFlushPublic();
            EcosystemBridge::purgeSpeedKitAll();
            EcosystemBridge::purgeSpeedKitContents([1, 2]);
            EcosystemBridge::purgeSpeedKitTerm('category', 3);
            self::assertSame('file', PublicCache::getStatus()['backend']);
        } finally {
            EcosystemBridge::setForcedUnavailable(null);
        }
    }

    public function testDeactivatedPluginsNeverTriggerAutoloadSubprocess(): void
    {
        $root = dirname(__DIR__, 2);
        $script = <<<'PHP'
            <?php
            declare(strict_types=1);
            define('__TYPECHO_ROOT_DIR__', $argv[1]);
            require_once $argv[1] . '/vendor/autoload.php';
            require_once $argv[2] . '/var/Typecho/Plugin.php';

            $autoloaded = [];
            spl_autoload_register(static function (string $class) use (&$autoloaded): void {
                if (strpos($class, 'TypechoPlugin\\CacheKit\\') === 0 || strpos($class, 'TypechoPlugin\\SpeedKit\\') === 0) {
                    $autoloaded[] = $class;
                }
            });

            \Typecho\Plugin::init(['activated' => [], 'handles' => []]);

            \TypechoPlugin\SEOKit\Service\EcosystemBridge::isCacheKitAvailable();
            \TypechoPlugin\SEOKit\Service\EcosystemBridge::cacheKitStatus();
            \TypechoPlugin\SEOKit\Service\EcosystemBridge::cacheFlushPublic();
            \TypechoPlugin\SEOKit\Service\EcosystemBridge::purgeSpeedKitAll();
            \TypechoPlugin\SEOKit\Service\EcosystemBridge::purgeSpeedKitContents([10, 20]);
            \TypechoPlugin\SEOKit\Service\EcosystemBridge::purgeSpeedKitTerm('tag', 5);

            echo json_encode(['autoloaded' => $autoloaded]);
            PHP;
        $tmpScript = tempnam(sys_get_temp_dir(), 'seokit-spy-');
        self::assertIsString($tmpScript);
        file_put_contents($tmpScript, $script);
        try {
            $cmd = sprintf(
                '%s %s %s %s',
                escapeshellarg(PHP_BINARY),
                escapeshellarg($tmpScript),
                escapeshellarg($root),
                escapeshellarg((string) __TYPECHO_ROOT_DIR__)
            );
            $out = [];
            $code = 0;
            exec($cmd, $out, $code);
            self::assertSame(0, $code, implode("\n", $out));
            $decoded = json_decode(implode("\n", $out), true);
            self::assertIsArray($decoded);
            self::assertSame([], $decoded['autoloaded']);
        } finally {
            @unlink($tmpScript);
        }
    }

    public function testActiveCacheKitAndSpeedKitSynergySubprocess(): void
    {
        $root = dirname(__DIR__, 2);
        $script = <<<'PHP'
            <?php
            declare(strict_types=1);
            namespace TypechoPlugin\CacheKit {
                final class CacheKit
                {
                    /** @var array<string, array<string, mixed>> */
                    public static array $store = [];
                    /** @var array<int, string> */
                    public static array $flushed = [];

                    public static function isAvailable(): bool
                    {
                        return true;
                    }

                    /** @return array<string, mixed> */
                    public static function status(): array
                    {
                        return ['activeDriver' => 'redis'];
                    }

                    /**
                     * @param mixed $default
                     * @param bool|null $hit
                     * @return mixed
                     */
                    public static function get(string $group, string $key, $default = null, ?bool &$hit = null)
                    {
                        if (isset(self::$store[$group]) && array_key_exists($key, self::$store[$group])) {
                            $hit = true;

                            return self::$store[$group][$key];
                        }
                        $hit = false;

                        return $default;
                    }

                    /** @param mixed $value */
                    public static function set(string $group, string $key, $value, int $ttl = 3600): bool
                    {
                        if (!isset(self::$store[$group])) {
                            self::$store[$group] = [];
                        }
                        self::$store[$group][$key] = $value;

                        return true;
                    }

                    public static function flushGroup(string $group): bool
                    {
                        self::$flushed[] = $group;
                        unset(self::$store[$group]);

                        return true;
                    }
                }
            }

            namespace TypechoPlugin\SpeedKit {
                final class SpeedKit
                {
                    public static int $purgeAllCalls = 0;
                    /** @var array<int, array<int, string>> */
                    public static array $tagCalls = [];

                    public static function purgeAll(): void
                    {
                        self::$purgeAllCalls++;
                    }

                    /** @param array<int, string> $tags */
                    public static function purgeTags(array $tags): void
                    {
                        self::$tagCalls[] = $tags;
                    }
                }
            }

            namespace {
                define('__TYPECHO_ROOT_DIR__', $argv[1]);
                require_once $argv[1] . '/vendor/autoload.php';
                require_once $argv[2] . '/var/Typecho/Plugin.php';

                \Typecho\Plugin::init([
                    'activated' => [
                        'CacheKit' => ['handles' => []],
                        'SpeedKit' => ['handles' => []]
                    ],
                    'handles' => []
                ]);

                $calls = 0;
                $v1 = \TypechoPlugin\SEOKit\Service\PublicCache::remember('llms', 'fp1', 60, static function () use (&$calls): string {
                    $calls++;

                    return 'hello-ck';
                });
                $v2 = \TypechoPlugin\SEOKit\Service\PublicCache::remember('llms', 'fp1', 60, static function () use (&$calls): string {
                    $calls++;

                    return 'should-not-run';
                });
                $status = \TypechoPlugin\SEOKit\Service\PublicCache::getStatus();
                $groupsWritten = array_keys(\TypechoPlugin\CacheKit\CacheKit::$store);
                \TypechoPlugin\SEOKit\Service\PublicCache::bumpVersion();

                \TypechoPlugin\SEOKit\Service\EcosystemBridge::purgeSpeedKitAll();
                \TypechoPlugin\SEOKit\Service\EcosystemBridge::purgeSpeedKitContents([12, 34, 12]);
                \TypechoPlugin\SEOKit\Service\EcosystemBridge::purgeSpeedKitTerm('category', 5);
                \TypechoPlugin\SEOKit\Service\EcosystemBridge::purgeSpeedKitTerm('tag', 9);

                echo json_encode([
                    'v1' => $v1,
                    'v2' => $v2,
                    'calls' => $calls,
                    'backend' => $status['backend'],
                    'groupsWritten' => $groupsWritten,
                    'flushed' => \TypechoPlugin\CacheKit\CacheKit::$flushed,
                    'purgeAllCalls' => \TypechoPlugin\SpeedKit\SpeedKit::$purgeAllCalls,
                    'tagCalls' => \TypechoPlugin\SpeedKit\SpeedKit::$tagCalls
                ]);
            }
            PHP;
        $tmpScript = tempnam(sys_get_temp_dir(), 'seokit-synergy-');
        self::assertIsString($tmpScript);
        file_put_contents($tmpScript, $script);
        try {
            $cmd = sprintf(
                '%s %s %s %s',
                escapeshellarg(PHP_BINARY),
                escapeshellarg($tmpScript),
                escapeshellarg($root),
                escapeshellarg((string) __TYPECHO_ROOT_DIR__)
            );
            $out = [];
            $code = 0;
            exec($cmd, $out, $code);
            self::assertSame(0, $code, implode("\n", $out));
            $decoded = json_decode(implode("\n", $out), true);
            self::assertIsArray($decoded);
            self::assertSame('hello-ck', $decoded['v1']);
            self::assertSame('hello-ck', $decoded['v2']);
            self::assertSame(1, $decoded['calls']);
            self::assertSame('cachekit:redis', $decoded['backend']);
            self::assertSame([EcosystemBridge::CACHE_GROUP_PUBLIC], $decoded['groupsWritten']);
            self::assertSame([EcosystemBridge::CACHE_GROUP_PUBLIC], $decoded['flushed']);
            self::assertSame(1, $decoded['purgeAllCalls']);
            self::assertSame(
                [
                    ['HOME', 'ARCH', 'P12', 'PG12', 'P34', 'PG34'],
                    ['HOME', 'ARCH', 'C5'],
                    ['HOME', 'ARCH', 'T9']
                ],
                $decoded['tagCalls']
            );
        } finally {
            @unlink($tmpScript);
        }
    }

    public function testSynergyInspectReturnsCacheKitAndFourEcosystemItems(): void
    {
        $encode = version_compare(\Typecho\Common::VERSION, '1.3.0', '>=') ? 'json_encode' : 'serialize';
        $this->seedDefaultOptions([
            'plugins' => (string) $encode([
                'activated' => [
                    'SpeedKit' => ['handles' => []],
                    'SecurityKit' => ['handles' => []]
                ],
                'handles' => []
            ])
        ]);

        $inspect = SynergyDetector::inspect(ConfigManager::defaults(), $this->reloadOptions());
        self::assertArrayHasKey('cacheKit', $inspect);
        self::assertArrayHasKey('ecosystem', $inspect);
        self::assertTrue($inspect['speedKitActive']);
        self::assertTrue($inspect['securityKitActive']);
        self::assertFalse($inspect['sitemapExpertActive']);
        self::assertFalse($inspect['cacheKit']['available']);

        $eco = $inspect['ecosystem'];
        self::assertCount(4, $eco);
        self::assertSame(['CacheKit', 'SpeedKit', 'SecurityKit', 'SitemapExpert'], array_keys($eco));
        self::assertSame('CacheKit/panel/console.php', $eco['CacheKit']['panel']);
        self::assertSame('SpeedKit/panel/console.php', $eco['SpeedKit']['panel']);
        self::assertSame('SecurityKit/panel/console.php', $eco['SecurityKit']['panel']);
        self::assertSame('', $eco['SitemapExpert']['panel']);
        self::assertFalse($eco['CacheKit']['active']);
        self::assertTrue($eco['SpeedKit']['active']);
        self::assertTrue($eco['SecurityKit']['active']);
        self::assertFalse($eco['SitemapExpert']['active']);
        foreach ($eco as $item) {
            self::assertArrayHasKey('label', $item);
            self::assertArrayHasKey('active', $item);
            self::assertArrayHasKey('detail', $item);
            self::assertArrayHasKey('panel', $item);
        }
    }
}
