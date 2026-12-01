<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/game-bootstrap.php';
$db=gameDb();if(!str_ends_with((string)$db->query('SELECT DATABASE()')->fetchColumn(),'_test'))throw new RuntimeException('Only test DB');
$ids=[];$server=null;$checks=0;
function httpEventCheck(bool $v,string $m):void{global $checks;if(!$v)throw new RuntimeException($m);$checks++;}
try{
 MarketSim\MarketInterventionMigration::migrate($db);$name='http_ev_'.bin2hex(random_bytes(5));$db->prepare("INSERT INTO users(name,username,password_hash,role) VALUES(?,?,'unused','admin')")->execute([$name,$name]);$uid=(int)$db->lastInsertId();$ids[]=$uid;
 $keys=new MarketSim\ApiKeys($db);$event=$keys->create($uid,'events','market_events');$read=$keys->create($uid,'read','read');$trade=$keys->create($uid,'trade','trade');
 $db->exec("UPDATE competitions SET status='active',ends_at=NULL,starts_at=UTC_TIMESTAMP()-INTERVAL 1 HOUR,next_tick_at=UTC_TIMESTAMP()-INTERVAL 1 SECOND WHERE id=1");gameService($db)->tick(utcNow());
 $port=random_int(19000,23000);$null=PHP_OS_FAMILY==='Windows'?'NUL':'/dev/null';$server=proc_open([PHP_BINARY,'-S','127.0.0.1:'.$port,'-t',dirname(__DIR__).'/public'],[['pipe','r'],['file',$null,'a'],['file',$null,'a']],$pipes,dirname(__DIR__));
 for($i=0;$i<30;$i++){$socket=@fsockopen('127.0.0.1',$port,$errno,$errstr,.1);if($socket){fclose($socket);break;}usleep(100000);}
 $request=function(string $method,string $query,string $token,?array $body=null)use($port):array{$ctx=stream_context_create(['http'=>['method'=>$method,'header'=>"Content-Type: application/json\r\nAuthorization: Bearer $token\r\n",'content'=>$body===null?'':json_encode($body),'ignore_errors'=>true,'timeout'=>5]]);$raw=file_get_contents("http://127.0.0.1:$port/agent-api.php$query",false,$ctx);preg_match('/^HTTP\/\S+ (\d+)/',$http_response_header[0],$m);return [(int)$m[1],json_decode($raw,true,512,JSON_THROW_ON_ERROR)];};
 foreach(['bootstrap','status','market','events','leaderboard','market_interventions','history&symbol=NOVA&range=all&interval=auto'] as $resource){[$status,$body]=$request('GET','?resource='.$resource,$event['token']);httpEventCheck($status===200,'event public resource '.$resource);if($resource==='bootstrap')httpEventCheck($body['membership']===null&&$body['permissions']['market_events']&&!$body['permissions']['trade'],'separate bootstrap');}
 foreach(['portfolio','orders','instructions','instruction&idempotency_key=unknown-key'] as $resource)httpEventCheck($request('GET','?resource='.$resource,$event['token'])[0]===403,'event denies private '.$resource);
 foreach(['join','order','cancel_order','preview_order','admin_grant'] as $action)httpEventCheck($request('POST','',$event['token'],['action'=>$action])[0]===403,'event denies trade/funding '.$action);
 $input=['scope'=>'company','target_id'=>'NOVA','sentiment'=>'neutral','strength'=>'none','title'=>'HTTP neutral test notice','reason'=>'isolated HTTP reason','duration_seconds'=>15,'idempotency_key'=>'http-event-'.bin2hex(random_bytes(5))];
 foreach([$read,$trade] as $key)foreach(['preview_market_event','publish_market_event','cancel_market_event'] as $action)httpEventCheck($request('POST','',$key['token'],['action'=>$action]+$input)[0]===403,'ordinary scope denies '.$action);
 [$status,$body]=$request('POST','',$event['token'],['action'=>'preview_market_event']+$input);httpEventCheck($status===200&&$body['preview']['preview_only'],'HTTP preview');
 [$status,$body]=$request('POST','',$event['token'],['action'=>'publish_market_event']+$input);httpEventCheck($status===200&&isset($body['intervention']['event_id']),'HTTP publication');$id=$body['intervention']['event_id'];
 [$status,$body]=$request('POST','',$event['token'],['action'=>'publish_market_event']+array_replace($input,['idempotency_key'=>'http-cooldown-'.bin2hex(random_bytes(5))]));httpEventCheck($status===429&&$body['code']==='event_cooldown'&&$body['retryable']&&$body['recovery_action']==='wait_retry_after','event cooldown recovery');
 [$status,$body]=$request('POST','',$event['token'],['action'=>'publish_market_event']+array_replace($input,['title'=>'Different HTTP notice']));httpEventCheck($status===409&&$body['recovery_action']==='lookup_original_market_intervention','event conflict recovery');
 [$status,$body]=$request('GET','?resource=market_interventions&idempotency_key='.$input['idempotency_key'],$event['token']);httpEventCheck($status===200&&count($body['interventions'])===1&&$body['interventions'][0]['event_id']===$id,'HTTP recovery');
 [$status,$body]=$request('POST','',$event['token'],['action'=>'cancel_market_event','event_id'=>$id,'reason'=>'HTTP termination reason']);httpEventCheck($status===200&&$body['intervention']['status']==='cancelled','HTTP cancellation');
 $db->prepare("UPDATE users SET role='player' WHERE id=?")->execute([$uid]);httpEventCheck($request('GET','?resource=market_interventions',$event['token'])[0]===403,'HTTP demotion');
 echo "PASS: $checks event HTTP authorization/lifecycle assertions\n";
}finally{
 if(is_resource($server)){proc_terminate($server);foreach($pipes as $p)fclose($p);proc_close($server);}
 foreach($ids as $uid){$q=$db->prepare('SELECT event_id FROM market_interventions WHERE actor_user_id=?');$q->execute([$uid]);$events=$q->fetchAll(PDO::FETCH_COLUMN);$db->prepare('DELETE FROM market_interventions WHERE actor_user_id=?')->execute([$uid]);foreach($events as $id){$db->prepare('DELETE FROM event_impacts WHERE event_id=?')->execute([$id]);$db->prepare('DELETE FROM game_events WHERE id=?')->execute([$id]);}$db->prepare('DELETE FROM agent_audit WHERE user_id=?')->execute([$uid]);$db->prepare('DELETE FROM api_keys WHERE user_id=?')->execute([$uid]);$db->prepare('DELETE FROM users WHERE id=?')->execute([$uid]);}
}
