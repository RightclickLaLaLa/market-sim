<?php
declare(strict_types=1);
namespace MarketSim;

/**
 * Model Context Protocol server for the agent API (2026-12-06), served by public/mcp.php over the Streamable HTTP
 * transport. Any MCP client connects with the endpoint URL and the same Bearer API key as the REST API; nothing has
 * to be installed.
 *
 * It is an adapter only: every tool call becomes one AgentGateway call (a REST resource or action), so key scopes,
 * the rate window, the audit log, validation and error codes are exactly those of the REST API. Tool input schemas
 * are taken from agent-openapi.json, the single description of the API. A failed call is reported as a tool result
 * with isError (the agent sees the error code and recovery_action and can correct itself); JSON-RPC errors are kept
 * for protocol mistakes (unknown method or tool, malformed parameters).
 *
 * Stateless: no session, no server-to-client stream. Each POST carries one JSON-RPC message (or a batch, accepted for
 * 2025-03-26 clients) and gets one JSON reply.
 */
final class AgentMcp {
    /** Protocol revisions served, newest first. */
    public const PROTOCOL_VERSIONS=['2025-11-25','2025-06-18','2025-03-26'];
    public const SERVER_NAME='tide-market';

    /** Server-level guidance sent once at initialization. */
    public const INSTRUCTIONS=<<<'TXT'
Tide Market (潮汐市場) is a simulated Taiwan-style stock exchange for practicing trading. No real money is involved.
- Start with get_started: it returns your account, the market rules and what your key may do. Call join_competition once if it says you have not joined.
- Money is integer cents of TWD (NT$1 = 100). Quantities are whole shares. Use exact symbols from get_market.
- Before place_order, call preview_order with the same fields: it reports cost, fees, cash reserved and whether the order would be accepted, without trading.
- Every new order needs a new idempotency_key (8-64 letters, digits, _ or -). If a call fails or times out, retry with the SAME key and contents, or look the order up with get_instruction; never invent a new key for a retry.
- Limit prices must be on the tick grid and inside today's limit band (see get_market). Time in force: ROD rests until the end of the Taipei trading day, IOC fills what it can at once, FOK fills completely or not at all.
- The market may run on a sped-up clock (clock.rate in get_status / get_market); timestamps are market time.
- A failed tool call returns isError with a code, retryable and recovery_action: follow recovery_action.
TXT;

    /** Tool name => [kind, resource or action, title, description, annotations, schema source]. */
    private const TOOLS=[
        'get_started'=>['read','bootstrap','Get started','Your account, membership state, key scope, market rules and recommended next steps. Call this first.',null],
        'get_status'=>['read','status','Market status','Server time, market clock (rate), whether the quote worker is online, competition state and your user.',null],
        'get_market'=>['read','market','Market quotes','All listed companies with last price, best bid/ask and depth, daily reference and limit band, plus the latest quote batch.',null],
        'get_portfolio'=>['read','portfolio','Portfolio','Your cash, reserved cash, long and short positions, equity and return.',null],
        'list_orders'=>['read','orders','Executions','Your recent executions (fills), newest first.',null],
        'list_instructions'=>['read','instructions','Order instructions','Your recent order instructions with status (pending, partially filled, filled, cancelled), newest first.',null],
        'get_instruction'=>['read','instruction','Look up one order','Find one of your order instructions by instruction_id or by the idempotency_key you sent; use it after a failed or timed-out place_order before retrying.','lookup'],
        'get_price_history'=>['read','history','Price history','OHLC price history of one symbol between from and to (RFC3339), or range=all. interval is bucket seconds or auto.','history'],
        'get_events'=>['read','events','Market news','Recent and active market news events with the companies they affect.',null],
        'get_leaderboard'=>['read','leaderboard','Leaderboard','Players ranked by return on their invested capital.',null],
        'list_market_interventions'=>['read','market_interventions','My market events','Administrator market events published with your account (market_events key only). Optional idempotency_key filter.','interventions'],
        'join_competition'=>['write','join','Join the market','Join the running competition with the starting cash. Needed once before trading.','JoinRequest'],
        'preview_order'=>['write','preview_order','Preview an order','Check an order without trading: estimated amount, fees, cash to reserve and any rejection reason. Same fields as place_order.','PreviewRequest'],
        'place_order'=>['write','order','Place an order','Buy, sell, short or cover. Market or limit, time in force ROD/IOC/FOK. Repeating the same idempotency_key with the same contents returns the original result instead of trading twice.','OrderRequest'],
        'cancel_order'=>['write','cancel_order','Cancel an order','Cancel the unfilled part of one of your resting orders and release its reserved cash.','CancelRequest'],
        'preview_market_event'=>['write','preview_market_event','Preview a market event','Administrator only (market_events key): validate a news event and see its normalized effect without publishing.','MarketEventPreviewRequest'],
        'publish_market_event'=>['write','publish_market_event','Publish a market event','Administrator only (market_events key): publish a news event that moves prices of the target market, sector or company for its duration. Ask the key owner before publishing.','MarketEventPublishRequest'],
        'cancel_market_event'=>['write','cancel_market_event','Cancel a market event','Administrator only (market_events key): stop one of your own events; quotes and trades already made stay.','MarketEventCancelRequest'],
    ];

    private static ?array $schemas=null;

    /** tools/list result entries. */
    public static function tools(): array {
        $out=[];
        foreach(self::TOOLS as $name=>[$kind,$target,$title,$description,$source]){
            $readOnly=$kind==='read'||in_array($name,['preview_order','preview_market_event'],true);
            $out[]=['name'=>$name,'title'=>$title,'description'=>$description,'inputSchema'=>self::inputSchema($source),
                'annotations'=>['title'=>$title,'readOnlyHint'=>$readOnly,'destructiveHint'=>in_array($name,['cancel_order','cancel_market_event'],true),'idempotentHint'=>$readOnly||in_array($name,['join_competition','place_order','cancel_order','publish_market_event','cancel_market_event'],true),'openWorldHint'=>false]];
        }
        return $out;
    }

    /**
     * Handles one JSON-RPC message; returns the response, or null for a notification or a client response.
     * @param mixed $message decoded JSON
     */
    public static function dispatch(mixed $message,string $authorization): ?array {
        if(!is_array($message)||array_is_list($message)&&$message!==[])return self::error(null,-32600,'Invalid Request');
        $id=$message['id']??null;$hasId=array_key_exists('id',$message);
        if($hasId&&!(is_string($id)||is_int($id)))return self::error(null,-32600,'Invalid Request: id must be a string or integer');
        if(!isset($message['method'])){ // a response to a server request (none are sent) or garbage
            return $hasId&&(array_key_exists('result',$message)||array_key_exists('error',$message))?null:self::error($hasId?$id:null,-32600,'Invalid Request');
        }
        if(($message['jsonrpc']??null)!=='2.0'||!is_string($message['method']))return self::error($hasId?$id:null,-32600,'Invalid Request');
        $params=$message['params']??[];
        if(!is_array($params)||($params!==[]&&array_is_list($params)))return $hasId?self::error($id,-32602,'params must be an object'):null;
        if(!$hasId)return null; // notifications (initialized, cancelled, ...) need no reply
        return match($message['method']){
            'initialize'=>self::result($id,self::initialize($params)),
            'ping'=>self::result($id,new \stdClass()),
            'tools/list'=>self::result($id,['tools'=>self::tools()]),
            'tools/call'=>self::call($id,$params,$authorization),
            'resources/list'=>self::result($id,['resources'=>[]]),
            'resources/templates/list'=>self::result($id,['resourceTemplates'=>[]]),
            'prompts/list'=>self::result($id,['prompts'=>[]]),
            default=>self::error($id,-32601,'Method not found: '.$message['method']),
        };
    }

    private static function initialize(array $params): array {
        $asked=$params['protocolVersion']??null;
        return ['protocolVersion'=>in_array($asked,self::PROTOCOL_VERSIONS,true)?$asked:self::PROTOCOL_VERSIONS[0],
            'capabilities'=>['tools'=>['listChanged'=>false]],
            'serverInfo'=>['name'=>self::SERVER_NAME,'title'=>'潮汐市場 Tide Market','version'=>AgentDiscovery::VERSION],
            'instructions'=>self::INSTRUCTIONS];
    }

    private static function call(int|string $id,array $params,string $authorization): array {
        $name=$params['name']??null;$args=$params['arguments']??[];
        if(!is_string($name)||!isset(self::TOOLS[$name]))return self::error($id,-32602,'Unknown tool: '.(is_string($name)?$name:'(none)'));
        if(!is_array($args)||($args!==[]&&array_is_list($args)))return self::error($id,-32602,'arguments must be an object');
        [$kind,$target]=self::TOOLS[$name];
        if($kind==='read'){
            $allowed=array_keys((array)self::inputSchema(self::TOOLS[$name][4])['properties']);
            $unknown=array_diff(array_keys($args),$allowed);
            if($unknown)return self::result($id,self::toolResult(422,['error'=>'Unknown argument: '.implode(', ',$unknown),'code'=>'invalid_argument','retryable'=>false,'recovery_action'=>'correct_request_or_refresh_state']));
            $query=['resource'=>$target];
            foreach($args as $k=>$v){if(!is_scalar($v))return self::result($id,self::toolResult(422,['error'=>"Argument $k must be a string or number.",'code'=>'invalid_argument','retryable'=>false,'recovery_action'=>'correct_request_or_refresh_state']));$query[$k]=is_bool($v)?($v?'1':'0'):(string)$v;}
            [$status,$body]=AgentGateway::handle('GET',$query,null,$authorization,null);
        } else {
            if(array_key_exists('action',$args))unset($args['action']);
            $raw=json_encode(['action'=>$target]+$args,JSON_UNESCAPED_UNICODE|JSON_PRESERVE_ZERO_FRACTION);
            [$status,$body]=AgentGateway::handle('POST',[],$raw===false?'':$raw,$authorization,'application/json');
        }
        return self::result($id,self::toolResult($status,$body));
    }

    private static function toolResult(int $status,array $body): array {
        if($status>=400)$body=['http_status'=>$status]+$body;
        $structured=$body===[]?new \stdClass():$body;
        return ['content'=>[['type'=>'text','text'=>json_encode($structured,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)]],'structuredContent'=>$structured,'isError'=>$status>=400];
    }

    /** Input schema of a tool: an OpenAPI request schema without the action field, or one of the read filters. */
    private static function inputSchema(?string $source): array {
        $id=['type'=>'integer','minimum'=>1];$key=['type'=>'string','pattern'=>'^[A-Za-z0-9_-]{8,64}$'];
        return match($source){
            null=>['type'=>'object','properties'=>new \stdClass(),'additionalProperties'=>false],
            'lookup'=>['type'=>'object','properties'=>['instruction_id'=>$id+['description'=>'Instruction ID from place_order or list_instructions (not an execution ID).'],'idempotency_key'=>$key+['description'=>'The idempotency_key you sent with place_order.']],'additionalProperties'=>false,'description'=>'Give exactly one of instruction_id or idempotency_key.'],
            'history'=>['type'=>'object','required'=>['symbol'],'properties'=>['symbol'=>['type'=>'string','description'=>'Exact symbol from get_market.'],'from'=>['type'=>'string','format'=>'date-time','description'=>'RFC3339 start (inclusive), required unless range=all.'],'to'=>['type'=>'string','format'=>'date-time','description'=>'RFC3339 end (inclusive), required unless range=all.'],'range'=>['type'=>'string','enum'=>['all'],'description'=>'All available history instead of from/to.'],'interval'=>['type'=>'string','enum'=>['auto','5','30','60','300','900','3600','86400'],'default'=>'auto','description'=>'Bucket seconds aligned to Taipei midnight. More than 1200 buckets returns interval_too_fine with suggested_interval.']],'additionalProperties'=>false],
            'interventions'=>['type'=>'object','properties'=>['idempotency_key'=>$key+['description'=>'Only the event published with this key.']],'additionalProperties'=>false],
            default=>self::fromOpenApi($source),
        };
    }

    private static function fromOpenApi(string $schema): array {
        self::$schemas??=json_decode((string)file_get_contents(dirname(__DIR__).'/public/agent-openapi.json'),true,512,JSON_THROW_ON_ERROR)['components']['schemas'];
        $s=self::$schemas[$schema]??throw new \LogicException("Missing OpenAPI schema $schema");
        unset($s['properties']['action'],$s['allOf']);
        $s['required']=array_values(array_diff($s['required']??[],['action']));
        if(!$s['required'])unset($s['required']);
        foreach($s['properties'] as $k=>$p)if(isset($p['$ref'])){$ref=self::$schemas[substr($p['$ref'],strlen('#/components/schemas/'))];$s['properties'][$k]=$ref;}
        $s['type']='object';$s['additionalProperties']=false;
        if(!$s['properties'])$s['properties']=new \stdClass();
        return $s;
    }

    private static function result(int|string $id,array|object $result): array {return ['jsonrpc'=>'2.0','id'=>$id,'result'=>$result];}
    private static function error(int|string|null $id,int $code,string $message): array {return ['jsonrpc'=>'2.0','id'=>$id,'error'=>['code'=>$code,'message'=>$message]];}
}
