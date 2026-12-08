<?php
declare(strict_types=1);
namespace MarketSim;

use DateTimeImmutable;

/** 由觸發器自動維護的彙總表（分 K、時 K、資料倉儲）。這裡可以從原始資料重算，用來重建或檢查觸發器有沒有算錯。 */
final class Derived {
    private const MINUTE = "CAST(DATE_FORMAT(%s,'%%Y-%%m-%%d %%H:%%i:00') AS DATETIME)";
    private const HOUR = "CAST(DATE_FORMAT(bucket_at,'%Y-%m-%d %H:00:00') AS DATETIME)";
    private const BAR = 'competition_id,symbol,bucket_at,open_cents,high_cents,low_cents,close_cents,n,first_at,last_at,gap_inside,fills';

    /**
     * 資料表 => [要比對的欄位, 從原始資料重算的 SQL]。照順序重建：時 K 由分 K 彙總。
     * 成交量（volume）不比對：合股時已存的成交量用整數除法換成新單位，和重算的小數不會完全相同。
     */
    private static function tables(?string $symbol = null): array {
        [$quoteMinute, $fillMinute] = [sprintf(self::MINUTE, 'b.slot_at'), sprintf(self::MINUTE, 'created_at')];
        $only = fn(string $column) => $symbol === null ? '1' : "$column=" . "'" . preg_replace('/[^A-Z0-9]/', '', $symbol) . "'";
        $side = fn(string $side, string $party) => "SELECT competition_id,trade_date,symbol,'$side' side,trader_type({$side}_instruction_id) trader_type,quantity,price_cents*quantity amount,{$party}_fee_cents fee FROM trade_fills";
        // 只有成交、沒有報價的分鐘：開高低收是那一分鐘第一筆成交的價格（和觸發器一樣）
        $fills = "SELECT competition_id,symbol,$fillMinute bucket_at,SUM(quantity) volume,COUNT(*) fills,CAST(SUBSTRING_INDEX(GROUP_CONCAT(price_cents ORDER BY id),',',1) AS SIGNED) price,
            CAST(MIN(created_at) AS DATETIME) at FROM trade_fills WHERE {$only('symbol')} GROUP BY competition_id,symbol,bucket_at";
        $quotes = "SELECT competition_id,symbol,bucket_at,CAST(SUBSTRING_INDEX(GROUP_CONCAT(price_cents ORDER BY slot_at),',',1) AS SIGNED) open_cents,MAX(price_cents) high_cents,MIN(price_cents) low_cents,
            CAST(SUBSTRING_INDEX(GROUP_CONCAT(price_cents ORDER BY slot_at DESC),',',1) AS SIGNED) close_cents,COUNT(*) n,MIN(slot_at) first_at,MAX(slot_at) last_at,
            COALESCE(MAX(TIMESTAMPDIFF(SECOND,prev_at,slot_at)>5),0) gap_inside
            FROM (SELECT b.competition_id,p.symbol,$quoteMinute bucket_at,b.slot_at,p.price_cents,LAG(b.slot_at) OVER (PARTITION BY b.competition_id,p.symbol,$quoteMinute ORDER BY b.slot_at) prev_at
                  FROM market_batches b JOIN prices p ON p.batch_id=b.id WHERE {$only('p.symbol')}) r GROUP BY competition_id,symbol,bucket_at";
        $hour = self::HOUR;
        return [
            'price_bars' => [self::BAR, "SELECT q.*,COALESCE(v.volume,0) volume,COALESCE(v.fills,0) fills FROM ($quotes) q LEFT JOIN ($fills) v USING(competition_id,symbol,bucket_at)",
                // 重建時再補上只有成交的分鐘（已經有報價的分鐘不動）
                "SELECT competition_id,symbol,bucket_at,price,price,price,price,0,at,at,0,fills,volume FROM ($fills) v ON DUPLICATE KEY UPDATE n=price_bars.n"],
            // 時 K：同一小時有報價的分鐘彙總；只有成交的小時照觸發器的規則補一列
            'price_bars_1h' => [self::BAR, "SELECT a.competition_id,a.symbol,a.bucket_at,COALESCE(q.o,a.o) open_cents,COALESCE(q.h,a.h) high_cents,COALESCE(q.l,a.l) low_cents,COALESCE(q.c,a.c) close_cents,
                COALESCE(q.n,0) n,COALESCE(q.f,a.f) first_at,COALESCE(q.z,a.z) last_at,COALESCE(q.g,0) gap_inside,a.vol volume,a.fl fills
                FROM (SELECT competition_id,symbol,$hour bucket_at,SUM(volume) vol,SUM(fills) fl,MIN(open_cents) o,MAX(high_cents) h,MIN(low_cents) l,MIN(close_cents) c,MIN(first_at) f,MAX(last_at) z
                      FROM price_bars WHERE {$only('symbol')} GROUP BY competition_id,symbol,$hour) a
                LEFT JOIN (SELECT competition_id,symbol,hr bucket_at,CAST(SUBSTRING_INDEX(GROUP_CONCAT(open_cents ORDER BY m),',',1) AS SIGNED) o,MAX(high_cents) h,MIN(low_cents) l,
                      CAST(SUBSTRING_INDEX(GROUP_CONCAT(close_cents ORDER BY m DESC),',',1) AS SIGNED) c,SUM(n) n,MIN(first_at) f,MAX(last_at) z,MAX(gap_inside OR COALESCE(TIMESTAMPDIFF(SECOND,prev_last,first_at)>5,0)) g
                      FROM (SELECT competition_id,symbol,$hour hr,bucket_at m,open_cents,high_cents,low_cents,close_cents,n,first_at,last_at,gap_inside,
                                   LAG(last_at) OVER (PARTITION BY competition_id,symbol,$hour ORDER BY bucket_at) prev_last FROM price_bars WHERE n>0 AND {$only('symbol')}) x
                      GROUP BY competition_id,symbol,hr) q USING(competition_id,symbol,bucket_at)"],
            'fact_trading_daily' => ['competition_id,trade_date,symbol,side,trader_type,fills,quantity,turnover_cents,fee_cents', "SELECT competition_id,trade_date,symbol,side,trader_type,COUNT(*) fills,SUM(quantity) quantity,SUM(amount) turnover_cents,SUM(fee) fee_cents
                FROM ({$side('buy', 'buyer')} UNION ALL {$side('sell', 'seller')}) x WHERE {$only('symbol')} GROUP BY competition_id,trade_date,symbol,side,trader_type"],
        ];
    }

    public static function rebuild(Db $db): void {
        $db->tx(function () use ($db): void {
            $db->lockMarket();
            foreach (self::tables() as $table => [$columns, $sql]) {
                self::refill($db, $table, $columns, $sql, '1');
                if ($extra = self::tables()[$table][2] ?? null) $db->run("INSERT INTO $table($columns,volume) $extra");
            }
        });
    }

    /** 合股後只重算這檔股票的時 K（分 K 已經直接換算，時 K 的成交量要等於分鐘加總）。呼叫端要在交易裡。 */
    public static function rebuildHours(Db $db, string $symbol): void {
        [$columns, $sql] = self::tables($symbol)['price_bars_1h'];
        self::refill($db, 'price_bars_1h', $columns, $sql, 'symbol=' . $db->quote($symbol));
    }

    private static function refill(Db $db, string $table, string $columns, string $sql, string $where): void {
        $columns .= $table === 'fact_trading_daily' ? '' : ',volume';
        $db->run("DELETE FROM $table WHERE $where");
        $db->run("INSERT INTO $table($columns) SELECT $columns FROM ($sql) t");
    }

    /** 每張表有幾列和重算的結果不同（正常是 0）。K 線只比有報價的列。 */
    public static function audit(Db $db): array {
        $out = [];
        foreach (self::tables() as $table => [$columns, $sql]) {
            $bars = str_starts_with($table, 'price_bars');
            $saved = "SELECT $columns FROM $table" . ($bars ? ' WHERE n>0' : '');
            $out[$table] = $db->value("WITH fresh AS (SELECT $columns FROM ($sql) t" . ($bars ? ' WHERE n>0' : '') . "),saved AS ($saved)
                SELECT COUNT(*) FROM ((SELECT * FROM fresh EXCEPT SELECT * FROM saved) UNION ALL (SELECT * FROM saved EXCEPT SELECT * FROM fresh)) diff");
        }
        return $out;
    }
}

/**
 * 走勢圖資料：把報價依時間分組成 K 線（開高低收、筆數、成交量）與缺口。
 * 間隔 1 分鐘以上走三層：頭尾不完整的分鐘讀原始報價，中間完整的分鐘讀 price_bars，間隔是整小時時，完整的小時讀 price_bars_1h。
 * 結果和直接掃原始報價（$useBars=false，測試用）逐欄位相同，缺口也精確到每一筆報價。
 */
final class HistoryService {
    private const INTERVALS = [5, 30, 60, 300, 900, 3600, 86400];
    private const MAX_POINTS = 1200;
    public function __construct(private Db $db, private bool $useBars = true) {}

    public function query(array $input, ?DateTimeImmutable $now = null): array {
        $now ??= \utcNow();
        [$symbol, $interval, $all, $from, $to] = $this->parse($input);
        $isIndex = $symbol === CompanyProfiles::INDEX_SYMBOL;
        if (!$isIndex && !$this->db->row('SELECT 1 FROM companies WHERE symbol=?', [$symbol])) throw new GameError('股票代碼不存在。', 'unknown_symbol', 404);
        // 最早、最晚的報價：沿主鍵各讀一列，不掃整段歷史
        $probe = $isIndex ? $this->db->value('SELECT MIN(symbol) FROM companies') : $symbol;
        $edge = fn(string $column, string $order) => $this->db->value("SELECT $column FROM price_bars WHERE competition_id=1 AND symbol=? AND n>0 ORDER BY bucket_at $order LIMIT 1", [$probe]);
        [$first, $last] = ($f = $edge('first_at', 'ASC')) ? [utc($f), utc($edge('last_at', 'DESC'))] : [null, null];
        if ($all) [$from, $to] = [$first, $last];
        $seconds = $interval ?? $this->automatic($from, $to);
        if ($from && $this->buckets($from, $to, $seconds) > self::MAX_POINTS) throw new HistoryIntervalError($this->automatic($from, $to));
        $iso = fn(?DateTimeImmutable $t) => $t?->format(DATE_ATOM);
        $result = ['symbol' => $symbol, 'available' => ['from' => $iso($first), 'to' => $iso($last)], 'requested' => ['from' => $iso($from), 'to' => $iso($to)], 'interval_seconds' => $seconds,
            'points' => [], 'gaps' => [], 'gap_count' => 0, 'gaps_truncated' => false, 'has_partial_bar' => false, 'events' => [], 'server_time' => stamp($now, DATE_ATOM)];
        if (!$from || !$first || $from > $last || $to < $first) return $result;

        $bars = $this->useBars && $seconds % 60 === 0;
        if ($isIndex) [$rows, $gaps, $volume] = [$this->index($from, $to, $seconds, $bars), [], []];
        else {
            [$rows, $gaps] = $bars ? $this->fromBars($symbol, $from, $to, $seconds) : $this->fromQuotes($symbol, $from, $to, $seconds);
            $volume = $this->volume($symbol, $from, $to, $seconds, $bars);
        }
        foreach ($rows as $b) {
            $start = (int)$b['bucket'];
            $end = $start + $seconds;
            $incomplete = $from->getTimestamp() > $start || min($to->getTimestamp(), utc($b['z'])->getTimestamp()) < $end - 5 || $now->getTimestamp() < $end || $b['n'] < intdiv($seconds, 5);
            $result['points'][] = ['at' => gmdate(DATE_ATOM, $start), 'open_cents' => (int)$b['o'], 'high_cents' => (int)$b['h'], 'low_cents' => (int)$b['l'], 'close_cents' => (int)$b['c'], 'count' => (int)$b['n'],
                'first_at' => iso($b['f']), 'last_at' => iso($b['z']), 'gap_before' => (bool)$b['gap'], 'incomplete' => $incomplete, 'volume' => $volume[$start] ?? 0];
            $result['has_partial_bar'] = $result['has_partial_bar'] || $incomplete;
        }
        $result['gap_count'] = count($gaps);
        $result['gaps_truncated'] = count($gaps) > self::MAX_POINTS;
        $result['gaps'] = array_map(fn($g) => ['from' => iso($g[0]), 'to' => iso($g[1])], array_slice($gaps, 0, self::MAX_POINTS));
        $result['events'] = $this->events($isIndex ? null : $symbol, $from, $to);
        return $result;
    }

    /** 一段時間依間隔分組的 SQL 式子（台北時間對齊，所以日 K 從台北的午夜開始）。 */
    private static function bucket(string $column, int $seconds): string { return "FLOOR((UNIX_TIMESTAMP($column)+28800)/$seconds)*$seconds-28800"; }

    /** 對照組：直接掃範圍內每一筆報價。LAG 在分組之前算，所以 K 線裡面的缺口也看得到。 */
    private function fromQuotes(string $symbol, DateTimeImmutable $from, DateTimeImmutable $to, int $seconds): array {
        $raw = 'WITH raw AS (SELECT b.slot_at t,p.price_cents v,' . self::bucket('b.slot_at', $seconds) . ' bucket,LAG(b.slot_at) OVER (ORDER BY b.slot_at) prev
            FROM market_batches b JOIN prices p ON p.batch_id=b.id AND p.symbol=? WHERE b.competition_id=1 AND b.slot_at BETWEEN CAST(? AS DATETIME(6)) AND CAST(? AS DATETIME(6)))';
        $args = [$symbol, stamp($from, 'Y-m-d H:i:s.u'), stamp($to, 'Y-m-d H:i:s.u')];
        $rows = $this->db->rows("$raw SELECT bucket,SUBSTRING_INDEX(GROUP_CONCAT(v ORDER BY t),',',1) o,MAX(v) h,MIN(v) l,SUBSTRING_INDEX(GROUP_CONCAT(v ORDER BY t DESC),',',1) c,
            COUNT(*) n,MIN(t) f,MAX(t) z,COALESCE(MAX(TIMESTAMPDIFF(SECOND,prev,t)>5),0) gap FROM raw GROUP BY bucket ORDER BY bucket", $args);
        $gaps = array_map(fn($g) => [$g['prev'], $g['t']], $this->db->rows("$raw SELECT prev,t FROM raw WHERE TIMESTAMPDIFF(SECOND,prev,t)>5 ORDER BY t", $args));
        return [$rows, $gaps];
    }

    /**
     * 同樣的結果，改由「單位」組成：頭尾不完整的分鐘（原始報價）、完整的分鐘（price_bars）、完整的小時（price_bars_1h）。
     * 每個單位只落在一根 K 線裡。單位之間的缺口用 LAG 看相鄰單位；單位裡的缺口只有 gap_inside 標記的單位才回原始報價，
     * 而且把這些單位併成幾段時間，用一個「多段範圍」條件一次讀完（2026-12-02 的教訓：逐一子查詢用不到範圍索引）。
     */
    private function fromBars(string $symbol, DateTimeImmutable $from, DateTimeImmutable $to, int $seconds): array {
        $fromSec = $from->getTimestamp() + ((int)$from->format('u') > 0 ? 1 : 0);
        $toSec = $to->getTimestamp();
        $at = fn(int $ts) => gmdate('Y-m-d H:i:s', $ts);
        $minute = "CAST(DATE_FORMAT(b.slot_at,'%Y-%m-%d %H:%i:00') AS DATETIME)";
        $edge = fn(int $lo, int $hi) => ["SELECT bucket_at,CAST(SUBSTRING_INDEX(GROUP_CONCAT(v ORDER BY t),',',1) AS SIGNED) open_cents,MAX(v) high_cents,MIN(v) low_cents,
            CAST(SUBSTRING_INDEX(GROUP_CONCAT(v ORDER BY t DESC),',',1) AS SIGNED) close_cents,COUNT(*) n,MIN(t) first_at,MAX(t) last_at,COALESCE(MAX(TIMESTAMPDIFF(SECOND,prev,t)>5),0) gap_inside,60 span
            FROM (SELECT $minute bucket_at,b.slot_at t,p.price_cents v,LAG(b.slot_at) OVER (PARTITION BY $minute ORDER BY b.slot_at) prev
                  FROM market_batches b JOIN prices p ON p.batch_id=b.id AND p.symbol=? WHERE b.competition_id=1 AND b.slot_at BETWEEN ? AND ?) e GROUP BY bucket_at", [$symbol, $at($lo), $at($hi)]];
        $stored = fn(string $table, int $span, int $lo, int $hi) => ["SELECT bucket_at,open_cents,high_cents,low_cents,close_cents,n,first_at,last_at,gap_inside,$span span
            FROM $table WHERE competition_id=1 AND symbol=? AND n>0 AND bucket_at>=? AND bucket_at<?", [$symbol, $at($lo), $at($hi)]];
        $units = [];
        [$innerFrom, $innerEnd] = [intdiv($fromSec + 59, 60) * 60, intdiv($toSec + 1, 60) * 60];
        if ($innerFrom < $innerEnd) {
            [$hourFrom, $hourEnd] = [intdiv($innerFrom + 3599, 3600) * 3600, intdiv($innerEnd, 3600) * 3600];
            $units[] = $edge($fromSec, $innerFrom - 1);
            if ($seconds % 3600 === 0 && $hourFrom < $hourEnd) array_push($units, $stored('price_bars', 60, $innerFrom, $hourFrom), $stored('price_bars_1h', 3600, $hourFrom, $hourEnd), $stored('price_bars', 60, $hourEnd, $innerEnd));
            else $units[] = $stored('price_bars', 60, $innerFrom, $innerEnd);
            $units[] = $edge($innerEnd, $toSec);
        } else $units[] = $edge($fromSec, $toSec);
        $u = 'WITH u AS (' . implode(' UNION ALL ', array_column($units, 0)) . '),ul AS (SELECT u.*,' . self::bucket('bucket_at', $seconds) . ' bucket,LAG(last_at) OVER (ORDER BY bucket_at) prev FROM u)';
        $args = array_merge(...array_column($units, 1));
        // 開盤、收盤：把「第幾分鐘」和價格併成一個整數取最小、最大，比 GROUP_CONCAT 排序快。
        // 有缺口的單位順便列在 gap_units（之前的最後一筆|這個單位的第一筆|單位開始|分或時|單位裡有沒有缺口），不必再算一次。
        $this->db->exec('SET SESSION group_concat_max_len=1048576');
        $key = 'UNIX_TIMESTAMP(bucket_at) DIV 60*10000000000';
        $between = 'COALESCE(TIMESTAMPDIFF(SECOND,prev,first_at)>5,0)';
        $rows = $this->db->rows("$u SELECT bucket,MIN($key+open_cents) MOD 10000000000 o,MAX(high_cents) h,MIN(low_cents) l,MAX($key+close_cents) MOD 10000000000 c,
            SUM(n) n,MIN(first_at) f,MAX(last_at) z,MAX(gap_inside OR $between) gap,
            GROUP_CONCAT(IF(gap_inside OR $between,CONCAT_WS('|',IF($between,prev,''),first_at,UNIX_TIMESTAMP(bucket_at),span,gap_inside),NULL) ORDER BY bucket_at) gap_units
            FROM ul GROUP BY bucket ORDER BY bucket", $args);

        // 缺口：單位之間直接得到；單位裡面的，依單位（分或時）分段回原始報價找
        $gaps = [];
        $ranges = [60 => [], 3600 => []];
        foreach (array_filter(array_column($rows, 'gap_units')) as $list) foreach (explode(',', $list) as $item) {
            [$prev, $firstAt, $unitAt, $span, $inside] = explode('|', $item);
            if ($prev !== '') $gaps[] = [$prev, $firstAt];
            if (!$inside) continue;
            $span = (int)$span;
            [$lo, $hi] = [max($fromSec, (int)$unitAt), min($toSec, (int)$unitAt + $span - 1)];
            $r = &$ranges[$span];
            if ($r && end($r)[1] + 1 >= $lo) $r[array_key_last($r)][1] = $hi; else $r[] = [$lo, $hi];
            unset($r);
        }
        foreach ([60 => '%Y-%m-%d %H:%i', 3600 => '%Y-%m-%d %H'] as $span => $unit) {
            if (!$ranges[$span]) continue;
            $where = implode(' OR ', array_fill(0, count($ranges[$span]), 'b.slot_at BETWEEN ? AND ?'));
            $rangeArgs = array_merge(...array_map(fn($r) => [$at($r[0]), $at($r[1])], $ranges[$span]));
            foreach ($this->db->rows("SELECT prev,t FROM (SELECT b.slot_at t,LAG(b.slot_at) OVER (PARTITION BY DATE_FORMAT(b.slot_at,'$unit') ORDER BY b.slot_at) prev
                    FROM market_batches b JOIN prices p ON p.batch_id=b.id AND p.symbol=? WHERE b.competition_id=1 AND ($where)) x WHERE TIMESTAMPDIFF(SECOND,prev,t)>5", [$symbol, ...$rangeArgs]) as $g) $gaps[] = [$g['prev'], $g['t']];
        }
        usort($gaps, fn($a, $b) => strcmp($a[1], $b[1]));
        return [$rows, $gaps];
    }

    /**
     * 每根 K 線的成交股數：成交時間落在 [from, to] 的成交，換成合股後的單位。
     * 走 K 線時，完整的分鐘（或小時）讀 K 線表已加總的成交量，只有頭尾不完整的部分讀成交紀錄。
     */
    private function volume(string $symbol, DateTimeImmutable $from, DateTimeImmutable $to, int $seconds, bool $bars): array {
        $ratio = 'COALESCE((SELECT ROUND(EXP(SUM(LN(ratio)))) FROM corporate_actions WHERE symbol=f.symbol AND last_fill_id>=f.id),1)';
        $tape = fn(string $lo, string $hi, string $op) => ["SELECT created_at t,quantity/$ratio q FROM trade_fills f WHERE competition_id=1 AND symbol=? AND created_at>=CAST(? AS DATETIME(6)) AND created_at$op CAST(? AS DATETIME(6))", [$symbol, $lo, $hi]];
        $stored = fn(string $table, int $lo, int $hi) => ["SELECT bucket_at t,volume q FROM $table WHERE competition_id=1 AND symbol=? AND bucket_at>=? AND bucket_at<?", [$symbol, gmdate('Y-m-d H:i:s', $lo), gmdate('Y-m-d H:i:s', $hi)]];
        [$lo, $hi] = [stamp($from, 'Y-m-d H:i:s.u'), stamp($to, 'Y-m-d H:i:s.u')];
        $us = fn(DateTimeImmutable $d) => $d->getTimestamp() * 1000000 + (int)$d->format('u');
        // 一分鐘算完整：它的第一毫秒和最後一毫秒都在範圍內（成交時間精確到毫秒）
        [$innerFrom, $innerEnd] = [intdiv($us($from) + 59999999, 60000000) * 60, intdiv($us($to) + 1000, 60000000) * 60];
        if (!$bars || $innerFrom >= $innerEnd) $parts = [$tape($lo, $hi, '<=')];
        else {
            [$hourFrom, $hourEnd] = [intdiv($innerFrom + 3599, 3600) * 3600, intdiv($innerEnd, 3600) * 3600];
            $parts = [$tape($lo, gmdate('Y-m-d H:i:s', $innerFrom), '<')];
            if ($seconds % 3600 === 0 && $hourFrom < $hourEnd) array_push($parts, $stored('price_bars', $innerFrom, $hourFrom), $stored('price_bars_1h', $hourFrom, $hourEnd), $stored('price_bars', $hourEnd, $innerEnd));
            else $parts[] = $stored('price_bars', $innerFrom, $innerEnd);
            $parts[] = $tape(gmdate('Y-m-d H:i:s', $innerEnd), $hi, '<=');
        }
        $rows = $this->db->rows('SELECT ' . self::bucket('t', $seconds) . ' bucket,ROUND(SUM(q)) q FROM (' . implode(' UNION ALL ', array_column($parts, 0)) . ') v GROUP BY bucket', array_merge(...array_column($parts, 1)));
        return array_map('intval', array_column($rows, 'q', 'bucket'));
    }

    /**
     * 潮汐指數 = 全部公司市值 ÷ 起始市值 × 1000 點，只用九家都有報價的時間點。1 分鐘以上用分 K（整小時的間隔用時 K），
     * 更細的用原始報價。指數只知道每個單位的開盤和收盤，所以高低點取各單位開收的最高、最低。
     */
    private function index(DateTimeImmutable $from, DateTimeImmutable $to, int $seconds, bool $bars): array {
        $etf = $this->db->quote(CompanyProfiles::ETF_SYMBOL);
        $count = (int)$this->db->value("SELECT COUNT(*) FROM companies WHERE symbol<>$etf");
        $at = fn(int $ts) => gmdate('Y-m-d H:i:s', $ts);
        $stored = fn(string $table, int $lo, int $hi) => ["SELECT bucket_at t,SUM(c.shares_outstanding*open_cents) vo,SUM(c.shares_outstanding*close_cents) vc,MIN(n) n,MIN(first_at) f,MAX(last_at) z
            FROM $table b JOIN companies c USING(symbol) WHERE c.symbol<>$etf AND b.competition_id=1 AND n>0 AND bucket_at>=? AND bucket_at<? GROUP BY bucket_at HAVING COUNT(*)=$count", [$at($lo), $at($hi)]];
        if ($bars) {
            // 分 K 取 bucket_at 在 [from 那一分鐘, to] 之間的整根
            [$lo, $hi] = [intdiv($from->getTimestamp(), 60) * 60, intdiv($to->getTimestamp(), 60) * 60 + 60];
            [$hourFrom, $hourEnd] = [intdiv($lo + 3599, 3600) * 3600, intdiv($hi, 3600) * 3600];
            $units = $seconds % 3600 === 0 && $hourFrom < $hourEnd
                ? [$stored('price_bars', $lo, $hourFrom), $stored('price_bars_1h', $hourFrom, $hourEnd), $stored('price_bars', $hourEnd, $hi)]
                : [$stored('price_bars', $lo, $hi)];
        } else $units = [["SELECT b.slot_at t,SUM(c.shares_outstanding*p.price_cents) vo,SUM(c.shares_outstanding*p.price_cents) vc,1 n,b.slot_at f,b.slot_at z
            FROM market_batches b JOIN prices p ON p.batch_id=b.id JOIN companies c USING(symbol) WHERE c.symbol<>$etf AND b.competition_id=1 AND b.slot_at BETWEEN CAST(? AS DATETIME(6)) AND CAST(? AS DATETIME(6)) GROUP BY b.slot_at HAVING COUNT(*)=$count",
            [stamp($from, 'Y-m-d H:i:s.u'), stamp($to, 'Y-m-d H:i:s.u')]]];
        $idx = fn(string $v) => 'ROUND(' . CompanyProfiles::INDEX_BASE * 100 . "*$v/(SELECT SUM(shares_outstanding*initial_price_cents) FROM companies WHERE symbol<>$etf))";
        return $this->db->rows('WITH s AS (' . implode(' UNION ALL ', array_column($units, 0)) . '),k AS (SELECT s.*,' . self::bucket('t', $seconds) . " bucket,{$idx('vo')} o,{$idx('vc')} c FROM s)
            SELECT bucket,SUBSTRING_INDEX(GROUP_CONCAT(o ORDER BY t),',',1) o,MAX(GREATEST(o,c)) h,MIN(LEAST(o,c)) l,SUBSTRING_INDEX(GROUP_CONCAT(c ORDER BY t DESC),',',1) c,
            SUM(n) n,MIN(f) f,MAX(z) z,0 gap FROM k GROUP BY bucket ORDER BY bucket", array_merge(...array_column($units, 1)));
    }

    /** 走勢圖上標示的新聞；指數只標全市場的新聞。 */
    private function events(?string $symbol, DateTimeImmutable $from, DateTimeImmutable $to): array {
        $rows = $this->db->rows("SELECT e.active_at,e.payload->>'$.title' title,e.payload->>'$.strength' strength," . ($symbol === null ? "CAST(e.payload->>'$.impact_bps' AS SIGNED)" : 'i.impact_bps') . ' bps FROM game_events e '
            . ($symbol === null ? '' : 'JOIN event_impacts i ON i.event_id=e.id AND i.symbol=' . $this->db->quote($symbol)) . ' WHERE e.competition_id=1 AND e.active_at BETWEEN ? AND ? AND e.cancelled_at IS NULL AND e.active_at<=(SELECT MAX(slot_at) FROM market_batches WHERE competition_id=1)'
            . ($symbol === null ? " AND e.payload->>'$.scope'='market'" : '') . ' ORDER BY e.active_at DESC LIMIT 200', [stamp($from), stamp($to)]);
        return array_map(fn($e) => ['at' => iso($e['active_at']), 'title' => $e['title'] ?? '市場消息', 'sentiment' => [-1 => 'negative', 0 => 'neutral', 1 => 'positive'][$e['bps'] <=> 0], 'strength' => $e['strength'] ?? '', 'impact_bps' => (int)$e['bps']], $rows);
    }

    private function parse(array $input): array {
        $invalid = fn() => throw new GameError('歷史查詢參數格式不正確。', 'invalid_history');
        foreach (['symbol', 'from', 'to', 'range', 'interval'] as $key) if (isset($input[$key]) && !is_string($input[$key])) $invalid();
        $time = function (string $text) use ($invalid): DateTimeImmutable {
            if (!preg_match('/^[1-9]\d{3}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/D', $text) || str_starts_with($text, '9999')) $invalid();
            try { $date = new DateTimeImmutable($text); } catch (\Exception) { $invalid(); }
            if (DateTimeImmutable::getLastErrors()) $invalid(); // 例如 2 月 30 日
            return $date->setTimezone(new \DateTimeZone('UTC'));
        };
        $interval = $input['interval'] ?? 'auto';
        $all = ($input['range'] ?? null) === 'all';
        if (!preg_match('/^[A-Z][A-Z0-9]{0,7}$/D', $input['symbol'] ?? '') || ($interval !== 'auto' && !in_array($interval, array_map('strval', self::INTERVALS), true))
            || (isset($input['range']) && !$all) || ($all && (isset($input['from']) || isset($input['to'])))) $invalid();
        [$from, $to] = $all ? [null, null] : [$time($input['from'] ?? ''), $time($input['to'] ?? '')];
        if ($from > $to) $invalid();
        return [$input['symbol'], $interval === 'auto' ? null : (int)$interval, $all, $from, $to];
    }

    /** 選最細、但不超過 1200 個點的間隔。 */
    private function automatic(?DateTimeImmutable $from, ?DateTimeImmutable $to): int {
        if (!$from) return 5;
        foreach (self::INTERVALS as $seconds) if ($this->buckets($from, $to, $seconds) <= self::MAX_POINTS) return $seconds;
        while ($this->buckets($from, $to, $seconds) > self::MAX_POINTS) $seconds += 86400;
        return $seconds;
    }
    private function buckets(DateTimeImmutable $from, DateTimeImmutable $to, int $seconds): int { return (int)(floor(($to->getTimestamp() + 28800) / $seconds) - floor(($from->getTimestamp() + 28800) / $seconds) + 1); }
}

/** 資料倉儲報表（OLAP）：星狀綱要，中心是 fact_trading_daily，用 ROLLUP 做上捲與下鑽。 */
final class Warehouse {
    public const TRADER_TYPES = ['player' => '玩家', 'agent' => 'Agent', 'bot' => '機器人'];
    public const REPORTS = ['company', 'date', 'cube'];
    public function __construct(private Db $db) {}

    public function report(array $input): array {
        $report = $input['report'] ?? 'company';
        if (!in_array($report, self::REPORTS, true)) throw new GameError('分析報表不存在。', 'invalid_report');
        $trader = $input['trader'] ?? '';
        if ($trader !== '' && (!is_string($trader) || !isset(self::TRADER_TYPES[$trader]))) throw new GameError('交易者類型不正確。', 'invalid_trader');
        $available = $this->db->row('SELECT MIN(trade_date) `from`,MAX(trade_date) `to` FROM fact_trading_daily WHERE competition_id=1');
        $from = $this->day($input['from'] ?? '') ?? $available['from'] ?? gmdate('Y-m-d');
        $to = $this->day($input['to'] ?? '') ?? $available['to'] ?? gmdate('Y-m-d');
        $where = 'f.competition_id = 1 AND f.trade_date BETWEEN ? AND ?';
        $args = [$from, $to];
        if ($report === 'cube') { $trader = ''; $args = [...$args, ...$args]; }
        if ($trader !== '') { $where .= ' AND f.trader_type = ?'; $args[] = $trader; }
        $measures = 'SUM(f.turnover_cents) AS turnover_cents, SUM(f.quantity) AS quantity, SUM(f.fills) AS fills';
        $sides = "SUM(IF(f.side = 'buy', f.turnover_cents, 0)) AS buy_cents, SUM(IF(f.side = 'sell', f.turnover_cents, 0)) AS sell_cents";
        $sql = match ($report) {
            'company' => "SELECT c.sector, f.symbol, IF(GROUPING(f.symbol), NULL, MAX(c.name)) AS name, GROUPING(c.sector) AS g1, GROUPING(f.symbol) AS g2, $measures
FROM fact_trading_daily f JOIN companies c ON c.symbol = f.symbol
WHERE $where AND f.side = 'buy'
GROUP BY c.sector, f.symbol WITH ROLLUP",
            'date' => "WITH f AS (
  SELECT f.*, DATE_FORMAT(f.trade_date, '%Y-%m') AS month_key, f.trade_date - INTERVAL WEEKDAY(f.trade_date) DAY AS week_start, f.trade_date AS date_key
  FROM fact_trading_daily f WHERE $where AND f.side = 'buy'
)
SELECT month_key, week_start, date_key, GROUPING(month_key) AS g1, GROUPING(week_start) AS g2, GROUPING(date_key) AS g3, $measures
FROM f GROUP BY month_key, week_start, date_key WITH ROLLUP",
            'cube' => "-- MySQL 沒有 CUBE：CUBE(產業, 交易者) = ROLLUP(產業, 交易者) ∪ GROUP BY 交易者
SELECT c.sector, f.trader_type, GROUPING(c.sector) AS g1, GROUPING(f.trader_type) AS g2, $sides
FROM fact_trading_daily f JOIN companies c ON c.symbol = f.symbol
WHERE $where
GROUP BY c.sector, f.trader_type WITH ROLLUP
UNION ALL
SELECT NULL, f.trader_type, 1, 0, $sides
FROM fact_trading_daily f
WHERE $where
GROUP BY f.trader_type",
        };
        $started = hrtime(true);
        $rows = $this->db->rows($sql, $args);
        $ms = round((hrtime(true) - $started) / 1e6, 2);
        foreach ($rows as &$row) foreach ($row as $k => $v) if ($v !== null && preg_match('/_cents$|^(quantity|fills)$/', $k)) $row[$k] = (int)$v;
        return ['report' => $report, 'from' => $from, 'to' => $to, 'available' => $available, 'trader' => $trader ?: null, 'trader_types' => self::TRADER_TYPES, 'rows' => $rows, 'sql' => $sql, 'params' => $args, 'query_ms' => $ms];
    }

    private function day(mixed $value): ?string {
        if ($value === '') return null;
        if (!is_string($value) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) throw new GameError('日期格式應為 YYYY-MM-DD。', 'invalid_date');
        return $value;
    }
}

/** 資料探勘：新聞影響的迴歸、異常漲跌、公司分群、交易者分群、購物籃關聯規則。 */
final class MarketMining {
    public const REPORTS = ['regression', 'anomalies', 'company_clusters', 'trader_clusters', 'basket_rules'];
    public function __construct(private Db $db) {}

    public function report(string $name): array {
        $started = hrtime(true);
        $result = match ($name) {
            'regression' => $this->regression(), 'anomalies' => $this->anomalies(), 'company_clusters' => $this->companyClusters(), 'trader_clusters' => $this->traderClusters(), 'basket_rules' => $this->basketRules(),
            default => throw new GameError('分析報表不存在。', 'invalid_report'),
        };
        return ['report' => $name] + $result + ['query_ms' => round((hrtime(true) - $started) / 1e6, 1), 'generated_at' => gmdate(DATE_ATOM)];
    }

    /** 線性迴歸：新聞強度（x）和 1、5、30 分鐘後的漲跌（y）有沒有關係。 */
    private function regression(): array {
        $after = fn(int $m) => "JOIN price_bars a$m ON a$m.competition_id = 1 AND a$m.symbol = ev.symbol AND a$m.n > 0 AND a$m.bucket_at = ev.m + INTERVAL $m MINUTE";
        $sql = "WITH ev AS (
  SELECT i.symbol, i.impact_bps AS x, CAST(DATE_FORMAT(e.active_at, '%Y-%m-%d %H:%i:00') AS DATETIME) AS m
  FROM game_events e JOIN event_impacts i ON i.event_id = e.id
  WHERE e.competition_id = 1 AND e.active_at >= UTC_TIMESTAMP() - INTERVAL 3 DAY AND e.active_at < UTC_TIMESTAMP() - INTERVAL 31 MINUTE AND e.cancelled_at IS NULL)
SELECT ev.symbol, ev.x,
       (a1.close_cents - b.close_cents) * 10000 / b.close_cents AS y1,
       (a5.close_cents - b.close_cents) * 10000 / b.close_cents AS y5,
       (a30.close_cents - b.close_cents) * 10000 / b.close_cents AS y30
FROM ev
JOIN price_bars b ON b.competition_id = 1 AND b.symbol = ev.symbol AND b.n > 0 AND b.bucket_at = ev.m - INTERVAL 1 MINUTE
{$after(1)}
{$after(5)}
{$after(30)}";
        $rows = $this->db->rows($sql);
        $fits = $points = [];
        foreach ([1, 5, 30] as $minutes) $fits[$minutes] = self::fit(array_column($rows, 'x'), array_column($rows, "y$minutes"));
        for ($i = 0; $i < count($rows); $i += max(1, intdiv(count($rows), 400))) $points[] = [$rows[$i]['x'], round((float)$rows[$i]['y5'], 1)];
        return ['n' => count($rows), 'fits' => $fits, 'points' => $points, 'sql' => $sql];
    }

    /** 最小平方法：斜率、截距、R²，以及相關係數 r。 */
    private static function fit(array $x, array $y): array {
        $n = count($x);
        if ($n < 3) return ['n' => $n, 'slope' => null, 'intercept' => null, 'r2' => null, 'r' => 0.0];
        $mx = array_sum($x) / $n;
        $my = array_sum($y) / $n;
        $xy = $xx = $yy = 0.0;
        foreach ($x as $i => $v) { $xy += ($v - $mx) * ($y[$i] - $my); $xx += ($v - $mx) ** 2; $yy += ($y[$i] - $my) ** 2; }
        $slope = $xx > 0 ? $xy / $xx : 0.0;
        $r = $xx > 0 && $yy > 0 ? $xy / sqrt($xx * $yy) : 0.0;
        return ['n' => $n, 'slope' => round($slope, 3), 'intercept' => round($my - $slope * $mx, 2), 'r2' => round($r * $r, 3), 'r' => $r];
    }

    /** 異常偵測：一分鐘漲跌超過平均 4 個標準差，並找出當時的新聞與是誰在買賣。 */
    private function anomalies(): array {
        $sql = "WITH r AS (
  SELECT symbol, bucket_at, close_cents, (close_cents - LAG(close_cents) OVER w) * 10000 / LAG(close_cents) OVER w AS ret, TIMESTAMPDIFF(SECOND, LAG(bucket_at) OVER w, bucket_at) AS gap
  FROM price_bars WHERE competition_id = 1 AND n > 0 AND bucket_at >= UTC_TIMESTAMP() - INTERVAL 1 DAY
  WINDOW w AS (PARTITION BY symbol ORDER BY bucket_at)),
s AS (SELECT r.*, AVG(ret) OVER (PARTITION BY symbol) AS mu, STDDEV_POP(ret) OVER (PARTITION BY symbol) AS sd FROM r WHERE gap = 60)
SELECT symbol, bucket_at, close_cents, ROUND(ret, 1) AS ret_bps, ROUND((ret - mu) / sd, 1) AS z, ROUND(sd, 1) AS sd_bps
FROM s WHERE sd > 0 AND ABS(ret - mu) >= 4 * sd ORDER BY ABS((ret - mu) / sd) DESC LIMIT 15";
        $rows = array_map(function (array $r): array {
            $args = [$r['symbol'], $r['bucket_at'], $r['bucket_at']];
            $takers = $this->db->rows("SELECT trader_type(IF(taker_side='buy',buy_instruction_id,sell_instruction_id)) t,SUM(quantity) q FROM trade_fills WHERE competition_id=1 AND symbol=? AND created_at>=? AND created_at<?+INTERVAL 1 MINUTE GROUP BY t", $args);
            return ['symbol' => $r['symbol'], 'at' => iso($r['bucket_at']), 'close_cents' => $r['close_cents'], 'ret_bps' => (float)$r['ret_bps'], 'z' => (float)$r['z'], 'sd_bps' => (float)$r['sd_bps'],
                'news' => $this->db->row("SELECT e.payload->>'$.title' title,i.impact_bps FROM game_events e JOIN event_impacts i ON i.event_id=e.id AND i.symbol=?
                    WHERE e.competition_id=1 AND e.active_at BETWEEN ?-INTERVAL 2 MINUTE AND ?+INTERVAL 1 MINUTE ORDER BY ABS(i.impact_bps) DESC LIMIT 1", $args),
                'takers' => array_map('intval', array_column($takers, 'q', 't'))];
        }, $this->db->rows($sql));
        return ['rows' => $rows, 'sql' => $sql];
    }

    /** 公司分群：算每小時漲跌的相關係數，把最像的兩群一直合併，再和真正的產業比對。 */
    private function companyClusters(): array {
        $sql = "SELECT b.symbol, b.bucket_at, b.close_cents, c.sector
FROM price_bars b JOIN companies c ON c.symbol = b.symbol
WHERE b.competition_id = 1 AND b.n > 0 AND MINUTE(b.bucket_at) = 0 AND b.bucket_at >= UTC_TIMESTAMP() - INTERVAL 3 DAY
ORDER BY b.symbol, b.bucket_at";
        $returns = $sector = $previous = [];
        foreach ($this->db->rows($sql) as $r) {
            $s = $r['symbol'];
            $sector[$s] = $r['sector'];
            $returns[$s] ??= [];
            if (isset($previous[$s])) $returns[$s][$r['bucket_at']] = ($r['close_cents'] - $previous[$s]) / $previous[$s];
            $previous[$s] = $r['close_cents'];
        }
        $symbols = array_keys($sector);
        $corr = $merges = [];
        foreach ($symbols as $a) foreach ($symbols as $b) $corr[$a][$b] = $a === $b ? 1.0 : round(self::fit(array_values(array_intersect_key($returns[$a], $returns[$b])), array_values(array_intersect_key($returns[$b], $returns[$a])))['r'], 3);
        $clusters = array_map(fn($s) => [$s], $symbols);
        while (count($clusters) > max(1, count(array_unique($sector)))) {
            $best = [0, 0, -2];
            foreach ($clusters as $i => $left) foreach ($clusters as $j => $right) {
                if ($j <= $i) continue;
                $sum = 0;
                foreach ($left as $a) foreach ($right as $b) $sum += $corr[$a][$b];
                $similarity = $sum / count($left) / count($right);
                if ($similarity > $best[2]) $best = [$i, $j, $similarity];
            }
            [$i, $j, $similarity] = $best;
            $merges[] = ['left' => $clusters[$i], 'right' => $clusters[$j], 'similarity' => round($similarity, 3)];
            $clusters[$i] = [...$clusters[$i], ...$clusters[$j]];
            array_splice($clusters, $j, 1);
        }
        $hit = array_sum(array_map(fn($c) => max(array_count_values(array_map(fn($s) => $sector[$s], $c))), $clusters));
        return ['symbols' => $symbols, 'sectors' => $sector, 'correlation' => $corr, 'clusters' => $clusters, 'merges' => $merges, 'purity' => $symbols ? round($hit / count($symbols), 3) : null, 'hours' => $returns ? max(array_map('count', $returns)) : 0, 'sql' => $sql];
    }

    /** 交易者分群（K-means，k=3）：依下單頻率、股數、市價比例等特徵分成三種人。 */
    private function traderClusters(): array {
        $sql = "SELECT m.id, u.name, CASE WHEN u.role = 'bot' THEN 'bot' WHEN MAX(i.channel = 'api') THEN 'agent' ELSE 'player' END AS trader_type,
       COUNT(*) / 24 AS orders, AVG(i.quantity) AS avg_qty, AVG(i.order_type = 'market') AS market_share, AVG(i.status = 'cancelled') AS cancel_share,
       AVG(i.side IN ('buy', 'cover')) AS buy_share, AVG(i.side IN ('short', 'cover')) AS short_share, COUNT(DISTINCT i.symbol) AS symbols
FROM trade_instructions i JOIN memberships m ON m.id = i.membership_id JOIN users u ON u.id = m.user_id
WHERE m.competition_id = 1 AND i.created_at >= UTC_TIMESTAMP() - INTERVAL 1 DAY
GROUP BY m.id, u.name, u.role HAVING COUNT(*) >= 3";
        $features = ['orders' => '每小時下單', 'avg_qty' => '平均股數', 'market_share' => '市價單比例', 'cancel_share' => '撤單／未成交比例', 'buy_share' => '買進比例', 'short_share' => '放空相關比例', 'symbols' => '交易檔數'];
        $rows = array_map(fn($r) => array_map(fn($v) => round((float)$v, 3), array_intersect_key($r, $features)) + $r, $this->db->rows($sql));
        $result = ['rows' => $rows, 'features' => $features, 'k' => 0, 'minimum' => 6, 'centroids' => [], 'sql' => $sql];
        if (count($rows) < 6) return $result;

        // 每個特徵換成標準分數，單位不同才能比較；次數與股數先取對數
        $average = fn(array $v) => array_sum($v) / count($v);
        $points = array_fill(0, count($rows), []);
        foreach (array_keys($features) as $f) {
            $column = array_map(fn($v) => in_array($f, ['orders', 'avg_qty'], true) ? log1p($v) : $v, array_column($rows, $f));
            $mean = $average($column);
            $sd = sqrt($average(array_map(fn($v) => ($v - $mean) ** 2, $column))) ?: 1.0;
            foreach ($column as $i => $v) $points[$i][] = ($v - $mean) / $sd;
        }
        $distance = fn(array $a, array $b) => array_sum(array_map(fn($x, $y) => ($x - $y) ** 2, $a, $b));
        $centres = [$points[0]];
        while (count($centres) < 3) { // 起始中心：每次挑離現有中心最遠的人
            $far = array_map(fn($p) => min(array_map(fn($c) => $distance($p, $c), $centres)), $points);
            $centres[] = $points[array_search(max($far), $far, true)];
        }
        for ($round = 1; $round <= 50; $round++) { // 重複：每人歸到最近的中心 → 中心移到該群平均
            $assign = array_map(function ($p) use ($centres, $distance) { $d = array_map(fn($c) => $distance($p, $c), $centres); return array_search(min($d), $d, true); }, $points);
            $next = $centres;
            foreach ($centres as $c => $_) if ($members = array_intersect_key($points, array_flip(array_keys($assign, $c, true)))) $next[$c] = array_map(fn($f) => $average(array_column($members, $f)), array_keys($points[0]));
            if ($next === $centres) break;
            $centres = $next;
        }
        foreach ($rows as $i => $r) $result['rows'][$i]['cluster'] = $assign[$i];
        foreach (array_keys($centres) as $c) {
            $members = array_filter($result['rows'], fn($r) => $r['cluster'] === $c);
            if ($members) $result['centroids'][] = ['cluster' => $c, 'size' => count($members), 'types' => array_count_values(array_column($members, 'trader_type'))]
                + array_combine(array_keys($features), array_map(fn($f) => round($average(array_column($members, $f)), 3), array_keys($features)));
        }
        return ['k' => 3, 'iterations' => $round] + $result;
    }

    /** 購物籃分析：買 A 的人也買 B 嗎？提升度大於 1 代表比隨機更常一起買。 */
    private function basketRules(): array {
        $sql = "SELECT o.membership_id AS basket, GROUP_CONCAT(DISTINCT o.symbol ORDER BY o.symbol) AS items
FROM orders o JOIN memberships m ON m.id = o.membership_id JOIN users u ON u.id = m.user_id
WHERE m.competition_id = 1 AND u.role <> 'bot' AND o.side = 'buy'
GROUP BY o.membership_id";
        $baskets = array_map(fn($r) => explode(',', $r['items']), $this->db->rows($sql));
        $n = count($baskets);
        if ($n < 5) return ['baskets' => $n, 'minimum' => 5, 'rules' => [], 'items' => [], 'sql' => $sql];
        $single = array_count_values(array_merge(...$baskets));
        $pairs = $rules = [];
        foreach ($baskets as $basket) foreach ($basket as $a) foreach ($basket as $b) if ($a !== $b) $pairs[$a][$b] = ($pairs[$a][$b] ?? 0) + 1;
        $minSupport = max(2, (int)ceil($n * 0.1));
        foreach ($pairs as $a => $others) foreach ($others as $b => $both) {
            $confidence = $both / $single[$a];
            if ($both >= $minSupport) $rules[] = ['if' => $a, 'then' => $b, 'support' => round($both / $n, 3), 'confidence' => round($confidence, 3), 'lift' => round($confidence * $n / $single[$b], 2), 'count' => $both];
        }
        usort($rules, fn($x, $y) => [$y['lift'], $y['confidence']] <=> [$x['lift'], $x['confidence']]);
        arsort($single);
        return ['baskets' => $n, 'minimum' => 5, 'min_support' => $minSupport, 'items' => $single, 'rules' => array_slice($rules, 0, 15), 'sql' => $sql];
    }
}

/** 玩家的總資產走勢：在線時每 15 秒記一點，其他人每小時記一點。 */
final class EquityHistory {
    public const STEP = 15;
    public const KEPT_DAYS = 2;
    public const POINTS = 240;
    private ?int $last = null;
    public function __construct(private Db $db) {}

    public function sample(DateTimeImmutable $now, DateTimeImmutable $wall): void {
        $slot = intdiv($now->getTimestamp(), self::STEP) * self::STEP;
        if ($slot === $this->last) return;
        $newHour = $this->last === null ? $slot % 3600 === 0 : intdiv($slot, 3600) !== intdiv($this->last, 3600);
        $this->last = $slot;
        $this->db->run('INSERT IGNORE INTO equity_points(membership_id,at,equity_cents) SELECT e.membership_id,?,e.equity_cents FROM v_account_equity e JOIN users u ON u.id=e.user_id WHERE e.bot_kind IS NULL AND e.is_demo=0 AND (?=1 OR u.last_seen_at>=?)',
            [gmdate('Y-m-d H:i:s', $slot), (int)$newHour, stamp($wall->modify('-' . LoginLog::ONLINE_SECONDS . ' seconds'))]);
        if ($newHour) $this->db->run('DELETE FROM equity_points WHERE at<? AND MINUTE(at)<>0', [gmdate('Y-m-d H:i:s', $slot - self::KEPT_DAYS * 86400)]);
    }

    /** 最多回傳 240 點，太多就平均跳著取。 */
    public function read(int $userId, mixed $range, DateTimeImmutable $now): array {
        if (!in_array($range, ['today', 'all'], true)) throw new GameError('時間範圍不正確。', 'invalid_range');
        $rows = $this->db->rows('SELECT at,equity_cents FROM (SELECT e.at,e.equity_cents,ROW_NUMBER() OVER (ORDER BY e.at DESC) n,COUNT(*) OVER () total FROM equity_points e JOIN memberships m ON m.id=e.membership_id
            WHERE m.user_id=? AND m.competition_id=1 AND e.at>=?) p WHERE MOD(n-1,CEIL(total/' . self::POINTS . '))=0 ORDER BY at', [$userId, $range === 'all' ? '2000-01-01' : stamp(taipeiDay($now))]);
        return ['range' => $range, 'points' => array_map(fn($r) => [utc($r['at'])->getTimestamp(), $r['equity_cents']], $rows)];
    }
}
