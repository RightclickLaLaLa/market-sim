CREATE TABLE IF NOT EXISTS trade_instructions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 membership_id BIGINT UNSIGNED NOT NULL, symbol VARCHAR(8) NOT NULL,
 side ENUM('buy','sell','short','cover') NOT NULL, order_type ENUM('market','limit') NOT NULL,
 quantity INT NOT NULL, limit_price_cents INT NULL,
 status ENUM('pending','filled','cancelled') NOT NULL DEFAULT 'pending',
 reserved_cash_cents BIGINT NOT NULL DEFAULT 0,
 idempotency_key VARCHAR(64) NOT NULL, request_hash CHAR(64) NOT NULL,
 created_at DATETIME NOT NULL, completed_at DATETIME NULL, reason VARCHAR(255) NULL,
 order_id BIGINT UNSIGNED NULL UNIQUE,
 UNIQUE(membership_id,idempotency_key), INDEX(status,created_at,id), INDEX(membership_id,status,symbol),
 FOREIGN KEY(membership_id) REFERENCES memberships(id), FOREIGN KEY(symbol) REFERENCES companies(symbol),
 FOREIGN KEY(order_id) REFERENCES orders(id), CHECK(quantity>0), CHECK(reserved_cash_cents>=0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS short_positions (
 membership_id BIGINT UNSIGNED NOT NULL, symbol VARCHAR(8) NOT NULL,
 quantity BIGINT NOT NULL DEFAULT 0, proceeds_cents BIGINT NOT NULL DEFAULT 0,
 collateral_cents BIGINT NOT NULL DEFAULT 0, risk_error VARCHAR(255) NULL,
 PRIMARY KEY(membership_id,symbol), FOREIGN KEY(membership_id) REFERENCES memberships(id),
 FOREIGN KEY(symbol) REFERENCES companies(symbol),
 CHECK(quantity>=0), CHECK(proceeds_cents>=0), CHECK(collateral_cents>=0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
