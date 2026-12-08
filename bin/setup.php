<?php
declare(strict_types=1);
// 安裝或更新：建立資料表、公司、機器人，並產生 API 文件。可以重複執行。
require dirname(__DIR__) . '/src/game-bootstrap.php';
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$db = gameDb();
$market = require dirname(__DIR__) . '/config/market.php';
if ($db->row("SHOW TABLES LIKE 'price_bars_1m'")) { require __DIR__ . '/upgrade.php'; upgradeOldDatabase($db); } // 舊版資料庫只會執行一次
// 2026-12-08：分 K 加上 gap_inside、新增時 K（price_bars_1h）。舊資料庫第一次跑時先加欄位，建好觸發器後整批重建 K 線。
$rebuildBars = $db->row("SHOW TABLES LIKE 'price_bars'") && !$db->row("SHOW COLUMNS FROM price_bars LIKE 'gap_inside'");
if ($rebuildBars) $db->exec('ALTER TABLE price_bars ADD COLUMN gap_inside BOOLEAN NOT NULL DEFAULT 0 AFTER last_at, ALGORITHM=INSTANT');
MarketSim\Schema::migrate($db);
if ($rebuildBars || (!$db->row('SELECT 1 FROM price_bars_1h LIMIT 1') && $db->row('SELECT 1 FROM prices LIMIT 1'))) {
    MarketSim\Derived::rebuild($db);
    echo "Rebuilt minute and hour bars.\n";
}
gameService($db)->seed(utcNow());
MarketSim\MarketCatalog::sync($db, $market);
MarketSim\CompanyFundamentals::sync($db, $market);
MarketSim\MarketBots::ensure($db);
$api = require dirname(__DIR__) . '/config/api-schema.php';
file_put_contents(dirname(__DIR__) . '/public/agent-openapi.json', json_encode($api, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
echo "Schema ready (27 tables); demo competition initialized.\n";
