<?php
declare(strict_types=1);
// 重開整個市場：清空設定的資料庫、用 bin/setup.php 重建（公司、競賽、機器人），並在起點前畫出 --history-days 天的模擬報價，讓走勢圖不會空白。
// 新帳號的 id 會接在舊的最大值後面，舊的瀏覽器登入 cookie 絕不會指到別人（scripts/reset-market.ps1 也會清掉 session 檔）。
// 執行前請先停止報價程式。用法：
//   php bin/reset-market.php --confirm=<資料庫名稱> [--history-days=30] [--seed=20261208]
require dirname(__DIR__) . '/src/game-bootstrap.php';

use MarketSim\Derived;
use MarketSim\MarketRules;
use MarketSim\PriceModel;
use MarketSim\Schema;
use Random\Engine\Mt19937;
use Random\Randomizer;

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$opt = getopt('', ['confirm:', 'history-days:', 'seed:']);
$db = gameDb();
$schema = (string)$db->value('SELECT DATABASE()');
if (($opt['confirm'] ?? '') !== $schema) {
    fwrite(STDERR, "這會刪掉資料庫 '$schema' 的全部資料。確定要執行請加上 --confirm=$schema。\n");
    exit(2);
}
$days = max(0, min(60, (int)($opt['history-days'] ?? 30)));
$seed = (int)($opt['seed'] ?? 20261208);
$started = microtime(true);
ini_set('memory_limit', '2G');

$q = fn(string $sql): array => $db->query($sql)->fetchAll(PDO::FETCH_COLUMN);
$hasUsers = (bool)$db->value("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='users'");
$nextUser = $hasUsers ? (int)$db->value('SELECT COALESCE(MAX(id),0)+1 FROM users') : 1;

echo "1/4 清空資料庫 $schema\n";
$db->exec('SET FOREIGN_KEY_CHECKS=0');
foreach ($q('SELECT table_name FROM information_schema.views WHERE table_schema=DATABASE()') as $v) $db->exec("DROP VIEW IF EXISTS `$v`");
foreach ($q("SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_type='BASE TABLE'") as $t) $db->exec("DROP TABLE IF EXISTS `$t`");
foreach ($db->query('SELECT routine_type,routine_name FROM information_schema.routines WHERE routine_schema=DATABASE()')->fetchAll(PDO::FETCH_NUM) as [$type, $name]) $db->exec("DROP $type IF EXISTS `$name`");
foreach ($q('SELECT event_name FROM information_schema.events WHERE event_schema=DATABASE()') as $e) $db->exec("DROP EVENT IF EXISTS `$e`");
$db->exec('SET FOREIGN_KEY_CHECKS=1');
if ((int)$db->value('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()')) throw new RuntimeException('資料庫未清空');

echo "2/4 用 bin/setup.php 重建\n";
$cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/setup.php');
passthru($cmd, $code);
if ($code !== 0) throw new RuntimeException("setup.php 失敗 ($code)");
// 剛建好機器人；之後註冊的玩家 id 接在舊資料庫最大值後面。
$db->exec('ALTER TABLE users AUTO_INCREMENT=' . max($nextUser, (int)$db->value('SELECT COALESCE(MAX(id),0)+1 FROM users')));

if ($days > 0) {
    echo "3/4 建立 $days 天前的起始報價並模擬歷史走勢\n";
    $first = $db->row('SELECT id,slot_at FROM market_batches WHERE competition_id=1 ORDER BY slot_at LIMIT 1');
    $to = new DateTimeImmutable($first['slot_at'], new DateTimeZone('UTC'));
    $from = $to->modify("-$days days");
    $p1 = $db->query('SELECT symbol,price_cents FROM prices WHERE batch_id=' . (int)$first['id'])->fetchAll(PDO::FETCH_KEY_PAIR);
    $p1 = array_map('intval', $p1);
    $sectors = [];
    foreach ($db->rows('SELECT symbol,sector FROM companies ORDER BY symbol') as $c) $sectors[$c['sector']][] = $c['symbol'];
    $symbols = array_merge(...array_values($sectors));
    sort($symbols);

    $r = new Randomizer(new Mt19937($seed));
    // 起始價在開盤價的 80%–125% 之間，模擬走勢會一路走到開盤價。
    $p0 = [];
    foreach ($symbols as $s) $p0[$s] = MarketRules::roundTick(max(100, (int)round($p1[$s] * $r->getInt(80, 125) / 100)));
    $step = MarketRules::TICK_SECONDS;
    $n = intdiv($to->getTimestamp() - $from->getTimestamp(), $step);
    $path = simulateHistory($r, $symbols, $sectors, $p0, $p1, $n, $from, $step);

    echo "4/4 寫入歷史報價並重建 K 線\n";
    // 大量寫入時跳過逐筆重算 K 線的觸發器（@market_bulk），寫完再整批重建，速度快很多。
    $db->exec('SET @market_bulk=1');
    try {
        $db->tx(function () use ($db, $from, $symbols, $p0): void {
            $bid = $db->insert('market_batches', ['competition_id' => 1, 'slot_at' => $from->format('Y-m-d H:i:s')]);
            foreach ($symbols as $s) $db->run('INSERT INTO prices(batch_id,symbol,price_cents,change_bps,noise_bps,event_bps,fair_cents) VALUES(?,?,?,0,0,0,?)', [$bid, $s, $p0[$s], $p0[$s]]);
        });
        $prev = $p0;
        for ($k0 = 1; $k0 < $n; $k0 += 120) {
            $k1 = min($n - 1, $k0 + 119);
            $slots = [];
            for ($k = $k0; $k <= $k1; $k++) $slots[$k] = $from->modify('+' . ($k * $step) . ' seconds')->format('Y-m-d H:i:s');
            $db->tx(function () use ($db, $slots, $k0, $k1, $symbols, $path, &$prev): void {
                $db->exec('INSERT INTO market_batches(competition_id,slot_at) VALUES' . implode(',', array_map(fn($s) => "(1,'$s')", $slots)));
                $ids = $db->query("SELECT slot_at,id FROM market_batches WHERE competition_id=1 AND slot_at BETWEEN '{$slots[$k0]}' AND '{$slots[$k1]}'")->fetchAll(PDO::FETCH_KEY_PAIR);
                $rows = [];
                for ($k = $k0; $k <= $k1; $k++) foreach ($symbols as $s) {
                    $p = $path[$s][$k];
                    $rows[] = sprintf("(%d,'%s',%d,%d,0,0,%d)", $ids[$slots[$k]], $s, $p, (int)round(($p - $prev[$s]) * 10000 / $prev[$s]), $p);
                    $prev[$s] = $p;
                }
                $db->exec('INSERT INTO prices(batch_id,symbol,price_cents,change_bps,noise_bps,event_bps,fair_cents) VALUES' . implode(',', $rows));
            });
        }
        foreach ($symbols as $s) {
            $db->run('UPDATE prices SET change_bps=? WHERE batch_id=? AND symbol=?', [(int)round(($p1[$s] - $prev[$s]) * 10000 / $prev[$s]), (int)$first['id'], $s]);
        }
    } finally {
        $db->exec('SET @market_bulk=NULL');
        Schema::migrate($db);
        Derived::rebuild($db);
    }
    if (array_sum(Derived::audit($db)) !== 0) throw new RuntimeException('K 線或資料倉儲核對不一致');
}

printf("完成（%.0f 秒）：%d 批報價、%d 筆價格、%d 個帳號（機器人）。\n",
    microtime(true) - $started,
    (int)$db->value('SELECT COUNT(*) FROM market_batches'),
    (int)$db->value('SELECT COUNT(*) FROM prices'),
    (int)$db->value('SELECT COUNT(*) FROM users'));

/**
 * 產生 $from 到終點之間的模擬報價：對數價格走 Brownian bridge（基本面漂移）+ 情緒與新聞衝擊 + 多小時趨勢波段，
 * 並遵守單筆 2.5% 與每日 ±10% 漲跌停限制。回傳索引 1..$n-1 的整數分價格。
 */
function simulateHistory(Randomizer $r, array $symbols, array $sectors, array $p0, array $p1, int $n, DateTimeImmutable $from, int $step): array {
    $phi = 2 ** (-1 / PriceModel::TRANSIENT_HALF_LIFE_TICKS);
    $phiT = 2 ** (-1 / PriceModel::TREND_HALF_LIFE_TICKS);
    $walkSd = 0.03 / sqrt(86400 / $step);
    $normal = fn(): float => sqrt(-2 * log($r->getFloat(PHP_FLOAT_EPSILON, 1.0))) * cos(2 * M_PI * $r->getFloat(0.0, 1.0));
    $pick = function (array $weights) use ($r): string {
        $roll = $r->getInt(1, array_sum($weights));
        foreach ($weights as $k => $v) if (($roll -= $v) <= 0) return $k;
        return array_key_last($weights);
    };

    $x = $y = $w = array_fill_keys($symbols, 0.0);
    $xs = $ws = [];
    $news = [];
    $nextNews = intdiv(MarketRules::nextEventGap($r), $step);
    $sectorKeys = array_keys($sectors);
    for ($k = 1; $k <= $n; $k++) {
        if ($k >= $nextNews) {
            $scope = $pick(['company' => 50, 'sector' => 35, 'market' => 15]);
            $targets = match ($scope) {
                'market' => $symbols,
                'sector' => $sectors[$sectorKeys[$r->getInt(0, count($sectorKeys) - 1)]],
                default => [$symbols[$r->getInt(0, count($symbols) - 1)]],
            };
            [$lo, $hi] = match ($pick(['low' => 55, 'medium' => 35, 'high' => 10])) { 'low' => [10, 25], 'medium' => [26, 60], 'high' => [61, 100] };
            $news[] = ['until' => $k + $r->getInt(3, 8), 'targets' => $targets, 'bps' => $r->getInt($lo, $hi) * ($r->getInt(0, 1) ? 1 : -1)];
            $nextNews = $k + intdiv(MarketRules::nextEventGap($r), $step);
        }
        $news = array_values(array_filter($news, fn($e) => $e['until'] >= $k));
        $shock = PriceModel::shocks($r, $symbols);
        $trendShock = PriceModel::trendShocks($r, $symbols);
        foreach ($symbols as $s) {
            $impulse = 0;
            foreach ($news as $e) if (in_array($s, $e['targets'], true)) $impulse += $e['bps'];
            $x[$s] = $phi * $x[$s] + $impulse * PriceModel::NEWS_SCALE_PCT / 100 + $shock[$s];
            $w[$s] += $normal() * $walkSd;
            $y[$s] = $phiT * $y[$s] + $trendShock[$s];
            $xs[$s][$k] = $x[$s] + $y[$s];
            $ws[$s][$k] = $w[$s];
        }
    }

    $out = [];
    foreach ($symbols as $s) {
        $lp0 = log($p0[$s]);
        $lp1 = log($p1[$s]);
        $price = $ref = $p0[$s];
        $date = MarketRules::tradeDate($from);
        for ($k = 1; $k < $n; $k++) {
            $t = $k / $n;
            $d = MarketRules::tradeDate($from->modify('+' . ($k * $step) . ' seconds'));
            if ($d !== $date) { $date = $d; $ref = $price; }
            [$low, $high] = MarketRules::band($ref);
            $target = (int)round(exp($lp0 + ($lp1 - $lp0) * $t + ($ws[$s][$k] - $t * $ws[$s][$n]) + ($xs[$s][$k] - $t * $xs[$s][$n]) / 10000));
            $target = max(MarketRules::priceAfter($price, -MarketRules::RETURN_LIMIT_BPS), min(MarketRules::priceAfter($price, MarketRules::RETURN_LIMIT_BPS), $target));
            $target = max($low, min($high, MarketRules::roundTick(max(100, $target))));
            if ($k === 1 || $r->getInt(1, 100) > 40) $price = $target;
            $out[$s][$k] = $price;
        }
    }
    return $out;
}
