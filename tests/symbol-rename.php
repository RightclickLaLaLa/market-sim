<?php
declare(strict_types=1);
// SymbolRename on the isolated test database: rename one stock there and back. Needs a database the other tests filled.
require dirname(__DIR__).'/src/game-bootstrap.php';
use MarketSim\IntegrityAudit;
use MarketSim\SymbolRename;
$config=require getenv('MARKET_DB_CONFIG');
if(!str_ends_with($config['database'],'_test'))throw new RuntimeException('Use isolated test database.');
$db=gameDb();$n=0;$ok=function(bool $c,string $m) use(&$n): void {if(!$c)throw new RuntimeException('FAIL: '.$m);$n++;};
$count=fn(string $t,string $s)=>(int)$db->query("SELECT COUNT(*) FROM $t WHERE symbol=".$db->quote($s))->fetchColumn();
$tables=['companies','prices','price_bars','daily_reference','trade_fills','trade_instructions','positions','orders','event_impacts'];
$was=[];foreach($tables as $t)$was[$t]=$count($t,'RCAI');
$payloads=fn(string $s)=>(int)$db->query("SELECT COUNT(*) FROM game_events WHERE CAST(payload AS CHAR) LIKE '%\"$s\"%'")->fetchColumn();$news=$payloads('RCAI');
$bars=$db->query("SELECT bucket_at,open_cents,high_cents,low_cents,close_cents,n FROM price_bars WHERE timeframe='1m' AND n>0 AND symbol='RCAI' ORDER BY bucket_at")->fetchAll(PDO::FETCH_ASSOC);
$audit=array_filter(IntegrityAudit::run($db));
$ok($was['prices']>0&&$was['companies']===1,'fixture has the stock');
$ok(SymbolRename::apply($db,['NOPE'=>'ZZTOP'])===[],'unknown symbol: nothing to do');
try{SymbolRename::apply($db,['RCAI'=>'YZAI']);$ok(false,'taken symbol refused');}catch(RuntimeException $e){$ok(str_contains($e->getMessage(),'Cannot rename'),'taken symbol refused');}
SymbolRename::apply($db,['RCAI'=>'ZZTOP']);
try{
    foreach($tables as $t)$ok($count($t,'ZZTOP')===$was[$t]&&$count($t,'RCAI')===0,"$t moved completely");
    $ok($payloads('ZZTOP')===$news&&$payloads('RCAI')===0,'news payloads moved');
    $ok($db->query("SELECT COUNT(*) FROM companies WHERE symbol='ZZTOP' OR rival_symbol='ZZTOP'")->fetchColumn()==2,'rival pair moved in both directions');
    $ok($bars===$db->query("SELECT bucket_at,open_cents,high_cents,low_cents,close_cents,n FROM price_bars WHERE timeframe='1m' AND n>0 AND symbol='ZZTOP' ORDER BY bucket_at")->fetchAll(PDO::FETCH_ASSOC),'chart bars unchanged');
    $ok(array_filter(IntegrityAudit::run($db))==$audit,'audit unchanged');
    $ok((int)$db->query('SELECT @@foreign_key_checks')->fetchColumn()===1&&$db->query('SELECT @market_rename')->fetchColumn()===null,'guards are back on');
    try{$db->exec("INSERT INTO positions(membership_id,symbol,quantity,cost_basis_cents) SELECT id,'RCAI',0,0 FROM memberships LIMIT 1");$ok(false,'old symbol no longer accepted');}catch(PDOException){$ok(true,'old symbol no longer accepted');}
}finally{SymbolRename::apply($db,['ZZTOP'=>'RCAI']);}
foreach($tables as $t)$ok($count($t,'RCAI')===$was[$t],"$t back");
echo "PASS: $n symbol rename assertions\n";
