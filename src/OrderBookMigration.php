<?php
declare(strict_types=1);
namespace MarketSim;
use PDO;
/** Idempotent upgrade from the quote-driven market to the order book; safe to run at every start. */
final class OrderBookMigration {
    public static function migrate(PDO $db): void {
        $role=$db->query("SHOW COLUMNS FROM users LIKE 'role'")->fetch(PDO::FETCH_ASSOC)['Type'];
        if(!str_contains($role,"'bot'"))$db->exec("ALTER TABLE users MODIFY role ENUM('player','admin','bot') NOT NULL DEFAULT 'player'");
        self::statements($db,'orderbook-schema.sql');
        if(!self::column($db,'trade_instructions','filled_quantity')){
            $db->exec('ALTER TABLE trade_instructions ADD COLUMN filled_quantity INT NOT NULL DEFAULT 0 AFTER quantity, ADD CONSTRAINT instructions_filled_range CHECK(filled_quantity>=0 AND filled_quantity<=quantity), ADD CONSTRAINT instructions_limit_price CHECK((order_type=\'limit\')=(limit_price_cents IS NOT NULL)), ADD INDEX book(symbol,status,order_type,side,limit_price_cents,id)');
            $db->exec("UPDATE trade_instructions SET filled_quantity=quantity WHERE status='filled'");
        }
        $source=$db->query("SHOW COLUMNS FROM orders LIKE 'source'")->fetch(PDO::FETCH_ASSOC)['Type'];
        if(!str_contains($source,"'bot'"))$db->exec("ALTER TABLE orders MODIFY source ENUM('user','forced_cover','bot') NOT NULL DEFAULT 'user'");
        if(!self::column($db,'orders','fill_id')){
            // One instruction may now fill many times: executions are unique per (member, instruction key, fill).
            $db->exec('ALTER TABLE orders ADD COLUMN fee_cents BIGINT NOT NULL DEFAULT 0, ADD COLUMN instruction_id BIGINT UNSIGNED NULL, ADD COLUMN fill_id BIGINT UNSIGNED NULL,
                ADD CONSTRAINT orders_fee_nonnegative CHECK(fee_cents>=0),
                ADD CONSTRAINT orders_instruction_fk FOREIGN KEY(instruction_id) REFERENCES trade_instructions(id),
                ADD CONSTRAINT orders_fill_fk FOREIGN KEY(fill_id) REFERENCES trade_fills(id),
                ADD INDEX(instruction_id), ADD UNIQUE KEY member_fill(fill_id,membership_id), ADD INDEX member_key(membership_id,idempotency_key),
                DROP INDEX membership_id');
            $db->exec('UPDATE orders o JOIN trade_instructions i ON i.order_id=o.id SET o.instruction_id=i.id WHERE o.instruction_id IS NULL');
        }
        if(!self::column($db,'prices','fair_cents'))$db->exec("ALTER TABLE prices ADD COLUMN fair_cents INT NULL COMMENT 'hidden fundamental value the house bots quote around'");
        // Price model v4: fundamental anchor and transient sentiment are stored with every quote; each company's
        // long-run value starts at its current price, so the change of model gives nobody a windfall.
        if(!self::column($db,'prices','anchor_cents'))$db->exec("ALTER TABLE prices ADD COLUMN anchor_cents DECIMAL(16,4) NULL COMMENT 'fundamental value in cents, sub-cent precision (price model v4)', ADD COLUMN transient_bps INT NULL COMMENT 'fading sentiment in bps (price model v4)'");
        // Multi-hour trend (2026-12-04); sub-bps precision because it decays by a fraction of a bps per tick.
        if(!self::column($db,'prices','trend_bps'))$db->exec("ALTER TABLE prices ADD COLUMN trend_bps DECIMAL(10,4) NULL COMMENT 'multi-hour sentiment wave in bps (price model v4.1)'");
        if(!self::column($db,'companies','long_run_cents')){$db->exec("ALTER TABLE companies ADD COLUMN long_run_cents INT NULL COMMENT 'value the fundamental slowly returns to'");}
        // News moves the long-run value by fractions of a cent (2026-12-04), so it keeps sub-cent precision like the anchor.
        if(str_starts_with(strtolower($db->query("SHOW COLUMNS FROM companies LIKE 'long_run_cents'")->fetch(PDO::FETCH_ASSOC)['Type']),'int'))$db->exec("ALTER TABLE companies MODIFY long_run_cents DECIMAL(16,4) NULL COMMENT 'value the fundamental slowly returns to; moves with permanent news and a yearly drift'");
        $db->exec('UPDATE companies c SET long_run_cents=COALESCE((SELECT p.price_cents FROM prices p WHERE p.symbol=c.symbol ORDER BY p.batch_id DESC LIMIT 1),c.initial_price_cents) WHERE long_run_cents IS NULL');
        CompanyProfiles::ensureColumns($db);
        // Time in force (2026-12-04). NULL on older rows means the behaviour they were placed with: limit=ROD, market=IOC.
        if(!self::column($db,'trade_instructions','time_in_force'))$db->exec("ALTER TABLE trade_instructions ADD COLUMN time_in_force ENUM('ROD','IOC','FOK') NULL COMMENT 'NULL: limit=ROD, market=IOC', ADD COLUMN protect_price_cents INT NULL COMMENT 'market ROD: price its cash reservation is based on (limit-up of the day)'");
        // Chart volume per bucket reads fills by symbol and time.
        if(!$db->query("SHOW INDEX FROM trade_fills WHERE Key_name='fills_symbol_time'")->fetch())$db->exec('ALTER TABLE trade_fills ADD INDEX fills_symbol_time(competition_id,symbol,created_at)');
        // Latest news (2026-12-05): ORDER BY active_at DESC,id DESC LIMIT n reads this index backwards instead of sorting every event.
        if(!$db->query("SHOW INDEX FROM game_events WHERE Key_name='events_recent'")->fetch())$db->exec('ALTER TABLE game_events ADD INDEX events_recent(competition_id,active_at,id)');
        // TWSE tick sizes (2026-12-04): resting limit orders priced between two ticks can no longer trade; release them.
        $db->exec("UPDATE trade_instructions SET status='cancelled',reserved_cash_cents=0,completed_at=UTC_TIMESTAMP(),reason='tick_size_rules'
            WHERE status='pending' AND order_type='limit' AND limit_price_cents MOD (CASE WHEN limit_price_cents<1000 THEN 1 WHEN limit_price_cents<5000 THEN 5 WHEN limit_price_cents<10000 THEN 10 WHEN limit_price_cents<50000 THEN 50 WHEN limit_price_cents<100000 THEN 100 ELSE 500 END)<>0");
        self::statements($db,'orderbook-guards.sql');
    }
    private static function column(PDO $db,string $table,string $column): bool {
        return (bool)$db->query("SHOW COLUMNS FROM $table LIKE ".$db->quote($column))->fetch();
    }
    private static function statements(PDO $db,string $file): void {
        foreach(preg_split('/^--;;\s*$/m',file_get_contents(dirname(__DIR__).'/database/'.$file)) as $statement){
            if(trim(preg_replace('/^--.*$/m','',$statement))!=='')$db->exec($statement);
        }
    }
}
