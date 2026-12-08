-- 資料庫自己守住的規則（就算程式寫錯也擋得下來）與自動彙總。
-- src/Schema.php 每次會先刪掉舊的觸發器、函式，再依序建立。

CREATE PROCEDURE reject(IN message VARCHAR(128)) -- 拒絕這次寫入
 SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = message;

CREATE FUNCTION tick_size(p INT) RETURNS INT DETERMINISTIC -- 台股升降單位（分）
 RETURN CASE WHEN p<1000 THEN 1 WHEN p<5000 THEN 5 WHEN p<10000 THEN 10 WHEN p<50000 THEN 50 WHEN p<100000 THEN 100 ELSE 500 END;

CREATE FUNCTION free_cash(p_member BIGINT UNSIGNED, p_skip BIGINT UNSIGNED) RETURNS BIGINT READS SQL DATA -- 現金減掉其他委託已圈存的錢
 RETURN (SELECT cash_cents FROM memberships WHERE id=p_member)
      - (SELECT COALESCE(SUM(reserved_cash_cents),0) FROM trade_instructions WHERE membership_id=p_member AND status='pending' AND id<>p_skip);

CREATE FUNCTION free_shares(p_member BIGINT UNSIGNED, p_symbol VARCHAR(8), p_side VARCHAR(5), p_skip BIGINT UNSIGNED) RETURNS BIGINT READS SQL DATA -- 還能賣出（或買回）的股數
 RETURN COALESCE(IF(p_side='sell', (SELECT quantity FROM positions WHERE membership_id=p_member AND symbol=p_symbol),
                                   (SELECT quantity FROM short_positions WHERE membership_id=p_member AND symbol=p_symbol)),0)
      - (SELECT COALESCE(SUM(quantity-filled_quantity),0) FROM trade_instructions WHERE membership_id=p_member AND symbol=p_symbol AND side=p_side AND status='pending' AND id<>p_skip);

CREATE FUNCTION trader_type(p_instruction BIGINT UNSIGNED) RETURNS VARCHAR(8) READS SQL DATA
 RETURN (SELECT CASE WHEN u.role='bot' THEN 'bot' WHEN i.channel='api' THEN 'agent' ELSE 'player' END
         FROM trade_instructions i JOIN memberships m ON m.id=i.membership_id JOIN users u ON u.id=m.user_id WHERE i.id=p_instruction);

CREATE TRIGGER instructions_guard_bi BEFORE INSERT ON trade_instructions FOR EACH ROW -- 下單：錢和股票要夠
BEGIN
 IF NEW.status='pending' AND NEW.reserved_cash_cents>0 AND NEW.reserved_cash_cents>free_cash(NEW.membership_id,NEW.id) THEN
  CALL reject('insufficient_cash: reservation exceeds free cash'); END IF;
 IF NEW.status='pending' AND NEW.side IN ('sell','cover') AND NEW.quantity>free_shares(NEW.membership_id,NEW.symbol,NEW.side,NEW.id) THEN
  CALL reject(IF(NEW.side='sell','insufficient_shares: sell exceeds unreserved shares','insufficient_short_shares: cover exceeds open short')); END IF;
END;

CREATE TRIGGER instructions_guard_bu BEFORE UPDATE ON trade_instructions FOR EACH ROW -- 改單：已完成不能改、成交量只增不減
BEGIN
 IF OLD.status<>'pending' AND (NEW.status<>OLD.status OR NEW.filled_quantity<>OLD.filled_quantity) THEN
  CALL reject('instruction_final: filled or cancelled orders cannot change'); END IF;
 IF OLD.filled_quantity>0 AND NOT (NEW.limit_price_cents<=>OLD.limit_price_cents AND NEW.side=OLD.side AND NEW.symbol=OLD.symbol AND NEW.membership_id=OLD.membership_id) THEN
  CALL reject('terms_locked: an order with fills cannot change price, side, symbol or owner'); END IF;
 IF NEW.filled_quantity<OLD.filled_quantity THEN CALL reject('fill_rollback: filled quantity can only grow'); END IF;
 IF NEW.status='filled' AND NEW.filled_quantity<>NEW.quantity THEN CALL reject('fill_incomplete: filled status requires the full quantity'); END IF;
 IF NEW.status='pending' AND NEW.reserved_cash_cents>OLD.reserved_cash_cents AND NEW.reserved_cash_cents>free_cash(NEW.membership_id,NEW.id) THEN
  CALL reject('insufficient_cash: reservation exceeds free cash'); END IF;
 IF NEW.status='pending' AND NEW.side='sell' AND NEW.quantity-NEW.filled_quantity>OLD.quantity-OLD.filled_quantity
    AND NEW.quantity-NEW.filled_quantity>free_shares(NEW.membership_id,NEW.symbol,'sell',NEW.id) THEN
  CALL reject('insufficient_shares: sell exceeds unreserved shares'); END IF;
END;

CREATE TRIGGER memberships_guard_bu BEFORE UPDATE ON memberships FOR EACH ROW -- 現金不能低於已圈存的金額
 IF NEW.cash_cents<OLD.cash_cents AND NEW.cash_cents<(SELECT COALESCE(SUM(reserved_cash_cents),0) FROM trade_instructions WHERE membership_id=NEW.id AND status='pending') THEN
  CALL reject('reserved_exceeds_cash: cash would drop below reserved orders'); END IF;

CREATE TRIGGER cash_ledger_guard_bi BEFORE INSERT ON cash_ledger FOR EACH ROW -- 總帳餘額要等於帳戶現金
 IF NEW.balance_after_cents<>(SELECT cash_cents FROM memberships WHERE id=NEW.membership_id) THEN
  CALL reject('ledger_mismatch: balance_after differs from account cash'); END IF;

CREATE TRIGGER trade_fills_guard_bi BEFORE INSERT ON trade_fills FOR EACH ROW -- 成交價要在漲跌停內、符合升降單位與雙方限價
BEGIN
 DECLARE lo INT; DECLARE hi INT;
 SELECT GREATEST(100,(ref_cents*9000+9999) DIV 10000), (ref_cents*11000) DIV 10000 INTO lo, hi FROM daily_reference
  WHERE competition_id=NEW.competition_id AND symbol=NEW.symbol AND trade_date=NEW.trade_date;
 IF NEW.price_cents<lo OR NEW.price_cents>hi THEN CALL reject('price_limit: fill outside the daily limit band'); END IF;
 IF NEW.price_cents MOD tick_size(NEW.price_cents)<>0 THEN CALL reject('tick_size: fill price is not on the tick grid'); END IF;
 IF NEW.price_cents>(SELECT limit_price_cents FROM trade_instructions WHERE id=NEW.buy_instruction_id)
 OR NEW.price_cents<(SELECT limit_price_cents FROM trade_instructions WHERE id=NEW.sell_instruction_id) THEN
  CALL reject('limit_violation: fill price crosses an instruction limit'); END IF;
END;

CREATE TRIGGER competitions_clock_guard_bu BEFORE UPDATE ON competitions FOR EACH ROW -- 市場時間不能倒退
BEGIN
 IF NOT (NEW.clock_sim_at<=>OLD.clock_sim_at AND NEW.clock_real_at<=>OLD.clock_real_at) THEN
  IF NEW.clock_sim_at IS NULL OR NEW.clock_real_at<OLD.clock_real_at
     OR NEW.clock_sim_at<TIMESTAMPADD(MICROSECOND, COALESCE(TIMESTAMPDIFF(MICROSECOND,OLD.clock_real_at,NEW.clock_real_at)*OLD.clock_rate,0)-1000, COALESCE(OLD.clock_sim_at,NEW.clock_real_at)) THEN
   CALL reject('clock_backwards: market time cannot run backwards'); END IF;
 END IF;
END;

CREATE TRIGGER prices_ai AFTER INSERT ON prices FOR EACH ROW -- 新報價更新一分鐘 K 線
 INSERT INTO price_bars(competition_id,symbol,bucket_at,open_cents,high_cents,low_cents,close_cents,n,first_at,last_at)
 SELECT competition_id, NEW.symbol, DATE_FORMAT(slot_at,'%Y-%m-%d %H:%i:00'), NEW.price_cents, NEW.price_cents, NEW.price_cents, NEW.price_cents, 1, slot_at, slot_at
 FROM market_batches b WHERE b.id=NEW.batch_id
 ON DUPLICATE KEY UPDATE open_cents=IF(n=0 OR b.slot_at<first_at,NEW.price_cents,open_cents), close_cents=IF(n=0 OR b.slot_at>=last_at,NEW.price_cents,close_cents),
  high_cents=IF(n=0,NEW.price_cents,GREATEST(high_cents,NEW.price_cents)), low_cents=IF(n=0,NEW.price_cents,LEAST(low_cents,NEW.price_cents)),
  first_at=IF(n=0,b.slot_at,LEAST(first_at,b.slot_at)), last_at=IF(n=0,b.slot_at,GREATEST(last_at,b.slot_at)), n=n+1;

CREATE TRIGGER trade_fills_ai AFTER INSERT ON trade_fills FOR EACH ROW -- 新成交更新成交量與資料倉儲
BEGIN
 INSERT INTO price_bars(competition_id,symbol,bucket_at,open_cents,high_cents,low_cents,close_cents,n,first_at,last_at,volume,fills)
 VALUES(NEW.competition_id, NEW.symbol, DATE_FORMAT(NEW.created_at,'%Y-%m-%d %H:%i:00'), NEW.price_cents, NEW.price_cents, NEW.price_cents, NEW.price_cents, 0, NEW.created_at, NEW.created_at, NEW.quantity, 1)
 ON DUPLICATE KEY UPDATE volume=volume+NEW.quantity, fills=fills+1;
 INSERT INTO fact_trading_daily(competition_id,trade_date,symbol,side,trader_type,fills,quantity,turnover_cents,fee_cents)
 VALUES(NEW.competition_id, NEW.trade_date, NEW.symbol, 'buy', trader_type(NEW.buy_instruction_id), 1, NEW.quantity, NEW.price_cents*NEW.quantity, NEW.buyer_fee_cents),
       (NEW.competition_id, NEW.trade_date, NEW.symbol, 'sell', trader_type(NEW.sell_instruction_id), 1, NEW.quantity, NEW.price_cents*NEW.quantity, NEW.seller_fee_cents) AS x
 ON DUPLICATE KEY UPDATE fills=fact_trading_daily.fills+1, quantity=fact_trading_daily.quantity+x.quantity, turnover_cents=fact_trading_daily.turnover_cents+x.turnover_cents, fee_cents=fact_trading_daily.fee_cents+x.fee_cents;
END;
