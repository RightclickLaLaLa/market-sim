<?php
declare(strict_types=1);
namespace MarketSim;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/** Rebuilds and audits the unified price_bars table (1m / 1h OHLC + per-minute volume). */
final class HistoryBars {
    private const AGGREGATE = <<<'SQL'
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
    private const COLUMNS = 'competition_id,symbol,bucket_at,open_cents,high_cents,low_cents,close_cents,n,first_at,last_at,gap_inside';
    private const AGGREGATE_1H = <<<'SQL'
WITH m AS (
 SELECT competition_id, symbol, CAST(DATE_FORMAT(bucket_at,'%Y-%m-%d %H:00:00') AS DATETIME) AS hour_at, open_cents, high_cents, low_cents,
        close_cents, n, first_at, last_at, gap_inside, LAG(last_at) OVER w AS prev_last, ROW_NUMBER() OVER w AS rn_first,
        ROW_NUMBER() OVER (PARTITION BY competition_id, symbol, DATE_FORMAT(bucket_at,'%Y-%m-%d %H') ORDER BY bucket_at DESC) AS rn_last
 FROM price_bars WHERE timeframe='1m' AND n>0
 WINDOW w AS (PARTITION BY competition_id, symbol, DATE_FORMAT(bucket_at,'%Y-%m-%d %H') ORDER BY bucket_at))
SELECT competition_id, symbol, hour_at AS bucket_at, MAX(CASE WHEN rn_first=1 THEN open_cents END) AS open_cents, MAX(high_cents) AS high_cents,
       MIN(low_cents) AS low_cents, MAX(CASE WHEN rn_last=1 THEN close_cents END) AS close_cents, SUM(n) AS n, MIN(first_at) AS first_at,
       MAX(last_at) AS last_at, MAX(gap_inside OR COALESCE(TIMESTAMPDIFF(SECOND,prev_last,first_at)>5,0)) AS gap_inside
FROM m GROUP BY competition_id, symbol, hour_at
SQL;
    private const VOLUME = "SELECT competition_id, symbol, CAST(DATE_FORMAT(created_at,'%Y-%m-%d %H:%i:00') AS DATETIME) AS bucket_at, SUM(quantity) AS volume, COUNT(*) AS fills FROM trade_fills GROUP BY competition_id, symbol, bucket_at";
    private const VOLUME_COLUMNS = 'competition_id,symbol,bucket_at,volume,fills';

    public static function migrate(PDO $db, bool $forceRebuild = false): void {
        Schema::migrate($db);
        $total = fn(string $sql) => (string)$db->query($sql)->fetchColumn();
        $quotes = $total('SELECT COUNT(*) FROM prices');
        $minutes = $total("SELECT COALESCE(SUM(n),0) FROM price_bars WHERE timeframe='1m'");
        if ($forceRebuild || $minutes !== $quotes) self::rebuild($db);
        elseif ($total("SELECT COALESCE(SUM(n),0) FROM price_bars WHERE timeframe='1h'") !== $minutes) self::rebuildHours($db);
        if ($forceRebuild || $total("SELECT CONCAT(COUNT(*),'/',COALESCE(SUM(quantity),0)) FROM trade_fills") !== $total("SELECT CONCAT(COALESCE(SUM(fills),0),'/',COALESCE(SUM(volume),0)) FROM price_bars WHERE timeframe='1m'")) self::rebuildVolume($db);
    }

    public static function rebuild(PDO $db): int {
        return self::locked($db, function () use ($db): int {
            $db->exec('DELETE FROM price_bars');
            $n = (int)$db->exec("INSERT INTO price_bars(competition_id,symbol,timeframe,bucket_at,open_cents,high_cents,low_cents,close_cents,n,first_at,last_at,gap_inside)
                SELECT competition_id,symbol,'1m',bucket_at,open_cents,high_cents,low_cents,close_cents,n,first_at,last_at,gap_inside FROM (" . self::AGGREGATE . ") a");
            self::applyVolume($db);
            $db->exec("INSERT INTO price_bars(competition_id,symbol,timeframe,bucket_at,open_cents,high_cents,low_cents,close_cents,n,first_at,last_at,gap_inside)
                SELECT competition_id,symbol,'1h',bucket_at,open_cents,high_cents,low_cents,close_cents,n,first_at,last_at,gap_inside FROM (" . self::AGGREGATE_1H . ") h");
            return $n;
        });
    }

    public static function rebuildHours(PDO $db): int {
        return self::locked($db, function () use ($db): int {
            $db->exec("DELETE FROM price_bars WHERE timeframe='1h'");
            return (int)$db->exec("INSERT INTO price_bars(competition_id,symbol,timeframe,bucket_at,open_cents,high_cents,low_cents,close_cents,n,first_at,last_at,gap_inside)
                SELECT competition_id,symbol,'1h',bucket_at,open_cents,high_cents,low_cents,close_cents,n,first_at,last_at,gap_inside FROM (" . self::AGGREGATE_1H . ") h");
        });
    }

    public static function rebuildVolume(PDO $db): int {
        return self::locked($db, function () use ($db): int {
            $db->exec("UPDATE price_bars SET volume=0, fills=0 WHERE timeframe='1m'");
            $db->exec("DELETE FROM price_bars WHERE timeframe='1m' AND n=0");
            return self::applyVolume($db);
        });
    }

    private static function applyVolume(PDO $db): int {
        return (int)$db->exec("INSERT INTO price_bars(competition_id,symbol,timeframe,bucket_at,open_cents,high_cents,low_cents,close_cents,n,first_at,last_at,gap_inside,volume,fills)
            SELECT competition_id,symbol,'1m',CAST(DATE_FORMAT(created_at,'%Y-%m-%d %H:%i:00') AS DATETIME),MIN(price_cents),MAX(price_cents),MIN(price_cents),MAX(price_cents),0,MIN(created_at),MAX(created_at),0,SUM(quantity),COUNT(*)
            FROM trade_fills GROUP BY competition_id,symbol,CAST(DATE_FORMAT(created_at,'%Y-%m-%d %H:%i:00') AS DATETIME)
            ON DUPLICATE KEY UPDATE volume=VALUES(volume), fills=VALUES(fills)");
    }

    private static function locked(PDO $db, callable $fn): int {
        $db->beginTransaction();
        try { $db->query('SELECT id FROM competitions ORDER BY id FOR UPDATE')->fetchAll(); $n = $fn(); $db->commit(); return $n; }
        catch (\Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    }

    public static function audit(PDO $db): int { return self::diff($db, self::AGGREGATE, "SELECT " . self::COLUMNS . " FROM price_bars WHERE timeframe='1m' AND n>0"); }
    public static function auditHours(PDO $db): int { return self::diff($db, self::AGGREGATE_1H, "SELECT " . self::COLUMNS . " FROM price_bars WHERE timeframe='1h'"); }
    public static function auditVolume(PDO $db): int { return self::diff($db, self::VOLUME, "SELECT " . self::VOLUME_COLUMNS . " FROM price_bars WHERE timeframe='1m' AND fills>0"); }

    private static function diff(PDO $db, string $fresh, string $saved): int {
        return (int)$db->query("WITH fresh AS ($fresh), saved AS ($saved),
            diff AS ((SELECT * FROM fresh EXCEPT SELECT * FROM saved) UNION ALL (SELECT * FROM saved EXCEPT SELECT * FROM fresh))
            SELECT COUNT(*) FROM diff")->fetchColumn();
    }
}

/** Read-only quote OHLC & volume over raw quotes (5s/30s) or unified price_bars (>= 1m). */
final class HistoryService {
    private const INTERVALS = [5, 30, 60, 300, 900, 3600, 86400];
    public function __construct(private PDO $db, private bool $useBars = true) {}

    public function query(array $input, ?DateTimeImmutable $now = null): array {
        $now ??= \utcNow();
        foreach (['symbol', 'from', 'to', 'range', 'interval'] as $key) if (array_key_exists($key, $input) && !is_string($input[$key])) $this->invalid();
        $symbol = $input['symbol'] ?? '';
        if (!preg_match('/^[A-Z][A-Z0-9]{0,7}$/D', $symbol)) $this->invalid();
        $interval = $input['interval'] ?? 'auto';
        if ($interval !== 'auto' && !in_array($interval, array_map('strval', self::INTERVALS), true)) $this->invalid();
        $all = ($input['range'] ?? null) === 'all';
        if ((isset($input['range']) && !$all) || ($all && (isset($input['from']) || isset($input['to'])))) $this->invalid();
        $from = $all ? null : $this->parse($input['from'] ?? '');
        $to = $all ? null : $this->parse($input['to'] ?? '');
        if (!$all && $from > $to) $this->invalid();
        $isIndex = $symbol === CompanyProfiles::INDEX_SYMBOL;
        if (!$isIndex && !$this->rows('SELECT symbol FROM companies WHERE symbol=?', [$symbol])) throw new GameError('股票代碼不存在。', 'unknown_symbol', 404);
        $bounds = [];
        foreach (['ASC', 'DESC'] as $dir) {
            $r = $isIndex
                ? $this->rows("SELECT slot_at FROM market_batches WHERE competition_id=1 ORDER BY slot_at $dir LIMIT 1", [])
                : $this->rows("SELECT b.slot_at FROM market_batches b JOIN prices p ON p.batch_id=b.id AND p.symbol=? WHERE b.competition_id=1 ORDER BY b.slot_at $dir LIMIT 1", [$symbol]);
            $bounds[] = $r ? $this->date($r[0]['slot_at']) : null;
        }
        [$first, $last] = $bounds;
        if ($all) { $from = $first; $to = $last; }
        $seconds = $interval === 'auto' ? $this->automatic($from, $to) : (int)$interval;
        if ($from && $to && $this->bucketCount($from, $to, $seconds) > 1200) throw new HistoryIntervalError($this->automatic($from, $to));
        $response = ['symbol' => $symbol, 'available' => ['from' => $this->iso($first), 'to' => $this->iso($last)], 'requested' => ['from' => $this->iso($from), 'to' => $this->iso($to)], 'interval_seconds' => $seconds, 'points' => [], 'gaps' => [], 'gap_count' => 0, 'gaps_truncated' => false, 'has_partial_bar' => false, 'events' => [], 'server_time' => $this->iso($now)];
        if (!$from || !$to || !$first || $from > $last || $to < $first) return $response;
        [$bars, $gaps] = $isIndex ? $this->indexBars($from, $to, $seconds) : ($this->useBars && $seconds % 60 === 0 ? $this->fromMinuteBars($symbol, $from, $to, $seconds) : $this->fromRawQuotes($symbol, $from, $to, $seconds));
        $volume = $isIndex ? [] : ($this->useBars && $seconds % 60 === 0 ? $this->volumeFromMinutes($symbol, $from, $to, $seconds) : $this->volume($symbol, $from, $to, $seconds));
        foreach ($bars as $bar) {
            $bucket = (int)$bar['bucket']; $firstAt = $this->date($bar['first_at']); $lastAt = $this->date($bar['last_at']);
            $incomplete = $from->getTimestamp() > $bucket || $to->getTimestamp() < $bucket + $seconds - 5 || $now->getTimestamp() < $bucket + $seconds || $firstAt->getTimestamp() > $bucket || $lastAt->getTimestamp() < $bucket + $seconds - 5 || (int)$bar['n'] < intdiv($seconds, 5);
            $response['points'][] = ['at' => $this->iso(new DateTimeImmutable('@' . $bucket)), 'open_cents' => (int)$bar['open_cents'], 'high_cents' => (int)$bar['high_cents'], 'low_cents' => (int)$bar['low_cents'], 'close_cents' => (int)$bar['close_cents'], 'count' => (int)$bar['n'], 'first_at' => $this->iso($firstAt), 'last_at' => $this->iso($lastAt), 'gap_before' => (bool)$bar['gap_before'], 'incomplete' => $incomplete, 'volume' => (int)($volume[$bucket] ?? 0)];
            $response['has_partial_bar'] = $response['has_partial_bar'] || $incomplete;
        }
        $response['gap_count'] = $gaps ? (int)$gaps[0]['gap_count'] : 0;
        $response['gaps_truncated'] = $response['gap_count'] > 1200;
        foreach ($gaps as $gap) $response['gaps'][] = ['from' => $this->iso($this->date($gap['prev_at'])), 'to' => $this->iso($this->date($gap['slot_at']))];
        $response['events'] = $this->events($symbol, $isIndex, $from, $to);
        return $response;
    }

    private function volume(string $symbol, DateTimeImmutable $from, DateTimeImmutable $to, int $seconds): array {
        $q = $this->inCurrentShares($symbol, 'quantity', 'created_at');
        $rows = $this->rows("SELECT FLOOR((TIMESTAMPDIFF(SECOND,'1970-01-01',created_at)+28800)/$seconds)*$seconds-28800 AS bucket, ROUND(SUM($q)) AS q FROM trade_fills
            WHERE competition_id=1 AND symbol=? AND created_at>=? AND created_at<=? GROUP BY bucket", [$symbol, $this->sql($from), $this->sql($to)]);
        return array_map('intval', array_column($rows, 'q', 'bucket'));
    }

    private function inCurrentShares(string $symbol, string $quantity, string $at): string {
        $actions = CorporateActions::forSymbol($this->db, $symbol);
        if (!$actions) return $quantity;
        $case = 'CASE'; $divisor = array_product(array_column($actions, 'ratio'));
        foreach ($actions as $a) { $case .= " WHEN $at<" . $this->db->quote($this->sql($a['effective_at'])) . " THEN $quantity/$divisor"; $divisor = intdiv($divisor, $a['ratio']); }
        return "$case ELSE $quantity END";
    }

    private function volumeFromMinutes(string $symbol, DateTimeImmutable $from, DateTimeImmutable $to, int $seconds): array {
        $us = fn(DateTimeImmutable $d) => $d->getTimestamp() * 1000000 + (int)$d->format('u');
        $innerFrom = intdiv($us($from) + 59999999, 60000000) * 60;
        $innerEnd = intdiv($us($to) + 1000, 60000000) * 60;
        if ($innerFrom >= $innerEnd) return $this->volume($symbol, $from, $to, $seconds);
        $at = fn(int $ts) => gmdate('Y-m-d H:i:s', $ts);
        $tape = 'SELECT created_at t, quantity q FROM trade_fills WHERE competition_id=1 AND symbol=? AND created_at>=? AND created_at';
        $q = $this->inCurrentShares($symbol, 'q', 't');
        $rows = $this->rows("SELECT FLOOR((TIMESTAMPDIFF(SECOND,'1970-01-01',t)+28800)/$seconds)*$seconds-28800 AS bucket, ROUND(SUM($q)) AS q FROM (
            $tape<? UNION ALL SELECT bucket_at, volume FROM price_bars WHERE competition_id=1 AND symbol=? AND timeframe='1m' AND fills>0 AND bucket_at>=? AND bucket_at<? UNION ALL $tape<=?) v GROUP BY bucket",
            [$symbol, $this->sql($from), $at($innerFrom), $symbol, $at($innerFrom), $at($innerEnd), $symbol, $at($innerEnd), $this->sql($to)]);
        return array_map('intval', array_column($rows, 'q', 'bucket'));
    }

    private function events(string $symbol, bool $isIndex, DateTimeImmutable $from, DateTimeImmutable $to): array {
        $rows = $isIndex
            ? $this->rows("SELECT e.active_at, e.payload, JSON_EXTRACT(e.payload,'$.impact_bps') AS impact_bps FROM game_events e WHERE e.competition_id=1 AND e.active_at>=? AND e.active_at<=?
                AND JSON_UNQUOTE(JSON_EXTRACT(e.payload,'$.scope'))='market' AND e.cancelled_at IS NULL AND JSON_EXTRACT(e.payload,'$.cancelled_at') IS NULL ORDER BY e.active_at DESC LIMIT 200", [$this->sql($from), $this->sql($to)])
            : $this->rows("SELECT e.active_at, e.payload, i.impact_bps FROM game_events e JOIN event_impacts i ON i.event_id=e.id AND i.symbol=? WHERE e.competition_id=1 AND e.active_at>=? AND e.active_at<=?
                AND e.cancelled_at IS NULL AND JSON_EXTRACT(e.payload,'$.cancelled_at') IS NULL ORDER BY e.active_at DESC LIMIT 200", [$symbol, $this->sql($from), $this->sql($to)]);
        return array_map(function (array $r): array {
            $p = json_decode($r['payload'], true) ?: []; $bps = (int)$r['impact_bps'];
            return ['at' => $this->iso($this->date($r['active_at'])), 'title' => (string)($p['title'] ?? '市場消息'), 'sentiment' => $bps > 0 ? 'positive' : ($bps < 0 ? 'negative' : 'neutral'), 'strength' => (string)($p['strength'] ?? ''), 'impact_bps' => $bps];
        }, $rows);
    }

    private function indexBars(DateTimeImmutable $from, DateTimeImmutable $to, int $seconds): array {
        $base = (float)$this->rows('SELECT SUM(COALESCE(shares_outstanding,100000000)*initial_price_cents) b FROM companies', [])[0]['b'];
        $count = (int)$this->rows('SELECT COUNT(*) n FROM companies', [])[0]['n'];
        $bucket = "FLOOR((TIMESTAMPDIFF(SECOND,'1970-01-01',t)+28800)/$seconds)*$seconds-28800";
        if ($this->useBars && $seconds % 60 === 0) {
            $series = "SELECT b.bucket_at t, SUM(COALESCE(c.shares_outstanding,100000000)*b.open_cents) vo, SUM(COALESCE(c.shares_outstanding,100000000)*b.close_cents) vc, MIN(b.first_at) first_at, MAX(b.last_at) last_at, MIN(b.n) n
                FROM price_bars b JOIN companies c ON c.symbol=b.symbol WHERE b.competition_id=1 AND b.timeframe='1m' AND b.n>0 AND b.bucket_at>=? AND b.bucket_at<=? GROUP BY b.bucket_at HAVING COUNT(*)=$count";
            $args = [gmdate('Y-m-d H:i:00', $from->getTimestamp()), $this->sql($to)];
        } else {
            $series = "SELECT b.slot_at t, SUM(COALESCE(c.shares_outstanding,100000000)*p.price_cents) vo, SUM(COALESCE(c.shares_outstanding,100000000)*p.price_cents) vc, b.slot_at first_at, b.slot_at last_at, 1 n
                FROM market_batches b JOIN prices p ON p.batch_id=b.id JOIN companies c ON c.symbol=p.symbol WHERE b.competition_id=1 AND b.slot_at>=? AND b.slot_at<=? GROUP BY b.slot_at, b.id HAVING COUNT(*)=$count";
            $args = [$this->sql($from), $this->sql($to)];
        }
        $rows = $this->rows("WITH s AS ($series), k AS (SELECT s.*, $bucket AS bucket FROM s)
            SELECT bucket, MIN(first_at) first_at, MAX(last_at) last_at, SUM(n) n, MIN(vc) lo, MAX(vc) hi,
                   SUBSTRING_INDEX(GROUP_CONCAT(vo ORDER BY t),',',1) o, SUBSTRING_INDEX(GROUP_CONCAT(vc ORDER BY t DESC),',',1) c FROM k GROUP BY bucket ORDER BY bucket", $args);
        $scale = fn($v) => $base > 0 ? (int)round(CompanyProfiles::INDEX_BASE * 100 * (float)$v / $base) : 0;
        $bars = array_map(fn($r) => ['bucket' => $r['bucket'], 'first_at' => $r['first_at'], 'last_at' => $r['last_at'], 'n' => $r['n'], 'open_cents' => $scale($r['o']), 'close_cents' => $scale($r['c']), 'high_cents' => max($scale($r['hi']), $scale($r['o'])), 'low_cents' => min($scale($r['lo']), $scale($r['o'])), 'gap_before' => 0], $rows);
        return [$bars, []];
    }

    private function fromRawQuotes(string $symbol, DateTimeImmutable $from, DateTimeImmutable $to, int $seconds): array {
        $raw = "SELECT b.slot_at, p.price_cents, FLOOR((TIMESTAMPDIFF(SECOND,'1970-01-01',b.slot_at)+28800)/$seconds)*$seconds-28800 AS bucket, LAG(b.slot_at) OVER(ORDER BY b.slot_at) AS prev_at FROM market_batches b JOIN prices p ON p.batch_id=b.id AND p.symbol=? WHERE b.competition_id=1 AND b.slot_at>=? AND b.slot_at<=?";
        $args = [$symbol, $this->sql($from), $this->sql($to)];
        $bars = $this->rows("WITH raw AS ($raw), bars AS (SELECT bucket, MIN(slot_at) first_at, MAX(slot_at) last_at, MIN(price_cents) low_cents, MAX(price_cents) high_cents, COUNT(*) n, MAX(CASE WHEN TIMESTAMPDIFF(SECOND,prev_at,slot_at)>5 THEN 1 ELSE 0 END) gap_before FROM raw GROUP BY bucket) SELECT bars.*, op.price_cents open_cents, cl.price_cents close_cents FROM bars JOIN market_batches ob ON ob.competition_id=1 AND ob.slot_at=bars.first_at JOIN prices op ON op.batch_id=ob.id AND op.symbol=? JOIN market_batches cb ON cb.competition_id=1 AND cb.slot_at=bars.last_at JOIN prices cl ON cl.batch_id=cb.id AND cl.symbol=? ORDER BY bucket LIMIT 1201", [...$args, $symbol, $symbol]);
        $gaps = $this->rows("WITH raw AS ($raw) SELECT prev_at, slot_at, COUNT(*) OVER() gap_count FROM raw WHERE TIMESTAMPDIFF(SECOND,prev_at,slot_at)>5 ORDER BY slot_at LIMIT 1200", $args);
        return [$bars, $gaps];
    }

    private function fromMinuteBars(string $symbol, DateTimeImmutable $from, DateTimeImmutable $to, int $seconds): array {
        $fromSec = $from->getTimestamp() + ((int)$from->format('u') > 0 ? 1 : 0); $toSec = $to->getTimestamp();
        $innerFrom = intdiv($fromSec + 59, 60) * 60; $innerEnd = intdiv($toSec + 1, 60) * 60;
        $at = fn(int $ts) => gmdate('Y-m-d H:i:s', $ts);
        $edge = "SELECT bucket_at, MAX(CASE WHEN rn_first=1 THEN price_cents END) open_cents, MAX(price_cents) high_cents, MIN(price_cents) low_cents, MAX(CASE WHEN rn_last=1 THEN price_cents END) close_cents, COUNT(*) n, MIN(slot_at) first_at, MAX(slot_at) last_at, COALESCE(MAX(TIMESTAMPDIFF(SECOND,prev_at,slot_at)>5),0) gap_inside FROM (SELECT b.slot_at, p.price_cents, CAST(DATE_FORMAT(b.slot_at,'%Y-%m-%d %H:%i:00') AS DATETIME) bucket_at, LAG(b.slot_at) OVER w prev_at, ROW_NUMBER() OVER w rn_first, ROW_NUMBER() OVER (PARTITION BY DATE_FORMAT(b.slot_at,'%Y-%m-%d %H:%i') ORDER BY b.slot_at DESC) rn_last FROM market_batches b JOIN prices p ON p.batch_id=b.id AND p.symbol=? WHERE b.competition_id=1 AND b.slot_at>=? AND b.slot_at<=? WINDOW w AS (PARTITION BY DATE_FORMAT(b.slot_at,'%Y-%m-%d %H:%i') ORDER BY b.slot_at)) e GROUP BY bucket_at";
        $stored = fn(string $tf, int $span) => "SELECT bucket_at, open_cents, high_cents, low_cents, close_cents, n, first_at, last_at, gap_inside, $span span FROM price_bars WHERE competition_id=1 AND symbol=? AND timeframe='$tf' AND n>0 AND bucket_at>=? AND bucket_at<?";
        $edge = "SELECT e.*, 60 span FROM ($edge) e";
        $hourFrom = intdiv($innerFrom + 3599, 3600) * 3600; $hourEnd = intdiv($innerEnd, 3600) * 3600;
        if ($innerFrom < $innerEnd && $seconds % 3600 === 0 && $hourFrom < $hourEnd) {
            $minutes = "$edge UNION ALL " . $stored('1m', 60) . " UNION ALL " . $stored('1h', 3600) . " UNION ALL " . $stored('1m', 60) . " UNION ALL $edge";
            $args = [$symbol, $at($fromSec), $at($innerFrom - 1), $symbol, $at($innerFrom), $at($hourFrom), $symbol, $at($hourFrom), $at($hourEnd), $symbol, $at($hourEnd), $at($innerEnd), $symbol, $at($innerEnd), $at($toSec)];
        } elseif ($innerFrom < $innerEnd) {
            $minutes = "$edge UNION ALL " . $stored('1m', 60) . " UNION ALL $edge";
            $args = [$symbol, $at($fromSec), $at($innerFrom - 1), $symbol, $at($innerFrom), $at($innerEnd), $symbol, $at($innerEnd), $at($toSec)];
        } else {
            $minutes = $edge; $args = [$symbol, $at($fromSec), $at($toSec)];
        }
        $bucket = "FLOOR((TIMESTAMPDIFF(SECOND,'1970-01-01',bucket_at)+28800)/$seconds)*$seconds-28800";
        $bars = $this->rows("WITH m AS ($minutes), ml AS (SELECT m.*, $bucket bucket, LAG(last_at) OVER(ORDER BY bucket_at) prev_last FROM m), mb AS (SELECT ml.*, FIRST_VALUE(open_cents) OVER(PARTITION BY bucket ORDER BY bucket_at) o, FIRST_VALUE(close_cents) OVER(PARTITION BY bucket ORDER BY bucket_at DESC) c FROM ml) SELECT bucket, MIN(first_at) first_at, MAX(last_at) last_at, MIN(low_cents) low_cents, MAX(high_cents) high_cents, SUM(n) n, MAX(gap_inside OR COALESCE(TIMESTAMPDIFF(SECOND,prev_last,first_at)>5,0)) gap_before, MIN(o) open_cents, MIN(c) close_cents FROM mb GROUP BY bucket ORDER BY bucket LIMIT 1201", $args);
        $edges = $this->rows("WITH m AS ($minutes), ml AS (SELECT bucket_at, first_at, gap_inside, span, LAG(last_at) OVER(ORDER BY bucket_at) prev_last FROM m) SELECT prev_last prev_at, first_at slot_at, TIMESTAMPDIFF(SECOND,prev_last,first_at)>5 is_gap, UNIX_TIMESTAMP(bucket_at) minute_ts, gap_inside, span FROM ml WHERE gap_inside OR TIMESTAMPDIFF(SECOND,prev_last,first_at)>5", $args);
        $gaps = []; $ranges = [60 => [], 3600 => []];
        foreach ($edges as $e) {
            if ($e['is_gap']) $gaps[] = ['prev_at' => $e['prev_at'], 'slot_at' => $e['slot_at']];
            if (!$e['gap_inside']) continue;
            $span = (int)$e['span']; $r = &$ranges[$span];
            $lo = max($fromSec, (int)$e['minute_ts']); $hi = min($toSec, (int)$e['minute_ts'] + $span - 1);
            if ($r && $r[count($r) - 1][1] + 1 >= $lo) $r[count($r) - 1][1] = $hi; else $r[] = [$lo, $hi];
            unset($r);
        }
        foreach ([60 => '%Y-%m-%d %H:%i', 3600 => '%Y-%m-%d %H'] as $span => $unit) {
            if (!$ranges[$span]) continue;
            $where = implode(' OR ', array_fill(0, count($ranges[$span]), 'b.slot_at BETWEEN ? AND ?')); $rangeArgs = [];
            foreach ($ranges[$span] as [$lo, $hi]) array_push($rangeArgs, $at($lo), $at($hi));
            $inside = $this->rows("SELECT prev_at, slot_at FROM (SELECT b.slot_at, LAG(b.slot_at) OVER(PARTITION BY DATE_FORMAT(b.slot_at,'$unit') ORDER BY b.slot_at) prev_at FROM market_batches b JOIN prices p ON p.batch_id=b.id AND p.symbol=? WHERE b.competition_id=1 AND ($where)) x WHERE TIMESTAMPDIFF(SECOND,prev_at,slot_at)>5", [$symbol, ...$rangeArgs]);
            $gaps = [...$gaps, ...$inside];
        }
        usort($gaps, fn($a, $b) => strcmp($a['slot_at'], $b['slot_at']));
        $total = count($gaps); $gaps = array_slice($gaps, 0, 1200);
        foreach ($gaps as &$gap) $gap['gap_count'] = $total; unset($gap);
        return [$bars, $gaps];
    }

    private function automatic(?DateTimeImmutable $from, ?DateTimeImmutable $to): int {
        if (!$from || !$to) return 5;
        foreach (self::INTERVALS as $seconds) if ($this->bucketCount($from, $to, $seconds) <= 1200) return $seconds;
        $seconds = max(86400, (int)ceil(($to->getTimestamp() - $from->getTimestamp() + 1) / 1199 / 86400) * 86400);
        while ($this->bucketCount($from, $to, $seconds) > 1200) $seconds += 86400;
        return $seconds;
    }
    private function bucketCount(DateTimeImmutable $from, DateTimeImmutable $to, int $seconds): int { return (int)(floor(($to->getTimestamp() + 28800) / $seconds) - floor(($from->getTimestamp() + 28800) / $seconds) + 1); }
    private function parse(string $input): DateTimeImmutable {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/D', $input)) $this->invalid();
        try { $date = new DateTimeImmutable($input); $errors = DateTimeImmutable::getLastErrors(); } catch (\Exception) { $this->invalid(); }
        if ($errors !== false && ($errors['warning_count'] || $errors['error_count'])) $this->invalid();
        if ($date->format('Y') < '1000' || $date->format('Y') > '9998') $this->invalid();
        return $date->setTimezone(new DateTimeZone('UTC'));
    }
    private function invalid(): never { throw new GameError('歷史查詢參數格式不正確。', 'invalid_history', 422); }
    private function rows(string $sql, array $args): array { $q = $this->db->prepare($sql); $q->execute($args); return $q->fetchAll(PDO::FETCH_ASSOC); }
    private function date(string $value): DateTimeImmutable { return new DateTimeImmutable($value, new DateTimeZone('UTC')); }
    private function sql(DateTimeImmutable $date): string { return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'); }
    private function iso(?DateTimeImmutable $date): ?string { return $date?->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM); }
}

/** OLAP star-schema reports directly over fact_trading_daily (no redundant dim_date table). */
final class Warehouse {
    private const TYPE = "CASE WHEN u.role='bot' THEN 'bot' WHEN i.channel='api' THEN 'agent' ELSE 'player' END";
    private const COLUMNS = 'competition_id,trade_date,symbol,side,trader_type,fills,quantity,turnover_cents,fee_cents';
    public const TRADER_TYPES = ['player' => '玩家', 'agent' => 'Agent', 'bot' => '機器人'];
    public const REPORTS = ['company', 'date', 'cube'];

    private static function aggregate(): string {
        $side = fn(string $side, string $inst, string $fee) => "SELECT f.competition_id, f.trade_date, f.symbol, '$side' side, " . self::TYPE . " trader_type, f.quantity, f.price_cents*f.quantity turnover, f.$fee fee
            FROM trade_fills f JOIN trade_instructions i ON i.id=f.$inst JOIN memberships m ON m.id=i.membership_id JOIN users u ON u.id=m.user_id";
        return 'SELECT competition_id, trade_date, symbol, side, trader_type, COUNT(*) fills, SUM(quantity) quantity, SUM(turnover) turnover_cents, SUM(fee) fee_cents FROM ('
            . $side('buy', 'buy_instruction_id', 'buyer_fee_cents') . ' UNION ALL ' . $side('sell', 'sell_instruction_id', 'seller_fee_cents')
            . ') x GROUP BY competition_id, trade_date, symbol, side, trader_type';
    }

    public static function migrate(PDO $db, bool $forceRebuild = false): void {
        Schema::migrate($db);
        $total = fn(string $sql) => (string)$db->query($sql)->fetchColumn();
        if ($forceRebuild || $total("SELECT CONCAT(COUNT(*)*2,'/',COALESCE(SUM(quantity),0)*2) FROM trade_fills") !== $total("SELECT CONCAT(COALESCE(SUM(fills),0),'/',COALESCE(SUM(quantity),0)) FROM fact_trading_daily")) {
            self::rebuild($db);
        }
    }

    public static function rebuild(PDO $db): int {
        $db->beginTransaction();
        try {
            $db->query('SELECT id FROM competitions ORDER BY id FOR UPDATE')->fetchAll();
            $db->exec('DELETE FROM fact_trading_daily');
            $n = (int)$db->exec('INSERT INTO fact_trading_daily(' . self::COLUMNS . ') ' . self::aggregate());
            $db->commit();
            return $n;
        } catch (\Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }

    public static function audit(PDO $db): int {
        $c = self::COLUMNS;
        return (int)$db->query('WITH fresh AS (' . self::aggregate() . "), saved AS (SELECT $c FROM fact_trading_daily),
            diff AS ((SELECT $c FROM fresh EXCEPT SELECT $c FROM saved) UNION ALL (SELECT $c FROM saved EXCEPT SELECT $c FROM fresh))
            SELECT COUNT(*) FROM diff")->fetchColumn();
    }

    public function __construct(private PDO $db) {}

    public function report(array $input): array {
        $report = $input['report'] ?? 'company';
        if (!is_string($report) || !in_array($report, self::REPORTS, true)) throw new GameError('分析報表不存在。', 'invalid_report', 422);
        $range = $this->db->query('SELECT MIN(trade_date), MAX(trade_date) FROM fact_trading_daily WHERE competition_id=1')->fetch(PDO::FETCH_NUM);
        $from = $this->day($input['from'] ?? null) ?? $range[0] ?? gmdate('Y-m-d');
        $to = $this->day($input['to'] ?? null) ?? $range[1] ?? gmdate('Y-m-d');
        $trader = $input['trader'] ?? '';
        if (!is_string($trader) || ($trader !== '' && !isset(self::TRADER_TYPES[$trader]))) throw new GameError('交易者類型不正確。', 'invalid_trader', 422);
        $where = 'f.competition_id=1 AND f.trade_date BETWEEN ? AND ?';
        $args = [$from, $to];
        $buyer = $report !== 'cube' && $trader !== '';
        if ($buyer) { $where .= ' AND f.trader_type=?'; $args[] = $trader; }
        $measures = 'SUM(f.turnover_cents) AS turnover_cents, SUM(f.quantity) AS quantity, SUM(f.fills) AS fills';
        $sql = match ($report) {
            'company' => "SELECT c.sector, f.symbol, IF(GROUPING(f.symbol), NULL, MAX(c.name)) AS name, GROUPING(c.sector) AS g1, GROUPING(f.symbol) AS g2, $measures
FROM fact_trading_daily f JOIN companies c ON c.symbol = f.symbol
WHERE $where AND f.side = 'buy'
GROUP BY c.sector, f.symbol WITH ROLLUP",
            'date' => "WITH d AS (
  SELECT DATE_FORMAT(f.trade_date, '%Y-%m') AS month_key,
         f.trade_date - INTERVAL WEEKDAY(f.trade_date) DAY AS week_start,
         f.trade_date AS date_key, f.turnover_cents, f.quantity, f.fills
  FROM fact_trading_daily f WHERE $where AND f.side = 'buy'
)
SELECT month_key, week_start, date_key, GROUPING(month_key) AS g1, GROUPING(week_start) AS g2, GROUPING(date_key) AS g3,
       SUM(turnover_cents) AS turnover_cents, SUM(quantity) AS quantity, SUM(fills) AS fills
FROM d GROUP BY month_key, week_start, date_key WITH ROLLUP",
            'cube' => "-- MySQL 沒有 CUBE：CUBE(產業, 交易者) = ROLLUP(產業, 交易者) ∪ GROUP BY 交易者
SELECT c.sector, f.trader_type, GROUPING(c.sector) AS g1, GROUPING(f.trader_type) AS g2,
       SUM(IF(f.side = 'buy', f.turnover_cents, 0)) AS buy_cents, SUM(IF(f.side = 'sell', f.turnover_cents, 0)) AS sell_cents
FROM fact_trading_daily f JOIN companies c ON c.symbol = f.symbol
WHERE $where
GROUP BY c.sector, f.trader_type WITH ROLLUP
UNION ALL
SELECT NULL, f.trader_type, 1, 0,
       SUM(IF(f.side = 'buy', f.turnover_cents, 0)), SUM(IF(f.side = 'sell', f.turnover_cents, 0))
FROM fact_trading_daily f
WHERE $where
GROUP BY f.trader_type",
        };
        if ($report === 'cube') $args = [...$args, ...$args];
        $started = hrtime(true);
        $q = $this->db->prepare($sql); $q->execute($args); $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        $ms = (hrtime(true) - $started) / 1e6;
        foreach ($rows as &$row) foreach ($row as $k => $v) if ($v !== null && preg_match('/^(g\d|turnover_cents|quantity|fills|buy_cents|sell_cents)$/', $k)) $row[$k] = (int)$v;
        unset($row);
        return ['report' => $report, 'from' => $from, 'to' => $to, 'available' => ['from' => $range[0], 'to' => $range[1]], 'trader' => $buyer ? $trader : null, 'trader_types' => self::TRADER_TYPES, 'rows' => $rows, 'sql' => $sql, 'params' => $args, 'query_ms' => round($ms, 2)];
    }

    private function day(mixed $value): ?string {
        if ($value === null || $value === '') return null;
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) || !checkdate((int)substr($value, 5, 2), (int)substr($value, 8, 2), (int)substr($value, 0, 4))) {
            throw new GameError('日期格式應為 YYYY-MM-DD。', 'invalid_date', 422);
        }
        return $value;
    }
}

/** Data mining over the live market (regression, anomalies, company/trader clusters, basket rules). */
final class MarketMining {
    public const REPORTS = ['regression', 'anomalies', 'company_clusters', 'trader_clusters', 'basket_rules'];
    public function __construct(private PDO $db) {}

    public function report(string $name): array {
        if (!in_array($name, self::REPORTS, true)) throw new GameError('分析報表不存在。', 'invalid_report', 422);
        $started = hrtime(true);
        $out = match ($name) {
            'regression' => $this->regression(), 'anomalies' => $this->anomalies(),
            'company_clusters' => $this->companyClusters(), 'trader_clusters' => $this->traderClusters(),
            'basket_rules' => $this->basketRules(),
        };
        return ['report' => $name] + $out + ['query_ms' => round((hrtime(true) - $started) / 1e6, 1), 'generated_at' => gmdate(DATE_ATOM)];
    }

    private function regression(): array {
        $sql = "WITH ev AS (
  SELECT i.symbol, i.impact_bps AS x, CAST(DATE_FORMAT(e.active_at, '%Y-%m-%d %H:%i:00') AS DATETIME) AS m
  FROM game_events e JOIN event_impacts i ON i.event_id = e.id
  WHERE e.competition_id = 1 AND e.active_at >= UTC_TIMESTAMP() - INTERVAL 3 DAY AND e.active_at < UTC_TIMESTAMP() - INTERVAL 31 MINUTE
    AND e.cancelled_at IS NULL AND JSON_EXTRACT(e.payload, '$.cancelled_at') IS NULL)
SELECT ev.symbol, ev.x,
       (a1.close_cents - b.close_cents) * 10000 / b.close_cents AS y1,
       (a5.close_cents - b.close_cents) * 10000 / b.close_cents AS y5,
       (a30.close_cents - b.close_cents) * 10000 / b.close_cents AS y30
FROM ev
JOIN price_bars b   ON b.competition_id = 1   AND b.symbol = ev.symbol   AND b.timeframe = '1m'   AND b.n > 0   AND b.bucket_at = ev.m - INTERVAL 1 MINUTE
JOIN price_bars a1  ON a1.competition_id = 1  AND a1.symbol = ev.symbol  AND a1.timeframe = '1m'  AND a1.n > 0  AND a1.bucket_at = ev.m + INTERVAL 1 MINUTE
JOIN price_bars a5  ON a5.competition_id = 1  AND a5.symbol = ev.symbol  AND a5.timeframe = '1m'  AND a5.n > 0  AND a5.bucket_at = ev.m + INTERVAL 5 MINUTE
JOIN price_bars a30 ON a30.competition_id = 1 AND a30.symbol = ev.symbol AND a30.timeframe = '1m' AND a30.n > 0 AND a30.bucket_at = ev.m + INTERVAL 30 MINUTE";
        $rows = $this->db->query($sql)->fetchAll(PDO::FETCH_ASSOC); $fits = [];
        foreach (['1' => 'y1', '5' => 'y5', '30' => 'y30'] as $h => $k) $fits[$h] = self::ols(array_map(fn($r) => (float)$r['x'], $rows), array_map(fn($r) => (float)$r[$k], $rows));
        $step = max(1, intdiv(count($rows), 400)); $points = [];
        for ($i = 0; $i < count($rows); $i += $step) $points[] = [(int)$rows[$i]['x'], round((float)$rows[$i]['y5'], 1)];
        return ['n' => count($rows), 'fits' => $fits, 'points' => $points, 'sql' => $sql];
    }

    private static function ols(array $x, array $y): array {
        $n = count($x); if ($n < 3) return ['n' => $n, 'slope' => null, 'intercept' => null, 'r2' => null];
        $mx = array_sum($x) / $n; $my = array_sum($y) / $n; $sxy = $sxx = $syy = 0.0;
        for ($i = 0; $i < $n; $i++) { $dx = $x[$i] - $mx; $dy = $y[$i] - $my; $sxy += $dx * $dy; $sxx += $dx * $dx; $syy += $dy * $dy; }
        $b = $sxx > 0 ? $sxy / $sxx : 0.0;
        return ['n' => $n, 'slope' => round($b, 3), 'intercept' => round($my - $b * $mx, 2), 'r2' => $sxx > 0 && $syy > 0 ? round($sxy * $sxy / ($sxx * $syy), 3) : 0.0];
    }

    private function anomalies(): array {
        $sql = "WITH r AS (
  SELECT symbol, bucket_at, close_cents,
         (close_cents - LAG(close_cents) OVER w) * 10000 / LAG(close_cents) OVER w AS ret,
         TIMESTAMPDIFF(SECOND, LAG(bucket_at) OVER w, bucket_at) AS gap
  FROM price_bars WHERE competition_id = 1 AND timeframe = '1m' AND n > 0 AND bucket_at >= UTC_TIMESTAMP() - INTERVAL 1 DAY
  WINDOW w AS (PARTITION BY symbol ORDER BY bucket_at)),
s AS (SELECT r.*, AVG(ret) OVER (PARTITION BY symbol) AS mu, STDDEV_POP(ret) OVER (PARTITION BY symbol) AS sd FROM r WHERE gap = 60)
SELECT symbol, bucket_at, close_cents, ROUND(ret, 1) AS ret_bps, ROUND((ret - mu) / sd, 1) AS z, ROUND(sd, 1) AS sd_bps
FROM s WHERE sd > 0 AND ABS(ret - mu) >= 4 * sd ORDER BY ABS((ret - mu) / sd) DESC LIMIT 15";
        $rows = $this->db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        $news = $this->db->prepare("SELECT JSON_UNQUOTE(JSON_EXTRACT(e.payload,'$.title')) title, i.impact_bps FROM game_events e JOIN event_impacts i ON i.event_id=e.id AND i.symbol=?
            WHERE e.competition_id=1 AND e.active_at BETWEEN ? - INTERVAL 2 MINUTE AND ? + INTERVAL 1 MINUTE ORDER BY ABS(i.impact_bps) DESC LIMIT 1");
        $flow = $this->db->prepare("SELECT CASE WHEN u.role='bot' THEN 'bot' WHEN i.channel='api' THEN 'agent' ELSE 'player' END t, SUM(f.quantity) q FROM trade_fills f
            JOIN trade_instructions i ON i.id=IF(f.taker_side='buy',f.buy_instruction_id,f.sell_instruction_id) JOIN memberships m ON m.id=i.membership_id JOIN users u ON u.id=m.user_id
            WHERE f.competition_id=1 AND f.symbol=? AND f.created_at>=? AND f.created_at<? + INTERVAL 1 MINUTE GROUP BY t");
        foreach ($rows as &$r) {
            $news->execute([$r['symbol'], $r['bucket_at'], $r['bucket_at']]); $r['news'] = $news->fetch(PDO::FETCH_ASSOC) ?: null;
            $flow->execute([$r['symbol'], $r['bucket_at'], $r['bucket_at']]); $r['takers'] = array_map('intval', array_column($flow->fetchAll(PDO::FETCH_ASSOC), 'q', 't'));
            foreach (['close_cents' => 'intval', 'ret_bps' => 'floatval', 'z' => 'floatval', 'sd_bps' => 'floatval'] as $k => $f) $r[$k] = $f($r[$k]);
            $r['at'] = gmdate(DATE_ATOM, strtotime($r['bucket_at'] . ' UTC')); unset($r['bucket_at']);
            if ($r['news']) $r['news']['impact_bps'] = (int)$r['news']['impact_bps'];
        }
        unset($r);
        return ['rows' => $rows, 'sql' => $sql];
    }

    private function companyClusters(): array {
        $sql = "SELECT b.symbol, b.bucket_at, b.close_cents, c.sector
FROM price_bars b JOIN companies c ON c.symbol = b.symbol
WHERE b.competition_id = 1 AND b.timeframe = '1h' AND b.bucket_at >= UTC_TIMESTAMP() - INTERVAL 3 DAY
ORDER BY b.symbol, b.bucket_at";
        $series = []; $sector = [];
        foreach ($this->db->query($sql) as $r) { $series[$r['symbol']][$r['bucket_at']] = (int)$r['close_cents']; $sector[$r['symbol']] = $r['sector']; }
        $symbols = array_keys($series); sort($symbols); $ret = [];
        foreach ($symbols as $s) { $prev = null; foreach ($series[$s] as $t => $c) { if ($prev !== null) $ret[$s][$t] = ($c - $prev) / $prev; $prev = $c; } }
        $corr = [];
        foreach ($symbols as $a) foreach ($symbols as $b) $corr[$a][$b] = $a === $b ? 1.0 : round(self::pearson($ret[$a] ?? [], $ret[$b] ?? []), 3);
        $k = max(1, count(array_unique($sector))); $clusters = array_map(fn($s) => [$s], $symbols); $merges = [];
        while (count($clusters) > $k) {
            $best = null;
            foreach ($clusters as $i => $ca) foreach ($clusters as $j => $cb) {
                if ($j <= $i) continue;
                $sum = 0.0; foreach ($ca as $a) foreach ($cb as $b) $sum += $corr[$a][$b];
                $avg = $sum / (count($ca) * count($cb));
                if ($best === null || $avg > $best[2]) $best = [$i, $j, $avg];
            }
            [$i, $j, $avg] = $best;
            $merges[] = ['left' => $clusters[$i], 'right' => $clusters[$j], 'similarity' => round($avg, 3)];
            $clusters[$i] = [...$clusters[$i], ...$clusters[$j]]; unset($clusters[$j]); $clusters = array_values($clusters);
        }
        $hit = 0; foreach ($clusters as $c) { $counts = array_count_values(array_map(fn($s) => $sector[$s], $c)); $hit += max($counts); }
        $hours = $symbols ? max(array_map(fn($s) => count($ret[$s] ?? []), $symbols)) : 0;
        return ['symbols' => $symbols, 'sectors' => $sector, 'correlation' => $corr, 'clusters' => $clusters, 'merges' => $merges, 'purity' => $symbols ? round($hit / count($symbols), 3) : null, 'hours' => $hours, 'sql' => $sql];
    }

    private static function pearson(array $a, array $b): float {
        $keys = array_keys(array_intersect_key($a, $b)); $n = count($keys); if ($n < 3) return 0.0;
        $x = array_map(fn($k) => $a[$k], $keys); $y = array_map(fn($k) => $b[$k], $keys);
        $mx = array_sum($x) / $n; $my = array_sum($y) / $n; $sxy = $sxx = $syy = 0.0;
        for ($i = 0; $i < $n; $i++) { $dx = $x[$i] - $mx; $dy = $y[$i] - $my; $sxy += $dx * $dy; $sxx += $dx * $dx; $syy += $dy * $dy; }
        return $sxx > 0 && $syy > 0 ? $sxy / sqrt($sxx * $syy) : 0.0;
    }

    private function traderClusters(): array {
        $sql = "SELECT m.id, u.name, CASE WHEN u.role = 'bot' THEN 'bot' WHEN MAX(i.channel = 'api') THEN 'agent' ELSE 'player' END AS trader_type,
       COUNT(*) AS orders, AVG(i.quantity) AS avg_qty, AVG(i.order_type = 'market') AS market_share,
       AVG(i.status = 'cancelled') AS cancel_share, AVG(i.side IN ('buy', 'cover')) AS buy_share,
       AVG(i.side IN ('short', 'cover')) AS short_share, COUNT(DISTINCT i.symbol) AS symbols
FROM trade_instructions i JOIN memberships m ON m.id = i.membership_id JOIN users u ON u.id = m.user_id
WHERE m.competition_id = 1 AND i.created_at >= UTC_TIMESTAMP() - INTERVAL 1 DAY
GROUP BY m.id, u.name, u.role HAVING COUNT(*) >= 3";
        $rows = $this->db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        $features = ['orders' => '每小時下單', 'avg_qty' => '平均股數', 'market_share' => '市價單比例', 'cancel_share' => '撤單／未成交比例', 'buy_share' => '買進比例', 'short_share' => '放空相關比例', 'symbols' => '交易檔數'];
        foreach ($rows as &$r) { $r['id'] = (int)$r['id']; $r['orders'] = round((int)$r['orders'] / 24, 2); foreach (array_keys($features) as $f) if ($f !== 'orders') $r[$f] = round((float)$r[$f], 3); } unset($r);
        $minimum = 6; if (count($rows) < $minimum) return ['rows' => $rows, 'features' => $features, 'k' => 0, 'minimum' => $minimum, 'centroids' => [], 'sql' => $sql];
        $vec = array_map(fn($r) => [log1p($r['orders']), log1p($r['avg_qty']), $r['market_share'], $r['cancel_share'], $r['buy_share'], $r['short_share'], (float)$r['symbols']], $rows);
        $d = count($vec[0]); $mu = []; $sd = [];
        for ($j = 0; $j < $d; $j++) { $col = array_column($vec, $j); $mu[$j] = array_sum($col) / count($col); $sd[$j] = sqrt(array_sum(array_map(fn($v) => ($v - $mu[$j]) ** 2, $col)) / count($col)) ?: 1.0; }
        $z = array_map(fn($v) => array_map(fn($x, $j) => ($x - $mu[$j]) / $sd[$j], $v, array_keys($v)), $vec);
        $k = 3; $dist = fn($a, $b) => array_sum(array_map(fn($x, $y) => ($x - $y) ** 2, $a, $b));
        $centres = [$z[0]];
        while (count($centres) < $k) { $far = 0; $fd = -1; foreach ($z as $i => $p) { $m = min(array_map(fn($c) => $dist($p, $c), $centres)); if ($m > $fd) { $fd = $m; $far = $i; } } $centres[] = $z[$far]; }
        for ($iter = 0; $iter < 50; $iter++) {
            $assign = array_map(fn($p) => array_keys($ds = array_map(fn($c) => $dist($p, $c), $centres), min($ds))[0], $z);
            $next = []; for ($c = 0; $c < $k; $c++) { $members = array_keys($assign, $c); $next[$c] = $members ? array_map(fn($j) => array_sum(array_map(fn($i) => $z[$i][$j], $members)) / count($members), range(0, $d - 1)) : $centres[$c]; }
            if ($next === $centres) break; $centres = $next;
        }
        foreach ($rows as $i => &$r) $r['cluster'] = $assign[$i]; unset($r);
        $profiles = [];
        for ($c = 0; $c < $k; $c++) {
            $members = array_values(array_filter($rows, fn($r) => $r['cluster'] === $c)); if (!$members) continue;
            $p = ['cluster' => $c, 'size' => count($members), 'types' => array_count_values(array_column($members, 'trader_type'))];
            foreach (array_keys($features) as $f) $p[$f] = round(array_sum(array_column($members, $f)) / count($members), 3);
            $profiles[] = $p;
        }
        return ['rows' => $rows, 'features' => $features, 'k' => $k, 'minimum' => $minimum, 'centroids' => $profiles, 'iterations' => $iter + 1, 'sql' => $sql];
    }

    private function basketRules(): array {
        $sql = "SELECT o.membership_id AS basket, GROUP_CONCAT(DISTINCT o.symbol ORDER BY o.symbol) AS items
FROM orders o JOIN memberships m ON m.id = o.membership_id JOIN users u ON u.id = m.user_id
WHERE m.competition_id = 1 AND u.role <> 'bot' AND o.side = 'buy'
GROUP BY o.membership_id";
        $baskets = array_map(fn($r) => explode(',', $r['items']), $this->db->query($sql)->fetchAll(PDO::FETCH_ASSOC));
        $n = count($baskets); $minimum = 5;
        if ($n < $minimum) return ['baskets' => $n, 'minimum' => $minimum, 'rules' => [], 'items' => [], 'sql' => $sql];
        $single = []; $pair = [];
        foreach ($baskets as $b) { foreach ($b as $x) $single[$x] = ($single[$x] ?? 0) + 1; foreach ($b as $x) foreach ($b as $y) if ($x !== $y) $pair[$x][$y] = ($pair[$x][$y] ?? 0) + 1; }
        $minSupport = max(2, (int)ceil($n * 0.1)); $rules = [];
        foreach ($pair as $a => $bs) foreach ($bs as $b => $both) {
            if ($both < $minSupport) continue;
            $conf = $both / $single[$a]; $lift = $conf / ($single[$b] / $n);
            $rules[] = ['if' => $a, 'then' => $b, 'support' => round($both / $n, 3), 'confidence' => round($conf, 3), 'lift' => round($lift, 2), 'count' => $both];
        }
        usort($rules, fn($x, $y) => [$y['lift'], $y['confidence']] <=> [$x['lift'], $x['confidence']]);
        arsort($single);
        return ['baskets' => $n, 'minimum' => $minimum, 'min_support' => $minSupport, 'items' => $single, 'rules' => array_slice($rules, 0, 15), 'sql' => $sql];
    }
}

/** Per-player equity curve sampled every 15 seconds while online (hourly for all). */
final class EquityHistory {
    public const STEP = 15;
    public const KEPT_DAYS = 2;
    public const POINTS = 240;
    private ?int $last = null;
    public function __construct(private PDO $db) {}

    public function sample(DateTimeImmutable $now, DateTimeImmutable $wall): void {
        $slot = intdiv($now->getTimestamp(), self::STEP) * self::STEP;
        if ($slot === $this->last) return;
        $hour = $this->last === null ? $slot % 3600 === 0 : intdiv($slot, 3600) !== intdiv($this->last, 3600);
        $this->last = $slot;
        $this->db->prepare('INSERT IGNORE INTO equity_points(membership_id,at,equity_cents)
            SELECT e.membership_id, ?, e.equity_cents FROM v_account_equity e JOIN users u ON u.id=e.user_id WHERE e.bot_kind IS NULL AND e.is_demo=0 AND (?=1 OR u.last_seen_at>=?)')
            ->execute([gmdate('Y-m-d H:i:s', $slot), (int)$hour, $wall->setTimezone(new DateTimeZone('UTC'))->modify('-' . LoginLog::ONLINE_SECONDS . ' seconds')->format('Y-m-d H:i:s')]);
        if ($hour) $this->db->prepare('DELETE FROM equity_points WHERE at<? AND MINUTE(at)<>0')->execute([gmdate('Y-m-d H:i:s', $slot - self::KEPT_DAYS * 86400)]);
    }

    public function read(int $userId, mixed $range, DateTimeImmutable $now): array {
        if (!in_array($range, ['today', 'all'], true)) throw new GameError('時間範圍不正確。', 'invalid_range', 422);
        $from = $range === 'all' ? '2000-01-01 00:00:00' : (new DateTimeImmutable(MarketRules::tradeDate($now), new DateTimeZone('Asia/Taipei')))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $q = $this->db->prepare('WITH p AS (SELECT e.at, e.equity_cents, ROW_NUMBER() OVER (ORDER BY e.at DESC) n, COUNT(*) OVER () total FROM equity_points e JOIN memberships m ON m.id=e.membership_id WHERE m.user_id=? AND m.competition_id=1 AND e.at>=?)
            SELECT at, equity_cents FROM p WHERE MOD(n-1, CEIL(total/' . self::POINTS . '))=0 ORDER BY at');
        $q->execute([$userId, $from]);
        return ['range' => $range, 'points' => array_map(fn($r) => [(new DateTimeImmutable($r['at'], new DateTimeZone('UTC')))->getTimestamp(), (int)$r['equity_cents']], $q->fetchAll(PDO::FETCH_ASSOC))];
    }
}
