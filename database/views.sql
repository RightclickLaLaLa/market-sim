-- 4 個檢視表：常用的查詢寫一次，到處共用。

CREATE OR REPLACE VIEW v_latest_quotes AS -- 最新一批報價
SELECT b.competition_id, p.symbol, c.name, c.sector, p.price_cents, p.fair_cents, p.batch_id, b.slot_at
FROM prices p JOIN market_batches b ON b.id = p.batch_id JOIN companies c ON c.symbol = p.symbol
WHERE p.batch_id = (SELECT x.id FROM market_batches x WHERE x.competition_id = 1 ORDER BY x.slot_at DESC LIMIT 1);

CREATE OR REPLACE VIEW v_account_equity AS -- 每個帳戶的總資產 = 現金 + 持股 − 借款 + 空單鎖定款 − 空單負債
SELECT a.*, cash_cents + holdings_value_cents - margin_loan_cents + short_locked_cents - short_liability_cents AS equity_cents
FROM (SELECT m.id AS membership_id, m.competition_id, m.user_id, u.name, u.username, u.is_demo, u.bot_kind, m.cash_cents, m.initial_cash_cents,
             COALESCE(g.total, 0) AS grants_cents, COALESCE(h.value, 0) AS holdings_value_cents, COALESCE(h.loan, 0) AS margin_loan_cents,
             COALESCE(s.locked, 0) AS short_locked_cents, COALESCE(s.liability, 0) AS short_liability_cents
      FROM memberships m JOIN users u ON u.id = m.user_id
      LEFT JOIN (SELECT membership_id, SUM(amount_cents) AS total FROM admin_grants GROUP BY membership_id) g ON g.membership_id = m.id
      LEFT JOIN (SELECT membership_id, SUM(quantity * price_cents) AS value, SUM(loan_cents) AS loan FROM positions JOIN v_latest_quotes USING (symbol) GROUP BY membership_id) h ON h.membership_id = m.id
      LEFT JOIN (SELECT membership_id, SUM(collateral_cents + proceeds_cents) AS locked, SUM(quantity * price_cents) AS liability FROM short_positions JOIN v_latest_quotes USING (symbol) WHERE quantity > 0 GROUP BY membership_id) s ON s.membership_id = m.id) a;

CREATE OR REPLACE VIEW v_public_tape AS -- 公開成交紀錄，附買賣雙方名字
SELECT f.id, f.competition_id, f.symbol, f.price_cents, f.quantity, f.taker_side, f.created_at, b.name AS buyer, b.role = 'bot' AS buyer_is_bot, s.name AS seller, s.role = 'bot' AS seller_is_bot
FROM trade_fills f JOIN memberships mb ON mb.id = f.buyer_membership_id JOIN users b ON b.id = mb.user_id
JOIN memberships ms ON ms.id = f.seller_membership_id JOIN users s ON s.id = ms.user_id;

CREATE OR REPLACE VIEW v_player_statement AS -- 玩家對帳單（下載 CSV 用）
SELECT o.id, m.competition_id, m.user_id, o.created_at, o.symbol, c.name AS company_name, o.side, o.quantity, o.price_cents, o.amount_cents, o.fee_cents, l.delta_cents AS cash_change_cents, o.instruction_id, o.source
FROM orders o JOIN memberships m ON m.id = o.membership_id JOIN companies c ON c.symbol = o.symbol LEFT JOIN cash_ledger l ON l.order_id = o.id;
