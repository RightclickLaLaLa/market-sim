<?php
declare(strict_types=1);
/* 給程式用的 API。驗證金鑰、權限、紀錄和錯誤處理都在 AgentGateway（src/Agent.php），和 mcp.php 共用。 */
require dirname(__DIR__).'/src/game-bootstrap.php';
use MarketSim\{AgentDiscovery, AgentGateway};
apiHeaders();
header('X-Request-ID: '.bin2hex(random_bytes(16)));
header('Link: '.AgentDiscovery::linkHeader());
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$body = $method === 'POST' ? (string)file_get_contents('php://input', false, null, 0, AgentGateway::MAX_BODY + 1) : null;
[$status, $response, $headers] = AgentGateway::handle($method, $_GET, $body, bearerHeader(), $_SERVER['CONTENT_TYPE'] ?? null);
foreach ($headers as $name => $value) header("$name: $value");
reply($status, $response);
