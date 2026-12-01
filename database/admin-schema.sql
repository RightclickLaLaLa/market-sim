CREATE TABLE IF NOT EXISTS admin_grants (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 actor_user_id BIGINT UNSIGNED NOT NULL, membership_id BIGINT UNSIGNED NOT NULL,
 amount_cents BIGINT NOT NULL CHECK(amount_cents BETWEEN 100 AND 10000000),
 reason VARCHAR(200) NOT NULL, idempotency_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 request_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE(actor_user_id,idempotency_key), INDEX(membership_id,created_at),
 FOREIGN KEY(actor_user_id) REFERENCES users(id), FOREIGN KEY(membership_id) REFERENCES memberships(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS admin_role_audit (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id BIGINT UNSIGNED NOT NULL,
 previous_role ENUM('player','admin') NOT NULL, new_role ENUM('player','admin') NOT NULL,
 source VARCHAR(16) NOT NULL DEFAULT 'local_cli', created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
