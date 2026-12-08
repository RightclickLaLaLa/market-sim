<?php
declare(strict_types=1);
/* OAuth 說明文件：AI 工具從這裡知道去哪裡登記、授權、換金鑰。/.well-known/oauth-* 會對應到這個檔案（scripts/setup-apache.ps1）。 */
require dirname(__DIR__).'/src/game-bootstrap.php';
apiHeaders('public, max-age=300');
header('Access-Control-Allow-Origin: *');
$origin = MarketSim\AgentPrompts::origin($_SERVER);
if (!str_starts_with($origin, 'http')) reply(400, ['error' => 'invalid_request']);
$oauth = new MarketSim\OAuth(gameDb(), $origin);
$which = $_GET['document'] ?? (str_contains($_SERVER['REQUEST_URI'] ?? '', 'oauth-protected-resource') ? 'resource' : 'server');
reply(200, $which === 'resource' ? $oauth->resourceMetadata() : $oauth->serverMetadata());
