<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/game-bootstrap.php';
ini_set('display_errors','0');
header('Content-Type: application/json; charset=utf-8');
header('X-Request-ID: '.bin2hex(random_bytes(16)));
header('Link: '.MarketSim\AgentDiscovery::linkHeader());
header('Cache-Control: no-store');header('X-Content-Type-Options: nosniff');
$method=$_SERVER['REQUEST_METHOD']??'GET';$status=500;$response=[];$route='unknown';$orderId=null;$keys=null;$db=null;$now=utcNow();
if($method==='GET'&&in_array($_GET['resource']??'status',['status','market','portfolio','orders','instructions','bootstrap','instruction','history','events','leaderboard','market_interventions'],true))$route=$_GET['resource']??'status';
try {
    $authorization=$_SERVER['HTTP_AUTHORIZATION']??$_SERVER['REDIRECT_HTTP_AUTHORIZATION']??'';
    if(!preg_match('/^Bearer (mkt_[a-f0-9]{64})$/iD',$authorization,$match))throw new MarketSim\GameError('請提供 Bearer API 金鑰。','invalid_token',401);
    $db=gameDb();$keys=new MarketSim\ApiKeys($db);$key=$keys->authenticate($match[1],$now);
    // Authentication may itself wait on a key lock; business validation uses a fresh anchor, in market time
    // (MarketClock). $wall keeps the wall clock for the audit log.
    $wall=utcNow();$now=marketNow($db);
    $game=gameService($db);
    if($method==='GET') {
        $resource=$_GET['resource']??'status';
        $fields=['status'=>['server_time','clock','worker_online','competition','user'],'market'=>['competition','companies','server_time','clock','worker_online','quote_batch_id','last_quote_at'],'portfolio'=>['membership','portfolio','server_time'],'orders'=>['orders'],'instructions'=>['instructions'],'bootstrap'=>[],'instruction'=>[],'history'=>[],'events'=>['events'],'leaderboard'=>['leaderboard'],'market_interventions'=>[]];
        if(!is_string($resource)||!isset($fields[$resource]))throw new MarketSim\GameError('未知的查詢項目。','invalid_resource');
        $route=$resource;
        if($key['scope']==='market_events'&&!in_array($resource,['status','market','bootstrap','history','events','leaderboard','market_interventions'],true))throw new MarketSim\GameError('市場事件金鑰無法讀取私人交易資料。','insufficient_scope',403);
        if($resource==='market_interventions'){$keys->requireMarketEvents($key);$filter=$_GET['idempotency_key']??null;if($filter!==null&&!is_string($filter))throw new MarketSim\GameError('請求識別碼格式不正確。','invalid_key');$response=['interventions'=>(new MarketSim\MarketInterventions($db,require dirname(__DIR__).'/config/market.php'))->listOwn($key['user_id'],$filter,$now)];$status=200;}
        elseif($resource==='bootstrap'){$response=MarketSim\AgentOnboarding::bootstrap($db,$key,$now);$status=200;}
        elseif($resource==='instruction'){$response=['instruction'=>(new MarketSim\TradingEngine($db,require dirname(__DIR__).'/config/market.php'))->lookup($key['user_id'],$_GET)];$status=200;}
        elseif($resource==='history'){$response=(new MarketSim\HistoryService($db))->query($_GET,$now);$status=200;}
        else{$snapshot=$game->snapshot($key['scope']==='market_events'?null:$key['user_id'],$now,false,true);
        if($snapshot['user']!==null)$snapshot['user']=array_intersect_key($snapshot['user'],array_flip(['id','name']));
        $response=array_intersect_key($snapshot,array_flip($fields[$resource]));$status=200;}
    } elseif($method==='POST') {
        if(strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE']??'')[0]))!=='application/json')throw new MarketSim\GameError('請使用 application/json。','unsupported_media_type',415);
        $raw=file_get_contents('php://input',false,null,0,8193);
        if($raw===false||strlen($raw)>8192)throw new MarketSim\GameError('請求內容過大。','payload_too_large',413);
        try{$body=json_decode($raw,false,16,JSON_THROW_ON_ERROR);}catch(JsonException){throw new MarketSim\GameError('JSON 格式不正確。','invalid_json',400);}
        if(!$body instanceof stdClass)throw new MarketSim\GameError('請提供 JSON 物件。','invalid_body');
        $data=(array)$body;$action=$data['action']??null;
        $eventActions=['preview_market_event','publish_market_event','cancel_market_event'];
        if($key['scope']==='market_events'&&!in_array($action,$eventActions,true))throw new MarketSim\GameError('市場事件金鑰無法交易或發放資金。','insufficient_scope',403);
        if(!in_array($action,['join','order','cancel_order','preview_order',...$eventActions],true))throw new MarketSim\GameError('未知的操作。','invalid_action');
        $route=$action;
        if(in_array($action,$eventActions,true)){
            $keys->requireMarketEvents($key);$events=new MarketSim\MarketInterventions($db,require dirname(__DIR__).'/config/market.php');
            if($action!=='preview_market_event')register_shutdown_function(fn()=>MarketSim\GameService::publicChanged($db));
            if($action==='preview_market_event')$response=['ok'=>true,'preview'=>$events->preview($key['user_id'],$key['id'],$data,$now)];
            elseif($action==='publish_market_event')$response=['ok'=>true,'intervention'=>$events->publish($key['user_id'],$key['id'],$data,$now)];
            else{if(!is_string($data['event_id']??null)||!is_string($data['reason']??null)||array_diff(array_keys($data),['action','event_id','reason']))throw new MarketSim\GameError('請提供事件編號及終止原因。','invalid_event');$response=['ok'=>true,'intervention'=>$events->cancel($key['user_id'],$key['id'],$data['event_id'],$data['reason'],$now)];}
        }
        else{$keys->requireTrade($key);
        if($action==='join'){$game->join($key['user_id'],$now);$response=['ok'=>true];}
        elseif($action==='preview_order'){$response=['ok'=>true,'preview'=>(new MarketSim\TradingEngine($db,require dirname(__DIR__).'/config/market.php'))->preview($key['user_id'],$data,$now)];}
        elseif($action==='cancel_order'){
            if(!is_int($data['instruction_id']??null)||$data['instruction_id']<1)throw new MarketSim\GameError('委託編號不正確。','invalid_instruction');
            $instruction=$game->cancelOrder($key['user_id'],$data['instruction_id'],$now);
            $orderId=$instruction['order_id']??null;$response=['ok'=>true,'instruction'=>$instruction];
        }
        else{$order=$game->order($key['user_id'],$data,$now,'api');$orderId=($order['status']??'filled')==='filled'?($order['order_id']??$order['id']??null):null;$response=['ok'=>true,'order'=>$order];}
        }
        $status=200;
    } else {header('Allow: GET, POST');throw new MarketSim\GameError('僅支援 GET 與 POST。','method_not_allowed',405);}
} catch(MarketSim\HistoryIntervalError $e) {
    $status=422;$response=['error'=>$e->getMessage(),'code'=>'interval_too_fine','suggested_interval'=>$e->suggestedInterval];
} catch(MarketSim\GameError $e) {
    $status=$e->status;$response=['error'=>$e->getMessage(),'code'=>$e->tag];
    if($status===401)header('WWW-Authenticate: Bearer');
    if($status===429)header('Retry-After: '.($e->tag==='event_cooldown'?30:($keys?->retryAfter??60)));
} catch(Throwable) {
    // Exception messages may contain request data; keep logs free of credentials.
    error_log('agent-api internal failure');$status=500;$response=['error'=>'服務暫時無法處理請求。','code'=>'server_error'];
}
if($db!==null&&$keys?->recognizedKey!==null){
    try{(new MarketSim\AgentAudit($db))->record($keys->recognizedKey,$route,in_array($method,['GET','POST','PUT','PATCH','DELETE','HEAD','OPTIONS'],true)?$method:'OTHER',$status,$orderId,$wall??$now);}
    catch(Throwable){error_log('agent-api audit write failed');$status=500;$response=['error'=>'服務暫時無法處理請求；請先查詢原操作，重試時使用相同識別碼。','code'=>'server_error'];}
}
if($status>=400){
    $code=$response['code']??'server_error';
    $eventRoute=($key['scope']??null)==='market_events'||in_array($route,['market_interventions','preview_market_event','publish_market_event','cancel_market_event'],true);
    $response['retryable']=in_array($code,['rate_limited','event_cooldown','stale_market','server_error'],true);
    $response['recovery_action']=match($code){'server_error'=>$eventRoute?'lookup_market_intervention_before_retry_same_key':'lookup_instruction_before_retry_same_key','rate_limited','event_cooldown'=>'wait_retry_after','stale_market'=>'wait_for_fresh_quote','invalid_token'=>'authorize_with_active_key','insufficient_scope'=>$eventRoute?'use_admin_authorized_market_events_key':'use_user_authorized_trade_key','key_conflict'=>$eventRoute?'lookup_original_market_intervention':'lookup_original_instruction',default=>'correct_request_or_refresh_state'};
    if($status===401)$response['links']=MarketSim\AgentDiscovery::links();
}
http_response_code($status);echo json_encode($response,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
