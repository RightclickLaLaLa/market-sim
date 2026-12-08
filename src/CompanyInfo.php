<?php
declare(strict_types=1);
namespace MarketSim;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/** Per-company size, TIDE index math and market-maker depth scaling. */
final class CompanyProfiles {
    public const INDEX_SYMBOL = 'TIDE';
    public const INDEX_NAME = '潮汐指數';
    public const INDEX_BASE = 1000;
    public const DEPTH_MIN_PCT = 40;
    public const DEPTH_MAX_PCT = 250;

    public static function ensureColumns(PDO $db): void { Schema::migrate($db); }

    public static function sync(PDO $db, array $market): void {
        $update = $db->prepare('UPDATE companies SET shares_outstanding=?, volatility_pct=? WHERE symbol=?');
        $ratios = CorporateActions::cumulativeRatios($db);
        foreach ($market['companies'] as $symbol => $c) {
            $update->execute([intdiv((int)($c['shares'] ?? 100000000), $ratios[$symbol] ?? 1), (int)($c['volatility_pct'] ?? 100), $symbol]);
        }
    }

    public static function all(PDO $db): array {
        $out = [];
        foreach ($db->query('SELECT symbol, shares_outstanding, volatility_pct, initial_price_cents FROM companies ORDER BY symbol')->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $out[$c['symbol']] = [
                'shares' => (int)($c['shares_outstanding'] ?? 100000000) ?: 100000000,
                'volatility_pct' => (int)($c['volatility_pct'] ?? 100) ?: 100,
                'initial_price_cents' => (int)$c['initial_price_cents'],
            ];
        }
        return $out;
    }

    public static function depthPct(array $profiles, array $prices): array {
        $caps = [];
        foreach ($prices as $s => $p) $caps[$s] = ($profiles[$s]['shares'] ?? 100000000) * max(1, (int)$p);
        $avg = $caps ? array_sum($caps) / count($caps) : 1;
        $out = [];
        foreach ($caps as $s => $cap) $out[$s] = (int)max(self::DEPTH_MIN_PCT, min(self::DEPTH_MAX_PCT, round(100 * sqrt($cap / $avg))));
        return $out;
    }

    public static function indexCents(array $profiles, array $prices): int {
        $value = 0;
        $base = 0;
        foreach ($profiles as $s => $p) {
            if (!isset($prices[$s])) continue;
            $value += $p['shares'] * (int)$prices[$s];
            $base += $p['shares'] * $p['initial_price_cents'];
        }
        return $base > 0 ? (int)round(self::INDEX_BASE * 100 * $value / $base) : 0;
    }

    public static function weightsBps(array $profiles, array $prices): array {
        $caps = [];
        foreach ($profiles as $s => $p) if (isset($prices[$s])) $caps[$s] = $p['shares'] * (int)$prices[$s];
        $total = array_sum($caps) ?: 1;
        return array_map(fn($c) => (int)round($c * 10000 / $total), $caps);
    }

    public static function volatilityLabel(int $pct): string { return $pct >= 125 ? '高' : ($pct <= 85 ? '低' : '中'); }
}

/**
 * Static company fundamentals (details, products, 12Q statements & dividends) stored cleanly in companies.profile_json
 * instead of 4 separate static tables + v_company_financials.
 */
final class CompanyFundamentals {
    public const LATEST = [2026, 3];
    public const QUARTERS = 12;

    public static function migrate(PDO $db): void { Schema::migrate($db); }

    public static function sync(PDO $db, array $market): void {
        $upd = $db->prepare('UPDATE companies SET profile_json=? WHERE symbol=?');
        $own = !$db->inTransaction();
        if ($own) $db->beginTransaction();
        try {
            foreach ($market['companies'] as $symbol => $c) {
                if (!isset($c['about'])) continue;
                $a = $c['about'];
                $products = [];
                foreach ($a['products'] as $name => $pct) $products[] = ['name' => $name, 'revenue_pct' => (int)$pct];
                usort($products, fn($x, $y) => $y['revenue_pct'] <=> $x['revenue_pct']);
                $rawQ = self::quarters($symbol, $c);
                $quarters = [];
                $years = [];
                foreach ($rawQ as $i => $q) {
                    $years[$q['year']][] = $q['net_income'];
                    $slice = array_slice($rawQ, max(0, $i - 3), min(4, $i + 1));
                    $quarters[] = [
                        'label' => $q['year'] . ' Q' . $q['quarter'],
                        'revenue_yoy_pct' => $i >= 4 ? round(100 * ($q['revenue'] / $rawQ[$i - 4]['revenue'] - 1), 1) : null,
                        'revenue_cents' => $q['revenue'],
                        'gross_profit_cents' => $q['gross'],
                        'operating_income_cents' => $q['operating'],
                        'net_income_cents' => $q['net_income'],
                        'assets_cents' => $q['assets'],
                        'liabilities_cents' => $q['liabilities'],
                        'equity_cents' => $q['assets'] - $q['liabilities'],
                        'cash_cents' => $q['cash'],
                        'operating_cash_flow_cents' => $q['cash_flow'],
                        'revenue_4q_cents' => array_sum(array_column($slice, 'revenue')),
                        'net_income_4q_cents' => array_sum(array_column($slice, 'net_income')),
                    ];
                }
                $dividends = [];
                foreach ($years as $year => $net) {
                    if (count($net) === 4) $dividends[] = ['year' => (int)$year, 'total_cents' => max(0, intdiv(array_sum($net) * $a['payout_pct'], 100))];
                }
                usort($dividends, fn($x, $y) => $y['year'] <=> $x['year']);
                $profile = [
                    'tagline' => $a['tagline'], 'founded_year' => (int)$a['founded'],
                    'city' => $a['city'], 'employees' => (int)$a['employees'],
                    'products' => $products,
                    'quarters' => array_slice(array_reverse($quarters), 0, 5),
                    'dividends' => $dividends,
                ];
                $upd->execute([json_encode($profile, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $symbol]);
            }
            if ($own) $db->commit();
        } catch (\Throwable $e) {
            if ($own && $db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }

    public static function quarters(string $symbol, array $company): array {
        $a = $company['about'];
        $year = $company['shares'] * $company['initial_price_cents'] / $a['price_to_sales'];
        $out = [];
        $wiggle = fn(int $n, string $line) => crc32("$symbol/$n/$line") / 0xffffffff * 2 - 1;
        $season = [.94, .98, 1.02, 1.06];
        for ($back = self::QUARTERS - 1; $back >= 0; $back--) {
            $index = self::LATEST[0] * 4 + self::LATEST[1] - 1 - $back;
            $y = intdiv($index, 4);
            $q = $index % 4 + 1;
            $revenue = $year / 4 * (1 + $a['growth_pct'] / 100) ** ((1.5 - $back) / 4) * $season[$q - 1] * (1 + .03 * $wiggle($index, 'revenue'));
            $margin = $a['margin_pct'] / 100 + .015 * $wiggle($index, 'margin') - ($a['margin_pct'] < 0 ? .02 * $back / 4 : 0);
            $net = $revenue * $margin;
            $assets = $year * $a['assets_to_sales'] * (1 + $a['growth_pct'] / 300) ** (-$back / 4);
            $out[] = [
                'year' => $y, 'quarter' => $q, 'revenue' => (int)round($revenue),
                'gross' => isset($a['gross_pct']) ? (int)round($revenue * ($a['gross_pct'] / 100 + .01 * $wiggle($index, 'gross'))) : null,
                'operating' => (int)round($net > 0 ? $net * 1.24 : $net * .96),
                'net_income' => (int)round($net), 'assets' => (int)round($assets), 'liabilities' => 0,
                'cash' => (int)round($assets * (.11 + .02 * $wiggle($index, 'cash'))),
                'cash_flow' => (int)round($net + $revenue * (.05 + .03 * $wiggle($index, 'flow'))),
            ];
        }
        $equity = (int)round($out[array_key_last($out)]['assets'] * (1 - $a['debt_pct'] / 100));
        for ($i = count($out) - 1; $i >= 0; $i--) {
            $out[$i]['liabilities'] = $out[$i]['assets'] - $equity;
            $net = $out[$i]['net_income'];
            $equity -= $net > 0 ? intdiv($net * (100 - $a['payout_pct']), 100) : $net;
        }
        return $out;
    }

    public static function read(PDO $db, string $symbol): ?array {
        $q = $db->prepare('SELECT shares_outstanding, profile_json FROM companies WHERE symbol=?');
        $q->execute([$symbol]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row || $row['profile_json'] === null) return null;
        $p = json_decode($row['profile_json'], true);
        if (!is_array($p)) return null;
        $shares = max(1, (int)$row['shares_outstanding']);
        $quarters = $p['quarters'] ?? [];
        return [
            'tagline' => $p['tagline'], 'founded_year' => (int)$p['founded_year'],
            'city' => $p['city'], 'employees' => (int)$p['employees'],
            'products' => $p['products'] ?? [],
            'quarters' => $quarters,
            'eps_4q_cents' => $quarters ? round($quarters[0]['net_income_4q_cents'] / $shares, 2) : null,
            'dividends' => array_map(fn($d) => ['year' => (int)$d['year'], 'per_share_cents' => round($d['total_cents'] / $shares, 2)], $p['dividends'] ?? []),
        ];
    }
}

/** Public company insight modal: fundamentals, today's stats, all-time range, top holders and 1-hour flow. */
final class MarketInsight {
    public const TTL = 3;
    public function __construct(private PDO $db) {}

    public function read(mixed $symbol, DateTimeImmutable $now): array {
        $known = $this->rows('SELECT symbol FROM companies');
        if (!is_string($symbol) || !in_array($symbol, [CompanyProfiles::INDEX_SYMBOL, ...array_column($known, 'symbol')], true)) {
            throw new GameError('找不到這檔股票。', 'unknown_symbol', 422);
        }
        $index = $symbol === CompanyProfiles::INDEX_SYMBOL;
        return ResultCache::remember($this->key($symbol), self::TTL, fn() => [
            'symbol' => $symbol,
            'activity' => $this->activity($index ? null : $symbol),
        ] + ($index
            ? ['popular' => $this->popular()]
            : ['company' => CompanyFundamentals::read($this->db, $symbol), 'day' => $this->day($symbol, $now), 'record' => $this->record($symbol), 'holders' => $this->holders($symbol), 'flow' => $this->flow($symbol, $now)]));
    }

    public function changed(string $symbol): void {
        foreach ([$symbol, CompanyProfiles::INDEX_SYMBOL] as $s) ResultCache::forget($this->key($s));
    }

    private function key(string $symbol): string { return 'insight-' . ResultCache::dbName($this->db) . '-' . strtolower($symbol); }

    private function activity(?string $symbol): array {
        $rows = $this->rows(
            "SELECT MAX(o.id) id, u.name, u.avatar, o.symbol, c.name company, o.side, SUM(o.quantity) quantity, SUM(o.amount_cents) amount, MAX(o.created_at) at
             FROM (SELECT id, membership_id, symbol, side, quantity, amount_cents, created_at, instruction_id FROM orders WHERE source='user'" . ($symbol ? ' AND symbol=?' : '') . " ORDER BY id DESC LIMIT 200) o
             JOIN memberships m ON m.id=o.membership_id JOIN users u ON u.id=m.user_id JOIN companies c ON c.symbol=o.symbol
             GROUP BY u.name, u.avatar, o.symbol, c.name, o.side, COALESCE(o.instruction_id, -o.id) ORDER BY id DESC LIMIT 10",
            $symbol ? [$symbol] : []
        );
        return array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['name'], 'avatar' => $r['avatar'], 'symbol' => $r['symbol'], 'company' => $r['company'], 'side' => $r['side'], 'quantity' => (int)$r['quantity'], 'amount_cents' => (int)$r['amount'], 'at' => $this->iso($r['at'])], $rows);
    }

    private function popular(): array {
        return array_map(fn($r) => ['symbol' => $r['symbol'], 'players' => (int)$r['n']], $this->rows(
            "SELECT p.symbol, COUNT(*) n FROM positions p JOIN memberships m ON m.id=p.membership_id JOIN users u ON u.id=m.user_id
             WHERE m.competition_id=1 AND p.quantity>0 AND u.role<>'bot' GROUP BY p.symbol ORDER BY n DESC, p.symbol"
        ));
    }

    private function day(string $symbol, DateTimeImmutable $now): ?array {
        $from = (new DateTimeImmutable(MarketRules::tradeDate($now), new DateTimeZone('Asia/Taipei')))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $r = $this->rows(
            "SELECT MAX(high_cents) high, MIN(low_cents) low,
                    (SELECT open_cents FROM price_bars WHERE competition_id=1 AND symbol=? AND timeframe='1h' AND bucket_at>=? ORDER BY bucket_at LIMIT 1) open,
                    (SELECT COALESCE(SUM(volume),0) FROM price_bars WHERE competition_id=1 AND symbol=? AND timeframe='1m' AND bucket_at>=?) volume
             FROM price_bars WHERE competition_id=1 AND symbol=? AND timeframe='1h' AND bucket_at>=?",
            [$symbol, $from, $symbol, $from, $symbol, $from]
        )[0];
        return $r['high'] === null ? null : ['open_cents' => (int)$r['open'], 'high_cents' => (int)$r['high'], 'low_cents' => (int)$r['low'], 'volume' => (int)$r['volume']];
    }

    private function record(string $symbol): ?array {
        $r = $this->rows("SELECT MAX(high_cents) high, MIN(low_cents) low FROM price_bars WHERE competition_id=1 AND symbol=? AND timeframe='1h'", [$symbol])[0];
        return $r['high'] === null ? null : ['high_cents' => (int)$r['high'], 'low_cents' => (int)$r['low']];
    }

    private function holders(string $symbol): array {
        $rows = $this->rows(
            "SELECT RANK() OVER (ORDER BY p.quantity DESC) place, COUNT(*) OVER () total, u.name, u.avatar, p.quantity, p.quantity*q.price_cents value, p.cost_basis_cents cost
             FROM positions p JOIN memberships m ON m.id=p.membership_id JOIN users u ON u.id=m.user_id JOIN v_latest_quotes q ON q.symbol=p.symbol AND q.competition_id=m.competition_id
             WHERE p.symbol=? AND p.quantity>0 AND m.competition_id=1 AND u.role<>'bot' ORDER BY p.quantity DESC, u.id LIMIT 5",
            [$symbol]
        );
        return ['total' => (int)($rows[0]['total'] ?? 0), 'top' => array_map(fn($r) => ['place' => (int)$r['place'], 'name' => $r['name'], 'avatar' => $r['avatar'], 'quantity' => (int)$r['quantity'], 'value_cents' => (int)$r['value'], 'return_pct' => round(((int)$r['value'] - (int)$r['cost']) * 100 / max(1, (int)$r['cost']), 2)], $rows)];
    }

    private function flow(string $symbol, DateTimeImmutable $now): array {
        $from = $now->setTimezone(new DateTimeZone('UTC'))->modify('-1 hour')->format('Y-m-d H:i:s');
        $rows = $this->rows(
            "WITH f AS (SELECT buyer_membership_id b, seller_membership_id s, price_cents*quantity amount FROM trade_fills WHERE competition_id=1 AND symbol=? AND created_at>=?),
                  t AS (SELECT b id, SUM(amount) bought, 0 sold FROM f GROUP BY b UNION ALL SELECT s, 0, SUM(amount) FROM f GROUP BY s)
             SELECT COALESCE(u.bot_kind,'player') kind, SUM(t.bought) bought, SUM(t.sold) sold
             FROM t JOIN memberships m ON m.id=t.id JOIN users u ON u.id=m.user_id GROUP BY COALESCE(u.bot_kind,'player')",
            [$symbol, $from]
        );
        return array_map(fn($r) => ['kind' => $r['kind'], 'bought_cents' => (int)$r['bought'], 'sold_cents' => (int)$r['sold']], $rows);
    }

    private function iso(string $at): string { return (new DateTimeImmutable($at, new DateTimeZone('UTC')))->format(DATE_ATOM); }
    private function rows(string $sql, array $params = []): array { $q = $this->db->prepare($sql); $q->execute($params); return $q->fetchAll(PDO::FETCH_ASSOC); }
}
