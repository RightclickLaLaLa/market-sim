<?php
declare(strict_types=1);
/* 網站的後端入口：網頁用 GET 拿資料（?resource=名稱），用 POST 做事（{"action":"名稱",...}）。
   這裡只檢查格式和登入，真正的規則在 src/。 */
require dirname(__DIR__).'/src/game-bootstrap.php';
use MarketSim\{AdminFunding, AgentAudit, ApiKeys, AuthLimits, Avatars, Check, Db, EquityHistory, GameError, GameService, HistoryIntervalError, HistoryService, LoginLog, MarketClock, MarketInsight, MarketInterventions, MarketMining, ResultCache, Warehouse};

apiHeaders();
$news = static fn(Db $db): MarketInterventions => new MarketInterventions($db, require dirname(__DIR__).'/config/market.php');

/** 不用登入的資料。不讀登入狀態，很多人同時看也不會互相等。 */
$public = [
    'history' => static fn(Db $db): array => (new HistoryService($db))->query($_GET, marketNow($db)),
    'insight' => static fn(Db $db): array => (new MarketInsight($db))->read($_GET['symbol'] ?? null, marketNow($db)),
    'players' => static fn(Db $db): array => ResultCache::remember('players-'.ResultCache::dbName($db), 2, fn() => (new LoginLog($db))->present(utcNow())),
    'analytics' => static fn(Db $db): array => (new Warehouse($db))->report($_GET),
    'mining' => static function (Db $db): array {
        $report = $_GET['report'] ?? '';
        if (!in_array($report, MarketMining::REPORTS, true)) throw new GameError('分析報表不存在。', 'invalid_report');
        return ResultCache::remember("mining-$report", 60, fn() => (new MarketMining($db))->report($report));
    },
    'bots' => static fn(Db $db): array => ['bots' => gameService($db)->bots()],
];

/** 登入後才能看的資料；管理員的資料由各個類別自己檢查身分。 */
$private = [
    'equity' => static fn(Db $db, int $me): array => (new EquityHistory($db))->read($me, $_GET['range'] ?? 'today', marketNow($db)),
    'api_keys' => static fn(Db $db, int $me): array => ['keys' => (new ApiKeys($db))->list($me)],
    'api_activity' => static fn(Db $db, int $me): array => ['activity' => (new AgentAudit($db))->listOwn($me)],
    'logins' => static fn(Db $db, int $me): array => (new LoginLog($db))->admin($me, utcNow()),
    'admin' => static fn(Db $db, int $me): array => (new AdminFunding($db))->summary($me, marketNow($db)),
    'admin_market_events' => static fn(Db $db, int $me): array => ['interventions' => $news($db)->listAdmin($me, marketNow($db))],
    'market_clock' => static function (Db $db, int $me): array {
        Check::admin($db, $me);
        return ['clock' => MarketClock::view($db->row('SELECT clock_rate, clock_real_at, clock_sim_at FROM competitions WHERE id = 1'), utcNow()), 'rates' => MarketClock::RATES, 'changes' => MarketClock::history($db)];
    },
    'trades_csv' => static function (Db $db, int $me): never {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="trades-'.gmdate('Ymd').'.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF"); // Excel 靠這三個位元組認出 UTF-8
        foreach (gameService($db)->tradeStatement($me) as $row) fputcsv($out, $row, ',', '"', '');
        exit;
    },
];

/** 登入後能做的事：[需要的欄位和型別, 格式錯誤時的訊息, 做什麼]。 */
$actions = [
    'join' => [[], '', static function (Db $db, int $me): array { gameService($db)->join($me, marketNow($db)); return []; }],
    'order' => [[], '', static function (Db $db, int $me, array $d): array {
        $order = gameService($db)->order($me, $d, marketNow($db));
        (new MarketInsight($db))->changed($d['symbol']);
        return ['order' => $order];
    }],
    'cancel_order' => [['instruction_id' => 'int'], '委託編號不正確。', static fn(Db $db, int $me, array $d): array => ['instruction' => gameService($db)->cancelOrder($me, $d['instruction_id'], marketNow($db))]],
    'set_avatar' => [['preset' => '?string'], '頭像格式不正確。', static fn(Db $db, int $me, array $d): array => ['avatar' => (new Avatars($db))->setPreset($me, $d['preset'])]],
    'create_api_key' => [['label' => 'string', 'scope' => 'string'], '請指定金鑰名稱與權限。', static fn(Db $db, int $me, array $d): array => (new ApiKeys($db))->create($me, $d['label'], $d['scope'])],
    'revoke_api_key' => [['id' => 'int'], '金鑰編號不正確。', static function (Db $db, int $me, array $d): array { (new ApiKeys($db))->revoke($me, $d['id']); return []; }],
    'admin_publish_news' => [['target' => 'string', 'sentiment' => 'string', 'idempotency_key' => 'string'], '請指定消息的對象與方向。', static fn(Db $db, int $me, array $d): array => ['intervention' => $news($db)->publishFromSite($me, $d['target'], $d['sentiment'], $d['idempotency_key'], marketNow($db))]],
    'admin_cancel_market_event' => [['event_id' => 'string', 'reason' => 'string'], '請提供事件編號及終止原因。', static fn(Db $db, int $me, array $d): array => ['intervention' => $news($db)->cancel($me, null, $d['event_id'], $d['reason'], marketNow($db), true)]],
    'admin_set_lively' => [['on' => 'bool'], '請指定開始或結束。', static fn(Db $db, int $me, array $d): array => ['lively_until' => gameService($db)->setLively($me, $d['on'], marketNow($db))]],
    'admin_set_round' => [['minutes' => '?int'], '請指定一局幾分鐘。', static function (Db $db, int $me, array $d): array { gameService($db)->setRound($me, $d['minutes'], marketNow($db), utcNow()); return []; }],
    'admin_grant' => [['username' => 'string', 'amount_cents' => 'int', 'reason' => 'string', 'idempotency_key' => 'string'], '請填寫帳號、整數金額、原因與請求識別碼。', static fn(Db $db, int $me, array $d): array => ['grant' => (new AdminFunding($db))->grant($me, $d['username'], $d['amount_cents'], $d['reason'], $d['idempotency_key'], marketNow($db))]],
    'admin_set_clock_rate' => [['rate' => 'int', 'reason' => 'string'], '請提供整數倍率與原因。', static fn(Db $db, int $me, array $d): array => ['clock' => MarketClock::setRate($db, $me, $d['rate'], $d['reason'], utcNow())]],
];

/** 讀 POST 送來的 JSON。 */
function jsonBody(): array {
    if (strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0])) !== 'application/json') reply(415, ['error' => '請使用 JSON 格式。']);
    $raw = (string)file_get_contents('php://input', false, null, 0, 8193);
    if (strlen($raw) > 8192) reply(413, ['error' => '請求內容過大。']);
    $body = json_decode($raw, false, 16);
    if (json_last_error()) reply(400, ['error' => 'JSON 格式不正確。']);
    if (!$body instanceof stdClass) reply(422, ['error' => '請提供 JSON 物件。']);
    return (array)$body;
}

/** 註冊、登入、或只取名字就開始玩。 */
function signIn(Db $db, string $action, array $d, AuthLimits $limits): array {
    $name = $d['name'] ?? $d['username'] ?? '';
    $password = $d['password'] ?? '';
    $preset = $d['preset'] ?? null;
    if (!is_string($name) || !is_string($password) || !is_string($preset ?? '')) throw new GameError('帳號欄位格式不正確。', 'invalid_account');
    $quick = $action === 'quick_start';
    $limits->attempt($quick ? bin2hex(random_bytes(8)) : $name, clientIp(), utcNow()); // 同名的人可以很多，所以「直接開始」只限制來源
    if ($preset !== null && !isset(Avatars::PRESETS[$preset])) throw new GameError('找不到這個預設頭像。', 'invalid_avatar');
    $game = gameService($db);
    $user = match ($action) { 'quick_start' => $game->quickStart($name), 'register' => $game->register($name, $name, $password), 'login' => $game->login($name, $password) };
    if (!$quick) $limits->clearUsername($user['username']);
    if ($preset !== null) $user['avatar'] = (new Avatars($db))->setPreset($user['id'], $preset);
    (new LoginLog($db))->record($user['id'], $quick ? 'quick' : $action, $_SERVER['HTTP_USER_AGENT'] ?? '', utcNow());
    session_regenerate_id(true); // 登入後換新的編號，舊的被偷走也沒用
    $_SESSION['user_id'] = $user['id'];
    return $user;
}

$limits = null;
try {
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $resource = is_string($_GET['resource'] ?? '') ? $_GET['resource'] ?? '' : '';
    if ($method === 'GET' && isset($public[$resource])) reply(200, $public[$resource](gameDb()));

    $method === 'GET' ? readSession() : session_start(webSessionOptions());
    $db = gameDb();
    $user = sessionUser($db);
    $me = $user['id'] ?? null;

    if ($method === 'GET') {
        $seen = $me && time() - (int)($_SESSION['seen'] ?? 0) >= LoginLog::SEEN_SECONDS; // 每隔一段時間記一次「還在線上」
        if ($seen) $_SESSION['seen'] = time();
        session_write_close();
        if ($seen) (new LoginLog($db))->seen($me, utcNow());
        if (!isset($private[$resource])) reply(200, gameService($db)->snapshot($me, marketNow($db), ($_GET['view'] ?? '') === 'lite', true));
        if (!$me) throw new GameError('請先註冊帳號並登入。', 'not_logged_in', 401);
        reply(200, $private[$resource]($db, $me));
    }
    if ($method !== 'POST') { header('Allow: GET, POST'); reply(405, ['error' => '僅支援 GET 與 POST。']); }

    checkCsrf();
    $data = jsonBody();
    $action = $data['action'] ?? null;
    if ($action === 'logout') { unset($_SESSION['user_id']); session_regenerate_id(true); reply(200, ['ok' => true]); }
    if ($action === 'quick_start' && $user) reply(200, ['ok' => true, 'user' => $user]);
    if (in_array($action, ['login', 'register', 'quick_start'], true)) reply(200, ['ok' => true, 'user' => signIn($db, $action, $data, $limits = new AuthLimits($db))]);

    session_write_close(); // 先放開登入狀態的鎖，下單時才不會卡住同一個人的其他請求
    if (!is_string($action) || !isset($actions[$action])) reply(422, ['error' => '不支援的操作。']);
    if (!$me) throw new GameError('請先註冊個人帳號並登入。', 'not_logged_in', 401);
    [$fields, $message, $run] = $actions[$action];
    foreach ($fields as $name => $type) {
        $value = $data[$name] ?? null;
        if ($type[0] === '?' ? !array_key_exists($name, $data) || ($value !== null && get_debug_type($value) !== substr($type, 1)) : get_debug_type($value) !== $type) throw new GameError($message, 'invalid_request');
    }
    $result = $run($db, $me, $data);
    if (in_array($action, ['admin_publish_news', 'admin_cancel_market_event', 'admin_grant'], true)) GameService::publicChanged($db);
    reply($action === 'create_api_key' ? 201 : 200, ['ok' => true] + $result);
} catch (HistoryIntervalError $e) {
    reply(422, ['error' => $e->getMessage(), 'code' => $e->tag, 'suggested_interval' => $e->suggestedInterval]);
} catch (GameError $e) {
    if ($e->status === 429) header('Retry-After: '.($limits->retryAfter ?? 600));
    reply($e->status, ['error' => $e->getMessage(), 'code' => $e->tag]);
} catch (Throwable $e) {
    error_log((string)$e);
    reply(500, ['error' => '暫時無法完成操作，請稍後重試；若已下單，請先查看成交紀錄。', 'code' => 'server_error']);
}
