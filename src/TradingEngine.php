<?php
declare(strict_types=1);
namespace MarketSim;

use DateTimeImmutable;

/**
 * 撮合引擎：委託簿就是 trade_instructions 裡 status='pending' 的列。
 *
 * 一張委託的流程：檢查內容 → 鎖住市場 → 檢查錢和股票夠不夠 → 寫入委託 → 和對面的掛單撮合 → 交割。
 * 撮合順序是價格優先、時間優先，成交價用先掛著的那張單的價格；不會和自己成交。
 * 買進（buy）和回補（cover）是買方，賣出（sell）和放空（short）是賣方。
 * 有效期別：ROD 掛到當天結束；IOC 能成交多少算多少，剩下取消；FOK 要全部成交，否則整筆不成立。
 */
final class TradingEngine {
    private array $lastPrices = [];
    private array $bands = [];
    private array $bots = [];

    public function __construct(private Db $db, private array $market) {}

    // ---------- 下單、預覽、查詢、取消 ----------

    /** $channel：web 是網站，api 是 AI 工具。 */
    public function order(int $userId, array $input, DateTimeImmutable $now, string $channel = 'web'): array {
        $started = hrtime(true);
        $o = $this->normalize($userId, $input);
        return $this->db->tx(function () use ($userId, $o, $now, $channel, $started): array {
            $comp = $this->db->lockMarket();
            $mid = $this->member($userId);
            if ($existing = $this->existing($mid, $o)) return $this->view($existing);
            $now = afterWait($now, $started);
            $this->checkMarket($comp, $now);
            $check = $this->check($mid, $o, $now);
            $id = $this->insert($mid, $o + ['reserve' => $check['reserve'], 'protect' => $check['protect'], 'channel' => $channel], $now);
            $this->match($id, $check['batch'], $now);
            return $this->view($this->instruction($id));
        });
    }

    /** 試算：和真的下單做一樣的檢查，但不寫入任何東西。 */
    public function preview(int $userId, array $input, DateTimeImmutable $now): array {
        $o = $this->normalize($userId, $input);
        return $this->db->tx(function () use ($userId, $o, $now): array {
            ['symbol' => $symbol, 'side' => $side, 'quantity' => $qty, 'type' => $type, 'limit' => $limit, 'tif' => $tif] = $o;
            $mid = $this->member($userId);
            $result = ['preview_only' => true, 'valid' => true,
                'normalized_order' => ['symbol' => $symbol, 'side' => $side, 'quantity' => $qty, 'order_type' => $type, 'limit_price_cents' => $limit, 'time_in_force' => $tif, 'idempotency_key' => $o['key']],
                'quote' => null, 'amount_basis' => 'existing_instruction', 'required_cash_cents' => 0, 'reserved_shares' => 0, 'immediate_quantity' => 0, 'estimated_amount_cents' => null, 'estimated_fee_cents' => 0,
                'warnings' => ['Preview does not reserve funds or lock the order book; submission revalidates.']];
            if ($existing = $this->existing($mid, $o)) {
                $view = $this->view($existing);
                return array_replace($result, ['expected_status' => $view['status'], 'existing_instruction' => $view, 'estimated_amount_cents' => $view['amount_cents'] ?? null]);
            }
            $this->checkMarket($this->db->row('SELECT * FROM competitions WHERE id=1'), $now);
            $check = $this->check($mid, $o, $now);
            $walk = $check['walk'];
            $rest = $qty - $walk['quantity'];
            $resting = $type === 'limit' && $rest > 0;
            $book = $this->book($symbol);
            return array_replace($result, [
                'quote' => ['batch_id' => $check['batch'], 'price_cents' => $this->lastPrice($symbol), 'at' => iso($this->db->value('SELECT slot_at FROM market_batches WHERE id=?', [$check['batch']])),
                    'best_bid_cents' => $book['bids'][0]['price_cents'] ?? null, 'best_ask_cents' => $book['asks'][0]['price_cents'] ?? null,
                    'limit_down_cents' => $check['low'], 'limit_up_cents' => $check['high'], 'reference_cents' => $check['ref']],
                'expected_status' => match (true) { $rest === 0 => 'filled', $tif !== 'ROD' => 'partially_filled', $walk['quantity'] > 0 => 'partially_filled_then_resting', default => 'pending' },
                'immediate_quantity' => $walk['quantity'],
                'average_price_cents' => $walk['quantity'] ? intdiv($walk['amount'] + intdiv($walk['quantity'], 2), $walk['quantity']) : null,
                'required_cash_cents' => $check['need'],
                'reserved_shares' => in_array($side, ['sell', 'cover'], true) ? $qty : 0,
                'estimated_amount_cents' => $walk['amount'] + ($resting ? $rest * $limit : 0),
                'estimated_fee_cents' => $walk['fee'] + ($resting ? MarketRules::fee($rest * $limit) : 0),
                'amount_basis' => match (true) { $resting => $walk['quantity'] ? 'order_book_then_limit_price' : 'limit_price', $check['protect'] !== null && $rest > 0 => 'order_book_then_limit_up', default => 'order_book' },
            ]);
        });
    }

    /** 用委託編號或識別碼查自己的一張委託。 */
    public function lookup(int $userId, array $query): array {
        $id = $query['instruction_id'] ?? null;
        if (count(array_intersect_key($query, ['instruction_id' => 1, 'idempotency_key' => 1])) !== 1 || ($id !== null && !preg_match('/^[1-9][0-9]{0,17}$/D', is_scalar($id) ? (string)$id : ''))) {
            throw new GameError('請指定一個有效的委託編號或識別碼。', 'invalid_instruction_query');
        }
        [$field, $value] = $id !== null ? ['id', $id] : ['idempotency_key', Check::key($query['idempotency_key'] ?? null)];
        $row = $this->db->row("SELECT i.* FROM trade_instructions i JOIN memberships m ON m.id=i.membership_id WHERE m.competition_id=1 AND m.user_id=? AND i.$field=?", [$userId, $value]);
        return $row ? $this->view($row) : throw new GameError('找不到這筆委託。', 'instruction_not_found', 404);
    }

    public function cancel(int $userId, int $id, DateTimeImmutable $now): array {
        return $this->db->tx(function () use ($userId, $id, $now): array {
            $this->db->lockMarket();
            $this->lookup($userId, ['instruction_id' => $id]);
            $this->cancelWhere('id=?', [$id], 'user_cancelled', $now);
            return $this->view($this->instruction($id));
        });
    }

    // ---------- 下單前的檢查 ----------

    private function normalize(int $userId, array $input): array {
        Check::player($this->db, $userId);
        $o = ['symbol' => $input['symbol'] ?? null, 'side' => $input['side'] ?? null, 'quantity' => $input['quantity'] ?? null, 'type' => $input['order_type'] ?? 'market', 'limit' => $input['limit_price_cents'] ?? null];
        ['symbol' => $symbol, 'side' => $side, 'quantity' => $qty, 'type' => $type, 'limit' => $limit] = $o;
        if (!is_string($symbol) || !isset($this->market['companies'][$symbol])) throw new GameError('沒有這檔股票。', 'invalid_symbol');
        if (!in_array($side, ['buy', 'sell', 'short', 'cover'], true)) throw new GameError('交易方向不對。', 'invalid_side');
        if (!is_int($qty) || $qty < 1 || $qty > 1000000) throw new GameError('股數要是 1–1,000,000 的整數。', 'invalid_quantity');
        if (!in_array($type, ['market', 'limit'], true)) throw new GameError('委託種類不正確。', 'invalid_order_type');
        if ($type === 'market') $o['limit'] = null;
        elseif (!is_int($limit) || $limit < 100 || $limit > 2147483647) throw new GameError('限價最少 1 元（100 分），要是整數分。', 'invalid_limit_price');
        elseif (!MarketRules::onTick($limit)) {
            throw new GameError(sprintf('限價 %s 元不符合升降單位：這個價位每檔 %s 元，可改為 %s 或 %s 元。',
                ...array_map(fn($c) => number_format($c / 100, 2), [$limit, MarketRules::tick($limit), MarketRules::floorTick($limit), MarketRules::ceilTick($limit)])), 'invalid_tick_size');
        }
        $o['tif'] = $input['time_in_force'] ?? self::defaultTif($type);
        if (!in_array($o['tif'], ['ROD', 'IOC', 'FOK'], true)) throw new GameError('有效期別只能是 ROD、IOC 或 FOK。', 'invalid_time_in_force');
        $o['leverage'] = $input['leverage'] ?? 1;
        if (!in_array($o['leverage'], Leverage::LEVELS, true)) throw new GameError('槓桿倍數要是 ' . implode('、', Leverage::LEVELS) . ' 倍。', 'invalid_leverage');
        if (in_array($side, ['sell', 'cover'], true)) $o['leverage'] = 1; // 只有開倉才用槓桿
        return $o + ['hash' => hash('sha256', json($o)), 'key' => Check::key($input['idempotency_key'] ?? null)];
    }

    /** 沒指定有效期別時：限價單掛到當天結束，市價單成交不完就取消。 */
    public static function defaultTif(string $type): string { return $type === 'limit' ? 'ROD' : 'IOC'; }

    private function member(int $userId): int {
        return $this->db->value('SELECT id FROM memberships WHERE competition_id=1 AND user_id=?', [$userId]) ?? throw new GameError('先加入競賽。', 'not_joined', 409);
    }

    /** 同一個識別碼已經下過單就回傳那一張（網路重送時不會重複買）。 */
    private function existing(int $mid, array $o): ?array {
        $row = $this->db->row('SELECT * FROM trade_instructions WHERE membership_id=? AND idempotency_key=?', [$mid, $o['key']]);
        if ($row) Check::sameRequest($row, $o['hash']);
        return $row;
    }

    private function checkMarket(?array $comp, DateTimeImmutable $now): void {
        Check::open($comp, $now);
        if ($now->getTimestamp() - utc($comp['last_tick_at'])->getTimestamp() > MarketClock::seconds($comp, MarketRules::STALE_QUOTE_SECONDS)) throw new GameError('行情暫停更新中。', 'stale_market', 409);
    }

    /** 檢查價格、股數、資金，並算出掛單期間要圈存多少錢。 */
    private function check(int $mid, array $o, DateTimeImmutable $now): array {
        ['symbol' => $symbol, 'side' => $side, 'quantity' => $qty, 'type' => $type, 'limit' => $limit, 'tif' => $tif, 'leverage' => $lev] = $o;
        $band = $this->band($symbol, $now);
        if ($type === 'limit' && ($limit < $band['low'] || $limit > $band['high'])) throw new GameError(sprintf('限價要在今天的漲跌停 %.2f–%.2f 元之間。', $band['low'] / 100, $band['high'] / 100), 'price_limit', 409);
        if (!$this->isBot($mid)) {
            if (($type === 'limit' || $tif === 'ROD') && (int)$this->db->value("SELECT COUNT(*) FROM trade_instructions WHERE membership_id=? AND status='pending'", [$mid]) >= MarketRules::MAX_PENDING_ORDERS_PER_USER) {
                throw new GameError('同時最多只能保留 ' . MarketRules::MAX_PENDING_ORDERS_PER_USER . ' 筆未成交委託，先撤掉幾筆再掛。', 'too_many_pending_orders', 409);
            }
            if ($side === 'buy' && ($this->short($mid, $symbol)['quantity'] > 0 || $this->db->value("SELECT 1 FROM trade_instructions WHERE membership_id=? AND symbol=? AND side='short' AND status='pending' LIMIT 1", [$mid, $symbol]))) {
                throw new GameError('你目前有這檔的空單，先買回平倉才能買進。', 'opposite_position_open', 409);
            }
            if ($side === 'short' && (($this->db->value('SELECT quantity FROM positions WHERE membership_id=? AND symbol=?', [$mid, $symbol]) ?? 0) > 0 || $this->db->value("SELECT 1 FROM trade_instructions WHERE membership_id=? AND symbol=? AND side='buy' AND status='pending' LIMIT 1", [$mid, $symbol]))) {
                throw new GameError('你目前持有這檔現股，先賣出才能放空。', 'opposite_position_open', 409);
            }
        }
        if (in_array($side, ['sell', 'cover'], true) && $qty > $this->db->value('SELECT free_shares(?,?,?,0)', [$mid, $symbol, $side])) {
            throw $side === 'sell' ? new GameError('可賣股數不足。', 'insufficient_shares', 409) : new GameError('可買回股數不足。', 'insufficient_short_shares', 409);
        }
        $walk = $this->walk($o, $mid, $band);
        if ($tif === 'FOK' && $walk['quantity'] < $qty) throw new GameError('現在不能馬上全部成交，FOK 委託整筆取消。', 'fok_not_filled', 409);
        if ($type === 'market' && $tif !== 'ROD' && $walk['quantity'] === 0) {
            $buySide = in_array($side, ['buy', 'cover'], true);
            $atLimit = $buySide ? $this->lastPrice($symbol) >= $band['high'] : $this->lastPrice($symbol) <= $band['low'];
            $msg = $atLimit ? ($buySide ? '已經漲停鎖住了，暫時沒人要賣。' : '已經跌停鎖住了，暫時沒人要買。') : ($buySide ? '暫時沒有人掛賣單，等幾秒再試。' : '暫時沒有人掛買單，等幾秒再試。');
            throw new GameError($msg, 'no_liquidity', 409);
        }

        // 市價 ROD 可能一路掛到漲停才成交，所以還沒成交的部分用漲停價圈存。
        $protect = $type === 'market' && $tif === 'ROD' ? $band['high'] : null;
        $need = 0;
        if (in_array($side, ['buy', 'short'], true)) {
            $need = $limit !== null ? Leverage::reserve($qty, $limit, $lev)
                : Leverage::margin($walk['amount'], $lev) + $walk['fee'] + ($protect === null ? 0 : Leverage::reserve($qty - $walk['quantity'], $protect, $lev));
            if ($need > $this->db->value('SELECT free_cash(?,0)', [$mid])) throw new GameError('可用資金不足（含手續費）。', 'insufficient_cash', 409);
        }
        if (in_array($side, ['short', 'cover'], true)) {
            $short = $this->short($mid, $symbol);
            if ($side === 'cover' && $walk['quantity'] > 0) $this->release($short, $walk['quantity'], $walk['amount']);
        }
        return $band + ['batch' => $this->latestBatch(), 'reserve' => ($limit ?? $protect) === null ? 0 : $need, 'protect' => $protect, 'need' => $need, 'walk' => $walk];
    }

    /** 沿著對面的掛單走一遍，估算現在能成交多少、要多少錢。 */
    private function walk(array $o, int $mid, array $band): array {
        $left = $o['quantity'];
        $amount = $fee = 0;
        foreach ($this->makers($o['symbol'], $o['side'], $o['limit'], $mid, $band, MarketRules::MAX_FILLS_PER_ORDER) as $maker) {
            $take = min($left, $maker['quantity'] - $maker['filled_quantity']);
            $amount += $take * $maker['price'];
            $fee += MarketRules::fee($take * $maker['price']);
            $left -= $take;
        }
        return ['quantity' => $o['quantity'] - $left, 'amount' => $amount, 'fee' => $fee];
    }

    // ---------- 撮合 ----------

    private static function isBid(string $side): bool { return $side === 'buy' || $side === 'cover'; }
    /** 對面的方向（SQL 片段）：買方找賣方，賣方找買方。 */
    private static function opposite(string $side): string { return self::isBid($side) ? "('sell','short')" : "('buy','cover')"; }

    /** 對面可以成交的掛單，照撮合順序：市價單先，再來價格最好的，同價看誰先掛。 */
    private function makers(string $symbol, string $side, ?int $limit, int $mid, array $band, int $count): array {
        $bid = self::isBid($side);
        $rows = $this->db->rows("SELECT * FROM trade_instructions WHERE symbol=? AND status='pending' AND side IN " . self::opposite($side) . " AND membership_id<>?
            AND (order_type='market' OR limit_price_cents BETWEEN ? AND ?) ORDER BY order_type='limit',limit_price_cents " . ($bid ? 'ASC' : 'DESC') . ",id LIMIT $count",
            [$symbol, $mid, $bid ? $band['low'] : $limit ?? $band['low'], $bid ? $limit ?? $band['high'] : $band['high']]);
        foreach ($rows as &$row) $row['price'] = $row['limit_price_cents'] ?? $this->marketPrice($symbol, $side, $limit, $band);
        return $rows;
    }

    /** 和「掛著的市價單」成交的價格：用它那一側最好的限價，沒有就用來單的限價或最後成交價。 */
    private function marketPrice(string $symbol, string $side, ?int $limit, array $band): int {
        $bid = self::isBid($side);
        $price = $this->db->value('SELECT ' . ($bid ? 'MIN' : 'MAX') . "(limit_price_cents) FROM trade_instructions WHERE symbol=? AND status='pending' AND side IN " . self::opposite($side) . ' AND limit_price_cents BETWEEN ? AND ?',
            [$symbol, $band['low'], $band['high']]) ?? $limit ?? $this->lastPrice($symbol);
        if ($limit !== null) $price = $bid ? min($price, $limit) : max($price, $limit);
        return max($band['low'], min($band['high'], $bid ? MarketRules::floorTick($price) : MarketRules::ceilTick($price)));
    }

    /** 讓一張委託和對面成交，直到全部成交、沒有對手或超出價格。 */
    public function match(int $id, int $batch, DateTimeImmutable $now): void {
        $i = $this->instruction($id);
        $band = $this->band($i['symbol'], $now);
        $bid = self::isBid($i['side']);
        for ($n = 0; $n < MarketRules::MAX_FILLS_PER_ORDER && $i['status'] === 'pending'; $n++) {
            $maker = $this->makers($i['symbol'], $i['side'], $i['limit_price_cents'], $i['membership_id'], $band, 1)[0] ?? null;
            if (!$maker) break;
            $qty = min($i['quantity'] - $i['filled_quantity'], $maker['quantity'] - $maker['filled_quantity']);
            $this->db->exec('SAVEPOINT fill');
            try {
                $this->settle($bid ? $i : $maker, $bid ? $maker : $i, $qty, $maker['price'], $bid ? 'buy' : 'sell', $batch, $now);
            } catch (FillRejected $e) { // 有一方付不出來：復原這一筆，取消那一方的委託，再找下一張
                $this->db->exec('ROLLBACK TO SAVEPOINT fill');
                $this->cancelWhere('id=?', [$e->instructionId], $e->error->tag, $now);
            }
            $i = $this->instruction($id);
        }
        if ($i['status'] !== 'pending') return;
        if ($i['time_in_force'] !== 'ROD') {
            $this->cancelWhere('id=?', [$id], $i['filled_quantity'] > 0 ? 'partial_no_liquidity' : 'no_liquidity', $now);
        } elseif ($i['protect_price_cents'] !== null && in_array($i['side'], ['buy', 'short'], true)) { // 市價 ROD 的剩餘部分改用漲停價圈存
            $reserve = Leverage::reserve($i['quantity'] - $i['filled_quantity'], $i['protect_price_cents'], $i['leverage']);
            if ($reserve > $this->db->value('SELECT free_cash(?,?)', [$i['membership_id'], $id])) $this->cancelWhere('id=?', [$id], 'insufficient_cash', $now);
            else $this->db->run('UPDATE trade_instructions SET reserved_cash_cents=? WHERE id=?', [$reserve, $id]);
        }
    }

    /** 一筆成交：寫入成交紀錄，再分別處理買方和賣方的錢與股票。 */
    private function settle(array $buy, array $sell, int $qty, int $price, string $taker, int $batch, DateTimeImmutable $now): void {
        $fee = MarketRules::fee($qty * $price);
        $fill = $this->db->insert('trade_fills', ['competition_id' => 1, 'symbol' => $buy['symbol'], 'trade_date' => MarketRules::tradeDate($now), 'batch_id' => $batch, 'price_cents' => $price, 'quantity' => $qty,
            'buy_instruction_id' => $buy['id'], 'sell_instruction_id' => $sell['id'], 'buyer_membership_id' => $buy['membership_id'], 'seller_membership_id' => $sell['membership_id'],
            'taker_side' => $taker, 'buyer_fee_cents' => $fee, 'seller_fee_cents' => $fee, 'created_at' => stamp($now, 'Y-m-d H:i:s.v')]);
        foreach (['buy' => $buy, 'sell' => $sell] as $role => $party) {
            try {
                $this->settleParty($party, $qty, $price, $fee, $fill, $batch, $now, $taker === $role);
            } catch (GameError $e) {
                throw new FillRejected($party['id'], $e);
            }
        }
        $this->lastPrices[$buy['symbol']] = $price;
    }

    private function settleParty(array $i, int $qty, int $price, int $fee, int $fill, int $batch, DateTimeImmutable $now, bool $taker): void {
        ['id' => $id, 'membership_id' => $mid, 'symbol' => $symbol, 'side' => $side, 'leverage' => $lev] = $i;
        $amount = $qty * $price;
        $margin = Leverage::margin($amount, $lev);
        $left = $i['quantity'] - $i['filled_quantity'] - $qty;
        $forced = $i['reason'] === 'maintenance_cover';

        // 這張委託剩下的部分還要圈存多少
        $basis = $i['limit_price_cents'] ?? $i['protect_price_cents'];
        $reserved = in_array($side, ['buy', 'short'], true) && $basis !== null ? Leverage::reserve($left, $basis, $lev) : 0;
        if ($taker && $i['limit_price_cents'] === null) $reserved = max(0, min($reserved, $i['reserved_cash_cents'] - $margin - $fee));
        $cash = $this->db->value('SELECT cash_cents FROM memberships WHERE id=?', [$mid]);
        $free = $this->db->value('SELECT free_cash(?,?)', [$mid, $id]) - $reserved;

        $delta = match ($side) {
            'buy' => $this->buyShares($mid, $symbol, $qty, $amount, $margin, $fee),
            'sell' => $this->sellShares($mid, $symbol, $qty, $amount, $fee),
            'short' => $this->openShort($mid, $symbol, $qty, $price, $margin, $fee, $lev),
            'cover' => $this->coverShort($mid, $symbol, $qty, $amount, $fee),
        };
        if ($free + $delta < 0) {
            if (!$forced || $side !== 'sell') throw new GameError('可用現金不足（含手續費）。', 'insufficient_cash', 409);
            $delta = -max(0, $free); // 強制平倉虧到不夠還：最多扣到可用現金歸零
        }

        // 先更新委託（釋放圈存），再扣現金
        $this->db->run('UPDATE trade_instructions SET filled_quantity=filled_quantity+?,reserved_cash_cents=?,status=?,completed_at=? WHERE id=?', [$qty, $reserved, $left ? 'pending' : 'filled', $left ? null : stamp($now), $id]);
        $this->db->run('UPDATE memberships SET cash_cents=? WHERE id=?', [$cash + $delta, $mid]);
        if ($this->isBot($mid)) return; // 機器人只留成交紀錄；玩家另外有對帳單與總帳
        $order = $this->db->insert('orders', ['membership_id' => $mid, 'symbol' => $symbol, 'side' => $side, 'quantity' => $qty, 'batch_id' => $batch, 'price_cents' => $price, 'amount_cents' => $amount, 'fee_cents' => $fee,
            'created_at' => stamp($now), 'source' => $forced ? 'forced_cover' : 'user', 'instruction_id' => $id, 'fill_id' => $fill]);
        $this->db->insert('cash_ledger', ['membership_id' => $mid, 'order_id' => $order, 'delta_cents' => $delta, 'balance_after_cents' => $cash + $delta]);
    }

    /** 買進：增加股數與成本；槓桿部分記成借款。回傳現金變動。 */
    private function buyShares(int $mid, string $symbol, int $qty, int $amount, int $margin, int $fee): int {
        $this->db->run('INSERT INTO positions(membership_id,symbol,quantity,cost_basis_cents,loan_cents) VALUES(?,?,?,?,?) AS n
            ON DUPLICATE KEY UPDATE quantity=positions.quantity+n.quantity,cost_basis_cents=positions.cost_basis_cents+n.cost_basis_cents,loan_cents=positions.loan_cents+n.loan_cents', [$mid, $symbol, $qty, $amount + $fee, $amount - $margin]);
        return -$margin - $fee;
    }

    /** 賣出：成本與借款按比例減少，賣得的錢先還借款。 */
    private function sellShares(int $mid, string $symbol, int $qty, int $amount, int $fee): int {
        $p = $this->db->row('SELECT * FROM positions WHERE membership_id=? AND symbol=?', [$mid, $symbol]);
        $owned = $p['quantity'] ?? 0;
        if ($qty > $owned) throw new GameError('可賣股數不足。', 'insufficient_shares', 409);
        $share = fn(int $total) => intdiv($total * $qty + intdiv($owned, 2), $owned);
        $repay = $share($p['loan_cents']);
        $this->db->run('UPDATE positions SET quantity=quantity-?,cost_basis_cents=cost_basis_cents-?,loan_cents=loan_cents-? WHERE membership_id=? AND symbol=?', [$qty, $share($p['cost_basis_cents']), $repay, $mid, $symbol]);
        return $amount - $repay - $fee;
    }

    /** 放空：賣得的錢和保證金都鎖住。 */
    private function openShort(int $mid, string $symbol, int $qty, int $price, int $margin, int $fee, int $lev): int {
        $s = $this->short($mid, $symbol);
        $next = ['quantity' => $s['quantity'] + $qty, 'proceeds_cents' => $s['proceeds_cents'] + $qty * $price, 'collateral_cents' => $s['collateral_cents'] + $margin, 'leverage' => max($lev, $s['leverage'])];
        if (self::shortAtRisk($next, $price, 30)) throw new GameError('維持率不足。', 'insufficient_margin', 409);
        $this->db->run('INSERT INTO short_positions(membership_id,symbol,quantity,proceeds_cents,collateral_cents,leverage) VALUES(?,?,?,?,?,?) AS n
            ON DUPLICATE KEY UPDATE quantity=n.quantity,proceeds_cents=n.proceeds_cents,collateral_cents=n.collateral_cents,leverage=n.leverage', [$mid, $symbol, ...array_values($next)]);
        return -$margin - $fee;
    }

    /** 回補：買回股票還掉，鎖住的錢按比例放出來。 */
    private function coverShort(int $mid, string $symbol, int $qty, int $amount, int $fee): int {
        $s = $this->short($mid, $symbol);
        if ($qty > $s['quantity']) throw new GameError('可買回股數不足。', 'insufficient_short_shares', 409);
        [$proceeds, $collateral] = $this->release($s, $qty, $amount);
        $this->db->run('UPDATE short_positions SET leverage=IF(quantity=?,1,leverage),quantity=quantity-?,proceeds_cents=proceeds_cents-?,collateral_cents=collateral_cents-? WHERE membership_id=? AND symbol=?', [$qty, $qty, $proceeds, $collateral, $mid, $symbol]);
        return $proceeds + $collateral - $amount - $fee;
    }

    private function short(int $mid, string $symbol): array {
        $s = $this->db->row('SELECT * FROM short_positions WHERE membership_id=? AND symbol=?', [$mid, $symbol]) ?? ['quantity' => 0, 'proceeds_cents' => 0, 'collateral_cents' => 0, 'leverage' => 1, 'risk_error' => null];
        if ($s['risk_error']) throw new GameError('這筆空單要找管理員處理。', 'short_risk_error', 409);
        return $s;
    }

    /** 回補 $qty 股時放出來的 [賣出所得, 保證金]。 */
    private function release(array $short, int $qty, int $amount): array {
        $part = [intdiv($short['proceeds_cents'] * $qty, $short['quantity']), intdiv($short['collateral_cents'] * $qty, $short['quantity'])];
        if (array_sum($part) < $amount) throw new GameError('買回金額超過鎖定款，要找管理員處理。', 'cover_exceeds_locked_funds', 409);
        return $part;
    }

    /** 空單維持率不足：沒開槓桿看 130%；有開槓桿看剩餘保證金是否低於 $pct%。 */
    private static function shortAtRisk(array $s, int $price, int $pct): bool {
        $liability = $s['quantity'] * $price;
        $locked = $s['proceeds_cents'] + $s['collateral_cents'];
        return $s['leverage'] <= 1 ? $locked * 100 < $liability * 130 : $locked - $liability < intdiv($s['collateral_cents'] * $pct, 100);
    }

    // ---------- 每次報價時由背景程式呼叫 ----------

    /** ROD 只在當天有效：換日後取消前一天的掛單。 */
    public function expireDay(DateTimeImmutable $now): int { return $this->cancelWhere('created_at<?', [stamp(taipeiDay($now))], 'expired_end_of_day', $now); }

    /** 維持率不足的空單與槓桿部位，系統用市價強制平倉。 */
    public function marginCalls(int $batch, DateTimeImmutable $now): void {
        foreach ($this->db->rows('SELECT * FROM short_positions WHERE quantity>0 AND risk_error IS NULL ORDER BY membership_id,symbol') as $s) {
            $price = $this->lastPrice($s['symbol']);
            if (!self::shortAtRisk($s, $price, 25)) continue;
            $enough = $s['quantity'] * $price <= $s['proceeds_cents'] + $s['collateral_cents'];
            $this->forceClose($s, 'cover', $enough, $batch, $now);
            if (!$enough) $this->db->run("UPDATE short_positions SET risk_error='cover_exceeds_locked_funds' WHERE membership_id=? AND symbol=?", [$s['membership_id'], $s['symbol']]);
        }
        foreach ($this->db->rows('SELECT * FROM positions WHERE quantity>0 AND loan_cents>0 ORDER BY membership_id,symbol') as $p) {
            $equity = $p['quantity'] * $this->lastPrice($p['symbol']) - $p['loan_cents'];
            if ($equity < max(intdiv($p['loan_cents'] * 5, 100), intdiv(max(1, $p['cost_basis_cents'] - $p['loan_cents']) * 25, 100))) $this->forceClose($p, 'sell', true, $batch, $now);
        }
    }

    private function forceClose(array $position, string $side, bool $trade, int $batch, DateTimeImmutable $now): void {
        ['membership_id' => $mid, 'symbol' => $symbol, 'quantity' => $qty] = $position;
        $this->cancelWhere('membership_id=? AND symbol=? AND side IN ' . ($side === 'cover' ? "('short','cover')" : "('buy','sell')"), [$mid, $symbol], 'maintenance_cover', $now);
        // 識別碼有 '!'，玩家不可能先佔用
        if ($trade) $this->match($this->insert($mid, ['symbol' => $symbol, 'side' => $side, 'quantity' => $qty, 'key' => "!forced-$side-$batch-$mid-$symbol", 'reason' => 'maintenance_cover'], $now), $batch, $now);
    }

    /** 機器人下單；錢或股票不夠就直接略過。 */
    public function botOrder(int $mid, string $symbol, string $side, int $qty, ?int $limit, int $batch, DateTimeImmutable $now): void {
        $type = $limit === null ? 'market' : 'limit';
        $o = ['symbol' => $symbol, 'side' => $side, 'quantity' => $qty, 'type' => $type, 'limit' => $limit, 'tif' => self::defaultTif($type), 'leverage' => 1];
        try {
            $check = $this->check($mid, $o, $now);
        } catch (GameError) {
            return;
        }
        $this->match($this->insert($mid, $o + ['reserve' => $check['reserve'], 'key' => 'bot-' . bin2hex(random_bytes(8))], $now), $batch, $now);
    }

    /** 造市商重新掛單。$levels = ['buy' => [[價格, 股數], …], 'sell' => […]]，沿用原本的委託列以免資料暴增。 */
    public function requote(int $mid, string $symbol, array $levels, int $batch, DateTimeImmutable $now): void {
        $mine = "membership_id=? AND symbol=? AND side=?";
        foreach ($levels as $side => $want) {
            $args = [$mid, $symbol, $side];
            $this->cancelWhere("$mine AND filled_quantity>0", $args, 'requote', $now); // 已部分成交的單不能改價，換新的
            $ids = array_column($this->db->rows("SELECT id FROM trade_instructions WHERE $mine AND status='pending' ORDER BY limit_price_cents " . ($side === 'buy' ? 'DESC' : 'ASC') . ',id', $args), 'id');
            foreach (array_splice($ids, count($want)) as $extra) $this->cancelWhere('id=?', [$extra], 'requote', $now);
            if (!$want) continue;
            // 先把舊單的圈存放掉，再一次寫入新的價格和股數
            $this->db->run("UPDATE trade_instructions SET quantity=1,reserved_cash_cents=0 WHERE $mine AND status='pending'", $args);
            $values = [];
            foreach ($want as $k => [$price, $qty]) array_push($values, $ids[$k] ?? 0, $mid, $symbol, $side, $qty, $price, $side === 'buy' ? Leverage::reserve($qty, $price, 1) : 0, 'mm-' . bin2hex(random_bytes(8)), stamp($now));
            $this->db->run('INSERT INTO trade_instructions(id,membership_id,symbol,side,quantity,limit_price_cents,reserved_cash_cents,idempotency_key,created_at,order_type,request_hash)
                VALUES' . implode(',', array_fill(0, count($want), "(?,?,?,?,?,?,?,?,?,'limit','')")) . ' AS n
                ON DUPLICATE KEY UPDATE quantity=n.quantity,limit_price_cents=n.limit_price_cents,reserved_cash_cents=n.reserved_cash_cents', $values);
            // 只有在對面真的有別人掛單時，才做撮合交叉檢查（省掉空轉查詢，加快每 5 秒 tick）
            if ($this->db->value("SELECT 1 FROM trade_instructions WHERE symbol=? AND status='pending' AND membership_id<>? AND side IN " . self::opposite($side) . ' LIMIT 1', [$symbol, $mid])) {
                $crossing = $this->db->rows("SELECT i.id FROM trade_instructions i WHERE $mine AND status='pending' AND EXISTS (SELECT 1 FROM trade_instructions o WHERE o.symbol=i.symbol AND o.status='pending' AND o.side IN " . self::opposite($side) . '
                    AND o.membership_id<>i.membership_id AND (o.limit_price_cents IS NULL OR o.limit_price_cents' . ($side === 'buy' ? '<=' : '>=') . 'i.limit_price_cents)) ORDER BY id', $args);
                foreach ($crossing as $i) $this->match($i['id'], $batch, $now);
            }
        }
    }

    // ---------- 查詢 ----------

    /** 可用現金，以及每檔股票可賣、可回補的股數。 */
    public function resources(int $mid): array {
        $r = $this->db->row('SELECT cash_cents-free_cash(id,0) reserved_cash_cents,free_cash(id,0) available_cash_cents FROM memberships WHERE id=?', [$mid]);
        $r['symbols'] = array_column($this->db->rows("SELECT symbol,free_shares(?,symbol,'sell',0) available_quantity,free_shares(?,symbol,'cover',0) cover_quantity FROM companies", [$mid, $mid]), null, 'symbol');
        return $r;
    }

    /** 玩家的委託：全部掛單加最近 100 筆已完成的。 */
    public function instructions(int $mid): array {
        $rows = $this->db->rows("(SELECT * FROM trade_instructions WHERE membership_id=? AND status='pending') UNION ALL (SELECT * FROM trade_instructions WHERE membership_id=? AND status<>'pending' ORDER BY id DESC LIMIT 100) ORDER BY id DESC", [$mid, $mid]);
        $totals = $this->totals(array_column($rows, 'id'));
        return array_map(fn($i) => $this->view($i, $totals), $rows);
    }

    public function shortPositions(int $mid, int $batch): array {
        $rows = $this->db->rows('SELECT s.*,c.name,s.quantity*p.price_cents liability_cents FROM short_positions s JOIN companies c USING(symbol) JOIN prices p ON p.symbol=s.symbol AND p.batch_id=? WHERE s.membership_id=? AND s.quantity>0 ORDER BY s.symbol', [$batch, $mid]);
        return array_map(function (array $s): array {
            $locked = $s['collateral_cents'] + $s['proceeds_cents'];
            return ['locked_cents' => $locked, 'unrealized_cents' => $s['proceeds_cents'] - $s['liability_cents'], 'maintenance_pct' => round(100 * $locked / max(1, $s['liability_cents']), 2),
                'leverage' => $s['collateral_cents'] > 0 ? round($s['proceeds_cents'] / $s['collateral_cents'], 1) : 1] + $s;
        }, $rows);
    }

    /** 最後成交價；合股之前的成交是舊單位，不算；沒成交過就用最新報價。 */
    public function lastPrice(string $symbol): int {
        return $this->lastPrices[$symbol] ??= $this->db->value('SELECT price_cents FROM trade_fills WHERE competition_id=1 AND symbol=? AND id>COALESCE((SELECT MAX(last_fill_id) FROM corporate_actions WHERE symbol=?),0) ORDER BY id DESC LIMIT 1', [$symbol, $symbol])
            ?? $this->db->value('SELECT p.price_cents FROM market_batches b JOIN prices p ON p.batch_id=b.id AND p.symbol=? WHERE b.competition_id=1 ORDER BY b.slot_at DESC LIMIT 1', [$symbol]);
    }

    /** 今天的參考價與漲跌停；當天第一次呼叫時，把最後價格定為參考價。 */
    public function band(string $symbol, DateTimeImmutable $now): array {
        $date = MarketRules::tradeDate($now);
        if (isset($this->bands["$symbol|$date"])) return $this->bands["$symbol|$date"];
        $find = fn() => $this->db->value('SELECT ref_cents FROM daily_reference WHERE competition_id=1 AND symbol=? AND trade_date=?', [$symbol, $date]);
        if (!$find()) $this->db->run('INSERT IGNORE INTO daily_reference(competition_id,symbol,trade_date,ref_cents) VALUES(1,?,?,?)', [$symbol, $date, $this->lastPrice($symbol)]);
        $ref = $find();
        [$low, $high] = MarketRules::band($ref);
        return $this->bands["$symbol|$date"] = ['ref' => $ref, 'low' => $low, 'high' => $high];
    }

    /** 五檔報價：同價位的掛單加總，最好的價格在前。 */
    public function books(int $depth = 5, ?string $symbol = null): array {
        $out = [];
        foreach ($this->db->rows("SELECT symbol,side IN ('buy','cover') bid,limit_price_cents p,SUM(quantity-filled_quantity) q,COUNT(*) n FROM trade_instructions
            WHERE status='pending' AND order_type='limit' AND symbol=COALESCE(?,symbol) GROUP BY symbol,bid,p ORDER BY p", [$symbol]) as $r) {
            $out[$r['symbol']][$r['bid'] ? 'bids' : 'asks'][] = ['price_cents' => $r['p'], 'quantity' => (int)$r['q'], 'orders' => $r['n']];
        }
        return array_map(fn($b) => ['bids' => array_slice(array_reverse($b['bids'] ?? []), 0, $depth), 'asks' => array_slice($b['asks'] ?? [], 0, $depth)], $out);
    }
    public function book(string $symbol, int $depth = 5): array { return $this->books($depth, $symbol)[$symbol] ?? ['bids' => [], 'asks' => []]; }

    // ---------- 小工具 ----------

    private function latestBatch(): int { return $this->db->value('SELECT id FROM market_batches WHERE competition_id=1 ORDER BY slot_at DESC LIMIT 1'); }
    private function instruction(int $id): array { return $this->db->row('SELECT * FROM trade_instructions WHERE id=?', [$id]); }
    private function isBot(int $mid): bool { return $this->bots[$mid] ??= $this->db->value('SELECT u.role FROM memberships m JOIN users u ON u.id=m.user_id WHERE m.id=?', [$mid]) === 'bot'; }

    private function insert(int $mid, array $o, DateTimeImmutable $now): int {
        $type = $o['type'] ?? 'market';
        return $this->db->insert('trade_instructions', ['membership_id' => $mid, 'symbol' => $o['symbol'], 'side' => $o['side'], 'order_type' => $type, 'quantity' => $o['quantity'], 'limit_price_cents' => $o['limit'] ?? null,
            'reserved_cash_cents' => $o['reserve'] ?? 0, 'idempotency_key' => $o['key'], 'request_hash' => $o['hash'] ?? '', 'created_at' => stamp($now), 'reason' => $o['reason'] ?? null,
            'time_in_force' => $o['tif'] ?? self::defaultTif($type), 'protect_price_cents' => $o['protect'] ?? null, 'channel' => $o['channel'] ?? null, 'leverage' => $o['leverage'] ?? 1]);
    }

    /** 取消符合條件的掛單並放掉圈存，回傳取消幾張。 */
    private function cancelWhere(string $where, array $args, string $reason, DateTimeImmutable $now): int {
        return $this->db->run("UPDATE trade_instructions SET status='cancelled',reserved_cash_cents=0,completed_at=?,reason=? WHERE status='pending' AND $where", [stamp($now), $reason, ...$args]);
    }

    /** 每張委託的成交合計。 */
    private function totals(array $ids): array {
        if (!$ids) return [];
        return array_column($this->db->rows('SELECT instruction_id,MAX(id) order_id,SUM(quantity) q,SUM(amount_cents) a,SUM(fee_cents) f,MAX(source) s,COUNT(*) n FROM orders WHERE instruction_id IN (' . implode(',', $ids) . ') GROUP BY instruction_id'), null, 'instruction_id');
    }

    /** 給網頁與 API 的委託內容。 */
    private function view(array $i, ?array $totals = null): array {
        $t = ($totals ?? $this->totals([$i['id']]))[$i['id']] ?? null;
        $view = array_intersect_key($i, array_flip(['id', 'quantity', 'filled_quantity', 'symbol', 'side', 'order_type', 'status', 'reason', 'limit_price_cents', 'reserved_cash_cents', 'time_in_force', 'leverage']))
            + ['instruction_id' => $i['id'], 'company_name' => $this->market['companies'][$i['symbol']]['name'] ?? $i['symbol'], 'order_id' => $t['order_id'] ?? null, 'created_at' => iso($i['created_at']), 'completed_at' => iso($i['completed_at'])];
        if ($t) $view += ['amount_cents' => (int)$t['a'], 'price_cents' => intdiv($t['a'] + intdiv((int)$t['q'], 2), (int)$t['q']), 'fee_cents' => (int)$t['f'], 'fills' => $t['n'], 'source' => $t['s']];
        return $view;
    }
}
