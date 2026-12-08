-- 潮汐市場的 27 張資料表。金額一律是整數「分」，時間一律是 UTC。
-- 由 src/Schema.php 執行；每張表都是 IF NOT EXISTS，重跑不會動到資料。

-- ===== 1. 競賽與帳號 =====

CREATE TABLE IF NOT EXISTS competitions ( -- 競賽本身與市場時鐘
 id INT UNSIGNED PRIMARY KEY,
 name VARCHAR(100) NOT NULL,
 starts_at DATETIME NOT NULL,
 ends_at DATETIME,
 status ENUM('active','closed') NOT NULL,
 initial_cash_cents BIGINT NOT NULL,
 last_tick_at DATETIME NOT NULL,
 next_tick_at DATETIME NOT NULL,
 next_event_at DATETIME NOT NULL,
 worker_heartbeat_at DATETIME,
 clock_rate SMALLINT UNSIGNED NOT NULL DEFAULT 1 CHECK (clock_rate BETWEEN 1 AND 120),
 clock_real_at DATETIME(3),
 clock_sim_at DATETIME(3),
 lively_until DATETIME,
 CHECK (ends_at > starts_at),
 CHECK ((clock_real_at IS NULL) = (clock_sim_at IS NULL))
);

CREATE TABLE IF NOT EXISTS users ( -- 玩家、管理員與機器人帳號（含頭像）
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 name VARCHAR(40) NOT NULL,
 username VARCHAR(40) UNIQUE,
 password_hash VARCHAR(255) NOT NULL,
 role ENUM('player','admin','bot') NOT NULL DEFAULT 'player',
 bot_kind ENUM('market_maker','noise','momentum','value','panic') UNIQUE,
 is_demo BOOLEAN NOT NULL DEFAULT 0,
 avatar VARCHAR(64), -- p:預設圖 或 u:上傳圖代碼
 avatar_mime ENUM('image/jpeg','image/png','image/webp'),
 avatar_bytes MEDIUMBLOB CHECK (OCTET_LENGTH(avatar_bytes) BETWEEN 64 AND 200000),
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 last_seen_at DATETIME,
 INDEX (last_seen_at),
 INDEX (avatar)
);

CREATE TABLE IF NOT EXISTS memberships ( -- 帳號在一場競賽裡的現金帳戶
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 competition_id INT UNSIGNED NOT NULL,
 user_id BIGINT UNSIGNED NOT NULL,
 cash_cents BIGINT NOT NULL CHECK (cash_cents >= 0),
 initial_cash_cents BIGINT NOT NULL DEFAULT 10000000,
 UNIQUE (competition_id, user_id),
 FOREIGN KEY (competition_id) REFERENCES competitions(id),
 FOREIGN KEY (user_id) REFERENCES users(id)
);

-- ===== 2. 公司與報價 =====

CREATE TABLE IF NOT EXISTS companies (
 symbol VARCHAR(8) PRIMARY KEY,
 name VARCHAR(40) NOT NULL,
 sector_code VARCHAR(20) NOT NULL,
 sector VARCHAR(20) NOT NULL,
 initial_price_cents INT NOT NULL CHECK (initial_price_cents >= 100),
 long_run_cents DECIMAL(16,4),
 shares_outstanding BIGINT UNSIGNED NOT NULL DEFAULT 100000000,
 volatility_pct SMALLINT UNSIGNED NOT NULL DEFAULT 100,
 rival_symbol VARCHAR(8),
 rival_ratio_bps INT CHECK (rival_ratio_bps BETWEEN 1 AND 10000),
 profile_json JSON, -- 公司介紹、產品、財報、股利
 FOREIGN KEY (rival_symbol) REFERENCES companies(symbol),
 CHECK (rival_symbol <> symbol)
);

CREATE TABLE IF NOT EXISTS market_batches ( -- 每 5 秒一批報價
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 competition_id INT UNSIGNED NOT NULL,
 slot_at DATETIME NOT NULL,
 UNIQUE (competition_id, slot_at),
 FOREIGN KEY (competition_id) REFERENCES competitions(id)
);

CREATE TABLE IF NOT EXISTS prices ( -- 一批報價裡每家公司的價格與股價模型狀態
 batch_id BIGINT UNSIGNED,
 symbol VARCHAR(8),
 price_cents INT NOT NULL CHECK (price_cents >= 100),
 change_bps INT NOT NULL,
 noise_bps INT NOT NULL DEFAULT 0,
 event_bps INT NOT NULL DEFAULT 0,
 fair_cents INT,
 anchor_cents DECIMAL(16,4),
 transient_bps INT,
 trend_bps DECIMAL(10,4),
 PRIMARY KEY (batch_id, symbol),
 FOREIGN KEY (batch_id) REFERENCES market_batches(id),
 FOREIGN KEY (symbol) REFERENCES companies(symbol)
);

CREATE TABLE IF NOT EXISTS daily_reference ( -- 每天的參考價，漲跌停 ±10% 由此計算
 competition_id INT UNSIGNED,
 symbol VARCHAR(8),
 trade_date DATE,
 ref_cents INT NOT NULL CHECK (ref_cents >= 100),
 PRIMARY KEY (competition_id, symbol, trade_date),
 FOREIGN KEY (competition_id) REFERENCES competitions(id),
 FOREIGN KEY (symbol) REFERENCES companies(symbol)
);

-- ===== 3. 交易：委託 → 成交 → 明細 → 庫存與總帳 =====

CREATE TABLE IF NOT EXISTS trade_instructions ( -- 委託單（委託簿就是 status='pending' 的列）
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 membership_id BIGINT UNSIGNED NOT NULL,
 symbol VARCHAR(8) NOT NULL,
 side ENUM('buy','sell','short','cover') NOT NULL,
 order_type ENUM('market','limit') NOT NULL,
 quantity INT NOT NULL CHECK (quantity > 0),
 filled_quantity INT NOT NULL DEFAULT 0,
 limit_price_cents INT,
 status ENUM('pending','filled','cancelled') NOT NULL DEFAULT 'pending',
 reserved_cash_cents BIGINT NOT NULL DEFAULT 0 CHECK (reserved_cash_cents >= 0),
 idempotency_key VARCHAR(64) NOT NULL,
 request_hash CHAR(64) NOT NULL,
 created_at DATETIME NOT NULL,
 completed_at DATETIME,
 reason VARCHAR(255),
 time_in_force ENUM('ROD','IOC','FOK') NOT NULL DEFAULT 'ROD',
 protect_price_cents INT,
 channel ENUM('web','api'),
 leverage TINYINT UNSIGNED NOT NULL DEFAULT 1 CHECK (leverage IN (1, 2, 3, 5)),
 UNIQUE (membership_id, idempotency_key),
 INDEX book (symbol, status, order_type, side, limit_price_cents, id),
 INDEX (status, created_at),
 INDEX (membership_id, status, symbol),
 FOREIGN KEY (membership_id) REFERENCES memberships(id),
 FOREIGN KEY (symbol) REFERENCES companies(symbol),
 CHECK (filled_quantity BETWEEN 0 AND quantity),
 CHECK ((order_type = 'limit') = (limit_price_cents IS NOT NULL))
);

CREATE TABLE IF NOT EXISTS trade_fills ( -- 成交：一張買單配一張賣單
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 competition_id INT UNSIGNED NOT NULL,
 symbol VARCHAR(8) NOT NULL,
 trade_date DATE NOT NULL,
 batch_id BIGINT UNSIGNED NOT NULL,
 price_cents INT NOT NULL CHECK (price_cents >= 100),
 quantity INT NOT NULL CHECK (quantity > 0),
 buy_instruction_id BIGINT UNSIGNED NOT NULL,
 sell_instruction_id BIGINT UNSIGNED NOT NULL,
 buyer_membership_id BIGINT UNSIGNED NOT NULL,
 seller_membership_id BIGINT UNSIGNED NOT NULL,
 taker_side ENUM('buy','sell') NOT NULL,
 buyer_fee_cents BIGINT NOT NULL,
 seller_fee_cents BIGINT NOT NULL,
 created_at DATETIME(3) NOT NULL,
 INDEX (competition_id, symbol, id),
 INDEX (competition_id, symbol, created_at),
 FOREIGN KEY (competition_id, symbol, trade_date) REFERENCES daily_reference(competition_id, symbol, trade_date),
 FOREIGN KEY (batch_id) REFERENCES market_batches(id),
 FOREIGN KEY (buy_instruction_id) REFERENCES trade_instructions(id),
 FOREIGN KEY (sell_instruction_id) REFERENCES trade_instructions(id),
 FOREIGN KEY (buyer_membership_id) REFERENCES memberships(id),
 FOREIGN KEY (seller_membership_id) REFERENCES memberships(id),
 CHECK (buyer_membership_id <> seller_membership_id),
 CHECK (buyer_fee_cents >= 0 AND seller_fee_cents >= 0)
);

CREATE TABLE IF NOT EXISTS orders ( -- 玩家自己的成交明細（對帳單）
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 membership_id BIGINT UNSIGNED NOT NULL,
 symbol VARCHAR(8) NOT NULL,
 side ENUM('buy','sell','short','cover') NOT NULL,
 quantity INT NOT NULL CHECK (quantity > 0),
 batch_id BIGINT UNSIGNED NOT NULL,
 price_cents INT NOT NULL,
 amount_cents BIGINT NOT NULL,
 fee_cents BIGINT NOT NULL DEFAULT 0 CHECK (fee_cents >= 0),
 created_at DATETIME NOT NULL,
 source ENUM('user','forced_cover') NOT NULL DEFAULT 'user',
 instruction_id BIGINT UNSIGNED,
 fill_id BIGINT UNSIGNED,
 UNIQUE (fill_id, membership_id),
 INDEX (membership_id, created_at),
 INDEX (source, batch_id, symbol),
 INDEX (source, symbol, id),
 FOREIGN KEY (membership_id) REFERENCES memberships(id),
 FOREIGN KEY (symbol) REFERENCES companies(symbol),
 FOREIGN KEY (batch_id) REFERENCES market_batches(id),
 FOREIGN KEY (instruction_id) REFERENCES trade_instructions(id),
 FOREIGN KEY (fill_id) REFERENCES trade_fills(id)
);

CREATE TABLE IF NOT EXISTS positions ( -- 現股庫存；loan_cents 是槓桿借款
 membership_id BIGINT UNSIGNED,
 symbol VARCHAR(8),
 quantity BIGINT NOT NULL CHECK (quantity >= 0),
 cost_basis_cents BIGINT NOT NULL CHECK (cost_basis_cents >= 0),
 loan_cents BIGINT NOT NULL DEFAULT 0 CHECK (loan_cents >= 0),
 panic_until DATETIME, -- 恐慌機器人的拋售期限
 PRIMARY KEY (membership_id, symbol),
 INDEX (loan_cents),
 FOREIGN KEY (membership_id) REFERENCES memberships(id),
 FOREIGN KEY (symbol) REFERENCES companies(symbol)
);

CREATE TABLE IF NOT EXISTS short_positions ( -- 空單：鎖定賣出所得與保證金
 membership_id BIGINT UNSIGNED,
 symbol VARCHAR(8),
 quantity BIGINT NOT NULL DEFAULT 0 CHECK (quantity >= 0),
 proceeds_cents BIGINT NOT NULL DEFAULT 0 CHECK (proceeds_cents >= 0),
 collateral_cents BIGINT NOT NULL DEFAULT 0 CHECK (collateral_cents >= 0),
 risk_error VARCHAR(255),
 leverage TINYINT UNSIGNED NOT NULL DEFAULT 1 CHECK (leverage IN (1, 2, 3, 5)),
 PRIMARY KEY (membership_id, symbol),
 FOREIGN KEY (membership_id) REFERENCES memberships(id),
 FOREIGN KEY (symbol) REFERENCES companies(symbol)
);

CREATE TABLE IF NOT EXISTS admin_grants ( -- 管理員發錢
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 actor_user_id BIGINT UNSIGNED NOT NULL,
 membership_id BIGINT UNSIGNED NOT NULL,
 amount_cents BIGINT NOT NULL CHECK (amount_cents BETWEEN 100 AND 10000000),
 reason VARCHAR(200) NOT NULL,
 idempotency_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 request_hash CHAR(64) NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE (actor_user_id, idempotency_key),
 FOREIGN KEY (actor_user_id) REFERENCES users(id),
 FOREIGN KEY (membership_id) REFERENCES memberships(id)
);

CREATE TABLE IF NOT EXISTS corporate_actions ( -- 合股；last_* 記下單位改變前的最後一筆
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 competition_id INT UNSIGNED NOT NULL,
 symbol VARCHAR(8) NOT NULL,
 ratio INT UNSIGNED NOT NULL CHECK (ratio >= 2),
 price_before_cents INT NOT NULL,
 price_after_cents INT NOT NULL,
 effective_at DATETIME(3) NOT NULL,
 last_fill_id BIGINT UNSIGNED NOT NULL,
 last_order_id BIGINT UNSIGNED NOT NULL,
 cancelled_orders INT UNSIGNED NOT NULL,
 cash_in_lieu_cents BIGINT NOT NULL,
 retired_shares INT UNSIGNED NOT NULL,
 FOREIGN KEY (competition_id) REFERENCES competitions(id),
 FOREIGN KEY (symbol) REFERENCES companies(symbol),
 CHECK (price_after_cents = price_before_cents * ratio)
);

CREATE TABLE IF NOT EXISTS corporate_action_entries ( -- 合股前後每個帳戶的持股
 action_id INT UNSIGNED,
 membership_id BIGINT UNSIGNED,
 long_before BIGINT NOT NULL,
 long_after BIGINT NOT NULL,
 short_before BIGINT NOT NULL,
 short_after BIGINT NOT NULL,
 cost_before_cents BIGINT NOT NULL,
 cost_after_cents BIGINT NOT NULL,
 cash_cents BIGINT NOT NULL,
 PRIMARY KEY (action_id, membership_id),
 FOREIGN KEY (action_id) REFERENCES corporate_actions(id),
 FOREIGN KEY (membership_id) REFERENCES memberships(id),
 CHECK (long_after BETWEEN 0 AND long_before AND short_after BETWEEN 0 AND short_before)
);

CREATE TABLE IF NOT EXISTS cash_ledger ( -- 現金總帳：每一筆現金變動與變動後餘額
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 membership_id BIGINT UNSIGNED NOT NULL,
 entry_type ENUM('initial','trade','admin_grant','corporate_action') NOT NULL DEFAULT 'trade',
 delta_cents BIGINT NOT NULL,
 balance_after_cents BIGINT NOT NULL,
 order_id BIGINT UNSIGNED UNIQUE,
 grant_id BIGINT UNSIGNED UNIQUE,
 corporate_action_id INT UNSIGNED,
 FOREIGN KEY (membership_id) REFERENCES memberships(id),
 FOREIGN KEY (order_id) REFERENCES orders(id),
 FOREIGN KEY (grant_id) REFERENCES admin_grants(id),
 FOREIGN KEY (corporate_action_id) REFERENCES corporate_actions(id)
);

-- ===== 4. 市場消息與 AI 接入 =====

CREATE TABLE IF NOT EXISTS api_keys (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 user_id BIGINT UNSIGNED NOT NULL,
 token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
 label VARCHAR(60) NOT NULL,
 scope ENUM('read','trade','market_events') NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 last_used_at DATETIME,
 revoked_at DATETIME,
 rate_window_at DATETIME,
 rate_count INT UNSIGNED NOT NULL DEFAULT 0,
 FOREIGN KEY (user_id) REFERENCES users(id)
);

CREATE TABLE IF NOT EXISTS game_events ( -- 市場消息；actor_user_id 有值代表管理員發布
 id CHAR(36) PRIMARY KEY,
 competition_id INT UNSIGNED NOT NULL,
 payload JSON NOT NULL,
 active_at DATETIME NOT NULL,
 expires_at DATETIME NOT NULL,
 created_at DATETIME NOT NULL,
 actor_user_id BIGINT UNSIGNED,
 api_key_id BIGINT UNSIGNED,
 idempotency_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin,
 request_hash CHAR(64),
 reason VARCHAR(300),
 cancelled_at DATETIME,
 cancelled_by_user_id BIGINT UNSIGNED,
 cancel_reason VARCHAR(300),
 UNIQUE (actor_user_id, idempotency_key),
 INDEX (competition_id, active_at),
 FOREIGN KEY (competition_id) REFERENCES competitions(id),
 FOREIGN KEY (actor_user_id) REFERENCES users(id),
 FOREIGN KEY (api_key_id) REFERENCES api_keys(id),
 FOREIGN KEY (cancelled_by_user_id) REFERENCES users(id)
);

CREATE TABLE IF NOT EXISTS event_impacts ( -- 一則消息對每家公司的影響
 event_id CHAR(36),
 symbol VARCHAR(8),
 impact_bps INT NOT NULL,
 PRIMARY KEY (event_id, symbol),
 FOREIGN KEY (event_id) REFERENCES game_events(id),
 FOREIGN KEY (symbol) REFERENCES companies(symbol)
);

CREATE TABLE IF NOT EXISTS oauth_store ( -- AI 工具的登記資料與一次性授權碼
 id CHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 kind ENUM('client','code') NOT NULL,
 client_id CHAR(32),
 user_id BIGINT UNSIGNED,
 api_key_id BIGINT UNSIGNED,
 source VARCHAR(64),
 payload JSON NOT NULL,
 expires_at DATETIME,
 used_at DATETIME,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 INDEX (kind, source, created_at),
 FOREIGN KEY (user_id) REFERENCES users(id),
 FOREIGN KEY (api_key_id) REFERENCES api_keys(id)
);

-- ===== 5. 一局制、走勢圖與資料倉儲 =====

CREATE TABLE IF NOT EXISTS game_rounds ( -- 課堂的一局；is_final=1 是競賽結束的總排名
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 started_by BIGINT UNSIGNED,
 starts_at DATETIME NOT NULL,
 ends_at DATETIME NOT NULL,
 settled_at DATETIME,
 manual_end BOOLEAN NOT NULL DEFAULT 0,
 is_final BOOLEAN NOT NULL DEFAULT 0,
 first_order_id BIGINT UNSIGNED NOT NULL,
 FOREIGN KEY (started_by) REFERENCES users(id),
 CHECK (ends_at > starts_at)
);

CREATE TABLE IF NOT EXISTS round_entries ( -- 每位玩家在一局的起始資產與名次
 round_id INT UNSIGNED,
 membership_id BIGINT UNSIGNED,
 start_equity_cents BIGINT NOT NULL CHECK (start_equity_cents > 0),
 start_grants_cents BIGINT NOT NULL DEFAULT 0,
 profit_cents BIGINT,
 final_rank INT UNSIGNED,
 PRIMARY KEY (round_id, membership_id),
 FOREIGN KEY (round_id) REFERENCES game_rounds(id) ON DELETE CASCADE,
 FOREIGN KEY (membership_id) REFERENCES memberships(id)
);

CREATE TABLE IF NOT EXISTS equity_points ( -- 總資產走勢線
 membership_id BIGINT UNSIGNED,
 at DATETIME,
 equity_cents BIGINT NOT NULL,
 PRIMARY KEY (membership_id, at),
 INDEX (at),
 FOREIGN KEY (membership_id) REFERENCES memberships(id)
);

CREATE TABLE IF NOT EXISTS price_bars ( -- 一分鐘 K 線與成交量，由觸發器維護
 competition_id INT UNSIGNED,
 symbol VARCHAR(8),
 bucket_at DATETIME,
 open_cents INT NOT NULL,
 high_cents INT NOT NULL,
 low_cents INT NOT NULL,
 close_cents INT NOT NULL,
 n SMALLINT UNSIGNED NOT NULL, -- 報價筆數，一分鐘滿 12 筆
 first_at DATETIME NOT NULL,
 last_at DATETIME NOT NULL,
 gap_inside BOOLEAN NOT NULL DEFAULT 0, -- 這一分鐘裡有兩筆相鄰報價隔超過 5 秒
 volume BIGINT NOT NULL DEFAULT 0,
 fills INT NOT NULL DEFAULT 0,
 PRIMARY KEY (competition_id, symbol, bucket_at),
 INDEX (competition_id, bucket_at),
 FOREIGN KEY (competition_id) REFERENCES competitions(id),
 FOREIGN KEY (symbol) REFERENCES companies(symbol),
 CHECK (low_cents <= LEAST(open_cents, close_cents) AND high_cents >= GREATEST(open_cents, close_cents))
);

CREATE TABLE IF NOT EXISTS price_bars_1h ( -- 一小時 K 線，由同一小時的一分鐘 K 線彙總；看一個月以上的走勢讀這張
 competition_id INT UNSIGNED,
 symbol VARCHAR(8),
 bucket_at DATETIME,
 open_cents INT NOT NULL,
 high_cents INT NOT NULL,
 low_cents INT NOT NULL,
 close_cents INT NOT NULL,
 n SMALLINT UNSIGNED NOT NULL, -- 報價筆數，一小時滿 720 筆
 first_at DATETIME NOT NULL,
 last_at DATETIME NOT NULL,
 gap_inside BOOLEAN NOT NULL DEFAULT 0, -- 這一小時裡有兩筆相鄰報價隔超過 5 秒
 volume BIGINT NOT NULL DEFAULT 0,
 fills INT NOT NULL DEFAULT 0,
 PRIMARY KEY (competition_id, symbol, bucket_at),
 INDEX (competition_id, bucket_at),
 FOREIGN KEY (competition_id) REFERENCES competitions(id),
 FOREIGN KEY (symbol) REFERENCES companies(symbol),
 CHECK (low_cents <= LEAST(open_cents, close_cents) AND high_cents >= GREATEST(open_cents, close_cents))
);

CREATE TABLE IF NOT EXISTS fact_trading_daily ( -- 星狀綱要的事實表，由觸發器維護
 competition_id INT UNSIGNED,
 trade_date DATE,
 symbol VARCHAR(8),
 side ENUM('buy','sell'),
 trader_type ENUM('player','agent','bot'),
 fills INT NOT NULL,
 quantity BIGINT NOT NULL,
 turnover_cents BIGINT NOT NULL,
 fee_cents BIGINT NOT NULL,
 PRIMARY KEY (competition_id, trade_date, symbol, side, trader_type),
 FOREIGN KEY (competition_id) REFERENCES competitions(id),
 FOREIGN KEY (symbol) REFERENCES companies(symbol)
);

-- ===== 6. 紀錄 =====

CREATE TABLE IF NOT EXISTS audit_log ( -- 登入、AI 呼叫、權限與時鐘變更
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 category ENUM('login','agent','role','clock') NOT NULL,
 user_id BIGINT UNSIGNED NOT NULL,
 api_key_id BIGINT UNSIGNED,
 order_id BIGINT UNSIGNED,
 meta JSON NOT NULL,
 created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
 INDEX (category, created_at),
 INDEX (user_id, category, id),
 FOREIGN KEY (user_id) REFERENCES users(id),
 FOREIGN KEY (api_key_id) REFERENCES api_keys(id),
 FOREIGN KEY (order_id) REFERENCES orders(id)
);
