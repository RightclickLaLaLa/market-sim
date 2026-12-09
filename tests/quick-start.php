<?php
declare(strict_types=1);
// Name-only players, the sign-in log and show mode, on the isolated test database. Run after tests/game.php.
require_once __DIR__.'/common.php';
use MarketSim\{GameError,GameService,LoginLog,MarketInterventions,MarketRules,PriceModel,Users};
$db=testDb();
$n=0;$ok=function(bool $c,string $m) use(&$n): void {if(!$c)throw new RuntimeException('FAIL: '.$m);$n++;};
$deny=function(callable $f,string $tag) use($ok): void {try{$f();}catch(GameError $e){$ok($e->tag===$tag,"expected $tag, got {$e->tag}");return;}throw new RuntimeException("expected $tag");};
$game=gameService($db);$users=new Users($db);$log=new LoginLog($db);$now=utcNow();$t=fn(string $d)=>$now->modify($d)->format('Y-m-d H:i:s');
$was=$db->row('SELECT * FROM competitions WHERE id=1');$made=[];$name='小明'.random_int(100,99999);
try{
    $db->run("UPDATE competitions SET status='active',ends_at=NULL,starts_at=?,lively_until=NULL WHERE id=1",[$t('-1 hour')]);
    $a=$game->quickStart("  $name\n",$now);$again=$game->quickStart($name,$now);$pwName='密'.random_int(100,99999);$pw=$game->register($pwName,$pwName,'secret1234',$now);$b=$game->quickStart($pwName,$now);$c=$game->quickStart('',$now);$made=[$a['id'],$pw['id'],$b['id'],$c['id']];
    $ok($a['name']===$name&&$a['quick']&&$a['role']==='player','name is kept');$ok($again['id']===$a['id'],'same quick name logs back into the same account');$ok($b['id']!==$pw['id']&&$b['name']!==$pwName&&str_starts_with($b['name'],$pwName),'password account name gets a number');$ok((bool)preg_match('/^玩家\d{4}$/u',$c['name']),'an empty name is filled in');
    $s=$game->snapshot($a['id'],$now,true);$ok($s['portfolio']['cash_cents']===10000000&&$s['user']['quick'],'starts with 100,000');
    $mine=array_values(array_filter($s['leaderboard'],fn($r)=>$r['is_me']));$ok(count($mine)===1&&$mine[0]['joined_today']===true,'counts as joined today');
    foreach(['!','','password'] as $p)$deny(fn()=>$users->login($name,$p),'bad_login');
    $deny(fn()=>$game->quickStart(str_repeat('長',13),$now),'invalid_name');
    // Sign-in log: administrators only, newest first, no address.
    $log->record($a['id'],'quick','Mozilla/5.0 (iPhone; CPU iPhone OS 19_0)',$now);$deny(fn()=>$log->admin($a['id'],$now),'admin_required');
    $db->run("UPDATE users SET role='admin' WHERE id=?",[$b['id']]);$view=$log->admin($b['id'],$now);
    $ok($view['logins'][0]['name']===$name&&$view['logins'][0]['device']==='iPhone'&&$view['logins'][0]['kind']==='quick'&&$view['online']>=1&&$view['today']>=1,'log entry, online and today');
    $ok($log->admin($b['id'],$now->modify('+10 minutes'))['online']===0,'offline after a while');
    // Show mode: administrators only, starts with news at once, frequent news, ends by itself.
    $deny(fn()=>$game->setLively($a['id'],true,$now),'admin_required');$game->setLively($b['id'],true,$now);
    $comp=$db->row('SELECT * FROM competitions WHERE id=1');
    $ok(GameService::isLively($comp,$now)&&!GameService::isLively($comp,$now->modify('+'.PriceModel::LIVELY_MINUTES.' minutes')),'runs for its minutes');$ok($comp['next_event_at']===$t('+0 sec'),'news follows at once');
    $r=new Random\Randomizer(new Random\Engine\Mt19937(3));for($i=0;$i<200;$i++){$g=MarketRules::nextEventGap($r,true);$ok($g>=20&&$g<=45,'news every 20-45 seconds');}
    $ok($game->snapshot(null,$now,true)['competition']['lively_until']!==null,'visible in the snapshot');
    $ok($game->setLively($b['id'],false,$now)===null&&!GameService::isLively($db->row('SELECT * FROM competitions WHERE id=1'),$now),'can be ended');
}finally{
    $f=['status','starts_at','ends_at','next_event_at','lively_until'];$db->run('UPDATE competitions SET '.implode(',',array_map(fn($x)=>"$x=?",$f)).' WHERE id=1',array_map(fn($x)=>$was[$x],$f));
    foreach($made as $id){$m=$db->value("SELECT id FROM memberships WHERE user_id=$id");if($m)foreach(['cash_ledger','memberships'] as $table)try{$db->exec("DELETE FROM $table WHERE ".($table==='memberships'?'id':'membership_id')."=$m");}catch(PDOException){}
        $db->exec("UPDATE users SET role='player' WHERE id=$id");try{$db->exec("DELETE FROM users WHERE id=$id");}catch(PDOException){}}
    GameService::publicChanged($db);
}
echo "PASS: $n quick start, sign-in log and show mode assertions\n";
