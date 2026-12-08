<?php
declare(strict_types=1);
namespace MarketSim;

use DateTimeImmutable;

/**
 * 市場時鐘：市場時間可以比真實時間快（最多 120 倍），方便在課堂上看完一整天。
 * 市場時間 = clock_sim_at +（真實時間 − clock_real_at）× clock_rate。
 * 換倍率時從當下接續，時間不會倒退（資料庫觸發器也會擋）。登入限制、稽核紀錄仍用真實時間。
 */
final class MarketClock {
    public const RATES = [1, 2, 5, 10, 30, 60, 120];

    public static function at(array $comp, DateTimeImmutable $real): DateTimeImmutable {
        if (($comp['clock_sim_at'] ?? null) === null) return $real->setTimezone(new \DateTimeZone('UTC'));
        $elapsed = (self::micros($real) - self::micros(utc($comp['clock_real_at']))) * self::rate($comp);
        return utc($comp['clock_sim_at'])->modify(sprintf('%+d microseconds', $elapsed));
    }

    public static function now(Db $db, ?DateTimeImmutable $real = null): DateTimeImmutable {
        return self::at($db->row('SELECT clock_rate,clock_real_at,clock_sim_at FROM competitions WHERE id=1') ?? [], $real ?? \utcNow());
    }

    public static function rate(array $comp): int { return max(1, $comp['clock_rate'] ?? 1); }
    /** 真實的幾秒等於市場的幾秒。 */
    public static function seconds(array $comp, int $wallSeconds): int { return $wallSeconds * self::rate($comp); }

    public static function view(array $comp, DateTimeImmutable $real): array {
        $market = self::at($comp, $real);
        return ['rate' => self::rate($comp), 'market_time' => stamp($market, 'Y-m-d\TH:i:s.vP'), 'wall_time' => stamp($real, 'Y-m-d\TH:i:s.vP'), 'ahead_seconds' => intdiv(self::micros($market) - self::micros($real), 1000000)];
    }

    /** 管理員調整倍率。 */
    public static function setRate(Db $db, int $actor, int $rate, string $reason, DateTimeImmutable $real): array {
        if (!in_array($rate, self::RATES, true)) throw new GameError('倍率須為 ' . implode('、', self::RATES) . ' 其中之一。', 'invalid_clock_rate');
        $reason = Check::reason($reason);
        $comp = $db->tx(function () use ($db, $actor, $rate, $reason, $real): array {
            $comp = $db->lockMarket();
            Check::admin($db, $actor);
            if (!$comp) throw new GameError('市場尚未建立。', 'competition_missing', 409);
            if ($rate === self::rate($comp)) return $comp;
            [$realAt, $simAt] = [stamp($real, 'Y-m-d H:i:s.v'), stamp(self::at($comp, $real), 'Y-m-d H:i:s.v')];
            $db->run('UPDATE competitions SET clock_rate=?,clock_real_at=?,clock_sim_at=? WHERE id=1', [$rate, $realAt, $simAt]);
            $db->insert('audit_log', ['category' => 'clock', 'user_id' => $actor, 'created_at' => $realAt,
                'meta' => json(['old_rate' => self::rate($comp), 'new_rate' => $rate, 'reason' => $reason, 'real_at' => $realAt, 'sim_at' => $simAt])]);
            return $db->lockMarket();
        });
        GameService::publicChanged($db);
        return self::view($comp, $real);
    }

    public static function history(Db $db, int $limit = 20): array {
        $iso = fn(string $t) => str_replace(' ', 'T', $t) . 'Z';
        return array_map(function (array $r) use ($iso): array {
            $m = json_decode($r['meta'], true);
            return ['old_rate' => $m['old_rate'], 'new_rate' => $m['new_rate'], 'reason' => $m['reason'], 'actor' => $r['actor'], 'wall_time' => $iso($m['real_at']), 'market_time' => $iso($m['sim_at'])];
        }, $db->rows("SELECT a.meta,u.name actor FROM audit_log a JOIN users u ON u.id=a.user_id WHERE a.category='clock' ORDER BY a.id DESC LIMIT " . max(1, min(100, $limit))));
    }

    private static function micros(DateTimeImmutable $t): int { return $t->getTimestamp() * 1000000 + (int)$t->format('u'); }
}
