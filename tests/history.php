<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/game-bootstrap.php';
$config=require getenv('MARKET_DB_CONFIG');
if(!str_ends_with($config['database'],'_test'))throw new RuntimeException('Use isolated _test database.');
if(!class_exists(MarketSim\HistoryService::class)){fwrite(STDERR,"FAIL: bounded history service is not implemented\n");exit(1);}
$db=gameDb();$checks=0;
function ok(bool $condition,string $label):void{global $checks;if(!$condition)throw new RuntimeException('FAIL: '.$label);$checks++;}
function denied(callable $call,string $tag):void{try{$call();}catch(MarketSim\GameError|MarketSim\HistoryIntervalError $e){ok($e->tag===$tag,'reject '.$tag);return;}throw new RuntimeException('Expected '.$tag);}
$now=new DateTimeImmutable('2000-01-01T00:01:02+08:00');
$full=gameService($db)->snapshot(null,$now);$lite=gameService($db)->snapshot(null,$now,true);
ok(isset($full['companies'][0]['history'])&&!isset($lite['companies'][0]['history']),'lite omits histories, legacy preserved');
ok(count($lite['events'])<=20,'lite events bounded');
// All fixtures roll back, leaving the shared isolated database intact.
$db->beginTransaction();
try{
 $db->exec("INSERT INTO competitions(id,name,starts_at,status,initial_cash_cents,last_tick_at,next_tick_at,next_event_at) VALUES(987,'history fixture','1999-01-01','active',10000000,'1999-01-01','1999-01-01','1999-01-01')");
 $db->exec("INSERT INTO companies(symbol,name,sector_code,sector,initial_price_cents) VALUES('HISTEST','history','test','test',100)");
 // Deliberately use market1: the service must not mix the other competition.
 $rows=[['1999-12-31 15:59:55',200],['1999-12-31 16:00:00',220],['1999-12-31 16:00:05',190],['1999-12-31 16:00:20',210],['1999-12-31 16:01:00',230]];
 foreach($rows as [$at,$price]){$q=$db->prepare('INSERT INTO market_batches(competition_id,slot_at) VALUES(1,?)');$q->execute([$at]);$id=$db->lastInsertId();$q=$db->prepare("INSERT INTO prices(batch_id,symbol,price_cents,change_bps) VALUES(?,'HISTEST',?,0)");$q->execute([$id,$price]);}
 $h=new MarketSim\HistoryService($db);$now=new DateTimeImmutable('2000-01-01T00:01:02+08:00');
 $input=['symbol'=>'HISTEST','from'=>'2000-01-01T00:00:00+08:00','to'=>'2000-01-01T00:01:02+08:00','interval'=>'60'];
 $r=$h->query($input,$now);$p=$r['points'][0];
 ok($r['interval_seconds']===60&&count($r['points'])===2,'Taipei aligned minute buckets');
 ok($p['at']==='1999-12-31T16:00:00+00:00'&&$p['open_cents']===220&&$p['high_cents']===220&&$p['low_cents']===190&&$p['close_cents']===210&&$p['count']===3,'real integer OHLC');
 ok(count($r['gaps'])===2&&$p['gap_before']&&$p['incomplete'],'raw gaps inside bucket remain visible');
 ok($r['has_partial_bar']&&$r['points'][1]['incomplete'],'unfinished live candle');
 $all=$h->query(['symbol'=>'HISTEST','range'=>'all','interval'=>'86400'],$now);
 ok(count($all['points'])===2&&$all['points'][0]['at']==='1999-12-30T16:00:00+00:00','daily bucket Taipei midnight');
 ok($all['available']['from']==='1999-12-31T15:59:55+00:00','available bounds');
 $empty=$h->query(array_replace($input,['from'=>'1999-01-01T00:00:00Z','to'=>'1999-01-02T00:00:00Z','interval'=>'auto']),$now);
 ok($empty['points']===[]&&$empty['gaps']===[]&&!$empty['has_partial_bar'],'outside history empty');
 foreach([['symbol'=>['HISTEST']],['from'=>['bad']],['interval'=>['5']],['range'=>['all']],['from'=>'2000-02-30T00:00:00Z'],['from'=>'2000-01-02T00:00:00Z'],['interval'=>'7']] as $bad)denied(fn()=>$h->query(array_replace($input,$bad),$now),'invalid_history');
 denied(fn()=>$h->query(array_replace($input,['symbol'=>'ABSENT']),$now),'unknown_symbol');
 denied(fn()=>$h->query(array_replace($input,['from'=>'1900-01-01T00:00:00Z','interval'=>'5']),$now),'interval_too_fine');
 $long=$h->query(array_replace($input,['from'=>'1900-01-01T00:00:00Z','interval'=>'auto']),$now);
 ok($long['interval_seconds']>86400&&count($long['points'])<=1200,'auto interval grows beyond a day');
 foreach([5,30,60,300,900,3600,86400] as $seconds){$r=$h->query(array_replace($input,['interval'=>(string)$seconds]),$now);ok($r['interval_seconds']===$seconds&&count($r['points'])<=1200,'supported interval '.$seconds);}
 $db->exec("INSERT INTO companies(symbol,name,sector_code,sector,initial_price_cents) VALUES('EMPTYH','empty','test','test',100)");
 $empty=$h->query(['symbol'=>'EMPTYH','range'=>'all'],$now);
 ok($empty['available']===['from'=>null,'to'=>null]&&$empty['requested']===['from'=>null,'to'=>null]&&$empty['points']===[],'no quote bounds null');
 $db->exec("INSERT INTO companies(symbol,name,sector_code,sector,initial_price_cents) VALUES('GAPTEST','gap','test','test',100)");
 $batchInsert=$db->prepare('INSERT INTO market_batches(competition_id,slot_at) VALUES(1,?)');$priceInsert=$db->prepare("INSERT INTO prices(batch_id,symbol,price_cents,change_bps) VALUES(?,'GAPTEST',200,0)");
 $base=new DateTimeImmutable('1998-01-01T00:00:00Z');
 for($i=0;$i<1203;$i++){$batchInsert->execute([$base->modify('+'.($i*10).' seconds')->format('Y-m-d H:i:s')]);$priceInsert->execute([$db->lastInsertId()]);}
 $many=$h->query(['symbol'=>'GAPTEST','range'=>'all'],$now);
 ok(count($many['gaps'])===1200&&$many['gap_count']===1202&&$many['gaps_truncated'],'gap details bounded with explicit truncation metadata');
 echo "PASS: $checks history assertions\n";
}finally{if($db->inTransaction())$db->rollBack();}
