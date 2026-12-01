CREATE TABLE IF NOT EXISTS company_relationships (
 company_symbol VARCHAR(8) NOT NULL,
 rival_symbol VARCHAR(8) NOT NULL,
 ratio_bps INT NOT NULL DEFAULT 5000,
 PRIMARY KEY(company_symbol,rival_symbol),
 FOREIGN KEY(company_symbol) REFERENCES companies(symbol),
 FOREIGN KEY(rival_symbol) REFERENCES companies(symbol),
 CHECK(company_symbol<>rival_symbol),
 CHECK(ratio_bps>0 AND ratio_bps<=10000)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
