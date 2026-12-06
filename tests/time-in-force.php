<?php
declare(strict_types=1);
// Time in force (TWSE continuous trading): ROD / IOC / FOK for limit and market orders, resting market ROD orders
// (priority over limits, the remainder's cash reserved at limit-up), end-of-day expiry, idempotency hashes and the integrity audit.
$config=require getenv('MARKET_DB_CONFIG');
if($config['database']!=='market_sim_test')throw new RuntimeException('Only market_sim_test is permitted.');
require __DIR__.'/game.php';
require_once __DIR__.'/book-fixture.php';
use MarketSim\MarketRules;
$db->exec("UPDATE competitions SET status='active',ends_at=NULL,last_tick_at='2026-11-17 00:00:00',next_tick_at='2026-11-18 00:00:00',next_event_at='2026-11-18 00:00:00' WHERE id=1");
$now=new DateTimeImmutable('2026-11-17T00:00:00Z');$market=require dirname(__DIR__).'/config/market.php';
$c=$game->snapshot(null,$now)['companies'][2];$symbol=$c['symbol'];$P=$c['reference_cents'];[$lo,$hi]=MarketRules::band($P);
$player=fn(string $name)=>$game->register($name,$name,'test-password',$now)['id'];
$cash=fn(int $uid)=>(int)$db->query('SELECT cash_cents FROM memberships WHERE user_id='.$uid)->fetchColumn();
$row=fn(int $id)=>$db->query('SELECT * FROM trade_instructions WHERE id='.$id)->fetch(PDO::FETCH_ASSOC);
$n=0;$key=function()use(&$n){return 'tif-key-'.str_pad((string)++$n,4,'0',STR_PAD_LEFT);};
$order=fn(int $uid,array $o)=>$game->order($uid,$o+['symbol'=>$symbol,'idempotency_key'=>$key()],$now);
$fee=fn(int $amount)=>MarketRules::fee($amount);
$a=$player('tif_alice');$b=$player('tif_bob');

// Defaults keep the old behaviour and are reported back.
bookClear($db,$now);bookAt($db,$symbol,$P-100,$P,$now,10);
$r=$order($a,['side'=>'buy','quantity'=>5]);ok($r['status']==='filled'&&$r['time_in_force']==='IOC','market defaults to IOC');
$r=$order($a,['side'=>'buy','quantity'=>5,'order_type'=>'limit','limit_price_cents'=>$P-200]);ok($r['status']==='pending'&&$r['time_in_force']==='ROD','limit defaults to ROD');
$game->cancelOrder($a,$r['id'],$now);
denied(fn()=>$order($a,['side'=>'buy','quantity'=>1,'time_in_force'=>'GTC']),'invalid_time_in_force');

// FOK: all or nothing, decided before anything is stored or reserved.
bookClear($db,$now);bookAt($db,$symbol,$P-100,$P,$now,10);
$before=$cash($a);$count=(int)$db->query('SELECT COUNT(*) FROM trade_instructions')->fetchColumn();
denied(fn()=>$order($a,['side'=>'buy','quantity'=>11,'time_in_force'=>'FOK']),'fok_not_filled');
denied(fn()=>$order($a,['side'=>'buy','quantity'=>11,'order_type'=>'limit','limit_price_cents'=>$P,'time_in_force'=>'FOK']),'fok_not_filled');
ok($cash($a)===$before&&(int)$db->query('SELECT COUNT(*) FROM trade_instructions')->fetchColumn()===$count,'rejected FOK stores and reserves nothing');
$r=$order($a,['side'=>'buy','quantity'=>10,'time_in_force'=>'FOK']);ok($r['status']==='filled'&&$r['filled_quantity']===10,'FOK that fits fills completely');

// Limit IOC: fills what crosses, cancels the rest, keeps no reservation.
bookClear($db,$now);bookAt($db,$symbol,$P-100,$P,$now,10);
$r=$order($a,['side'=>'buy','quantity'=>25,'order_type'=>'limit','limit_price_cents'=>$P,'time_in_force'=>'IOC']);
ok($r['status']==='cancelled'&&$r['filled_quantity']===10&&$r['reason']==='partial_no_liquidity'&&$r['reserved_cash_cents']===0,'limit IOC cancels its remainder');
$r=$order($a,['side'=>'buy','quantity'=>5,'order_type'=>'limit','limit_price_cents'=>$P-300,'time_in_force'=>'IOC']);
ok($r['status']==='cancelled'&&$r['filled_quantity']===0&&$r['reason']==='no_liquidity','limit IOC that does not cross never rests');

// Market ROD: fills what the book has, the rest rests as a market order with cash reserved at limit-up.
bookClear($db,$now);bookAt($db,$symbol,$P-100,$P,$now,10);
$before=$cash($b);
$r=$order($b,['side'=>'buy','quantity'=>30,'time_in_force'=>'ROD']);$rod=$r['id'];
ok($r['status']==='pending'&&$r['filled_quantity']===10&&$r['order_type']==='market'&&$r['time_in_force']==='ROD','market ROD rests after a partial fill');
ok($r['reserved_cash_cents']===20*$hi+$fee(20*$hi)&&(int)$row($rod)['protect_price_cents']===$hi,'market ROD reserves the remainder at limit-up');
ok($cash($b)===$before-10*$P-$fee(10*$P),'the immediate part paid the book price');
ok(auditClean($db),'audit clean with a resting market order');
// The book shows only limit orders; the resting market order is not a price level.
ok(array_sum(array_column($game->snapshot(null,$now)['companies'][2]['book']['bids']??[],'quantity'))===10,'resting market order is not listed as a price level');
// A new ask trades with it first, at the best ask on the book (TWSE conversion reference), before any limit bid.
$r=$order($a,['side'=>'buy','quantity'=>4,'order_type'=>'limit','limit_price_cents'=>$P+50]);ok($r['status']==='pending','higher limit bid rests');$aBid=$r['id'];
// The maker quotes an ask that crosses both Bob's resting market bid and Alice's higher limit bid.
bookAt($db,$symbol,null,$P+30,$now,8);
$m=$row($rod);ok((int)$m['filled_quantity']===18&&$m['status']==='pending','the new ask filled the resting market order first');
ok((int)$row($aBid)['filled_quantity']===0,'the limit bid waited behind the market order');
$last=$db->query("SELECT price_cents FROM trade_fills WHERE buy_instruction_id=$rod ORDER BY id DESC LIMIT 1")->fetchColumn();
ok((int)$last===$P+50,'market order filled at the best bid on its side (TWSE conversion reference), never below the ask');
ok((int)$m['reserved_cash_cents']===12*$hi+$fee(12*$hi),'reservation shrinks with each fill');
ok(auditClean($db),'audit clean after filling a resting market order');
// A seller's limit order that arrives later trades with it at the best limit ask (here none, so at its own limit).
bookClear($db,$now);
$sold=$order($b,['side'=>'sell','quantity'=>5,'order_type'=>'limit','limit_price_cents'=>$P+60]);
ok($sold['status']==='pending','own sell does not trade with own resting market buy');
$game->cancelOrder($b,$sold['id'],$now);

// End of day: ROD orders lapse at the first tick of the next Taipei trading day and release their cash.
$next=new DateTimeImmutable('2026-11-17T16:00:01Z'); // 2026-11-18 00:00:01 Taipei
$expired=(new MarketSim\TradingEngine($db,$market))->expireDay($next);
$m=$row($rod);ok($expired>=2&&$m['status']==='cancelled'&&$m['reason']==='expired_end_of_day'&&(int)$m['reserved_cash_cents']===0,'market ROD expires at the end of the day');
ok($row($aBid)['status']==='cancelled'&&$row($aBid)['reason']==='expired_end_of_day','limit ROD expires at the end of the day');
ok((new MarketSim\TradingEngine($db,$market))->expireDay($next)===0,'expiry is idempotent');
ok(auditClean($db),'audit clean after expiry');

// Idempotency: the default time in force hashes like before; a different one is a different order.
bookClear($db,$now);bookAt($db,$symbol,$P-100,$P,$now,10);
$k='tif-same-key-01';$r1=$game->order($a,['symbol'=>$symbol,'side'=>'buy','quantity'=>1,'idempotency_key'=>$k],$now);
$r2=$game->order($a,['symbol'=>$symbol,'side'=>'buy','quantity'=>1,'time_in_force'=>'IOC','idempotency_key'=>$k],$now);ok($r1['instruction_id']===$r2['instruction_id'],'explicit default IOC replays the same order');
denied(fn()=>$game->order($a,['symbol'=>$symbol,'side'=>'buy','quantity'=>1,'time_in_force'=>'ROD','idempotency_key'=>$k],$now),'key_conflict');

// Preview reports the time in force and the reservation of a market ROD.
$api=new MarketSim\TradingEngine($db,$market);
$p=$api->preview($b,['symbol'=>$symbol,'side'=>'buy','quantity'=>20,'time_in_force'=>'ROD','idempotency_key'=>'tif-preview-01'],$now);
ok($p['normalized_order']['time_in_force']==='ROD'&&$p['expected_status']==='partially_filled_then_resting'&&$p['required_cash_cents']===9*$P+$fee(9*$P)+11*$hi+$fee(11*$hi),'preview of market ROD: the book part at its price, the rest at limit-up');
$p=$api->preview($b,['symbol'=>$symbol,'side'=>'buy','quantity'=>20,'idempotency_key'=>'tif-preview-02'],$now);
// One ask share went to the idempotency check above, so 9 remain.
ok($p['expected_status']==='partially_filled'&&$p['immediate_quantity']===9&&$p['required_cash_cents']===9*$P+$fee(9*$P),'preview of market IOC');
// Market ROD reserves only its remainder at limit-up (2026-12-06): an order that the old all-at-limit-up rule refused
// is accepted when the book part at its own price plus the remainder at limit-up fits the cash.
bookClear($db,$now);bookAt($db,$symbol,$P-100,$P,$now,300);
$carol=$player('tif_carol');$have=$cash($carol);
$N=array_sum(array_column($game->snapshot(null,$now)['companies'][2]['book']['asks']??[],'quantity'));
$need=function(int $q)use($N,$P,$hi,$fee){$f=min($q,$N);$r=$q-$f;return $f*$P+$fee($f*$P)+$r*$hi+$fee($r*$hi);};
$q=$N;while($need($q+1)<=$have)$q++;$old=intdiv($have,$hi);while($old*$hi+$fee($old*$hi)>$have)$old--;
ok($N>0&&$q>$N&&$q>$old,"fixture: $q shares fit the new rule, $old the old one, $N on the book");
denied(fn()=>$order($carol,['side'=>'buy','quantity'=>$q+1,'time_in_force'=>'ROD']),'insufficient_cash');
$pv=$api->preview($carol,['symbol'=>$symbol,'side'=>'buy','quantity'=>$q,'time_in_force'=>'ROD','idempotency_key'=>'tif-preview-03'],$now);
ok($pv['required_cash_cents']===$need($q)&&$pv['amount_basis']==='order_book_then_limit_up','preview requires the book part at its price and the rest at limit-up');
$r=$order($carol,['side'=>'buy','quantity'=>$q,'time_in_force'=>'ROD']);$m=$row($r['id']);
ok($m['status']==='pending'&&(int)$m['filled_quantity']===$N,'the order the old rule refused is accepted and fills the book');
ok((int)$m['reserved_cash_cents']===($q-$N)*$hi+$fee(($q-$N)*$hi),'only the remainder stays reserved at limit-up');
ok($cash($carol)===$have-$N*$P-$fee($N*$P)&&$cash($carol)>=(int)$m['reserved_cash_cents'],'the book part paid its price; the reservation fits the cash');
ok(auditClean($db),'audit clean after a remainder-only reservation');
// A later ask fills the resting remainder at or below limit-up; the reservation keeps the exact formula.
bookAt($db,$symbol,null,$P+30,$now,5);$m=$row($r['id']);
ok((int)$m['filled_quantity']===$N+5&&(int)$m['reserved_cash_cents']===($q-$N-5)*$hi+$fee(($q-$N-5)*$hi)&&auditClean($db),'later fills release the remainder reservation exactly');
$game->cancelOrder($carol,$r['id'],$now);ok((int)$row($r['id'])['reserved_cash_cents']===0,'cancel releases the remainder');
// Fully fillable: nothing rests and nothing stays reserved.
bookClear($db,$now);bookAt($db,$symbol,$P-100,$P,$now,300);
$r=$order($carol,['side'=>'buy','quantity'=>3,'time_in_force'=>'ROD']);$m=$row($r['instruction_id']??$r['id']);
ok($m['status']==='filled'&&(int)$m['reserved_cash_cents']===0&&auditClean($db),'a market ROD the book fills completely keeps no reservation');
echo "PASS: $checks time-in-force assertions\n";
