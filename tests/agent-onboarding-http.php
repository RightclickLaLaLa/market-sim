<?php
declare(strict_types=1);
require __DIR__.'/agent-onboarding.php';
$site=webServer();$token=$keys->create($user['id'],'http onboarding','trade')['token'];$read=$keys->create($user['id'],'http read','read')['token'];
$request=fn(string $path,string $method='GET',?string $token=null,?array $body=null)=>http($method,$site.$path,$body,$token?['Authorization'=>"Bearer $token"]:[]);
[$code,$body,$headers]=$request('/agent-api.php?resource=bootstrap','GET',$token);ok($code===200&&$body['api_version']===MarketSim\AgentDiscovery::VERSION,'HTTP bootstrap');ok(isset($headers['x-request-id']),'request ID');
[$code,$body,$headers]=$request('/agent-api.php');ok($code===401&&isset($body['links']['guide'])&&isset($body['retryable']),'401 discovery');
$i=array_replace($input,['action'=>'preview_order','idempotency_key'=>'http-preview-001']);[$code,$body]=$request('/agent-api.php','POST',$read,$i);ok($code===403,'read cannot preview');
// Market is stale in wall clock HTTP fixture: preview and order reject identically.
[$pc,$pb]=$request('/agent-api.php','POST',$token,$i);$i['action']='order';[$oc,$ob]=$request('/agent-api.php','POST',$token,$i);ok($pc===$oc&&$pb['code']===$ob['code'],'HTTP shared validation');
[$code,$body]=$request('/agent-api.php?resource=instruction&idempotency_key=preview-test-01','GET',$token);ok($code===200&&$body['instruction']['status']==='filled','HTTP instruction lookup');
[$code,$body]=$request('/game-api.php?resource=api_activity');ok($code===401,'activity login gate');
echo "PASS: $checks onboarding HTTP assertions\n";
