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

function eventStore(): MarketSim\FileEventStore {
    $market = require dirname(__DIR__) . '/config/market.php';
    $interval = getenv('EVENT_INTERVAL_SECONDS') ?: '120';
    if (!ctype_digit($interval) || (int)$interval < 10 || (int)$interval > 3600) {
        throw new RuntimeException('EVENT_INTERVAL_SECONDS must be 10..3600.');
    }
    return new MarketSim\FileEventStore(
        getenv('MARKET_STATE_PATH') ?: dirname(__DIR__) . '/storage/events.json',
        new MarketSim\TemplateEventProvider($market),
        (int)$interval,
    );
}

function utcNow(): DateTimeImmutable {
    return new DateTimeImmutable('now', new DateTimeZone('UTC'));
}

function webSessionOptions(): array {
    return ['cookie_httponly'=>true,'cookie_samesite'=>'Strict','use_strict_mode'=>true,
        'cookie_secure'=>(($_SERVER['HTTPS']??'')==='on'||strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']??'')==='https')];
}
