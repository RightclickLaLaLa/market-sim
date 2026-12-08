-- Market-Sim 統一資料庫觸發器與預存程序（6 支寫入守衛 + 7 支 K 線／成交量／倉儲彙總維護）
-- 語句以單獨一行 "--;;" 分隔。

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
CREATE TRIGGER cash_ledger_guard_bi BEFORE INSERT ON cash_ledger FOR EACH ROW
BEGIN
 IF NEW.balance_after_cents<>(SELECT cash_cents FROM memberships WHERE id=NEW.membership_id) THEN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='ledger_mismatch: balance_after differs from account cash';
 END IF;
END;
--;;
DROP TRIGGER IF EXISTS trade_fills_guard_bi;
--;;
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
 IF NEW.price_cents > COALESCE((SELECT limit_price_cents FROM trade_instructions WHERE id=NEW.buy_instruction_id), NEW.price_cents)
 OR NEW.price_cents < COALESCE((SELECT limit_price_cents FROM trade_instructions WHERE id=NEW.sell_instruction_id), NEW.price_cents) THEN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='limit_violation: fill price crosses an instruction limit';
 END IF;
END;
--;;
DROP TRIGGER IF EXISTS competitions_clock_guard_bu;
--;;
CREATE TRIGGER competitions_clock_guard_bu BEFORE UPDATE ON competitions FOR EACH ROW
BEGIN
 DECLARE reached DATETIME(3);
 IF NOT (NEW.clock_sim_at<=>OLD.clock_sim_at) OR NOT (NEW.clock_real_at<=>OLD.clock_real_at) THEN
  IF NEW.clock_sim_at IS NULL THEN
   SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='clock_backwards: the market clock anchor cannot be removed';
  END IF;
  SET reached=IF(OLD.clock_sim_at IS NULL,NEW.clock_real_at,
      TIMESTAMPADD(MICROSECOND,TIMESTAMPDIFF(MICROSECOND,OLD.clock_real_at,NEW.clock_real_at)*OLD.clock_rate,OLD.clock_sim_at));
  IF NEW.clock_real_at<COALESCE(OLD.clock_real_at,NEW.clock_real_at) OR NEW.clock_sim_at<TIMESTAMPADD(MICROSECOND,-1000,reached) THEN
   SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='clock_backwards: market time cannot run backwards';
  END IF;
 END IF;
END;
--;;

-- === K 線與成交量彙總（統一 price_bars 表）===

DROP PROCEDURE IF EXISTS refresh_price_bar_1h;
--;;
CREATE PROCEDURE refresh_price_bar_1h(IN p_comp INT UNSIGNED, IN p_symbol VARCHAR(8), IN p_hour DATETIME)
 MODIFIES SQL DATA
BEGIN
 DELETE FROM price_bars WHERE competition_id=p_comp AND symbol=p_symbol AND timeframe='1h' AND bucket_at=p_hour;
 INSERT INTO price_bars(competition_id,symbol,timeframe,bucket_at,open_cents,high_cents,low_cents,close_cents,n,first_at,last_at,gap_inside,volume,fills)
 WITH m AS (
  SELECT open_cents, high_cents, low_cents, close_cents, n, first_at, last_at, gap_inside, volume, fills,
         LAG(last_at) OVER (ORDER BY bucket_at) AS prev_last,
         ROW_NUMBER() OVER (ORDER BY bucket_at) AS rn_first, ROW_NUMBER() OVER (ORDER BY bucket_at DESC) AS rn_last
  FROM price_bars WHERE competition_id=p_comp AND symbol=p_symbol AND timeframe='1m' AND n>0 AND bucket_at>=p_hour AND bucket_at<p_hour+INTERVAL 1 HOUR)
 SELECT p_comp, p_symbol, '1h', p_hour, MAX(CASE WHEN rn_first=1 THEN open_cents END), MAX(high_cents), MIN(low_cents),
        MAX(CASE WHEN rn_last=1 THEN close_cents END), SUM(n), MIN(first_at), MAX(last_at),
        MAX(gap_inside OR COALESCE(TIMESTAMPDIFF(SECOND,prev_last,first_at)>5,0)), COALESCE(SUM(volume),0), COALESCE(SUM(fills),0)
 FROM m HAVING COUNT(*)>0;
END;
--;;
DROP PROCEDURE IF EXISTS refresh_price_bar_1m;
--;;
CREATE PROCEDURE refresh_price_bar_1m(IN p_batch BIGINT UNSIGNED, IN p_symbol VARCHAR(8))
 MODIFIES SQL DATA
BEGIN
 DECLARE v_comp INT UNSIGNED; DECLARE v_minute DATETIME; DECLARE v_vol BIGINT DEFAULT 0; DECLARE v_fills INT DEFAULT 0;
 SELECT competition_id, DATE_FORMAT(slot_at,'%Y-%m-%d %H:%i:00') INTO v_comp, v_minute FROM market_batches WHERE id=p_batch;
 IF v_minute IS NOT NULL THEN
  SELECT COALESCE(volume,0), COALESCE(fills,0) INTO v_vol, v_fills FROM price_bars
   WHERE competition_id=v_comp AND symbol=p_symbol AND timeframe='1m' AND bucket_at=v_minute;
  DELETE FROM price_bars WHERE competition_id=v_comp AND symbol=p_symbol AND timeframe='1m' AND bucket_at=v_minute;
  INSERT INTO price_bars(competition_id,symbol,timeframe,bucket_at,open_cents,high_cents,low_cents,close_cents,n,first_at,last_at,gap_inside,volume,fills)
  WITH raw AS (
   SELECT b.slot_at, p.price_cents, LAG(b.slot_at) OVER w AS prev_at,
          ROW_NUMBER() OVER w AS rn_first, ROW_NUMBER() OVER (ORDER BY b.slot_at DESC) AS rn_last
   FROM market_batches b JOIN prices p ON p.batch_id=b.id AND p.symbol=p_symbol
   WHERE b.competition_id=v_comp AND b.slot_at>=v_minute AND b.slot_at<v_minute+INTERVAL 1 MINUTE
   WINDOW w AS (ORDER BY b.slot_at))
  SELECT v_comp, p_symbol, '1m', v_minute, MAX(CASE WHEN rn_first=1 THEN price_cents END), MAX(price_cents), MIN(price_cents),
         MAX(CASE WHEN rn_last=1 THEN price_cents END), COUNT(*), MIN(slot_at), MAX(slot_at),
         COALESCE(MAX(TIMESTAMPDIFF(SECOND,prev_at,slot_at)>5),0), v_vol, v_fills
  FROM raw HAVING COUNT(*)>0;
  CALL refresh_price_bar_1h(v_comp, p_symbol, DATE_FORMAT(v_minute,'%Y-%m-%d %H:00:00'));
 END IF;
END;
--;;
DROP TRIGGER IF EXISTS prices_bar_ai;
--;;
CREATE TRIGGER prices_bar_ai AFTER INSERT ON prices FOR EACH ROW CALL refresh_price_bar_1m(NEW.batch_id, NEW.symbol);
--;;
DROP TRIGGER IF EXISTS prices_bar_au;
--;;
CREATE TRIGGER prices_bar_au AFTER UPDATE ON prices FOR EACH ROW
BEGIN
 IF @market_rescale IS NULL AND NOT (OLD.price_cents<=>NEW.price_cents AND OLD.batch_id<=>NEW.batch_id AND OLD.symbol<=>NEW.symbol) THEN
  CALL refresh_price_bar_1m(NEW.batch_id, NEW.symbol);
  IF NOT (OLD.batch_id<=>NEW.batch_id AND OLD.symbol<=>NEW.symbol) THEN CALL refresh_price_bar_1m(OLD.batch_id, OLD.symbol); END IF;
 END IF;
END;
--;;
DROP TRIGGER IF EXISTS prices_bar_ad;
--;;
CREATE TRIGGER prices_bar_ad AFTER DELETE ON prices FOR EACH ROW CALL refresh_price_bar_1m(OLD.batch_id, OLD.symbol);
--;;
DROP TRIGGER IF EXISTS trade_fills_volume_ai;
--;;
CREATE TRIGGER trade_fills_volume_ai AFTER INSERT ON trade_fills FOR EACH ROW
 INSERT INTO price_bars(competition_id,symbol,timeframe,bucket_at,open_cents,high_cents,low_cents,close_cents,n,first_at,last_at,gap_inside,volume,fills)
 VALUES(NEW.competition_id, NEW.symbol, '1m', DATE_FORMAT(NEW.created_at,'%Y-%m-%d %H:%i:00'), NEW.price_cents, NEW.price_cents, NEW.price_cents, NEW.price_cents, 0, NEW.created_at, NEW.created_at, 0, NEW.quantity, 1)
 ON DUPLICATE KEY UPDATE volume=volume+NEW.quantity, fills=fills+1;
--;;
DROP TRIGGER IF EXISTS trade_fills_volume_ad;
--;;
CREATE TRIGGER trade_fills_volume_ad AFTER DELETE ON trade_fills FOR EACH ROW
BEGIN
 UPDATE price_bars SET volume=GREATEST(0,volume-OLD.quantity), fills=GREATEST(0,fills-1)
  WHERE competition_id=OLD.competition_id AND symbol=OLD.symbol AND timeframe='1m' AND bucket_at=DATE_FORMAT(OLD.created_at,'%Y-%m-%d %H:%i:00');
 DELETE FROM price_bars
  WHERE competition_id=OLD.competition_id AND symbol=OLD.symbol AND timeframe='1m' AND bucket_at=DATE_FORMAT(OLD.created_at,'%Y-%m-%d %H:%i:00') AND n=0 AND fills=0;
END;
--;;

-- === 資料倉儲每日交易事實表彙總 ===

DROP FUNCTION IF EXISTS trader_type_of;
--;;
CREATE FUNCTION trader_type_of(p_instruction BIGINT UNSIGNED) RETURNS VARCHAR(8)
 READS SQL DATA
 RETURN (SELECT CASE WHEN u.role='bot' THEN 'bot' WHEN i.channel='api' THEN 'agent' ELSE 'player' END
         FROM trade_instructions i JOIN memberships m ON m.id=i.membership_id JOIN users u ON u.id=m.user_id WHERE i.id=p_instruction);
--;;
DROP PROCEDURE IF EXISTS add_trading_fact;
--;;
CREATE PROCEDURE add_trading_fact(IN p_comp INT UNSIGNED, IN p_date DATE, IN p_symbol VARCHAR(8), IN p_side VARCHAR(4), IN p_type VARCHAR(8),
                                  IN p_sign INT, IN p_qty BIGINT, IN p_turnover BIGINT, IN p_fee BIGINT)
 MODIFIES SQL DATA
BEGIN
 IF p_sign>0 THEN
  INSERT INTO fact_trading_daily(competition_id,trade_date,symbol,side,trader_type,fills,quantity,turnover_cents,fee_cents)
  VALUES(p_comp,p_date,p_symbol,p_side,p_type,1,p_qty,p_turnover,p_fee)
  ON DUPLICATE KEY UPDATE fills=fills+1, quantity=quantity+p_qty, turnover_cents=turnover_cents+p_turnover, fee_cents=fee_cents+p_fee;
 ELSE
  UPDATE fact_trading_daily SET fills=fills-1, quantity=quantity-p_qty, turnover_cents=turnover_cents-p_turnover, fee_cents=fee_cents-p_fee
   WHERE competition_id=p_comp AND trade_date=p_date AND symbol=p_symbol AND side=p_side AND trader_type=p_type;
  DELETE FROM fact_trading_daily WHERE competition_id=p_comp AND trade_date=p_date AND symbol=p_symbol AND side=p_side AND trader_type=p_type AND fills=0;
 END IF;
END;
--;;
DROP TRIGGER IF EXISTS trade_fills_fact_ai;
--;;
CREATE TRIGGER trade_fills_fact_ai AFTER INSERT ON trade_fills FOR EACH ROW
BEGIN
 CALL add_trading_fact(NEW.competition_id,NEW.trade_date,NEW.symbol,'buy',trader_type_of(NEW.buy_instruction_id),1,NEW.quantity,NEW.price_cents*NEW.quantity,NEW.buyer_fee_cents);
 CALL add_trading_fact(NEW.competition_id,NEW.trade_date,NEW.symbol,'sell',trader_type_of(NEW.sell_instruction_id),1,NEW.quantity,NEW.price_cents*NEW.quantity,NEW.seller_fee_cents);
END;
--;;
DROP TRIGGER IF EXISTS trade_fills_fact_ad;
--;;
CREATE TRIGGER trade_fills_fact_ad AFTER DELETE ON trade_fills FOR EACH ROW
BEGIN
 CALL add_trading_fact(OLD.competition_id,OLD.trade_date,OLD.symbol,'buy',trader_type_of(OLD.buy_instruction_id),-1,OLD.quantity,OLD.price_cents*OLD.quantity,OLD.buyer_fee_cents);
 CALL add_trading_fact(OLD.competition_id,OLD.trade_date,OLD.symbol,'sell',trader_type_of(OLD.sell_instruction_id),-1,OLD.quantity,OLD.price_cents*OLD.quantity,OLD.seller_fee_cents);
END;
