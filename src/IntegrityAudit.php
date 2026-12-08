<?php
declare(strict_types=1);
namespace MarketSim;

/** 對帳：每一條是一句 SQL，數出有幾筆不對，健康的資料庫全部是 0。只讀不寫，隨時可以跑。 */
final class IntegrityAudit {
    /** 合股後，持股要從合股當下的股數開始往後加（成交紀錄保留舊單位）。 */
    private const HOLDING = "COALESCE((SELECT e.%1\$s_after FROM corporate_action_entries e JOIN corporate_actions a ON a.id=e.action_id WHERE e.membership_id=p.membership_id AND a.symbol=p.symbol ORDER BY a.id DESC LIMIT 1),0)
        +(SELECT COALESCE(SUM(CASE o.side WHEN '%2\$s' THEN o.quantity WHEN '%3\$s' THEN -o.quantity ELSE 0 END),0) FROM orders o WHERE o.membership_id=p.membership_id AND o.symbol=p.symbol
            AND o.id>COALESCE((SELECT MAX(a.last_order_id) FROM corporate_actions a WHERE a.symbol=p.symbol),0))";
    private const PLAYERS = "FROM memberships m JOIN users u ON u.id=m.user_id WHERE u.role<>'bot'";
    private const BASIS = 'COALESCE(limit_price_cents,protect_price_cents)';
    private const FEE = '(price_cents*quantity*399+999999) DIV 1000000';
    private const ORDERS_OF_FILL = 'FROM trade_fills f JOIN trade_instructions b ON b.id=f.buy_instruction_id JOIN trade_instructions s ON s.id=f.sell_instruction_id';

    public static function checks(): array {
        return [
            'player_cash_equals_ledger' => 'SELECT COUNT(*) ' . self::PLAYERS . ' AND m.cash_cents<>(SELECT COALESCE(SUM(delta_cents),0) FROM cash_ledger l WHERE l.membership_id=m.id)',
            'ledger_balance_chain' => 'SELECT COUNT(*) ' . self::PLAYERS . ' AND m.cash_cents<>(SELECT balance_after_cents FROM cash_ledger l WHERE l.membership_id=m.id ORDER BY l.id DESC LIMIT 1)',
            'bot_cash_equals_tape' => "SELECT COUNT(*) FROM memberships m JOIN users u ON u.id=m.user_id WHERE u.role='bot' AND m.cash_cents<>m.initial_cash_cents
                +(SELECT COALESCE(SUM(price_cents*quantity-seller_fee_cents),0) FROM trade_fills WHERE seller_membership_id=m.id)
                -(SELECT COALESCE(SUM(price_cents*quantity+buyer_fee_cents),0) FROM trade_fills WHERE buyer_membership_id=m.id)
                +(SELECT COALESCE(SUM(cash_cents),0) FROM corporate_action_entries WHERE membership_id=m.id)",
            'player_shares_equal_executions' => "SELECT COUNT(*) FROM positions p JOIN memberships m ON m.id=p.membership_id JOIN users u ON u.id=m.user_id WHERE u.role<>'bot' AND p.quantity<>" . sprintf(self::HOLDING, 'long', 'buy', 'sell'),
            'player_shorts_equal_executions' => 'SELECT COUNT(*) FROM short_positions p WHERE p.quantity<>' . sprintf(self::HOLDING, 'short', 'short', 'cover'),
            'filled_quantity_equals_fills' => 'SELECT COUNT(*) FROM trade_instructions i JOIN (SELECT id,SUM(quantity) filled FROM (
                SELECT buy_instruction_id id,quantity FROM trade_fills UNION ALL SELECT sell_instruction_id,quantity FROM trade_fills) t GROUP BY id) f ON f.id=i.id WHERE i.filled_quantity<>f.filled',
            'one_statement_row_per_player_fill' => "SELECT COUNT(*) FROM trade_fills f JOIN memberships m ON m.id IN (f.buyer_membership_id,f.seller_membership_id) JOIN users u ON u.id=m.user_id
                WHERE u.role<>'bot' AND (SELECT COUNT(*) FROM orders o WHERE o.fill_id=f.id AND o.membership_id=m.id)<>1",
            'reservation_formula' => "SELECT COUNT(*) FROM trade_instructions WHERE reserved_cash_cents<>IF(status='pending' AND " . self::BASIS . " IS NOT NULL AND side IN ('buy','short'),
                ((quantity-filled_quantity)*" . self::BASIS . '+leverage-1) DIV leverage+((quantity-filled_quantity)*' . self::BASIS . '*399+999999) DIV 1000000,0)',
            'reservations_within_cash' => 'SELECT COUNT(*) FROM memberships WHERE free_cash(id,0)<0',
            'fills_inside_daily_limit' => 'SELECT COUNT(*) FROM (SELECT r.ref_cents,f.price_cents*COALESCE((SELECT ROUND(EXP(SUM(LN(a.ratio)))) FROM corporate_actions a WHERE a.symbol=f.symbol AND a.last_fill_id>=f.id),1) price
                FROM trade_fills f JOIN daily_reference r USING(competition_id,symbol,trade_date)) t WHERE price<GREATEST(100,CEIL(ref_cents*0.9)) OR price>FLOOR(ref_cents*1.1)',
            'fills_respect_limits' => 'SELECT COUNT(*) ' . self::ORDERS_OF_FILL . " WHERE f.price_cents>b.limit_price_cents OR f.price_cents<s.limit_price_cents OR b.side NOT IN ('buy','cover') OR s.side NOT IN ('sell','short') OR b.symbol<>f.symbol OR s.symbol<>f.symbol",
            'fill_parties_match_instructions' => 'SELECT COUNT(*) ' . self::ORDERS_OF_FILL . ' WHERE b.membership_id<>f.buyer_membership_id OR s.membership_id<>f.seller_membership_id',
            'fill_fees' => 'SELECT COUNT(*) FROM trade_fills WHERE buyer_fee_cents<>' . self::FEE . ' OR seller_fee_cents<>' . self::FEE,
            'no_crossed_book' => "WITH book AS (SELECT i.*,r.ref_cents FROM trade_instructions i JOIN daily_reference r ON r.competition_id=1 AND r.symbol=i.symbol AND r.trade_date=(SELECT MAX(trade_date) FROM daily_reference WHERE symbol=i.symbol)
                WHERE i.status='pending' AND i.limit_price_cents BETWEEN CEIL(r.ref_cents*0.9) AND FLOOR(r.ref_cents*1.1))
                SELECT COUNT(*) FROM book b JOIN book a ON a.symbol=b.symbol AND a.membership_id<>b.membership_id AND a.limit_price_cents<=b.limit_price_cents WHERE b.side IN ('buy','cover') AND a.side IN ('sell','short')",
            'no_orphan_margin_loan' => 'SELECT COUNT(*) FROM positions WHERE quantity=0 AND loan_cents<>0',
            'resting_orders_on_tick' => "SELECT COUNT(*) FROM trade_instructions WHERE status='pending' AND limit_price_cents MOD tick_size(limit_price_cents)<>0",
        ];
    }

    /** 每一條檢查的違規筆數。 */
    public static function run(Db $db): array { return array_map(fn($sql) => (int)$db->value($sql), self::checks()); }
}
