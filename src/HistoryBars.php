<?php
declare(strict_types=1);
namespace MarketSim;

use PDO;

/**
 * Installs and audits the chart summary tables, all kept in sync by triggers inside the writing transaction:
 * price_bars_1m (1-minute OHLC from prices), price_bars_1h (1-hour OHLC from the minute bars) and
 * fill_volume_1m (shares traded per minute from trade_fills).
 */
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
    /** Set-based hour roll-up of the minute bars; the same definition as procedure refresh_price_bar_1h. */
    private const AGGREGATE_1H=<<<'SQL'
WITH m AS (
 SELECT competition_id, symbol, CAST(DATE_FORMAT(bucket_at,'%Y-%m-%d %H:00:00') AS DATETIME) AS hour_at, open_cents, high_cents, low_cents,
        close_cents, n, first_at, last_at, gap_inside, LAG(last_at) OVER w AS prev_last, ROW_NUMBER() OVER w AS rn_first,
        ROW_NUMBER() OVER (PARTITION BY competition_id, symbol, DATE_FORMAT(bucket_at,'%Y-%m-%d %H') ORDER BY bucket_at DESC) AS rn_last
 FROM price_bars_1m WINDOW w AS (PARTITION BY competition_id, symbol, DATE_FORMAT(bucket_at,'%Y-%m-%d %H') ORDER BY bucket_at))
SELECT competition_id, symbol, hour_at AS bucket_at, MAX(CASE WHEN rn_first=1 THEN open_cents END) AS open_cents, MAX(high_cents) AS high_cents,
       MIN(low_cents) AS low_cents, MAX(CASE WHEN rn_last=1 THEN close_cents END) AS close_cents, SUM(n) AS n, MIN(first_at) AS first_at,
       MAX(last_at) AS last_at, MAX(gap_inside OR COALESCE(TIMESTAMPDIFF(SECOND,prev_last,first_at)>5,0)) AS gap_inside
FROM m GROUP BY competition_id, symbol, hour_at
SQL;
    private const VOLUME="SELECT competition_id, symbol, CAST(DATE_FORMAT(created_at,'%Y-%m-%d %H:%i:00') AS DATETIME) AS bucket_at, SUM(quantity) AS volume, COUNT(*) AS fills FROM trade_fills GROUP BY competition_id, symbol, bucket_at";
    private const VOLUME_COLUMNS='competition_id,symbol,bucket_at,volume,fills';

    /** Idempotent: (re)creates procedure + triggers, and backfills when the table is new or out of step. */
    public static function migrate(PDO $db,bool $forceRebuild=false): void {
        foreach(preg_split('/^--;;\s*$/m',file_get_contents(dirname(__DIR__).'/database/history-bars.sql')) as $statement){
            if(trim(preg_replace('/^--.*$/m','',$statement))!=='')$db->exec($statement);
        }
        // The TIDE index reads every company's minute bars by time, which the (competition, symbol, time) key cannot range-scan.
        if(!$db->query("SHOW INDEX FROM price_bars_1m WHERE Key_name='bars_time'")->fetch())$db->exec('ALTER TABLE price_bars_1m ADD INDEX bars_time(competition_id,bucket_at)');
        // Cheap totals (one index scan each) catch empty, stale or partial summaries; HistoryBars::audit* compare row by row.
        $total=fn(string $sql)=>(string)$db->query($sql)->fetchColumn();
        $quotes=$total('SELECT COUNT(*) FROM prices');$minutes=$total('SELECT COALESCE(SUM(n),0) FROM price_bars_1m');
        if($forceRebuild||$minutes!==$quotes)self::rebuild($db);
        elseif($total('SELECT COALESCE(SUM(n),0) FROM price_bars_1h')!==$minutes)self::rebuildHours($db);
        if($forceRebuild||$total("SELECT CONCAT(COUNT(*),'/',COALESCE(SUM(quantity),0)) FROM trade_fills")!==$total("SELECT CONCAT(COALESCE(SUM(fills),0),'/',COALESCE(SUM(volume),0)) FROM fill_volume_1m"))self::rebuildVolume($db);
    }

    /** Recomputes every bar. Holds the market lock so the worker cannot insert quotes half-way. */
    public static function rebuild(PDO $db): int {
        $db->beginTransaction();
        try{
            $db->query('SELECT id FROM competitions ORDER BY id FOR UPDATE')->fetchAll();
            $db->exec('DELETE FROM price_bars_1m');
            $n=$db->exec('INSERT INTO price_bars_1m('.self::COLUMNS.') '.self::AGGREGATE);
            $db->exec('DELETE FROM price_bars_1h');
            $db->exec('INSERT INTO price_bars_1h('.self::COLUMNS.') '.self::AGGREGATE_1H);
            $db->commit();
            return (int)$n;
        }catch(\Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
    }
    /** Recomputes the hour bars from the minute bars. */
    public static function rebuildHours(PDO $db): int {
        return self::locked($db,function()use($db){$db->exec('DELETE FROM price_bars_1h');return (int)$db->exec('INSERT INTO price_bars_1h('.self::COLUMNS.') '.self::AGGREGATE_1H);});
    }
    /** Recomputes the per-minute volume from the public tape. */
    public static function rebuildVolume(PDO $db): int {
        return self::locked($db,function()use($db){$db->exec('DELETE FROM fill_volume_1m');return (int)$db->exec('INSERT INTO fill_volume_1m('.self::VOLUME_COLUMNS.') '.self::VOLUME);});
    }
    private static function locked(PDO $db,callable $fn): int {
        $db->beginTransaction();
        try{$db->query('SELECT id FROM competitions ORDER BY id FOR UPDATE')->fetchAll();$n=$fn();$db->commit();return $n;}
        catch(\Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
    }
    /** Hour bars that differ from a fresh roll-up of the minute bars (0 = consistent). */
    public static function auditHours(PDO $db): int {return self::diff($db,self::AGGREGATE_1H,'price_bars_1h',self::COLUMNS);}
    /** Minutes whose stored volume differs from the tape (0 = consistent). */
    public static function auditVolume(PDO $db): int {return self::diff($db,self::VOLUME,'fill_volume_1m',self::VOLUME_COLUMNS);}
    private static function diff(PDO $db,string $fresh,string $table,string $c): int {
        return (int)$db->query("WITH fresh AS ($fresh), saved AS (SELECT $c FROM $table),
            diff AS ((SELECT $c FROM fresh EXCEPT SELECT $c FROM saved) UNION ALL (SELECT $c FROM saved EXCEPT SELECT $c FROM fresh))
            SELECT COUNT(*) FROM diff")->fetchColumn();
    }

    /** Rows that differ between the stored bars and a fresh recomputation (0 = consistent). */
    public static function audit(PDO $db): int {
        $c=self::COLUMNS;
        return (int)$db->query("WITH fresh AS (".self::AGGREGATE."), saved AS (SELECT $c FROM price_bars_1m),
            diff AS ((SELECT $c FROM fresh EXCEPT SELECT $c FROM saved) UNION ALL (SELECT $c FROM saved EXCEPT SELECT $c FROM fresh))
            SELECT COUNT(*) FROM diff")->fetchColumn();
    }
}
