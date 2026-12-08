<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
function gameDb(): PDO {
    $file = getenv('MARKET_DB_CONFIG') ?: dirname(__DIR__) . '/storage/db.local.php';
    if (!is_file($file)) { throw new RuntimeException('Run scripts/setup-local.ps1 to configure MySQL.'); }
    $config = require $file;
    $db = new PDO('mysql:host='.$config['host'].';port='.$config['port'].';dbname='.$config['database'].';charset=utf8mb4', $config['user'], $config['password'], [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES=>false, PDO::ATTR_STRINGIFY_FETCHES=>false, PDO::ATTR_TIMEOUT=>5]);
    $db->exec("SET time_zone='+00:00'");
    return $db;
}
function gameService(?PDO $db = null): MarketSim\GameService {
    $market = require dirname(__DIR__) . '/config/market.php';
    return new MarketSim\GameService($db ?? gameDb(), $market, new MarketSim\TemplateEventProvider($market));
}
/** Market time (MarketClock): the wall clock times the admin-set rate, continuous across rate changes. */
function marketNow(PDO $db): DateTimeImmutable { return MarketSim\MarketClock::now($db); }
