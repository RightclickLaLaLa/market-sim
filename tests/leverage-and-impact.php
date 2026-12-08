<?php
declare(strict_types=1);
// Manual-end rounds, 1x/2x/3x/5x leverage on longs & shorts, margin calls, 14-check IntegrityAudit,
// and 5-player collective buying moving price toward +10% limit-up on the isolated test database.
$config=require getenv('MARKET_DB_CONFIG');
if($config['database']!=='market_sim_test')throw new RuntimeException('Only market_sim_test is permitted.');
require __DIR__.'/game.php';
use MarketSim\{IntegrityAudit,Leverage,MarketBots,MarketRules,Rounds};

Leverage::migrate($db);
$lastSlot=$db->query('SELECT MAX(slot_at) FROM market_batches WHERE competition_id=1')->fetchColumn();
$now=(new DateTimeImmutable($lastSlot.' UTC'))->modify('+5 seconds');
$db->prepare("UPDATE competitions SET status='active',ends_at=NULL,lively_until=NULL,last_tick_at=?,next_tick_at=?,next_event_at='2026-11-18 00:00:00' WHERE id=1")->execute([$lastSlot,$now->format('Y-m-d H:i:s')]);
$wall=utcNow();

// 1. Manual-end round
$admin=$game->quickStart('手動局管'.random_int(100,999),$now)['id'];
$db->exec("UPDATE users SET role='admin' WHERE id=$admin");
$game->setRound($admin,0,$now,$wall);
$r=$game->snapshot($admin,$now,true)['round'];
ok($r!==null&&$r['manual']===true&&!$r['finished'],'manual-end round starts with manual=true');
$rounds=new Rounds($db);
ok(!$rounds->settle($wall->modify('+1 hour')),'manual round does not end after 1 hour');
$game->setRound($admin,null,$now,$wall->modify('+2 minutes'));
ok($rounds->settle($wall->modify('+2 minutes')),'admin ends manual round immediately on demand');

// 2. Quote a fresh scaled book via tick()
$game->tick($now);
$snap=$game->snapshot($admin,$now,true);
// Pick a stock near average depth (e.g. MORI or APEX)
$target=$snap['companies'][0];
foreach($snap['companies'] as $c)if($c['limit_capital_cents']<=55000000&&$c['limit_capital_cents']>=35000000){$target=$c;break;}
$sym=$target['symbol'];
$startPrice=$target['price_cents'];
ok($target['limit_capital_cents']>0,'company exposes limit_capital_cents tied to initial_cash');

// 3. Leveraged Long (3x): spend ~$50k margin to buy ~$150k of stock
$levUser=$game->quickStart('槓桿多'.random_int(100,999),$now)['id'];
$qty3x=intdiv(15000000,$target['best_ask_cents']?:$startPrice);
$buy3=$game->order($levUser,['symbol'=>$sym,'side'=>'buy','quantity'=>$qty3x,'order_type'=>'market','time_in_force'=>'IOC','leverage'=>3,'idempotency_key'=>'lev-buy-3x-'.random_int(1000,9999)],$now);
ok($buy3['status']==='filled'&&$buy3['leverage']===3,'3x leveraged long filled');
$p3=$game->snapshot($levUser,$now,true)['portfolio'];
ok($p3['margin_loan_cents']>0,'borrowed loan recorded on leveraged long');
$viewEq=(int)$db->query("SELECT equity_cents FROM v_account_equity WHERE user_id=$levUser")->fetchColumn();
ok($viewEq===$p3['equity_cents'],'v_account_equity matches snapshot equity with margin loan');
ok($p3['equity_cents']===$p3['cash_cents']+$p3['holdings_value_cents']-$p3['margin_loan_cents'],'equity equals cash + holdings - margin loan');
ok($p3['equity_cents']<10100000,'borrowed loan does not inflate player equity: '.$p3['equity_cents']);

// Sell half then sell rest: loan repays cleanly to 0
$half=intdiv($buy3['filled_quantity'],2);
$game->order($levUser,['symbol'=>$sym,'side'=>'sell','quantity'=>$half,'order_type'=>'market','time_in_force'=>'IOC','idempotency_key'=>'lev-sell-1-'.random_int(1000,9999)],$now);
$pHalf=$game->snapshot($levUser,$now,true)['portfolio'];
ok($pHalf['margin_loan_cents']>0&&$pHalf['margin_loan_cents']<$p3['margin_loan_cents'],'partial sell repays half the loan');
$game->order($levUser,['symbol'=>$sym,'side'=>'sell','quantity'=>$buy3['filled_quantity']-$half,'order_type'=>'market','time_in_force'=>'IOC','idempotency_key'=>'lev-sell-2-'.random_int(1000,9999)],$now);
$pDone=$game->snapshot($levUser,$now,true)['portfolio'];
ok($pDone['margin_loan_cents']===0&&$pDone['positions']===[],'full sell clears loan and position');

// 4. Leveraged Short (5x): short ~$150k notional with ~$30k margin
$shortUser=$game->quickStart('槓桿空'.random_int(100,999),$now)['id'];
$snap2=$game->snapshot($shortUser,$now,true);
$c2=array_values(array_filter($snap2['companies'],fn($x)=>$x['symbol']===$sym))[0];
$qty5x=intdiv(15000000,$c2['best_bid_cents']?:$startPrice);
$sh5=$game->order($shortUser,['symbol'=>$sym,'side'=>'short','quantity'=>$qty5x,'order_type'=>'market','time_in_force'=>'IOC','leverage'=>5,'idempotency_key'=>'lev-short-5x-'.random_int(1000,9999)],$now);
ok($sh5['status']==='filled'&&$sh5['leverage']===5,'5x leveraged short filled');
$ps5=$game->snapshot($shortUser,$now,true)['portfolio'];
ok(count($ps5['short_positions'])===1&&$ps5['short_positions'][0]['leverage']>=4.9,'short position reports ~5x leverage');
ok($ps5['cash_cents']>6500000&&$ps5['cash_cents']<7500000,'5x short only locked ~20% margin');
// Healthy 5x short must NOT be liquidated by marginCalls()
$eng=new MarketSim\TradingEngine($db,require dirname(__DIR__).'/config/market.php');
$db->beginTransaction();$db->query('SELECT id FROM competitions WHERE id=1 FOR UPDATE')->fetchAll();$eng->marginCalls((int)$db->query('SELECT MAX(id) FROM market_batches')->fetchColumn(),$now);$db->commit();
ok(count($game->snapshot($shortUser,$now,true)['portfolio']['short_positions'])===1,'healthy 5x short survives marginCalls()');
$game->order($shortUser,['symbol'=>$sym,'side'=>'cover','quantity'=>$sh5['filled_quantity'],'order_type'=>'market','time_in_force'=>'IOC','idempotency_key'=>'lev-cover-5x-'.random_int(1000,9999)],$now);
ok($game->snapshot($shortUser,$now,true)['portfolio']['short_positions']===[],'5x short covered cleanly');

// 5. Collective buying: 5 players spending all initial cash pushes a stock strongly toward +10% limit-up and sticks!
$now2=$now->modify('+5 seconds');
$game->tick($now2);
$snapBefore=$game->snapshot(null,$now2,true);
$pumpSym=null;$pumpRef=0;
foreach($snapBefore['companies'] as $c)if($c['symbol']!==$sym&&$c['limit_capital_cents']<=55000000){$pumpSym=$c['symbol'];$pumpRef=$c['price_cents'];break;}
$pumpSym??=$sym;$pumpRef=$pumpRef?:$startPrice;
for($k=1;$k<=5;$k++){
    $uid=$game->quickStart("合力{$k}_".random_int(100,999),$now2)['id'];
    $s=$game->snapshot($uid,$now2,true);
    $co=array_values(array_filter($s['companies'],fn($x)=>$x['symbol']===$pumpSym))[0];
    $buyQty=intdiv(9800000,max(1,$co['limit_up_cents']));
    if($buyQty>0){try{$game->order($uid,['symbol'=>$pumpSym,'side'=>'buy','quantity'=>$buyQty,'order_type'=>'market','time_in_force'=>'IOC','idempotency_key'=>"pump-$k-".random_int(1000,9999)],$now2);}catch(MarketSim\GameError $e){if($e->tag!=='no_liquidity')throw $e;break;}}
}
$pumpPrice=(new MarketSim\TradingEngine($db,require dirname(__DIR__).'/config/market.php'))->lastPrice($pumpSym);
$pumpPct=($pumpPrice-$pumpRef)*100/$pumpRef;
ok($pumpPct>=8.0,"5 players all-in moved $pumpSym strongly upward (+".round($pumpPct,2)."%)");
// After next worker tick, price stays elevated (does not snap back to 0%)
$now3=$now2->modify('+5 seconds');
$game->tick($now3);
$afterTick=array_values(array_filter($game->snapshot(null,$now3,true)['companies'],fn($x)=>$x['symbol']===$pumpSym))[0];
$stickPct=($afterTick['price_cents']-$pumpRef)*100/$pumpRef;
ok($stickPct>=4.0,"player-driven move persists after worker tick (+".round($stickPct,2)."%)");

// 6. Database-level CHECK constraints enforce invariants even against raw SQL
$sqlFails=function(string $sql,string $label) use($db): void {try{$db->exec($sql);}catch(\PDOException){ok(true,$label);return;}ok(false,"expected DB CHECK rejection: $label");};
$mId=(int)$db->query("SELECT id FROM memberships WHERE user_id=$levUser")->fetchColumn();
$sqlFails("INSERT INTO positions(membership_id,symbol,quantity,cost_basis_cents,loan_cents) VALUES($mId,'$sym',1,100,-1) ON DUPLICATE KEY UPDATE loan_cents=-1",'DB CHECK rejects negative loan_cents');
$sqlFails("INSERT INTO short_positions(membership_id,symbol,quantity,proceeds_cents,collateral_cents,leverage) VALUES($mId,'$sym',1,100,100,7) ON DUPLICATE KEY UPDATE leverage=7",'DB CHECK rejects invalid short leverage');

// 7. All 15 IntegrityAudit checks must be 0 violations!
$audit=IntegrityAudit::run($db);
ok(array_sum($audit)===0,'all '.count($audit).' IntegrityAudit checks pass with 0 violations: '.json_encode($audit));
echo "PASS: manual rounds, leverage (long/short), 5-player market impact (+".round($pumpPct,2)."% -> +".round($stickPct,2)."%), DB CHECKs and ".count($audit)." integrity checks\n";
