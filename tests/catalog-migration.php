<?php
declare(strict_types=1);
require_once __DIR__.'/common.php';
$db=testDb();
$market=marketConfig();
MarketSim\Schema::migrate($db);
$db->beginTransaction();
try {
    // This rollback-only fixture removes only new stocks, and refuses to remove holdings/orders.
    $new="'APEX','VOLT','BANK','NEXO'";
    $bots="(SELECT m.id FROM memberships m JOIN users u ON u.id=m.user_id WHERE u.role='bot')";
    foreach(['positions','orders','trade_instructions'] as $table)if($db->value("SELECT COUNT(*) FROM $table WHERE symbol IN ($new) AND membership_id NOT IN $bots"))throw new RuntimeException('Run before players trade the new stocks in isolated test DB.');
    // House bots trade every listed stock; drop their rows for these four along with the stocks (rolled back below).
    foreach(['fact_trading_daily','price_bars','trade_fills','trade_instructions','daily_reference','positions'] as $table)$db->exec("DELETE FROM $table WHERE symbol IN ($new)");
    $db->exec("DELETE FROM event_impacts WHERE symbol IN ($new)");
    $db->exec("UPDATE companies SET rival_symbol=NULL, rival_ratio_bps=NULL WHERE symbol IN ($new) OR rival_symbol IN ($new)");

    $db->exec("DELETE FROM prices WHERE symbol IN ($new)");
    $db->exec("DELETE FROM companies WHERE symbol IN ($new)");
    $beforePrices=$db->rows('SELECT * FROM prices ORDER BY batch_id,symbol');
    $beforePositions=$db->rows('SELECT * FROM positions ORDER BY membership_id,symbol');
    $beforeMemberships=$db->rows('SELECT * FROM memberships ORDER BY id');
    $db->exec("UPDATE companies SET name='old name' WHERE symbol='RCAI'");
    MarketSim\MarketCatalog::sync($db,$market);
    if($db->value("SELECT name FROM companies WHERE symbol='RCAI'")!==$market['companies']['RCAI']['name'])throw new RuntimeException('FAIL: a rename in config must reach the catalog');
    if((int)$db->value('SELECT COUNT(*) FROM companies')!==10)throw new RuntimeException('FAIL: ten catalog rows');
    if((int)$db->value('SELECT COUNT(*) FROM companies WHERE rival_symbol IS NOT NULL')!==10)throw new RuntimeException('FAIL: ten directed relationships');
    $batches=(int)$db->value('SELECT COUNT(*) FROM market_batches');
    if((int)$db->value("SELECT COUNT(*) FROM prices WHERE symbol IN ($new)")!==$batches*4)throw new RuntimeException('FAIL: all historical batches backfilled');
    if((int)$db->value("SELECT COUNT(*) FROM prices p JOIN companies c ON c.symbol=p.symbol WHERE p.symbol IN ($new) AND (p.price_cents<>c.initial_price_cents OR p.change_bps<>0 OR p.noise_bps<>0 OR p.event_bps<>0)")!==0)throw new RuntimeException('FAIL: flat baseline history');
    $afterOld=$db->rows("SELECT * FROM prices WHERE symbol NOT IN ($new) ORDER BY batch_id,symbol");
    if($beforePrices!==$afterOld)throw new RuntimeException('FAIL: existing prices changed');
    if($beforePositions!==$db->rows('SELECT * FROM positions ORDER BY membership_id,symbol'))throw new RuntimeException('FAIL: positions changed');
    if($beforeMemberships!==$db->rows('SELECT * FROM memberships ORDER BY id'))throw new RuntimeException('FAIL: balances changed');
    $all=$db->rows('SELECT * FROM prices ORDER BY batch_id,symbol');
    MarketSim\MarketCatalog::sync($db,$market);
    if($all!==$db->rows('SELECT * FROM prices ORDER BY batch_id,symbol'))throw new RuntimeException('FAIL: rerun changed prices');
    echo "PASS catalog migration: ten companies, ten directed pairs, all batches, preserved history/positions/balances, idempotence\n";
} finally {if($db->inTransaction())$db->rollBack();}
