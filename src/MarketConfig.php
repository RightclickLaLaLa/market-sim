<?php
declare(strict_types=1);
namespace MarketSim;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/** Core market constants, TWSE tick grid, ±10% daily limits and broker fee math. */
final class MarketRules {
    public const TICK_SECONDS = 5;
    public const EVENT_SECONDS = 240;
    public const EVENT_MIN_SECONDS = 45;
    public const EVENT_MAX_SECONDS = 720;
    public const EVENT_LIMIT_BPS = 180;
    public const RETURN_LIMIT_BPS = 250;
    public const STALE_QUOTE_SECONDS = 20;
    public const EVENT_VERSION = 4;
    public const DAILY_LIMIT_BPS = 1000;
    public const FEE_PPM = 399;
    public const MAX_FILLS_PER_ORDER = 50;

    public static function priceAfter(int $price, int $bps): int {
        $bps = max(-self::RETURN_LIMIT_BPS, min(self::RETURN_LIMIT_BPS, $bps));
        $rounded = intdiv($price * (10000 + $bps) + 5000, 10000);
        $lower = intdiv($price * (10000 - self::RETURN_LIMIT_BPS) + 9999, 10000);
        $upper = intdiv($price * (10000 + self::RETURN_LIMIT_BPS), 10000);
        return max(100, $lower, min($upper, $rounded));
    }

    public static function nextEventGap(\Random\Randomizer $random, bool $lively = false): int {
        if ($lively) return $random->getInt(20, 45);
        $u = $random->getFloat(PHP_FLOAT_EPSILON, 1.0);
        return max(self::EVENT_MIN_SECONDS, min(self::EVENT_MAX_SECONDS, (int)round(-log($u) * self::EVENT_SECONDS)));
    }

    public static function fee(int $amountCents): int {
        return $amountCents <= 0 ? 0 : intdiv($amountCents * self::FEE_PPM + 999999, 1000000);
    }

    public static function band(int $refCents): array {
        return [
            self::ceilTick(max(100, intdiv($refCents * (10000 - self::DAILY_LIMIT_BPS) + 9999, 10000))),
            self::floorTick(intdiv($refCents * (10000 + self::DAILY_LIMIT_BPS), 10000)),
        ];
    }

    public static function tick(int $priceCents): int {
        return match (true) {
            $priceCents < 1000 => 1, $priceCents < 5000 => 5, $priceCents < 10000 => 10,
            $priceCents < 50000 => 50, $priceCents < 100000 => 100, default => 500,
        };
    }

    public static function onTick(int $priceCents): bool { return $priceCents % self::tick($priceCents) === 0; }
    public static function floorTick(int $priceCents): int { return $priceCents - $priceCents % self::tick($priceCents); }
    public static function ceilTick(int $priceCents): int { $t = self::tick($priceCents); $r = $priceCents % $t; return $r === 0 ? $priceCents : $priceCents + $t - $r; }
    public static function roundTick(int $priceCents): int { $lo = self::floorTick($priceCents); $hi = self::ceilTick($priceCents); return $priceCents - $lo < $hi - $priceCents ? $lo : $hi; }
    public static function tickUp(int $priceCents): int { return self::ceilTick($priceCents + 1); }
    public static function tickDown(int $priceCents): int { return self::floorTick($priceCents - 1); }
    public static function tradeDate(DateTimeImmutable $now): string { return $now->setTimezone(new DateTimeZone('Asia/Taipei'))->format('Y-m-d'); }
}

final class MarketWindow {
    public static function hasEnded(array $market, DateTimeImmutable $now): bool {
        return $market['status'] === 'closed' || ($market['ends_at'] !== null && $now >= new DateTimeImmutable($market['ends_at'], new DateTimeZone('UTC')));
    }
    public static function isActive(array $market, DateTimeImmutable $now): bool {
        return $market['status'] === 'active' && !self::hasEnded($market, $now) && $now >= new DateTimeImmutable($market['starts_at'], new DateTimeZone('UTC'));
    }
}

/** Margin leverage tiers (1x, 2x, 3x or 5x). DB CHECK constraints live in database/schema.sql. */
final class Leverage {
    public const LEVELS = [1, 2, 3, 5];
    public static function migrate(PDO $db): void { Schema::migrate($db); }
    public static function margin(int $amountCents, int $leverage): int {
        return $leverage <= 1 ? $amountCents : intdiv($amountCents + $leverage - 1, $leverage);
    }
}

/** Synchronizes companies, rival links, shares/volatility and initial backfill quotes from config/market.php. */
final class MarketCatalog {
    public static function sync(PDO $db, array $market): void {
        $own = !$db->inTransaction();
        if ($own) $db->beginTransaction();
        try {
            $db->query('SELECT id FROM competitions ORDER BY id FOR UPDATE')->fetchAll(PDO::FETCH_COLUMN);
            $insComp = $db->prepare('INSERT INTO companies(symbol,name,sector_code,sector,initial_price_cents) VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE name=VALUES(name)');
            $insHist = $db->prepare('INSERT INTO prices(batch_id,symbol,price_cents,change_bps,noise_bps,event_bps) SELECT b.id,c.symbol,c.initial_price_cents,0,0,0 FROM market_batches b CROSS JOIN companies c WHERE c.symbol=? ON DUPLICATE KEY UPDATE price_cents=prices.price_cents');
            foreach ($market['companies'] as $symbol => $company) {
                $insComp->execute([$symbol, $company['name'], $company['sector'], $market['sectors'][$company['sector']], $company['initial_price_cents']]);
                $insHist->execute([$symbol]);
            }
            $updRival = $db->prepare('UPDATE companies SET rival_symbol=?, rival_ratio_bps=? WHERE symbol=?');
            foreach ($market['rivals'] as $symbol => $rival) {
                $updRival->execute([$rival['symbol'], $rival['ratio_bps'], $symbol]);
            }
            CompanyProfiles::sync($db, $market);
            if ($own) $db->commit();
        } catch (\Throwable $e) {
            if ($own && $db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }
}

/** Atomically renames ticker symbols across every table and event JSON payload under the market lock. */
final class SymbolRename {
    public static function apply(PDO $db, array $renames): array {
        $known = $db->query('SELECT symbol FROM companies')->fetchAll(PDO::FETCH_COLUMN);
        $renames = array_filter($renames, fn($old) => in_array($old, $known, true), ARRAY_FILTER_USE_KEY);
        if (!$renames) return [];
        foreach ($renames as $new) {
            if (!preg_match('/^[A-Z][A-Z0-9]{0,7}$/D', $new) || in_array($new, $known, true)) throw new \RuntimeException("Cannot rename a stock to $new.");
        }
        if (count(array_unique($renames)) !== count($renames)) throw new \RuntimeException('Two stocks cannot share a symbol.');
        $columns = $db->query("SELECT c.TABLE_NAME, c.COLUMN_NAME FROM information_schema.COLUMNS c JOIN information_schema.TABLES t ON t.TABLE_SCHEMA=c.TABLE_SCHEMA AND t.TABLE_NAME=c.TABLE_NAME
            WHERE c.TABLE_SCHEMA=DATABASE() AND t.TABLE_TYPE='BASE TABLE' AND c.COLUMN_NAME IN ('symbol','rival_symbol') ORDER BY 1,2")->fetchAll(PDO::FETCH_NUM);
        $case = 'CASE %s' . str_repeat(' WHEN ? THEN ?', count($renames)) . ' END';
        $in = implode(',', array_fill(0, count($renames), '?'));
        $pairs = [];
        foreach ($renames as $old => $new) array_push($pairs, $old, $new);
        $changed = [];
        $db->beginTransaction();
        try {
            $db->query('SELECT id FROM competitions ORDER BY id FOR UPDATE')->fetchAll();
            $before = array_filter(IntegrityAudit::run($db));
            $db->exec('SET FOREIGN_KEY_CHECKS=0,@market_rescale=1,@market_rename=1');
            try {
                foreach ($columns as [$table, $column]) {
                    $q = $db->prepare("UPDATE `$table` SET `$column`=" . sprintf($case, "`$column`") . " WHERE `$column` IN ($in)");
                    $q->execute([...$pairs, ...array_keys($renames)]);
                    $changed["$table.$column"] = $q->rowCount();
                }
                foreach ($renames as $old => $new) {
                    $q = $db->prepare('UPDATE game_events SET payload=REPLACE(CAST(payload AS CHAR),?,?) WHERE CAST(payload AS CHAR) LIKE ?');
                    $q->execute(["\"$old\"", "\"$new\"", "%\"$old\"%"]);
                    $changed['game_events.payload'] = ($changed['game_events.payload'] ?? 0) + $q->rowCount();
                }
            } finally {
                $db->exec('SET FOREIGN_KEY_CHECKS=1,@market_rescale=NULL,@market_rename=NULL');
            }
            $after = array_filter(IntegrityAudit::run($db));
            if ($after != $before) throw new \RuntimeException('Symbol rename undone, the audit changed: ' . json_encode(['before' => $before, 'after' => $after]));
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
        GameService::publicChanged($db);
        return $changed;
    }
}
