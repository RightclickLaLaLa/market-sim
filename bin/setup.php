<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/game-bootstrap.php';
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$db=gameDb();$db->exec(file_get_contents(dirname(__DIR__).'/database/schema.sql'));
if(!$db->query("SHOW COLUMNS FROM users LIKE 'username'")->fetch()){$db->exec('ALTER TABLE users ADD COLUMN username VARCHAR(32) NULL UNIQUE AFTER name');}
$db->exec('ALTER TABLE users MODIFY email VARCHAR(190) NULL');
$agentSchema=dirname(__DIR__).'/database/agent-schema.sql';if(is_file($agentSchema))$db->exec(file_get_contents($agentSchema));
require dirname(__DIR__).'/src/migrate.php';migrateFundingSchema($db);
MarketSim\TradingMigration::migrate($db);
MarketSim\MarketInterventionMigration::migrate($db);
// Order book first: it creates trade_fills, which the HistoryBars triggers read (a fresh database failed here).
MarketSim\OrderBookMigration::migrate($db);
MarketSim\HistoryBars::migrate($db);
MarketSim\Warehouse::migrate($db);
MarketSim\CorporateActions::migrate($db);MarketSim\MarketClock::migrate($db);MarketSim\OAuth::migrate($db);MarketSim\LoginLog::migrate($db);MarketSim\CompanyFundamentals::migrate($db);
$db->exec(file_get_contents(dirname(__DIR__).'/database/views.sql'));
// Before seed(), which would list the new symbols as new companies.
if($renamed=MarketSim\SymbolRename::apply($db,(require dirname(__DIR__).'/config/market.php')['renamed_symbols']??[]))echo 'Stock symbols renamed, rows: ',json_encode($renamed),"\n";
gameService($db)->seed(utcNow());
$relationshipSchema=dirname(__DIR__).'/database/relationships.sql';
if(is_file($relationshipSchema)){
    $db->exec(file_get_contents($relationshipSchema));
    MarketSim\MarketCatalog::sync($db,require dirname(__DIR__).'/config/market.php');
}
MarketSim\CompanyFundamentals::sync($db,require dirname(__DIR__).'/config/market.php');
MarketSim\MarketBots::ensure($db);
echo "Schema ready; fictional demo competition initialized.\n";
