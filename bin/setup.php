<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/game-bootstrap.php';
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$db = gameDb();
$market = require dirname(__DIR__) . '/config/market.php';
MarketSim\Schema::migrate($db);
if ($renamed = MarketSim\SymbolRename::apply($db, $market['renamed_symbols'] ?? [])) {
    echo 'Stock symbols renamed, rows: ', json_encode($renamed), "\n";
}
gameService($db)->seed(utcNow());
MarketSim\MarketCatalog::sync($db, $market);
MarketSim\CompanyFundamentals::sync($db, $market);
MarketSim\MarketBots::ensure($db);
echo "Schema ready (26 unified tables); fictional demo competition initialized.\n";
