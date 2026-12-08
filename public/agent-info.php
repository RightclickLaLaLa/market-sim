<?php
declare(strict_types=1);
/* 公開的能力清單：Agent 第一次連線先讀這裡。 */
require dirname(__DIR__).'/src/game-bootstrap.php';
apiHeaders('public, max-age=60');
header('Link: '.MarketSim\AgentDiscovery::linkHeader());
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') { header('Allow: GET'); reply(405, ['error' => 'Use GET for public discovery.', 'code' => 'method_not_allowed']); }
reply(200, MarketSim\AgentDiscovery::manifest());
