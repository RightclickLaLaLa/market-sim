<?php
declare(strict_types=1);
namespace MarketSim;

use PDO;
use Throwable;
use JsonException;
use stdClass;

/**
 * The agent API's request handling, shared by the REST endpoint (public/agent-api.php) and the MCP endpoint
 * (public/mcp.php, 2026-12-06). One code path means the same Bearer key authentication and rate window, the same
 * scope checks, the same audit record and the same error codes and recovery hints for both: MCP is only a different
 * envelope around the same calls.
 *
 * handle() never writes output; it returns [HTTP status, JSON body, extra headers].
 */
final class AgentGateway {
    public const READ_RESOURCES=['status','market','portfolio','orders','instructions','bootstrap','instruction','history','events','leaderboard','market_interventions'];
    public const EVENT_ACTIONS=['preview_market_event','publish_market_event','cancel_market_event'];
    public const ACTIONS=['join','order','cancel_order','preview_order',...self::EVENT_ACTIONS];
    public const MAX_BODY=8192;

    /**
     * @param string $method GET or POST
     * @param array $query GET parameters (resource and its filters)
     * @param ?string $raw POST body (JSON object, at most MAX_BODY bytes; longer input is refused)
     * @param string $authorization the Authorization header value
     * @param ?string $contentType the Content-Type header value
     * @return array{0:int,1:array,2:array<string,string>}
     */
    public static function handle(string $method,array $query,?string $raw,string $authorization,?string $contentType): array {
        $status=500;$response=[];$headers=[];$route='unknown';$orderId=null;$keys=null;$db=null;$key=null;$now=\utcNow();$wall=null;
        if($method==='GET'&&in_array($query['resource']??'status',self::READ_RESOURCES,true))$route=$query['resource']??'status';
        try {
            if(!preg_match('/^Bearer (mkt_[a-f0-9]{64})$/iD',$authorization,$match))throw new GameError('請提供 Bearer API 金鑰。','invalid_token',401);
            $db=\gameDb();$keys=new ApiKeys($db);$key=$keys->authenticate($match[1],$now);
            // Authentication may itself wait on a key lock; business validation uses a fresh anchor, in market time
            // (MarketClock). $wall keeps the wall clock for the audit log.
            $wall=\utcNow();$now=\marketNow($db);
            $game=\gameService($db);$market=fn()=>require dirname(__DIR__).'/config/market.php';
            if($method==='GET') {
                $resource=$query['resource']??'status';
                $fields=['status'=>['server_time','clock','worker_online','competition','user'],'market'=>['competition','companies','server_time','clock','worker_online','quote_batch_id','last_quote_at'],'portfolio'=>['membership','portfolio','server_time'],'orders'=>['orders'],'instructions'=>['instructions'],'bootstrap'=>[],'instruction'=>[],'history'=>[],'events'=>['events'],'leaderboard'=>['leaderboard'],'market_interventions'=>[]];
                if(!is_string($resource)||!isset($fields[$resource]))throw new GameError('未知的查詢項目。','invalid_resource');
                $route=$resource;
                if($key['scope']==='market_events'&&!in_array($resource,['status','market','bootstrap','history','events','leaderboard','market_interventions'],true))throw new GameError('市場事件金鑰無法讀取私人交易資料。','insufficient_scope',403);
                if($resource==='market_interventions'){$keys->requireMarketEvents($key);$filter=$query['idempotency_key']??null;if($filter!==null&&!is_string($filter))throw new GameError('請求識別碼格式不正確。','invalid_key');$response=['interventions'=>(new MarketInterventions($db,$market()))->listOwn($key['user_id'],$filter,$now)];$status=200;}
                elseif($resource==='bootstrap'){$response=AgentOnboarding::bootstrap($db,$key,$now);$status=200;}
                elseif($resource==='instruction'){$response=['instruction'=>(new TradingEngine($db,$market()))->lookup($key['user_id'],$query)];$status=200;}
                elseif($resource==='history'){$response=(new HistoryService($db))->query($query,$now);$status=200;}
                else{$snapshot=$game->snapshot($key['scope']==='market_events'?null:$key['user_id'],$now,false,true);
                if($snapshot['user']!==null)$snapshot['user']=array_intersect_key($snapshot['user'],array_flip(['id','name']));
                $response=array_intersect_key($snapshot,array_flip($fields[$resource]));$status=200;}
            } elseif($method==='POST') {
                if(strtolower(trim(explode(';',$contentType??'')[0]))!=='application/json')throw new GameError('請使用 application/json。','unsupported_media_type',415);
                if($raw===null||strlen($raw)>self::MAX_BODY)throw new GameError('請求內容過大。','payload_too_large',413);
                try{$body=json_decode($raw,false,16,JSON_THROW_ON_ERROR);}catch(JsonException){throw new GameError('JSON 格式不正確。','invalid_json',400);}
                if(!$body instanceof stdClass)throw new GameError('請提供 JSON 物件。','invalid_body');
                $data=(array)$body;$action=$data['action']??null;
                if($key['scope']==='market_events'&&!in_array($action,self::EVENT_ACTIONS,true))throw new GameError('市場事件金鑰無法交易或發放資金。','insufficient_scope',403);
                if(!in_array($action,self::ACTIONS,true))throw new GameError('未知的操作。','invalid_action');
                $route=$action;
                if(in_array($action,self::EVENT_ACTIONS,true)){
                    $keys->requireMarketEvents($key);$events=new MarketInterventions($db,$market());
                    if($action==='preview_market_event')$response=['ok'=>true,'preview'=>$events->preview($key['user_id'],$key['id'],$data,$now)];
                    elseif($action==='publish_market_event')$response=['ok'=>true,'intervention'=>$events->publish($key['user_id'],$key['id'],$data,$now)];
                    else{if(!is_string($data['event_id']??null)||!is_string($data['reason']??null)||array_diff(array_keys($data),['action','event_id','reason']))throw new GameError('請提供事件編號及終止原因。','invalid_event');$response=['ok'=>true,'intervention'=>$events->cancel($key['user_id'],$key['id'],$data['event_id'],$data['reason'],$now)];}
                    if($action!=='preview_market_event')GameService::publicChanged($db);
                }
                else{$keys->requireTrade($key);
                if($action==='join'){$game->join($key['user_id'],$now);$response=['ok'=>true];}
                elseif($action==='preview_order'){$response=['ok'=>true,'preview'=>(new TradingEngine($db,$market()))->preview($key['user_id'],$data,$now)];}
                elseif($action==='cancel_order'){
                    if(!is_int($data['instruction_id']??null)||$data['instruction_id']<1)throw new GameError('委託編號不正確。','invalid_instruction');
                    $instruction=$game->cancelOrder($key['user_id'],$data['instruction_id'],$now);
                    $orderId=$instruction['order_id']??null;$response=['ok'=>true,'instruction'=>$instruction];
                }
                else{$order=$game->order($key['user_id'],$data,$now,'api');$orderId=($order['status']??'filled')==='filled'?($order['order_id']??$order['id']??null):null;$response=['ok'=>true,'order'=>$order];}
                }
                $status=200;
            } else {$headers['Allow']='GET, POST';throw new GameError('僅支援 GET 與 POST。','method_not_allowed',405);}
        } catch(HistoryIntervalError $e) {
            $status=422;$response=['error'=>$e->getMessage(),'code'=>'interval_too_fine','suggested_interval'=>$e->suggestedInterval];
        } catch(GameError $e) {
            $status=$e->status;$response=['error'=>$e->getMessage(),'code'=>$e->tag];
            if($status===401)$headers['WWW-Authenticate']='Bearer';
            if($status===429)$headers['Retry-After']=(string)($e->tag==='event_cooldown'?30:($keys?->retryAfter??60));
        } catch(Throwable) {
            // Exception messages may contain request data; keep logs free of credentials.
            error_log('agent-api internal failure');$status=500;$response=['error'=>'服務暫時無法處理請求。','code'=>'server_error'];
        }
        if($db!==null&&$keys?->recognizedKey!==null){
            try{(new AgentAudit($db))->record($keys->recognizedKey,$route,in_array($method,['GET','POST','PUT','PATCH','DELETE','HEAD','OPTIONS'],true)?$method:'OTHER',$status,$orderId,$wall??$now);}
            catch(Throwable){error_log('agent-api audit write failed');$status=500;$response=['error'=>'服務暫時無法處理請求；請先查詢原操作，重試時使用相同識別碼。','code'=>'server_error'];}
        }
        if($status>=400){
            $code=$response['code']??'server_error';
            $eventRoute=($key['scope']??null)==='market_events'||in_array($route,['market_interventions',...self::EVENT_ACTIONS],true);
            $response['retryable']=in_array($code,['rate_limited','event_cooldown','stale_market','server_error'],true);
            $response['recovery_action']=match($code){'server_error'=>$eventRoute?'lookup_market_intervention_before_retry_same_key':'lookup_instruction_before_retry_same_key','rate_limited','event_cooldown'=>'wait_retry_after','stale_market'=>'wait_for_fresh_quote','invalid_token'=>'authorize_with_active_key','insufficient_scope'=>$eventRoute?'use_admin_authorized_market_events_key':'use_user_authorized_trade_key','key_conflict'=>$eventRoute?'lookup_original_market_intervention':'lookup_original_instruction',default=>'correct_request_or_refresh_state'};
            if($status===401)$response['links']=AgentDiscovery::links();
        }
        return [$status,$response,$headers];
    }
}
