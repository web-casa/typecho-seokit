<?php

declare(strict_types=1);

namespace TypechoPlugin\SEOKit\Service;

use Throwable;
use Typecho\Db;
use Typecho\Plugin\Exception as PluginException;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

/**
 * Cross-DB (MySQL/MariaDB, PostgreSQL, SQLite) idempotent schema migrator.
 * Never assumes DDL rolls back inside a transaction; tracks schema version safely.
 */
final class DatabaseMigrator
{
    public const TABLE_META = 'seokit_meta';
    public const TABLE_LINKS = 'seokit_links';
    public const TABLE_REDIRECTS = 'seokit_redirects';
    public const TABLE_LOGS_404 = 'seokit_404_logs';
    public const TABLE_URL_INDEX = 'seokit_url_index';

    public const ALL_TABLES = [
        self::TABLE_META,
        self::TABLE_LINKS,
        self::TABLE_REDIRECTS,
        self::TABLE_LOGS_404,
        self::TABLE_URL_INDEX
    ];

    /** @var bool */
    private static bool $schemaChecked = false;

    /**
     * @throws PluginException
     */
    public static function migrate(?Db $db = null): void
    {
        $db = $db ?? Db::get();
        $driver = self::normalizeDriver($db->getAdapterName());
        $prefix = $db->getPrefix();

        $statements = self::buildCreateStatements($driver, $prefix);
        foreach ($statements as $sql) {
            $db->query($sql, Db::WRITE);
        }

        self::ensureMetaColumns($db, $driver, $prefix . self::TABLE_META);
        self::$schemaChecked = true;
    }

    /**
     * Smooth auto-upgrade guard for overwrite upgrades from v1.0.0 to v1.1.0+.
     * Checks core tables once per request and runs idempotent migrate() when missing.
     */
    public static function ensureSchemaCurrent(?Db $db = null): void
    {
        if (self::$schemaChecked) {
            return;
        }
        try {
            $db = $db ?? Db::get();
            if (!self::tablesExist($db)) {
                self::migrate($db);
            } else {
                $driver = self::normalizeDriver($db->getAdapterName());
                self::ensureMetaColumns($db, $driver, $db->getPrefix() . self::TABLE_META);
                self::$schemaChecked = true;
            }
        } catch (Throwable $e) {
            self::$schemaChecked = true;
            DiagnosticLogger::record('schema_upgrade', $e->getMessage());
        }
    }

    public static function resetSchemaCheckCache(): void
    {
        self::$schemaChecked = false;
    }

    public static function dropAll(?Db $db = null): void
    {
        $db = $db ?? Db::get();
        $driver = self::normalizeDriver($db->getAdapterName());
        $prefix = $db->getPrefix();

        foreach (self::ALL_TABLES as $name) {
            $table = $prefix . $name;
            if ($driver === 'mysql') {
                $db->query('DROP TABLE IF EXISTS `' . $table . '`', Db::WRITE);
            } else {
                $db->query('DROP TABLE IF EXISTS "' . $table . '"', Db::WRITE);
            }
        }
    }

    /**
     * @throws PluginException
     */
    public static function normalizeDriver(string $adapterName): string
    {
        $lower = strtolower($adapterName);
        if (strpos($lower, 'pgsql') !== false || strpos($lower, 'postgres') !== false) {
            return 'pgsql';
        }
        if (strpos($lower, 'sqlite') !== false) {
            return 'sqlite';
        }
        if (strpos($lower, 'mysql') !== false) {
            return 'mysql';
        }

        throw new PluginException(_t('SEOKit 不支持的数据库适配器: %s', $adapterName));
    }

    /**
     * Build idempotent CREATE TABLE & CREATE INDEX SQL list for the target driver.
     * Public so unit tests verify MySQL, PostgreSQL, and SQLite DDL hygiene directly.
     *
     * @return array<int, string>
     */
    public static function buildCreateStatements(string $driver, string $prefix): array
    {
        $tMeta = $prefix . self::TABLE_META;
        $tLinks = $prefix . self::TABLE_LINKS;
        $tRedir = $prefix . self::TABLE_REDIRECTS;
        $t404 = $prefix . self::TABLE_LOGS_404;
        $tUrlIdx = $prefix . self::TABLE_URL_INDEX;

        switch ($driver) {
            case 'mysql':
                return [
                    "CREATE TABLE IF NOT EXISTS `{$tMeta}` (
                        `id` int unsigned NOT NULL AUTO_INCREMENT,
                        `object_type` varchar(16) NOT NULL DEFAULT 'post',
                        `object_id` int unsigned NOT NULL DEFAULT 0,
                        `focus_kw` varchar(191) NOT NULL DEFAULT '',
                        `secondary_kw` varchar(255) NOT NULL DEFAULT '',
                        `seo_title` varchar(255) NOT NULL DEFAULT '',
                        `seo_desc` varchar(500) NOT NULL DEFAULT '',
                        `canonical_url` varchar(500) NOT NULL DEFAULT '',
                        `breadcrumb_title` varchar(191) NOT NULL DEFAULT '',
                        `robots_noindex` tinyint NOT NULL DEFAULT 0,
                        `robots_nofollow` tinyint NOT NULL DEFAULT 0,
                        `robots_noarchive` tinyint NOT NULL DEFAULT 0,
                        `robots_nosnippet` tinyint NOT NULL DEFAULT 0,
                        `sitemap_exclude` tinyint NOT NULL DEFAULT 0,
                        `is_cornerstone` tinyint NOT NULL DEFAULT 0,
                        `schema_type` varchar(48) NOT NULL DEFAULT '',
                        `schema_data` varchar(1000) NOT NULL DEFAULT '',
                        `og_title` varchar(255) NOT NULL DEFAULT '',
                        `og_desc` varchar(500) NOT NULL DEFAULT '',
                        `og_image` varchar(500) NOT NULL DEFAULT '',
                        `twitter_card` varchar(32) NOT NULL DEFAULT '',
                        `geo_summary` varchar(500) NOT NULL DEFAULT '',
                        `geo_takeaways` varchar(1500) NOT NULL DEFAULT '',
                        `seo_score` tinyint NOT NULL DEFAULT -1,
                        `readability_score` tinyint NOT NULL DEFAULT -1,
                        `incoming_links` int unsigned NOT NULL DEFAULT 0,
                        `outgoing_links` int unsigned NOT NULL DEFAULT 0,
                        `updated_at` int unsigned NOT NULL DEFAULT 0,
                        PRIMARY KEY (`id`),
                        UNIQUE KEY `uniq_seokit_obj` (`object_type`, `object_id`),
                        KEY `idx_seokit_focus_kw` (`focus_kw`),
                        KEY `idx_seokit_corner` (`is_cornerstone`),
                        KEY `idx_seokit_inlinks` (`incoming_links`)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
                    "CREATE TABLE IF NOT EXISTS `{$tLinks}` (
                        `id` int unsigned NOT NULL AUTO_INCREMENT,
                        `source_cid` int unsigned NOT NULL DEFAULT 0,
                        `target_cid` int unsigned NOT NULL DEFAULT 0,
                        `anchor_text` varchar(191) NOT NULL DEFAULT '',
                        `created_at` int unsigned NOT NULL DEFAULT 0,
                        PRIMARY KEY (`id`),
                        KEY `idx_seokit_lnk_src` (`source_cid`),
                        KEY `idx_seokit_lnk_tgt` (`target_cid`)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
                    "CREATE TABLE IF NOT EXISTS `{$tRedir}` (
                        `id` int unsigned NOT NULL AUTO_INCREMENT,
                        `path_hash` char(64) NOT NULL DEFAULT '',
                        `source_path` varchar(500) NOT NULL DEFAULT '',
                        `match_type` varchar(16) NOT NULL DEFAULT 'exact',
                        `target_url` varchar(500) NOT NULL DEFAULT '',
                        `status_code` smallint unsigned NOT NULL DEFAULT 301,
                        `hits` int unsigned NOT NULL DEFAULT 0,
                        `last_hit_at` int unsigned NOT NULL DEFAULT 0,
                        `enabled` tinyint NOT NULL DEFAULT 1,
                        `note` varchar(191) NOT NULL DEFAULT '',
                        `created_at` int unsigned NOT NULL DEFAULT 0,
                        PRIMARY KEY (`id`),
                        UNIQUE KEY `uniq_seokit_redir_hash` (`path_hash`),
                        KEY `idx_seokit_redir_en` (`enabled`, `match_type`)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
                    "CREATE TABLE IF NOT EXISTS `{$t404}` (
                        `id` int unsigned NOT NULL AUTO_INCREMENT,
                        `path_hash` char(64) NOT NULL DEFAULT '',
                        `request_path` varchar(255) NOT NULL DEFAULT '',
                        `referer` varchar(255) NOT NULL DEFAULT '',
                        `user_agent` varchar(191) NOT NULL DEFAULT '',
                        `hits` int unsigned NOT NULL DEFAULT 1,
                        `first_seen_at` int unsigned NOT NULL DEFAULT 0,
                        `last_seen_at` int unsigned NOT NULL DEFAULT 0,
                        PRIMARY KEY (`id`),
                        UNIQUE KEY `uniq_seokit_404_hash` (`path_hash`),
                        KEY `idx_seokit_404_last` (`last_seen_at`)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
                    "CREATE TABLE IF NOT EXISTS `{$tUrlIdx}` (
                        `id` int unsigned NOT NULL AUTO_INCREMENT,
                        `object_type` varchar(16) NOT NULL DEFAULT 'post',
                        `object_id` int unsigned NOT NULL DEFAULT 0,
                        `local_path` varchar(500) NOT NULL DEFAULT '',
                        `path_hash` char(64) NOT NULL DEFAULT '',
                        `is_public` tinyint NOT NULL DEFAULT 1,
                        `updated_at` int unsigned NOT NULL DEFAULT 0,
                        PRIMARY KEY (`id`),
                        UNIQUE KEY `uniq_seokit_urlidx_obj` (`object_type`, `object_id`),
                        KEY `idx_seokit_urlidx_hash` (`path_hash`)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
                ];

            case 'pgsql':
                return [
                    "CREATE TABLE IF NOT EXISTS \"{$tMeta}\" (
                        \"id\" serial PRIMARY KEY,
                        \"object_type\" varchar(16) NOT NULL DEFAULT 'post',
                        \"object_id\" integer NOT NULL DEFAULT 0,
                        \"focus_kw\" varchar(191) NOT NULL DEFAULT '',
                        \"secondary_kw\" varchar(255) NOT NULL DEFAULT '',
                        \"seo_title\" varchar(255) NOT NULL DEFAULT '',
                        \"seo_desc\" varchar(500) NOT NULL DEFAULT '',
                        \"canonical_url\" varchar(500) NOT NULL DEFAULT '',
                        \"breadcrumb_title\" varchar(191) NOT NULL DEFAULT '',
                        \"robots_noindex\" smallint NOT NULL DEFAULT 0,
                        \"robots_nofollow\" smallint NOT NULL DEFAULT 0,
                        \"robots_noarchive\" smallint NOT NULL DEFAULT 0,
                        \"robots_nosnippet\" smallint NOT NULL DEFAULT 0,
                        \"sitemap_exclude\" smallint NOT NULL DEFAULT 0,
                        \"is_cornerstone\" smallint NOT NULL DEFAULT 0,
                        \"schema_type\" varchar(48) NOT NULL DEFAULT '',
                        \"schema_data\" varchar(1000) NOT NULL DEFAULT '',
                        \"og_title\" varchar(255) NOT NULL DEFAULT '',
                        \"og_desc\" varchar(500) NOT NULL DEFAULT '',
                        \"og_image\" varchar(500) NOT NULL DEFAULT '',
                        \"twitter_card\" varchar(32) NOT NULL DEFAULT '',
                        \"geo_summary\" varchar(500) NOT NULL DEFAULT '',
                        \"geo_takeaways\" varchar(1500) NOT NULL DEFAULT '',
                        \"seo_score\" smallint NOT NULL DEFAULT -1,
                        \"readability_score\" smallint NOT NULL DEFAULT -1,
                        \"incoming_links\" integer NOT NULL DEFAULT 0,
                        \"outgoing_links\" integer NOT NULL DEFAULT 0,
                        \"updated_at\" integer NOT NULL DEFAULT 0
                    )",
                    "CREATE UNIQUE INDEX IF NOT EXISTS \"uniq_{$tMeta}_obj\" ON \"{$tMeta}\" (\"object_type\", \"object_id\")",
                    "CREATE INDEX IF NOT EXISTS \"idx_{$tMeta}_kw\" ON \"{$tMeta}\" (\"focus_kw\")",
                    "CREATE INDEX IF NOT EXISTS \"idx_{$tMeta}_corner\" ON \"{$tMeta}\" (\"is_cornerstone\")",
                    "CREATE INDEX IF NOT EXISTS \"idx_{$tMeta}_inlinks\" ON \"{$tMeta}\" (\"incoming_links\")",
                    "CREATE TABLE IF NOT EXISTS \"{$tLinks}\" (
                        \"id\" serial PRIMARY KEY,
                        \"source_cid\" integer NOT NULL DEFAULT 0,
                        \"target_cid\" integer NOT NULL DEFAULT 0,
                        \"anchor_text\" varchar(191) NOT NULL DEFAULT '',
                        \"created_at\" integer NOT NULL DEFAULT 0
                    )",
                    "CREATE INDEX IF NOT EXISTS \"idx_{$tLinks}_src\" ON \"{$tLinks}\" (\"source_cid\")",
                    "CREATE INDEX IF NOT EXISTS \"idx_{$tLinks}_tgt\" ON \"{$tLinks}\" (\"target_cid\")",
                    "CREATE TABLE IF NOT EXISTS \"{$tRedir}\" (
                        \"id\" serial PRIMARY KEY,
                        \"path_hash\" char(64) NOT NULL DEFAULT '',
                        \"source_path\" varchar(500) NOT NULL DEFAULT '',
                        \"match_type\" varchar(16) NOT NULL DEFAULT 'exact',
                        \"target_url\" varchar(500) NOT NULL DEFAULT '',
                        \"status_code\" smallint NOT NULL DEFAULT 301,
                        \"hits\" integer NOT NULL DEFAULT 0,
                        \"last_hit_at\" integer NOT NULL DEFAULT 0,
                        \"enabled\" smallint NOT NULL DEFAULT 1,
                        \"note\" varchar(191) NOT NULL DEFAULT '',
                        \"created_at\" integer NOT NULL DEFAULT 0
                    )",
                    "CREATE UNIQUE INDEX IF NOT EXISTS \"uniq_{$tRedir}_hash\" ON \"{$tRedir}\" (\"path_hash\")",
                    "CREATE INDEX IF NOT EXISTS \"idx_{$tRedir}_en\" ON \"{$tRedir}\" (\"enabled\", \"match_type\")",
                    "CREATE TABLE IF NOT EXISTS \"{$t404}\" (
                        \"id\" serial PRIMARY KEY,
                        \"path_hash\" char(64) NOT NULL DEFAULT '',
                        \"request_path\" varchar(255) NOT NULL DEFAULT '',
                        \"referer\" varchar(255) NOT NULL DEFAULT '',
                        \"user_agent\" varchar(191) NOT NULL DEFAULT '',
                        \"hits\" integer NOT NULL DEFAULT 1,
                        \"first_seen_at\" integer NOT NULL DEFAULT 0,
                        \"last_seen_at\" integer NOT NULL DEFAULT 0
                    )",
                    "CREATE UNIQUE INDEX IF NOT EXISTS \"uniq_{$t404}_hash\" ON \"{$t404}\" (\"path_hash\")",
                    "CREATE INDEX IF NOT EXISTS \"idx_{$t404}_last\" ON \"{$t404}\" (\"last_seen_at\")",
                    "CREATE TABLE IF NOT EXISTS \"{$tUrlIdx}\" (
                        \"id\" serial PRIMARY KEY,
                        \"object_type\" varchar(16) NOT NULL DEFAULT 'post',
                        \"object_id\" integer NOT NULL DEFAULT 0,
                        \"local_path\" varchar(500) NOT NULL DEFAULT '',
                        \"path_hash\" char(64) NOT NULL DEFAULT '',
                        \"is_public\" smallint NOT NULL DEFAULT 1,
                        \"updated_at\" integer NOT NULL DEFAULT 0
                    )",
                    "CREATE UNIQUE INDEX IF NOT EXISTS \"uniq_{$tUrlIdx}_obj\" ON \"{$tUrlIdx}\" (\"object_type\", \"object_id\")",
                    "CREATE INDEX IF NOT EXISTS \"idx_{$tUrlIdx}_hash\" ON \"{$tUrlIdx}\" (\"path_hash\")"
                ];

            default:
                return [
                    "CREATE TABLE IF NOT EXISTS \"{$tMeta}\" (
                        \"id\" INTEGER PRIMARY KEY AUTOINCREMENT,
                        \"object_type\" TEXT NOT NULL DEFAULT 'post',
                        \"object_id\" INTEGER NOT NULL DEFAULT 0,
                        \"focus_kw\" TEXT NOT NULL DEFAULT '',
                        \"secondary_kw\" TEXT NOT NULL DEFAULT '',
                        \"seo_title\" TEXT NOT NULL DEFAULT '',
                        \"seo_desc\" TEXT NOT NULL DEFAULT '',
                        \"canonical_url\" TEXT NOT NULL DEFAULT '',
                        \"breadcrumb_title\" TEXT NOT NULL DEFAULT '',
                        \"robots_noindex\" INTEGER NOT NULL DEFAULT 0,
                        \"robots_nofollow\" INTEGER NOT NULL DEFAULT 0,
                        \"robots_noarchive\" INTEGER NOT NULL DEFAULT 0,
                        \"robots_nosnippet\" INTEGER NOT NULL DEFAULT 0,
                        \"sitemap_exclude\" INTEGER NOT NULL DEFAULT 0,
                        \"is_cornerstone\" INTEGER NOT NULL DEFAULT 0,
                        \"schema_type\" TEXT NOT NULL DEFAULT '',
                        \"schema_data\" TEXT NOT NULL DEFAULT '',
                        \"og_title\" TEXT NOT NULL DEFAULT '',
                        \"og_desc\" TEXT NOT NULL DEFAULT '',
                        \"og_image\" TEXT NOT NULL DEFAULT '',
                        \"twitter_card\" TEXT NOT NULL DEFAULT '',
                        \"geo_summary\" TEXT NOT NULL DEFAULT '',
                        \"geo_takeaways\" TEXT NOT NULL DEFAULT '',
                        \"seo_score\" INTEGER NOT NULL DEFAULT -1,
                        \"readability_score\" INTEGER NOT NULL DEFAULT -1,
                        \"incoming_links\" INTEGER NOT NULL DEFAULT 0,
                        \"outgoing_links\" INTEGER NOT NULL DEFAULT 0,
                        \"updated_at\" INTEGER NOT NULL DEFAULT 0
                    )",
                    "CREATE UNIQUE INDEX IF NOT EXISTS \"uniq_{$tMeta}_obj\" ON \"{$tMeta}\" (\"object_type\", \"object_id\")",
                    "CREATE INDEX IF NOT EXISTS \"idx_{$tMeta}_kw\" ON \"{$tMeta}\" (\"focus_kw\")",
                    "CREATE INDEX IF NOT EXISTS \"idx_{$tMeta}_corner\" ON \"{$tMeta}\" (\"is_cornerstone\")",
                    "CREATE INDEX IF NOT EXISTS \"idx_{$tMeta}_inlinks\" ON \"{$tMeta}\" (\"incoming_links\")",
                    "CREATE TABLE IF NOT EXISTS \"{$tLinks}\" (
                        \"id\" INTEGER PRIMARY KEY AUTOINCREMENT,
                        \"source_cid\" INTEGER NOT NULL DEFAULT 0,
                        \"target_cid\" INTEGER NOT NULL DEFAULT 0,
                        \"anchor_text\" TEXT NOT NULL DEFAULT '',
                        \"created_at\" INTEGER NOT NULL DEFAULT 0
                    )",
                    "CREATE INDEX IF NOT EXISTS \"idx_{$tLinks}_src\" ON \"{$tLinks}\" (\"source_cid\")",
                    "CREATE INDEX IF NOT EXISTS \"idx_{$tLinks}_tgt\" ON \"{$tLinks}\" (\"target_cid\")",
                    "CREATE TABLE IF NOT EXISTS \"{$tRedir}\" (
                        \"id\" INTEGER PRIMARY KEY AUTOINCREMENT,
                        \"path_hash\" TEXT NOT NULL DEFAULT '',
                        \"source_path\" TEXT NOT NULL DEFAULT '',
                        \"match_type\" TEXT NOT NULL DEFAULT 'exact',
                        \"target_url\" TEXT NOT NULL DEFAULT '',
                        \"status_code\" INTEGER NOT NULL DEFAULT 301,
                        \"hits\" INTEGER NOT NULL DEFAULT 0,
                        \"last_hit_at\" INTEGER NOT NULL DEFAULT 0,
                        \"enabled\" INTEGER NOT NULL DEFAULT 1,
                        \"note\" TEXT NOT NULL DEFAULT '',
                        \"created_at\" INTEGER NOT NULL DEFAULT 0
                    )",
                    "CREATE UNIQUE INDEX IF NOT EXISTS \"uniq_{$tRedir}_hash\" ON \"{$tRedir}\" (\"path_hash\")",
                    "CREATE INDEX IF NOT EXISTS \"idx_{$tRedir}_en\" ON \"{$tRedir}\" (\"enabled\", \"match_type\")",
                    "CREATE TABLE IF NOT EXISTS \"{$t404}\" (
                        \"id\" INTEGER PRIMARY KEY AUTOINCREMENT,
                        \"path_hash\" TEXT NOT NULL DEFAULT '',
                        \"request_path\" TEXT NOT NULL DEFAULT '',
                        \"referer\" TEXT NOT NULL DEFAULT '',
                        \"user_agent\" TEXT NOT NULL DEFAULT '',
                        \"hits\" INTEGER NOT NULL DEFAULT 1,
                        \"first_seen_at\" INTEGER NOT NULL DEFAULT 0,
                        \"last_seen_at\" INTEGER NOT NULL DEFAULT 0
                    )",
                    "CREATE UNIQUE INDEX IF NOT EXISTS \"uniq_{$t404}_hash\" ON \"{$t404}\" (\"path_hash\")",
                    "CREATE INDEX IF NOT EXISTS \"idx_{$t404}_last\" ON \"{$t404}\" (\"last_seen_at\")",
                    "CREATE TABLE IF NOT EXISTS \"{$tUrlIdx}\" (
                        \"id\" INTEGER PRIMARY KEY AUTOINCREMENT,
                        \"object_type\" TEXT NOT NULL DEFAULT 'post',
                        \"object_id\" INTEGER NOT NULL DEFAULT 0,
                        \"local_path\" TEXT NOT NULL DEFAULT '',
                        \"path_hash\" TEXT NOT NULL DEFAULT '',
                        \"is_public\" INTEGER NOT NULL DEFAULT 1,
                        \"updated_at\" INTEGER NOT NULL DEFAULT 0
                    )",
                    "CREATE UNIQUE INDEX IF NOT EXISTS \"uniq_{$tUrlIdx}_obj\" ON \"{$tUrlIdx}\" (\"object_type\", \"object_id\")",
                    "CREATE INDEX IF NOT EXISTS \"idx_{$tUrlIdx}_hash\" ON \"{$tUrlIdx}\" (\"path_hash\")"
                ];
        }
    }

    /**
     * Check if core tables exist (safe for read-only degradation on direct overwrite upgrades).
     */
    public static function tablesExist(?Db $db = null): bool
    {
        try {
            $db = $db ?? Db::get();
            foreach (self::ALL_TABLES as $name) {
                $db->fetchRow(
                    $db
                        ->select('id')
                        ->from('table.' . $name)
                        ->limit(1)
                );
            }

            return true;
        } catch (Throwable $e) {
            return false;
        }
    }

    private static function ensureMetaColumns(Db $db, string $driver, string $table): void
    {
        $columns = self::getTableColumns($db, $driver, $table);
        $expected = [
            'secondary_kw' => [
                'mysql' => "varchar(255) NOT NULL DEFAULT ''",
                'pgsql' => "varchar(255) NOT NULL DEFAULT ''",
                'sqlite' => "TEXT NOT NULL DEFAULT ''"
            ],
            'breadcrumb_title' => [
                'mysql' => "varchar(191) NOT NULL DEFAULT ''",
                'pgsql' => "varchar(191) NOT NULL DEFAULT ''",
                'sqlite' => "TEXT NOT NULL DEFAULT ''"
            ],
            'twitter_card' => [
                'mysql' => "varchar(32) NOT NULL DEFAULT ''",
                'pgsql' => "varchar(32) NOT NULL DEFAULT ''",
                'sqlite' => "TEXT NOT NULL DEFAULT ''"
            ],
            'geo_summary' => [
                'mysql' => "varchar(500) NOT NULL DEFAULT ''",
                'pgsql' => "varchar(500) NOT NULL DEFAULT ''",
                'sqlite' => "TEXT NOT NULL DEFAULT ''"
            ],
            'geo_takeaways' => [
                'mysql' => "varchar(1500) NOT NULL DEFAULT ''",
                'pgsql' => "varchar(1500) NOT NULL DEFAULT ''",
                'sqlite' => "TEXT NOT NULL DEFAULT ''"
            ],
            'schema_data' => [
                'mysql' => "varchar(1000) NOT NULL DEFAULT ''",
                'pgsql' => "varchar(1000) NOT NULL DEFAULT ''",
                'sqlite' => "TEXT NOT NULL DEFAULT ''"
            ]
        ];

        foreach ($expected as $col => $defs) {
            if (in_array($col, $columns, true)) {
                continue;
            }
            $def = $defs[$driver] ?? $defs['sqlite'];
            if ($driver === 'mysql') {
                $alter = "ALTER TABLE `{$table}` ADD COLUMN `{$col}` {$def}";
            } else {
                $alter = "ALTER TABLE \"{$table}\" ADD COLUMN \"{$col}\" {$def}";
            }
            try {
                $db->query($alter, Db::WRITE);
            } catch (Throwable $e) {
                if (!in_array($col, self::getTableColumns($db, $driver, $table), true)) {
                    throw $e;
                }
            }
        }
    }

    /**
     * @return array<int, string>
     */
    private static function getTableColumns(Db $db, string $driver, string $table): array
    {
        switch ($driver) {
            case 'mysql':
                $rows = $db->fetchAll($db->query("SHOW COLUMNS FROM `{$table}`", Db::WRITE));

                return array_map('strval', array_column($rows, 'Field'));
            case 'pgsql':
                $q = $db
                    ->select('column_name')
                    ->from('information_schema.columns')
                    ->where('table_schema = current_schema()')
                    ->where('table_name = ?', $table);
                $rows = $db->fetchAll($db->query($q, Db::WRITE));

                return array_map('strval', array_column($rows, 'column_name'));
            default:
                $rows = $db->fetchAll($db->query("PRAGMA table_info(\"{$table}\")", Db::WRITE));

                return array_map('strval', array_column($rows, 'name'));
        }
    }
}
