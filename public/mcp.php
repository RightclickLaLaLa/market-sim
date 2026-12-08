<?php
declare(strict_types=1);
/* MCP 入口：讓 Claude 這類 AI 助理直接查行情和下單。每次請求是一則 JSON-RPC 訊息；工具清單和做法在 src/Agent.php 的 AgentMcp。 */
require dirname(__DIR__).'/src/game-bootstrap.php';
use MarketSim\{AgentDiscovery, AgentMcp, AgentPrompts, ApiKeys, OAuth};
apiHeaders();
header('Link: '.AgentDiscovery::linkHeader());
$fail = static fn(int $status, int $code, string $message): never => reply($status, ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => $code, 'message' => $message]]);

// 瀏覽器只准本站的網頁呼叫；一般程式不會送 Origin
$origin = $_SERVER['HTTP_ORIGIN'] ?? null;
if ($origin !== null && strtolower(preg_replace('#^https?://#i', '', $origin)) !== strtolower($_SERVER['HTTP_HOST'] ?? '')) $fail(403, -32600, 'Origin not allowed');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') { header('Allow: POST'); $fail(405, -32600, 'Use POST with a JSON-RPC message.'); }

// 沒有有效金鑰就回 401，並告訴 AI 工具去哪裡讓使用者登入授權
$authorization = bearerHeader();
$db = gameDb();
$token = preg_match('/^Bearer (\S+)$/iD', $authorization, $m) ? $m[1] : null;
if ($token === null || !(new ApiKeys($db))->isActive($token)) {
    $metadata = (new OAuth($db, AgentPrompts::origin($_SERVER)))->resourceMetadataUrl();
    header("WWW-Authenticate: Bearer resource_metadata=\"$metadata\", scope=\"".implode(' ', OAuth::SCOPES).'"'.($token === null ? '' : ', error="invalid_token", error_description="The key is unknown or revoked."'));
    $fail(401, -32001, $token === null ? 'Authorization required: connect with OAuth (see WWW-Authenticate) or send Authorization: Bearer <API key>.' : 'The key is unknown or revoked; authorize again.');
}

$version = $_SERVER['HTTP_MCP_PROTOCOL_VERSION'] ?? null;
if ($version !== null && !in_array($version, AgentMcp::PROTOCOL_VERSIONS, true)) $fail(400, -32600, 'Unsupported MCP-Protocol-Version; supported: '.implode(', ', AgentMcp::PROTOCOL_VERSIONS));
if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') $fail(415, -32600, 'Content-Type must be application/json.');
$raw = (string)file_get_contents('php://input', false, null, 0, 65537);
if (strlen($raw) > 65536) $fail(413, -32600, 'Request too large.');
$message = json_decode($raw, true, 64);
if (json_last_error()) $fail(400, -32700, 'Parse error');

$batch = is_array($message) && $message !== [] && array_is_list($message); // 舊版規格可以一次送好幾則
if ($batch && count($message) > 20) $fail(413, -32600, 'At most 20 messages per batch.');
$answers = array_values(array_filter(array_map(fn($one) => AgentMcp::dispatch($one, $authorization), $batch ? $message : [$message])));
$answers ? reply(200, $batch ? $answers : $answers[0]) : reply(202);
