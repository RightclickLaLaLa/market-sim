<?php
declare(strict_types=1);
namespace MarketSim;

use DateTimeImmutable;

/**
 * 合股：每 N 股併成 1 股，股價變 N 倍，每個人的總資產不變。
 * 步驟：取消這檔的掛單 → 持股與空單除以 N → 湊不滿 N 股的零頭由造市商用現價收購 → 過去的價格全部乘以 N，讓走勢圖連續。
 * 成交紀錄與對帳單保留當時的單位；corporate_actions 記下從哪一筆開始換單位，對帳時才算得回來。
 */
final class CorporateActions {
    /** 每檔股票累計合了幾倍。 */
    public static function cumulativeRatios(Db $db): array {
        $out = [];
        foreach ($db->rows('SELECT symbol,ratio FROM corporate_actions') as $a) $out[$a['symbol']] = ($out[$a['symbol']] ?? 1) * $a['ratio'];
        return $out;
    }

    /** $apply=false 時完整跑一遍、檢查後復原（預演）。 */
    public static function reverseSplit(Db $db, string $symbol, int $ratio, DateTimeImmutable $now, bool $apply): array {
        if ($ratio < 2 || $ratio > 1000) throw new \InvalidArgumentException('ratio must be 2..1000');
        $db->beginTransaction();
        try {
            $summary = self::split($db, $symbol, $ratio, $now) + ['applied' => $apply];
            if (!$apply) $summary['audit'] = array_filter(IntegrityAudit::run($db));
            $apply ? $db->commit() : $db->rollBack();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        if ($apply) GameService::publicChanged($db);
        return $summary;
    }

    private static function split(Db $db, string $symbol, int $ratio, DateTimeImmutable $now): array {
        $db->lockMarket();
        $quote = $db->row('SELECT * FROM v_latest_quotes WHERE competition_id=1 AND symbol=?', [$symbol]) ?? throw new \InvalidArgumentException("unknown symbol $symbol");
        $price = $quote['price_cents'];
        $maker = $db->value("SELECT m.id FROM users u JOIN memberships m ON m.user_id=u.id AND m.competition_id=1 WHERE u.bot_kind='market_maker'") ?? throw new \RuntimeException('market maker account missing');
        $cancelled = $db->run("UPDATE trade_instructions SET status='cancelled',reserved_cash_cents=0,completed_at=?,reason='corporate_action' WHERE symbol=? AND status='pending'", [stamp($now), $symbol]);
        $lastFill = $db->value('SELECT COALESCE(MAX(id),0) FROM trade_fills');

        // 每個帳戶的新持股。零頭換成現金，對手是造市商。
        $accounts = $db->rows('SELECT m.id mid,u.role,COALESCE(p.quantity,0) `long`,COALESCE(p.cost_basis_cents,0) cost,COALESCE(s.quantity,0) short,COALESCE(s.proceeds_cents,0) proceeds,COALESCE(s.collateral_cents,0) collateral
            FROM memberships m JOIN users u ON u.id=m.user_id LEFT JOIN positions p ON p.membership_id=m.id AND p.symbol=? LEFT JOIN short_positions s ON s.membership_id=m.id AND s.symbol=?
            WHERE p.symbol IS NOT NULL OR s.symbol IS NOT NULL OR m.id=? ORDER BY m.id=?', [$symbol, $symbol, $maker, $maker]); // 造市商排最後
        $makerShares = $makerCash = $inLieu = $retired = 0;
        $diff = [];
        foreach ($accounts as &$a) {
            $cost = $a['cost'];
            $owned = $a['long'];
            $proceeds = $collateral = 0; // 空單零頭放出來的錢
            if ($a['mid'] === $maker) {
                $owned += $makerShares;
                if ($owned < 0) throw new \RuntimeException('market maker cannot deliver the short fractions');
                $cost += max(0, $makerShares) * $price;
                $a['cash'] = $makerCash;
                $retired = $owned % $ratio;
            } else {
                $longRest = $a['long'] % $ratio;
                $shortRest = $a['short'] % $ratio;
                $freed = fn(string $k) => $shortRest ? intdiv($a[$k] * $shortRest, $a['short']) : 0;
                [$proceeds, $collateral] = [$freed('proceeds'), $freed('collateral')];
                $a['cash'] = ($longRest - $shortRest) * $price + $proceeds + $collateral;
                $makerShares += $longRest - $shortRest;
                $makerCash -= ($longRest - $shortRest) * $price;
                $inLieu += ($longRest + $shortRest) * $price;
            }
            $a += ['long_after' => intdiv($owned, $ratio), 'short_after' => intdiv($a['short'], $ratio), 'proceeds_after' => $a['proceeds'] - $proceeds, 'collateral_after' => $a['collateral'] - $collateral];
            $a['cost_after'] = $owned ? intdiv($cost * $a['long_after'] * $ratio + intdiv($owned, 2), $owned) : 0;
            $change = ($a['long_after'] - $a['short_after']) * $ratio * $price + $a['proceeds_after'] + $a['collateral_after'] + $a['cash'] - (($a['long'] - $a['short']) * $price + $a['proceeds'] + $a['collateral']);
            if ($a['mid'] !== $maker && $change) $diff[$a['mid']] = $change;
        }
        unset($a);

        $action = $db->insert('corporate_actions', ['competition_id' => 1, 'symbol' => $symbol, 'ratio' => $ratio, 'price_before_cents' => $price, 'price_after_cents' => $price * $ratio,
            'effective_at' => $db->value("SELECT GREATEST(?,COALESCE((SELECT created_at FROM trade_fills WHERE id=?),'1970-01-01'))+INTERVAL 1000 MICROSECOND", [$quote['slot_at'], $lastFill]),
            'last_fill_id' => $lastFill, 'last_order_id' => $db->value('SELECT COALESCE(MAX(id),0) FROM orders'), 'cancelled_orders' => $cancelled, 'cash_in_lieu_cents' => $inLieu, 'retired_shares' => $retired]);
        foreach ($accounts as $a) {
            $db->run('UPDATE positions SET quantity=?,cost_basis_cents=? WHERE membership_id=? AND symbol=?', [$a['long_after'], $a['cost_after'], $a['mid'], $symbol]);
            $db->run('UPDATE short_positions SET quantity=?,proceeds_cents=?,collateral_cents=? WHERE membership_id=? AND symbol=?', [$a['short_after'], $a['proceeds_after'], $a['collateral_after'], $a['mid'], $symbol]);
            if ($a['cash']) {
                $db->run('UPDATE memberships SET cash_cents=cash_cents+? WHERE id=?', [$a['cash'], $a['mid']]);
                if ($a['role'] !== 'bot') $db->run("INSERT INTO cash_ledger(membership_id,delta_cents,balance_after_cents,entry_type,corporate_action_id) SELECT id,?,cash_cents,'corporate_action',? FROM memberships WHERE id=?", [$a['cash'], $action, $a['mid']]);
            }
            $db->insert('corporate_action_entries', ['action_id' => $action, 'membership_id' => $a['mid'], 'long_before' => $a['long'], 'long_after' => $a['long_after'], 'short_before' => $a['short'], 'short_after' => $a['short_after'],
                'cost_before_cents' => $a['cost'], 'cost_after_cents' => $a['cost_after'], 'cash_cents' => $a['cash']]);
        }

        // 所有以這檔股票計價的數字換成新單位
        // 整段歷史一起乘上倍數：跳過逐筆重算的觸發器，分 K 直接換算，時 K 由分 K 重算（成交量才會等於分鐘加總）
        $db->exec('SET @market_bulk=1');
        try { $quotes = $db->run('UPDATE prices SET price_cents=price_cents*?,fair_cents=fair_cents*?,anchor_cents=anchor_cents*? WHERE symbol=?', [$ratio, $ratio, $ratio, $symbol]); }
        finally { $db->exec('SET @market_bulk=NULL'); }
        $db->run('UPDATE price_bars SET open_cents=open_cents*?,high_cents=high_cents*?,low_cents=low_cents*?,close_cents=close_cents*?,volume=volume DIV ? WHERE symbol=?', [$ratio, $ratio, $ratio, $ratio, $ratio, $symbol]);
        Derived::rebuildHours($db, $symbol);
        $db->run('UPDATE daily_reference SET ref_cents=ref_cents*? WHERE symbol=?', [$ratio, $symbol]);
        $db->run('UPDATE companies SET initial_price_cents=initial_price_cents*?,long_run_cents=long_run_cents*?,shares_outstanding=shares_outstanding DIV ? WHERE symbol=?', [$ratio, $ratio, $ratio, $symbol]);
        return ['action_id' => $action, 'symbol' => $symbol, 'ratio' => $ratio, 'price_before_cents' => $price, 'price_after_cents' => $price * $ratio, 'cancelled_orders' => $cancelled, 'accounts' => count($accounts),
            'cash_in_lieu_cents' => $inLieu, 'retired_shares' => $retired, 'quotes_rescaled' => $quotes, 'value_check' => $diff,
            'entries' => array_map(fn($a) => [$a['long'], $a['long_after'], $a['short'], $a['short_after'], $a['cash']], array_column($accounts, null, 'mid'))];
    }
}
