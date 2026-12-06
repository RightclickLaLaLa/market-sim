<?php
declare(strict_types=1);
// OAuth dynamic client registration (RFC 7591) for MCP clients. See src/OAuth.php.
require dirname(__DIR__).'/src/game-bootstrap.php';
ini_set('display_errors','0');
header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');header('X-Content-Type-Options: nosniff');
header('Access-Control-Allow-Origin: *');header('Access-Control-Allow-Headers: Content-Type');header('Access-Control-Allow-Methods: POST');
$reply=static function(int $status,array $body):never{http_response_code($status);echo json_encode($body,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);exit;};
if(($_SERVER['REQUEST_METHOD']??'')==='OPTIONS')$reply(204,[]);
if(($_SERVER['REQUEST_METHOD']??'')!=='POST'){header('Allow: POST');$reply(405,['error'=>'invalid_request','error_description'=>'Use POST.']);}
$origin=MarketSim\AgentPrompts::origin($_SERVER);
if(!str_starts_with($origin,'http'))$reply(400,['error'=>'invalid_request']);
$raw=file_get_contents('php://input',false,null,0,16385);
if($raw===false||strlen($raw)>16384)$reply(413,['error'=>'invalid_client_metadata','error_description'=>'Request too large.']);
$source=$_SERVER['REMOTE_ADDR']??'unknown';
if(in_array($source,['127.0.0.1','::1'],true)&&filter_var($_SERVER['HTTP_CF_CONNECTING_IP']??'',FILTER_VALIDATE_IP))$source=$_SERVER['HTTP_CF_CONNECTING_IP'];
$oauth=new MarketSim\OAuth(gameDb(),$origin);
try{
    $body=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
    $reply(201,$oauth->register($body,$source,utcNow()));
}catch(JsonException){$reply(400,['error'=>'invalid_client_metadata','error_description'=>'Invalid JSON.']);}
catch(MarketSim\OAuthError $e){$reply($e->status,['error'=>$e->error,'error_description'=>$e->getMessage()]);}
catch(Throwable){error_log('oauth register failure');$reply(500,['error'=>'server_error']);}
