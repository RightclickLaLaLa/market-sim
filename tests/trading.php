<?php
declare(strict_types=1);
// Order-book trading: resting orders and reservations, price-time priority, partial fills, self-trade prevention,
// daily limits, fees, shorts and margin calls, and the database guards that back them up.
$config=require getenv('MARKET_DB_CONFIG');
if($config['database']!=='market_sim_test')throw new RuntimeException('Only market_sim_test is permitted.');
require __DIR__.'/game.php';
require_once __DIR__.'/book-fixture.php';
use MarketSim\MarketRules;
// game.php leaves a closed competition; reopen its isolated fixture.
$db->exec("UPDATE competitions SET status='active',ends_at=NULL,last_tick_at='2026-11-17 00:00:00',next_tick_at='2026-11-18 00:00:00',next_event_at='2026-11-18 00:00:00' WHERE id=1");
$now=new DateTimeImmutable('2026-11-17T00:00:00Z');$market=require dirname(__DIR__).'/config/market.php';
$c=$game->snapshot(null,$now)['companies'][1];$symbol=$c['symbol'];$P=$c['reference_cents'];[$lo,$hi]=MarketRules::band($P);
ok($c['limit_down_cents']===$lo&&$c['limit_up_cents']===$hi&&$hi===MarketRules::floorTick($P+intdiv($P*1000,10000)),'snapshot publishes the +-10% band on the tick grid');
$T=MarketRules::tick($P);ok($P%$T===0&&MarketRules::tick($lo)===$T&&MarketRules::tick($hi)===$T,'fixture price and its band share one tick size');
$player=function(string $name)use($game,$now){return $game->register($name,$name,'test-password',$now)['id'];};
$mid=fn(int $uid)=>(int)$db->query('SELECT id FROM memberships WHERE user_id='.$uid)->fetchColumn();
$cash=fn(int $uid)=>(int)$db->query('SELECT cash_cents FROM memberships WHERE user_id='.$uid)->fetchColumn();
$row=fn(int $id)=>$db->query('SELECT * FROM trade_instructions WHERE id='.$id)->fetch(PDO::FETCH_ASSOC);
$n=0;$key=function()use(&$n){return 'tr-key-'.str_pad((string)++$n,4,'0',STR_PAD_LEFT);};
$order=fn(int $uid,array $o)=>$game->order($uid,$o+['symbol'=>$symbol,'idempotency_key'=>$key()],$now);
function sqlRejected(PDO $db,string $sql,string $tag): void {
    try{$db->exec($sql);}catch(PDOException $e){ok(str_contains($e->getMessage(),$tag),'database guard: '.$tag);return;}
    ok(false,'database guard should reject: '.$tag);
}

// 1. A limit order that does not cross rests on the book and reserves price x quantity + fee.
$a=$player('book_alice');$b=$player('book_bob');
bookAt($db,$symbol,$P-5*$T,$P+5*$T,$now);
$limit=['symbol'=>$symbol,'side'=>'buy','quantity'=>10,'order_type'=>'limit','limit_price_cents'=>$P-10*$T,'idempotency_key'=>'limit-buy-0001'];
$r=$game->order($a,$limit,$now);
ok($r['status']==='pending'&&$r['filled_quantity']===0,'non-crossing limit rests');
ok($game->snapshot($a,$now)['portfolio']['reserved_cash_cents']===10*($P-10*$T)+MarketRules::fee(10*($P-10*$T)),'limit reserves price, quantity and fee');
ok($game->order($a,$limit,$now)['instruction_id']===$r['instruction_id'],'pending idempotency');
$game->cancelOrder($a,$r['instruction_id'],$now);$game->cancelOrder($a,$r['instruction_id'],$now);
ok($game->snapshot($a,$now)['portfolio']['reserved_cash_cents']===0,'cancel releases once');
denied(fn()=>$order($a,['side'=>'buy','quantity'=>1,'order_type'=>'limit','limit_price_cents'=>MarketRules::tickUp($hi)]),'price_limit');
denied(fn()=>$order($a,['side'=>'buy','quantity'=>1,'order_type'=>'limit','limit_price_cents'=>$P+1]),'invalid_tick_size');
denied(fn()=>$order($a,['side'=>'sell','quantity'=>1,'order_type'=>'limit','limit_price_cents'=>MarketRules::tickDown($lo)]),'price_limit');
denied(fn()=>$order($a,['side'=>'buy','quantity'=>100000,'order_type'=>'limit','limit_price_cents'=>$hi]),'insufficient_cash');

// 2. Price, then time priority across several resting asks; the last one fills partially.
$order($b,['side'=>'buy','quantity'=>300]);bookClear($db,$now);
$bobCash=$cash($b);
$s1=$order($b,['side'=>'sell','quantity'=>100,'order_type'=>'limit','limit_price_cents'=>$P+2*$T]);
$s2=$order($b,['side'=>'sell','quantity'=>100,'order_type'=>'limit','limit_price_cents'=>$P+$T]);
$s3=$order($b,['side'=>'sell','quantity'=>100,'order_type'=>'limit','limit_price_cents'=>$P+$T]);
denied(fn()=>$order($b,['side'=>'sell','quantity'=>1]),'insufficient_shares');
$aliceCash=$cash($a);
$buy=$order($a,['side'=>'buy','quantity'=>250]);
$fees=2*MarketRules::fee(100*($P+$T))+MarketRules::fee(50*($P+2*$T));$amount=200*($P+$T)+50*($P+2*$T);
ok($buy['status']==='filled'&&$buy['filled_quantity']===250&&$buy['fills']===3,'market buy sweeps three resting orders');
ok($buy['amount_cents']===$amount&&$buy['fee_cents']===$fees&&$cash($a)===$aliceCash-$amount-$fees,'buyer pays each fill price plus per-fill fee');
ok($cash($b)===$bobCash+$amount-$fees,'seller receives proceeds minus fees');
$tape=array_slice($game->snapshot(null,$now)['trades'],0,3);
ok(array_column($tape,'price_cents')===[$P+2*$T,$P+$T,$P+$T]&&array_column($tape,'quantity')===[50,100,100],'tape: better price first, then older order');
$fills=$db->query('SELECT sell_instruction_id FROM trade_fills ORDER BY id DESC LIMIT 3')->fetchAll(PDO::FETCH_COLUMN);
ok(array_map('intval',array_reverse($fills))===[$s2['id'],$s3['id'],$s1['id']],'same price fills in time order');
$rest=$row($s1['id']);ok($rest['status']==='pending'&&(int)$rest['filled_quantity']===50,'partially filled maker keeps resting');

// 3. Self-trade prevention, then a market order larger than the book.
$self=$order($b,['side'=>'buy','quantity'=>10,'order_type'=>'limit','limit_price_cents'=>$P+3*$T]);
ok($self['status']==='pending'&&$self['filled_quantity']===0,'own resting ask is never matched');
$game->cancelOrder($b,$self['id'],$now);
$partial=$order($a,['side'=>'buy','quantity'=>80]);
ok($partial['status']==='cancelled'&&$partial['filled_quantity']===50&&$partial['reason']==='partial_no_liquidity','market remainder is cancelled after the book runs out');
ok($row($s1['id'])['status']==='filled','resting order completes');
denied(fn()=>$order($a,['side'=>'buy','quantity'=>1]),'no_liquidity');
ok((int)$db->query("SELECT COUNT(*) FROM trade_instructions WHERE idempotency_key='tr-key-".str_pad((string)$n,4,'0',STR_PAD_LEFT)."'")->fetchColumn()===0,'rejected market order is not stored');

// 4. A resting bid becomes the maker when a new quote crosses it: the fill is at the resting price.
$bid=$order($a,['side'=>'buy','quantity'=>10,'order_type'=>'limit','limit_price_cents'=>$P-2*$T]);
ok($bid['status']==='pending','bid rests on an empty ask side');
bookAt($db,$symbol,$P-4*$T,$P-3*$T,$now);$bid=$row($bid['id']);
ok($bid['status']==='filled'&&(int)$bid['reserved_cash_cents']===0,'crossing quote fills the resting bid and releases its reserve');
ok((int)$db->query('SELECT price_cents FROM trade_fills ORDER BY id DESC LIMIT 1')->fetchColumn()===$P-2*$T,'maker price, not the better incoming quote');
ok($db->query('SELECT taker_side FROM trade_fills ORDER BY id DESC LIMIT 1')->fetchColumn()==='sell','incoming quote recorded as taker');

// 5. Shorts: 100% own collateral plus locked proceeds; partial cover prorates; margin call buys back through the book.
$sh=$player('book_short');bookAt($db,$symbol,$P,$P+$T,$now);$before=$cash($sh);
$short=$order($sh,['side'=>'short','quantity'=>100]);$fee=MarketRules::fee(100*$P);
ok($short['status']==='filled'&&$short['price_cents']===$P,'market short sells at the best bid');
ok($cash($sh)===$before-100*$P-$fee,'short deducts collateral and fee');
$s=$db->query("SELECT * FROM short_positions WHERE membership_id=".$mid($sh))->fetch(PDO::FETCH_ASSOC);
ok((int)$s['proceeds_cents']===100*$P&&(int)$s['collateral_cents']===100*$P,'proceeds and collateral locked');
denied(fn()=>$order($sh,['side'=>'cover','quantity'=>101]),'insufficient_short_shares');
$c1=$cash($sh);$order($sh,['side'=>'cover','quantity'=>40]);
ok($cash($sh)===$c1+80*$P-40*($P+$T)-MarketRules::fee(40*($P+$T)),'partial cover releases 40% of locked funds');
$pendingCover=$order($sh,['side'=>'cover','quantity'=>60,'order_type'=>'limit','limit_price_cents'=>$lo]);
$pendingShort=$order($sh,['side'=>'short','quantity'=>1,'order_type'=>'limit','limit_price_cents'=>$hi]);
// Same-day prices cannot move 30%; shrink the collateral so the position falls below 130% maintenance.
$preclaim='forced-'.(int)$db->query('SELECT MAX(id) FROM market_batches')->fetchColumn().'-'.$mid($sh).'-'.$symbol;
$game->cancelOrder($sh,$game->order($sh,['symbol'=>$symbol,'side'=>'buy','quantity'=>1,'order_type'=>'limit','limit_price_cents'=>$lo,'idempotency_key'=>$preclaim],$now)['id'],$now);
$db->exec('UPDATE short_positions SET collateral_cents='.(10*$P).' WHERE membership_id='.$mid($sh));
$margin=function()use($db,$market,$now){$db->beginTransaction();$db->query('SELECT id FROM competitions WHERE id=1 FOR UPDATE')->fetchAll();(new MarketSim\TradingEngine($db,$market))->marginCalls((int)$db->query('SELECT MAX(id) FROM market_batches')->fetchColumn(),$now);$db->commit();};
$margin();
ok((int)$db->query('SELECT quantity FROM short_positions WHERE membership_id='.$mid($sh))->fetchColumn()===0,'margin call covers the whole short');
ok($db->query("SELECT source FROM orders WHERE membership_id=".$mid($sh)." ORDER BY id DESC LIMIT 1")->fetchColumn()==='forced_cover','forced cover recorded (player key cannot pre-claim it)');
foreach([$pendingCover,$pendingShort] as $p){$x=$row($p['id']);ok($x['status']==='cancelled'&&$x['reason']==='maintenance_cover','margin call cancels pending short/cover first');}
// A short that cannot be bought back from its locked funds is flagged for an administrator, once.
$fl=$player('book_flag');$order($fl,['side'=>'short','quantity'=>10]);
$db->exec('UPDATE short_positions SET proceeds_cents='.(5*$P).',collateral_cents=0 WHERE membership_id='.$mid($fl));
$oldLog=ini_get('error_log');$log=dirname(__DIR__).'/storage/test-trading-risk.log';file_put_contents($log,'');ini_set('error_log',$log);
try{$margin();ok($db->query('SELECT risk_error FROM short_positions WHERE membership_id='.$mid($fl))->fetchColumn()==='cover_exceeds_locked_funds','under-funded short flagged');
    clearstatcache(true,$log);$bytes=filesize($log);$margin();clearstatcache(true,$log);ok(filesize($log)===$bytes,'flag is not re-logged every tick');
    denied(fn()=>$order($fl,['side'=>'cover','quantity'=>1]),'short_risk_error');}
finally{ini_set('error_log',$oldLog);if(is_file($log))unlink($log);}

// 6. Database guards reject what the PHP layer would never write.
$am=$mid($a);$held=(int)$db->query("SELECT quantity FROM positions WHERE membership_id=$am AND symbol='$symbol'")->fetchColumn();
sqlRejected($db,"INSERT INTO trade_instructions(membership_id,symbol,side,order_type,quantity,limit_price_cents,idempotency_key,request_hash,created_at) VALUES($am,'$symbol','sell','limit',".($held+1).",$P,'guard-oversell','x','2026-11-17 00:00:00')",'insufficient_shares');
sqlRejected($db,"INSERT INTO trade_instructions(membership_id,symbol,side,order_type,quantity,limit_price_cents,reserved_cash_cents,idempotency_key,request_hash,created_at) VALUES($am,'$symbol','buy','limit',1,$P,".($cash($a)+1).",'guard-overbuy','x','2026-11-17 00:00:00')",'insufficient_cash');
$res=$order($a,['side'=>'buy','quantity'=>10,'order_type'=>'limit','limit_price_cents'=>$lo]);
sqlRejected($db,"UPDATE memberships SET cash_cents=".($res['reserved_cash_cents']-1)." WHERE id=$am",'reserved_exceeds_cash');
sqlRejected($db,"INSERT INTO cash_ledger(membership_id,delta_cents,balance_after_cents,entry_type) VALUES($am,1,".($cash($a)+1).",'admin_grant')",'ledger_mismatch');
sqlRejected($db,"UPDATE trade_instructions SET status='pending' WHERE id=".$buy['id'],'instruction_final');
sqlRejected($db,"UPDATE trade_instructions SET status='filled' WHERE id=".$res['id'],'fill_incomplete');
bookAt($db,$symbol,$lo,$P,$now);$order($b,['side'=>'buy','quantity'=>5]);bookClear($db,$now);
$bobS=$order($b,['side'=>'sell','quantity'=>2,'order_type'=>'limit','limit_price_cents'=>$hi]);$order($a,['side'=>'buy','quantity'=>1,'order_type'=>'limit','limit_price_cents'=>$hi]);
sqlRejected($db,"UPDATE trade_instructions SET limit_price_cents=".MarketRules::tickDown($hi)." WHERE id=".$bobS['id'],'terms_locked');
$f=$db->query('SELECT * FROM trade_fills ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
sqlRejected($db,"INSERT INTO trade_fills(competition_id,symbol,trade_date,batch_id,price_cents,quantity,buy_instruction_id,sell_instruction_id,buyer_membership_id,seller_membership_id,taker_side,buyer_fee_cents,seller_fee_cents,created_at) VALUES(1,'$symbol','{$f['trade_date']}',{$f['batch_id']},".($hi+1).",1,{$res['id']},{$bobS['id']},$am,".$mid($b).",'buy',0,0,'2026-11-17 00:00:00')",'price_limit');
sqlRejected($db,"INSERT INTO trade_fills(competition_id,symbol,trade_date,batch_id,price_cents,quantity,buy_instruction_id,sell_instruction_id,buyer_membership_id,seller_membership_id,taker_side,buyer_fee_cents,seller_fee_cents,created_at) VALUES(1,'$symbol','{$f['trade_date']}',{$f['batch_id']},".($P+1).",1,{$res['id']},{$bobS['id']},$am,".$mid($b).",'buy',0,0,'2026-11-17 00:00:00')",'tick_size');
sqlRejected($db,"INSERT INTO trade_fills(competition_id,symbol,trade_date,batch_id,price_cents,quantity,buy_instruction_id,sell_instruction_id,buyer_membership_id,seller_membership_id,taker_side,buyer_fee_cents,seller_fee_cents,created_at) VALUES(1,'$symbol','{$f['trade_date']}',{$f['batch_id']},".MarketRules::tickUp($lo).",1,{$res['id']},{$bobS['id']},$am,".$mid($b).",'buy',0,0,'2026-11-17 00:00:00')",'limit_violation');
sqlRejected($db,"UPDATE trade_instructions SET filled_quantity=quantity+1 WHERE id=".$res['id'],'instructions_filled_range');
ok(auditClean($db),'integrity audit clean after every scenario');
echo "PASS: $checks trading integration assertions\n";

$reviewCases=[];
$reviewCases['history']=function()use($game,$now,$symbol,$lo):void {
    $u=$game->register('Live instruction history','live_history','test-password',$now);
    $old=$game->order($u['id'],['symbol'=>$symbol,'side'=>'buy','quantity'=>1,'order_type'=>'limit','limit_price_cents'=>$lo,'idempotency_key'=>'old-live-gtc-01'],$now);
    for($j=0;$j<101;$j++){$i=$game->order($u['id'],['symbol'=>$symbol,'side'=>'buy','quantity'=>1,'order_type'=>'limit','limit_price_cents'=>$lo,'idempotency_key'=>'terminal-history-'.$j],$now);$game->cancelOrder($u['id'],$i['instruction_id'],$now);}
    $rows=$game->snapshot($u['id'],$now)['instructions'];$ids=array_column($rows,'id');
    ok(in_array($old['instruction_id'],$ids,true),'old live GTC remains visible beyond 100 completed instructions');
    ok(count($rows)===101,'all pending plus newest 100 terminal instructions');
    $sorted=$ids;rsort($sorted);ok($ids===$sorted,'combined instructions globally descending');
};
$reviewCase=getenv('TRADING_REVIEW_CASE');
foreach($reviewCases as $name=>$test)if(!$reviewCase||$reviewCase===$name)$test();
echo "PASS: $checks total trading assertions including baseline\n";
