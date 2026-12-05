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
    return ['cookie_httponly'=>true,'cookie_samesite'=>'Strict','use_strict_mode'=>true,
        'cookie_secure'=>(($_SERVER['HTTPS']??'')==='on'||strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']??'')==='https')];
}
