<?php
declare(strict_types=1);
namespace MarketSim;
use DateTimeImmutable;
use DateTimeZone;
final class MarketWindow {
    public static function hasEnded(array $market,DateTimeImmutable $now): bool {
        return $market['status']==='closed'||($market['ends_at']!==null&&$now>=new DateTimeImmutable($market['ends_at'],new DateTimeZone('UTC')));
    }
    public static function isActive(array $market,DateTimeImmutable $now): bool {
        return $market['status']==='active'&&!self::hasEnded($market,$now)&&$now>=new DateTimeImmutable($market['starts_at'],new DateTimeZone('UTC'));
    }
}
