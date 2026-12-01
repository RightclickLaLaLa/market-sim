-- 1-minute OHLC summary of prices (a small data-warehouse style fact table).
-- prices stays the source of truth; triggers keep every touched minute exactly equal to a
-- recomputation from prices, inside the same transaction as the write. HistoryService reads
-- these rows for intervals >= 60 s instead of scanning every 5-second quote.
-- Statements are separated by a line containing only "--;;" (procedure bodies contain ";").
CREATE TABLE IF NOT EXISTS price_bars_1m (
 competition_id INT UNSIGNED NOT NULL, symbol VARCHAR(8) NOT NULL, bucket_at DATETIME NOT NULL,
 open_cents INT NOT NULL, high_cents INT NOT NULL, low_cents INT NOT NULL, close_cents INT NOT NULL,
 n SMALLINT UNSIGNED NOT NULL, first_at DATETIME NOT NULL, last_at DATETIME NOT NULL,
 gap_inside BOOLEAN NOT NULL COMMENT 'two consecutive quotes inside this minute are more than 5 s apart',
 PRIMARY KEY(competition_id,symbol,bucket_at),
 FOREIGN KEY(competition_id) REFERENCES competitions(id), FOREIGN KEY(symbol) REFERENCES companies(symbol),
 CHECK(low_cents<=open_cents AND open_cents<=high_cents AND low_cents<=close_cents AND close_cents<=high_cents),
 CHECK(first_at>=bucket_at AND last_at>=first_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
--;;
DROP PROCEDURE IF EXISTS refresh_price_bar_1m;
--;;
CREATE PROCEDURE refresh_price_bar_1m(IN p_batch BIGINT UNSIGNED, IN p_symbol VARCHAR(8))
 MODIFIES SQL DATA
BEGIN
 DECLARE v_comp INT UNSIGNED; DECLARE v_minute DATETIME;
 SELECT competition_id, DATE_FORMAT(slot_at,'%Y-%m-%d %H:%i:00') INTO v_comp, v_minute FROM market_batches WHERE id=p_batch;
 DELETE FROM price_bars_1m WHERE competition_id=v_comp AND symbol=p_symbol AND bucket_at=v_minute;
 INSERT INTO price_bars_1m(competition_id,symbol,bucket_at,open_cents,high_cents,low_cents,close_cents,n,first_at,last_at,gap_inside)
 WITH raw AS (
  SELECT b.slot_at, p.price_cents, LAG(b.slot_at) OVER w AS prev_at,
         ROW_NUMBER() OVER w AS rn_first, ROW_NUMBER() OVER (ORDER BY b.slot_at DESC) AS rn_last
  FROM market_batches b JOIN prices p ON p.batch_id=b.id AND p.symbol=p_symbol
  WHERE b.competition_id=v_comp AND b.slot_at>=v_minute AND b.slot_at<v_minute+INTERVAL 1 MINUTE
  WINDOW w AS (ORDER BY b.slot_at))
 SELECT v_comp, p_symbol, v_minute, MAX(CASE WHEN rn_first=1 THEN price_cents END), MAX(price_cents), MIN(price_cents),
        MAX(CASE WHEN rn_last=1 THEN price_cents END), COUNT(*), MIN(slot_at), MAX(slot_at),
        COALESCE(MAX(TIMESTAMPDIFF(SECOND,prev_at,slot_at)>5),0)
 FROM raw HAVING COUNT(*)>0;
END;
--;;
DROP TRIGGER IF EXISTS prices_bar_ai;
--;;
CREATE TRIGGER prices_bar_ai AFTER INSERT ON prices FOR EACH ROW CALL refresh_price_bar_1m(NEW.batch_id, NEW.symbol);
--;;
DROP TRIGGER IF EXISTS prices_bar_au;
--;;
-- MarketCatalog::sync re-touches every quote with a no-op ON DUPLICATE KEY UPDATE at each start; skip those
-- (otherwise ~580k procedure calls hold the market lock for 90 s).
CREATE TRIGGER prices_bar_au AFTER UPDATE ON prices FOR EACH ROW
BEGIN
 IF NOT (OLD.price_cents<=>NEW.price_cents AND OLD.batch_id<=>NEW.batch_id AND OLD.symbol<=>NEW.symbol) THEN
  CALL refresh_price_bar_1m(NEW.batch_id, NEW.symbol);
  IF NOT (OLD.batch_id<=>NEW.batch_id AND OLD.symbol<=>NEW.symbol) THEN CALL refresh_price_bar_1m(OLD.batch_id, OLD.symbol); END IF;
 END IF;
END;
--;;
DROP TRIGGER IF EXISTS prices_bar_ad;
--;;
CREATE TRIGGER prices_bar_ad AFTER DELETE ON prices FOR EACH ROW CALL refresh_price_bar_1m(OLD.batch_id, OLD.symbol);
