<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/game-bootstrap.php';

ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function gameReply(int $status, array $body): never {
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}

function clientIp(): string {
    $source = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $forwarded = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? '';
    if (in_array($source, ['127.0.0.1', '::1'], true) && filter_var($forwarded, FILTER_VALIDATE_IP)) {
        return $forwarded;
    }
    return $source;
}

/** Public read-only endpoints bypass PHP session locks so crowds polling the site never contend. */
function handlePublicGet(string $resource): void {
    if ($resource === 'history') {
        $db = gameDb();
        gameReply(200, (new MarketSim\HistoryService($db))->query($_GET, marketNow($db)));
    }
    if ($resource === 'insight') {
        $db = gameDb();
        gameReply(200, (new MarketSim\MarketInsight($db))->read($_GET['symbol'] ?? null, marketNow($db)));
    }
    if ($resource === 'players') {
        $db = gameDb();
        $key = 'players-' . MarketSim\ResultCache::dbName($db);
        gameReply(200, MarketSim\ResultCache::remember($key, 2, fn() => (new MarketSim\LoginLog($db))->present(utcNow())));
    }
    if ($resource === 'analytics') {
        gameReply(200, (new MarketSim\Warehouse(gameDb()))->report($_GET));
    }
    if ($resource === 'mining') {
        $report = $_GET['report'] ?? '';
        if (!is_string($report) || !in_array($report, MarketSim\MarketMining::REPORTS, true)) {
            gameReply(422, ['error' => '分析報表不存在。', 'code' => 'invalid_report']);
        }
        gameReply(200, MarketSim\ResultCache::remember('mining-' . $report, 60, fn() => (new MarketSim\MarketMining(gameDb()))->report($report)));
    }
}

/** Session-aware GET endpoints (account snapshot, equity line, CSV statement, admin views). */
function handlePrivateGet(PDO $db, ?int $userId, string $resource): never {
    $authOnly = ['api_keys', 'api_activity', 'admin', 'admin_market_events', 'trades_csv', 'market_clock', 'logins', 'equity'];
    if (in_array($resource, $authOnly, true) && $userId === null) {
        gameReply(401, ['error' => '請先註冊帳號並登入。', 'code' => 'not_logged_in']);
    }

    match ($resource) {
        'admin_market_events' => gameReply(200, [
            'interventions' => (new MarketSim\MarketInterventions($db, require dirname(__DIR__).'/config/market.php'))->listAdmin($userId, marketNow($db)),
        ]),
        'api_activity' => gameReply(200, ['activity' => (new MarketSim\AgentAudit($db))->listOwn($userId)]),
        'equity'       => gameReply(200, (new MarketSim\EquityHistory($db))->read($userId, $_GET['range'] ?? 'today', marketNow($db))),
        'bots'         => gameReply(200, ['bots' => gameService($db)->bots()]),
        'api_keys'     => gameReply(200, ['keys' => (new MarketSim\ApiKeys($db))->list($userId)]),
        'logins'       => gameReply(200, (new MarketSim\LoginLog($db))->admin($userId, utcNow())),
        'admin'        => gameReply(200, (new MarketSim\AdminFunding($db))->summary($userId, marketNow($db))),
        default        => null,
    };

    if ($resource === 'trades_csv') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="trades-' . gmdate('Ymd') . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        foreach (gameService($db)->tradeStatement($userId) as $row) {
            fputcsv($out, $row, ',', '"', '');
        }
        fclose($out);
        exit;
    }

    if ($resource === 'market_clock') {
        $viewer = (new MarketSim\Users($db))->get($userId);
        if (($viewer['role'] ?? '') !== 'admin') {
            gameReply(403, ['error' => '只有管理員可以使用此功能。', 'code' => 'admin_required']);
        }
        $comp = $db->query('SELECT clock_rate, clock_anchor_real, clock_anchor_market FROM competitions WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
        gameReply(200, [
            'clock'   => MarketSim\MarketClock::view($comp, utcNow()),
            'rates'   => MarketSim\MarketClock::RATES,
            'changes' => MarketSim\MarketClock::history($db),
        ]);
    }

    if (isset($_GET['view']) && !is_string($_GET['view'])) {
        gameReply(422, ['error' => '行情檢視格式不正確。', 'code' => 'invalid_view']);
    }
    gameReply(200, gameService($db)->snapshot($userId, marketNow($db), ($_GET['view'] ?? '') === 'lite', true));
}

function parseJsonBody(): array {
    $contentType = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0]));
    if ($contentType !== 'application/json') {
        gameReply(415, ['error' => '請使用 JSON 格式。']);
    }
    $raw = file_get_contents('php://input', false, null, 0, 8193);
    if ($raw === false || strlen($raw) > 8192) {
        gameReply(413, ['error' => '請求內容過大。']);
    }
    try {
        $body = json_decode($raw, false, 16, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        gameReply(400, ['error' => 'JSON 格式不正確。']);
    }
    if (!$body instanceof stdClass) {
        gameReply(422, ['error' => '請提供 JSON 物件。']);
    }
    return (array)$body;
}

$limiter = null;
try {
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method === 'GET') {
        handlePublicGet((string)($_GET['resource'] ?? ''));
    }

    if ($method === 'GET') {
        readSession();
    } else {
        session_start(webSessionOptions());
    }

    $userId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
    $db = gameDb();
    $viewer = $userId ? (new MarketSim\Users($db))->get($userId) : null;
    if (!$viewer || $viewer['is_demo'] || $viewer['username'] === null) {
        $userId = null;
        unset($_SESSION['user_id']);
    }

    if ($method === 'GET') {
        $markSeen = $userId !== null && time() - (int)($_SESSION['seen'] ?? 0) >= MarketSim\LoginLog::SEEN_SECONDS;
        if ($markSeen) {
            $_SESSION['seen'] = time();
        }
        session_write_close();
        if ($markSeen) {
            (new MarketSim\LoginLog($db))->seen($userId, utcNow());
        }
        handlePrivateGet($db, $userId, (string)($_GET['resource'] ?? ''));
    }

    if ($method !== 'POST') {
        session_write_close();
        header('Allow: GET, POST');
        gameReply(405, ['error' => '僅支援 GET 與 POST。']);
    }

    if (empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) {
        gameReply(403, ['error' => '驗證已失效，請重新整理頁面後再試。']);
    }

    $data = parseJsonBody();
    $action = $data['action'] ?? null;
    if (!is_string($action)) {
        gameReply(422, ['error' => '請指定操作。']);
    }
    if ($action === 'demo') {
        gameReply(403, ['error' => '遊客體驗已停用，請註冊個人帳號。', 'code' => 'guest_disabled']);
    }

    foreach (['name', 'username', 'password'] as $field) {
        if (isset($data[$field]) && !is_string($data[$field])) {
            gameReply(422, ['error' => '帳號欄位格式不正確。']);
        }
    }

    if (in_array($action, ['login', 'register', 'quick_start'], true)) {
        $limiter = new MarketSim\AuthLimits($db);
        $identifier = $action === 'register'
            ? ($data['name'] ?? $data['username'] ?? '')
            : ($data['username'] ?? $data['name'] ?? '');
        // Quick players may share a name (later ones get a suffix), so rate-limit by source IP.
        $limiter->attempt($action === 'quick_start' ? bin2hex(random_bytes(8)) : (string)$identifier, clientIp(), utcNow());
    }

    if ($action === 'logout') {
        unset($_SESSION['user_id']);
        session_regenerate_id(true);
        session_write_close();
        gameReply(200, ['ok' => true]);
    }

    $game = gameService($db);

    if ($action === 'quick_start') {
        if ($userId !== null) {
            gameReply(200, ['ok' => true, 'user' => $viewer]);
        }
        $preset = $data['preset'] ?? null;
        if ($preset !== null && (!is_string($preset) || !isset(MarketSim\Avatars::PRESETS[$preset]))) {
            gameReply(422, ['error' => '找不到這個預設頭像。', 'code' => 'invalid_avatar']);
        }
        $user = $game->quickStart($data['name'] ?? '');
        if ($preset !== null) {
            $user['avatar'] = (new MarketSim\Avatars($db))->setPreset($user['id'], $preset);
        }
        (new MarketSim\LoginLog($db))->record($user['id'], 'quick', $_SERVER['HTTP_USER_AGENT'] ?? '', utcNow());
        session_regenerate_id(true);
        $_SESSION['user_id'] = $user['id'];
        session_write_close();
        gameReply(200, ['ok' => true, 'user' => $user]);
    }

    if ($action === 'register' || $action === 'login') {
        $accountName = $data['name'] ?? $data['username'] ?? '';
        $user = $action === 'register'
            ? $game->register($accountName, $accountName, $data['password'] ?? '')
            : $game->login($data['username'] ?? $data['name'] ?? '', $data['password'] ?? '');
        $limiter->clearUsername($user['username']);
        (new MarketSim\LoginLog($db))->record($user['id'], $action, $_SERVER['HTTP_USER_AGENT'] ?? '', utcNow());
        session_regenerate_id(true);
        $_SESSION['user_id'] = $user['id'];
        session_write_close();
        gameReply(200, ['ok' => true, 'user' => $user]);
    }

    // Release session lock before database mutations so concurrent polls stay fast.
    session_write_close();
    if ($userId === null) {
        gameReply(401, ['error' => '請先註冊個人帳號並登入。', 'code' => 'not_logged_in']);
    }

    if (in_array($action, ['admin_publish_news', 'admin_cancel_market_event', 'admin_grant'], true)) {
        register_shutdown_function(fn() => MarketSim\GameService::publicChanged($db));
    }

    if ($action === 'join') {
        $game->join($userId, marketNow($db));
        gameReply(200, ['ok' => true]);
    }
    if ($action === 'set_avatar') {
        $preset = $data['preset'] ?? null;
        if ($preset !== null && !is_string($preset)) {
            gameReply(422, ['error' => '頭像格式不正確。', 'code' => 'invalid_avatar']);
        }
        gameReply(200, ['ok' => true, 'avatar' => (new MarketSim\Avatars($db))->setPreset($userId, $preset)]);
    }
    if ($action === 'order') {
        $order = $game->order($userId, $data, marketNow($db));
        (new MarketSim\MarketInsight($db))->changed($data['symbol']);
        gameReply(200, ['ok' => true, 'order' => $order]);
    }
    if ($action === 'cancel_order') {
        if (!is_int($data['instruction_id'] ?? null) || $data['instruction_id'] < 1) {
            gameReply(422, ['error' => '委託編號不正確。', 'code' => 'invalid_instruction']);
        }
        gameReply(200, ['ok' => true, 'instruction' => $game->cancelOrder($userId, $data['instruction_id'], marketNow($db))]);
    }
    if ($action === 'create_api_key') {
        if (!is_string($data['label'] ?? null) || !is_string($data['scope'] ?? null)) {
            gameReply(422, ['error' => '請指定金鑰名稱與權限。']);
        }
        gameReply(201, ['ok' => true] + (new MarketSim\ApiKeys($db))->create($userId, $data['label'], $data['scope']));
    }
    if ($action === 'revoke_api_key') {
        if (!is_int($data['id'] ?? null) || $data['id'] < 1) {
            gameReply(422, ['error' => '金鑰編號不正確。']);
        }
        (new MarketSim\ApiKeys($db))->revoke($userId, $data['id']);
        gameReply(200, ['ok' => true]);
    }
    if ($action === 'admin_publish_news') {
        foreach (['target', 'sentiment', 'idempotency_key'] as $field) {
            if (!is_string($data[$field] ?? null)) {
                gameReply(422, ['error' => '請指定消息的對象與方向。', 'code' => 'invalid_event']);
            }
        }
        $interventions = new MarketSim\MarketInterventions($db, require dirname(__DIR__).'/config/market.php');
        gameReply(200, ['ok' => true, 'intervention' => $interventions->publishFromSite($userId, $data['target'], $data['sentiment'], $data['idempotency_key'], marketNow($db))]);
    }
    if ($action === 'admin_set_lively') {
        if (!is_bool($data['on'] ?? null)) {
            gameReply(422, ['error' => '請指定開始或結束。']);
        }
        gameReply(200, ['ok' => true, 'lively_until' => $game->setLively($userId, $data['on'], marketNow($db))]);
    }
    if ($action === 'admin_set_round') {
        if (!array_key_exists('minutes', $data) || ($data['minutes'] !== null && !is_int($data['minutes']))) {
            gameReply(422, ['error' => '請指定一局幾分鐘。', 'code' => 'invalid_round']);
        }
        $game->setRound($userId, $data['minutes'], marketNow($db), utcNow());
        gameReply(200, ['ok' => true]);
    }
    if ($action === 'admin_cancel_market_event') {
        if (!is_string($data['event_id'] ?? null) || !is_string($data['reason'] ?? null) || array_diff(array_keys($data), ['action', 'event_id', 'reason'])) {
            gameReply(422, ['error' => '請提供事件編號及終止原因。', 'code' => 'invalid_event']);
        }
        $interventions = new MarketSim\MarketInterventions($db, require dirname(__DIR__).'/config/market.php');
        gameReply(200, ['ok' => true, 'intervention' => $interventions->cancel($userId, null, $data['event_id'], $data['reason'], marketNow($db), true)]);
    }
    if ($action === 'admin_grant') {
        if (!is_string($data['username'] ?? null) || !is_int($data['amount_cents'] ?? null) || !is_string($data['reason'] ?? null) || !is_string($data['idempotency_key'] ?? null)) {
            gameReply(422, ['error' => '請填寫帳號、整數金額、原因與請求識別碼。']);
        }
        $grant = (new MarketSim\AdminFunding($db))->grant($userId, $data['username'], $data['amount_cents'], $data['reason'], $data['idempotency_key'], marketNow($db));
        gameReply(200, ['ok' => true, 'grant' => $grant]);
    }
    if ($action === 'admin_set_clock_rate') {
        if (!is_int($data['rate'] ?? null) || !is_string($data['reason'] ?? null) || array_diff(array_keys($data), ['action', 'rate', 'reason'])) {
            gameReply(422, ['error' => '請提供整數倍率與原因。', 'code' => 'invalid_clock_rate']);
        }
        gameReply(200, ['ok' => true, 'clock' => MarketSim\MarketClock::setRate($db, $userId, $data['rate'], $data['reason'], utcNow())]);
    }

    gameReply(422, ['error' => '不支援的操作。']);
} catch (MarketSim\HistoryIntervalError $e) {
    gameReply(422, ['error' => $e->getMessage(), 'code' => 'interval_too_fine', 'suggested_interval' => $e->suggestedInterval]);
} catch (MarketSim\GameError $e) {
    if ($e->status === 429) {
        header('Retry-After: ' . ($limiter->retryAfter ?? 600));
    }
    gameReply($e->status, ['error' => $e->getMessage(), 'code' => $e->tag]);
} catch (Throwable $e) {
    error_log((string)$e);
    gameReply(500, ['error' => '暫時無法完成操作，請稍後重試；若已下單，請先查看成交紀錄。', 'code' => 'server_error']);
}
