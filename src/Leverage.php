<?php
declare(strict_types=1);
namespace MarketSim;

use PDO;

/**
 * Margin leverage (1x, 2x, 3x or 5x on buys and shorts) plus DB-level CHECK constraints
 * and targeted hot-path indexes for order flow, presence, and margin maintenance.
 */
final class Leverage {
    public const LEVELS = [1, 2, 3, 5];

    public static function migrate(PDO $db): void {
        if (!self::hasColumn($db, 'positions', 'loan_cents')) {
            $db->exec("ALTER TABLE positions ADD COLUMN loan_cents BIGINT NOT NULL DEFAULT 0 COMMENT 'borrowed margin loan on leveraged long'");
        }
        if (!self::hasColumn($db, 'trade_instructions', 'leverage')) {
            $db->exec("ALTER TABLE trade_instructions ADD COLUMN leverage TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '1, 2, 3 or 5x margin multiplier'");
        }
        if (!self::hasColumn($db, 'short_positions', 'leverage')) {
            $db->exec("ALTER TABLE short_positions ADD COLUMN leverage TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'highest leverage used on this open short'");
        }

        // Database-enforced invariants for margin loans and leverage tiers.
        self::addCheck($db, 'positions', 'positions_loan_nonnegative', 'loan_cents >= 0');
        self::addCheck($db, 'trade_instructions', 'instructions_leverage_valid', 'leverage IN (1, 2, 3, 5)');
        self::addCheck($db, 'short_positions', 'shorts_leverage_valid', 'leverage IN (1, 2, 3, 5)');

        // Targeted hot-path indexes (every tick, presence poll, activity feed, margin check).
        self::addIndex($db, 'orders', 'orders_source_batch', '(source, batch_id, symbol)');
        self::addIndex($db, 'orders', 'orders_source_symbol_id', '(source, symbol, id)');
        self::addIndex($db, 'users', 'users_last_seen', '(last_seen_at)');
        self::addIndex($db, 'positions', 'positions_leveraged', '(loan_cents, membership_id, symbol)');
        self::addIndex($db, 'trade_instructions', 'instructions_member_recent', '(membership_id, status, id)');
    }

    /** Own margin required for $amountCents at $leverage (ceiling division so margin * leverage >= amount). */
    public static function margin(int $amountCents, int $leverage): int {
        return $leverage <= 1 ? $amountCents : intdiv($amountCents + $leverage - 1, $leverage);
    }

    private static function hasColumn(PDO $db, string $table, string $column): bool {
        return (bool)$db->query("SHOW COLUMNS FROM `{$table}` LIKE " . $db->quote($column))->fetch();
    }

    private static function addIndex(PDO $db, string $table, string $name, string $columns): void {
        if (!$db->query("SHOW INDEX FROM `{$table}` WHERE Key_name = " . $db->quote($name))->fetch()) {
            $db->exec("ALTER TABLE `{$table}` ADD INDEX `{$name}` {$columns}");
        }
    }

    private static function addCheck(PDO $db, string $table, string $name, string $expr): void {
        $q = $db->prepare('SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ? AND CONSTRAINT_TYPE = \'CHECK\'');
        $q->execute([$table, $name]);
        if (!$q->fetch()) {
            $db->exec("ALTER TABLE `{$table}` ADD CONSTRAINT `{$name}` CHECK ({$expr})");
        }
    }
}
