<?php
declare(strict_types=1);
namespace MarketSim;

use DateTimeImmutable;

/** 市場規則：升降單位、漲跌停 ±10%、手續費。金額單位都是「分」。 */
final class MarketRules {
    public const TICK_SECONDS = 5;          // 每 5 秒一次報價
    public const EVENT_SECONDS = 90;        // 平均每 90 秒一則新聞（10–15 分鐘約 7–10 則）
    public const EVENT_MIN_SECONDS = 30;
    public const EVENT_MAX_SECONDS = 180;
    public const EVENT_LIMIT_BPS = 180;     // 新聞每次報價最多影響 1.8%（1 bps = 0.01%）
    public const RETURN_LIMIT_BPS = 250;    // 合理價每次最多動 2.5%
    public const STALE_QUOTE_SECONDS = 20;  // 報價超過 20 秒沒更新就不能下單
    public const EVENT_VERSION = 4;
    public const DAILY_LIMIT_BPS = 1000;
    public const FEE_PPM = 399;             // 手續費 0.0399%，無條件進位到分
    public const MAX_FILLS_PER_ORDER = 100;
    public const MAX_PENDING_ORDERS_PER_USER = 20;

    public static function priceAfter(int $price, int $bps): int {
        $bps = max(-self::RETURN_LIMIT_BPS, min(self::RETURN_LIMIT_BPS, $bps));
        $lower = intdiv($price * (10000 - self::RETURN_LIMIT_BPS) + 9999, 10000);
        $upper = intdiv($price * (10000 + self::RETURN_LIMIT_BPS), 10000);
        return max(100, $lower, min($upper, intdiv($price * (10000 + $bps) + 5000, 10000)));
    }

    /** 下一則新聞隔多久：平均 4 分鐘的隨機間隔，展示模式是 20–45 秒。 */
    public static function nextEventGap(\Random\Randomizer $random, bool $lively = false): int {
        if ($lively) return $random->getInt(20, 45);
        return max(self::EVENT_MIN_SECONDS, min(self::EVENT_MAX_SECONDS, (int)round(-log($random->getFloat(PHP_FLOAT_EPSILON, 1.0)) * self::EVENT_SECONDS)));
    }

    public static function fee(int $amount): int { return intdiv($amount * self::FEE_PPM + 999999, 1000000); }

    /** 今天的跌停與漲停價。 */
    public static function band(int $ref): array {
        return [self::ceilTick(max(100, intdiv($ref * (10000 - self::DAILY_LIMIT_BPS) + 9999, 10000))), self::floorTick(intdiv($ref * (10000 + self::DAILY_LIMIT_BPS), 10000))];
    }

    /** 台股升降單位：股價越高，一檔越大。 */
    public static function tick(int $price): int {
        return match (true) { $price < 1000 => 1, $price < 5000 => 5, $price < 10000 => 10, $price < 50000 => 50, $price < 100000 => 100, default => 500 };
    }

    public static function onTick(int $price): bool { return $price % self::tick($price) === 0; }
    public static function floorTick(int $price): int { return $price - $price % self::tick($price); }
    public static function ceilTick(int $price): int { return self::onTick($price) ? $price : self::floorTick($price) + self::tick($price); }
    public static function roundTick(int $price): int { $low = self::floorTick($price); $high = self::ceilTick($price); return $price - $low < $high - $price ? $low : $high; }
    public static function tickUp(int $price): int { return self::ceilTick($price + 1); }
    public static function tickDown(int $price): int { return self::floorTick($price - 1); }
    public static function tradeDate(DateTimeImmutable $now): string { return taipeiDay($now)->format('Y-m-d'); }
}

/** 競賽的開始與結束時間。 */
final class MarketWindow {
    public static function hasEnded(array $competition, DateTimeImmutable $now): bool {
        return $competition['status'] === 'closed' || ($competition['ends_at'] !== null && $now >= utc($competition['ends_at']));
    }
    public static function isActive(array $competition, DateTimeImmutable $now): bool {
        return !self::hasEnded($competition, $now) && $now >= utc($competition['starts_at']);
    }
}

/** 槓桿已停用，統一為 1×（保留工具函式相容既有帳務與舊倉位）。 */
final class Leverage {
    public const LEVELS = [1];
    public static function margin(int $amount, int $leverage): int { return intdiv($amount + $leverage - 1, $leverage); }
    /** 委託要先圈存的錢：自付額 + 手續費。 */
    public static function reserve(int $quantity, int $price, int $leverage): int { return self::margin($quantity * $price, $leverage) + MarketRules::fee($quantity * $price); }
}

/** 把 config/market.php 的公司同步到資料庫；新公司補上過去的報價。 */
final class MarketCatalog {
    public static function sync(Db $db, array $market): void {
        $db->tx(function () use ($db, $market): void {
            $db->lockMarket();
            foreach ($market['companies'] as $symbol => $c) {
                $db->run('INSERT INTO companies(symbol,name,sector_code,sector,initial_price_cents) VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE name=VALUES(name)',
                    [$symbol, $c['name'], $c['sector'], $market['sectors'][$c['sector']], $c['initial_price_cents']]);
                $db->run('INSERT INTO prices(batch_id,symbol,price_cents,change_bps) SELECT b.id,c.symbol,c.initial_price_cents,0 FROM market_batches b JOIN companies c ON c.symbol=?
                    WHERE NOT EXISTS (SELECT 1 FROM prices p WHERE p.batch_id=b.id AND p.symbol=c.symbol)', [$symbol]);
            }
            $db->run('UPDATE companies SET rival_symbol=NULL,rival_ratio_bps=NULL');
            foreach ($market['rivals'] as $symbol => $rival) $db->run('UPDATE companies SET rival_symbol=?,rival_ratio_bps=? WHERE symbol=?', [$rival['symbol'], $rival['ratio_bps'], $symbol]);
            CompanyProfiles::sync($db, $market);
        });
    }
}
