<?php
declare(strict_types=1);
// OAuth token endpoint: authorization code + PKCE -> access token (an API key). See src/OAuth.php.
require dirname(__DIR__).'/src/game-bootstrap.php';
ini_set('display_errors','0');
header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');header('Pragma: no-cache');header('X-Content-Type-Options: nosniff');
header('Access-Control-Allow-Origin: *');header('Access-Control-Allow-Headers: Content-Type');header('Access-Control-Allow-Methods: POST');
$reply=static function(int $status,array $body):never{http_response_code($status);echo json_encode($body,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);exit;};
if(($_SERVER['REQUEST_METHOD']??'')==='OPTIONS')$reply(204,[]);
if(($_SERVER['REQUEST_METHOD']??'')!=='POST'){header('Allow: POST');$reply(405,['error'=>'invalid_request','error_description'=>'Use POST.']);}
if(strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE']??'')[0]))!=='application/x-www-form-urlencoded')$reply(400,['error'=>'invalid_request','error_description'=>'Use application/x-www-form-urlencoded.']);
$origin=MarketSim\AgentPrompts::origin($_SERVER);
if(!str_starts_with($origin,'http'))$reply(400,['error'=>'invalid_request']);
$oauth=new MarketSim\OAuth(gameDb(),$origin);
try{$reply(200,$oauth->token($_POST,utcNow()));}
catch(MarketSim\OAuthError $e){$reply($e->status,['error'=>$e->error,'error_description'=>$e->getMessage()]);}
catch(Throwable){error_log('oauth token failure');$reply(500,['error'=>'server_error']);}
