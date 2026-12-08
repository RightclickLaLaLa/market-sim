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

-- ===== K 線：一分鐘、一小時兩層彙總 =====
-- 報價新增、修改、刪除時，從原始報價「重算」那一分鐘，再用同一小時的分鐘 K 線重算那一小時；不是累加，
-- 所以補資料、改資料、刪資料、順序亂掉，結果都和整批重算（src/Analytics.php 的 Derived）一樣。
-- 大量寫入（bin/reset-market.php、合股）先 SET @market_bulk=1 跳過逐筆重算，寫完再整批重建。

CREATE PROCEDURE refresh_hour_bar(IN p_comp INT UNSIGNED, IN p_symbol VARCHAR(8), IN p_hour DATETIME) MODIFIES SQL DATA -- 用分鐘 K 線重算一小時
BEGIN
 DELETE FROM price_bars_1h WHERE competition_id=p_comp AND symbol=p_symbol AND bucket_at=p_hour;
 INSERT INTO price_bars_1h(competition_id,symbol,bucket_at,open_cents,high_cents,low_cents,close_cents,n,first_at,last_at,gap_inside,volume,fills)
 SELECT p_comp, p_symbol, p_hour, COALESCE(q.o,v.o), COALESCE(q.h,v.h), COALESCE(q.l,v.l), COALESCE(q.c,v.c), COALESCE(q.n,0), COALESCE(q.f,v.f), COALESCE(q.z,v.z), COALESCE(q.g,0), v.vol, v.fl
 FROM (SELECT COUNT(*) cnt, SUM(volume) vol, SUM(fills) fl, MIN(open_cents) o, MAX(high_cents) h, MIN(low_cents) l, MIN(close_cents) c, MIN(first_at) f, MAX(last_at) z
       FROM price_bars WHERE competition_id=p_comp AND symbol=p_symbol AND bucket_at>=p_hour AND bucket_at<p_hour+INTERVAL 1 HOUR) v,
      (SELECT MAX(IF(rf=1,open_cents,NULL)) o, MAX(high_cents) h, MIN(low_cents) l, MAX(IF(rl=1,close_cents,NULL)) c, SUM(n) n, MIN(first_at) f, MAX(last_at) z,
              MAX(gap_inside OR COALESCE(TIMESTAMPDIFF(SECOND,prev_last,first_at)>5,0)) g
       FROM (SELECT open_cents, high_cents, low_cents, close_cents, n, first_at, last_at, gap_inside, LAG(last_at) OVER w prev_last,
                    ROW_NUMBER() OVER w rf, ROW_NUMBER() OVER (ORDER BY bucket_at DESC) rl
             FROM price_bars WHERE competition_id=p_comp AND symbol=p_symbol AND bucket_at>=p_hour AND bucket_at<p_hour+INTERVAL 1 HOUR AND n>0 WINDOW w AS (ORDER BY bucket_at)) m) q
 WHERE v.cnt>0;
END;

CREATE PROCEDURE refresh_minute_bar(IN p_batch BIGINT UNSIGNED, IN p_symbol VARCHAR(8)) MODIFIES SQL DATA -- 用原始報價重算一分鐘，再重算那一小時
BEGIN
 DECLARE v_comp INT UNSIGNED; DECLARE v_minute DATETIME; DECLARE v_n INT DEFAULT 0;
 SELECT competition_id, DATE_FORMAT(slot_at,'%Y-%m-%d %H:%i:00') INTO v_comp, v_minute FROM market_batches WHERE id=p_batch;
 IF v_minute IS NOT NULL THEN
  SELECT COUNT(*) INTO v_n FROM market_batches b JOIN prices p ON p.batch_id=b.id AND p.symbol=p_symbol
   WHERE b.competition_id=v_comp AND b.slot_at>=v_minute AND b.slot_at<v_minute+INTERVAL 1 MINUTE;
  IF v_n>0 THEN
  INSERT INTO price_bars(competition_id,symbol,bucket_at,open_cents,high_cents,low_cents,close_cents,n,first_at,last_at,gap_inside)
  SELECT * FROM (
   SELECT v_comp xc, p_symbol xs, v_minute xb, MAX(IF(rf=1,price_cents,NULL)) xo, MAX(price_cents) xh, MIN(price_cents) xl, MAX(IF(rl=1,price_cents,NULL)) xz,
          COUNT(*) xn, MIN(slot_at) xf, MAX(slot_at) xt, COALESCE(MAX(TIMESTAMPDIFF(SECOND,prev_at,slot_at)>5),0) xg
   FROM (SELECT b.slot_at, p.price_cents, LAG(b.slot_at) OVER w prev_at, ROW_NUMBER() OVER w rf, ROW_NUMBER() OVER (ORDER BY b.slot_at DESC) rl
         FROM market_batches b JOIN prices p ON p.batch_id=b.id AND p.symbol=p_symbol
         WHERE b.competition_id=v_comp AND b.slot_at>=v_minute AND b.slot_at<v_minute+INTERVAL 1 MINUTE WINDOW w AS (ORDER BY b.slot_at)) raw
  ) x
  ON DUPLICATE KEY UPDATE open_cents=xo, high_cents=xh, low_cents=xl, close_cents=xz, n=xn, first_at=xf, last_at=xt, gap_inside=xg;
  ELSE -- 這一分鐘已經沒有報價：只剩成交量的列保留，n 歸零
   DELETE FROM price_bars WHERE competition_id=v_comp AND symbol=p_symbol AND bucket_at=v_minute AND fills=0;
   UPDATE price_bars SET n=0, gap_inside=0 WHERE competition_id=v_comp AND symbol=p_symbol AND bucket_at=v_minute;
  END IF;
  CALL refresh_hour_bar(v_comp, p_symbol, DATE_FORMAT(v_minute,'%Y-%m-%d %H:00:00'));
 END IF;
END;

CREATE TRIGGER prices_ai AFTER INSERT ON prices FOR EACH ROW -- 新報價：重算那一分鐘與那一小時
 IF @market_bulk IS NULL THEN CALL refresh_minute_bar(NEW.batch_id, NEW.symbol); END IF;

CREATE TRIGGER prices_au AFTER UPDATE ON prices FOR EACH ROW -- 改了價格或搬了位置：新舊兩個位置都重算
BEGIN
 IF @market_bulk IS NULL AND NOT (OLD.price_cents<=>NEW.price_cents AND OLD.batch_id<=>NEW.batch_id AND OLD.symbol<=>NEW.symbol) THEN
  CALL refresh_minute_bar(NEW.batch_id, NEW.symbol);
  IF NOT (OLD.batch_id<=>NEW.batch_id AND OLD.symbol<=>NEW.symbol) THEN CALL refresh_minute_bar(OLD.batch_id, OLD.symbol); END IF;
 END IF;
END;

CREATE TRIGGER prices_ad AFTER DELETE ON prices FOR EACH ROW -- 刪掉報價：重算
 IF @market_bulk IS NULL THEN CALL refresh_minute_bar(OLD.batch_id, OLD.symbol); END IF;

CREATE TRIGGER trade_fills_ai AFTER INSERT ON trade_fills FOR EACH ROW -- 新成交更新成交量（分、時）與資料倉儲
BEGIN
 INSERT INTO price_bars(competition_id,symbol,bucket_at,open_cents,high_cents,low_cents,close_cents,n,first_at,last_at,volume,fills)
 VALUES(NEW.competition_id, NEW.symbol, DATE_FORMAT(NEW.created_at,'%Y-%m-%d %H:%i:00'), NEW.price_cents, NEW.price_cents, NEW.price_cents, NEW.price_cents, 0, NEW.created_at, NEW.created_at, NEW.quantity, 1)
 ON DUPLICATE KEY UPDATE volume=volume+NEW.quantity, fills=fills+1;
 INSERT INTO price_bars_1h(competition_id,symbol,bucket_at,open_cents,high_cents,low_cents,close_cents,n,first_at,last_at,volume,fills)
 VALUES(NEW.competition_id, NEW.symbol, DATE_FORMAT(NEW.created_at,'%Y-%m-%d %H:00:00'), NEW.price_cents, NEW.price_cents, NEW.price_cents, NEW.price_cents, 0, NEW.created_at, NEW.created_at, NEW.quantity, 1)
 ON DUPLICATE KEY UPDATE volume=volume+NEW.quantity, fills=fills+1;
 INSERT INTO fact_trading_daily(competition_id,trade_date,symbol,side,trader_type,fills,quantity,turnover_cents,fee_cents)
 VALUES(NEW.competition_id, NEW.trade_date, NEW.symbol, 'buy', trader_type(NEW.buy_instruction_id), 1, NEW.quantity, NEW.price_cents*NEW.quantity, NEW.buyer_fee_cents),
       (NEW.competition_id, NEW.trade_date, NEW.symbol, 'sell', trader_type(NEW.sell_instruction_id), 1, NEW.quantity, NEW.price_cents*NEW.quantity, NEW.seller_fee_cents) AS x
 ON DUPLICATE KEY UPDATE fills=fact_trading_daily.fills+1, quantity=fact_trading_daily.quantity+x.quantity, turnover_cents=fact_trading_daily.turnover_cents+x.turnover_cents, fee_cents=fact_trading_daily.fee_cents+x.fee_cents;
END;

CREATE TRIGGER trade_fills_ad AFTER DELETE ON trade_fills FOR EACH ROW -- 刪掉成交（正常流程不會發生）：彙總跟著扣回
BEGIN
 UPDATE price_bars SET volume=volume-OLD.quantity, fills=fills-1 WHERE competition_id=OLD.competition_id AND symbol=OLD.symbol AND bucket_at=DATE_FORMAT(OLD.created_at,'%Y-%m-%d %H:%i:00');
 DELETE FROM price_bars WHERE competition_id=OLD.competition_id AND symbol=OLD.symbol AND bucket_at=DATE_FORMAT(OLD.created_at,'%Y-%m-%d %H:%i:00') AND n=0 AND fills=0;
 UPDATE price_bars_1h SET volume=volume-OLD.quantity, fills=fills-1 WHERE competition_id=OLD.competition_id AND symbol=OLD.symbol AND bucket_at=DATE_FORMAT(OLD.created_at,'%Y-%m-%d %H:00:00');
 DELETE FROM price_bars_1h WHERE competition_id=OLD.competition_id AND symbol=OLD.symbol AND bucket_at=DATE_FORMAT(OLD.created_at,'%Y-%m-%d %H:00:00') AND n=0 AND fills=0;
 UPDATE fact_trading_daily SET fills=fills-1, quantity=quantity-OLD.quantity, turnover_cents=turnover_cents-OLD.price_cents*OLD.quantity,
  fee_cents=fee_cents-IF(side='buy',OLD.buyer_fee_cents,OLD.seller_fee_cents)
  WHERE competition_id=OLD.competition_id AND trade_date=OLD.trade_date AND symbol=OLD.symbol
    AND ((side='buy' AND trader_type=trader_type(OLD.buy_instruction_id)) OR (side='sell' AND trader_type=trader_type(OLD.sell_instruction_id)));
 DELETE FROM fact_trading_daily WHERE competition_id=OLD.competition_id AND trade_date=OLD.trade_date AND symbol=OLD.symbol AND fills=0;
END;
