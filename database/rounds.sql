-- Rounds (2026-12-08): a few minutes in which everyone starts at 0% and the best return wins. Times are wall-clock UTC.
CREATE TABLE IF NOT EXISTS game_rounds (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, started_by BIGINT UNSIGNED NULL,
 starts_at DATETIME NOT NULL, ends_at DATETIME NOT NULL, settled_at DATETIME NULL COMMENT 'when the final ranks were written',
 manual_end TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1: ends when admin clicks stop',
 first_order_id BIGINT UNSIGNED NOT NULL COMMENT 'orders with a higher id were made during the round',
 KEY(starts_at), KEY(ends_at), FOREIGN KEY(started_by) REFERENCES users(id) ON DELETE SET NULL,
 CHECK(ends_at>starts_at), CHECK(manual_end IN (0,1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
--;;
CREATE TABLE IF NOT EXISTS round_entries (
 round_id INT UNSIGNED NOT NULL, membership_id BIGINT UNSIGNED NOT NULL,
 start_equity_cents BIGINT NOT NULL, start_grants_cents BIGINT NOT NULL COMMENT 'later grants are not profit',
 profit_cents BIGINT NULL, final_rank INT UNSIGNED NULL COMMENT 'NULL: did not take part',
 PRIMARY KEY(round_id,membership_id), KEY(round_id,final_rank),
 FOREIGN KEY(round_id) REFERENCES game_rounds(id) ON DELETE CASCADE, FOREIGN KEY(membership_id) REFERENCES memberships(id) ON DELETE CASCADE, CHECK(start_equity_cents>0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
--;;
-- A player's total over time, for the line in their account. Market time (UTC).
CREATE TABLE IF NOT EXISTS equity_points (
 membership_id BIGINT UNSIGNED NOT NULL, at DATETIME NOT NULL, equity_cents BIGINT NOT NULL,
 PRIMARY KEY(membership_id,at), KEY(at), FOREIGN KEY(membership_id) REFERENCES memberships(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
