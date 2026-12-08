<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';

use MarketSim\{Db, GameService, MarketClock, TemplateEventProvider};

function gameDb(): Db {
    $file = getenv('MARKET_DB_CONFIG') ?: dirname(__DIR__) . '/storage/db.local.php';
    if (!is_file($file)) throw new RuntimeException('Run scripts/setup-local.ps1 to configure MySQL.');
    $c = require $file;
    $db = new Db("mysql:host={$c['host']};port={$c['port']};dbname={$c['database']};charset=utf8mb4", $c['user'], $c['password'], [PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_TIMEOUT => 5]);
    $db->exec("SET time_zone='+00:00'");
    return $db;
}

function gameService(?Db $db = null): GameService {
    $market = require dirname(__DIR__) . '/config/market.php';
    return new GameService($db ?? gameDb(), $market, new TemplateEventProvider($market));
}

/** 市場時間：管理員可以把它調快，所以不一定等於現在時間。 */
function marketNow(Db $db): DateTimeImmutable { return MarketClock::now($db); }

/* ---- 給 public/ 的 API 用 ---- */
function apiHeaders(string $cache = 'no-store'): void {
    ini_set('display_errors', '0'); // 錯誤只寫進紀錄，不給使用者看
    header("Cache-Control: $cache");
    header('X-Content-Type-Options: nosniff');
}

/** 回覆 JSON，然後結束。 */
function reply(int $status, ?array $body = null): never {
    http_response_code($status);
    if ($body !== null) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
    exit;
}

/** 玩家的網路位址；正式站前面有 Cloudflare，真正的位址在標頭裡。 */
function clientIp(): string {
    $source = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $real = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? '';
    return in_array($source, ['127.0.0.1', '::1'], true) && filter_var($real, FILTER_VALIDATE_IP) ? $real : $source;
}

/** 現在登入的玩家，沒有登入就是 null。要先 session_start。 */
function sessionUser(Db $db): ?array {
    $user = isset($_SESSION['user_id']) ? (new MarketSim\Users($db))->get((int)$_SESSION['user_id']) : null;
    if ($user && !$user['is_demo'] && $user['username'] !== null) return $user;
    unset($_SESSION['user_id']);
    return null;
}

/** 只接受從本站網頁送出的請求（防 CSRF）：網頁裡有一組別的網站讀不到的密碼。 */
function checkCsrf(): void {
    if (empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) reply(403, ['error' => '驗證已失效，請重新整理頁面後再試。']);
}

/** API 金鑰所在的標頭；有些 Apache 設定會改名。 */
function bearerHeader(): string { return $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''; }

/** OAuth 的 API：只收 POST，錯誤照規格的格式回覆。$run 回傳 [狀態碼, 內容]。 */
function oauthEndpoint(callable $run): never {
    apiHeaders();
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Headers: Content-Type');
    header('Access-Control-Allow-Methods: POST');
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if ($method === 'OPTIONS') reply(204);
    if ($method !== 'POST') { header('Allow: POST'); reply(405, ['error' => 'invalid_request', 'error_description' => 'Use POST.']); }
    $origin = MarketSim\AgentPrompts::origin($_SERVER);
    if (!str_starts_with($origin, 'http')) reply(400, ['error' => 'invalid_request']);
    try {
        reply(...$run(new MarketSim\OAuth(gameDb(), $origin)));
    } catch (MarketSim\OAuthError $e) {
        reply($e->status, ['error' => $e->error, 'error_description' => $e->getMessage()]);
    } catch (Throwable $e) {
        error_log('oauth: ' . $e->getMessage());
        reply(500, ['error' => 'server_error']);
    }
}
