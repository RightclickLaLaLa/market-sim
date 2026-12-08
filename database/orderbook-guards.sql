-- Database-level guards: the last line of defence behind TradingEngine's own checks.
-- Even a buggy or hand-written statement cannot overdraw cash, oversell shares, trade outside the daily limit,
-- reopen a finished order, or write a ledger row that disagrees with the account balance.
-- SIGNAL messages start with the same tag the PHP layer uses. Statements are separated by "--;;".
DROP TRIGGER IF EXISTS instructions_guard_bi;
--;;
CREATE TRIGGER instructions_guard_bi BEFORE INSERT ON trade_instructions FOR EACH ROW
BEGIN
 IF NEW.status='pending' THEN
  IF NEW.reserved_cash_cents>0 AND NEW.reserved_cash_cents >
     (SELECT cash_cents FROM memberships WHERE id=NEW.membership_id)
     - (SELECT COALESCE(SUM(reserved_cash_cents),0) FROM trade_instructions WHERE membership_id=NEW.membership_id AND status='pending') THEN
   SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='insufficient_cash: reservation exceeds free cash';
  END IF;
  IF NEW.side='sell' AND NEW.quantity >
     COALESCE((SELECT quantity FROM positions WHERE membership_id=NEW.membership_id AND symbol=NEW.symbol),0)
     - (SELECT COALESCE(SUM(quantity-filled_quantity),0) FROM trade_instructions WHERE membership_id=NEW.membership_id AND symbol=NEW.symbol AND side='sell' AND status='pending') THEN
   SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='insufficient_shares: sell exceeds unreserved shares';
  END IF;
  IF NEW.side='cover' AND NEW.quantity >
     COALESCE((SELECT quantity FROM short_positions WHERE membership_id=NEW.membership_id AND symbol=NEW.symbol),0)
     - (SELECT COALESCE(SUM(quantity-filled_quantity),0) FROM trade_instructions WHERE membership_id=NEW.membership_id AND symbol=NEW.symbol AND side='cover' AND status='pending') THEN
   SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='insufficient_short_shares: cover exceeds open short';
  END IF;
 END IF;
END;
--;;
DROP TRIGGER IF EXISTS instructions_guard_bu;
--;;
CREATE TRIGGER instructions_guard_bu BEFORE UPDATE ON trade_instructions FOR EACH ROW
BEGIN
 -- A ticker rename (SymbolRename) rewrites only the symbol of every order; the audit checks the result.
 IF @market_rename IS NULL THEN
 IF OLD.status<>'pending' AND (NEW.status<>OLD.status OR NEW.filled_quantity<>OLD.filled_quantity) THEN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='instruction_final: filled or cancelled orders cannot change';
 END IF;
 IF OLD.filled_quantity>0 AND NOT (NEW.limit_price_cents<=>OLD.limit_price_cents AND NEW.side=OLD.side AND NEW.symbol=OLD.symbol AND NEW.membership_id=OLD.membership_id) THEN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='terms_locked: an order with fills cannot change price, side, symbol or owner';
 END IF;
 IF NEW.filled_quantity<OLD.filled_quantity THEN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fill_rollback: filled quantity can only grow';
 END IF;
 IF NEW.status='filled' AND NEW.filled_quantity<>NEW.quantity THEN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fill_incomplete: filled status requires the full quantity';
 END IF;
 IF NEW.status='pending' AND NEW.reserved_cash_cents>OLD.reserved_cash_cents AND NEW.reserved_cash_cents >
    (SELECT cash_cents FROM memberships WHERE id=NEW.membership_id)
    - (SELECT COALESCE(SUM(reserved_cash_cents),0) FROM trade_instructions WHERE membership_id=NEW.membership_id AND status='pending' AND id<>NEW.id) THEN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='insufficient_cash: reservation exceeds free cash';
 END IF;
 IF NEW.status='pending' AND NEW.side='sell' AND NEW.quantity-NEW.filled_quantity>OLD.quantity-OLD.filled_quantity AND NEW.quantity-NEW.filled_quantity >
    COALESCE((SELECT quantity FROM positions WHERE membership_id=NEW.membership_id AND symbol=NEW.symbol),0)
    - (SELECT COALESCE(SUM(quantity-filled_quantity),0) FROM trade_instructions WHERE membership_id=NEW.membership_id AND symbol=NEW.symbol AND side='sell' AND status='pending' AND id<>NEW.id) THEN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='insufficient_shares: sell exceeds unreserved shares';
 END IF;
 END IF;
END;
--;;
DROP TRIGGER IF EXISTS memberships_guard_bu;
--;;
-- Cash may never fall below what resting buy/short orders have reserved.
CREATE TRIGGER memberships_guard_bu BEFORE UPDATE ON memberships FOR EACH ROW
BEGIN
 IF NEW.cash_cents<OLD.cash_cents AND NEW.cash_cents <
    (SELECT COALESCE(SUM(reserved_cash_cents),0) FROM trade_instructions WHERE membership_id=NEW.id AND status='pending') THEN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='reserved_exceeds_cash: cash would drop below reserved orders';
 END IF;
END;
--;;
DROP TRIGGER IF EXISTS cash_ledger_guard_bi;
--;;
-- Every ledger row is written right after the balance it describes; a mismatch means a lost or double update.
CREATE TRIGGER cash_ledger_guard_bi BEFORE INSERT ON cash_ledger FOR EACH ROW
BEGIN
 IF NEW.balance_after_cents<>(SELECT cash_cents FROM memberships WHERE id=NEW.membership_id) THEN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='ledger_mismatch: balance_after differs from account cash';
 END IF;
END;
--;;
DROP TRIGGER IF EXISTS trade_fills_guard_bi;
--;;
-- Daily limit (+-10% of the Taipei-date reference on the TWSE tick grid, same rounding as MarketRules::band), fills on
-- a valid tick and price-improving fills only. The tick table is spelled out three times because a stored function
-- would need extra privileges on a server with binary logging.
CREATE TRIGGER trade_fills_guard_bi BEFORE INSERT ON trade_fills FOR EACH ROW
BEGIN
 DECLARE v_ref INT; DECLARE v_lo INT; DECLARE v_hi INT; DECLARE v_t INT;
 SELECT ref_cents INTO v_ref FROM daily_reference WHERE competition_id=NEW.competition_id AND symbol=NEW.symbol AND trade_date=NEW.trade_date;
 SET v_lo=GREATEST(100,(v_ref*9000+9999) DIV 10000);
 SET v_t=CASE WHEN v_lo<1000 THEN 1 WHEN v_lo<5000 THEN 5 WHEN v_lo<10000 THEN 10 WHEN v_lo<50000 THEN 50 WHEN v_lo<100000 THEN 100 ELSE 500 END;
 SET v_lo=((v_lo+v_t-1) DIV v_t)*v_t;
 SET v_hi=(v_ref*11000) DIV 10000;
 SET v_t=CASE WHEN v_hi<1000 THEN 1 WHEN v_hi<5000 THEN 5 WHEN v_hi<10000 THEN 10 WHEN v_hi<50000 THEN 50 WHEN v_hi<100000 THEN 100 ELSE 500 END;
 SET v_hi=(v_hi DIV v_t)*v_t;
 IF NEW.price_cents<v_lo OR NEW.price_cents>v_hi THEN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='price_limit: fill outside the daily limit band';
 END IF;
 SET v_t=CASE WHEN NEW.price_cents<1000 THEN 1 WHEN NEW.price_cents<5000 THEN 5 WHEN NEW.price_cents<10000 THEN 10 WHEN NEW.price_cents<50000 THEN 50 WHEN NEW.price_cents<100000 THEN 100 ELSE 500 END;
 IF NEW.price_cents MOD v_t<>0 THEN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='tick_size: fill price is not on the tick grid';
 END IF;
 IF NEW.price_cents>(SELECT COALESCE(limit_price_cents,NEW.price_cents) FROM trade_instructions WHERE id=NEW.buy_instruction_id)
    OR NEW.price_cents<(SELECT COALESCE(limit_price_cents,NEW.price_cents) FROM trade_instructions WHERE id=NEW.sell_instruction_id) THEN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='limit_violation: fill price breaks a limit order';
 END IF;
END;
