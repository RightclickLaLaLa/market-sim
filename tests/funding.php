<?php
declare(strict_types=1);
require_once __DIR__.'/common.php';
$db=testDb();
MarketSim\Schema::migrate($db);
$ids=[];$mids=[];
$comp=$db->row('SELECT status,starts_at,ends_at FROM competitions WHERE id=1');
if(!$comp)throw new RuntimeException('Seed test competition before funding tests.');
$now=new DateTimeImmutable('2026-11-17T12:00:00Z');
try{
    $db->exec("UPDATE competitions SET status='active',starts_at='2026-11-17 00:00:00',ends_at='2026-11-18 00:00:00' WHERE id=1");
    $suffix=bin2hex(random_bytes(5));$q=$db->prepare('INSERT INTO users(name,username,password_hash,is_demo,role) VALUES(?,?,?,?,?)');
    foreach([['admin',0],['player',0],['admin',1],['player',0]] as $i=>[$role,$demo]){$q->execute(['Funding test','fund_'.$i.'_'.$suffix,'unusable-test-password',$demo,$role]);$ids[]=(int)$db->lastInsertId();}
    $runCli=static function(string $command,string $account):int {
        $process=proc_open([PHP_BINARY,dirname(__DIR__).'/bin/admin.php',$command,'--username='.$account],[['pipe','r'],['pipe','w'],['pipe','w']],$pipes);
        if(!is_resource($process))throw new RuntimeException('Cannot run admin CLI.');
        fclose($pipes[0]);foreach([1,2] as $index){stream_get_contents($pipes[$index]);fclose($pipes[$index]);}return proc_close($process);
    };
    $cliAccount='fund_3_'.$suffix;
    ok($runCli('promote',$cliAccount)===0,'CLI promotes explicit test account');
    ok($db->value('SELECT role FROM users WHERE id='.$ids[3])==='admin','CLI role persisted');
    ok($runCli('promote',$cliAccount)===0,'CLI promotion idempotent');
    ok($runCli('demote',$cliAccount)===0,'CLI demotes explicit test account');
    ok((int)$db->value("SELECT COUNT(*) FROM audit_log WHERE category='role' AND user_id=".$ids[3])===2,'role changes audited once');
    ok($runCli('promote','fund_2_'.$suffix)!==0,'CLI rejects demo account');
    foreach([$ids[0],$ids[1]] as $uid){$db->run('INSERT INTO memberships(competition_id,user_id,cash_cents,initial_cash_cents) VALUES(1,?,10000000,10000000)',[$uid]);$mids[]=(int)$db->lastInsertId();}
    $username='fund_1_'.$suffix;$service=new MarketSim\AdminFunding($db);
    denied(fn()=>$service->summary($ids[1],$now),'admin_required',403);
    denied(fn()=>$service->grant($ids[1],$username,100,'原因說明','funding-player-01',$now),'admin_required',403);
    denied(fn()=>$service->summary($ids[2],$now),'admin_required',403);
    denied(fn()=>$service->grant($ids[0],$username,99,'原因說明','funding-small-001',$now),'invalid_amount',422);
    denied(fn()=>$service->grant($ids[0],$username,10000001,'原因說明','funding-large-001',$now),'invalid_amount',422);
    denied(fn()=>$service->grant($ids[0],$username,100,'短','funding-reason-01',$now),'invalid_reason',422);
    denied(fn()=>$service->grant($ids[0],$username,100,'原因說明','bad',$now),'invalid_key',422);
    denied(fn()=>$service->grant($ids[0],'fund_3_'.$suffix,100,'原因說明','funding-nojoin-01',$now),'recipient_not_joined',409);
    $grant=$service->grant($ids[0],$username,10000,'教學補助','funding-success-01',$now);
    ok($grant['username']===$username&&$grant['amount_cents']===10000,'grant view');
    ok($service->grant($ids[0],strtoupper($username),10000,'教學補助','funding-success-01',$now)['id']===$grant['id'],'normalized username retry deduplicates');
    ok((int)$db->value('SELECT cash_cents FROM memberships WHERE id='.$mids[1])===10010000,'balance increment once');
    $ledger=$db->rows('SELECT * FROM cash_ledger WHERE grant_id='.(int)$grant['id']);
    ok(count($ledger)===1&&(int)$ledger[0]['delta_cents']===10000&&$ledger[0]['entry_type']==='admin_grant','single grant ledger row');
    denied(fn()=>$service->grant($ids[0],$username,20000,'教學補助','funding-success-01',$now),'key_conflict',409);
    $summary=$service->summary($ids[0],$now);$member=array_values(array_filter($summary['members'],fn($m)=>$m['user_id']===$ids[1]))[0];
    ok($member['grants_cents']===10000&&$member['initial_cash_cents']===10000000&&$member['equity_cents']===10010000,'summary capital and grant totals');
    ok(count(array_filter($summary['grants'],fn($g)=>$g['id']===$grant['id']))===1,'summary includes audit');
    $db->exec("UPDATE competitions SET status='closed' WHERE id=1");
    ok($service->grant($ids[0],$username,10000,'教學補助','funding-success-01',$now)['id']===$grant['id'],'retry after closure returns prior grant');
    denied(fn()=>$service->grant($ids[0],$username,100,'原因說明','funding-closed-01',$now),'competition_closed',409);
    $db->run("UPDATE users SET role='player' WHERE id=?",[$ids[0]]);
    denied(fn()=>$service->grant($ids[0],$username,10000,'教學補助','funding-success-01',$now),'admin_required',403);
    echo "PASS: $checks funding integration assertions\n";
}finally{
    foreach($mids as $mid){$db->run('DELETE FROM cash_ledger WHERE membership_id=?',[$mid]);$db->run('DELETE FROM admin_grants WHERE membership_id=?',[$mid]);$db->run('DELETE FROM memberships WHERE id=?',[$mid]);}
    deleteUsers($db,$ids);
    $db->run('UPDATE competitions SET status=?,starts_at=?,ends_at=? WHERE id=1',[$comp['status'],$comp['starts_at'],$comp['ends_at']]);
}
