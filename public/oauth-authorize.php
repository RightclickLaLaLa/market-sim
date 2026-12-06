<?php
declare(strict_types=1);
// OAuth authorization page for MCP clients: the person signs in (if needed) and approves read or trade access for
// the AI tool. Errors about the client itself are shown here; the rest go back to the tool. See src/OAuth.php.
require dirname(__DIR__).'/src/game-bootstrap.php';
use MarketSim\{OAuth,OAuthPageError,OAuthRedirect,GameError,Users,AuthLimits,AgentPrompts};
ini_set('display_errors','0');
header('Content-Type: text/html; charset=utf-8');header('Cache-Control: no-store');header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'self'; script-src 'none'; style-src 'self'; base-uri 'none'; frame-ancestors 'none'");
header('Referrer-Policy: no-referrer');
session_start(webSessionOptions());
$_SESSION['csrf']??=bin2hex(random_bytes(32));
$h=static fn(?string $s):string=>htmlspecialchars((string)$s,ENT_QUOTES,'UTF-8');
$db=gameDb();$origin=AgentPrompts::origin($_SERVER);$oauth=new OAuth($db,$origin);
$self='oauth-authorize.php?'.http_build_query($_GET,'','&',PHP_QUERY_RFC3986);
$page=static function(string $title,string $body,int $status=200)use($h):never{
    http_response_code($status);session_write_close();
    echo '<!doctype html><html lang="zh-Hant"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.$h($title).'｜潮汐市場</title><link rel="icon" href="favicon.svg" type="image/svg+xml"><link rel="stylesheet" href="game.css"><link rel="stylesheet" href="agent.css"></head>';
    echo '<body class="agent-page oauth-page"><main class="oauth-card"><p class="oauth-brand"><span class="brand-mark" aria-hidden="true"></span>潮汐市場</p><h1>'.$h($title).'</h1>'.$body.'</main></body></html>';exit;
};
$redirect=static function(string $url):never{session_write_close();header('Location: '.$url,true,302);exit;};

try{$request=$oauth->checkRequest($_GET);}
catch(OAuthPageError $e){$page('無法授權','<p class="error">'.$h($e->getMessage()).'</p>',400);}
catch(OAuthRedirect $e){$redirect($e->url());}

$user=null;
if(isset($_SESSION['user_id'])){$user=(new Users($db))->get((int)$_SESSION['user_id']);if(!$user||$user['is_demo']||$user['username']===null){$user=null;unset($_SESSION['user_id']);}}
$error='';
if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
    if(!hash_equals($_SESSION['csrf'],(string)($_POST['csrf']??'')))$page('驗證已失效','<p class="error">頁面已過期，請回到 AI 工具重新連線。</p>',403);
    $action=$_POST['action']??'';
    if($action==='login'){
        $source=$_SERVER['REMOTE_ADDR']??'unknown';
        if(in_array($source,['127.0.0.1','::1'],true)&&filter_var($_SERVER['HTTP_CF_CONNECTING_IP']??'',FILTER_VALIDATE_IP))$source=$_SERVER['HTTP_CF_CONNECTING_IP'];
        $name=is_string($_POST['name']??null)?$_POST['name']:'';$password=is_string($_POST['password']??null)?$_POST['password']:'';
        try{
            $limiter=new AuthLimits($db);$limiter->attempt($name,$source,utcNow());
            $u=gameService($db)->login($name,$password);$limiter->clearUsername($u['username']);
            session_regenerate_id(true);$_SESSION['user_id']=$u['id'];$redirect($self);
        }catch(GameError $e){$error=$e->getMessage();}
    }elseif($action==='logout'){unset($_SESSION['user_id']);session_regenerate_id(true);$redirect($self);}
    elseif($user&&$action==='allow'){$redirect($oauth->approve($request,$user['id'],is_string($_POST['scope']??null)?$_POST['scope']:'read',utcNow()));}
    elseif($action==='deny'){$redirect($oauth->deny($request));}
}

$client=$request['client'];$back=parse_url($request['redirect_uri']);
$backLabel=in_array(strtolower($back['scheme']??''),['http','https'],true)?($back['host']??''):($back['scheme']??'').'://';
$csrf='<input type="hidden" name="csrf" value="'.$h($_SESSION['csrf']).'">';
$intro='<p class="oauth-lead"><strong>'.$h($client['client_name']).'</strong> 想連接你在潮汐市場的帳號，讓 AI 可以替你查詢行情與帳戶'.($request['scope']==='trade'?'、預檢與下單':'').'。</p>'
    .'<p class="muted">授權完成後會回到：<code>'.$h($backLabel).'</code>。如果你沒有在 AI 工具裡要求連接潮汐市場，請按「拒絕」。</p>';
if(!$user){
    $page('登入以授權 AI 工具',$intro.'<form method="post" action="'.$h($self).'" class="oauth-form">'.$csrf.'<input type="hidden" name="action" value="login">'
        .'<label>名稱<input name="name" autocomplete="username" maxlength="40" required></label><label>密碼<input name="password" type="password" autocomplete="current-password" required></label>'
        .($error!==''?'<p class="error" role="alert">'.$h($error).'</p>':'').'<button class="primary full" type="submit">登入</button></form>'
        .'<p class="muted">還沒有帳號？<a href="./?auth=register" target="_blank" rel="noopener">在新分頁建立帳號</a>，完成後回到這一頁登入。</p>'
        .'<form method="post" action="'.$h($self).'">'.$csrf.'<input type="hidden" name="action" value="deny"><button class="text-button full" type="submit">拒絕</button></form>');
}
$checked=static fn(string $s)=>$request['scope']===$s?' checked':'';
$page('授權 AI 工具',$intro.'<p>登入身分：<strong>'.$h($user['name']).'</strong></p>'
    .'<form method="post" action="'.$h($self).'" class="oauth-form">'.$csrf
    .'<fieldset class="oauth-scopes"><legend>允許的範圍</legend>'
    .'<label><input type="radio" name="scope" value="read"'.$checked('read').'><span><strong>只能查看</strong>行情、消息、你的資產與委託紀錄</span></label>'
    .'<label><input type="radio" name="scope" value="trade"'.$checked('trade').'><span><strong>查看與交易</strong>另外可以預檢、下單和取消委託（虛擬資金）</span></label></fieldset>'
    .'<p class="muted">授權後，「API 金鑰」頁會出現一把「MCP · '.$h(\MarketSim\OAuth::cut($client['client_name'],30)).'」，隨時可以撤銷。AI 不能儲值、發放資金或替你建立帳號。</p>'
    .'<div class="oauth-actions"><button class="primary" type="submit" name="action" value="allow">允許</button><button type="submit" name="action" value="deny">拒絕</button></div></form>'
    .'<form method="post" action="'.$h($self).'">'.$csrf.'<input type="hidden" name="action" value="logout"><button class="text-button" type="submit">不是你？切換帳號</button></form>');
