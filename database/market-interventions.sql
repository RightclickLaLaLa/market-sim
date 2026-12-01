CREATE TABLE IF NOT EXISTS market_interventions (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 competition_id INT UNSIGNED NOT NULL,
 actor_user_id BIGINT UNSIGNED NOT NULL,
 api_key_id BIGINT UNSIGNED NOT NULL,
 event_id CHAR(36) NOT NULL UNIQUE,
 idempotency_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 request_hash CHAR(64) NOT NULL,
 reason VARCHAR(300) NOT NULL,
 created_at DATETIME NOT NULL,
 cancelled_at DATETIME NULL,
 cancelled_by_user_id BIGINT UNSIGNED NULL,
 cancel_reason VARCHAR(300) NULL,
 UNIQUE KEY actor_idempotency(actor_user_id,idempotency_key), INDEX(api_key_id), INDEX(competition_id,created_at), INDEX(actor_user_id,created_at),
 FOREIGN KEY(competition_id) REFERENCES competitions(id),
 FOREIGN KEY(actor_user_id) REFERENCES users(id), FOREIGN KEY(api_key_id) REFERENCES api_keys(id),
 FOREIGN KEY(event_id) REFERENCES game_events(id), FOREIGN KEY(cancelled_by_user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
