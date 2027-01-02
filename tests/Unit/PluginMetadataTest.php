<?php

declare(strict_types=1);

namespace TypechoPlugin\SEOKit\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Typecho\Plugin;

final class PluginMetadataTest extends TestCase
{
    public function testParseInfoMatchesTypechoContract(): void
    {
        $info = Plugin::parseInfo(dirname(__DIR__, 2) . '/Plugin.php');

        self::assertSame('SEOKit', $info['title']);
        self::assertSame('web.casa', $info['author']);
        self::assertSame('1.2.0', $info['version']);
        self::assertSame('1.2.1', $info['since']);
        self::assertTrue($info['activate']);
        self::assertTrue($info['deactivate']);
        self::assertTrue($info['config']);
        self::assertFalse($info['personalConfig']);
        self::assertLessThanOrEqual(24, strlen($info['title']));
    }
}
