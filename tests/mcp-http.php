<?php
declare(strict_types=1);
// MCP endpoint (public/mcp.php, src/AgentMcp.php) over real HTTP: the Streamable HTTP handshake, tool listing, a
// full trading round (start, quotes, preview, order, idempotent retry, lookup, cancel), the same results as the REST
// API, key scopes and audit, and protocol-level errors.
$config=require getenv('MARKET_DB_CONFIG');
if($config['database']!=='market_sim_test')throw new RuntimeException('Only market_sim_test is permitted.');
putenv('MARKET_DB_CONFIG='.realpath(getenv('MARKET_DB_CONFIG')));
require __DIR__.'/game.php';
use MarketSim\{AgentMcp,ApiKeys,MarketRules};
$db->exec("UPDATE competitions SET status='active',ends_at=NULL WHERE id=1");
// The HTTP server uses the wall clock: bring the market (quotes, worker heartbeat) to now.
$wallNow=utcNow();$game->tick($wallNow);$db->exec("UPDATE competitions SET worker_heartbeat_at=UTC_TIMESTAMP() WHERE id=1");
$user=$game->register('mcp_agent','mcp_agent','test-password',$wallNow);$game->join($user['id'],$wallNow);
$keys=new ApiKeys($db);
$trade=$keys->create($user['id'],'mcp trade','trade')['token'];$read=$keys->create($user['id'],'mcp read','read')['token'];
$port=random_int(23001,27000);
$server=proc_open([PHP_BINARY,'-S','127.0.0.1:'.$port,'-t',dirname(__DIR__).'/public'],[['pipe','r'],['file','NUL','a'],['file','NUL','a']],$pipes,dirname(__DIR__));
try{
for($i=0;$i<30;$i++){$s=@fsockopen('127.0.0.1',$port,$a,$b,.1);if($s){fclose($s);break;}usleep(100000);}
$http=static function(string $method,string $path,?string $body,array $headers=[])use($port):array{
    $h='';foreach($headers as $k=>$v)$h.="$k: $v\r\n";
    $ctx=stream_context_create(['http'=>['method'=>$method,'header'=>$h,'content'=>$body??'','ignore_errors'=>true,'timeout'=>10]]);
    $text=file_get_contents('http://127.0.0.1:'.$port.$path,false,$ctx);preg_match('/HTTP\/\S+ (\d+)/',$http_response_header[0],$m);
    return [(int)$m[1],$text===''?null:json_decode($text,true),$http_response_header];
};
$base=['Content-Type'=>'application/json','Accept'=>'application/json, text/event-stream','Authorization'=>"Bearer $read"];
$rpc=static function(string $method,array $params=[],?string $token=null,int|string|null $id=1,array $extra=[])use($http,$base):array{
    $msg=['jsonrpc'=>'2.0','method'=>$method]+($params?['params'=>$params]:[])+($id===null?[]:['id'=>$id]);
    return $http('POST','/mcp.php',json_encode($msg),($token?['Authorization'=>"Bearer $token"]:[])+$extra+$base);
};
$call=static function(string $tool,array $args,?string $token)use($rpc):array{
    [$code,$body]=$rpc('tools/call',['name'=>$tool,'arguments'=>(object)$args],$token);
    ok($code===200&&isset($body['result']['content'][0]['text']),"tools/call $tool answers");
    $r=$body['result'];ok(json_decode($r['content'][0]['text'],true)==$r['structuredContent'],"$tool text content equals structured content");
    return $r;
};

// Handshake: version negotiation, capabilities, instructions; the initialized notification gets 202 and no body.
[$code,$body]=$rpc('initialize',['protocolVersion'=>'2025-06-18','capabilities'=>new stdClass(),'clientInfo'=>['name'=>'test','version'=>'1']]);
ok($code===200&&$body['id']===1&&$body['result']['protocolVersion']==='2025-06-18'&&isset($body['result']['capabilities']['tools'])&&$body['result']['serverInfo']['name']==='tide-market','initialize negotiates the requested version');
ok(str_contains($body['result']['instructions'],'idempotency_key'),'server instructions explain retries');
[$code]=$rpc('initialize',['protocolVersion'=>'1999-01-01']);[,$b]=$rpc('initialize',['protocolVersion'=>'1999-01-01']);
ok($b['result']['protocolVersion']===AgentMcp::PROTOCOL_VERSIONS[0],'an unknown version gets the newest supported one');
[$code,$body]=$rpc('notifications/initialized',[],null,null,['MCP-Protocol-Version'=>'2025-06-18']);ok($code===202&&$body===null,'notification: 202, no body');
[$code,$body]=$rpc('ping');ok($code===200&&$body['result']===[],'ping');

// Tools: listed without a key; every schema is an object schema; read tools are marked read-only.
[$code,$body]=$rpc('tools/list');$tools=array_column($body['result']['tools'],null,'name');
ok($code===200&&count($tools)===18&&isset($tools['place_order'],$tools['get_market'],$tools['publish_market_event']),'18 tools listed');
ok(!array_filter($tools,fn($t)=>($t['inputSchema']['type']??null)!=='object'),'every input schema is an object');
ok($tools['get_market']['annotations']['readOnlyHint']===true&&$tools['preview_order']['annotations']['readOnlyHint']===true&&$tools['place_order']['annotations']['readOnlyHint']===false&&$tools['cancel_order']['annotations']['destructiveHint']===true,'annotations');
ok(!isset($tools['place_order']['inputSchema']['properties']['action'])&&$tools['place_order']['inputSchema']['required']===['symbol','side','quantity','idempotency_key'],'place_order schema comes from the OpenAPI OrderRequest without action');

// No key, or a revoked one: HTTP 401 pointing to the OAuth protected resource metadata (MCP authorization).
$www=fn(array $headers)=>implode("
",array_filter($headers,fn($v)=>stripos($v,'WWW-Authenticate:')===0));
[$code,$body,$headers]=$http('POST','/mcp.php',json_encode(['jsonrpc'=>'2.0','id'=>1,'method'=>'initialize','params'=>['protocolVersion'=>'2025-06-18']]),['Content-Type'=>'application/json']);
ok($code===401&&str_contains($www($headers),'resource_metadata="http://127.0.0.1:'.$port.'/.well-known/oauth-protected-resource/mcp.php"')&&!str_contains($www($headers),'invalid_token')&&$body['error']['code']===-32001,'no key: 401 with resource_metadata');
[$code,,$headers]=$http('POST','/mcp.php',json_encode(['jsonrpc'=>'2.0','id'=>1,'method'=>'ping']),['Content-Type'=>'application/json','Authorization'=>'Bearer mkt_'.str_repeat('0',64)]);
ok($code===401&&str_contains($www($headers),'error="invalid_token"'),'unknown key: 401 invalid_token');

// A trading round.
$start=$call('get_started',[],$trade);ok($start['isError']===false&&$start['structuredContent']['api_version']===MarketSim\AgentDiscovery::VERSION,'get_started');
$m=$call('get_market',[],$trade)['structuredContent'];ok(count($m['companies'])>1&&$m['clock']['rate']===1&&$m['worker_online']===true,'get_market: quotes, clock, worker');
$c=array_values(array_filter($m['companies'],fn($c)=>$c['symbol']!=='TIDE'&&$c['best_ask_cents']))[0];
$order=['symbol'=>$c['symbol'],'side'=>'buy','quantity'=>2,'order_type'=>'market','idempotency_key'=>'mcp-order-0001'];
$p=$call('preview_order',$order,$trade);ok($p['isError']===false&&$p['structuredContent']['preview']['valid']===true,'preview_order');
ok((int)$db->query('SELECT COUNT(*) FROM trade_instructions ti JOIN memberships m ON m.id=ti.membership_id WHERE m.user_id='.$user['id'])->fetchColumn()===0,'preview does not trade');
$o=$call('place_order',$order,$trade);$first=$o['structuredContent']['order'];
ok($o['isError']===false&&in_array($first['status']??'filled',['filled','partially_filled','pending'],true),'place_order');
$again=$call('place_order',$order,$trade)['structuredContent']['order'];
ok(($again['instruction_id']??null)===($first['instruction_id']??null)&&(int)$db->query('SELECT COUNT(*) FROM trade_instructions WHERE idempotency_key="mcp-order-0001"')->fetchColumn()===1,'same idempotency key: same instruction, no second trade');
$look=$call('get_instruction',['idempotency_key'=>'mcp-order-0001'],$trade)['structuredContent'];ok(($look['instruction']['id']??$look['instruction']['instruction_id']??null)!==null,'get_instruction by idempotency key');
$changed=$call('place_order',['quantity'=>3]+$order,$trade);ok($changed['isError']===true&&$changed['structuredContent']['code']==='key_conflict'&&$changed['structuredContent']['recovery_action']==='lookup_original_instruction','same key, other contents: key_conflict with recovery action');
// A resting limit order far below the market, then cancel it.
$low=MarketRules::floorTick($c['limit_down_cents']);
$rest=$call('place_order',['symbol'=>$c['symbol'],'side'=>'buy','quantity'=>1,'order_type'=>'limit','limit_price_cents'=>$low,'time_in_force'=>'ROD','idempotency_key'=>'mcp-rest-0001'],$trade)['structuredContent']['order'];
ok(($rest['status']??null)==='pending','resting ROD limit order');
$x=$call('cancel_order',['instruction_id'=>$rest['instruction_id']],$trade);ok($x['isError']===false&&$x['structuredContent']['instruction']['status']==='cancelled','cancel_order');

// Same answers as the REST API.
$rest=static fn(string $q,string $token)=>$http('GET','/agent-api.php?'.$q,null,['Authorization'=>"Bearer $token"])[1];
ok($call('get_portfolio',[],$read)['structuredContent']['portfolio']==$rest('resource=portfolio',$read)['portfolio'],'get_portfolio equals REST portfolio');
ok($call('list_instructions',[],$read)['structuredContent']==$rest('resource=instructions',$read),'list_instructions equals REST instructions');
$h=$call('get_price_history',['symbol'=>$c['symbol'],'range'=>'all','interval'=>'auto'],$read)['structuredContent'];
ok($h==$rest('resource=history&symbol='.$c['symbol'].'&range=all&interval=auto',$read),'get_price_history equals REST history');

// Scopes, validation, audit.
$r=$call('place_order',['idempotency_key'=>'mcp-read-0001']+$order,$read);ok($r['isError']===true&&$r['structuredContent']['code']==='insufficient_scope','read key cannot trade');
$r=$call('publish_market_event',['scope'=>'market','target_id'=>'all','sentiment'=>'positive','strength'=>'low','title'=>'測試消息標題','reason'=>'not allowed','duration_seconds'=>30,'idempotency_key'=>'mcp-event-0001'],$trade);
ok($r['isError']===true&&$r['structuredContent']['code']==='insufficient_scope','trade key cannot publish market events');
$r=$call('get_market',['symbol'=>'X'],$trade);ok($r['isError']===true&&$r['structuredContent']['code']==='invalid_argument','unknown read argument rejected');
$r=$call('place_order',['quantity'=>'2']+$order,$trade);ok($r['isError']===true,'string quantity rejected by the API validation');
$audit=$db->query("SELECT JSON_UNQUOTE(JSON_EXTRACT(meta,'$.resource')),COUNT(*) FROM audit_log WHERE category='agent' AND user_id={$user['id']} GROUP BY JSON_UNQUOTE(JSON_EXTRACT(meta,'$.resource'))")->fetchAll(PDO::FETCH_KEY_PAIR);
ok(($audit['order']??0)>=4&&($audit['preview_order']??0)===1&&($audit['cancel_order']??0)===1&&($audit['portfolio']??0)>=2,'MCP calls are in the agent audit log like REST calls');
ok(array_filter(MarketSim\IntegrityAudit::run($db))===[],'integrity audit clean');

// Protocol errors.
[$code,$body]=$rpc('tools/call',['name'=>'no_such_tool']);ok($code===200&&$body['error']['code']===-32602,'unknown tool: -32602');
[$code,$body]=$rpc('tools/call',['name'=>'get_market','arguments'=>[1,2]]);ok($body['error']['code']===-32602,'list arguments: -32602');
[$code,$body]=$rpc('resources/subscribe');ok($body['error']['code']===-32601,'unknown method: -32601');
[$code,$body]=$http('POST','/mcp.php','{not json',$base);ok($code===400&&$body['error']['code']===-32700,'parse error');
[$code,$body]=$http('POST','/mcp.php',json_encode(['jsonrpc'=>'1.0','id'=>1,'method'=>'ping']),$base);ok($body['error']['code']===-32600,'wrong jsonrpc version');
[$code,$body]=$http('POST','/mcp.php',json_encode([['jsonrpc'=>'2.0','id'=>'a','method'=>'ping'],['jsonrpc'=>'2.0','method'=>'notifications/initialized'],['jsonrpc'=>'2.0','id'=>'b','method'=>'tools/list']]),$base);
ok($code===200&&array_column($body,'id')===['a','b'],'batch: one reply per request, none for the notification');
[$code,,$headers]=$http('GET','/mcp.php',null,['Accept'=>'text/event-stream']);ok($code===405&&count(array_filter($headers,fn($v)=>strtolower($v)==='allow: post'))===1,'GET (SSE stream) not offered: 405');
[$code]=$http('POST','/mcp.php',json_encode(['jsonrpc'=>'2.0','id'=>1,'method'=>'ping']),['Content-Type'=>'text/plain','Authorization'=>"Bearer $read"]);ok($code===415,'non-JSON content type: 415');
[$code]=$rpc('ping',[],null,1,['MCP-Protocol-Version'=>'2020-01-01']);ok($code===400,'unsupported MCP-Protocol-Version header: 400');
[$code]=$rpc('ping',[],null,1,['Origin'=>'https://evil.example']);ok($code===403,'foreign Origin: 403');
[$code]=$rpc('ping',[],null,1,['Origin'=>'http://127.0.0.1:'.$port]);ok($code===200,'same Origin allowed');
echo "PASS: $checks MCP endpoint assertions\n";
}finally{proc_terminate($server);proc_close($server);}
