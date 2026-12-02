-- Order-book market: prices are discovered by matching resting limit orders (players, agents and house bots).
-- Statements are separated by a line containing only "--;;". Column changes to existing tables are in src/OrderBookMigration.php.
CREATE TABLE IF NOT EXISTS market_bots (
 user_id BIGINT UNSIGNED PRIMARY KEY,
 kind ENUM('market_maker','noise','momentum','value','panic') NOT NULL UNIQUE,
 description VARCHAR(120) NOT NULL,
 FOREIGN KEY(user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
--;;
-- One reference price per symbol per Taipei trading day; the daily limit band (+-10%) is derived from it.
CREATE TABLE IF NOT EXISTS daily_reference (
 competition_id INT UNSIGNED NOT NULL, symbol VARCHAR(8) NOT NULL, trade_date DATE NOT NULL,
 ref_cents INT NOT NULL,
 PRIMARY KEY(competition_id,symbol,trade_date),
 FOREIGN KEY(competition_id) REFERENCES competitions(id), FOREIGN KEY(symbol) REFERENCES companies(symbol),
 CHECK(ref_cents>=100)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
--;;
-- Public tape: one row per match between a resting (maker) and an incoming (taker) order.
CREATE TABLE IF NOT EXISTS trade_fills (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 competition_id INT UNSIGNED NOT NULL, symbol VARCHAR(8) NOT NULL, trade_date DATE NOT NULL,
 batch_id BIGINT UNSIGNED NOT NULL,
 price_cents INT NOT NULL, quantity INT NOT NULL,
 buy_instruction_id BIGINT UNSIGNED NOT NULL, sell_instruction_id BIGINT UNSIGNED NOT NULL,
 buyer_membership_id BIGINT UNSIGNED NOT NULL, seller_membership_id BIGINT UNSIGNED NOT NULL,
 taker_side ENUM('buy','sell') NOT NULL,
 buyer_fee_cents BIGINT NOT NULL, seller_fee_cents BIGINT NOT NULL,
 created_at DATETIME(3) NOT NULL,
 INDEX(competition_id,symbol,id), INDEX(buyer_membership_id,id), INDEX(seller_membership_id,id), INDEX(batch_id),
 FOREIGN KEY(competition_id,symbol,trade_date) REFERENCES daily_reference(competition_id,symbol,trade_date),
 FOREIGN KEY(batch_id) REFERENCES market_batches(id),
 FOREIGN KEY(buy_instruction_id) REFERENCES trade_instructions(id), FOREIGN KEY(sell_instruction_id) REFERENCES trade_instructions(id),
 FOREIGN KEY(buyer_membership_id) REFERENCES memberships(id), FOREIGN KEY(seller_membership_id) REFERENCES memberships(id),
 CHECK(price_cents>=100), CHECK(quantity>0),
 CHECK(buyer_membership_id<>seller_membership_id), CHECK(buy_instruction_id<>sell_instruction_id),
 CHECK(buyer_fee_cents>=0 AND seller_fee_cents>=0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
--;;
CREATE TABLE IF NOT EXISTS bot_state (
 membership_id BIGINT UNSIGNED NOT NULL, symbol VARCHAR(8) NOT NULL, panic_until DATETIME NOT NULL,
 PRIMARY KEY(membership_id,symbol),
 FOREIGN KEY(membership_id) REFERENCES memberships(id), FOREIGN KEY(symbol) REFERENCES companies(symbol)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
