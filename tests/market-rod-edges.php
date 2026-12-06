<?php
declare(strict_types=1);
// Edge cases of the market ROD reservation (2026-12-06): the part the book fills at once is reserved at the book's
// prices, only the remainder at today's limit-up. Exact cash boundaries, several price levels, an empty book, other
// reservations, the player's own asks, shorts, replays, fee rounding against resting market orders, and bounds.
$config=require getenv('MARKET_DB_CONFIG');
if($config['database']!=='market_sim_test')throw new RuntimeException('Only market_sim_test is permitted.');
require __DIR__.'/game.php';
require_once __DIR__.'/book-fixture.php';
use MarketSim\{MarketRules,TradingEngine};
$db->exec("UPDATE competitions SET status='active',ends_at=NULL,last_tick_at='2026-11-17 00:00:00',next_tick_at='2026-11-18 00:00:00',next_event_at='2026-11-18 00:00:00' WHERE id=1");
$now=new DateTimeImmutable('2026-11-17T00:00:00Z');$market=require dirname(__DIR__).'/config/market.php';
$c=$game->snapshot(null,$now)['companies'][3];$symbol=$c['symbol'];$P=$c['reference_cents'];[$lo,$hi]=MarketRules::band($P);$T=MarketRules::tick($P);
$other=$game->snapshot(null,$now)['companies'][4]['symbol'];
$fee=fn(int $a)=>MarketRules::fee($a);
$val=fn(string $sql)=>$db->query($sql)->fetchColumn();
$n=0;$player=fn(string $name)=>$game->register($name,$name,'test-password',$now)['id'];
$mid=fn(int $uid)=>(int)$val("SELECT id FROM memberships WHERE competition_id=1 AND user_id=$uid");
$cash=fn(int $uid)=>(int)$val('SELECT cash_cents FROM memberships WHERE user_id='.$uid);
$row=fn(int $id)=>$db->query('SELECT * FROM trade_instructions WHERE id='.$id)->fetch(PDO::FETCH_ASSOC);
$key=function()use(&$n){return 'edge-'.str_pad((string)++$n,4,'0',STR_PAD_LEFT);};
$order=fn(int $uid,array $o)=>$game->order($uid,$o+['symbol'=>$symbol,'idempotency_key'=>$key()],$now);
$rod=fn(int $uid,int $q,string $side='buy')=>$order($uid,['side'=>$side,'quantity'=>$q,'time_in_force'=>'ROD']);
$id=fn(array $r)=>(int)($r['instruction_id']??$r['id']);
$free=fn(int $uid)=>$game->snapshot($uid,$now)['portfolio']['available_cash_cents'];
// Sets a test player's cash to an exact amount, with the matching ledger row so the audit stays clean.
$setCash=function(int $uid,int $target)use($db,$mid,$cash){$m=$mid($uid);$d=$target-$cash($uid);
    $db->exec("UPDATE memberships SET cash_cents=$target WHERE id=$m");
    $db->exec("INSERT INTO cash_ledger(membership_id,delta_cents,balance_after_cents,entry_type) VALUES($m,$d,$target,'initial')");};
// The house maker quotes several levels (price => quantity) on one symbol.
$ladder=function(array $asks,array $bids=[])use($db,$symbol,$now,$market){
    $db->beginTransaction();
    $db->query('SELECT id FROM competitions WHERE id=1 FOR UPDATE')->fetchAll();
    $mm=(int)$db->query("SELECT m.id FROM market_bots b JOIN memberships m ON m.user_id=b.user_id AND m.competition_id=1 WHERE b.kind='market_maker'")->fetchColumn();
    $batch=(int)$db->query('SELECT id FROM market_batches WHERE competition_id=1 ORDER BY slot_at DESC LIMIT 1')->fetchColumn();
    (new TradingEngine($db,$market))->requote($mm,$symbol,['buy'=>array_map(null,array_keys($bids),array_values($bids)),'sell'=>array_map(null,array_keys($asks),array_values($asks))],$batch,$now);
    $db->commit();};
// What the server must reserve for a market ROD buy of $q against ask levels (one maker order per level).
$need=function(array $asks,int $q)use($hi,$fee){$left=$q;$t=0;foreach($asks as $p=>$qty){$k=min($left,$qty);$t+=$k*$p+$fee($k*$p);$left-=$k;}return $t+$left*$hi+$fee($left*$hi);};
$maxFor=function(array $asks,int $cash)use($need){$q=0;while($need($asks,$q+1)<=$cash)$q++;return $q;};

// 1. Several levels, cash set exactly to the requirement: the order fits to the cent, one share more does not.
bookClear($db,$now);$asks=[$P=>10,$P+$T=>10,$P+2*$T=>10];$ladder($asks);
$a=$player('edge_alice');$q=35;$setCash($a,$need($asks,$q));
denied(fn()=>$rod($a,$q+1),'insufficient_cash');
$r=$rod($a,$q);$m=$row($id($r));
ok($m['status']==='pending'&&(int)$m['filled_quantity']===30,'exact cash: walks three levels and rests the remainder');
ok((int)$m['reserved_cash_cents']===5*$hi+$fee(5*$hi)&&$cash($a)===(int)$m['reserved_cash_cents'],'exact cash: the remainder reservation uses all that is left');
ok($free($a)===0,'exact cash: nothing free afterwards');
ok(auditClean($db),'audit clean after an exact-cash order');
$game->cancelOrder($a,$id($r),$now);ok($free($a)===$cash($a),'cancel frees the remainder');

// 2. Empty book: everything rests, so everything is reserved at limit-up (the old rule, unchanged).
bookClear($db,$now);$b=$player('edge_bob');$q=$maxFor([],$cash($b));
ok($q>0&&$q*$hi+$fee($q*$hi)<=$cash($b),'empty book: max is the limit-up count');
denied(fn()=>$rod($b,$q+1),'insufficient_cash');
$r=$rod($b,$q);$m=$row($id($r));
ok($m['status']==='pending'&&(int)$m['filled_quantity']===0&&(int)$m['reserved_cash_cents']===$q*$hi+$fee($q*$hi),'empty book: rests whole, reserved at limit-up');
$game->cancelOrder($b,$id($r),$now);

// 3. Other reservations count: a resting limit buy on another symbol leaves less free cash for the ROD order.
bookClear($db,$now);$asks=[$P=>20];$ladder($asks);
$cc=$player('edge_carol');$oc=$game->snapshot(null,$now)['companies'][4];$ol=MarketRules::floorTick((int)($oc['reference_cents']*0.95));
$lim=$game->order($cc,['symbol'=>$other,'side'=>'buy','quantity'=>300,'order_type'=>'limit','limit_price_cents'=>$ol,'idempotency_key'=>$key()],$now);
ok($lim['status']==='pending','a limit buy on another symbol rests');
$freeCash=$free($cc);ok($freeCash===$cash($cc)-300*$ol-$fee(300*$ol),'free cash excludes the other reservation');
$q=$maxFor($asks,$freeCash);denied(fn()=>$rod($cc,$q+1),'insufficient_cash');
$r=$rod($cc,$q);ok($row($id($r))['status']==='pending'&&$free($cc)>=0,'max against free cash is accepted with another order resting');
ok(auditClean($db),'audit clean with two resting orders');
$game->cancelOrder($cc,$id($r),$now);$game->cancelOrder($cc,$id($lim),$now);

// 4. The player's own ask is skipped (no self-trade): the book part is priced from other sellers only.
bookClear($db,$now);$ladder([$P=>50]);$d=$player('edge_dave');$rod($d,40);
ok((int)$val("SELECT quantity FROM positions WHERE membership_id=".$mid($d)." AND symbol='$symbol'")===40,'dave owns 40 shares');
bookClear($db,$now);$own=$order($d,['side'=>'sell','quantity'=>40,'order_type'=>'limit','limit_price_cents'=>$P-$T]);
ok($own['status']==='pending','dave rests an ask below the maker');
$asks=[$P+$T=>10];$ladder($asks);
$q=$maxFor($asks,$free($d));$r=$rod($d,$q);$m=$row($id($r));
ok((int)$m['filled_quantity']===10&&(int)$row($id($own))['filled_quantity']===0,'own ask is not traded against');
ok((int)$m['reserved_cash_cents']===($q-10)*$hi+$fee(($q-10)*$hi)&&$free($d)>=0,'reservation ignores the own ask');
ok(auditClean($db),'audit clean with an own ask on the book');
$game->cancelOrder($d,$id($r),$now);$game->cancelOrder($d,$id($own),$now);

// 5. Short ROD: the bid side fills at once, the remainder is reserved at limit-up as collateral.
bookClear($db,$now);$ladder([],[$P=>8,$P-$T=>7]);$e=$player('edge_erin');$before=$cash($e);
$r=$rod($e,25,'short');$m=$row($id($r));
ok($m['status']==='pending'&&(int)$m['filled_quantity']===15,'short ROD fills the bids and rests');
ok((int)$m['reserved_cash_cents']===10*$hi+$fee(10*$hi),'short remainder reserved at limit-up');
$sold=8*$P+7*($P-$T);ok($cash($e)===$before-$sold-$fee(8*$P)-$fee(7*($P-$T)),'short collateral equals the sale amount plus fees');
ok(auditClean($db),'audit clean with a resting short');
$game->cancelOrder($e,$id($r),$now);ok($free($e)===$cash($e),'short cancel frees the reservation');

// 6. Replay: the same key returns the same instruction and reserves nothing twice.
bookClear($db,$now);$ladder([$P=>5]);$f=$player('edge_fay');
$o=['symbol'=>$symbol,'side'=>'buy','quantity'=>12,'time_in_force'=>'ROD','idempotency_key'=>'edge-replay-1'];
$r1=$game->order($f,$o,$now);$c1=$cash($f);$r2=$game->order($f,$o,$now);
ok($id($r1)===$id($r2)&&$cash($f)===$c1&&(int)$val("SELECT COUNT(*) FROM trade_instructions WHERE idempotency_key='edge-replay-1'")===1,'replayed market ROD is the same order');
ok($free($f)===$c1-7*$hi-$fee(7*$hi),'replay does not reserve twice');
$game->cancelOrder($f,$id($r1),$now);

// 7. Fee rounding: resting market sells are one aggregated row in the walk but separate fills, and each fill's fee rounds
// up, so the fills can cost a few cents more than the walk. With no spare cash the remainder is cancelled
// (insufficient_cash) instead of leaving a short reservation; with the spare cents it rests at the exact formula.
bookClear($db,$now);$ladder([$P=>20]);
$sellers=[];foreach(range(1,5) as $i){$s=$player("edge_seller$i");$rod($s,1);$sellers[]=$s;}
bookClear($db,$now);
foreach($sellers as $s){$x=$rod($s,1,'sell');ok($row($id($x))['status']==='pending','resting market sell '.$s);}
$px=(int)$val("SELECT price_cents FROM trade_fills WHERE symbol='$symbol' ORDER BY id DESC LIMIT 1");
$extra=5*$fee($px)-$fee(5*$px);ok($extra>0,"fixture: per-fill fees exceed the aggregated fee by $extra cents at $px");
$walkCost=5*$px+$fee(5*$px);$rest=3;$exact=$walkCost+$rest*$hi+$fee($rest*$hi);
$g1=$player('edge_gus');$setCash($g1,$exact);
$r=$rod($g1,5+$rest);$m=$row($id($r));
ok((int)$m['filled_quantity']===5&&$m['status']==='cancelled'&&$m['reason']==='insufficient_cash'&&(int)$m['reserved_cash_cents']===0,'remainder cancelled when the fills cost more than the walk and no cash is spare');
ok($cash($g1)===$exact-5*$px-5*$fee($px),'the filled part is paid at the fill prices and fees');
ok(auditClean($db),'audit clean after the cancelled remainder');
$more=[];bookClear($db,$now);$ladder([$P=>20]);foreach(range(6,10) as $i){$s=$player("edge_seller$i");$rod($s,1);$more[]=$s;}
bookClear($db,$now);foreach($more as $s)$rod($s,1,'sell');
$g2=$player('edge_gwen');$setCash($g2,$exact+$extra);
$r=$rod($g2,5+$rest);$m=$row($id($r));
ok($m['status']==='pending'&&(int)$m['filled_quantity']===5&&(int)$m['reserved_cash_cents']===$rest*$hi+$fee($rest*$hi),'with the spare cents the remainder rests at the exact formula');
ok($cash($g2)===(int)$m['reserved_cash_cents'],'nothing left over');
ok(auditClean($db),'audit clean after the topped-up reservation');
$game->cancelOrder($g2,$id($r),$now);

// 8. Book at limit-up: the walk and the remainder cost the same per share.
bookClear($db,$now);$ladder([$hi=>4]);$h=$player('edge_hal');$q=$maxFor([$hi=>4],$cash($h));
$r=$rod($h,$q);ok((int)$row($id($r))['filled_quantity']===4&&$free($h)>=0,'ask at limit-up: max accepted');
$game->cancelOrder($h,$id($r),$now);

// 9. Bounds: quantity 0, a fraction and above 1,000,000 are refused before anything is reserved.
foreach([0,1000001] as $bad)denied(fn()=>$rod($h,$bad),'invalid_quantity');
denied(fn()=>$order($h,['side'=>'buy','quantity'=>1.5,'time_in_force'=>'ROD']),'invalid_quantity');
ok($free($h)===$cash($h),'refused orders reserve nothing');

// 10. Expiry: the next Taipei day cancels a resting remainder and releases it.
bookClear($db,$now);$ladder([$P=>3]);$r=$rod($h,9);
(new TradingEngine($db,$market))->expireDay(new DateTimeImmutable('2026-11-17T16:00:01Z'));
$m=$row($id($r));ok($m['status']==='cancelled'&&$m['reason']==='expired_end_of_day'&&(int)$m['reserved_cash_cents']===0&&$free($h)===$cash($h),'remainder expires and is released');
ok(auditClean($db),'audit clean at the end');
echo "PASS: $checks market ROD edge assertions\n";
