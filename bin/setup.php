<?php
declare(strict_types=1);
// 安裝或更新：建立資料表、公司、機器人，並產生 API 文件。可以重複執行。
require dirname(__DIR__) . '/src/game-bootstrap.php';
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$db = gameDb();
$market = require dirname(__DIR__) . '/config/market.php';
if ($db->row("SHOW TABLES LIKE 'price_bars_1m'")) { require __DIR__ . '/upgrade.php'; upgradeOldDatabase($db); } // 舊版資料庫只會執行一次
MarketSim\Schema::migrate($db);
gameService($db)->seed(utcNow());
MarketSim\MarketCatalog::sync($db, $market);
MarketSim\CompanyFundamentals::sync($db, $market);
MarketSim\MarketBots::ensure($db);
$api = require dirname(__DIR__) . '/config/api-schema.php';
file_put_contents(dirname(__DIR__) . '/public/agent-openapi.json', json_encode($api, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
echo "Schema ready (26 tables); demo competition initialized.\n";
