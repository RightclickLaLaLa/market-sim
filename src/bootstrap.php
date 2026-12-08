<?php
declare(strict_types=1);
// Tunnel terminates TLS; keep the published application on HTTPS before sessions or auth.
if (PHP_SAPI !== 'cli') {
    $publishedHost = getenv('MARKET_PUBLIC_HOST') ?: 'rightclickhohoho.dpdns.org';
    $publishedHosts = [strtolower($publishedHost), 'market.rightclickhohoho.dpdns.org'];
    $requestHost = strtolower(explode(':', $_SERVER['HTTP_HOST'] ?? '')[0]);
    if (in_array($requestHost, $publishedHosts, true)) {
        $forwarded = strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '');
        if ($forwarded === 'http') {
            $uri = $_SERVER['REQUEST_URI'] ?? '/';
            if (!str_starts_with($uri, '/')) $uri = '/';
            header('Location: https://' . $requestHost . $uri, true, 308);
            exit;
        }
        if ($forwarded === 'https') header('Strict-Transport-Security: max-age=86400');
    }
}

spl_autoload_register(static function (string $class): void {
    static $map = [
        'GameError' => 'Errors.php', 'FillRejected' => 'Errors.php', 'HistoryIntervalError' => 'Errors.php', 'EventProvider' => 'Errors.php',
        'MarketRules' => 'MarketConfig.php', 'MarketWindow' => 'MarketConfig.php', 'MarketCatalog' => 'MarketConfig.php', 'Leverage' => 'MarketConfig.php', 'SymbolRename' => 'MarketConfig.php',
        'Users' => 'Auth.php', 'Avatars' => 'Auth.php', 'AuthLimits' => 'Auth.php', 'LoginLog' => 'Auth.php',
        'CompanyProfiles' => 'CompanyInfo.php', 'CompanyFundamentals' => 'CompanyInfo.php', 'MarketInsight' => 'CompanyInfo.php',
        'ApiKeys' => 'Agent.php', 'AgentAudit' => 'Agent.php', 'AgentDiscovery' => 'Agent.php', 'AgentPrompts' => 'Agent.php', 'AgentOnboarding' => 'Agent.php', 'AgentGateway' => 'Agent.php', 'AgentMcp' => 'Agent.php',
        'HistoryBars' => 'Analytics.php', 'HistoryService' => 'Analytics.php', 'Warehouse' => 'Analytics.php', 'MarketMining' => 'Analytics.php', 'EquityHistory' => 'Analytics.php',
        'OAuthError' => 'OAuth.php', 'OAuthPageError' => 'OAuth.php', 'OAuthRedirect' => 'OAuth.php',
    ];
    $prefix = 'MarketSim\\';
    if (!str_starts_with($class, $prefix)) return;
    $short = substr($class, strlen($prefix));
    $file = __DIR__ . '/' . ($map[$short] ?? ($short . '.php'));
    if (is_file($file)) require_once $file;
});

function utcNow(): DateTimeImmutable {
    return new DateTimeImmutable('now', new DateTimeZone('UTC'));
}

function readSession(): void {
    $id = $_COOKIE[session_name()] ?? '';
    if (is_string($id) && preg_match('/^[A-Za-z0-9,-]{22,256}$/', $id)) session_id($id);
    session_start(['use_cookies' => false] + webSessionOptions());
}

function webSessionOptions(): array {
    return [
        'cookie_httponly' => true, 'cookie_samesite' => 'Lax', 'use_strict_mode' => true,
        'cookie_lifetime' => 2592000, 'gc_maxlifetime' => 2592000,
        'cookie_secure' => (($_SERVER['HTTPS'] ?? '') === 'on' || strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'),
    ];
}
