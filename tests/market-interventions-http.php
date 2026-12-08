<?php
declare(strict_types=1);
require_once __DIR__.'/common.php';
$db=testDb();
$ids=[];try{
 MarketSim\Schema::migrate($db);$name='http_ev_'.bin2hex(random_bytes(5));$db->run("INSERT INTO users(name,username,password_hash,role) VALUES(?,?,'unused','admin')",[$name,$name]);$uid=(int)$db->lastInsertId();$ids[]=$uid;
 $keys=new MarketSim\ApiKeys($db);$event=$keys->create($uid,'events','market_events');$read=$keys->create($uid,'read','read');$trade=$keys->create($uid,'trade','trade');
 $db->exec("UPDATE competitions SET status='active',ends_at=NULL,starts_at=UTC_TIMESTAMP()-INTERVAL 1 HOUR,next_tick_at=UTC_TIMESTAMP()-INTERVAL 1 SECOND WHERE id=1");gameService($db)->tick(utcNow());
 $api=agentApi();
 foreach(['bootstrap','status','market','events','leaderboard','market_interventions','history&symbol=RCAI&range=all&interval=auto'] as $resource){[$status,$body]=$api('GET',$event['token'],null,'?resource='.$resource);ok($status===200,'event public resource '.$resource);if($resource==='bootstrap')ok($body['membership']===null&&$body['permissions']['market_events']&&!$body['permissions']['trade'],'separate bootstrap');}
 foreach(['portfolio','orders','instructions','instruction&idempotency_key=unknown-key'] as $resource)ok($api('GET',$event['token'],null,'?resource='.$resource)[0]===403,'event denies private '.$resource);
 foreach(['join','order','cancel_order','preview_order','admin_grant'] as $action)ok($api('POST',$event['token'],['action'=>$action])[0]===403,'event denies trade/funding '.$action);
 $input=['scope'=>'company','target_id'=>'RCAI','sentiment'=>'neutral','strength'=>'none','title'=>'HTTP neutral test notice','reason'=>'isolated HTTP reason','duration_seconds'=>15,'idempotency_key'=>'http-event-'.bin2hex(random_bytes(5))];
 foreach([$read,$trade] as $key)foreach(['preview_market_event','publish_market_event','cancel_market_event'] as $action)ok($api('POST',$key['token'],['action'=>$action]+$input)[0]===403,'ordinary scope denies '.$action);
 [$status,$body]=$api('POST',$event['token'],['action'=>'preview_market_event']+$input);ok($status===200&&$body['preview']['preview_only'],'HTTP preview');
 [$status,$body]=$api('POST',$event['token'],['action'=>'publish_market_event']+$input);ok($status===200&&isset($body['intervention']['event_id']),'HTTP publication');$id=$body['intervention']['event_id'];
 [$status,$body]=$api('POST',$event['token'],['action'=>'publish_market_event']+array_replace($input,['idempotency_key'=>'http-cooldown-'.bin2hex(random_bytes(5))]));ok($status===429&&$body['code']==='event_cooldown'&&$body['retryable']&&$body['recovery_action']==='wait_retry_after','event cooldown recovery');
 [$status,$body]=$api('POST',$event['token'],['action'=>'publish_market_event']+array_replace($input,['title'=>'Different HTTP notice']));ok($status===409&&$body['recovery_action']==='lookup_original_market_intervention','event conflict recovery');
 [$status,$body]=$api('GET',$event['token'],null,'?resource=market_interventions&idempotency_key='.$input['idempotency_key']);ok($status===200&&count($body['interventions'])===1&&$body['interventions'][0]['event_id']===$id,'HTTP recovery');
 [$status,$body]=$api('POST',$event['token'],['action'=>'cancel_market_event','event_id'=>$id,'reason'=>'HTTP termination reason']);ok($status===200&&$body['intervention']['status']==='cancelled','HTTP cancellation');
 $db->run("UPDATE users SET role='player' WHERE id=?",[$uid]);ok($api('GET',$event['token'],null,'?resource=market_interventions')[0]===403,'HTTP demotion');
 echo "PASS: $checks event HTTP authorization/lifecycle assertions\n";
}finally{deleteUsers($db,$ids);}
