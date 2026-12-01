<?php
declare(strict_types=1);
namespace MarketSim;
final class MarketRules {
    public const TICK_SECONDS=5;
    public const EVENT_SECONDS=30;
    public const MARKET_NOISE_BPS=20;
    public const COMPANY_NOISE_BPS=60;
    public const EVENT_LIMIT_BPS=180;
    public const RETURN_LIMIT_BPS=250;
    public const STALE_QUOTE_SECONDS=20;
    public const EVENT_VERSION=3;
    public static function priceAfter(int $price,int $bps): int {
        $bps=max(-self::RETURN_LIMIT_BPS,min(self::RETURN_LIMIT_BPS,$bps));
        $rounded=intdiv($price*(10000+$bps)+5000,10000);
        $lower=intdiv($price*(10000-self::RETURN_LIMIT_BPS)+9999,10000);
        $upper=intdiv($price*(10000+self::RETURN_LIMIT_BPS),10000);
        return max(100,$lower,min($upper,$rounded));
    }
}
