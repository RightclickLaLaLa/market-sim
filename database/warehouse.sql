-- Data warehouse star schema (2026-12-05). Statements separated by --;; (see Warehouse::migrate).
-- Fact: fact_trading_daily, one row per (competition, trade date, company, side, trader type); each fill adds one
-- buy-side and one sell-side row. Dimensions: dim_date (day -> week -> month -> quarter -> year), companies
-- (company -> sector; the sector name is stored on the company row, i.e. a star rather than a snowflake), and the
-- trader type (player / agent / bot, from users.role and trade_instructions.channel).
-- trade_fills stays the source of truth; triggers keep the fact table in step inside the same transaction.
CREATE TABLE IF NOT EXISTS dim_date (
 date_key DATE PRIMARY KEY,
 year SMALLINT NOT NULL, quarter TINYINT NOT NULL, month_key CHAR(7) NOT NULL,
 week_start DATE NOT NULL COMMENT 'Monday of the week', day_of_week TINYINT NOT NULL COMMENT '1=Monday .. 7=Sunday',
 is_weekend BOOLEAN NOT NULL,
 INDEX(month_key), INDEX(week_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
--;;
CREATE TABLE IF NOT EXISTS fact_trading_daily (
 competition_id INT UNSIGNED NOT NULL, trade_date DATE NOT NULL, symbol VARCHAR(8) NOT NULL,
 side ENUM('buy','sell') NOT NULL, trader_type ENUM('player','agent','bot') NOT NULL,
 fills INT NOT NULL, quantity BIGINT NOT NULL, turnover_cents BIGINT NOT NULL, fee_cents BIGINT NOT NULL,
 PRIMARY KEY(competition_id,trade_date,symbol,side,trader_type),
 FOREIGN KEY(competition_id) REFERENCES competitions(id), FOREIGN KEY(trade_date) REFERENCES dim_date(date_key),
 FOREIGN KEY(symbol) REFERENCES companies(symbol),
 CHECK(fills>=0 AND quantity>=0 AND turnover_cents>=0 AND fee_cents>=0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
--;;
DROP PROCEDURE IF EXISTS ensure_dim_date;
--;;
CREATE PROCEDURE ensure_dim_date(IN p_date DATE)
 MODIFIES SQL DATA
 INSERT IGNORE INTO dim_date(date_key,year,quarter,month_key,week_start,day_of_week,is_weekend)
 VALUES(p_date,YEAR(p_date),QUARTER(p_date),DATE_FORMAT(p_date,'%Y-%m'),p_date-INTERVAL WEEKDAY(p_date) DAY,WEEKDAY(p_date)+1,WEEKDAY(p_date)>=5);
--;;
DROP FUNCTION IF EXISTS trader_type_of;
--;;
-- Bots are users with role 'bot'; other orders sent with an API key are agents; everything else is a player.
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
  CALL ensure_dim_date(p_date);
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
