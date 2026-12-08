<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';

use MarketSim\{Db, GameService, MarketClock, TemplateEventProvider};

function gameDb(): Db {
    $file = getenv('MARKET_DB_CONFIG') ?: dirname(__DIR__) . '/storage/db.local.php';
    if (!is_file($file)) throw new RuntimeException('Run scripts/setup-local.ps1 to configure MySQL.');
    $c = require $file;
    $db = new Db("mysql:host={$c['host']};port={$c['port']};dbname={$c['database']};charset=utf8mb4", $c['user'], $c['password'], [PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_TIMEOUT => 5]);
    $db->exec("SET time_zone='+00:00'");
    return $db;
}

function gameService(?Db $db = null): GameService {
    $market = require dirname(__DIR__) . '/config/market.php';
    return new GameService($db ?? gameDb(), $market, new TemplateEventProvider($market));
}

/** 市場時間：管理員可以把它調快，所以不一定等於現在時間。 */
function marketNow(Db $db): DateTimeImmutable { return MarketClock::now($db); }
