<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/bootstrap.php';
header('Content-Type: application/json; charset=utf-8');header('X-Content-Type-Options: nosniff');header('Cache-Control: public, max-age=60');
header('Link: '.MarketSim\AgentDiscovery::linkHeader());
if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET'){http_response_code(405);header('Allow: GET');echo json_encode(['error'=>'Use GET for public discovery.','code'=>'method_not_allowed']);exit;}
echo json_encode(MarketSim\AgentDiscovery::manifest(),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
