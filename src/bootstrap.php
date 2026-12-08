<?php
declare(strict_types=1);
// Tunnel terminates TLS; keep the published application on HTTPS before sessions or auth.
if(PHP_SAPI!=='cli'){
    $publishedHost=getenv('MARKET_PUBLIC_HOST')?:'rightclickhohoho.dpdns.org';
    $publishedHosts=[strtolower($publishedHost),'market.rightclickhohoho.dpdns.org'];
    $requestHost=strtolower(explode(':',$_SERVER['HTTP_HOST']??'')[0]);
    if(in_array($requestHost,$publishedHosts,true)){
        $forwarded=strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']??'');
        if($forwarded==='http'){
            $uri=$_SERVER['REQUEST_URI']??'/';if(!str_starts_with($uri,'/'))$uri='/';
            header('Location: https://'.$requestHost.$uri,true,308);exit;
        }
        if($forwarded==='https')header('Strict-Transport-Security: max-age=86400');
    }
}
spl_autoload_register(static function (string $class): void {
    $prefix = 'MarketSim\\';
    if (str_starts_with($class, $prefix)) {
        $file = __DIR__ . '/' . substr($class, strlen($prefix)) . '.php';
        if (is_file($file)) { require $file; }
    }
});

function utcNow(): DateTimeImmutable {
    return new DateTimeImmutable('now', new DateTimeZone('UTC'));
}

function webSessionOptions(): array {
    // Players without a password (Users::quick) have only this cookie, so it lasts 30 days and survives closing the
    // browser. Lax, not Strict: opening the site from a link elsewhere must not start an empty session over it. Writes
    // also need the CSRF token in a JSON request.
    return ['cookie_httponly'=>true,'cookie_samesite'=>'Lax','use_strict_mode'=>true,'cookie_lifetime'=>2592000,'gc_maxlifetime'=>2592000,
        'cookie_secure'=>(($_SERVER['HTTPS']??'')==='on'||strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']??'')==='https')];
}
