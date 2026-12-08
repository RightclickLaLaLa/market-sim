-- Market-Sim 統一資料庫結構（26 張核心實體表，無損整併自原 44 張表）
-- 語句以單獨一行 "--;;" 分隔，由 src/Schema.php 依序執行。

-- === 1. 競賽與帳號（含頭像與造市機器人標記）===

CREATE TABLE IF NOT EXISTS competitions (
 id INT UNSIGNED PRIMARY KEY,
 name VARCHAR(100) NOT NULL,
 starts_at DATETIME NOT NULL,
 ends_at DATETIME NULL,
 status ENUM('active','closed') NOT NULL,
 initial_cash_cents BIGINT NOT NULL,
 last_tick_at DATETIME NOT NULL,
 next_tick_at DATETIME NOT NULL,
 next_event_at DATETIME NOT NULL,
 worker_heartbeat_at DATETIME NULL,
 clock_rate SMALLINT UNSIGNED NOT NULL DEFAULT 1,
 clock_real_at DATETIME(3) NULL,
 clock_sim_at DATETIME(3) NULL,
 lively_until DATETIME NULL,
 CONSTRAINT competitions_ends_after_start CHECK (ends_at IS NULL OR ends_at > starts_at),
 CONSTRAINT competitions_clock_rate CHECK (clock_rate BETWEEN 1 AND 120),
 CONSTRAINT competitions_clock_anchor CHECK ((clock_real_at IS NULL) = (clock_sim_at IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
--;;
CREATE TABLE IF NOT EXISTS users (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 name VARCHAR(40) NOT NULL,
 username VARCHAR(40) NULL UNIQUE,
 email VARCHAR(190) NULL UNIQUE,
 password_hash VARCHAR(255) NOT NULL,
 role ENUM('player','admin','bot') NOT NULL DEFAULT 'player',
 bot_kind ENUM('market_maker','noise','momentum','value','panic') NULL UNIQUE,
 is_demo BOOLEAN NOT NULL DEFAULT 0,
 avatar VARCHAR(64) NULL COMMENT 'p:<preset> or u:<token>',
 avatar_token CHAR(16) NULL UNIQUE,
 avatar_mime VARCHAR(32) NULL,
 avatar_bytes MEDIUMBLOB NULL,
 avatar_updated_at DATETIME NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 last_seen_at DATETIME NULL,
 INDEX users_last_seen (last_seen_at),
 CONSTRAINT avatars_valid_mime CHECK (avatar_mime IS NULL OR avatar_mime IN ('image/jpeg','image/png','image/webp')),
 CONSTRAINT avatars_valid_size CHECK (avatar_bytes IS NULL OR OCTET_LENGTH(avatar_bytes) BETWEEN 64 AND 200000)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
--;;
CREATE TABLE IF NOT EXISTS memberships (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 competition_id INT UNSIGNED NOT NULL,
 user_id BIGINT UNSIGNED NOT NULL,
 cash_cents BIGINT NOT NULL,
 initial_cash_cents BIGINT NOT NULL DEFAULT 10000000,
 UNIQUE (competition_id, user_id),
 FOREIGN KEY (competition_id) REFERENCES competitions(id),
 FOREIGN KEY (user_id) REFERENCES users(id),
 CONSTRAINT memberships_cash_nonnegative CHECK (cash_cents >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
--;;

-- === 2. 公司、基本面與即時報價 ===

CREATE TABLE IF NOT EXISTS companies (
 symbol VARCHAR(8) PRIMARY KEY,
 name VARCHAR(40) NOT NULL,
 sector_code VARCHAR(20) NOT NULL,
 sector VARCHAR(20) NOT NULL,
 initial_price_cents INT NOT NULL,
 long_run_cents DECIMAL(16,4) NULL,
 shares_outstanding BIGINT UNSIGNED NOT NULL DEFAULT 100000000,
 volatility_pct SMALLINT UNSIGNED NOT NULL DEFAULT 100,
 rival_symbol VARCHAR(8) NULL,
 rival_ratio_bps INT NULL,
 profile_json JSON NULL COMMENT 'static company details, products, 12Q financials & dividends',
 FOREIGN KEY (rival_symbol) REFERENCES companies(symbol),
 CONSTRAINT companies_price_min CHECK (initial_price_cents >= 100),
 CONSTRAINT companies_rival_distinct CHECK (rival_symbol IS NULL OR rival_symbol <> symbol),
 CONSTRAINT companies_rival_bps CHECK (rival_ratio_bps IS NULL OR (rival_ratio_bps > 0 AND rival_ratio_bps <= 10000))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
--;;
CREATE TABLE IF NOT EXISTS market_batches (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 competition_id INT UNSIGNED NOT NULL,
 slot_at DATETIME NOT NULL,
 UNIQUE (competition_id, slot_at),
 FOREIGN KEY (competition_id) REFERENCES competitions(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
--;;
CREATE TABLE IF NOT EXISTS prices (
 batch_id BIGINT UNSIGNED NOT NULL,
 symbol VARCHAR(8) NOT NULL,
 price_cents INT NOT NULL,
 change_bps INT NOT NULL,
 noise_bps INT NOT NULL DEFAULT 0,
 event_bps INT NOT NULL DEFAULT 0,
 fair_cents INT NULL,
 anchor_cents DECIMAL(16,4) NULL,
 transient_bps INT NULL,
 trend_bps DECIMAL(10,4) NULL,
 PRIMARY KEY (batch_id, symbol),
 FOREIGN KEY (batch_id) REFERENCES market_batches(id),
 FOREIGN KEY (symbol) REFERENCES companies(symbol),
 CONSTRAINT prices_min CHECK (price_cents >= 100)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
--;;
CREATE TABLE IF NOT EXISTS daily_reference (
 competition_id INT UNSIGNED NOT NULL,
 symbol VARCHAR(8) NOT NULL,
 trade_date DATE NOT NULL,
 ref_cents INT NOT NULL,
 PRIMARY KEY (competition_id, symbol, trade_date),
 FOREIGN KEY (competition_id) REFERENCES competitions(id),
 FOREIGN KEY (symbol) REFERENCES companies(symbol),
 CONSTRAINT daily_ref_min CHECK (ref_cents >= 100)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
--;;

-- === 3. 委託簿、成交、部位、融資放空與總帳 ===

CREATE TABLE IF NOT EXISTS trade_instructions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 membership_id BIGINT UNSIGNED NOT NULL,
 symbol VARCHAR(8) NOT NULL,
 side ENUM('buy','sell','short','cover') NOT NULL,
 order_type ENUM('market','limit') NOT NULL,
 quantity INT NOT NULL,
 filled_quantity INT NOT NULL DEFAULT 0,
 limit_price_cents INT NULL,
 status ENUM('pending','filled','cancelled') NOT NULL DEFAULT 'pending',
 reserved_cash_cents BIGINT NOT NULL DEFAULT 0,
 idempotency_key VARCHAR(64) NOT NULL,
 request_hash CHAR(64) NOT NULL,
 created_at DATETIME NOT NULL,
 completed_at DATETIME NULL,
 reason VARCHAR(255) NULL,
 order_id BIGINT UNSIGNED NULL UNIQUE,
 time_in_force ENUM('ROD','IOC','FOK') NULL,
 protect_price_cents INT NULL,
 channel ENUM('web','api') NULL,
 leverage TINYINT UNSIGNED NOT NULL DEFAULT 1,
 UNIQUE (membership_id, idempotency_key),
 INDEX book (symbol, status, order_type, side, limit_price_cents, id),
 INDEX status_recent (status, created_at, id),
 INDEX member_status_symbol (membership_id, status, symbol),
 INDEX instructions_member_recent (membership_id, status, id),
 FOREIGN KEY (membership_id) REFERENCES memberships(id),
 FOREIGN KEY (symbol) REFERENCES companies(symbol),
 CONSTRAINT instructions_qty_pos CHECK (quantity > 0),
 CONSTRAINT instructions_filled_range CHECK (filled_quantity >= 0 AND filled_quantity <= quantity),
 CONSTRAINT instructions_reserve_nonneg CHECK (reserved_cash_cents >= 0),
 CONSTRAINT instructions_limit_price CHECK ((order_type = 'limit') = (limit_price_cents IS NOT NULL)),
 CONSTRAINT instructions_leverage_valid CHECK (leverage IN (1, 2, 3, 5))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
--;;
CREATE TABLE IF NOT EXISTS trade_fills (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 competition_id INT UNSIGNED NOT NULL,
 symbol VARCHAR(8) NOT NULL,
 trade_date DATE NOT NULL,
 batch_id BIGINT UNSIGNED NOT NULL,
 price_cents INT NOT NULL,
 quantity INT NOT NULL,
 buy_instruction_id BIGINT UNSIGNED NOT NULL,
 sell_instruction_id BIGINT UNSIGNED NOT NULL,
 buyer_membership_id BIGINT UNSIGNED NOT NULL,
 seller_membership_id BIGINT UNSIGNED NOT NULL,
 taker_side ENUM('buy','sell') NOT NULL,
 buyer_fee_cents BIGINT NOT NULL,
 seller_fee_cents BIGINT NOT NULL,
 created_at DATETIME(3) NOT NULL,
 INDEX (competition_id, symbol, id),
 INDEX fills_symbol_time (competition_id, symbol, created_at),
 INDEX (buyer_membership_id, id),
 INDEX (seller_membership_id, id),
 INDEX (batch_id),
 FOREIGN KEY (competition_id, symbol, trade_date) REFERENCES daily_reference(competition_id, symbol, trade_date),
 FOREIGN KEY (batch_id) REFERENCES market_batches(id),
 FOREIGN KEY (buy_instruction_id) REFERENCES trade_instructions(id),
 FOREIGN KEY (sell_instruction_id) REFERENCES trade_instructions(id),
 FOREIGN KEY (buyer_membership_id) REFERENCES memberships(id),
 FOREIGN KEY (seller_membership_id) REFERENCES memberships(id),
 CONSTRAINT fills_price_min CHECK (price_cents >= 100),
 CONSTRAINT fills_qty_pos CHECK (quantity > 0),
 CONSTRAINT fills_no_self_trade CHECK (buyer_membership_id <> seller_membership_id),
 CONSTRAINT fills_distinct_inst CHECK (buy_instruction_id <> sell_instruction_id),
 CONSTRAINT fills_fees_nonneg CHECK (buyer_fee_cents >= 0 AND seller_fee_cents >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
--;;
CREATE TABLE IF NOT EXISTS orders (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 membership_id BIGINT UNSIGNED NOT NULL,
 symbol VARCHAR(8) NOT NULL,
 side ENUM('buy','sell','short','cover') NOT NULL,
 quantity INT NOT NULL,
 batch_id BIGINT UNSIGNED NOT NULL,
 price_cents INT NOT NULL,
 amount_cents BIGINT NOT NULL,
 idempotency_key VARCHAR(64) NOT NULL,
 request_hash CHAR(64) NOT NULL,
 created_at DATETIME NOT NULL,
 source ENUM('user','forced_cover','bot') NOT NULL DEFAULT 'user',
 fee_cents BIGINT NOT NULL DEFAULT 0,
 instruction_id BIGINT UNSIGNED NULL,
 fill_id BIGINT UNSIGNED NULL,
 UNIQUE KEY member_fill (fill_id, membership_id),
 INDEX member_key (membership_id, idempotency_key),
 INDEX member_recent (membership_id, created_at, id),
 INDEX orders_source_batch (source, batch_id, symbol),
 INDEX orders_source_symbol_id (source, symbol, id),
 INDEX (instruction_id),
 FOREIGN KEY (membership_id) REFERENCES memberships(id),
 FOREIGN KEY (symbol) REFERENCES companies(symbol),
 FOREIGN KEY (batch_id) REFERENCES market_batches(id),
 FOREIGN KEY (instruction_id) REFERENCES trade_instructions(id),
 FOREIGN KEY (fill_id) REFERENCES trade_fills(id),
 CONSTRAINT orders_qty_pos CHECK (quantity > 0),
 CONSTRAINT orders_fee_nonnegative CHECK (fee_cents >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
--;;
CREATE TABLE IF NOT EXISTS positions (
 membership_id BIGINT UNSIGNED NOT NULL,
 symbol VARCHAR(8) NOT NULL,
 quantity BIGINT NOT NULL,
 cost_basis_cents BIGINT NOT NULL,
 loan_cents BIGINT NOT NULL DEFAULT 0,
 panic_until DATETIME NULL COMMENT 'bot panic sell cooldown (replaces bot_state)',
 PRIMARY KEY (membership_id, symbol),
 INDEX positions_leveraged (loan_cents, membership_id, symbol),
 FOREIGN KEY (membership_id) REFERENCES memberships(id),
 FOREIGN KEY (symbol) REFERENCES companies(symbol),
 CONSTRAINT positions_qty_nonneg CHECK (quantity >= 0),
 CONSTRAINT positions_cost_nonneg CHECK (cost_basis_cents >= 0),
 CONSTRAINT positions_loan_nonnegative CHECK (loan_cents >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
--;;
CREATE TABLE IF NOT EXISTS short_positions (
 membership_id BIGINT UNSIGNED NOT NULL,
 symbol VARCHAR(8) NOT NULL,
 quantity BIGINT NOT NULL DEFAULT 0,
 proceeds_cents BIGINT NOT NULL DEFAULT 0,
 collateral_cents BIGINT NOT NULL DEFAULT 0,
 risk_error VARCHAR(255) NULL,
 leverage TINYINT UNSIGNED NOT NULL DEFAULT 1,
 PRIMARY KEY (membership_id, symbol),
 FOREIGN KEY (membership_id) REFERENCES memberships(id),
 FOREIGN KEY (symbol) REFERENCES companies(symbol),
 CONSTRAINT shorts_qty_nonneg CHECK (quantity >= 0),
 CONSTRAINT shorts_proceeds_nonneg CHECK (proceeds_cents >= 0),
 CONSTRAINT shorts_collateral_nonneg CHECK (collateral_cents >= 0),
 CONSTRAINT shorts_leverage_valid CHECK (leverage IN (1, 2, 3, 5))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
--;;
CREATE TABLE IF NOT EXISTS admin_grants (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 actor_user_id BIGINT UNSIGNED NOT NULL,
 membership_id BIGINT UNSIGNED NOT NULL,
 amount_cents BIGINT NOT NULL,
 reason VARCHAR(200) NOT NULL,
 idempotency_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 request_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE (actor_user_id, idempotency_key),
 INDEX (membership_id, created_at),
 FOREIGN KEY (actor_user_id) REFERENCES users(id),
 FOREIGN KEY (membership_id) REFERENCES memberships(id),
 CONSTRAINT grants_amount_range CHECK (amount_cents BETWEEN 100 AND 10000000)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
--;;
CREATE TABLE IF NOT EXISTS corporate_actions (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 competition_id INT UNSIGNED NOT NULL,
 symbol VARCHAR(8) NOT NULL,
 kind ENUM('reverse_split') NOT NULL,
 ratio INT UNSIGNED NOT NULL,
 price_before_cents INT NOT NULL,
 price_after_cents INT NOT NULL,
 effective_at DATETIME(3) NOT NULL,
 last_fill_id BIGINT UNSIGNED NOT NULL,
 last_order_id BIGINT UNSIGNED NOT NULL,
 last_batch_id BIGINT UNSIGNED NOT NULL,
 cancelled_orders INT UNSIGNED NOT NULL,
 cash_in_lieu_cents BIGINT NOT NULL,
 retired_shares INT UNSIGNED NOT NULL,
 INDEX (symbol, id),
 FOREIGN KEY (competition_id) REFERENCES competitions(id),
 FOREIGN KEY (symbol) REFERENCES companies(symbol),
 CONSTRAINT ca_ratio_min CHECK (ratio >= 2),
 CONSTRAINT ca_price_ratio CHECK (price_after_cents = price_before_cents * ratio)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
--;;
CREATE TABLE IF NOT EXISTS corporate_action_entries (
 action_id INT UNSIGNED NOT NULL,
 membership_id BIGINT UNSIGNED NOT NULL,
 long_before BIGINT NOT NULL,
 long_after BIGINT NOT NULL,
 short_before BIGINT NOT NULL,
 short_after BIGINT NOT NULL,
 cost_before_cents BIGINT NOT NULL,
 cost_after_cents BIGINT NOT NULL,
 cash_cents BIGINT NOT NULL,
 PRIMARY KEY (action_id, membership_id),
 INDEX (membership_id),
 FOREIGN KEY (action_id) REFERENCES corporate_actions(id),
 FOREIGN KEY (membership_id) REFERENCES memberships(id),
 CONSTRAINT cae_valid_after CHECK (long_after >= 0 AND short_after >= 0 AND long_after <= long_before AND short_after <= short_before)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
--;;
CREATE TABLE IF NOT EXISTS cash_ledger (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 membership_id BIGINT UNSIGNED NOT NULL,
 order_id BIGINT UNSIGNED NULL UNIQUE,
 delta_cents BIGINT NOT NULL,
 balance_after_cents BIGINT NOT NULL,
 grant_id BIGINT UNSIGNED NULL UNIQUE,
 entry_type ENUM('initial','trade','admin_grant','corporate_action') NOT NULL DEFAULT 'trade',
 corporate_action_id INT UNSIGNED NULL,
 INDEX (membership_id),
 FOREIGN KEY (membership_id) REFERENCES memberships(id),
 FOREIGN KEY (order_id) REFERENCES orders(id),
 FOREIGN KEY (grant_id) REFERENCES admin_grants(id),
 FOREIGN KEY (corporate_action_id) REFERENCES corporate_actions(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
--;;

-- === 4. API 金鑰、市場事件（含管理干預）與 OAuth ===

CREATE TABLE IF NOT EXISTS api_keys (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 user_id BIGINT UNSIGNED NOT NULL,
 token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
 label VARCHAR(60) NOT NULL,
 scope ENUM('read','trade','market_events') NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 last_used_at DATETIME NULL,
 revoked_at DATETIME NULL,
 rate_window_at DATETIME NULL,
 rate_count INT UNSIGNED NOT NULL DEFAULT 0,
 INDEX (user_id, id),
 FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
--;;
CREATE TABLE IF NOT EXISTS game_events (
 id CHAR(36) PRIMARY KEY,
 competition_id INT UNSIGNED NOT NULL,
 payload JSON NOT NULL,
 active_at DATETIME NOT NULL,
 expires_at DATETIME NOT NULL,
 generation_slot DATETIME NOT NULL,
 generation_kind VARCHAR(64) NOT NULL DEFAULT 'scheduled',
 actor_user_id BIGINT UNSIGNED NULL COMMENT 'non-null when published as admin/agent intervention',
 api_key_id BIGINT UNSIGNED NULL,
 idempotency_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
 request_hash CHAR(64) NULL,
 reason VARCHAR(300) NULL,
 created_at DATETIME NULL,
 cancelled_at DATETIME NULL,
 cancelled_by_user_id BIGINT UNSIGNED NULL,
 cancel_reason VARCHAR(300) NULL,
 UNIQUE KEY event_generation_source_slot (competition_id, generation_kind, generation_slot),
 UNIQUE KEY actor_idempotency (actor_user_id, idempotency_key),
 INDEX (competition_id, active_at, expires_at),
 INDEX events_recent (competition_id, active_at, id),
 INDEX (actor_user_id, created_at),
 INDEX (api_key_id),
 FOREIGN KEY (competition_id) REFERENCES competitions(id),
 FOREIGN KEY (actor_user_id) REFERENCES users(id),
 FOREIGN KEY (api_key_id) REFERENCES api_keys(id),
 FOREIGN KEY (cancelled_by_user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
--;;
CREATE TABLE IF NOT EXISTS event_impacts (
 event_id CHAR(36) NOT NULL,
 symbol VARCHAR(8) NOT NULL,
 impact_bps INT NOT NULL,
 PRIMARY KEY (event_id, symbol),
 FOREIGN KEY (event_id) REFERENCES game_events(id),
 FOREIGN KEY (symbol) REFERENCES companies(symbol)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
--;;
CREATE TABLE IF NOT EXISTS oauth_store (
 id CHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 kind ENUM('client','code') NOT NULL,
 client_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
 user_id BIGINT UNSIGNED NULL,
 api_key_id BIGINT UNSIGNED NULL,
 source VARCHAR(64) NULL,
 payload JSON NOT NULL,
 expires_at DATETIME NULL,
 used_at DATETIME NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 INDEX (kind, source, created_at),
 INDEX (kind, expires_at),
 FOREIGN KEY (user_id) REFERENCES users(id),
 FOREIGN KEY (api_key_id) REFERENCES api_keys(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
--;;

-- === 5. 課堂回合、資產曲線、K 線與倉儲 ===

CREATE TABLE IF NOT EXISTS game_rounds (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 started_by BIGINT UNSIGNED NULL,
 starts_at DATETIME NOT NULL,
 ends_at DATETIME NOT NULL,
 settled_at DATETIME NULL,
 manual_end TINYINT(1) NOT NULL DEFAULT 0,
 is_final TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1: final end-of-competition ranking (replaces final_results)',
 batch_id BIGINT UNSIGNED NULL,
 first_order_id BIGINT UNSIGNED NOT NULL,
 KEY (starts_at),
 KEY (ends_at),
 FOREIGN KEY (started_by) REFERENCES users(id) ON DELETE SET NULL,
 FOREIGN KEY (batch_id) REFERENCES market_batches(id),
 CONSTRAINT rounds_ends_after_start CHECK (ends_at > starts_at),
 CONSTRAINT rounds_manual_flag CHECK (manual_end IN (0, 1)),
 CONSTRAINT rounds_final_flag CHECK (is_final IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
--;;
CREATE TABLE IF NOT EXISTS round_entries (
 round_id INT UNSIGNED NOT NULL,
 membership_id BIGINT UNSIGNED NOT NULL,
 start_equity_cents BIGINT NOT NULL,
 start_grants_cents BIGINT NOT NULL DEFAULT 0,
 profit_cents BIGINT NULL,
 final_rank INT UNSIGNED NULL,
 cash_cents BIGINT NULL,
 holdings_value_cents BIGINT NULL,
 equity_cents BIGINT NULL,
 PRIMARY KEY (round_id, membership_id),
 KEY (round_id, final_rank),
 FOREIGN KEY (round_id) REFERENCES game_rounds(id) ON DELETE CASCADE,
 FOREIGN KEY (membership_id) REFERENCES memberships(id) ON DELETE CASCADE,
 CONSTRAINT round_entries_start_pos CHECK (start_equity_cents > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
--;;
CREATE TABLE IF NOT EXISTS equity_points (
 membership_id BIGINT UNSIGNED NOT NULL,
 at DATETIME NOT NULL,
 equity_cents BIGINT NOT NULL,
 PRIMARY KEY (membership_id, at),
 KEY (at),
 FOREIGN KEY (membership_id) REFERENCES memberships(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
--;;
CREATE TABLE IF NOT EXISTS price_bars (
 competition_id INT UNSIGNED NOT NULL,
 symbol VARCHAR(8) NOT NULL,
 timeframe ENUM('1m','1h') NOT NULL,
 bucket_at DATETIME NOT NULL,
 open_cents INT NOT NULL,
 high_cents INT NOT NULL,
 low_cents INT NOT NULL,
 close_cents INT NOT NULL,
 n SMALLINT UNSIGNED NOT NULL,
 first_at DATETIME NOT NULL,
 last_at DATETIME NOT NULL,
 gap_inside BOOLEAN NOT NULL DEFAULT 0,
 volume BIGINT NOT NULL DEFAULT 0,
 fills INT NOT NULL DEFAULT 0,
 PRIMARY KEY (competition_id, symbol, timeframe, bucket_at),
 INDEX bars_time (competition_id, timeframe, bucket_at),
 FOREIGN KEY (competition_id) REFERENCES competitions(id),
 FOREIGN KEY (symbol) REFERENCES companies(symbol),
 CONSTRAINT bars_ohlc_valid CHECK (low_cents <= open_cents AND open_cents <= high_cents AND low_cents <= close_cents AND close_cents <= high_cents),
 CONSTRAINT bars_time_valid CHECK (first_at >= bucket_at AND last_at >= first_at),
 CONSTRAINT bars_volume_nonneg CHECK (volume >= 0 AND fills >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
--;;
CREATE TABLE IF NOT EXISTS fact_trading_daily (
 competition_id INT UNSIGNED NOT NULL,
 trade_date DATE NOT NULL,
 symbol VARCHAR(8) NOT NULL,
 side ENUM('buy','sell') NOT NULL,
 trader_type ENUM('player','agent','bot') NOT NULL,
 fills INT NOT NULL,
 quantity BIGINT NOT NULL,
 turnover_cents BIGINT NOT NULL,
 fee_cents BIGINT NOT NULL,
 PRIMARY KEY (competition_id, trade_date, symbol, side, trader_type),
 INDEX (trade_date),
 FOREIGN KEY (competition_id) REFERENCES competitions(id),
 FOREIGN KEY (symbol) REFERENCES companies(symbol),
 CONSTRAINT fact_nonneg CHECK (fills >= 0 AND quantity >= 0 AND turnover_cents >= 0 AND fee_cents >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
--;;

-- === 6. 全站統一稽核與登入日誌（整併 login_log / agent_audit / admin_role_audit / market_clock_changes）===

CREATE TABLE IF NOT EXISTS audit_log (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 category ENUM('login','agent','role','clock') NOT NULL,
 user_id BIGINT UNSIGNED NOT NULL,
 api_key_id BIGINT UNSIGNED NULL,
 order_id BIGINT UNSIGNED NULL,
 meta JSON NOT NULL,
 created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
 INDEX audit_cat_time (category, created_at),
 INDEX audit_user_cat (user_id, category, id),
 INDEX audit_key_time (api_key_id, created_at),
 INDEX audit_order (order_id),
 FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
 FOREIGN KEY (api_key_id) REFERENCES api_keys(id),
 FOREIGN KEY (order_id) REFERENCES orders(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
