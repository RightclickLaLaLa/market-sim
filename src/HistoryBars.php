<?php
declare(strict_types=1);
namespace MarketSim;

use PDO;

/** Installs and audits price_bars_1m (1-minute OHLC kept in sync with prices by triggers). */
final class HistoryBars {
    /** Set-based aggregate of every minute; the same definition the trigger procedure applies to one minute. */
    private const AGGREGATE=<<<'SQL'
WITH raw AS (
 SELECT b.competition_id, p.symbol, b.slot_at, p.price_cents, CAST(DATE_FORMAT(b.slot_at,'%Y-%m-%d %H:%i:00') AS DATETIME) AS bucket_at,
        LAG(b.slot_at) OVER w AS prev_at, ROW_NUMBER() OVER w AS rn_first,
        ROW_NUMBER() OVER (PARTITION BY b.competition_id, p.symbol, DATE_FORMAT(b.slot_at,'%Y-%m-%d %H:%i:00') ORDER BY b.slot_at DESC) AS rn_last
 FROM market_batches b JOIN prices p ON p.batch_id=b.id
 WINDOW w AS (PARTITION BY b.competition_id, p.symbol, DATE_FORMAT(b.slot_at,'%Y-%m-%d %H:%i:00') ORDER BY b.slot_at))
SELECT competition_id, symbol, bucket_at, MAX(CASE WHEN rn_first=1 THEN price_cents END) AS open_cents, MAX(price_cents) AS high_cents,
       MIN(price_cents) AS low_cents, MAX(CASE WHEN rn_last=1 THEN price_cents END) AS close_cents, COUNT(*) AS n,
       MIN(slot_at) AS first_at, MAX(slot_at) AS last_at, COALESCE(MAX(TIMESTAMPDIFF(SECOND,prev_at,slot_at)>5),0) AS gap_inside
FROM raw GROUP BY competition_id, symbol, bucket_at
SQL;
    private const COLUMNS='competition_id,symbol,bucket_at,open_cents,high_cents,low_cents,close_cents,n,first_at,last_at,gap_inside';

    /** Idempotent: (re)creates procedure + triggers, and backfills when the table is new or out of step. */
    public static function migrate(PDO $db,bool $forceRebuild=false): void {
        foreach(preg_split('/^--;;\s*$/m',file_get_contents(dirname(__DIR__).'/database/history-bars.sql')) as $statement){
            if(trim(preg_replace('/^--.*$/m','',$statement))!=='')$db->exec($statement);
        }
        $bars=(int)$db->query('SELECT COUNT(*) FROM price_bars_1m')->fetchColumn();
        $prices=(int)$db->query('SELECT COUNT(*) FROM prices')->fetchColumn();
        if($forceRebuild||($bars===0)!==($prices===0))self::rebuild($db);
    }

    /** Recomputes every bar. Holds the market lock so the worker cannot insert quotes half-way. */
    public static function rebuild(PDO $db): int {
        $db->beginTransaction();
        try{
            $db->query('SELECT id FROM competitions ORDER BY id FOR UPDATE')->fetchAll();
            $db->exec('DELETE FROM price_bars_1m');
            $n=$db->exec('INSERT INTO price_bars_1m('.self::COLUMNS.') '.self::AGGREGATE);
            $db->commit();
            return (int)$n;
        }catch(\Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
    }

    /** Rows that differ between the stored bars and a fresh recomputation (0 = consistent). */
    public static function audit(PDO $db): int {
        $c=self::COLUMNS;
        return (int)$db->query("WITH fresh AS (".self::AGGREGATE."), saved AS (SELECT $c FROM price_bars_1m),
            diff AS ((SELECT $c FROM fresh EXCEPT SELECT $c FROM saved) UNION ALL (SELECT $c FROM saved EXCEPT SELECT $c FROM fresh))
            SELECT COUNT(*) FROM diff")->fetchColumn();
    }
}
