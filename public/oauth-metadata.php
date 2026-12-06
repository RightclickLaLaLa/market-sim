<?php
declare(strict_types=1);
// OAuth discovery documents for MCP clients. Apache maps /.well-known/oauth-protected-resource[/mcp.php] and
// /.well-known/oauth-authorization-server here (scripts/setup-apache.ps1); this file can also be requested directly.
require dirname(__DIR__).'/src/game-bootstrap.php';
ini_set('display_errors','0');
header('Content-Type: application/json; charset=utf-8');header('Cache-Control: public, max-age=300');
header('Access-Control-Allow-Origin: *');header('X-Content-Type-Options: nosniff');
$origin=MarketSim\AgentPrompts::origin($_SERVER);
if(!str_starts_with($origin,'http')){http_response_code(400);echo '{"error":"invalid_request"}';exit;}
$oauth=new MarketSim\OAuth(gameDb(),$origin);
$path=(string)parse_url($_SERVER['REQUEST_URI']??'',PHP_URL_PATH);
$which=$_GET['document']??(str_contains($path,'oauth-protected-resource')?'resource':'server');
echo json_encode($which==='resource'?$oauth->resourceMetadata():$oauth->serverMetadata(),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT);
