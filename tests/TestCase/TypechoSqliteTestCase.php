<?php

declare(strict_types=1);

namespace TypechoPlugin\SEOKit\Tests\TestCase;

use PHPUnit\Framework\TestCase;
use Typecho\Common;
use Typecho\Date;
use Typecho\Db;
use Typecho\Request;
use Typecho\Response;
use Typecho\Router;
use Typecho\Widget;
use TypechoPlugin\SEOKit\Service\DatabaseMigrator;
use Widget\Options;

abstract class TypechoSqliteTestCase extends TestCase
{
    /** @var Db */
    protected Db $db;

    /** @var string */
    private string $baseTmp = '';

    /** @var string */
    private string $dbFile = '';

    protected function setUp(): void
    {
        parent::setUp();

        Widget::destroy();
        Date::$serverTimeStamp = 0;
        Date::setTimezoneOffset(0);
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/';
        $_GET = [];
        $_POST = [];
        $_REQUEST = [];

        Response::getInstance()->endSandbox();
        Response::getInstance()->clean();
        Request::getInstance()->endSandbox();

        $this->baseTmp = (string) tempnam(sys_get_temp_dir(), 'te-seokit-db-');
        $this->dbFile = $this->baseTmp . '.db';

        $this->db = new Db('Pdo_SQLite', 'typecho_');
        $this->db->addServer(['file' => $this->dbFile], Db::READ | Db::WRITE);
        Db::set($this->db);

        $schemaSql = (string) file_get_contents(__TYPECHO_ROOT_DIR__ . '/install/SQLite.sql');
        foreach (explode(';', $schemaSql) as $statement) {
            $statement = trim($statement, " \f\n\r\t\v\x00");
            if ($statement !== '') {
                $this->db->query($statement, Db::WRITE);
            }
        }

        $this->seedDefaultOptions();
        DatabaseMigrator::migrate($this->db);
    }

    protected function tearDown(): void
    {
        Widget::destroy();
        Response::getInstance()->endSandbox();
        Response::getInstance()->clean();
        Request::getInstance()->endSandbox();
        $this->db->flushPool();

        @unlink($this->dbFile);
        @unlink($this->baseTmp);

        parent::tearDown();
    }

    /**
     * @param array<string, string> $overrides
     */
    protected function seedDefaultOptions(array $overrides = []): Options
    {
        $routing = [
            'index' => ['url' => '/', 'widget' => '\Widget\Archive', 'action' => 'render'],
            'archive' => ['url' => '/blog/', 'widget' => '\Widget\Archive', 'action' => 'render'],
            'do' => ['url' => '/action/[action:alpha]', 'widget' => '\Widget\Action', 'action' => 'action'],
            'post' => ['url' => '/archives/[cid:digital]/', 'widget' => '\Widget\Archive', 'action' => 'render'],
            'attachment' => [
                'url' => '/attachment/[cid:digital]/',
                'widget' => '\Widget\Archive',
                'action' => 'render'
            ],
            'category' => ['url' => '/category/[slug]/', 'widget' => '\Widget\Archive', 'action' => 'render'],
            'tag' => ['url' => '/tag/[slug]/', 'widget' => '\Widget\Archive', 'action' => 'render'],
            'author' => ['url' => '/author/[uid:digital]/', 'widget' => '\Widget\Archive', 'action' => 'render'],
            'search' => ['url' => '/search/[keywords]/', 'widget' => '\Widget\Archive', 'action' => 'render'],
            'index_page' => ['url' => '/page/[page:digital]/', 'widget' => '\Widget\Archive', 'action' => 'render'],
            'category_page' => [
                'url' => '/category/[slug]/[page:digital]/',
                'widget' => '\Widget\Archive',
                'action' => 'render'
            ],
            'tag_page' => ['url' => '/tag/[slug]/[page:digital]/', 'widget' => '\Widget\Archive', 'action' => 'render'],
            'author_page' => [
                'url' => '/author/[uid:digital]/[page:digital]/',
                'widget' => '\Widget\Archive',
                'action' => 'render'
            ],
            'archive_year_page' => [
                'url' => '/[year:digital:4]/page/[page:digital]/',
                'widget' => '\Widget\Archive',
                'action' => 'render'
            ],
            'archive_month_page' => [
                'url' => '/[year:digital:4]/[month:digital:2]/page/[page:digital]/',
                'widget' => '\Widget\Archive',
                'action' => 'render'
            ],
            'archive_day_page' => [
                'url' => '/[year:digital:4]/[month:digital:2]/[day:digital:2]/page/[page:digital]/',
                'widget' => '\Widget\Archive',
                'action' => 'render'
            ],
            'feed' => ['url' => '/feed[feed:string:0]', 'widget' => '\Widget\Archive', 'action' => 'feed'],
            'page' => ['url' => '/[slug].html', 'widget' => '\Widget\Archive', 'action' => 'render']
        ];

        $encode = static function (array $value): string {
            return version_compare(Common::VERSION, '1.3.0', '>=') ? (string) json_encode($value) : serialize($value);
        };

        $defaults = [
            'title' => 'SEOKit 测试博客',
            'description' => '专注于 Typecho 性能优化与 SEO 实战',
            'siteUrl' => 'https://example.com',
            'rewrite' => '1',
            'timezone' => '28800',
            'charset' => 'UTF-8',
            'contentType' => 'text/html',
            'lang' => 'zh_CN',
            'theme' => 'default',
            'installed' => '1',
            'secret' => '0123456789abcdef0123456789abcdef',
            'routingTable' => $encode($routing),
            'actionTable' => $encode([]),
            'panelTable' => $encode([]),
            'plugins' => $encode(['activated' => [], 'handles' => []]),
            'defaultAllowComment' => '1',
            'defaultAllowPing' => '1',
            'defaultAllowFeed' => '1',
            'postDateFormat' => 'Y-m-d'
        ];

        $merged = array_merge($defaults, $overrides);
        foreach ($merged as $name => $value) {
            $exists = $this->db->fetchRow(
                $this->db->select('name')->from('table.options')->where('name = ? AND user = ?', $name, 0)
            );
            if ($exists) {
                $this->db->query(
                    $this->db
                        ->update('table.options')
                        ->rows(['value' => $value])
                        ->where('name = ? AND user = ?', $name, 0)
                );
            } else {
                $this->db->query($this->db
                    ->insert('table.options')
                    ->rows(['name' => $name, 'user' => 0, 'value' => $value]));
            }
        }

        return $this->reloadOptions();
    }

    protected function reloadOptions(): Options
    {
        Widget::destroy();
        $options = Options::alloc();
        Date::setTimezoneOffset((int) $options->timezone);
        Router::setRoutes($options->routingTable);

        return $options;
    }

    /**
     * @param array<string, mixed> $row
     */
    protected function insertContent(array $row): int
    {
        $defaults = [
            'title' => '示例文章',
            'slug' => 'sample-' . bin2hex(random_bytes(3)),
            'created' => time() - 3600,
            'modified' => time() - 1800,
            'text' => '<!--markdown-->这是用于测试的一篇示例文章内容。',
            'order' => 0,
            'authorId' => 1,
            'template' => null,
            'type' => 'post',
            'status' => 'publish',
            'password' => null,
            'commentsNum' => 0,
            'allowComment' => '1',
            'allowPing' => '1',
            'allowFeed' => '1',
            'parent' => 0
        ];

        return (int) $this->db->query($this->db->insert('table.contents')->rows(array_merge($defaults, $row)));
    }

    /**
     * @param array<string, mixed> $row
     */
    protected function insertUser(array $row = []): int
    {
        $defaults = [
            'name' => 'user_' . bin2hex(random_bytes(3)),
            'password' => 'hash',
            'mail' => 'u-' . bin2hex(random_bytes(3)) . '@example.com',
            'url' => 'https://example.com',
            'screenName' => '测试作者',
            'created' => time() - 86400,
            'activated' => time(),
            'logged' => time(),
            'group' => 'administrator',
            'authCode' => bin2hex(random_bytes(16))
        ];

        return (int) $this->db->query($this->db->insert('table.users')->rows(array_merge($defaults, $row)));
    }

    /**
     * @param array<string, mixed> $row
     */
    protected function insertMeta(array $row): int
    {
        $defaults = [
            'name' => '分类',
            'slug' => 'cat-' . bin2hex(random_bytes(3)),
            'type' => 'category',
            'description' => '分类描述',
            'count' => 0,
            'order' => 0,
            'parent' => 0
        ];

        return (int) $this->db->query($this->db->insert('table.metas')->rows(array_merge($defaults, $row)));
    }

    protected function attachMeta(int $cid, int $mid): void
    {
        $this->db->query($this->db->insert('table.relationships')->rows(['cid' => $cid, 'mid' => $mid]));
    }
}
