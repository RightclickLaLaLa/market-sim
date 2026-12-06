<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/game-bootstrap.php';
ini_set('display_errors','0');
header('Content-Type: application/json; charset=utf-8');
header('X-Request-ID: '.bin2hex(random_bytes(16)));
header('Link: '.MarketSim\AgentDiscovery::linkHeader());
header('Cache-Control: no-store');header('X-Content-Type-Options: nosniff');
// The handling itself (authentication, scopes, audit, errors) lives in AgentGateway, shared with the MCP endpoint.
$method=$_SERVER['REQUEST_METHOD']??'GET';
$raw=$method==='POST'?file_get_contents('php://input',false,null,0,MarketSim\AgentGateway::MAX_BODY+1):null;
[$status,$response,$headers]=MarketSim\AgentGateway::handle($method,$_GET,$raw===false?null:$raw,$_SERVER['HTTP_AUTHORIZATION']??$_SERVER['REDIRECT_HTTP_AUTHORIZATION']??'',$_SERVER['CONTENT_TYPE']??null);
foreach($headers as $name=>$value)header($name.': '.$value);
http_response_code($status);echo json_encode($response,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
