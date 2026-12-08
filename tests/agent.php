<?php
declare(strict_types=1);
require_once __DIR__.'/common.php';
$db=testDb();
MarketSim\Schema::migrate($db);
$ids=[];
try {
    $suffix=bin2hex(random_bytes(6));
    $insert=$db->prepare('INSERT INTO users(name,password_hash,is_demo,username) VALUES(?,?,?,?)');
    foreach([[0,'agent-a-'.$suffix],[0,'agent-b-'.$suffix],[1,null],[0,null]] as $i=>[$demo,$student]) {$insert->execute(['Agent test','unusable-test-password',$demo,$student]);$ids[]=(int)$db->lastInsertId();}
    $keys=new MarketSim\ApiKeys($db);$now=new DateTimeImmutable('2026-11-17T12:00:00Z');
    $read=$keys->create($ids[0],'read bot','read');$trade=$keys->create($ids[1],'trade bot','trade');
    ok(preg_match('/^mkt_[a-f0-9]{64}$/D',$read['token'])===1,'cryptographic token format');
    $stored=$db->value('SELECT token_hash FROM api_keys WHERE id='.(int)$read['key']['id']);
    ok($stored===hash('sha256',$read['token']),'only token hash persisted');
    ok(!str_contains(json_encode($keys->list($ids[0])),$read['token'])&&!isset($read['key']['token_hash']),'safe key metadata');
    ok(count($keys->list($ids[0]))===1,'user key isolation');
    denied(fn()=>$keys->create($ids[2],'demo','read'),'registered_user_required',403);
    denied(fn()=>$keys->create($ids[3],'unverified','trade'),'registered_user_required',403);
    denied(fn()=>$keys->create($ids[0],'bad','admin'),'invalid_scope',422);
    denied(fn()=>$keys->create($ids[0],str_repeat('x',61),'read'),'invalid_label',422);
    denied(fn()=>$keys->authenticate('invalid',$now),'invalid_token',401);
    $identity=$keys->authenticate($read['token'],$now);
    ok($identity['user_id']===$ids[0]&&!isset($identity['token_hash']),'authenticated owner and safe identity');
    denied(fn()=>$keys->requireTrade($identity),'insufficient_scope',403);
    $keys->requireTrade($keys->authenticate($trade['token'],$now));
    for($i=1;$i<60;$i++)$keys->authenticate($read['token'],$now);
    denied(fn()=>$keys->authenticate($read['token'],$now),'rate_limited',429);
    ok($keys->retryAfter===60&&$keys->recognizedKey['id']===$read['key']['id'],'rate limit retry and recognized identity');
    ok($keys->authenticate($trade['token'],$now)['user_id']===$ids[1],'rate limit isolated per key');
    $keys->authenticate($read['token'],$now->modify('+60 seconds'));
    denied(fn()=>$keys->revoke($ids[1],$read['key']['id']),'key_not_found',404);
    $db->run('UPDATE api_keys SET rate_window_at=NULL,rate_count=0 WHERE user_id IN (?,?)',[$ids[0],$ids[1]]);
    $api=agentApi();
    ok($api('GET',null,null,'?resource=status')[0]===401,'HTTP requires Bearer');
    ok($api('GET',null,null,'?token=mkt_'.str_repeat('0',64))[0]===401,'query token not accepted');
    foreach(['status','market','portfolio','orders','instructions','events','leaderboard'] as $resource){[$http,$result]=$api('GET',$read['token'],null,'?resource='.$resource);ok($http===200,'HTTP read '.$resource);if($resource==='status')ok(array_keys($result['user'])===['id','name'],'status hides private identity');if($resource==='orders')ok($result['orders']===[],'HTTP user order isolation');if($resource==='instructions')ok($result['instructions']===[],'HTTP instruction ownership isolation');}
    [$http,$result]=$api('POST',$read['token'],'{"action":"cancel_order","instruction_id":1}');
    [$historyHttp,$history]=$api('GET',$read['token'],null,'?resource=history&symbol=RCAI&range=all&interval=auto');
    ok($historyHttp===200&&is_array($history['points']??null)&&isset($history['interval_seconds']),'HTTP read bounded history');
    [$historyHttp,$history]=$api('GET',$read['token'],null,'?resource=history&symbol%5B%5D=RCAI&range=all');
    ok($historyHttp===422&&($history['code']??null)==='invalid_history','HTTP history rejects array parameter');
    ok($http===403&&$result['code']==='insufficient_scope','HTTP read key cannot cancel');
    [$http,$result]=$api('POST',$trade['token'],'{"action":"cancel_order","instruction_id":"1"}');
    ok($http===422&&$result['code']==='invalid_instruction','HTTP cancel requires integer identifier');
    [$http,$result]=$api('POST',$read['token'],'{"action":"join"}');
    ok($http===403&&$result['code']==='insufficient_scope','HTTP read key cannot join');
    [$http,$result]=$api('POST',$read['token'],'{"action":"order","symbol":"RCAI","side":"buy","quantity":1,"idempotency_key":"agent-http-read"}');
    ok($http===403&&$result['code']==='insufficient_scope','HTTP read key cannot order');
    [$http,$result]=$api('POST',$trade['token'],'{"action":"order","symbol":"INVALID","side":"buy","quantity":1,"idempotency_key":"agent-http-trade"}');
    ok($http===422&&$result['code']==='invalid_symbol','HTTP trade uses game validation');
    [$http,$result]=$api('POST',$trade['token'],'{');ok($http===400&&$result['code']==='invalid_json','HTTP malformed JSON');
    $db->run('UPDATE api_keys SET rate_window_at=UTC_TIMESTAMP(),rate_count=60 WHERE id=?',[$read['key']['id']]);
    [$http,$result,$headers]=$api('GET',$read['token'],null,'?resource=status');
    ok($http===429&&$result['code']==='rate_limited'&&(int)$headers['retry-after']>0,'HTTP rate retry header');
    $keys->revoke($ids[0],$read['key']['id']);$keys->revoke($ids[0],$read['key']['id']);
    denied(fn()=>$keys->authenticate($read['token'],$now),'invalid_token',401);
    $db->run('UPDATE users SET username=NULL WHERE id=?',[$ids[1]]);
    denied(fn()=>$keys->authenticate($trade['token'],$now),'invalid_token',401);
    (new MarketSim\AgentAudit($db))->record($identity,'portfolio','GET',200,null,$now);
    $audit=$db->row("SELECT meta, api_key_id FROM audit_log WHERE category='agent' AND api_key_id=".(int)$identity['id'].' ORDER BY id DESC LIMIT 1');
    $meta=json_decode($audit['meta'],true);
    ok(($meta['resource']??null)==='portfolio'&&(int)($meta['status_code']??0)===200&&!str_contains(json_encode($audit),$read['token']),'audit safe request metadata');
    echo "PASS: $checks agent integration assertions\n";
} finally {
    deleteUsers($db,$ids);
}

