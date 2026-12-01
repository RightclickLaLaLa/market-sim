<?php
declare(strict_types=1);
putenv('MARKET_DB_CONFIG='.realpath(getenv('MARKET_DB_CONFIG')));
require __DIR__.'/agent-onboarding.php';
$port=random_int(19000,23000);$server=proc_open([PHP_BINARY,'-S','127.0.0.1:'.$port,'-t',dirname(__DIR__).'/public'],[['pipe','r'],['file','NUL','a'],['file','NUL','a']],$pipes,dirname(__DIR__));
try{
for($i=0;$i<30;$i++){$s=@fsockopen('127.0.0.1',$port,$a,$b,.1);if($s){fclose($s);break;}usleep(100000);}
$token=$keys->create($user['id'],'http onboarding','trade')['token'];$read=$keys->create($user['id'],'http read','read')['token'];
$request=static function($path,$method='GET',$token=null,$body=null)use($port){$headers="Content-Type: application/json\r\n".($token?"Authorization: Bearer $token\r\n":'');$ctx=stream_context_create(['http'=>['method'=>$method,'header'=>$headers,'content'=>$body?json_encode($body):'','ignore_errors'=>true,'timeout'=>5]]);$text=file_get_contents('http://127.0.0.1:'.$port.$path,false,$ctx);preg_match('/HTTP\/\S+ (\d+)/',$http_response_header[0],$match);return [(int)$match[1],json_decode($text,true),$http_response_header];};
[$code,$body,$headers]=$request('/agent-api.php?resource=bootstrap','GET',$token);ok($code===200&&$body['api_version']===MarketSim\AgentDiscovery::VERSION,'HTTP bootstrap');ok(count(array_filter($headers,fn($v)=>str_starts_with(strtolower($v),'x-request-id:')))===1,'request ID');
[$code,$body,$headers]=$request('/agent-api.php');ok($code===401&&isset($body['links']['guide'])&&isset($body['retryable']),'401 discovery');
$i=array_replace($input,['action'=>'preview_order','idempotency_key'=>'http-preview-001']);[$code,$body]=$request('/agent-api.php','POST',$read,$i);ok($code===403,'read cannot preview');
// Market is stale in wall clock HTTP fixture: preview and order reject identically.
[$pc,$pb]=$request('/agent-api.php','POST',$token,$i);$i['action']='order';[$oc,$ob]=$request('/agent-api.php','POST',$token,$i);ok($pc===$oc&&$pb['code']===$ob['code'],'HTTP shared validation');
[$code,$body]=$request('/agent-api.php?resource=instruction&idempotency_key=preview-test-01','GET',$token);ok($code===200&&$body['instruction']['status']==='filled','HTTP instruction lookup');
[$code,$body]=$request('/game-api.php?resource=api_activity');ok($code===401,'activity login gate');
echo "PASS: $checks onboarding HTTP assertions\n";
}finally{proc_terminate($server);proc_close($server);}

