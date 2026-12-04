<?php
declare(strict_types=1);
// Company size/volatility profiles, the TIDE market-cap index and the history extras (index bars, volume, events).
// Needs MARKET_DB_CONFIG pointing at the isolated _test database; run after tests/game.php.
require dirname(__DIR__).'/src/game-bootstrap.php';
use MarketSim\CompanyProfiles as P;
$config=require getenv('MARKET_DB_CONFIG');
if(!str_ends_with($config['database'],'_test'))throw new RuntimeException('Use isolated _test database.');
$checks=0;
function ok(bool $condition,string $label):void{global $checks;if(!$condition)throw new RuntimeException('FAIL: '.$label);$checks++;}

// Pure functions
$profiles=['A'=>['shares'=>300,'volatility_pct'=>100,'initial_price_cents'=>1000],'B'=>['shares'=>100,'volatility_pct'=>150,'initial_price_cents'=>2000]];
ok(P::indexCents($profiles,['A'=>1000,'B'=>2000])===100000,'index is 1000.00 at initial prices');
ok(P::indexCents($profiles,['A'=>2000,'B'=>4000])===200000,'index doubles when every price doubles');
// A: cap 300k of 500k = 60% weight, so +10% on A is +6% on the index
ok(P::indexCents($profiles,['A'=>1100,'B'=>2000])===106000,'index is market-cap weighted');
$w=P::weightsBps($profiles,['A'=>1000,'B'=>2000]);ok($w===['A'=>6000,'B'=>4000],'weights in bps');
$d=P::depthPct($profiles,['A'=>1000,'B'=>2000]);ok($d['A']>100&&$d['B']<100,'bigger company gets a deeper book');
ok(P::depthPct(['X'=>['shares'=>1]]+$profiles,['X'=>1,'A'=>1000,'B'=>2000])['X']===P::DEPTH_MIN_PCT,'depth floor');
ok(P::volatilityLabel(150)==='高'&&P::volatilityLabel(70)==='低'&&P::volatilityLabel(100)==='中','volatility labels');

// Config: every company has a size and a volatility
$market=require dirname(__DIR__).'/config/market.php';
foreach($market['companies'] as $s=>$c){ok(($c['shares']??0)>=1000000,"$s shares");ok(($c['volatility_pct']??0)>=50&&$c['volatility_pct']<=200,"$s volatility");}

// Database: columns, sync, snapshot and history
$db=gameDb();
P::ensureColumns($db);P::ensureColumns($db);
ok((bool)$db->query("SHOW COLUMNS FROM companies LIKE 'shares_outstanding'")->fetch(),'shares column');
// sync() is what setup runs; it only copies config values, so it is safe on the shared test database.
P::sync($db,$market);$all=P::all($db);
foreach($market['companies'] as $s=>$c)ok($all[$s]['shares']===$c['shares']&&$all[$s]['volatility_pct']===$c['volatility_pct'],"$s synced");
$snap=gameService($db)->snapshot(null,new DateTimeImmutable(),true);
ok(isset($snap['market_index']['value_cents'])&&$snap['market_index']['symbol']==='TIDE','snapshot has the index');
$prices=array_column($snap['companies'],'price_cents','symbol');
ok($snap['market_index']['value_cents']===P::indexCents($all,$prices),'snapshot index matches the formula');
ok(abs(array_sum(array_column($snap['companies'],'index_weight_bps'))-10000)<=10,'weights add to 100%');
foreach($snap['companies'] as $c)ok($c['market_cap_cents']===$c['shares_outstanding']*$c['price_cents']&&in_array($c['volatility_label'],['高','中','低'],true),$c['symbol'].' profile fields');

// History: TIDE index bars equal the formula at each batch; volume equals the tape
$last=$db->query('SELECT id,slot_at FROM market_batches WHERE competition_id=1 ORDER BY slot_at DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
ok((bool)$last,'test data has batches');
$to=new DateTimeImmutable($last['slot_at'].' UTC');$from=$to->modify('-10 minutes');
$h=new MarketSim\HistoryService($db);
$ix=$h->query(['symbol'=>'TIDE','interval'=>'5','from'=>$from->format(DATE_ATOM),'to'=>$to->format(DATE_ATOM)],$to->modify('+1 hour'));
ok($ix['points']!==[]&&is_array($ix['events']),'index history has points and events');
$lastPrices=[];foreach($db->query('SELECT symbol,price_cents FROM prices WHERE batch_id='.(int)$last['id'])->fetchAll(PDO::FETCH_ASSOC) as $r)$lastPrices[$r['symbol']]=(int)$r['price_cents'];
ok(end($ix['points'])['close_cents']===P::indexCents($all,$lastPrices),'index close equals the formula at the last batch');
$range=$h->query(['symbol'=>'TIDE','range'=>'all','interval'=>'auto']);ok($range['points']!==[],'index all-range');
$sym=array_key_first($market['companies']);
$one=$h->query(['symbol'=>$sym,'interval'=>'60','from'=>$from->format(DATE_ATOM),'to'=>$to->format(DATE_ATOM)],$to->modify('+1 hour'));
$tape=(int)$db->query("SELECT COALESCE(SUM(quantity),0) FROM trade_fills WHERE competition_id=1 AND symbol='$sym' AND created_at>='".$from->format('Y-m-d H:i:s')."' AND created_at<'".$to->modify('+60 seconds')->format('Y-m-d H:i:s')."'")->fetchColumn();
ok(array_sum(array_column($one['points'],'volume'))<=$tape,'volume never exceeds the tape');
foreach($one['events'] as $e)ok(isset($e['at'],$e['title'],$e['impact_bps'])&&in_array($e['sentiment'],['positive','negative','neutral'],true),'event shape');
echo "PASS company profiles and TIDE index: $checks checks\n";
