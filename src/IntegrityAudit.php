<?php
declare(strict_types=1);
namespace MarketSim;
use PDO;
/**
 * Read-only consistency checks over the whole trading history. Each check is one SQL query that counts
 * violations; a healthy database returns 0 for every check. Safe to run against production at any time.
 */
final class IntegrityAudit {
    /**
     * Corporate actions (see CorporateActions): statements (orders) and the tape (trade_fills) keep the units they were
     * written in. Holdings are reconciled from the latest action's recorded after-quantity plus later statements;
     * fills are compared with the (rescaled) daily reference after multiplying by the ratios of later actions.
     */
    private const LONG_AFTER_ACTION="COALESCE((SELECT e.long_after FROM corporate_action_entries e JOIN corporate_actions a ON a.id=e.action_id WHERE e.membership_id=p.membership_id AND a.symbol=p.symbol ORDER BY a.id DESC LIMIT 1),0)";
    private const SHORT_AFTER_ACTION="COALESCE((SELECT e.short_after FROM corporate_action_entries e JOIN corporate_actions a ON a.id=e.action_id WHERE e.membership_id=s.membership_id AND a.symbol=s.symbol ORDER BY a.id DESC LIMIT 1),0)";
    private const LONG_CUTOFF="COALESCE((SELECT MAX(a.last_order_id) FROM corporate_actions a WHERE a.symbol=p.symbol),0)";
    private const SHORT_CUTOFF="COALESCE((SELECT MAX(a.last_order_id) FROM corporate_actions a WHERE a.symbol=s.symbol),0)";
    private const FILL_FACTOR="COALESCE((SELECT ROUND(EXP(SUM(LN(a.ratio)))) FROM corporate_actions a WHERE a.symbol=f.symbol AND a.last_fill_id>=f.id),1)";
    public const CHECKS=[
        'player_cash_equals_ledger'=>"SELECT COUNT(*) FROM memberships m JOIN users u ON u.id=m.user_id
            WHERE u.role<>'bot' AND m.cash_cents<>(SELECT COALESCE(SUM(delta_cents),0) FROM cash_ledger l WHERE l.membership_id=m.id)",
        'ledger_balance_chain'=>"SELECT COUNT(*) FROM memberships m JOIN users u ON u.id=m.user_id
            WHERE u.role<>'bot' AND m.cash_cents<>(SELECT balance_after_cents FROM cash_ledger l WHERE l.membership_id=m.id ORDER BY l.id DESC LIMIT 1)",
        'bot_cash_equals_tape'=>"SELECT COUNT(*) FROM memberships m JOIN users u ON u.id=m.user_id WHERE u.role='bot' AND m.cash_cents<>m.initial_cash_cents
            +(SELECT COALESCE(SUM(f.price_cents*f.quantity-f.seller_fee_cents),0) FROM trade_fills f WHERE f.seller_membership_id=m.id)
            -(SELECT COALESCE(SUM(f.price_cents*f.quantity+f.buyer_fee_cents),0) FROM trade_fills f WHERE f.buyer_membership_id=m.id)
            +(SELECT COALESCE(SUM(e.cash_cents),0) FROM corporate_action_entries e WHERE e.membership_id=m.id)",
        'player_shares_equal_executions'=>"SELECT COUNT(*) FROM positions p JOIN memberships m ON m.id=p.membership_id JOIN users u ON u.id=m.user_id
            WHERE u.role<>'bot' AND p.quantity<>".self::LONG_AFTER_ACTION."+(SELECT COALESCE(SUM(CASE o.side WHEN 'buy' THEN o.quantity WHEN 'sell' THEN -o.quantity ELSE 0 END),0) FROM orders o WHERE o.membership_id=p.membership_id AND o.symbol=p.symbol AND o.id>".self::LONG_CUTOFF.")",
        'player_shorts_equal_executions'=>"SELECT COUNT(*) FROM short_positions s
            WHERE s.quantity<>".self::SHORT_AFTER_ACTION."+(SELECT COALESCE(SUM(CASE o.side WHEN 'short' THEN o.quantity WHEN 'cover' THEN -o.quantity ELSE 0 END),0) FROM orders o WHERE o.membership_id=s.membership_id AND o.symbol=s.symbol AND o.id>".self::SHORT_CUTOFF.")",
        // One pass over the tape per side (an OR join cannot use the instruction-id indexes and took minutes on 150k instructions).
        'filled_quantity_equals_fills'=>"SELECT COUNT(*) FROM trade_instructions i JOIN (SELECT instruction_id,SUM(quantity) filled FROM (
              SELECT buy_instruction_id instruction_id,quantity FROM trade_fills UNION ALL SELECT sell_instruction_id,quantity FROM trade_fills) t
              GROUP BY instruction_id) f ON f.instruction_id=i.id WHERE i.filled_quantity<>f.filled",
        'one_statement_row_per_player_fill'=>"SELECT COUNT(*) FROM trade_fills f JOIN memberships m ON m.id IN (f.buyer_membership_id,f.seller_membership_id) JOIN users u ON u.id=m.user_id
            WHERE u.role<>'bot' AND (SELECT COUNT(*) FROM orders o WHERE o.fill_id=f.id AND o.membership_id=m.id)<>1",
        'reservation_formula'=>"SELECT COUNT(*) FROM trade_instructions WHERE reserved_cash_cents<>CASE
            WHEN status='pending' AND COALESCE(limit_price_cents,protect_price_cents) IS NOT NULL AND side IN ('buy','short')
            THEN ((quantity-filled_quantity)*COALESCE(limit_price_cents,protect_price_cents)+GREATEST(1,leverage)-1) DIV GREATEST(1,leverage)+((quantity-filled_quantity)*COALESCE(limit_price_cents,protect_price_cents)*399+999999) DIV 1000000 ELSE 0 END",
        'reservations_within_cash'=>"SELECT COUNT(*) FROM memberships m WHERE m.cash_cents<(SELECT COALESCE(SUM(reserved_cash_cents),0) FROM trade_instructions i WHERE i.membership_id=m.id AND i.status='pending')",
        'fills_inside_daily_limit'=>"SELECT COUNT(*) FROM trade_fills f JOIN daily_reference r ON r.competition_id=f.competition_id AND r.symbol=f.symbol AND r.trade_date=f.trade_date
            WHERE f.price_cents*".self::FILL_FACTOR."<GREATEST(100,CEIL(r.ref_cents*0.9)) OR f.price_cents*".self::FILL_FACTOR.">FLOOR(r.ref_cents*1.1)",
        'fills_respect_limits'=>"SELECT COUNT(*) FROM trade_fills f JOIN trade_instructions b ON b.id=f.buy_instruction_id JOIN trade_instructions s ON s.id=f.sell_instruction_id
            WHERE f.price_cents>COALESCE(b.limit_price_cents,f.price_cents) OR f.price_cents<COALESCE(s.limit_price_cents,f.price_cents)
               OR b.side NOT IN ('buy','cover') OR s.side NOT IN ('sell','short') OR b.symbol<>f.symbol OR s.symbol<>f.symbol",
        // The fill's buyer/seller accounts are stored on the fill (denormalized, for per-account lookups by index);
        // they must be the accounts of the two instructions it executed.
        'fill_parties_match_instructions'=>"SELECT COUNT(*) FROM trade_fills f JOIN trade_instructions b ON b.id=f.buy_instruction_id JOIN trade_instructions s ON s.id=f.sell_instruction_id
            WHERE b.membership_id<>f.buyer_membership_id OR s.membership_id<>f.seller_membership_id",
        'fill_fees'=>"SELECT COUNT(*) FROM trade_fills WHERE buyer_fee_cents<>(price_cents*quantity*399+999999) DIV 1000000 OR seller_fee_cents<>(price_cents*quantity*399+999999) DIV 1000000",
        'no_crossed_book'=>"SELECT COUNT(*) FROM trade_instructions b JOIN trade_instructions a ON a.symbol=b.symbol AND a.membership_id<>b.membership_id
              AND a.status='pending' AND a.order_type='limit' AND a.side IN ('sell','short') AND a.limit_price_cents<=b.limit_price_cents
            JOIN daily_reference r ON r.competition_id=1 AND r.symbol=b.symbol AND r.trade_date=(SELECT MAX(trade_date) FROM daily_reference WHERE competition_id=1 AND symbol=b.symbol)
            WHERE b.status='pending' AND b.order_type='limit' AND b.side IN ('buy','cover')
              AND b.limit_price_cents BETWEEN GREATEST(100,CEIL(r.ref_cents*0.9)) AND FLOOR(r.ref_cents*1.1)
              AND a.limit_price_cents BETWEEN GREATEST(100,CEIL(r.ref_cents*0.9)) AND FLOOR(r.ref_cents*1.1)",
        'no_negative_holdings'=>"SELECT (SELECT COUNT(*) FROM positions WHERE quantity<0)+(SELECT COUNT(*) FROM short_positions WHERE quantity<0)+(SELECT COUNT(*) FROM memberships WHERE cash_cents<0)",
        'no_orphan_margin_loan'=>"SELECT COUNT(*) FROM positions WHERE loan_cents<0 OR (quantity=0 AND loan_cents<>0)",
        // TWSE tick sizes (2026-12-04): every resting limit order is on the grid (older fills may predate the rule).
        'resting_orders_on_tick'=>"SELECT COUNT(*) FROM trade_instructions WHERE status='pending' AND order_type='limit' AND limit_price_cents MOD (CASE WHEN limit_price_cents<1000 THEN 1 WHEN limit_price_cents<5000 THEN 5 WHEN limit_price_cents<10000 THEN 10 WHEN limit_price_cents<50000 THEN 50 WHEN limit_price_cents<100000 THEN 100 ELSE 500 END)<>0",
    ];
    /** @return array<string,int> violations per check */
    public static function run(PDO $db): array {
        $out=[];foreach(self::CHECKS as $name=>$sql)$out[$name]=(int)$db->query($sql)->fetchColumn();return $out;
    }
}
