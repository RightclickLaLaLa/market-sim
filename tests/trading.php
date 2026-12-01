<?php
declare(strict_types=1);

$config=require getenv('MARKET_DB_CONFIG');
if($config['database']!=='market_sim_test')throw new RuntimeException('Only market_sim_test is permitted.');
require __DIR__.'/game.php';
// game.php leaves a closed competition and a registered player, reopen its isolated fixture.
$db->exec("UPDATE competitions SET status='active',ends_at=NULL,last_tick_at='2026-11-17 00:00:00',next_event_at='2026-11-18 00:00:00' WHERE id=1");
$now=new DateTimeImmutable('2026-11-17T00:00:00Z');
$s=$game->snapshot($user['id'],$now);$symbol=$s['companies'][0]['symbol'];$price=$s['companies'][0]['price_cents'];
$limit=['symbol'=>$symbol,'side'=>'buy','quantity'=>10,'order_type'=>'limit','limit_price_cents'=>$price-100,'idempotency_key'=>'limit-buy-0001'];
$r=$game->order($user['id'],$limit,$now);
ok(($r['status']??null)==='pending','untriggered limit is pending');
$s=$game->snapshot($user['id'],$now);
ok($s['portfolio']['reserved_cash_cents']===10*($price-100),'limit reserves cash');
ok($game->order($user['id'],$limit,$now)['instruction_id']===$r['instruction_id'],'pending idempotency');
$game->cancelOrder($user['id'],$r['instruction_id'],$now);$game->cancelOrder($user['id'],$r['instruction_id'],$now);
ok($game->snapshot($user['id'],$now)['portfolio']['reserved_cash_cents']===0,'cancel releases once');
echo "PASS: $checks trading integration assertions\n";

// Exercise matching at an explicit quote batch without random price noise.
function quote(int $price): int {global $db,$symbol; $id=(int)$db->query('SELECT id FROM market_batches ORDER BY slot_at DESC LIMIT 1')->fetchColumn();$db->prepare('UPDATE prices SET price_cents=? WHERE batch_id=? AND symbol=?')->execute([$price,$id,$symbol]);return $id;}
function matchQuote(int $price): void {global $db,$now; $bid=quote($price);$db->beginTransaction();try{$db->query('SELECT id FROM competitions WHERE id=1 FOR UPDATE');(new MarketSim\TradingEngine($db,require dirname(__DIR__).'/config/market.php'))->processBatch($bid,$now);$db->commit();}catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}}
quote(10000);$mid=$s['membership']['id'];$db->prepare('UPDATE memberships SET cash_cents=10000000 WHERE id=?')->execute([$mid]);
$base=['symbol'=>$symbol,'side'=>'buy','quantity'=>10,'order_type'=>'limit','limit_price_cents'=>9000,'idempotency_key'=>'queue-buy-0001'];
$r=$game->order($user['id'],$base,$now);$before=$game->snapshot($user['id'],$now)['portfolio'];
ok($before['equity_cents']===10000000,'reservation does not reduce equity');
denied(fn()=>$game->order($user['id'],array_replace($base,['order_type'=>'market','quantity'=>1000,'idempotency_key'=>'compete-cash-01']),$now),'insufficient_cash');
matchQuote(8900);$snap=$game->snapshot($user['id'],$now);$found=array_values(array_filter($snap['instructions'],fn($i)=>$i['id']===$r['instruction_id']))[0];
ok($found['status']==='filled'&&$found['price_cents']===8900,'limit executes at better current quote');
ok($snap['portfolio']['reserved_cash_cents']===0,'fill releases reserve');
$pendingSell=$game->order($user['id'],['symbol'=>$symbol,'side'=>'sell','quantity'=>10,'order_type'=>'limit','limit_price_cents'=>12000,'idempotency_key'=>'queue-sell-001'],$now);
denied(fn()=>$game->order($user['id'],['symbol'=>$symbol,'side'=>'sell','quantity'=>1,'idempotency_key'=>'oversell-pend-1'],$now),'insufficient_shares');
$other=$game->register('Other test','other_trading','test-password',$now);
denied(fn()=>$game->cancelOrder($other['id'],$pendingSell['instruction_id'],$now),'instruction_not_found');
$game->cancelOrder($user['id'],$pendingSell['instruction_id'],$now);
quote(10000);$short=$game->order($user['id'],['symbol'=>$symbol,'side'=>'short','quantity'=>100,'idempotency_key'=>'short-open-001'],$now);
$snap=$game->snapshot($user['id'],$now);$p=$snap['portfolio'];
ok($short['status']==='filled'&&$short['side']==='short','market short execution');
ok($p['short_collateral_cents']===2000000&&$p['short_liability_cents']===1000000,'short locks own margin and proceeds');
ok($p['cash_cents']===8911000,'short deducts own margin only');
ok($p['equity_cents']===10011000,'long and short valuations included');
$coverPending=$game->order($user['id'],['symbol'=>$symbol,'side'=>'cover','quantity'=>100,'order_type'=>'limit','limit_price_cents'=>7000,'idempotency_key'=>'cover-pending-1'],$now);
denied(fn()=>$game->order($user['id'],['symbol'=>$symbol,'side'=>'cover','quantity'=>1,'idempotency_key'=>'over-cover-0001'],$now),'insufficient_short_shares');
$game->cancelOrder($user['id'],$coverPending['instruction_id'],$now);
quote(8000);$game->order($user['id'],['symbol'=>$symbol,'side'=>'cover','quantity'=>40,'idempotency_key'=>'cover-partial-1'],$now);
$p=$game->snapshot($user['id'],$now)['portfolio'];
ok($p['short_positions'][0]['quantity']===60&&$p['short_collateral_cents']===1200000,'partial cover prorates locked funds');
ok($p['cash_cents']===9391000,'partial cover realizes profit');
quote(10000);$forcedPending=$game->order($user['id'],['symbol'=>$symbol,'side'=>'cover','quantity'=>60,'order_type'=>'limit','limit_price_cents'=>7000,'idempotency_key'=>'forced-pending-1'],$now);
$shortPending=$game->order($user['id'],['symbol'=>$symbol,'side'=>'short','quantity'=>1,'order_type'=>'limit','limit_price_cents'=>15000,'idempotency_key'=>'forced-short-001'],$now);
matchQuote(16000);$snap=$game->snapshot($user['id'],$now);
ok($snap['portfolio']['short_positions']===[],'maintenance forces full cover');
$forced=array_values(array_filter($snap['orders'],fn($o)=>$o['source']==='forced_cover'));
ok(count($forced)===1&&$forced[0]['price_cents']===16000,'forced cover recorded at current quote');
foreach([$forcedPending,$shortPending] as $old){$i=array_values(array_filter($snap['instructions'],fn($i)=>$i['id']===$old['instruction_id']))[0];ok($i['status']==='cancelled'&&$i['reason']==='maintenance_cover','risk cancels pending before matching');}
$poor=$game->register('Gap test','gap_trading','test-password',$now);$poorMid=$game->snapshot($poor['id'],$now)['membership']['id'];$db->prepare('UPDATE memberships SET cash_cents=10000 WHERE id=?')->execute([$poorMid]);
quote(9000);$gap=$game->order($poor['id'],['symbol'=>$symbol,'side'=>'short','quantity'=>1,'order_type'=>'limit','limit_price_cents'=>10000,'idempotency_key'=>'gap-short-001'],$now);matchQuote(12000);
$i=$game->snapshot($poor['id'],$now)['instructions'][0];ok($i['status']==='cancelled'&&$i['reason']==='insufficient_cash','short gap rechecks margin and cancels');
denied(fn()=>$game->order($poor['id'],array_replace($base,['order_type'=>'unknown','idempotency_key'=>'bad-type-0001']),$now),'invalid_order_type');
denied(fn()=>$game->order($poor['id'],array_replace($base,['limit_price_cents'=>100.5,'idempotency_key'=>'bad-price-0001']),$now),'invalid_limit_price');

ok($short['id']===$short['order_id'],'legacy filled response id remains execution id');



$reviewCases=[];
$reviewCases['collision']=function()use($game,$db,$now,$symbol):void {
    $u=$game->register('Risk collision','risk_collision','test-password',$now);$mid=$game->snapshot($u['id'],$now)['membership']['id'];
    $batch=quote(10000);$key='forced-'.$batch.'-'.$mid.'-'.$symbol;
    $preclaim=$game->order($u['id'],['symbol'=>$symbol,'side'=>'buy','quantity'=>1,'order_type'=>'limit','limit_price_cents'=>100,'idempotency_key'=>$key],$now);
    $game->cancelOrder($u['id'],$preclaim['instruction_id'],$now);
    $game->order($u['id'],['symbol'=>$symbol,'side'=>'short','quantity'=>10,'idempotency_key'=>'collision-short-01'],$now);
    matchQuote(16000);$snap=$game->snapshot($u['id'],$now);
    ok($snap['portfolio']['short_positions']===[],'public key cannot block forced liquidation');
    ok(count(array_filter($snap['orders'],fn($o)=>$o['source']==='forced_cover'))===1,'collision-safe forced execution recorded once');
};
$reviewCases['history']=function()use($game,$now,$symbol):void {
    $u=$game->register('Live instruction history','live_history','test-password',$now);
    quote(10000);$old=$game->order($u['id'],['symbol'=>$symbol,'side'=>'buy','quantity'=>1,'order_type'=>'limit','limit_price_cents'=>100,'idempotency_key'=>'old-live-gtc-01'],$now);
    for($j=0;$j<101;$j++){$i=$game->order($u['id'],['symbol'=>$symbol,'side'=>'buy','quantity'=>1,'order_type'=>'limit','limit_price_cents'=>100,'idempotency_key'=>'terminal-history-'.$j],$now);$game->cancelOrder($u['id'],$i['instruction_id'],$now);}
    $rows=$game->snapshot($u['id'],$now)['instructions'];$ids=array_column($rows,'id');
    ok(in_array($old['instruction_id'],$ids,true),'old live GTC remains visible beyond 100 completed instructions');
    ok(count($rows)===101,'all pending plus newest 100 terminal instructions');
    $sorted=$ids;rsort($sorted);ok($ids===$sorted,'combined instructions globally descending');
};
$reviewCases['risk_halt']=function()use($game,$db,$now,$symbol):void {
    $u=$game->register('Risk halt','risk_halt','test-password',$now);quote(10000);
    $game->order($u['id'],['symbol'=>$symbol,'side'=>'short','quantity'=>10,'idempotency_key'=>'risk-halt-short-1'],$now);
    $oldLog=ini_get('error_log');$log=dirname(__DIR__).'/storage/test-trading-risk.log';file_put_contents($log,'');ini_set('error_log',$log);
    try {
        matchQuote(25000);$s=$game->snapshot($u['id'],$now);
        ok($s['portfolio']['short_positions'][0]['risk_error']==='cover_exceeds_locked_funds','abnormal cover cost flags short');
        clearstatcache(true,$log);$bytes=filesize($log);
        matchQuote(25000);clearstatcache(true,$log);
        ok(filesize($log)===$bytes,'flagged short does not repeat automatic risk logging');
        matchQuote(16000);$s=$game->snapshot($u['id'],$now);
        ok(count($s['portfolio']['short_positions'])===1&&$s['portfolio']['short_positions'][0]['quantity']===10,'recovered quote does not resume flagged automatic cover');
        ok($s['portfolio']['short_positions'][0]['risk_error']==='cover_exceeds_locked_funds','automatic processing preserves admin intervention flag');
    } finally {ini_set('error_log',$oldLog);if(is_file($log))unlink($log);}
};
$reviewCase=getenv('TRADING_REVIEW_CASE');
foreach($reviewCases as $name=>$test)if(!$reviewCase||$reviewCase===$name)$test();
echo "PASS: $checks total trading assertions including baseline\n";
