<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/game-bootstrap.php';
if (!class_exists('MarketSim\\ApiKeys')) { fwrite(STDERR,"FAIL: agent API key service is not implemented\n"); exit(1); }
$db=gameDb();
if (!str_ends_with((string)$db->query('SELECT DATABASE()')->fetchColumn(),'_test')) throw new RuntimeException('Use an isolated _test database.');
MarketSim\Schema::migrate($db);
$checks=0;
function checkAgent(bool $value,string $label): void { global $checks; if(!$value)throw new RuntimeException('FAIL: '.$label);$checks++; }
function denyAgent(callable $call,string $tag,int $status): void {try{$call();}catch(MarketSim\GameError $e){checkAgent($e->tag===$tag&&$e->status===$status,$tag);return;}throw new RuntimeException('Expected '.$tag);}
$ids=[];
try {
    $suffix=bin2hex(random_bytes(6));
    $insert=$db->prepare('INSERT INTO users(name,email,password_hash,is_demo,username) VALUES(?,?,?,?,?)');
    foreach([[0,'agent-a-'.$suffix],[0,'agent-b-'.$suffix],[1,null],[0,null]] as $i=>[$demo,$student]) {$insert->execute(['Agent test','agent-'.$i.'-'.$suffix.'@example.invalid','unusable-test-password',$demo,$student]);$ids[]=(int)$db->lastInsertId();}
    $keys=new MarketSim\ApiKeys($db);$now=new DateTimeImmutable('2026-11-17T12:00:00Z');
    $read=$keys->create($ids[0],'read bot','read');$trade=$keys->create($ids[1],'trade bot','trade');
    checkAgent(preg_match('/^mkt_[a-f0-9]{64}$/D',$read['token'])===1,'cryptographic token format');
    $stored=$db->query('SELECT token_hash FROM api_keys WHERE id='.(int)$read['key']['id'])->fetchColumn();
    checkAgent($stored===hash('sha256',$read['token']),'only token hash persisted');
    checkAgent(!str_contains(json_encode($keys->list($ids[0])),$read['token'])&&!isset($read['key']['token_hash']),'safe key metadata');
    checkAgent(count($keys->list($ids[0]))===1,'user key isolation');
    denyAgent(fn()=>$keys->create($ids[2],'demo','read'),'registered_user_required',403);
    denyAgent(fn()=>$keys->create($ids[3],'unverified','trade'),'registered_user_required',403);
    denyAgent(fn()=>$keys->create($ids[0],'bad','admin'),'invalid_scope',422);
    denyAgent(fn()=>$keys->create($ids[0],str_repeat('x',61),'read'),'invalid_label',422);
    denyAgent(fn()=>$keys->authenticate('invalid',$now),'invalid_token',401);
    $identity=$keys->authenticate($read['token'],$now);
    checkAgent($identity['user_id']===$ids[0]&&!isset($identity['token_hash']),'authenticated owner and safe identity');
    denyAgent(fn()=>$keys->requireTrade($identity),'insufficient_scope',403);
    $keys->requireTrade($keys->authenticate($trade['token'],$now));
    for($i=1;$i<60;$i++)$keys->authenticate($read['token'],$now);
    denyAgent(fn()=>$keys->authenticate($read['token'],$now),'rate_limited',429);
    checkAgent($keys->retryAfter===60&&$keys->recognizedKey['id']===$read['key']['id'],'rate limit retry and recognized identity');
    checkAgent($keys->authenticate($trade['token'],$now)['user_id']===$ids[1],'rate limit isolated per key');
    $keys->authenticate($read['token'],$now->modify('+60 seconds'));
    denyAgent(fn()=>$keys->revoke($ids[1],$read['key']['id']),'key_not_found',404);
    $db->prepare('UPDATE api_keys SET rate_window_at=NULL,rate_count=0 WHERE user_id IN (?,?)')->execute([$ids[0],$ids[1]]);
    // Exercise the actual HTTP boundary with its own PHP process and inherited test configuration.
    $port=random_int(19000,23000);$server=proc_open([PHP_BINARY,'-S','127.0.0.1:'.$port,'-t',dirname(__DIR__).'/public'],[['pipe','r'],['pipe','w'],['pipe','w']],$pipes,dirname(__DIR__));
    if(!is_resource($server))throw new RuntimeException('Could not start HTTP test server.');
    try {
        for($attempt=0;$attempt<30;$attempt++){$socket=@fsockopen('127.0.0.1',$port,$errno,$errstr,0.1);if($socket){fclose($socket);break;}usleep(100000);}
        $request=static function(string $method,string $query,?string $token=null,?string $body=null) use ($port): array {
            $headers="Content-Type: application/json\r\n".($token===null?'':"Authorization: Bearer ".$token."\r\n");
            $context=stream_context_create(['http'=>['method'=>$method,'header'=>$headers,'content'=>$body??'','ignore_errors'=>true,'timeout'=>5]]);
            $raw=file_get_contents('http://127.0.0.1:'.$port.'/agent-api.php'.$query,false,$context);
            preg_match('/^HTTP\/\S+ (\d+)/',$http_response_header[0],$match);
            return [(int)$match[1],json_decode($raw,true,512,JSON_THROW_ON_ERROR),$http_response_header];
        };
        checkAgent($request('GET','?resource=status')[0]===401,'HTTP requires Bearer');
        checkAgent($request('GET','?token=mkt_'.str_repeat('0',64))[0]===401,'query token not accepted');
        foreach(['status','market','portfolio','orders','instructions','events','leaderboard'] as $resource){[$http,$result]=$request('GET','?resource='.$resource,$read['token']);checkAgent($http===200,'HTTP read '.$resource);if($resource==='status')checkAgent(array_keys($result['user'])===['id','name'],'status hides private identity');if($resource==='orders')checkAgent($result['orders']===[],'HTTP user order isolation');if($resource==='instructions')checkAgent($result['instructions']===[],'HTTP instruction ownership isolation');}
        [$http,$result]=$request('POST','',$read['token'],'{"action":"cancel_order","instruction_id":1}');
        [$historyHttp,$history]=$request('GET','?resource=history&symbol=RCAI&range=all&interval=auto',$read['token']);
        checkAgent($historyHttp===200&&is_array($history['points']??null)&&isset($history['interval_seconds']),'HTTP read bounded history');
        [$historyHttp,$history]=$request('GET','?resource=history&symbol%5B%5D=RCAI&range=all',$read['token']);
        checkAgent($historyHttp===422&&($history['code']??null)==='invalid_history','HTTP history rejects array parameter');
        checkAgent($http===403&&$result['code']==='insufficient_scope','HTTP read key cannot cancel');
        [$http,$result]=$request('POST','',$trade['token'],'{"action":"cancel_order","instruction_id":"1"}');
        checkAgent($http===422&&$result['code']==='invalid_instruction','HTTP cancel requires integer identifier');
        [$http,$result]=$request('POST','',$read['token'],'{"action":"join"}');
        checkAgent($http===403&&$result['code']==='insufficient_scope','HTTP read key cannot join');
        [$http,$result]=$request('POST','',$read['token'],'{"action":"order","symbol":"RCAI","side":"buy","quantity":1,"idempotency_key":"agent-http-read"}');
        checkAgent($http===403&&$result['code']==='insufficient_scope','HTTP read key cannot order');
        [$http,$result]=$request('POST','',$trade['token'],'{"action":"order","symbol":"INVALID","side":"buy","quantity":1,"idempotency_key":"agent-http-trade"}');
        checkAgent($http===422&&$result['code']==='invalid_symbol','HTTP trade uses game validation');
        [$http,$result]=$request('POST','',$trade['token'],'{');checkAgent($http===400&&$result['code']==='invalid_json','HTTP malformed JSON');
        $db->prepare('UPDATE api_keys SET rate_window_at=UTC_TIMESTAMP(),rate_count=60 WHERE id=?')->execute([$read['key']['id']]);
        [$http,$result,$headers]=$request('GET','?resource=status',$read['token']);
        checkAgent($http===429&&$result['code']==='rate_limited'&&(bool)preg_grep('/^Retry-After: [1-9][0-9]*$/i',$headers),'HTTP rate retry header');
    } finally {proc_terminate($server);foreach($pipes as $pipe)fclose($pipe);proc_close($server);}
    $keys->revoke($ids[0],$read['key']['id']);$keys->revoke($ids[0],$read['key']['id']);
    denyAgent(fn()=>$keys->authenticate($read['token'],$now),'invalid_token',401);
    $db->prepare('UPDATE users SET username=NULL WHERE id=?')->execute([$ids[1]]);
    denyAgent(fn()=>$keys->authenticate($trade['token'],$now),'invalid_token',401);
    (new MarketSim\AgentAudit($db))->record($identity,'portfolio','GET',200,null,$now);
    $audit=$db->query("SELECT meta, api_key_id FROM audit_log WHERE category='agent' AND api_key_id=".(int)$identity['id'].' ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    $meta=json_decode($audit['meta'],true);
    checkAgent(($meta['resource']??null)==='portfolio'&&(int)($meta['status_code']??0)===200&&!str_contains(json_encode($audit),$read['token']),'audit safe request metadata');
    echo "PASS: $checks agent integration assertions\n";
} finally {
    foreach($ids as $id){$db->prepare("DELETE FROM audit_log WHERE user_id=?")->execute([$id]);$db->prepare('DELETE FROM api_keys WHERE user_id=?')->execute([$id]);$db->prepare('DELETE FROM users WHERE id=?')->execute([$id]);}
}

