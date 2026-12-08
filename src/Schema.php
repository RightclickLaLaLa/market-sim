<?php
declare(strict_types=1);
namespace MarketSim;

use PDO;

/**
 * Single entry point for installing or resetting the unified 26-table schema, triggers and views.
 * Replaces 10+ scattered migration files and SQL fragments.
 */
final class Schema {
    public const TABLES = [
        'audit_log', 'oauth_store', 'fact_trading_daily', 'price_bars',
        'equity_points', 'round_entries', 'game_rounds', 'event_impacts', 'game_events',
        'api_keys', 'cash_ledger', 'corporate_action_entries', 'corporate_actions',
        'admin_grants', 'short_positions', 'positions', 'orders', 'trade_fills',
        'trade_instructions', 'daily_reference', 'prices', 'market_batches',
        'companies', 'memberships', 'users', 'competitions',
    ];

    /** Installs all 26 tables, 13 triggers/procedures and 4 SQL views. Idempotent. */
    public static function migrate(PDO $db): void {
        self::runSqlFile($db, 'schema.sql');
        self::ensureBackFk($db);
        self::runSqlFile($db, 'triggers.sql');
        $db->exec(file_get_contents(dirname(__DIR__) . '/database/views.sql'));
    }

    /** Drops every table/view in a _test database and installs the clean 26-table schema. */
    public static function resetTest(PDO $db): void {
        $name = (string)$db->query('SELECT DATABASE()')->fetchColumn();
        if (!str_ends_with($name, '_test')) {
            throw new \RuntimeException('Schema::resetTest() requires a _test database.');
        }
        $db->exec('SET FOREIGN_KEY_CHECKS=0');
        foreach ($db->query("SELECT TABLE_NAME, TABLE_TYPE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()")->fetchAll(PDO::FETCH_NUM) as [$t, $type]) {
            $db->exec(($type === 'VIEW' ? 'DROP VIEW IF EXISTS `' : 'DROP TABLE IF EXISTS `') . $t . '`');
        }
        $db->exec('SET FOREIGN_KEY_CHECKS=1');
        self::migrate($db);
    }

    /** Truncates all 26 tables in a _test database (fast reset between tests). */
    public static function truncateTest(PDO $db): void {
        $name = (string)$db->query('SELECT DATABASE()')->fetchColumn();
        if (!str_ends_with($name, '_test')) {
            throw new \RuntimeException('Schema::truncateTest() requires a _test database.');
        }
        $db->exec('SET FOREIGN_KEY_CHECKS=0');
        foreach (self::TABLES as $table) {
            $db->exec("TRUNCATE TABLE `$table`");
        }
        $db->exec('SET FOREIGN_KEY_CHECKS=1');
        AuthLimits::resetFile();
    }

    private static function ensureBackFk(PDO $db): void {
        $exists = (int)$db->query("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'trade_instructions' AND COLUMN_NAME = 'order_id' AND REFERENCED_TABLE_NAME = 'orders'")->fetchColumn();
        if ($exists === 0) {
            $db->exec('ALTER TABLE trade_instructions ADD CONSTRAINT fk_inst_order FOREIGN KEY (order_id) REFERENCES orders(id)');
        }
    }

    private static function runSqlFile(PDO $db, string $file): void {
        $raw = (string)file_get_contents(dirname(__DIR__) . '/database/' . $file);
        foreach (preg_split('/^--;;\s*$/m', $raw) as $stmt) {
            if (trim(preg_replace('/^--.*$/m', '', $stmt)) !== '') {
                $db->exec($stmt);
            }
        }
    }
}
