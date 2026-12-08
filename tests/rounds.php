<?php
declare(strict_types=1);
// Rounds (everyone starts at 0%, the best return wins) and the line of a player's total, on the isolated test database.
require __DIR__.'/game.php';
use MarketSim\{EquityHistory,GameError,GameService,LoginLog,Rounds};
$db->exec('DELETE FROM game_rounds');$db->exec('DELETE FROM equity_points');
openMarket($db);
$deny=function(callable $f,string $tag): void {try{$f();}catch(GameError $e){ok($e->tag===$tag,"expected $tag, got {$e->tag}");return;}ok(false,"expected $tag");};
$now=new DateTimeImmutable('2026-11-17T00:00:00Z');$wall=utcNow();$suffix=random_int(1000,99999);$id=[];$rounds=new Rounds($db);
foreach(['ann','ben','cat','dan','eve'] as $n)$id[$n]=$game->quickStart($n.$suffix,$now)['id'];
$member=function(string $n) use(&$id,$db): int {return (int)$db->value('SELECT id FROM memberships WHERE user_id='.$id[$n]);};
$cash=fn(string $n,int $cents)=>$db->exec("UPDATE memberships SET cash_cents=cash_cents+($cents) WHERE id=".$member($n));
$seen=function(string $n,DateTimeImmutable $at) use(&$id,$db): void {(new LoginLog($db))->seen($id[$n],$at);};
$db->exec("UPDATE users SET role='admin' WHERE id=".$id['ann']);$db->exec('UPDATE users SET last_seen_at=NULL');
$view=fn(?int $viewer=null)=>$game->snapshot($viewer,$now,true)['round'];
$mine=fn(array $r)=>array_map(fn($x)=>[$x['place'],substr($x['name'],0,3),$x['profit_cents']],$r['standings']);

ok($view()===null,'no round, nothing to show');
$deny(fn()=>$game->setRound($id['ben'],5,$now,$wall),'admin_required');$deny(fn()=>$game->setRound($id['ann'],4,$now,$wall),'invalid_round');$deny(fn()=>$game->setRound($id['ann'],null,$now,$wall),'no_round');
// Earlier gains do not count: ben already made 5,000 when the round starts.
$cash('ben',500000);$game->setRound($id['ann'],5,$now,$wall);$deny(fn()=>$game->setRound($id['ann'],5,$now,$wall),'round_running');
$r=$view();ok($r['number']===1&&!$r['finished']&&$r['standings']===[]&&strtotime($r['ends_at'])-strtotime($r['starts_at'])===300,'a round of five minutes with everyone at 0%');
$comp=$db->row('SELECT * FROM competitions WHERE id=1');ok(GameService::isLively($comp,$now->modify('+299 seconds'))&&!GameService::isLively($comp,$now->modify('+300 seconds'))&&$comp['next_event_at']==='2026-11-17 00:00:00','show mode for as long, and news at once');
foreach(['ann','ben','cat','dan'] as $n)$seen($n,$wall);
$cash('ann',100000);$cash('ben',100000);$cash('cat',-20000);$cash('eve',900000); // dan does nothing, eve is not here
ok($mine($view())===[[1,'ann',100000],[2,'ben',100000],[3,'cat',-20000]],'best return on the starting total first; not those who stand still or are away');
ok(array_column($view($id['cat'])['standings'],'is_me')===[false,false,true]&&!isset($view()['standings'][0]['user_id']),'the viewer finds the own row, and no ids are public');
// A grant is not profit, and someone who joins late starts with what they were given.
$db->run("INSERT INTO admin_grants(membership_id,actor_user_id,amount_cents,reason,idempotency_key,request_hash,created_at) VALUES(?,?,?,?,?,?,?)",[$member('cat'),$id['ann'],700000,'test','round-'.$suffix,str_repeat('a',64),'2026-11-17 00:00:00']);$cash('cat',700000);
$id['fay']=$game->quickStart('fay'.$suffix,$now)['id'];$seen('fay',$wall);$cash('fay',300000);
ok($mine($view())===[[1,'fay',300000],[2,'ann',100000],[3,'ben',100000],[4,'cat',-20000]],'grants and late joiners');
// The ranks are written once, when the time is up, and stay as they were.
ok(!$rounds->settle($wall->modify('+299 seconds')),'not before the end');ok($rounds->settle($wall->modify('+300 seconds'))&&!$rounds->settle($wall->modify('+301 seconds')),'settled exactly once');
$cash('cat',99000000);$r=$view();ok($r['finished']&&$mine($r)[0]===[1,'fay',300000]&&count($r['standings'])===4,'what happens later changes nothing');
$people=$db->rows("SELECT m.id membership_id,u.id user_id,u.name FROM memberships m JOIN users u ON u.id=m.user_id");
ok($rounds->view($people,$wall->modify('+899 seconds'))!==null&&$rounds->view($people,$wall->modify('+901 seconds'))===null,'shown for ten more minutes');
// The next one starts at 0% again and can be ended early; close returns (<0.01% apart) never falsely tie.
$game->setRound($id['ann'],3,$now,$wall->modify('+302 seconds'));$r=$rounds->view($people,$wall->modify('+303 seconds'));ok($r['number']===2&&!$r['finished']&&$r['standings']===[],'second round');
$seen('ann',$wall->modify('+303 seconds'));$seen('ben',$wall->modify('+303 seconds'));
$cash('ann',12395);$cash('ben',11681);$r=$rounds->view($people,$wall->modify('+304 seconds'));
ok(array_map(fn($x)=>[$x['place'],substr($x['name'],0,3)],$r['standings'])===[[1,'ann'],[2,'ben']],'close returns do not falsely tie');
$cash('ann',-12395);$cash('ben',-11681);
$game->setRound($id['ann'],null,$now,$wall->modify('+310 seconds'));ok($rounds->settle($wall->modify('+310 seconds')),'ended early');

// Per-holding today P/L: a position held from before today uses today's reference price, not its original cost.
$sym=$db->value('SELECT symbol FROM companies ORDER BY symbol LIMIT 1');
$bid=(int)$db->value('SELECT MAX(id) FROM market_batches WHERE competition_id=1');
$price=(int)$db->value("SELECT price_cents FROM prices WHERE batch_id=$bid AND symbol=".$db->quote($sym));
$ref=(int)($db->value("SELECT ref_cents FROM daily_reference WHERE competition_id=1 AND symbol=".$db->quote($sym)." ORDER BY trade_date DESC LIMIT 1")?:$price);
$db->run('INSERT INTO positions(membership_id,symbol,quantity,cost_basis_cents) VALUES(?,?,10,?) ON DUPLICATE KEY UPDATE quantity=10,cost_basis_cents=?',[$member('ann'),$sym,10*($ref-500),10*($ref-500)]);
$pos=$game->snapshot($id['ann'],$now,true)['portfolio']['positions'][0];
ok($pos['day_pnl_cents']===10*($price-$ref)&&$pos['day_basis_cents']===10*$ref&&$pos['unrealized_cents']===10*($price-($ref-500)),'overnight holding today P/L uses reference price');
$db->run('DELETE FROM positions WHERE membership_id=? AND symbol=?',[$member('ann'),$sym]);

// A price pushed up in the last seconds of a round counts only as far as the recent average.
$db->run('INSERT INTO positions(membership_id,symbol,quantity,cost_basis_cents) VALUES(?,?,10,?)',[$member('ann'),$sym,10*$price]);
$game->setRound($id['ann'],5,$now,$wall->modify('+400 seconds'));$seen('ann',$wall->modify('+400 seconds'));
$db->run('INSERT INTO market_batches(competition_id,slot_at) SELECT 1,slot_at+INTERVAL 5 SECOND FROM market_batches WHERE id=?',[$bid]);$spike=(int)$db->lastInsertId();
$db->run('INSERT INTO prices(batch_id,symbol,price_cents,change_bps,noise_bps,event_bps) SELECT ?,symbol,IF(symbol=?,price_cents*2,price_cents),0,0,0 FROM prices WHERE batch_id=?',[$spike,$sym,$bid]);
$avg=(int)$db->value('SELECT ROUND(AVG(price_cents)) FROM prices WHERE symbol=? AND batch_id IN (SELECT id FROM (SELECT id FROM market_batches WHERE competition_id=1 ORDER BY slot_at DESC LIMIT '.Rounds::SETTLE_BATCHES.') b)',[$sym]);
$live=$rounds->view($people,$wall->modify('+401 seconds'))['standings'][0]['profit_cents'];
$rounds->settle($wall->modify('+700 seconds'));$final=$rounds->view($people,$wall->modify('+701 seconds'))['standings'][0]['profit_cents'];
ok($live===10*$price&&$avg<2*$price&&$final===10*($avg-$price),"a late spike settles at the recent average (live $live, final $final)");
$db->run('DELETE FROM prices WHERE batch_id=?',[$spike]);$db->run('DELETE FROM market_batches WHERE id=?',[$spike]);$db->run('DELETE FROM positions WHERE membership_id=? AND symbol=?',[$member('ann'),$sym]);

// The line of a player's total: every 15 seconds while they are here, every hour for everyone, only for themselves.
$h=new EquityHistory($db);$points=fn(string $n)=>(int)$db->value('SELECT COUNT(*) FROM equity_points WHERE membership_id='.$member($n));
$at=new DateTimeImmutable('2026-11-17T03:10:00Z');for($i=0;$i<61;$i++)$h->sample($at->modify("+$i seconds"),$wall);ok($points('ann')===5&&$points('eve')===0,'players on the site, every 15 seconds');
$h->sample(new DateTimeImmutable('2026-11-17T04:00:00Z'),$wall);ok($points('ann')===6&&$points('eve')===1,'everyone once an hour');
ok((int)$db->value("SELECT COUNT(*) FROM equity_points e JOIN memberships m ON m.id=e.membership_id JOIN users u ON u.id=m.user_id WHERE u.role='bot'")===0,'no bots');
$line=$h->read($id['ann'],'today',$at);ok(count($line['points'])===6&&$line['points'][0][0]===$at->getTimestamp()&&$line['points'][5][1]===10100000,'oldest first');
ok($h->read($id['ann'],'today',$at->modify('+1 day'))['points']===[]&&count($h->read($id['ann'],'all',$at->modify('+1 day'))['points'])===6,'today starts at midnight');$deny(fn()=>$h->read($id['ann'],'week',$at),'invalid_range');
$db->exec('DELETE FROM equity_points WHERE membership_id='.$member('dan'));$q=$db->prepare('INSERT INTO equity_points VALUES(?,?,?)');for($i=0;$i<1000;$i++)$q->execute([$member('dan'),$at->modify("+$i minutes")->format('Y-m-d H:i:s'),$i]);$line=$h->read($id['dan'],'all',$at)['points'];ok(count($line)<=EquityHistory::POINTS&&count($line)>150&&end($line)[1]===999,'a long line is thinned, the newest point stays');
$h->sample(new DateTimeImmutable('2026-11-21T00:00:00Z'),$wall);ok($points('dan')<25&&$points('dan')>10,'old points are thinned to the hour');
ok(in_array('ann'.$suffix,(new LoginLog($db))->present($wall)['players'],true)&&!in_array('eve'.$suffix,(new LoginLog($db))->present($wall)['players'],true),'who is here');
$db->exec("UPDATE competitions SET lively_until=NULL WHERE id=1");
echo "PASS: rounds and equity line\n";
