-- Company fundamentals (2026-12-08): what each fictional company does and how it earns. Amounts are in cents of NT$.
-- Filled from config/market.php by CompanyFundamentals::sync; nothing here moves the price.
CREATE TABLE IF NOT EXISTS company_details (
 symbol VARCHAR(8) PRIMARY KEY, tagline VARCHAR(120) NOT NULL, founded_year SMALLINT UNSIGNED NOT NULL, city VARCHAR(20) NOT NULL, employees INT UNSIGNED NOT NULL,
 FOREIGN KEY(symbol) REFERENCES companies(symbol)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
--;;
CREATE TABLE IF NOT EXISTS company_products (
 symbol VARCHAR(8) NOT NULL, name VARCHAR(40) NOT NULL, revenue_pct TINYINT UNSIGNED NOT NULL,
 PRIMARY KEY(symbol,name), FOREIGN KEY(symbol) REFERENCES companies(symbol), CHECK(revenue_pct BETWEEN 1 AND 100)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
--;;
CREATE TABLE IF NOT EXISTS company_financials (
 symbol VARCHAR(8) NOT NULL, fiscal_year SMALLINT UNSIGNED NOT NULL, fiscal_quarter TINYINT UNSIGNED NOT NULL,
 revenue_cents BIGINT NOT NULL, gross_profit_cents BIGINT NULL COMMENT 'NULL for banks and insurers', operating_income_cents BIGINT NOT NULL, net_income_cents BIGINT NOT NULL,
 assets_cents BIGINT NOT NULL, liabilities_cents BIGINT NOT NULL, cash_cents BIGINT NOT NULL, operating_cash_flow_cents BIGINT NOT NULL,
 PRIMARY KEY(symbol,fiscal_year,fiscal_quarter), FOREIGN KEY(symbol) REFERENCES companies(symbol),
 CHECK(fiscal_quarter BETWEEN 1 AND 4), CHECK(revenue_cents>0), CHECK(cash_cents<=assets_cents)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
--;;
CREATE TABLE IF NOT EXISTS company_dividends (
 symbol VARCHAR(8) NOT NULL, fiscal_year SMALLINT UNSIGNED NOT NULL, total_cents BIGINT NOT NULL COMMENT 'whole company; per share = total / shares_outstanding',
 PRIMARY KEY(symbol,fiscal_year), FOREIGN KEY(symbol) REFERENCES companies(symbol), CHECK(total_cents>=0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
--;;
-- Quarters with growth against the same quarter a year earlier and the totals of the last four quarters.
CREATE OR REPLACE VIEW v_company_financials AS
SELECT f.*, f.assets_cents-f.liabilities_cents AS equity_cents,
       ROUND(100*(f.revenue_cents/LAG(f.revenue_cents,4) OVER w-1),1) AS revenue_yoy_pct,
       SUM(f.revenue_cents) OVER (w ROWS 3 PRECEDING) AS revenue_4q_cents,
       SUM(f.net_income_cents) OVER (w ROWS 3 PRECEDING) AS net_income_4q_cents,
       COUNT(*) OVER (w ROWS 3 PRECEDING) AS quarters_counted
FROM company_financials f
WINDOW w AS (PARTITION BY f.symbol ORDER BY f.fiscal_year,f.fiscal_quarter);
