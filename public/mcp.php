<?php
declare(strict_types=1);
// MCP endpoint (Streamable HTTP transport, stateless, JSON replies). Tools and their mapping to the agent API are in
// src/AgentMcp.php; authentication is the agent API's Bearer key, checked on each tool call.
require dirname(__DIR__).'/src/game-bootstrap.php';
use MarketSim\AgentMcp;
ini_set('display_errors','0');
header('Cache-Control: no-store');header('X-Content-Type-Options: nosniff');
header('Link: '.MarketSim\AgentDiscovery::linkHeader());
$reply=static function(int $status,?array $body=null):never{
    http_response_code($status);
    if($body!==null){header('Content-Type: application/json; charset=utf-8');echo json_encode($body,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);}
    exit;
};
$rpcError=static fn(int $code,string $message)=>['jsonrpc'=>'2.0','id'=>null,'error'=>['code'=>$code,'message'=>$message]];
$method=$_SERVER['REQUEST_METHOD']??'GET';
// Only same-origin browser pages may call (DNS-rebinding protection); non-browser clients send no Origin.
$origin=$_SERVER['HTTP_ORIGIN']??null;
if($origin!==null&&strtolower((string)parse_url($origin,PHP_URL_HOST).(parse_url($origin,PHP_URL_PORT)?':'.parse_url($origin,PHP_URL_PORT):''))!==strtolower($_SERVER['HTTP_HOST']??''))$reply(403,$rpcError(-32600,'Origin not allowed'));
// No server-initiated stream and no sessions: GET (SSE) and DELETE (session end) are not offered.
if($method!=='POST'){header('Allow: POST');$reply(405,$rpcError(-32600,'Use POST with a JSON-RPC message.'));}
// Authorization (MCP authorization spec): without a live key, answer 401 and point to the protected resource
// metadata, so a client given only this URL can discover the OAuth server and let the person sign in.
$authorization=$_SERVER['HTTP_AUTHORIZATION']??$_SERVER['REDIRECT_HTTP_AUTHORIZATION']??'';
$siteOrigin=MarketSim\AgentPrompts::origin($_SERVER);
$token=preg_match('/^Bearer (\S+)$/iD',$authorization,$m)?$m[1]:null;
if($token===null||!(new MarketSim\ApiKeys(gameDb()))->isActive($token)){
    header('WWW-Authenticate: Bearer resource_metadata="'.(new MarketSim\OAuth(gameDb(),$siteOrigin))->resourceMetadataUrl().'", scope="'.implode(' ',MarketSim\OAuth::SCOPES).'"'.($token===null?'':', error="invalid_token", error_description="The key is unknown or revoked."'));
    $reply(401,$rpcError(-32001,$token===null?'Authorization required: connect with OAuth (see WWW-Authenticate) or send Authorization: Bearer <API key>.':'The key is unknown or revoked; authorize again.'));
}
$version=$_SERVER['HTTP_MCP_PROTOCOL_VERSION']??null;
if($version!==null&&!in_array($version,AgentMcp::PROTOCOL_VERSIONS,true))$reply(400,$rpcError(-32600,'Unsupported MCP-Protocol-Version; supported: '.implode(', ',AgentMcp::PROTOCOL_VERSIONS)));
if(strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE']??'')[0]))!=='application/json')$reply(415,$rpcError(-32600,'Content-Type must be application/json.'));
$raw=file_get_contents('php://input',false,null,0,65537);
if($raw===false||strlen($raw)>65536)$reply(413,$rpcError(-32600,'Request too large.'));
try{$message=json_decode($raw,true,64,JSON_THROW_ON_ERROR);}catch(JsonException){$reply(400,$rpcError(-32700,'Parse error'));}
if(is_array($message)&&array_is_list($message)&&$message!==[]){ // batch (2025-03-26)
    if(count($message)>20)$reply(413,$rpcError(-32600,'At most 20 messages per batch.'));
    $out=array_values(array_filter(array_map(fn($m)=>AgentMcp::dispatch($m,$authorization),$message)));
    $out?$reply(200,$out):$reply(202);
}
$response=AgentMcp::dispatch($message,$authorization);
$response===null?$reply(202):$reply(200,$response);
