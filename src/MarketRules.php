<?php
declare(strict_types=1);
namespace MarketSim;
use DateTimeImmutable;
use DateTimeZone;
final class MarketRules {
    public const TICK_SECONDS=5;
    /** Scheduled news arrives at random: exponential gaps with this mean, clamped to [MIN, MAX] seconds. */
    public const EVENT_SECONDS=240;
    public const EVENT_MIN_SECONDS=45;
    public const EVENT_MAX_SECONDS=720;
    public const EVENT_LIMIT_BPS=180;
    public const RETURN_LIMIT_BPS=250;
    public const STALE_QUOTE_SECONDS=20;
    public const EVENT_VERSION=4;
    /** Daily price limit relative to the Taipei-date reference price (漲跌停). */
    public const DAILY_LIMIT_BPS=1000;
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
    /** Seconds until the next scheduled news item (exponential with mean EVENT_SECONDS, clamped). */
    public static function nextEventGap(\Random\Randomizer $random): int {
        $u=$random->getFloat(PHP_FLOAT_EPSILON,1.0);
        return max(self::EVENT_MIN_SECONDS,min(self::EVENT_MAX_SECONDS,(int)round(-log($u)*self::EVENT_SECONDS)));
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
