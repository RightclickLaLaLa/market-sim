CREATE TABLE IF NOT EXISTS users (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(40) NOT NULL,
 username VARCHAR(40) NULL UNIQUE, email VARCHAR(190) NULL UNIQUE, password_hash VARCHAR(255) NOT NULL,
 role ENUM('player','admin') NOT NULL DEFAULT 'player',
 is_demo BOOLEAN NOT NULL DEFAULT 0, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS auth_limits (
 key_hash CHAR(64) PRIMARY KEY, window_started_at DATETIME NOT NULL,
 attempt_count INT NOT NULL, last_attempt_at DATETIME NOT NULL,
 INDEX(last_attempt_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS competitions (
 id INT UNSIGNED PRIMARY KEY, name VARCHAR(100) NOT NULL,
 starts_at DATETIME NOT NULL, ends_at DATETIME NULL,
 status ENUM('active','closed') NOT NULL, initial_cash_cents BIGINT NOT NULL,
 last_tick_at DATETIME NOT NULL, next_tick_at DATETIME NOT NULL, next_event_at DATETIME NOT NULL,
 worker_heartbeat_at DATETIME NULL, CHECK(ends_at>starts_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS companies (
 symbol VARCHAR(8) PRIMARY KEY, name VARCHAR(40) NOT NULL, sector_code VARCHAR(20) NOT NULL,
 sector VARCHAR(20) NOT NULL, initial_price_cents INT NOT NULL CHECK(initial_price_cents>=100)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS memberships (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, competition_id INT UNSIGNED NOT NULL,
 user_id BIGINT UNSIGNED NOT NULL, cash_cents BIGINT NOT NULL CHECK(cash_cents>=0),
 initial_cash_cents BIGINT NOT NULL DEFAULT 10000000,
 UNIQUE(competition_id,user_id), FOREIGN KEY(competition_id) REFERENCES competitions(id), FOREIGN KEY(user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS market_batches (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, competition_id INT UNSIGNED NOT NULL, slot_at DATETIME NOT NULL,
 UNIQUE(competition_id,slot_at), FOREIGN KEY(competition_id) REFERENCES competitions(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS prices (
 batch_id BIGINT UNSIGNED NOT NULL, symbol VARCHAR(8) NOT NULL,
 price_cents INT NOT NULL CHECK(price_cents>=100), change_bps INT NOT NULL,
 noise_bps INT NOT NULL DEFAULT 0, event_bps INT NOT NULL DEFAULT 0,
 PRIMARY KEY(batch_id,symbol), FOREIGN KEY(batch_id) REFERENCES market_batches(id), FOREIGN KEY(symbol) REFERENCES companies(symbol)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS game_events (
 id CHAR(36) PRIMARY KEY, competition_id INT UNSIGNED NOT NULL,
 payload JSON NOT NULL, active_at DATETIME NOT NULL, expires_at DATETIME NOT NULL,
 generation_slot DATETIME NOT NULL, UNIQUE(competition_id,generation_slot),
 INDEX(competition_id,active_at,expires_at), FOREIGN KEY(competition_id) REFERENCES competitions(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS event_impacts (
 event_id CHAR(36) NOT NULL, symbol VARCHAR(8) NOT NULL, impact_bps INT NOT NULL,
 PRIMARY KEY(event_id,symbol), FOREIGN KEY(event_id) REFERENCES game_events(id), FOREIGN KEY(symbol) REFERENCES companies(symbol)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS positions (
 membership_id BIGINT UNSIGNED NOT NULL, symbol VARCHAR(8) NOT NULL,
 quantity BIGINT NOT NULL CHECK(quantity>=0), cost_basis_cents BIGINT NOT NULL CHECK(cost_basis_cents>=0),
 PRIMARY KEY(membership_id,symbol), FOREIGN KEY(membership_id) REFERENCES memberships(id), FOREIGN KEY(symbol) REFERENCES companies(symbol)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS orders (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, membership_id BIGINT UNSIGNED NOT NULL,
 symbol VARCHAR(8) NOT NULL, side ENUM('buy','sell') NOT NULL, quantity INT NOT NULL CHECK(quantity>0),
 batch_id BIGINT UNSIGNED NOT NULL, price_cents INT NOT NULL, amount_cents BIGINT NOT NULL,
 idempotency_key VARCHAR(64) NOT NULL, request_hash CHAR(64) NOT NULL, created_at DATETIME NOT NULL,
 UNIQUE(membership_id,idempotency_key), INDEX(membership_id,created_at,id),
 FOREIGN KEY(membership_id) REFERENCES memberships(id), FOREIGN KEY(symbol) REFERENCES companies(symbol), FOREIGN KEY(batch_id) REFERENCES market_batches(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS cash_ledger (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, membership_id BIGINT UNSIGNED NOT NULL,
 order_id BIGINT UNSIGNED NULL UNIQUE, delta_cents BIGINT NOT NULL, balance_after_cents BIGINT NOT NULL,
 grant_id BIGINT UNSIGNED NULL UNIQUE, entry_type ENUM('initial','trade','admin_grant') NOT NULL DEFAULT 'trade',
 FOREIGN KEY(membership_id) REFERENCES memberships(id), FOREIGN KEY(order_id) REFERENCES orders(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS final_results (
 membership_id BIGINT UNSIGNED PRIMARY KEY, batch_id BIGINT UNSIGNED NOT NULL,
 cash_cents BIGINT NOT NULL, holdings_value_cents BIGINT NOT NULL, equity_cents BIGINT NOT NULL, final_rank INT NOT NULL,
 FOREIGN KEY(membership_id) REFERENCES memberships(id), FOREIGN KEY(batch_id) REFERENCES market_batches(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
