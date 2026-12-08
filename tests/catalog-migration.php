<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/game-bootstrap.php';
if(!class_exists('MarketSim\\MarketCatalog'))throw new RuntimeException('FAIL: non-destructive catalog migration is missing');
$config=require getenv('MARKET_DB_CONFIG');
if(!str_ends_with($config['database'],'_test'))throw new RuntimeException('Use isolated test database.');
$db=gameDb();
$market=require dirname(__DIR__).'/config/market.php';
$db->exec(file_get_contents(dirname(__DIR__).'/database/relationships.sql'));MarketSim\CompanyFundamentals::migrate($db);
$db->beginTransaction();
try {
    // This rollback-only fixture removes only new stocks, and refuses to remove holdings/orders.
    $new="'APEX','VOLT','BANK','NEXO'";
    $bots="(SELECT m.id FROM memberships m JOIN users u ON u.id=m.user_id WHERE u.role='bot')";
    foreach(['positions','orders','trade_instructions'] as $table)if($db->query("SELECT COUNT(*) FROM $table WHERE symbol IN ($new) AND membership_id NOT IN $bots")->fetchColumn())throw new RuntimeException('Run before players trade the new stocks in isolated test DB.');
    // House bots trade every listed stock; drop their rows for these four along with the stocks (rolled back below).
    foreach(['trade_fills','trade_instructions','bot_state','daily_reference','positions'] as $table)$db->exec("DELETE FROM $table WHERE symbol IN ($new)");
    $db->exec("DELETE FROM event_impacts WHERE symbol IN ($new)");
    $db->exec("DELETE FROM company_relationships WHERE company_symbol IN ($new) OR rival_symbol IN ($new)");
    foreach(['company_details','company_products','company_financials','company_dividends'] as $table)$db->exec("DELETE FROM $table WHERE symbol IN ($new)");
    $db->exec("DELETE FROM prices WHERE symbol IN ($new)");
    $db->exec("DELETE FROM companies WHERE symbol IN ($new)");
    $beforePrices=$db->query('SELECT * FROM prices ORDER BY batch_id,symbol')->fetchAll(PDO::FETCH_ASSOC);
    $beforePositions=$db->query('SELECT * FROM positions ORDER BY membership_id,symbol')->fetchAll(PDO::FETCH_ASSOC);
    $beforeMemberships=$db->query('SELECT * FROM memberships ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $db->exec("UPDATE companies SET name='old name' WHERE symbol='RCAI'");
    MarketSim\MarketCatalog::sync($db,$market);
    if($db->query("SELECT name FROM companies WHERE symbol='RCAI'")->fetchColumn()!==$market['companies']['RCAI']['name'])throw new RuntimeException('FAIL: a rename in config must reach the catalog');
    if((int)$db->query('SELECT COUNT(*) FROM companies')->fetchColumn()!==10)throw new RuntimeException('FAIL: ten catalog rows');
    if((int)$db->query('SELECT COUNT(*) FROM company_relationships')->fetchColumn()!==10)throw new RuntimeException('FAIL: ten directed relationships');
    $batches=(int)$db->query('SELECT COUNT(*) FROM market_batches')->fetchColumn();
    if((int)$db->query("SELECT COUNT(*) FROM prices WHERE symbol IN ($new)")->fetchColumn()!==$batches*4)throw new RuntimeException('FAIL: all historical batches backfilled');
    if((int)$db->query("SELECT COUNT(*) FROM prices p JOIN companies c ON c.symbol=p.symbol WHERE p.symbol IN ($new) AND (p.price_cents<>c.initial_price_cents OR p.change_bps<>0 OR p.noise_bps<>0 OR p.event_bps<>0)")->fetchColumn()!==0)throw new RuntimeException('FAIL: flat baseline history');
    $afterOld=$db->query("SELECT * FROM prices WHERE symbol NOT IN ($new) ORDER BY batch_id,symbol")->fetchAll(PDO::FETCH_ASSOC);
    if($beforePrices!==$afterOld)throw new RuntimeException('FAIL: existing prices changed');
    if($beforePositions!==$db->query('SELECT * FROM positions ORDER BY membership_id,symbol')->fetchAll(PDO::FETCH_ASSOC))throw new RuntimeException('FAIL: positions changed');
    if($beforeMemberships!==$db->query('SELECT * FROM memberships ORDER BY id')->fetchAll(PDO::FETCH_ASSOC))throw new RuntimeException('FAIL: balances changed');
    $all=$db->query('SELECT * FROM prices ORDER BY batch_id,symbol')->fetchAll(PDO::FETCH_ASSOC);
    MarketSim\MarketCatalog::sync($db,$market);
    if($all!==$db->query('SELECT * FROM prices ORDER BY batch_id,symbol')->fetchAll(PDO::FETCH_ASSOC))throw new RuntimeException('FAIL: rerun changed prices');
    echo "PASS catalog migration: ten companies, ten directed pairs, all batches, preserved history/positions/balances, idempotence\n";
} finally {if($db->inTransaction())$db->rollBack();}
