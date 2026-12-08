<?php
declare(strict_types=1);
/* 玩家上傳的大頭貼：GET ?id= 顯示圖片，POST 上傳（要登入）。圖片存在資料庫。 */
require dirname(__DIR__).'/src/game-bootstrap.php';
use MarketSim\{Avatars, GameError};

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $image = is_string($_GET['id'] ?? null) ? (new Avatars(gameDb()))->readByToken($_GET['id']) : null;
    apiHeaders($image ? 'public, max-age=31536000, immutable' : 'no-store'); // 換圖就換網址，所以可以一直快取
    if (!$image) reply(404);
    header('Content-Type: '.$image['mime']);
    header("Content-Security-Policy: default-src 'none'; sandbox");
    exit($image['bytes']);
}
apiHeaders();
try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Allow: GET, POST'); reply(405, ['error' => '只支援 GET 和 POST。']); }
    session_start(webSessionOptions());
    checkCsrf();
    $db = gameDb();
    $user = sessionUser($db) ?? throw new GameError('先按「開始玩」或登入。', 'not_logged_in', 401);
    session_write_close();
    $file = $_FILES['avatar'] ?? null;
    if ($file && ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name']))) throw new GameError('圖片上傳失敗，再試一次。', 'upload_failed');
    $bytes = (string)file_get_contents($file['tmp_name'] ?? 'php://input', false, null, 0, Avatars::MAX_BYTES + 1);
    reply(200, ['ok' => true, 'avatar' => (new Avatars($db))->saveUpload($user['id'], $bytes, utcNow())]);
} catch (GameError $e) {
    reply($e->status, ['error' => $e->getMessage(), 'code' => $e->tag]);
} catch (Throwable $e) {
    error_log((string)$e);
    reply(500, ['error' => '現在沒辦法更新頭像，等一下再試。', 'code' => 'server_error']);
}
