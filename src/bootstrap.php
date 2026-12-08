<?php
declare(strict_types=1);
// 正式網址一律用 https：http 進來就轉過去
if (PHP_SAPI !== 'cli') {
    $host = strtolower(explode(':', $_SERVER['HTTP_HOST'] ?? '')[0]);
    $proto = strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '');
    if (in_array($host, [strtolower(getenv('MARKET_PUBLIC_HOST') ?: 'rightclickhohoho.dpdns.org'), 'market.rightclickhohoho.dpdns.org'], true)) {
        if ($proto === 'http') { header("Location: https://$host/" . ltrim($_SERVER['REQUEST_URI'] ?? '', '/'), true, 308); exit; }
        if ($proto === 'https') header('Strict-Transport-Security: max-age=86400');
    }
}

require_once __DIR__ . '/Db.php';

// 用到某個類別時才載入它的檔案；檔名和類別不同的列在這裡
spl_autoload_register(static function (string $class): void {
    $files = [
        'Errors' => ['GameError', 'FillRejected', 'HistoryIntervalError', 'EventProvider', 'Check'],
        'MarketConfig' => ['MarketRules', 'MarketWindow', 'MarketCatalog', 'Leverage'],
        'Auth' => ['Users', 'Avatars', 'AuthLimits', 'LoginLog'],
        'CompanyInfo' => ['CompanyProfiles', 'CompanyFundamentals', 'MarketInsight'],
        'MarketNews' => ['NewsImpact', 'TemplateEventProvider', 'MarketInterventions'],
        'Analytics' => ['Derived', 'HistoryService', 'Warehouse', 'MarketMining', 'EquityHistory'],
        'Agent' => ['ApiKeys', 'AgentAudit', 'AgentDiscovery', 'AgentPrompts', 'AgentOnboarding', 'AgentGateway', 'AgentMcp'],
        'OAuth' => ['OAuthError', 'OAuthPageError', 'OAuthRedirect'],
    ];
    if (!str_starts_with($class, 'MarketSim\\')) return;
    $name = substr($class, 10);
    foreach ($files as $file => $classes) if (in_array($name, $classes, true)) $name = $file;
    if (is_file($path = __DIR__ . "/$name.php")) require_once $path;
});

function utcNow(): DateTimeImmutable { return new DateTimeImmutable('now', new DateTimeZone('UTC')); }

/** 只讀登入狀態，不發新 cookie。 */
function readSession(): void {
    $id = $_COOKIE[session_name()] ?? '';
    if (is_string($id) && preg_match('/^[A-Za-z0-9,-]{22,256}$/', $id)) session_id($id);
    session_start(['use_cookies' => false] + webSessionOptions());
}

/** 登入保持 30 天；cookie 不給 JavaScript 讀。 */
function webSessionOptions(): array {
    return ['cookie_httponly' => true, 'cookie_samesite' => 'Lax', 'use_strict_mode' => true, 'cookie_lifetime' => 2592000, 'gc_maxlifetime' => 2592000,
        'cookie_secure' => ($_SERVER['HTTPS'] ?? '') === 'on' || strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'];
}

/** 每個網頁都要的安全標頭；$csp 是這一頁額外允許的來源，其他只能載入本站的檔案。 */
function pageHeaders(string $csp = "form-action 'self'"): void {
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Link: ' . MarketSim\AgentDiscovery::linkHeader());
    header("Content-Security-Policy: default-src 'self'; base-uri 'none'; frame-ancestors 'none'; $csp");
}

/** 載入 CSS 和 JS；網址帶檔案時間，更新後瀏覽器才不會用舊的。 */
function assets(string ...$files): string {
    $html = '<link rel="icon" href="favicon.svg" type="image/svg+xml">';
    foreach ($files as $file) {
        $url = $file . '?v=' . filemtime(dirname(__DIR__) . "/public/$file");
        $html .= str_ends_with($file, '.css') ? "<link rel=\"stylesheet\" href=\"$url\">" : "<script src=\"$url\" defer></script>";
    }
    return $html;
}
