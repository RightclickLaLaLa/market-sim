<?php
declare(strict_types=1);
// Reverse split (CorporateActions) and the directional bots' cash floor (MarketBots::BUY_CASH_FLOOR_PCT).
$config=require getenv('MARKET_DB_CONFIG');
if($config['database']!=='market_sim_test')throw new RuntimeException('Only market_sim_test is permitted.');
require __DIR__.'/game.php';
require_once __DIR__.'/book-fixture.php';
use MarketSim\{CorporateActions,HistoryBars,HistoryService,IntegrityAudit,MarketBots,MarketCatalog,MarketRules,TradingEngine};
$db->exec("UPDATE competitions SET status='active',ends_at=NULL,last_tick_at='2026-11-17 00:00:00',next_tick_at='2026-11-18 00:00:00',next_event_at='2026-11-18 00:00:00' WHERE id=1");
CorporateActions::migrate($db);CorporateActions::migrate($db);
$now=new DateTimeImmutable('2026-11-17T00:00:00Z');$market=require dirname(__DIR__).'/config/market.php';
$c=$game->snapshot(null,$now)['companies'][2];$symbol=$c['symbol'];$P=$c['reference_cents'];$T=MarketRules::tick($P);
$val=fn(string $sql)=>$db->query($sql)->fetchColumn();
$player=fn(string $name)=>$game->register($name,$name,'test-password',$now)['id'];
$mid=fn(int $uid)=>(int)$val('SELECT id FROM memberships WHERE user_id='.$uid);
$n=0;$order=function(int $uid,array $o)use($game,$symbol,$now,&$n){return $game->order($uid,$o+['symbol'=>$symbol,'idempotency_key'=>'ca-order-'.++$n],$now);};
$equity=fn()=>$db->query("SELECT m.id,m.cash_cents+COALESCE((SELECT SUM(p.quantity*q.price_cents) FROM positions p JOIN prices q ON q.symbol=p.symbol AND q.batch_id=(SELECT MAX(id) FROM market_batches) WHERE p.membership_id=m.id),0)
    +COALESCE((SELECT SUM(s.proceeds_cents+s.collateral_cents-s.quantity*q.price_cents) FROM short_positions s JOIN prices q ON q.symbol=s.symbol AND q.batch_id=(SELECT MAX(id) FROM market_batches) WHERE s.membership_id=m.id),0) FROM memberships m")->fetchAll(PDO::FETCH_KEY_PAIR);

// 1. Holdings that do not divide evenly, a short, and a resting order, all traded at a known price P.
bookAt($db,$symbol,$P-$T,$P,$now);
$alice=$player('ca_alice');$bob=$player('ca_bob');$carol=$player('ca_carol');
$order($alice,['side'=>'buy','quantity'=>7]);$order($carol,['side'=>'buy','quantity'=>10]);
bookAt($db,$symbol,$P,$P+$T,$now);$order($bob,['side'=>'short','quantity'=>3]);
bookAt($db,$symbol,$P-$T,$P+$T,$now);
$resting=$order($carol,['side'=>'buy','quantity'=>2,'order_type'=>'limit','limit_price_cents'=>$P-5*$T]);
ok($resting['status']==='pending','fixture: a resting buy before the split');
$last=(int)$val("SELECT price_cents FROM prices WHERE symbol='$symbol' AND batch_id=(SELECT MAX(id) FROM market_batches)");
$cashA=(int)$val('SELECT cash_cents FROM memberships WHERE id='.$mid($alice));$short=$db->query('SELECT * FROM short_positions WHERE membership_id='.$mid($bob))->fetch(PDO::FETCH_ASSOC);
$before=$equity();$fillsBefore=(int)$val('SELECT COALESCE(MAX(id),0) FROM trade_fills');
$ref=(int)$val("SELECT ref_cents FROM daily_reference WHERE symbol='$symbol' ORDER BY trade_date DESC LIMIT 1");
$company=$db->query("SELECT * FROM companies WHERE symbol='$symbol'")->fetch(PDO::FETCH_ASSOC);

// 2. A rehearsal changes nothing but reports exactly what would happen.
$r=CorporateActions::reverseSplit($db,$symbol,2,$now,false);
ok(!$r['applied']&&$r['value_check']===[]&&$r['audit']===[],'rehearsal: equity unchanged and audit clean inside the transaction');
ok($r['entries'][$mid($alice)]===[7,3,0,0,$last],'rehearsal: 7 shares become 3, one old share paid in cash');
ok((int)$val('SELECT COUNT(*) FROM corporate_actions')===0&&(int)$val('SELECT quantity FROM positions WHERE membership_id='.$mid($alice)." AND symbol='$symbol'")===7,'rehearsal rolled back');

// 3. The split itself.
$r=CorporateActions::reverseSplit($db,$symbol,2,$now,true);
ok($r['applied']&&$r['value_check']===[]&&$r['price_after_cents']===$last*2,'applied at twice the price');
ok((new TradingEngine($db,$market))->lastPrice($symbol)===$last*2,'last price ignores fills from before the split (they are in the old unit)');
$after=$equity();$changed=array_keys(array_filter($after,fn($v,$k)=>(int)$v!==(int)$before[$k],ARRAY_FILTER_USE_BOTH));
$mm=(int)$val("SELECT m.id FROM market_bots b JOIN memberships m ON m.user_id=b.user_id WHERE b.kind='market_maker'");
ok($changed===[]||$changed===[$mm],'no account but the market maker (its retired fraction) changes value');
ok((int)$before[$mm]-(int)$after[$mm]===$r['retired_shares']*$last,'the maker loses exactly its retired fraction');
$pos=fn(int $uid)=>(int)$val('SELECT quantity FROM positions WHERE membership_id='.$mid($uid)." AND symbol='$symbol'");
ok($pos($alice)===3&&$pos($carol)===5,'holdings divided: 7 -> 3, 10 -> 5');
ok((int)$val('SELECT cash_cents FROM memberships WHERE id='.$mid($alice))===$cashA+$last,'fraction paid in cash at the last price');
ok((int)$val("SELECT COUNT(*) FROM cash_ledger WHERE entry_type='corporate_action' AND corporate_action_id=".$r['action_id'])===2,'ledger rows for the two players with a fraction (alice long, bob short), none for carol');
$s=$db->query('SELECT * FROM short_positions WHERE membership_id='.$mid($bob))->fetch(PDO::FETCH_ASSOC);
ok((int)$s['quantity']===1&&(int)$s['proceeds_cents']===(int)$short['proceeds_cents']-intdiv((int)$short['proceeds_cents'],3),'short 3 -> 1, a third of its locked proceeds released');
ok($val('SELECT status FROM trade_instructions WHERE id='.$resting['instruction_id'])==='cancelled'&&(int)$val('SELECT reserved_cash_cents FROM trade_instructions WHERE id='.$resting['instruction_id'])===0,'resting order cancelled and released');
ok((int)$val("SELECT ref_cents FROM daily_reference WHERE symbol='$symbol' ORDER BY trade_date DESC LIMIT 1")===$ref*2,'daily reference doubled');
$c2=$db->query("SELECT * FROM companies WHERE symbol='$symbol'")->fetch(PDO::FETCH_ASSOC);
ok((int)$c2['initial_price_cents']===2*(int)$company['initial_price_cents']&&(int)$c2['shares_outstanding']===intdiv((int)$company['shares_outstanding'],2),'initial price doubled, share count halved (market cap kept)');
ok((int)$val("SELECT COUNT(*) FROM prices WHERE symbol='$symbol' AND price_cents%2<>0")===0,'every stored quote rescaled');
ok(HistoryBars::audit($db)===0&&HistoryBars::auditHours($db)===0&&HistoryBars::auditVolume($db)===0,'chart summaries still equal their sources');
ok(array_filter(IntegrityAudit::run($db))===[],'integrity audit clean after the split (tape and statements keep old units)');
ok((int)$val('SELECT COALESCE(SUM(quantity),0) FROM trade_fills WHERE id<='.$fillsBefore." AND symbol='$symbol'")>0,'the tape itself is untouched');
MarketCatalog::sync($db,$market);
ok((int)$val("SELECT shares_outstanding FROM companies WHERE symbol='$symbol'")===intdiv((int)$market['companies'][$symbol]['shares'],2),'catalog sync keeps the split share count');
$h=(new HistoryService($db,false))->query(['symbol'=>$symbol,'range'=>'all','interval'=>'86400'],$now->modify('+1 minute'));
ok($h['points']&&$h['points'][0]['close_cents']%2===0,'history served in the new unit');

$db->beginTransaction();$db->rollBack();
$tickAt=new DateTimeImmutable($val('SELECT MAX(slot_at) FROM market_batches').'Z');$game->tick($tickAt->modify('+5 seconds'));
$published=(int)$val("SELECT price_cents FROM prices WHERE symbol='$symbol' AND batch_id=(SELECT MAX(id) FROM market_batches)");
ok(abs($published-$last*2)*100<=$last*2*3,'the first tick after the split publishes a price in the new unit (within 3%)');
// 4. Trading continues in the new unit; statements after the split reconcile from the recorded quantities.
$P2=MarketRules::floorTick($last*2);bookAt($db,$symbol,$P2,MarketRules::tickUp($P2),$now->modify('+10 seconds'));
$sell=$game->order($alice,['symbol'=>$symbol,'side'=>'sell','quantity'=>3,'idempotency_key'=>'ca-after-1'],$now->modify('+10 seconds'));
ok($sell['status']==='filled'&&$pos($alice)===0,'sell the merged shares at the new price');
$game->order($bob,['symbol'=>$symbol,'side'=>'cover','quantity'=>1,'idempotency_key'=>'ca-after-2'],$now->modify('+10 seconds'));
ok((int)$val('SELECT quantity FROM short_positions WHERE membership_id='.$mid($bob))===0,'cover the merged short');
ok(array_filter(IntegrityAudit::run($db))===[],'integrity audit clean after trading in the new unit');

// 5. Directional bots keep a cash floor: with almost no free cash the value bot does not buy below fair value
//    (fair 3% above the last price: past the value bot's 2% trigger, inside the daily band so the maker still offers).
$valueBot=(int)$val("SELECT m.id FROM market_bots b JOIN memberships m ON m.user_id=b.user_id WHERE b.kind='value'");
$batch=(int)$val('SELECT MAX(id) FROM market_batches');$engine=new TradingEngine($db,$market);
$fair=[];foreach($db->query('SELECT symbol,price_cents FROM prices WHERE batch_id='.$batch)->fetchAll(PDO::FETCH_KEY_PAIR) as $s2=>$p2)$fair[$s2]=intdiv((int)$p2*103,100);
$valueOrders=function(int $cash,string $side,array $fair,int $stakePct=100)use($db,$valueBot,$batch,$market,$val,$now):int{
    $db->beginTransaction();
    try{
        $db->exec("UPDATE trade_instructions SET status='cancelled',reserved_cash_cents=0 WHERE membership_id=$valueBot AND status='pending'");
        $db->exec("UPDATE memberships SET cash_cents=$cash WHERE id=$valueBot");
        $db->exec("UPDATE positions SET quantity=quantity*$stakePct DIV 100 WHERE membership_id=$valueBot");
        $from=(int)$val('SELECT COALESCE(MAX(id),0) FROM trade_instructions');
        (new MarketBots($db,new TradingEngine($db,$market)))->run($batch,$fair,$now->modify('+20 seconds'));
        return (int)$val("SELECT COUNT(*) FROM trade_instructions WHERE id>$from AND membership_id=$valueBot AND side='$side'");
    }finally{$db->rollBack();}
};
$floor=MarketBots::BOTS['value']['cash']*MarketBots::BUY_CASH_FLOOR_PCT/100;
ok($valueOrders((int)$floor-1,'buy',$fair)===0,'value bot below its cash floor does not buy');
ok($valueOrders(MarketBots::BOTS['value']['cash'],'buy',$fair)>0,'value bot with its cash buys below fair value');
// Fair 0.5% under the last price: not enough for an ordinary sell, but a value bot below its floor trims overweight stocks.
$nearFair=[];foreach($fair as $s2=>$_)$nearFair[$s2]=intdiv($engine->lastPrice($s2)*995,1000);
ok($valueOrders(MarketBots::BOTS['value']['cash'],'sell',$nearFair,300)===0,'value bot with its cash does not sell within 2% of fair value');
ok($valueOrders((int)$floor-1,'sell',$nearFair,300)>0,'value bot below its floor sells overweight stocks at fair value to refill its cash');
ok($valueOrders((int)$floor-1,'sell',$nearFair,50)===0,'... but not a stock it holds less of than its starting stake');
echo "PASS: $checks corporate action and bot cash assertions\n";
