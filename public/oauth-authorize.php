<?php
declare(strict_types=1);
/* AI 工具的授權頁：登入，選「只能查看」或「查看與交易」，按允許或拒絕後跳回 AI 工具。規則在 src/OAuth.php。 */
require dirname(__DIR__).'/src/game-bootstrap.php';
use MarketSim\{AgentPrompts, AuthLimits, GameError, OAuth, OAuthPageError, OAuthRedirect};
pageHeaders("script-src 'none'");
header('Referrer-Policy: no-referrer');
session_start(webSessionOptions());
$_SESSION['csrf'] ??= bin2hex(random_bytes(32));
$db = gameDb();
$oauth = new OAuth($db, AgentPrompts::origin($_SERVER));
$h = static fn(?string $s): string => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$self = 'oauth-authorize.php?'.http_build_query($_GET, '', '&', PHP_QUERY_RFC3986);
$go = static function (string $url): never { header('Location: '.$url, true, 302); exit; };
$page = static function (string $title, string $body, int $status = 200): never {
    http_response_code($status);
    exit('<!doctype html><html lang="zh-Hant"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.$title.'｜潮汐市場</title>'.assets('game.css', 'agent.css')
        .'</head><body class="agent-page oauth-page"><main class="oauth-card"><p class="oauth-brand"><span class="brand-mark" aria-hidden="true"></span>潮汐市場</p><h1>'.$title.'</h1>'.$body.'</main></body></html>');
};
$form = static fn(string $inside, string $class = ''): string => "<form method=\"post\" action=\"{$h($self)}\" class=\"$class\"><input type=\"hidden\" name=\"csrf\" value=\"{$_SESSION['csrf']}\">$inside</form>";
$button = static fn(string $action, string $text, string $class = ''): string => "<button type=\"submit\" name=\"action\" value=\"$action\" class=\"$class\">$text</button>";

try { $request = $oauth->checkRequest($_GET); }
catch (OAuthPageError $e) { $page('無法授權', '<p class="error">'.$h($e->getMessage()).'</p>', 400); }
catch (OAuthRedirect $e) { $go($e->url()); }

$user = sessionUser($db);
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $field = static fn(string $name): string => is_string($_POST[$name] ?? null) ? $_POST[$name] : '';
    if (!hash_equals($_SESSION['csrf'], $field('csrf'))) $page('驗證已失效', '<p class="error">頁面已過期，請回到 AI 工具重新連線。</p>', 403);
    $action = $field('action');
    if ($action === 'deny') $go($oauth->deny($request));
    if ($action === 'allow' && $user) $go($oauth->approve($request, $user['id'], $field('scope') ?: 'read', utcNow()));
    if ($action === 'logout') { unset($_SESSION['user_id']); session_regenerate_id(true); $go($self); }
    if ($action === 'login') try {
        $limits = new AuthLimits($db);
        $limits->attempt($field('name'), clientIp(), utcNow());
        $user = gameService($db)->login($field('name'), $field('password'));
        $limits->clearUsername($user['username']);
        session_regenerate_id(true);
        $_SESSION['user_id'] = $user['id'];
        $go($self);
    } catch (GameError $e) { $error = '<p class="error" role="alert">'.$h($e->getMessage()).'</p>'; }
}

$back = parse_url($request['redirect_uri']) + ['scheme' => '', 'host' => ''];
$intro = '<p class="oauth-lead"><strong>'.$h($request['client']['client_name']).'</strong> 想連接你在潮汐市場的帳號，讓 AI 可以替你查詢行情與帳戶'.($request['scope'] === 'trade' ? '、預檢與下單' : '').'。</p>'
    .'<p class="muted">授權完成後會回到：<code>'.$h(str_starts_with(strtolower($back['scheme']), 'http') ? $back['host'] : $back['scheme'].'://').'</code>。如果你沒有在 AI 工具裡要求連接潮汐市場，請按「拒絕」。</p>';
if (!$user) $page('登入以授權 AI 工具', $intro.$form('<label>名稱<input name="name" autocomplete="username" maxlength="40" required></label><label>密碼<input name="password" type="password" autocomplete="current-password" required></label>'.$error.$button('login', '登入', 'primary full'), 'oauth-form')
    .'<p class="muted">還沒有帳號？<a href="./?auth=register" target="_blank" rel="noopener">在新分頁建立帳號</a>，完成後回到這一頁登入。</p>'.$form($button('deny', '拒絕', 'text-button full')));
$scope = static fn(string $id, string $name, string $text): string => "<label><input type=\"radio\" name=\"scope\" value=\"$id\"".($request['scope'] === $id ? ' checked' : '')."><span><strong>$name</strong>$text</span></label>";
$page('授權 AI 工具', $intro.'<p>登入身分：<strong>'.$h($user['name']).'</strong></p>'.$form('<fieldset class="oauth-scopes"><legend>允許的範圍</legend>'
    .$scope('read', '只能查看', '行情、消息、你的資產與委託紀錄').$scope('trade', '查看與交易', '另外可以預檢、下單和取消委託（虛擬資金）').'</fieldset>'
    .'<p class="muted">授權後，「API 金鑰」頁會出現一把「MCP · '.$h(OAuth::cut($request['client']['client_name'], 30)).'」，隨時可以撤銷。AI 不能儲值、發放資金或替你建立帳號。</p>'
    .'<div class="oauth-actions">'.$button('allow', '允許', 'primary').$button('deny', '拒絕').'</div>', 'oauth-form').$form($button('logout', '不是你？切換帳號', 'text-button')));
