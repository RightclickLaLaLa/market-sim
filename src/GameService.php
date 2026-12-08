<?php
declare(strict_types=1);
namespace MarketSim;

use DateTimeImmutable;
use Random\Randomizer;

/** 遊戲主服務：加入競賽、每 5 秒的報價（tick）、畫面要的全部資料（snapshot）。 */
final class GameService {
    public const PUBLIC_TTL = 2;
    public function __construct(private Db $db, private array $market, private EventProvider $events, private Randomizer $random = new Randomizer()) {}

    // ---------- 加入與管理 ----------

    public function register(string $name, string $username, string $password, ?DateTimeImmutable $now = null): array {
        $user = (new Users($this->db))->register($name, $username, $password);
        $comp = $this->db->row('SELECT * FROM competitions WHERE id=1');
        $now ??= MarketClock::now($this->db);
        if ($comp && MarketWindow::isActive($comp, $now)) $this->join($user['id'], $now);
        return $user;
    }

    /** 只填名字就開始玩。 */
    public function quickStart(string $name, ?DateTimeImmutable $now = null): array {
        return $this->change(function () use ($name, $now): array {
            $user = (new Users($this->db))->quick($name);
            $this->join($user['id'], $now ?? MarketClock::now($this->db));
            return $user;
        });
    }

    public function login(string $username, string $password): array { return (new Users($this->db))->login($username, $password); }

    /** 加入競賽，領起始資金。重複呼叫沒有影響。 */
    public function join(int $userId, DateTimeImmutable $now): void {
        $this->change(function () use ($userId, $now): void {
            Check::player($this->db, $userId);
            $comp = $this->db->lockMarket();
            if ($this->db->row('SELECT id FROM memberships WHERE competition_id=1 AND user_id=?', [$userId])) return;
            Check::open($comp, $now);
            $cash = $comp['initial_cash_cents'];
            $mid = $this->db->insert('memberships', ['competition_id' => 1, 'user_id' => $userId, 'cash_cents' => $cash, 'initial_cash_cents' => $cash]);
            $this->db->insert('cash_ledger', ['membership_id' => $mid, 'entry_type' => 'initial', 'delta_cents' => $cash, 'balance_after_cents' => $cash]);
            (new Rounds($this->db))->joined($mid, $cash, \utcNow());
        });
    }

    /** 管理員開始一局（$minutes 分鐘，0 = 手動結束）或結束目前這一局（null）。開局時自動打開展示模式。 */
    public function setRound(int $userId, ?int $minutes, DateTimeImmutable $now, DateTimeImmutable $wall): void {
        Check::admin($this->db, $userId);
        $this->change(function () use ($userId, $minutes, $now, $wall): void {
            $comp = $this->db->lockMarket();
            Check::open($comp, $now);
            $rounds = new Rounds($this->db);
            if ($minutes === null) { $rounds->stop($wall); return; }
            $rounds->start($userId, $minutes, $wall);
            $until = stamp($now->modify('+' . ($minutes ?: 60) * MarketClock::rate($comp) . ' minutes'));
            $this->db->run('UPDATE competitions SET lively_until=GREATEST(COALESCE(lively_until,?),?),next_event_at=LEAST(next_event_at,?) WHERE id=1', [$until, $until, stamp($now)]);
        });
    }

    /** 管理員開關展示模式。 */
    public function setLively(int $userId, bool $on, DateTimeImmutable $now): ?string {
        Check::admin($this->db, $userId);
        return $this->change(function () use ($on, $now): ?string {
            Check::open($this->db->lockMarket(), $now);
            $until = $on ? stamp($now->modify('+' . PriceModel::LIVELY_MINUTES . ' minutes')) : null;
            $this->db->run('UPDATE competitions SET lively_until=?,next_event_at=IF(?,?,next_event_at) WHERE id=1', [$until, (int)$on, stamp($now)]);
            return iso($until);
        });
    }

    public static function isLively(array $comp, DateTimeImmutable $now): bool { return $comp['lively_until'] !== null && $now < utc($comp['lively_until']); }

    public function order(int $userId, array $input, DateTimeImmutable $now, string $channel = 'web'): array {
        $result = $this->change(fn() => $this->engine()->order($userId, $input, $now, $channel));
        return ($result['status'] === 'filled' ? ['id' => $result['order_id']] : []) + $result;
    }

    public function cancelOrder(int $userId, int $instructionId, DateTimeImmutable $now): array {
        Check::player($this->db, $userId);
        return $this->change(fn() => $this->engine()->cancel($userId, $instructionId, $now));
    }

    /** 第一次安裝：建立競賽、公司，以及 15 分鐘的起始走勢。 */
    public function seed(DateTimeImmutable $now): void {
        if ($this->db->row('SELECT id FROM competitions WHERE id=1')) return;
        $this->db->tx(function () use ($now): void {
            $slot = $this->slot($now);
            $this->db->insert('competitions', ['id' => 1, 'name' => '常駐模擬市場', 'starts_at' => stamp($slot->modify('-15 minutes')), 'status' => 'active', 'initial_cash_cents' => 10000000,
                'last_tick_at' => stamp($slot), 'next_tick_at' => stamp($slot->modify('+' . MarketRules::TICK_SECONDS . ' seconds')), 'next_event_at' => stamp($slot)]);
            MarketCatalog::sync($this->db, $this->market);
            $random = new Randomizer(new \Random\Engine\Mt19937(42));
            $prices = array_map(fn($c) => $c['initial_price_cents'], $this->market['companies']);
            for ($i = 29; $i >= 0; $i--) {
                $batch = $this->db->insert('market_batches', ['competition_id' => 1, 'slot_at' => stamp($slot->modify('-' . $i * 30 . ' seconds'))]);
                foreach ($prices as $symbol => $price) {
                    $noise = $random->getInt(-22, 22);
                    $prices[$symbol] = $next = MarketRules::roundTick(MarketRules::priceAfter($price, $noise));
                    $this->db->insert('prices', ['batch_id' => $batch, 'symbol' => $symbol, 'price_cents' => $next, 'change_bps' => $this->bps($next, $price), 'noise_bps' => $noise]);
                }
            }
        });
    }

    // ---------- 每 5 秒一次的報價 ----------

    /** 背景程式一直呼叫：該發新聞就發，該報價就報價。整個過程鎖住市場，是一筆交易。 */
    public function tick(DateTimeImmutable $now): void {
        $changed = $this->db->tx(function () use ($now): bool {
            $comp = $this->db->lockMarket() ?? throw new \RuntimeException('Run bin/setup.php first.');
            $this->db->run('UPDATE competitions SET worker_heartbeat_at=? WHERE id=1', [stamp($now)]);
            if ($comp['status'] === 'closed') return false;
            if (MarketWindow::hasEnded($comp, $now)) { $this->close(); return true; }
            if ($now < utc($comp['starts_at'])) return false;
            $news = $now >= utc($comp['next_event_at']);
            if ($news) $this->publishNews($comp, $now);
            return ($now >= utc($comp['next_tick_at']) && $this->quote($comp, $this->slot($now))) || $news;
        });
        if ($changed) self::publicChanged($this->db);
    }

    private function publishNews(array $comp, DateTimeImmutable $now): void {
        $recent = array_column($this->db->rows("SELECT payload->>'$.template_id' id FROM game_events WHERE competition_id=1 ORDER BY active_at DESC LIMIT 12"), 'id');
        NewsImpact::save($this->db, ['trigger' => 'scheduled'] + $this->events->generate($now, null, null, array_filter($recent)), $now);
        $this->db->run('UPDATE competitions SET next_event_at=? WHERE id=1', [stamp($now->modify('+' . MarketRules::nextEventGap($this->random, self::isLively($comp, $now)) . ' seconds'))]);
    }

    /** 一次報價：算合理價 → 換日取消舊單 → 強制平倉 → 機器人交易 → 把最後成交價寫成新報價。 */
    private function quote(array $comp, DateTimeImmutable $slot): bool {
        $latest = $this->db->row('SELECT id,slot_at FROM market_batches WHERE competition_id=1 ORDER BY slot_at DESC LIMIT 1');
        if (utc($latest['slot_at']) >= $slot) return false;
        $previous = $this->db->rows('SELECT p.*,c.long_run_cents,c.volatility_pct FROM prices p JOIN companies c USING(symbol) WHERE batch_id=?', [$latest['id']]);
        $batch = $this->db->insert('market_batches', ['competition_id' => 1, 'slot_at' => stamp($slot)]);
        $engine = $this->engine();
        $states = $this->fairValues($comp, $slot, $latest, array_column($previous, null, 'symbol'), $engine);
        foreach ($states as $symbol => $s) $this->db->run('UPDATE companies SET long_run_cents=? WHERE symbol=?', [round($s['long_run'], 4), $symbol]);
        $engine->expireDay($slot);
        $engine->marginCalls($batch, $slot);
        (new MarketBots($this->db, $engine, $this->random))->run($batch, array_map(fn($s) => $s['fair'], $states), $slot, array_map(fn($s) => $s['anchor'], $states));
        foreach ($previous as $p) {
            $s = $states[$p['symbol']];
            $price = $engine->lastPrice($p['symbol']);
            $this->db->insert('prices', ['batch_id' => $batch, 'symbol' => $p['symbol'], 'price_cents' => $price, 'change_bps' => $this->bps($price, $p['price_cents']), 'noise_bps' => (int)round($s['noise']), 'event_bps' => $s['impact'],
                'fair_cents' => $s['fair'], 'anchor_cents' => round($s['anchor'], 4), 'transient_bps' => (int)round($s['transient']), 'trend_bps' => round($s['trend'], 4)]);
        }
        $this->db->run('UPDATE competitions SET last_tick_at=?,next_tick_at=? WHERE id=1', [stamp($slot), stamp($slot->modify('+' . MarketRules::TICK_SECONDS . ' seconds'))]);
        return true;
    }

    /** 每檔股票的新合理價：先加上玩家買賣的力道，再讓股價模型走一步（市場時鐘加速時，跳過幾次就補走幾步）。 */
    private function fairValues(array $comp, DateTimeImmutable $slot, array $latest, array $previous, TradingEngine $engine): array {
        $rate = MarketClock::rate($comp);
        $missed = intdiv($slot->getTimestamp() - utc($latest['slot_at'])->getTimestamp(), MarketRules::TICK_SECONDS);
        $steps = $rate === 1 ? 1 : max(1, min($missed, 2 * $rate));
        $lively = self::isLively($comp, $slot);
        $growth = $lively ? PriceModel::livelyGrowth() : PriceModel::growth();

        $profiles = CompanyProfiles::all($this->db);
        $depth = CompanyProfiles::depthPct($profiles, array_column($previous, 'price_cents', 'symbol'));
        $scalePlayers = MarketBots::effectivePlayers($this->db, $slot);
        $flow = array_column($this->db->rows("SELECT symbol,SUM(IF(side IN ('buy','cover'),amount_cents,-amount_cents)) net FROM orders WHERE source='user' AND batch_id=? GROUP BY symbol", [$latest['id']]), 'net', 'symbol');
        $etfs = array_values(array_filter(array_keys($previous), fn($s) => !empty($this->market['companies'][$s]['etf'])));
        $constituents = array_values(array_diff(array_keys($previous), $etfs));
        $states = $bands = [];
        foreach ($previous as $symbol => $p) {
            $band = $bands[$symbol] = $engine->band($symbol, $slot);
            $fair = $p['fair_cents'] ?? $p['price_cents'];
            $anchor = (float)($p['anchor_cents'] ?? $fair);
            // 玩家淨買超多少，就推高多少：投入動態基準人數的起始資金約等於漲 10%
            $bps = max(-900, min(900, round(($flow[$symbol] ?? 0) * 1000 / max(1, $this->limitCapital($comp['initial_cash_cents'], $depth[$symbol], $scalePlayers)))));
            $states[$symbol] = ['anchor' => $bps ? max($band['low'], min($band['high'], $anchor * (1 + $bps * 0.65 / 10000))) : $anchor, 'transient' => $bps ? max(-800, min(800, $p['transient_bps'] + $bps * 0.35)) : (float)$p['transient_bps'],
                'trend' => (float)$p['trend_bps'], 'fair' => $fair, 'long_run' => (float)($p['long_run_cents'] ?? $anchor) * (1 + $bps * 0.40 / 10000), 'noise' => 0];
        }

        $first = $slot->modify('-' . ($steps - 1) * MarketRules::TICK_SECONDS . ' seconds');
        $prevSlot = utc($latest['slot_at']);
        $news = $this->db->rows('SELECT i.symbol,i.impact_bps,e.active_at,e.expires_at FROM event_impacts i JOIN game_events e ON e.id=i.event_id WHERE e.competition_id=1 AND e.active_at>? AND e.active_at<=? AND e.cancelled_at IS NULL',
            [stamp($prevSlot), stamp($slot)]);
        $betas = array_map(fn($c) => (int)($c['beta_pct'] ?? 100), $this->market['companies']);
        for ($at = $first; $at <= $slot; $at = $at->modify('+' . MarketRules::TICK_SECONDS . ' seconds')) {
            // 每則新聞只在生效當下的那一次報價打出一次性衝擊，防止看到標題後連吃多棒抄作業。
            $windowStart = $at == $first ? $prevSlot : $at->modify('-' . MarketRules::TICK_SECONDS . ' seconds');
            $active = array_filter($news, fn($e) => $e['active_at'] > stamp($windowStart) && $e['active_at'] <= stamp($at));
            $shocks = PriceModel::shocks($this->random, array_keys($states), $betas);
            $trends = PriceModel::trendShocks($this->random, array_keys($states), $betas);
            foreach ($states as $symbol => $s) {
                if (in_array($symbol, $etfs, true)) continue;
                $volatility = $previous[$symbol]['volatility_pct'] / 100;
                $shock = $shocks[$symbol] * $volatility * ($lively ? PriceModel::LIVELY_SHOCK : 1);
                $impact = array_sum(array_column(array_filter($active, fn($e) => $e['symbol'] === $symbol), 'impact_bps'));
                $impact = max(-MarketRules::EVENT_LIMIT_BPS, min(MarketRules::EVENT_LIMIT_BPS, $impact));
                $states[$symbol] = PriceModel::step(['anchor' => $s['anchor'] * $growth] + $s, (int)round($impact * ($lively ? PriceModel::LIVELY_NEWS : 1)), $shock, $s['long_run'] * $growth, $bands[$symbol], $trends[$symbol] * $volatility * ($lively ? PriceModel::LIVELY_TREND : 1))
                    + ['impact' => $impact, 'noise' => $s['noise'] + $shock];
            }
        }
        // 大盤 ETF：緊貼其他九檔成分股的市值加權走勢，並保留小幅玩家買賣折溢價
        if ($etfs && $constituents) {
            $base9 = $prev9 = $next9 = 0.0;
            foreach ($constituents as $cs) {
                $sh = (float)($profiles[$cs]['shares'] ?? 0);
                $base9 += $sh * (float)($profiles[$cs]['initial_price_cents'] ?? 100);
                $prev9 += $sh * (float)($previous[$cs]['fair_cents'] ?? $previous[$cs]['price_cents']);
                $next9 += $sh * (float)$states[$cs]['fair'];
            }
            $stepRatio = $prev9 > 0 ? $next9 / $prev9 : 1.0;
            foreach ($etfs as $es) {
                $prevFair = (float)($previous[$es]['fair_cents'] ?? $previous[$es]['price_cents']);
                $nav = $base9 > 0 ? (float)($profiles[$es]['initial_price_cents'] ?? $prevFair) * ($next9 / $base9) : $prevFair;
                $tracked = $prevFair * $stepRatio;
                $blended = $tracked + ($nav - $tracked) * 0.35;
                $flowBps = max(-150, min(150, round(($flow[$es] ?? 0) * 300 / max(1, $this->limitCapital($comp['initial_cash_cents'], $depth[$es], $scalePlayers)))));
                $target = (int)round($blended * (1 + $flowBps / 10000));
                $band = $bands[$es];
                $fair = max(MarketRules::priceAfter((int)$prevFair, -MarketRules::RETURN_LIMIT_BPS), min(MarketRules::priceAfter((int)$prevFair, MarketRules::RETURN_LIMIT_BPS), $target));
                $fair = max($band['low'], min($band['high'], $fair));
                $states[$es] = ['anchor' => $nav, 'transient' => 0.0, 'fair' => $fair, 'trend' => 0.0, 'long_run' => $nav, 'impact' => 0, 'noise' => 0.0];
            }
        }
        return $states;
    }

    /** 把這檔股票推到漲停大約要多少錢（隨近期活躍玩家人數彈性縮放）。 */
    private function limitCapital(int $initialCash, int $depthPct, int $players = MarketBots::PLAYERS_TO_LIMIT): int { return intdiv($initialCash * $players * $depthPct, 100); }

    /** 競賽結束：把最後排名存成 is_final=1 的一局。 */
    private function close(): void {
        $at = utc($this->db->value('SELECT MAX(slot_at) FROM market_batches WHERE competition_id=1'));
        $round = $this->db->insert('game_rounds', ['starts_at' => stamp($at), 'ends_at' => stamp($at->modify('+1 second')), 'settled_at' => stamp($at), 'is_final' => 1, 'first_order_id' => 0]);
        foreach ($this->rankings() as $r) $this->db->insert('round_entries', ['round_id' => $round, 'membership_id' => $r['membership_id'], 'start_equity_cents' => $r['basis_cents'], 'start_grants_cents' => $r['grants_cents'], 'profit_cents' => $r['equity_cents'] - $r['basis_cents'], 'final_rank' => $r['rank']]);
        $this->db->run("UPDATE competitions SET status='closed' WHERE id=1");
    }

    // ---------- 畫面資料 ----------

    /** 分成兩半：大家都一樣的部分放快取（30 個人每秒問也只算一次），自己的帳戶每次查。 */
    public function snapshot(?int $userId, DateTimeImmutable $now, bool $lite = false, bool $cached = false): array {
        $batch = $this->db->row('SELECT id,slot_at FROM market_batches WHERE competition_id=1 ORDER BY slot_at DESC LIMIT 1') ?? throw new \RuntimeException('Run bin/setup.php first.');
        $version = ['batch' => $batch['id'], 'date' => MarketRules::tradeDate($now)];
        $compute = fn() => $this->db->tx(fn() => ['version' => $version] + $this->publicState($batch, $now, $lite));
        $public = $cached ? ResultCache::remember(self::publicKey($this->db, $lite), self::PUBLIC_TTL, $compute, fn($v) => $v['version'] === $version) : $compute();
        return $this->db->tx(fn() => $this->viewerState($public, $userId, $now));
    }

    /** 有人下單、發新聞、報價後呼叫，讓下一個人看到新的畫面。 */
    public static function publicChanged(Db $db): void { foreach ([true, false] as $lite) ResultCache::forget(self::publicKey($db, $lite)); }
    private static function publicKey(Db $db, bool $lite): string { return 'snapshot-' . ResultCache::dbName($db) . ($lite ? '-lite' : '-full'); }

    private function publicState(array $batch, DateTimeImmutable $now, bool $lite): array {
        $engine = $this->engine();
        $fullBooks = $engine->books(10);
        $profiles = CompanyProfiles::all($this->db);
        $rows = array_column($this->db->rows('SELECT c.symbol,c.name,c.sector,p.price_cents,p.change_bps FROM companies c JOIN prices p ON p.symbol=c.symbol AND p.batch_id=? ORDER BY c.symbol', [$batch['id']]), null, 'symbol');
        $rows = array_replace(array_intersect_key($this->market['companies'], $rows), $rows); // 照設定檔的順序
        $last = array_column($rows, 'price_cents', 'symbol');
        $refs = array_column($this->db->rows('SELECT symbol,ref_cents FROM daily_reference WHERE competition_id=1 AND trade_date=?', [MarketRules::tradeDate($now)]), 'ref_cents', 'symbol');
        $weights = CompanyProfiles::weightsBps($profiles, $last);
        $depths = CompanyProfiles::depthPct($profiles, $last);
        $initialCash = $this->db->value('SELECT initial_cash_cents FROM competitions WHERE id=1');
        $scalePlayers = MarketBots::effectivePlayers($this->db, $now);
        // 近 15 分鐘走勢縮圖（給熱力圖每格畫小折線與 15 分漲跌，每檔取最多 24 點）
        $sparkRaw = [];
        foreach ($this->db->rows('SELECT b.slot_at,p.symbol,p.price_cents FROM market_batches b JOIN prices p ON p.batch_id=b.id WHERE b.competition_id=1 AND b.slot_at>=? ORDER BY b.slot_at', [stamp(utc($batch['slot_at'])->modify('-15 minutes'))]) as $sp) {
            $sparkRaw[$sp['symbol']][] = (int)$sp['price_cents'];
        }
        $history = [];
        if (!$lite) foreach ($this->db->rows('SELECT b.slot_at,p.symbol,p.price_cents FROM (SELECT id,slot_at FROM market_batches WHERE competition_id=1 ORDER BY slot_at DESC LIMIT 60) b JOIN prices p ON p.batch_id=b.id ORDER BY b.slot_at') as $h) $history[$h['symbol']][] = ['at' => iso($h['slot_at']), 'price_cents' => $h['price_cents']];

        $companies = [];
        foreach ($rows as $symbol => $c) {
            $ref = $refs[$symbol] ??= $engine->lastPrice($symbol); // 今天還沒成交過，參考價就是最後價格
            [$low, $high] = MarketRules::band($ref);
            $depthBook = $fullBooks[$symbol] ?? ['bids' => [], 'asks' => []];
            $book = ['bids' => array_slice($depthBook['bids'], 0, 5), 'asks' => array_slice($depthBook['asks'], 0, 5)];
            $p = $profiles[$symbol];
            $rawPts = $sparkRaw[$symbol] ?? [$c['price_cents']];
            $nPts = count($rawPts);
            $spark = [];
            if ($nPts <= 24) {
                $spark = $rawPts;
            } else {
                for ($i = 0; $i < 24; $i++) $spark[] = $rawPts[(int)round($i * ($nPts - 1) / 23)];
            }
            $change15m = $this->bps($c['price_cents'], $rawPts[0] ?? $c['price_cents']);
            $cfg = $this->market['companies'][$symbol] ?? [];
            $companies[] = $c + ['ticker' => $cfg['ticker'] ?? $symbol, 'is_etf' => !empty($cfg['etf']), 'trait' => $cfg['trait'] ?? null,
                'reference_cents' => $ref, 'limit_down_cents' => $low, 'limit_up_cents' => $high, 'day_change_bps' => $this->bps($c['price_cents'], $ref),
                'change_15m_bps' => $change15m, 'spark_15m' => $spark,
                'best_bid_cents' => $book['bids'][0]['price_cents'] ?? null, 'best_ask_cents' => $book['asks'][0]['price_cents'] ?? null, 'book' => $book, 'depth' => $depthBook, 'rival_symbol' => $this->market['rivals'][$symbol]['symbol'] ?? null,
                'shares_outstanding' => $p['shares'], 'market_cap_cents' => $p['shares'] * $c['price_cents'], 'volatility_pct' => $p['volatility_pct'], 'volatility_label' => CompanyProfiles::volatilityLabel($p['volatility_pct']),
                'index_weight_bps' => $weights[$symbol], 'limit_capital_cents' => $this->limitCapital($initialCash, $depths[$symbol], $scalePlayers)] + ($lite ? [] : ['history' => $history[$symbol] ?? []]);
        }
        $index = ['symbol' => CompanyProfiles::INDEX_SYMBOL, 'name' => CompanyProfiles::INDEX_NAME, 'value_cents' => CompanyProfiles::indexCents($profiles, $last), 'reference_cents' => CompanyProfiles::indexCents($profiles, $refs)];
        $ranking = $this->rankings();
        return ['quote_batch_id' => $batch['id'], 'last_quote_at' => iso($batch['slot_at']), 'market_index' => $index + ['day_change_bps' => $this->bps($index['value_cents'], $index['reference_cents'])], 'companies' => $companies,
            'ranking' => $ranking, 'round' => (new Rounds($this->db))->view($ranking, \utcNow()), 'trades' => $this->trades($lite ? 15 : 30),
            'events' => array_column($this->db->rows('SELECT payload FROM game_events WHERE competition_id=1 ORDER BY active_at DESC,id DESC LIMIT ' . ($lite ? 20 : 100)), 'payload')];
    }

    private function viewerState(array $public, ?int $userId, DateTimeImmutable $now): array {
        $comp = $this->db->row('SELECT * FROM competitions WHERE id=1');
        $member = $userId ? $this->db->row('SELECT id,cash_cents FROM memberships WHERE competition_id=1 AND user_id=?', [$userId]) : null;
        $account = $member ? $this->account($member, $public, $now) : ['portfolio' => null, 'funding_history' => [], 'orders' => [], 'instructions' => [], 'own' => []];
        $owned = array_column($account['portfolio']['positions'] ?? [], 'quantity', 'symbol');
        $leaderboard = [];
        foreach ($public['ranking'] as $r) {
            $me = $r['user_id'] === $userId;
            $leaderboard[] = ['is_me' => $me, 'joined_today' => $r['joined_on'] === MarketRules::tradeDate(\utcNow()), 'return_pct' => $this->returnPct($r['equity_cents'], $r['basis_cents'])] + array_intersect_key($r, array_flip(['rank', 'name', 'avatar', 'is_demo', 'equity_cents', 'grants_cents']));
            if ($me && $account['portfolio']) $account['portfolio']['rank'] = $r['rank'];
        }
        $round = $public['round'];
        if ($round) $round['standings'] = array_map(fn($s) => ['is_me' => $s['user_id'] === $userId] + array_diff_key($s, ['user_id' => 1]), $round['standings']);
        $competition = ['id' => 1, 'name' => $comp['name'], 'status' => MarketWindow::hasEnded($comp, $now) ? 'closed' : $comp['status'], 'is_open_ended' => $comp['ends_at'] === null, 'initial_cash_cents' => $comp['initial_cash_cents'], 'tick_seconds' => MarketRules::TICK_SECONDS, 'event_interval_seconds' => MarketRules::EVENT_SECONDS]
            + array_map(iso(...), array_intersect_key($comp, array_flip(['starts_at', 'ends_at', 'last_tick_at', 'next_tick_at', 'next_event_at', 'lively_until'])));
        return array_intersect_key($public, array_flip(['quote_batch_id', 'market_index', 'last_quote_at', 'trades'])) + array_diff_key($account, ['own' => 1]) + [
            'companies' => array_map(fn($c) => $c + ['owned_quantity' => $owned[$c['symbol']] ?? 0, 'available_quantity' => $account['own'][$c['symbol']]['available_quantity'] ?? 0, 'cover_quantity' => $account['own'][$c['symbol']]['cover_quantity'] ?? 0], $public['companies']),
            'server_time' => stamp($now, DATE_ATOM), 'worker_online' => $comp['worker_heartbeat_at'] !== null && abs($now->getTimestamp() - utc($comp['worker_heartbeat_at'])->getTimestamp()) <= MarketClock::seconds($comp, 8),
            'clock' => ['rate' => MarketClock::rate($comp), 'ahead_seconds' => $now->getTimestamp() - time()], 'user' => $userId ? (new Users($this->db))->get($userId) : null, 'competition' => $competition, 'membership' => $member,
            'events' => array_map(fn($e) => json_decode($e, true), $public['events']), 'leaderboard' => $leaderboard, 'round' => $round, 'fee_ppm' => MarketRules::FEE_PPM, 'daily_limit_bps' => MarketRules::DAILY_LIMIT_BPS];
    }

    /** 一位玩家的帳戶：持股、空單、總資產、委託與成交。 */
    private function account(array $member, array $public, DateTimeImmutable $now): array {
        ['id' => $mid, 'cash_cents' => $cash] = $member;
        $engine = $this->engine();
        $refs = array_column($public['companies'], 'reference_cents', 'symbol');
        $today = array_column($this->db->rows("SELECT symbol,SUM(IF(side='buy',quantity,-quantity)) net_quantity,SUM(IF(side='buy',amount_cents+fee_cents,fee_cents-amount_cents)) net_spent,SUM(IF(side='buy',amount_cents+fee_cents,0)) bought
            FROM orders WHERE membership_id=? AND created_at>=? AND side IN ('buy','sell') GROUP BY symbol", [$mid, stamp(taipeiDay($now))]), null, 'symbol');
        $positions = array_map(function (array $p) use ($today, $refs): array {
            $t = $today[$p['symbol']] ?? ['net_quantity' => 0, 'net_spent' => 0, 'bought' => 0];
            $start = max(0, $p['quantity'] - $t['net_quantity']) * ($refs[$p['symbol']] ?? 0); // 今天開始時就有的持股，用參考價計算
            $margin = max(0, $p['cost_basis_cents'] - $p['loan_cents']);
            return $p + ['unrealized_cents' => $p['market_value_cents'] - $p['cost_basis_cents'], 'day_pnl_cents' => $p['market_value_cents'] - $start - $t['net_spent'], 'day_basis_cents' => $start + $t['bought'], 'margin_cents' => $margin,
                'leverage' => $p['loan_cents'] > 0 ? round($p['cost_basis_cents'] / max(1, $margin), 1) : 1];
        }, $this->db->rows('SELECT p.symbol,c.name,p.quantity,p.cost_basis_cents,p.loan_cents,p.quantity*v.price_cents market_value_cents FROM positions p JOIN companies c USING(symbol) JOIN prices v ON v.symbol=p.symbol AND v.batch_id=? WHERE p.membership_id=? AND p.quantity>0 ORDER BY p.symbol', [$public['quote_batch_id'], $mid]));
        $shorts = $engine->shortPositions($mid, $public['quote_batch_id']);
        $resources = $engine->resources($mid);
        $grants = $this->db->rows('SELECT g.id,g.amount_cents,g.reason,g.created_at,u.username actor_username FROM admin_grants g JOIN users u ON u.id=g.actor_user_id WHERE g.membership_id=? ORDER BY g.id DESC', [$mid]);

        $sum = fn(array $rows, string $key) => array_sum(array_column($rows, $key));
        [$holding, $loan, $locked, $liability, $granted] = [$sum($positions, 'market_value_cents'), $sum($positions, 'loan_cents'), $sum($shorts, 'locked_cents'), $sum($shorts, 'liability_cents'), $sum($grants, 'amount_cents')];
        $equity = $cash + $holding - $loan + $locked - $liability;
        $initial = $this->db->value('SELECT initial_cash_cents FROM memberships WHERE id=?', [$mid]);
        $basis = $initial + $granted;
        $orders = $this->db->rows('SELECT o.id,o.instruction_id,o.symbol,o.side,o.quantity,o.price_cents,o.amount_cents,o.fee_cents,o.source,o.created_at,c.name company_name FROM orders o JOIN companies c USING(symbol) WHERE o.membership_id=? ORDER BY o.id DESC LIMIT 100', [$mid]);
        $isoDates = fn(array $rows) => array_map(fn($r) => ['created_at' => iso($r['created_at'])] + $r, $rows);
        return ['portfolio' => ['cash_cents' => $cash, 'holdings_value_cents' => $holding, 'margin_loan_cents' => $loan, 'equity_cents' => $equity, 'initial_cash_cents' => $initial, 'grants_cents' => $granted, 'invested_cents' => $basis,
                'profit_cents' => $equity - $basis, 'return_pct' => $this->returnPct($equity, $basis), 'rank' => null, 'positions' => $positions, 'short_positions' => $shorts, 'short_collateral_cents' => $locked, 'short_liability_cents' => $liability,
                'available_cash_cents' => $resources['available_cash_cents'], 'reserved_cash_cents' => $resources['reserved_cash_cents']],
            'funding_history' => $isoDates(array_slice($grants, 0, 100)), 'orders' => $isoDates($orders), 'instructions' => $engine->instructions($mid), 'own' => $resources['symbols']];
    }

    /** 最近的成交，附買賣雙方名字。 */
    public function trades(int $limit = 30, ?string $symbol = null): array {
        $rows = $this->db->rows('SELECT * FROM v_public_tape WHERE competition_id=1' . ($symbol ? ' AND symbol=?' : '') . ' ORDER BY id DESC LIMIT ' . max(1, min(200, $limit)), $symbol ? [$symbol] : []);
        return array_map(fn($r) => ['at' => iso($r['created_at']), 'buyer_is_bot' => (bool)$r['buyer_is_bot'], 'seller_is_bot' => (bool)$r['seller_is_bot']] + array_diff_key($r, ['competition_id' => 1, 'created_at' => 1]), $rows);
    }

    /** 玩家的對帳單（CSV 的每一列，第一列是標題）。 */
    public function tradeStatement(int $userId): array {
        $money = fn(?int $cents) => $cents === null ? '' : number_format($cents / 100, 2, '.', '');
        $rows = [['成交時間（台北）', '股票代號', '公司', '買賣', '股數', '成交價（元）', '成交金額（元）', '手續費（元）', '現金變動（元）', '委託編號', '來源']];
        foreach ($this->db->rows('SELECT * FROM v_player_statement WHERE competition_id=1 AND user_id=? ORDER BY id', [$userId]) as $o) {
            $rows[] = [utc($o['created_at'])->setTimezone(new \DateTimeZone('Asia/Taipei'))->format('Y-m-d H:i:s'), $o['symbol'], $o['company_name'], ['buy' => '買進', 'sell' => '賣出', 'short' => '放空', 'cover' => '買回'][$o['side']], $o['quantity'],
                $money($o['price_cents']), $money($o['amount_cents']), $money($o['fee_cents']), $money($o['cash_change_cents']), $o['instruction_id'], $o['source'] === 'user' ? '自行下單' : '維持率不足，強制買回'];
        }
        return $rows;
    }

    /** 五個機器人目前的資產（公開）。 */
    public function bots(): array {
        return array_map(fn($r) => ['kind' => $r['bot_kind'], 'name' => $r['name'], 'description' => MarketBots::BOTS[$r['bot_kind']]['description'], 'cash_cents' => $r['cash_cents'], 'holdings_value_cents' => (int)$r['holdings_value_cents'], 'equity_cents' => (int)$r['equity_cents']],
            $this->db->rows('SELECT * FROM v_account_equity WHERE competition_id=1 AND bot_kind IS NOT NULL ORDER BY user_id'));
    }

    /** 排行榜：比報酬率 =（總資產 − 本金）÷ 本金，本金包含管理員發的錢。同報酬率同名次。 */
    private function rankings(): array {
        $rows = $this->db->rows("SELECT e.membership_id,e.user_id,e.name,u.avatar,e.is_demo,DATE_FORMAT(u.created_at+INTERVAL 8 HOUR,'%Y-%m-%d') joined_on,e.equity_cents,e.grants_cents,e.initial_cash_cents+e.grants_cents basis_cents,
                RANK() OVER (ORDER BY e.equity_cents/(e.initial_cash_cents+e.grants_cents) DESC) `rank`
            FROM v_account_equity e JOIN users u ON u.id=e.user_id WHERE e.competition_id=1 AND e.is_demo=0 AND e.username IS NOT NULL ORDER BY `rank`,e.equity_cents DESC,e.user_id");
        return array_map(fn($r) => ['is_demo' => (bool)$r['is_demo'], 'equity_cents' => (int)$r['equity_cents'], 'grants_cents' => (int)$r['grants_cents'], 'basis_cents' => (int)$r['basis_cents']] + $r, $rows);
    }

    // ---------- 小工具 ----------

    private function engine(): TradingEngine { return new TradingEngine($this->db, $this->market); }
    private function bps(int $now, int $before): int { return $before ? (int)round(($now - $before) * 10000 / $before) : 0; }
    private function returnPct(int $equity, int $basis): float { return round(($equity - $basis) * 100 / max(1, $basis), 4); }
    /** 對齊到 5 秒。 */
    private function slot(DateTimeImmutable $at): DateTimeImmutable { return new DateTimeImmutable('@' . ($at->getTimestamp() - $at->getTimestamp() % MarketRules::TICK_SECONDS)); }

    /** 執行一筆會改變公開畫面的交易，做完清掉快取。一定要先鎖市場再讀資料：先讀的話，排隊時別人改過的內容會看不到。 */
    private function change(callable $write): mixed {
        try {
            return $this->db->tx(function () use ($write): mixed {
                $this->db->lockMarket();
                return $write();
            });
        } finally { if (!$this->db->inTransaction()) self::publicChanged($this->db); }
    }
}
