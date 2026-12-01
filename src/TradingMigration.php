<?php
declare(strict_types=1);
namespace MarketSim;
use PDO;
final class TradingMigration {
    public static function migrate(PDO $db): void {
        $type=$db->query("SHOW COLUMNS FROM orders LIKE 'side'")->fetch(PDO::FETCH_ASSOC)['Type'];
        if(!str_contains($type,"'short'"))$db->exec("ALTER TABLE orders MODIFY side ENUM('buy','sell','short','cover') NOT NULL");
        if(!$db->query("SHOW COLUMNS FROM orders LIKE 'source'")->fetch())$db->exec("ALTER TABLE orders ADD COLUMN source ENUM('user','forced_cover') NOT NULL DEFAULT 'user'");
        $db->exec(file_get_contents(dirname(__DIR__).'/database/trading-schema.sql'));
    }
}
