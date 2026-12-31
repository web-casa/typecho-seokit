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
    protected string $dbAdapter = 'Pdo_SQLite';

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

        $adapterEnv = getenv('SEOKIT_TEST_DB_ADAPTER');
        $this->dbAdapter = is_string($adapterEnv) && $adapterEnv !== '' ? $adapterEnv : 'Pdo_SQLite';

        $this->db = new Db($this->dbAdapter, 'typecho_');
        if ($this->dbAdapter === 'Pdo_SQLite') {
            $this->baseTmp = (string) tempnam(sys_get_temp_dir(), 'te-seokit-db-');
            $this->dbFile = $this->baseTmp . '.db';
            $this->db->addServer(['file' => $this->dbFile], Db::READ | Db::WRITE);
        } else {
            $host = $this->envOrDefault('SEOKIT_TEST_DB_HOST', '127.0.0.1');
            $defaultPort = $this->dbAdapter === 'Pdo_Pgsql' ? 5432 : 3306;
            $portEnv = getenv('SEOKIT_TEST_DB_PORT');
            $port = is_string($portEnv) && is_numeric($portEnv) ? (int) $portEnv : $defaultPort;
            $user = $this->envOrDefault('SEOKIT_TEST_DB_USER', 'seokit_test');
            $pass = getenv('SEOKIT_TEST_DB_PASS');
            $name = $this->envOrDefault('SEOKIT_TEST_DB_NAME', 'seokit_test');
            $serverCfg = [
                'host' => $host,
                'port' => $port,
                'user' => $user,
                'password' => is_string($pass) ? $pass : '',
                'database' => $name,
                'charset' => $this->dbAdapter === 'Pdo_Pgsql' ? 'utf8' : 'utf8mb4'
            ];
            if ($this->dbAdapter === 'Pdo_Mysql') {
                $serverCfg['engine'] = 'InnoDB';
            }
            $this->db->addServer($serverCfg, Db::READ | Db::WRITE);
        }
        Db::set($this->db);

        $this->prepareSchema();
        $this->seedDefaultOptions();
        DatabaseMigrator::resetSchemaCheckCache();
        DatabaseMigrator::migrate($this->db);
    }

    protected function tearDown(): void
    {
        Widget::destroy();
        Response::getInstance()->endSandbox();
        Response::getInstance()->clean();
        Request::getInstance()->endSandbox();
        $this->db->flushPool();

        if ($this->dbAdapter === 'Pdo_SQLite') {
            if ($this->dbFile !== '') {
                @unlink($this->dbFile);
            }
            if ($this->baseTmp !== '') {
                @unlink($this->baseTmp);
            }
        }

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
        $merged['seokit_test_harness_marker'] = '1';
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

        $id = (int) $this->db->query($this->db->insert('table.contents')->rows(array_merge($defaults, $row)));
        if ($this->dbAdapter === 'Pdo_Pgsql' && isset($row['cid'])) {
            $this->syncPgSequence('typecho_contents_seq', 'typecho_contents', 'cid');
        }

        return $id;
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

        $id = (int) $this->db->query($this->db->insert('table.users')->rows(array_merge($defaults, $row)));
        if ($this->dbAdapter === 'Pdo_Pgsql' && isset($row['uid'])) {
            $this->syncPgSequence('typecho_users_seq', 'typecho_users', 'uid');
        }

        return $id;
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

        $id = (int) $this->db->query($this->db->insert('table.metas')->rows(array_merge($defaults, $row)));
        if ($this->dbAdapter === 'Pdo_Pgsql' && isset($row['mid'])) {
            $this->syncPgSequence('typecho_metas_seq', 'typecho_metas', 'mid');
        }

        return $id;
    }

    protected function attachMeta(int $cid, int $mid): void
    {
        $this->db->query($this->db->insert('table.relationships')->rows(['cid' => $cid, 'mid' => $mid]));
    }

    private function prepareSchema(): void
    {
        $coreTables = ['comments', 'contents', 'fields', 'metas', 'options', 'relationships', 'users'];

        if ($this->dbAdapter === 'Pdo_SQLite') {
            $schemaSql = (string) file_get_contents(__TYPECHO_ROOT_DIR__ . '/install/SQLite.sql');
            $this->execSqlStatements($schemaSql);

            return;
        }

        if ($this->dbAdapter === 'Pdo_Mysql') {
            $this->assertSafeExternalDb();
            $existing = $this->db->fetchRow($this->db->query("SHOW TABLES LIKE 'typecho_contents'", Db::WRITE));
            if (is_array($existing) && $existing !== []) {
                $this->assertHarnessMarker('table.options');
                $this->db->query('SET FOREIGN_KEY_CHECKS = 0', Db::WRITE);
                foreach (array_merge($coreTables, DatabaseMigrator::ALL_TABLES) as $tbl) {
                    $full = 'typecho_' . $tbl;
                    $row = $this->db->fetchRow($this->db->query("SHOW TABLES LIKE '{$full}'", Db::WRITE));
                    if (is_array($row) && $row !== []) {
                        $this->db->query("TRUNCATE TABLE `{$full}`", Db::WRITE);
                    }
                }
                $this->db->query('SET FOREIGN_KEY_CHECKS = 1', Db::WRITE);

                return;
            }

            $schemaSql = (string) file_get_contents(__TYPECHO_ROOT_DIR__ . '/install/Mysql.sql');
            $schemaSql = str_replace(['%engine%', '%charset%'], ['InnoDB', 'utf8mb4'], $schemaSql);
            $this->execSqlStatements($schemaSql);

            return;
        }

        // PostgreSQL (Typecho uses explicit typecho_*_seq sequences rather than SERIAL/OWNED BY).
        $this->assertSafeExternalDb();
        $reg = $this->db->fetchRow($this->db->query("SELECT to_regclass('public.typecho_contents') AS t", Db::WRITE));
        if (is_array($reg) && ($reg['t'] ?? null) !== null) {
            $this->assertHarnessMarker('table.options');
            $present = [];
            foreach (array_merge($coreTables, DatabaseMigrator::ALL_TABLES) as $tbl) {
                $full = 'typecho_' . $tbl;
                $check = $this->db->fetchRow($this->db->query("SELECT to_regclass('public.{$full}') AS t", Db::WRITE));
                if (is_array($check) && ($check['t'] ?? null) !== null) {
                    $present[] = '"' . $full . '"';
                }
            }
            if ($present !== []) {
                $this->db->query('TRUNCATE TABLE ' . implode(', ', $present) . ' RESTART IDENTITY CASCADE', Db::WRITE);
            }
            foreach ([
                'typecho_comments_seq',
                'typecho_contents_seq',
                'typecho_metas_seq',
                'typecho_users_seq'
            ] as $seq) {
                $this->db->query("ALTER SEQUENCE \"{$seq}\" RESTART WITH 1", Db::WRITE);
            }

            return;
        }

        $schemaSql = (string) file_get_contents(__TYPECHO_ROOT_DIR__ . '/install/Pgsql.sql');
        $this->execSqlStatements($schemaSql);
    }

    private function assertSafeExternalDb(): void
    {
        if (getenv('SEOKIT_TEST_DB_ALLOW_TRUNCATE') !== '1') {
            throw new \RuntimeException(
                'Refusing to reset external test database without SEOKIT_TEST_DB_ALLOW_TRUNCATE=1.'
            );
        }
        $dbName = $this->envOrDefault('SEOKIT_TEST_DB_NAME', 'seokit_test');
        if (preg_match('/^seokit_test(?:_[a-zA-Z0-9_]+)?$/', $dbName) !== 1) {
            throw new \RuntimeException('Refusing to reset external database whose name does not match /^seokit_test(?:_|$)/: '
            . $dbName);
        }
    }

    private function assertHarnessMarker(string $optionsTable): void
    {
        $marker = $this->db->fetchRow(
            $this->db
                ->select('value')
                ->from($optionsTable)
                ->where('name = ? AND user = ?', 'seokit_test_harness_marker', 0)
                ->limit(1)
        );
        if (!is_array($marker) || ($marker['value'] ?? '') !== '1') {
            throw new \RuntimeException(
                'Refusing to truncate pre-existing database without seokit_test_harness_marker=1.'
            );
        }
    }

    private function execSqlStatements(string $schemaSql): void
    {
        $lines = preg_split('/\r\n|\r|\n/', $schemaSql);
        $cleanLines = [];
        foreach (is_array($lines) ? $lines : [] as $line) {
            $trimmed = ltrim($line);
            if ($trimmed === '' || strpos($trimmed, '--') === 0) {
                continue;
            }
            $cleanLines[] = $line;
        }
        $cleanSql = implode("\n", $cleanLines);
        foreach (explode(';', $cleanSql) as $statement) {
            $statement = trim($statement, " \f\n\r\t\v\x00");
            if ($statement !== '') {
                $this->db->query($statement, Db::WRITE);
            }
        }
    }

    private function syncPgSequence(string $seq, string $table, string $pk): void
    {
        $this->db->query(
            "SELECT setval('{$seq}', GREATEST(1, (SELECT COALESCE(MAX(\"{$pk}\"), 1) FROM \"{$table}\")), true)",
            Db::WRITE
        );
    }

    private function envOrDefault(string $key, string $default): string
    {
        $val = getenv($key);

        return is_string($val) && $val !== '' ? $val : $default;
    }
}
