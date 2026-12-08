<?php
declare(strict_types=1);
namespace MarketSim;

use DateTimeImmutable;
use Random\Randomizer;

/**
 * 五個機器人讓市場隨時有人買賣。它們和玩家一樣有現金、股票、手續費，走同一個撮合引擎，但不列入排名。
 * 造市商在合理價附近掛買賣單；散戶隨機買賣；動能派追漲殺跌；價值派低買高賣；恐慌賣壓遇到大利空就拋售。
 */
final class MarketBots {
    public const BOTS = [
        'market_maker' => ['name' => '造市商', 'cash' => 2000000000, 'stock_value' => 300000000, 'description' => '在合理價上下掛 10 檔買賣單，提供流動性'],
        'noise' => ['name' => '散戶', 'cash' => 500000000, 'stock_value' => 50000000, 'description' => '隨機小額市價單，讓價格持續成交'],
        'momentum' => ['name' => '動能派', 'cash' => 100000000, 'stock_value' => 10000000, 'description' => '近 1 分鐘漲跌達 2% 以上時順勢追買或追賣'],
        'value' => ['name' => '價值派', 'cash' => 100000000, 'stock_value' => 10000000, 'description' => '價格偏離基本面錨點 4% 以上時反向操作，偏離越多下單越大'],
        'panic' => ['name' => '恐慌賣壓', 'cash' => 100000000, 'stock_value' => 20000000, 'description' => '遇到重大利空、單日跌破 7.5% 或 1 分鐘急跌 5% 時拋售（附 120 秒冷卻）'],
    ];
    /** 造市商每一檔離中心價多遠（百萬分之一）：0.05% 到 10%。 */
    public const LADDER_PPM = [500, 1500, 4000, 8000, 15000, 25000, 40000, 60000, 80000, 100000];
    private const UNIT_PPM = 15000;         // 機器人基準單筆量（平均市值約 3 萬元，讓三派真的推得動盤）
    /** 大約幾位玩家同時把起始資金全部投入，才能把一檔股票推到漲停。數字越小，玩家越容易影響股價。 */
    public const PLAYERS_TO_LIMIT = 4;
    public const BOT_NOTIONAL_PER_PCT_CENTS = 2000000;
    public const CENTRE_PULL_PCT = 70;      // 造市商每次把價格往合理價拉近 70%，縮短套利延遲
    public const NOISE_CHANCE_PCT = 60;
    public const INVENTORY_SKEW_BPS = 180;  // 庫存偏離目標太多就調價（最大 ±1.8%）
    public const MAX_STAKE_MULTIPLE = 2;    // 持股超過起始的兩倍就不再買
    public const BUY_CASH_FLOOR_PCT = 25;   // 現金剩不到 25% 就不再買

    private int $depth = 100;
    private int $perPct = 0;
    private ?array $recent = null;
    public function __construct(private Db $db, private TradingEngine $engine, private Randomizer $random = new Randomizer()) {}

    /** 建立機器人帳號，並發給每檔股票的起始持股（只發一次）。 */
    public static function ensure(Db $db): void {
        $db->tx(function () use ($db): void {
            $db->lockMarket();
            foreach (self::BOTS as $kind => $bot) {
                $user = $db->value('SELECT id FROM users WHERE bot_kind=?', [$kind]) ?? $db->insert('users', ['name' => $bot['name'], 'password_hash' => '!bot-no-login', 'role' => 'bot', 'bot_kind' => $kind]);
                $mid = $db->value('SELECT id FROM memberships WHERE competition_id=1 AND user_id=?', [$user]);
                if (!$mid) {
                    $mid = $db->insert('memberships', ['competition_id' => 1, 'user_id' => $user, 'cash_cents' => $bot['cash'], 'initial_cash_cents' => $bot['cash']]);
                    $db->insert('cash_ledger', ['membership_id' => $mid, 'entry_type' => 'initial', 'delta_cents' => $bot['cash'], 'balance_after_cents' => $bot['cash']]);
                }
                $db->run('INSERT IGNORE INTO positions(membership_id,symbol,quantity,cost_basis_cents) SELECT ?,symbol,CEIL(?/price_cents),CEIL(?/price_cents)*price_cents FROM v_latest_quotes', [$mid, $bot['stock_value'], $bot['stock_value']]);
            }
        });
    }

    /** 依近 15 分鐘活躍玩家數動態縮放盤口深度：人少維持好拉（4 人基準），30 人以上自動加厚避免瞬間空盤。 */
    public static function effectivePlayers(Db $db, DateTimeImmutable $now): int {
        $since = stamp($now->modify('-15 minutes'));
        $active = (int)$db->value("SELECT COUNT(DISTINCT u.id) FROM users u LEFT JOIN memberships m ON m.user_id=u.id AND m.competition_id=1
            WHERE u.role<>'bot' AND (u.last_seen_at>=? OR EXISTS (SELECT 1 FROM orders o WHERE o.membership_id=m.id AND o.source='user' AND o.created_at>=?))", [$since, $since]);
        return max(self::PLAYERS_TO_LIMIT, min(20, (int)ceil($active * 0.35)));
    }

    /**
     * 每次報價時執行一輪。$fair 是合理價，$anchors 是基本面錨點（價值派參考）。
     * 有給 $nav 時，ETF 排最後：造市商照淨值掛單，只有散戶成交，追漲、撿便宜和恐慌派不碰它。
     * $news 是這次剛生效的消息衝擊：造市商直接掛到新價位並成交一股，股價一次反映完。
     */
    public function run(int $batch, array $fair, DateTimeImmutable $now, array $anchors = [], ?\Closure $nav = null, array $news = []): void {
        $bots = array_column($this->db->rows('SELECT u.bot_kind,m.id FROM users u JOIN memberships m ON m.user_id=u.id AND m.competition_id=1 WHERE u.bot_kind IS NOT NULL'), 'id', 'bot_kind');
        if (count($bots) < count(self::BOTS)) return;
        $scalePlayers = self::effectivePlayers($this->db, $now);
        $this->perPct = max(100000, intdiv($this->db->value('SELECT initial_cash_cents FROM competitions WHERE id=1') * $scalePlayers, 10));
        $panicNews = $this->panicNews($now);
        $depths = CompanyProfiles::depthPct(CompanyProfiles::all($this->db), $fair); // 公司越大，掛單越厚
        $etf = $nav ? CompanyProfiles::ETF_SYMBOL : null;
        if (isset($fair[$etf])) { $last9 = $fair[$etf]; unset($fair[$etf]); $fair[$etf] = $last9; }
        foreach ($fair as $symbol => $value) {
            $this->depth = $depths[$symbol] ?? 100;
            $trade = fn(string $bot, string $side, int $qty) => $this->engine->botOrder($bots[$bot], $symbol, $side, max(1, $qty), null, $batch, $now);

            $band = $this->engine->band($symbol, $now);
            if ($symbol === $etf) {
                $centre = max($band['low'], min($band['high'], $nav()));
                $this->engine->requote($bots['market_maker'], $symbol, $this->ladder($bots['market_maker'], $symbol, $centre, $band), $batch, $now);
                $trade('noise', $this->random->getInt(0, 1) ? 'buy' : 'sell', 1); // 每次成交一股，股價才會貼著淨值
                continue;
            }
            $last = $this->engine->lastPrice($symbol);
            $centre = $last + intdiv(($value - $last) * (isset($news[$symbol]) ? 100 : self::CENTRE_PULL_PCT), 100);
            $target = self::BOTS['market_maker']['stock_value'];
            $skewScale = max(1, intdiv($this->perPct * $this->depth, 10)); // 以該股漲停盤口規模為分母，庫存變化才有感
            $skew = round(max(-1, min(1, ($this->stake($bots['market_maker'], $symbol, $centre) - $target) / $skewScale)) * self::INVENTORY_SKEW_BPS);
            $centre = max($band['low'], min($band['high'], (int)round($centre * (1 - $skew / 10000))));
            $this->engine->requote($bots['market_maker'], $symbol, $this->ladder($bots['market_maker'], $symbol, $centre, $band), $batch, $now);
            $unit = max(1, intdiv(self::BOT_NOTIONAL_PER_PCT_CENTS * $this->depth * self::UNIT_PPM, 1000000 * $centre));
            if (isset($news[$symbol])) $trade('noise', $news[$symbol] > 0 ? 'buy' : 'sell', 1);

            if ($this->random->getInt(1, 100) <= self::NOISE_CHANCE_PCT) $trade('noise', $this->random->getInt(0, 1) ? 'buy' : 'sell', $this->random->getInt(1, max(1, intdiv($unit, 4))));

            [$trend, $plunge] = $this->window($symbol, $last);
            if ($trend < 0 || ($trend > 0 && $this->canBuy($bots['momentum'], 'momentum', $symbol, $last))) $trade('momentum', $trend > 0 ? 'buy' : 'sell', max(1, intdiv($unit, 2)));

            $last = $this->engine->lastPrice($symbol);
            $anchor = max(100, (int)round($anchors[$symbol] ?? $value));
            $dev = abs($last - $anchor) / $anchor;
            $valQty = max(1, (int)round($unit * min(1.0, max(0.5, $dev * 10))));
            if ($last * 100 <= $anchor * 96 && $this->canBuy($bots['value'], 'value', $symbol, $last)) $trade('value', 'buy', $valQty);
            elseif ($last * 100 >= $anchor * 104 || ($last >= $anchor && $this->needsCash($bots['value'], 'value', $symbol, $last))) $trade('value', 'sell', $valQty);

            $deepDrop = $last * 1000 <= $band['ref'] * 925;
            $this->panic($bots['panic'], $symbol, isset($panicNews[$symbol]), $deepDrop || $plunge, $last * 100 <= $band['ref'] * 97, $now, $trade, $unit);
        }
    }

    /** 造市商的買賣各檔：中心價旁邊第一檔只差一個升降單位，越外面股數越多。 */
    private function ladder(int $mid, string $symbol, int $centre, array $band): array {
        ['cash' => $cash, 'shares' => $shares] = $this->db->row("SELECT LEAST(m.cash_cents DIV (SELECT COUNT(*) FROM companies),free_cash(m.id,0)
                +(SELECT COALESCE(SUM(reserved_cash_cents),0) FROM trade_instructions WHERE membership_id=m.id AND symbol=p.symbol AND status='pending' AND side='buy')) cash,
            p.quantity shares FROM memberships m JOIN positions p ON p.membership_id=m.id WHERE m.id=? AND p.symbol=?", [$mid, $symbol]) ?? ['cash' => 0, 'shares' => 0];
        $levels = ['buy' => [], 'sell' => []];
        $cash = (int)$cash;
        $previous = 0;
        foreach (self::LADDER_PPM as $k => $ppm) {
            $qty = max(1, intdiv($this->perPct * $this->depth * ($ppm - $previous), 1000000 * $centre));
            $previous = $ppm;
            $bid = $k ? min(MarketRules::tickDown($bid), MarketRules::floorTick(intdiv($centre * (1000000 - $ppm), 1000000))) : MarketRules::floorTick($centre);
            $ask = $k ? max(MarketRules::tickUp($ask), MarketRules::ceilTick(intdiv($centre * (1000000 + $ppm) + 999999, 1000000))) : MarketRules::tickUp($bid);
            $buy = Leverage::reserve($qty, $bid, 1) <= $cash ? $qty : intdiv($cash, $bid + 1);
            if ($bid >= $band['low'] && $buy > 0) {
                $levels['buy'][] = [$bid, $buy];
                $cash -= Leverage::reserve($buy, $bid, 1);
            }
            $sell = min($qty, $shares);
            if ($ask <= $band['high'] && $sell > 0) {
                $levels['sell'][] = [$ask, $sell];
                $shares -= $sell;
            }
        }
        return $levels;
    }

    private function stake(int $mid, string $symbol, int $price): int { return ($this->db->value('SELECT quantity FROM positions WHERE membership_id=? AND symbol=?', [$mid, $symbol]) ?? 0) * $price; }
    private function hasCash(int $mid, string $kind): bool { return $this->db->value('SELECT free_cash(?,0)', [$mid]) * 100 >= self::BOTS[$kind]['cash'] * self::BUY_CASH_FLOOR_PCT; }
    private function canBuy(int $mid, string $kind, string $symbol, int $price): bool { return $this->stake($mid, $symbol, $price) < self::BOTS[$kind]['stock_value'] * self::MAX_STAKE_MULTIPLE && $this->hasCash($mid, $kind); }
    /** 現金不夠又持股過多：不用等到貴 2% 就先賣一些。 */
    private function needsCash(int $mid, string $kind, string $symbol, int $price): bool { return !$this->hasCash($mid, $kind) && $this->stake($mid, $symbol, $price) > self::BOTS[$kind]['stock_value']; }

    /** 近 1 分鐘（12 筆報價）：[動能方向（±2% 且至少 7 次同向）, 是否急跌 ≥4%]。 */
    private function window(string $symbol, int $last): array {
        if ($this->recent === null) foreach ($this->db->rows('SELECT p.symbol,p.price_cents FROM (SELECT id,slot_at FROM market_batches WHERE competition_id=1 ORDER BY slot_at DESC LIMIT 12) b JOIN prices p ON p.batch_id=b.id ORDER BY b.slot_at') as $r) $this->recent[$r['symbol']][] = $r['price_cents'];
        $p = [...array_slice($this->recent[$symbol] ?? [], -11), $last];
        if (count($p) < 12) return [0, false];
        $up = $down = 0;
        for ($k = 1; $k < 12; $k++) { $up += $p[$k] > $p[$k - 1] ? 1 : 0; $down += $p[$k] < $p[$k - 1] ? 1 : 0; }
        $trend = match (true) { $up >= 7 && $last * 1000 >= $p[0] * 1020 => 1, $down >= 7 && $last * 1000 <= $p[0] * 980 => -1, default => 0 };
        return [$trend, $last * 1000 <= $p[0] * 950];
    }

    /** 最近 10 秒內有重大利空的股票。 */
    private function panicNews(DateTimeImmutable $now): array {
        return array_column($this->db->rows('SELECT i.symbol FROM event_impacts i JOIN game_events e ON e.id=i.event_id WHERE e.competition_id=1 AND e.active_at>? AND e.active_at<=? AND e.cancelled_at IS NULL
            GROUP BY i.symbol HAVING SUM(i.impact_bps)<=-60', [stamp($now->modify('-10 seconds')), stamp($now)]), 'symbol', 'symbol');
    }

    private function panic(int $mid, string $symbol, bool $newsTrigger, bool $priceTrigger, bool $stillWeak, DateTimeImmutable $now, callable $trade, int $unit): void {
        $p = $this->db->row('SELECT quantity,panic_until FROM positions WHERE membership_id=? AND symbol=?', [$mid, $symbol]);
        $until = $p && $p['panic_until'] !== null ? utc($p['panic_until']) : null;
        $panicking = $until !== null && $until >= $now;
        $inCooldown = $until !== null && $until->modify('+120 seconds') > $now;
        if ($newsTrigger || ($priceTrigger && !$inCooldown)) {
            $this->db->run('UPDATE positions SET panic_until=? WHERE membership_id=? AND symbol=?', [stamp($now->modify('+20 seconds')), $mid, $symbol]);
            $panicking = true;
        }
        if ($panicking) {
            if (($p['quantity'] ?? 0) > 0) $trade('panic', 'sell', max(1, intdiv($p['quantity'], 20)));
        } elseif (!$stillWeak && $this->random->getInt(1, 100) <= 20 && $this->stake($mid, $symbol, $this->engine->lastPrice($symbol)) < self::BOTS['panic']['stock_value']) {
            $trade('panic', 'buy', max(1, intdiv($unit, 4))); // 盤勢回穩後才慢慢買回來
        }
    }
}
