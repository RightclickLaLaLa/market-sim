<?php
declare(strict_types=1);
namespace MarketSim;
use DateTimeImmutable;
use DateTimeZone;
final class MarketRules {
    public const TICK_SECONDS=5;
    public const EVENT_SECONDS=30;
    public const MARKET_NOISE_BPS=20;
    public const COMPANY_NOISE_BPS=60;
    public const EVENT_LIMIT_BPS=180;
    public const RETURN_LIMIT_BPS=250;
    public const STALE_QUOTE_SECONDS=20;
    public const EVENT_VERSION=3;
    /** Daily price limit relative to the Taipei-date reference price (漲跌停). */
    public const DAILY_LIMIT_BPS=1000;
    /** Fair value drifts back toward the day's reference by this share of the gap each tick (keeps intraday moves inside the limit band). */
    public const FAIR_REVERSION_PPM=10000;
    /** Broker fee 0.1425% x 0.28 = 0.0399%, charged to both sides of every fill, rounded up to the cent. */
    public const FEE_PPM=399;
    /** Largest number of resting orders one incoming order may trade against. */
    public const MAX_FILLS_PER_ORDER=50;

    public static function priceAfter(int $price,int $bps): int {
        $bps=max(-self::RETURN_LIMIT_BPS,min(self::RETURN_LIMIT_BPS,$bps));
        $rounded=intdiv($price*(10000+$bps)+5000,10000);
        $lower=intdiv($price*(10000-self::RETURN_LIMIT_BPS)+9999,10000);
        $upper=intdiv($price*(10000+self::RETURN_LIMIT_BPS),10000);
        return max(100,$lower,min($upper,$rounded));
    }
    public static function fee(int $amountCents): int {
        return $amountCents<=0?0:intdiv($amountCents*self::FEE_PPM+999999,1000000);
    }
    /** [lowest, highest] tradable price for a reference price; mirrors the trade_fills trigger. */
    public static function band(int $refCents): array {
        return [max(100,intdiv($refCents*(10000-self::DAILY_LIMIT_BPS)+9999,10000)),intdiv($refCents*(10000+self::DAILY_LIMIT_BPS),10000)];
    }
    /** Trading day used for the reference price: the calendar date in Taipei (UTC+8). */
    public static function tradeDate(DateTimeImmutable $now): string {
        return $now->setTimezone(new DateTimeZone('Asia/Taipei'))->format('Y-m-d');
    }
}
