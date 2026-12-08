<?php
declare(strict_types=1);
namespace MarketSim;

use DateTimeImmutable;

/** 公司規模：市值決定它在潮汐指數的權重，也決定掛單有多厚（要多少錢才推得動）。 */
final class CompanyProfiles {
    public const INDEX_SYMBOL = 'TIDE';
    public const INDEX_NAME = '潮汐指數';
    public const INDEX_BASE = 1000;
    /** 大盤 ETF：買一股等於一次買其他九家公司。算指數時要排除它，才不會重複計算。 */
    public const ETF_SYMBOL = 'NEXO';

    /** 股數與波動度以 config/market.php 為準；合過股的要除以倍數。 */
    public static function sync(Db $db, array $market): void {
        $ratios = CorporateActions::cumulativeRatios($db);
        foreach ($market['companies'] as $symbol => $c) $db->run('UPDATE companies SET shares_outstanding=?,volatility_pct=? WHERE symbol=?', [intdiv($c['shares'] ?? 100000000, $ratios[$symbol] ?? 1), $c['volatility_pct'] ?? 100, $symbol]);
    }

    public static function all(Db $db): array {
        return array_column($db->rows('SELECT symbol,shares_outstanding shares,volatility_pct,initial_price_cents FROM companies ORDER BY symbol'), null, 'symbol');
    }

    /** 掛單厚度（%）：和市值的平方根成正比，平均是 100，限制在 40–320（讓小型股更有感、權值股夠厚）。 */
    public static function depthPct(array $profiles, array $prices): array {
        $caps = self::caps($profiles, $prices);
        $average = array_sum($caps) / max(1, count($caps));
        return array_map(fn($cap) => (int)max(40, min(320, round(100 * sqrt($cap / $average)))), $caps);
    }

    /** ETF 淨值：成分公司現在市值 ÷ 起始市值 × ETF 的起始價。 */
    public static function navCents(array $profiles, array $prices): int {
        return (int)round($profiles[self::ETF_SYMBOL]['initial_price_cents'] * self::indexCents($profiles, $prices) / (self::INDEX_BASE * 100));
    }

    /** 潮汐指數 = 九家公司現在市值 ÷ 起始市值 × 1000 點。 */
    public static function indexCents(array $profiles, array $prices): int {
        unset($prices[self::ETF_SYMBOL]);
        $base = array_sum(self::caps($profiles, array_intersect_key(array_map(fn($p) => $p['initial_price_cents'], $profiles), $prices)));
        return $base ? (int)round(self::INDEX_BASE * 100 * array_sum(self::caps($profiles, $prices)) / $base) : 0;
    }

    /** 每家公司佔指數的比重（bps）；ETF 本身是 0。 */
    public static function weightsBps(array $profiles, array $prices): array {
        $caps = self::caps($profiles, $prices);
        if (isset($caps[self::ETF_SYMBOL])) $caps[self::ETF_SYMBOL] = 0;
        return array_map(fn($cap) => (int)round($cap * 10000 / max(1, array_sum($caps))), $caps);
    }

    private static function caps(array $profiles, array $prices): array {
        $caps = [];
        foreach ($profiles as $symbol => $p) if (isset($prices[$symbol])) $caps[$symbol] = $p['shares'] * $prices[$symbol];
        return $caps;
    }

    public static function volatilityLabel(int $pct): string { return match (true) { $pct >= 125 => '高', $pct <= 85 => '低', default => '中' }; }
}

/** 虛構的公司資料：從 config/market.php 的幾個數字推算出 12 季財報，存在 companies.profile_json。 */
final class CompanyFundamentals {
    public const LATEST = [2026, 3];
    public const QUARTERS = 12;

    public static function sync(Db $db, array $market): void {
        foreach ($market['companies'] as $symbol => $c) if (isset($c['about'])) $db->run('UPDATE companies SET profile_json=? WHERE symbol=?', [json(self::profile($symbol, $c)), $symbol]);
    }

    private static function profile(string $symbol, array $company): array {
        $a = $company['about'];
        arsort($a['products']);
        $raw = self::quarters($symbol, $company);
        $quarters = $years = $dividends = [];
        foreach ($raw as $i => $q) {
            $years[$q['year']][] = $q['net_income'];
            $lastFour = array_slice($raw, max(0, $i - 3), min(4, $i + 1));
            $quarters[] = ['label' => "{$q['year']} Q{$q['quarter']}", 'revenue_yoy_pct' => $i >= 4 ? round(100 * ($q['revenue'] / $raw[$i - 4]['revenue'] - 1), 1) : null,
                'revenue_cents' => $q['revenue'], 'gross_profit_cents' => $q['gross'], 'operating_income_cents' => $q['operating'], 'net_income_cents' => $q['net_income'],
                'assets_cents' => $q['assets'], 'liabilities_cents' => $q['liabilities'], 'equity_cents' => $q['assets'] - $q['liabilities'], 'cash_cents' => $q['cash'], 'operating_cash_flow_cents' => $q['cash_flow'],
                'revenue_4q_cents' => array_sum(array_column($lastFour, 'revenue')), 'net_income_4q_cents' => array_sum(array_column($lastFour, 'net_income'))];
        }
        krsort($years);
        foreach ($years as $year => $net) if (count($net) === 4) $dividends[] = ['year' => $year, 'total_cents' => max(0, intdiv(array_sum($net) * $a['payout_pct'], 100))];
        return ['tagline' => $a['tagline'], 'founded_year' => $a['founded'], 'city' => $a['city'], 'employees' => $a['employees'],
            'products' => array_map(fn($name, $pct) => ['name' => $name, 'revenue_pct' => $pct], array_keys($a['products']), $a['products']), 'quarters' => array_slice(array_reverse($quarters), 0, 5), 'dividends' => $dividends];
    }

    /** 每季數字：年營收 = 市值 ÷ 股價營收比，再加上成長率、淡旺季和固定的小波動（用代號雜湊，每次算都一樣）。 */
    private static function quarters(string $symbol, array $company): array {
        $a = $company['about'];
        $sales = $company['shares'] * $company['initial_price_cents'] / $a['price_to_sales'];
        $out = [];
        for ($back = self::QUARTERS - 1; $back >= 0; $back--) {
            $index = self::LATEST[0] * 4 + self::LATEST[1] - 1 - $back;
            $wiggle = fn(string $line) => crc32("$symbol/$index/$line") / 0xffffffff * 2 - 1;
            $revenue = $sales / 4 * (1 + $a['growth_pct'] / 100) ** ((1.5 - $back) / 4) * [.94, .98, 1.02, 1.06][$index % 4] * (1 + .03 * $wiggle('revenue'));
            $net = $revenue * ($a['margin_pct'] / 100 + .015 * $wiggle('margin') - ($a['margin_pct'] < 0 ? .02 * $back / 4 : 0));
            $assets = $sales * $a['assets_to_sales'] * (1 + $a['growth_pct'] / 300) ** (-$back / 4);
            $out[] = ['year' => intdiv($index, 4), 'quarter' => $index % 4 + 1] + array_map(fn($v) => $v === null ? null : (int)round($v), [
                'revenue' => $revenue, 'gross' => isset($a['gross_pct']) ? $revenue * ($a['gross_pct'] / 100 + .01 * $wiggle('gross')) : null, 'operating' => $net > 0 ? $net * 1.24 : $net * .96, 'net_income' => $net,
                'assets' => $assets, 'cash' => $assets * (.11 + .02 * $wiggle('cash')), 'cash_flow' => $net + $revenue * (.05 + .03 * $wiggle('flow'))]);
        }
        // 淨值從最新一季往回推：上一季淨值 = 這一季淨值 − 留下來的獲利
        $equity = (int)round(end($out)['assets'] * (1 - $a['debt_pct'] / 100));
        for ($i = self::QUARTERS - 1; $i >= 0; $i--) {
            $net = $out[$i]['net_income'];
            $out[$i]['liabilities'] = $out[$i]['assets'] - $equity;
            $equity -= $net > 0 ? intdiv($net * (100 - $a['payout_pct']), 100) : $net;
        }
        return $out;
    }

    public static function read(Db $db, string $symbol): ?array {
        $row = $db->row('SELECT shares_outstanding shares,profile_json FROM companies WHERE symbol=? AND profile_json IS NOT NULL', [$symbol]);
        if (!$row) return null;
        $p = json_decode($row['profile_json'], true);
        return ['eps_4q_cents' => round($p['quarters'][0]['net_income_4q_cents'] / $row['shares'], 2),
            'dividends' => array_map(fn($d) => ['year' => $d['year'], 'per_share_cents' => round($d['total_cents'] / $row['shares'], 2)], $p['dividends'])] + $p;
    }
}

/** 公司頁：公司資料、今日與歷史高低、誰持有最多、最近一小時誰在買賣。 */
final class MarketInsight {
    public const TTL = 3;
    private const PLAYERS = "FROM positions p JOIN memberships m ON m.id=p.membership_id AND m.competition_id=1 JOIN users u ON u.id=m.user_id AND u.role<>'bot'";
    public function __construct(private Db $db) {}

    public function read(mixed $symbol, DateTimeImmutable $now): array {
        $index = $symbol === CompanyProfiles::INDEX_SYMBOL;
        if (!$index && (!is_string($symbol) || !$this->db->row('SELECT 1 FROM companies WHERE symbol=?', [$symbol]))) throw new GameError('找不到這檔股票。', 'unknown_symbol');
        return ResultCache::remember($this->key($symbol), self::TTL, fn() => ['symbol' => $symbol, 'activity' => $this->activity($index ? null : $symbol)] + ($index ? ['popular' => $this->popular()] : [
            'company' => CompanyFundamentals::read($this->db, $symbol), 'day' => $this->range($symbol, stamp(taipeiDay($now))), 'record' => $this->range($symbol, '2000-01-01'), 'holders' => $this->holders($symbol), 'flow' => $this->flow($symbol, $now)]));
    }

    public function changed(string $symbol): void { foreach ([$symbol, CompanyProfiles::INDEX_SYMBOL] as $s) ResultCache::forget($this->key($s)); }
    private function key(string $symbol): string { return 'insight-' . ResultCache::dbName($this->db) . '-' . strtolower($symbol); }

    /** 最近 10 筆玩家買賣；同一張委託分多次成交會合成一筆。 */
    private function activity(?string $symbol): array {
        $rows = $this->db->rows("SELECT MAX(o.id) id,u.name,u.avatar,o.symbol,c.name company,o.side,SUM(o.quantity) quantity,SUM(o.amount_cents) amount_cents,MAX(o.created_at) at
            FROM (SELECT * FROM orders WHERE source='user' AND symbol=COALESCE(?,symbol) ORDER BY id DESC LIMIT 200) o JOIN memberships m ON m.id=o.membership_id JOIN users u ON u.id=m.user_id JOIN companies c ON c.symbol=o.symbol
            GROUP BY u.name,u.avatar,o.symbol,c.name,o.side,o.instruction_id ORDER BY id DESC LIMIT 10", [$symbol]);
        return array_map(fn($r) => ['quantity' => (int)$r['quantity'], 'amount_cents' => (int)$r['amount_cents'], 'at' => iso($r['at'])] + $r, $rows);
    }

    private function popular(): array { return $this->db->rows('SELECT p.symbol,COUNT(*) players ' . self::PLAYERS . ' WHERE p.quantity>0 GROUP BY p.symbol ORDER BY players DESC,p.symbol'); }

    /** 某個時間以來的開盤、最高、最低、成交量。 */
    private function range(string $symbol, string $from): ?array {
        $r = $this->db->row("SELECT CAST(SUBSTRING_INDEX(GROUP_CONCAT(open_cents ORDER BY bucket_at),',',1) AS SIGNED) open_cents,MAX(high_cents) high_cents,MIN(low_cents) low_cents,SUM(volume) volume FROM price_bars WHERE competition_id=1 AND symbol=? AND n>0 AND bucket_at>=?", [$symbol, $from]);
        return $r['high_cents'] === null ? null : ['volume' => (int)$r['volume']] + $r;
    }

    private function holders(string $symbol): array {
        $rows = $this->db->rows('SELECT RANK() OVER (ORDER BY p.quantity DESC) place,COUNT(*) OVER () total,u.name,u.avatar,p.quantity,p.quantity*q.price_cents value_cents,p.cost_basis_cents cost ' . self::PLAYERS . '
            JOIN v_latest_quotes q ON q.symbol=p.symbol WHERE p.symbol=? AND p.quantity>0 ORDER BY p.quantity DESC,u.id LIMIT 5', [$symbol]);
        $bots = $this->db->row("SELECT COALESCE(SUM(p.quantity),0) quantity,COALESCE(SUM(p.quantity*q.price_cents),0) value_cents FROM positions p
            JOIN memberships m ON m.id=p.membership_id AND m.competition_id=1 JOIN users u ON u.id=m.user_id AND u.role='bot'
            JOIN v_latest_quotes q ON q.symbol=p.symbol WHERE p.symbol=? AND p.quantity>0", [$symbol]) ?: ['quantity' => 0, 'value_cents' => 0];
        return ['total' => $rows[0]['total'] ?? 0,
            'bots' => ['quantity' => (int)$bots['quantity'], 'value_cents' => (int)$bots['value_cents']],
            'top' => array_map(fn($r) => array_diff_key($r, ['total' => 1, 'cost' => 1]) + ['return_pct' => round(($r['value_cents'] - $r['cost']) * 100 / max(1, $r['cost']), 2)], $rows)];
    }

    /** 最近一小時，玩家和各種機器人各買賣了多少錢。 */
    private function flow(string $symbol, DateTimeImmutable $now): array {
        $rows = $this->db->rows("WITH f AS (SELECT * FROM trade_fills WHERE competition_id=1 AND symbol=? AND created_at>=?)
            SELECT COALESCE(u.bot_kind,'player') kind,SUM(t.bought) bought,SUM(t.sold) sold FROM (SELECT buyer_membership_id id,price_cents*quantity bought,0 sold FROM f UNION ALL SELECT seller_membership_id,0,price_cents*quantity FROM f) t
            JOIN memberships m ON m.id=t.id JOIN users u ON u.id=m.user_id GROUP BY kind", [$symbol, stamp($now->modify('-1 hour'))]);
        return array_map(fn($r) => ['kind' => $r['kind'], 'bought_cents' => (int)$r['bought'], 'sold_cents' => (int)$r['sold']], $rows);
    }
}
