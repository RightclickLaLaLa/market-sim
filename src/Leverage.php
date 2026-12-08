<?php
declare(strict_types=1);
namespace MarketSim;

use PDO;

/**
 * Margin leverage (2026-12-08): 1x, 2x, 3x or 5x on buys and shorts.
 * Longs record the borrowed portion in positions.loan_cents; shorts post collateral = ceil(amount / leverage).
 */
final class Leverage {
    public const LEVELS=[1,2,3,5];
    public static function migrate(PDO $db): void {
        if(!$db->query("SHOW COLUMNS FROM positions LIKE 'loan_cents'")->fetch())
            $db->exec("ALTER TABLE positions ADD COLUMN loan_cents BIGINT NOT NULL DEFAULT 0 COMMENT 'borrowed margin loan on leveraged long'");
        if(!$db->query("SHOW COLUMNS FROM trade_instructions LIKE 'leverage'")->fetch())
            $db->exec("ALTER TABLE trade_instructions ADD COLUMN leverage TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '1, 2, 3 or 5x margin multiplier'");
        if(!$db->query("SHOW COLUMNS FROM short_positions LIKE 'leverage'")->fetch())
            $db->exec("ALTER TABLE short_positions ADD COLUMN leverage TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'highest leverage used on this open short'");
    }
    /** Own margin required for $amountCents at $leverage (ceiling division so margin * leverage >= amount). */
    public static function margin(int $amountCents,int $leverage): int {
        return $leverage<=1?$amountCents:intdiv($amountCents+$leverage-1,$leverage);
    }
}
