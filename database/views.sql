-- Market-Sim 4 個核心 SQL 檢視表（所有查詢模組共用單一真相來源）

CREATE OR REPLACE VIEW v_latest_quotes AS
SELECT b.competition_id, p.symbol, c.name, c.sector, p.price_cents, p.fair_cents, p.batch_id, b.slot_at
FROM prices p
JOIN market_batches b ON b.id = p.batch_id
JOIN companies c ON c.symbol = p.symbol
WHERE p.batch_id = (SELECT x.id FROM market_batches x WHERE x.competition_id = 1 ORDER BY x.slot_at DESC LIMIT 1);

CREATE OR REPLACE VIEW v_account_equity AS
SELECT m.id AS membership_id, m.competition_id, m.user_id, u.name, u.username, u.is_demo, u.bot_kind,
       m.cash_cents, m.initial_cash_cents,
       COALESCE(g.total, 0) AS grants_cents,
       COALESCE(h.value, 0) AS holdings_value_cents,
       COALESCE(h.loan, 0) AS margin_loan_cents,
       COALESCE(s.locked, 0) AS short_locked_cents,
       COALESCE(s.liability, 0) AS short_liability_cents,
       m.cash_cents + COALESCE(h.value, 0) - COALESCE(h.loan, 0) + COALESCE(s.locked, 0) - COALESCE(s.liability, 0) AS equity_cents
FROM memberships m
JOIN users u ON u.id = m.user_id
LEFT JOIN (SELECT membership_id, SUM(amount_cents) AS total FROM admin_grants GROUP BY membership_id) g ON g.membership_id = m.id
LEFT JOIN (SELECT p.membership_id, SUM(p.quantity * q.price_cents) AS value, SUM(p.loan_cents) AS loan
           FROM positions p JOIN v_latest_quotes q ON q.symbol = p.symbol GROUP BY p.membership_id) h ON h.membership_id = m.id
LEFT JOIN (SELECT s.membership_id, SUM(s.collateral_cents + s.proceeds_cents) AS locked, SUM(s.quantity * q.price_cents) AS liability
           FROM short_positions s JOIN v_latest_quotes q ON q.symbol = s.symbol WHERE s.quantity > 0 GROUP BY s.membership_id) s ON s.membership_id = m.id;

CREATE OR REPLACE VIEW v_public_tape AS
SELECT f.id, f.competition_id, f.symbol, f.price_cents, f.quantity, f.taker_side, f.created_at,
       ub.name AS buyer, ub.role = 'bot' AS buyer_is_bot,
       us.name AS seller, us.role = 'bot' AS seller_is_bot
FROM trade_fills f
JOIN memberships mb ON mb.id = f.buyer_membership_id JOIN users ub ON ub.id = mb.user_id
JOIN memberships ms ON ms.id = f.seller_membership_id JOIN users us ON us.id = ms.user_id;

CREATE OR REPLACE VIEW v_player_statement AS
SELECT o.id, m.competition_id, m.user_id, o.created_at, o.symbol, c.name AS company_name, o.side, o.quantity,
       o.price_cents, o.amount_cents, o.fee_cents, l.delta_cents AS cash_change_cents, o.instruction_id, o.source
FROM orders o
JOIN memberships m ON m.id = o.membership_id
JOIN companies c ON c.symbol = o.symbol
LEFT JOIN cash_ledger l ON l.order_id = o.id;
