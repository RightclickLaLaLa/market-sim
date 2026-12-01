<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/game-bootstrap.php';
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function respond(int $status, array $body): never {
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}

try {
    session_start(webSessionOptions());
    $legacyUser=isset($_SESSION['user_id'])?(new MarketSim\Users(gameDb()))->get((int)$_SESSION['user_id']):null;
    session_write_close();
    if(!$legacyUser||$legacyUser['is_demo']||$legacyUser['username']===null){respond(401,['error'=>'請先註冊個人帳號並登入。']);}
    $method = $_SERVER['REQUEST_METHOD'];
    if ($method === 'GET') {
        $state = eventStore()->snapshot(utcNow());
        if (isset($_GET['download'])) {
            header('Content-Disposition: attachment; filename="market-events.json"');
        }
        respond(200, $state);
    }
    if ($method !== 'POST') { header('Allow: GET, POST'); respond(405, ['error' => '僅支援 GET 與 POST。']); }
    session_start(webSessionOptions());
    $csrf = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    $expected = $_SESSION['csrf'] ?? '';
    session_write_close();
    if ($expected === '' || !hash_equals($expected, $csrf)) { respond(403, ['error' => '頁面驗證已失效，請重新整理後再試。']); }
    $type = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0]));
    if ($type !== 'application/json') { respond(415, ['error' => '請使用 JSON 格式。']); }
    $raw = file_get_contents('php://input', false, null, 0, 4097);
    if ($raw === false || strlen($raw) > 4096) { respond(413, ['error' => '請求內容過大。']); }
    try { $decoded = json_decode($raw, false, 16, JSON_THROW_ON_ERROR); }
    catch (JsonException $error) { respond(400, ['error' => 'JSON 格式不正確。']); }
    if (!$decoded instanceof stdClass) { respond(422, ['error' => '請提供 JSON 物件。']); }
    $input = (array)$decoded;
    if (array_diff(array_keys($input), ['scope', 'sentiment'])) { respond(422, ['error' => '含有不支援的欄位。']); }
    foreach (['scope', 'sentiment'] as $key) {
        if (isset($input[$key]) && !is_string($input[$key])) { respond(422, ['error' => '事件範圍與方向必須是文字。']); }
    }
    $event = eventStore()->generateNow(utcNow(), $input['scope'] ?? null, $input['sentiment'] ?? null);
    respond(201, ['event' => $event]);
} catch (InvalidArgumentException $error) {
    respond(422, ['error' => $error->getMessage()]);
} catch (Throwable $error) {
    error_log((string)$error);
    respond(500, ['error' => '事件資料無法讀寫，請檢查伺服器紀錄及 storage 權限。']);
}
