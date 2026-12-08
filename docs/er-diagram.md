# ER 圖（由 bin/er-diagram.php 依實際資料庫產生）

資料庫 `market_sim_test`：27 張表、57 個外鍵。PK＝主鍵、FK＝外鍵、UK＝唯一鍵。

```mermaid
erDiagram
    users ||--o{ admin_grants : "actor_user_id"
    memberships ||--o{ admin_grants : "membership_id"
    users ||--o{ api_keys : "user_id"
    users ||--o{ audit_log : "user_id"
    api_keys |o--o{ audit_log : "api_key_id"
    orders |o--o{ audit_log : "order_id"
    memberships ||--o{ cash_ledger : "membership_id"
    orders |o--o| cash_ledger : "order_id"
    admin_grants |o--o| cash_ledger : "grant_id"
    corporate_actions |o--o{ cash_ledger : "corporate_action_id"
    companies |o--o{ companies : "rival_symbol"
    corporate_actions ||--o{ corporate_action_entries : "action_id"
    memberships ||--o{ corporate_action_entries : "membership_id"
    competitions ||--o{ corporate_actions : "competition_id"
    companies ||--o{ corporate_actions : "symbol"
    competitions ||--o{ daily_reference : "competition_id"
    companies ||--o{ daily_reference : "symbol"
    memberships ||--o{ equity_points : "membership_id"
    game_events ||--o{ event_impacts : "event_id"
    companies ||--o{ event_impacts : "symbol"
    competitions ||--o{ fact_trading_daily : "competition_id"
    companies ||--o{ fact_trading_daily : "symbol"
    competitions ||--o{ game_events : "competition_id"
    users |o--o{ game_events : "actor_user_id"
    api_keys |o--o{ game_events : "api_key_id"
    users |o--o{ game_events : "cancelled_by_user_id"
    users |o--o{ game_rounds : "started_by"
    competitions ||--o{ market_batches : "competition_id"
    competitions ||--o{ memberships : "competition_id"
    users ||--o{ memberships : "user_id"
    users |o--o{ oauth_store : "user_id"
    api_keys |o--o{ oauth_store : "api_key_id"
    memberships ||--o{ orders : "membership_id"
    companies ||--o{ orders : "symbol"
    market_batches ||--o{ orders : "batch_id"
    trade_instructions |o--o{ orders : "instruction_id"
    trade_fills |o--o{ orders : "fill_id"
    memberships ||--o{ positions : "membership_id"
    companies ||--o{ positions : "symbol"
    competitions ||--o{ price_bars : "competition_id"
    companies ||--o{ price_bars : "symbol"
    competitions ||--o{ price_bars_1h : "competition_id"
    companies ||--o{ price_bars_1h : "symbol"
    market_batches ||--o{ prices : "batch_id"
    companies ||--o{ prices : "symbol"
    game_rounds ||--o{ round_entries : "round_id"
    memberships ||--o{ round_entries : "membership_id"
    memberships ||--o{ short_positions : "membership_id"
    companies ||--o{ short_positions : "symbol"
    daily_reference ||--o{ trade_fills : "competition_id,symbol,trade_date"
    market_batches ||--o{ trade_fills : "batch_id"
    trade_instructions ||--o{ trade_fills : "buy_instruction_id"
    trade_instructions ||--o{ trade_fills : "sell_instruction_id"
    memberships ||--o{ trade_fills : "buyer_membership_id"
    memberships ||--o{ trade_fills : "seller_membership_id"
    memberships ||--o{ trade_instructions : "membership_id"
    companies ||--o{ trade_instructions : "symbol"
    admin_grants {
        bigint id PK
        bigint actor_user_id FK
        bigint membership_id FK
        bigint amount_cents
        varchar reason
        varchar idempotency_key
        char request_hash
        datetime created_at
    }
    api_keys {
        bigint id PK
        bigint user_id FK
        char token_hash UK
        varchar label
        enum scope
        datetime created_at
        datetime last_used_at
        datetime revoked_at
        datetime rate_window_at
        int rate_count
    }
    audit_log {
        bigint id PK
        enum category
        bigint user_id FK
        bigint api_key_id FK
        bigint order_id FK
        json meta
        datetime created_at
    }
    cash_ledger {
        bigint id PK
        bigint membership_id FK
        enum entry_type
        bigint delta_cents
        bigint balance_after_cents
        bigint order_id FK,UK
        bigint grant_id FK,UK
        int corporate_action_id FK
    }
    companies {
        varchar symbol PK
        varchar name
        varchar sector_code
        varchar sector
        int initial_price_cents
        decimal long_run_cents
        bigint shares_outstanding
        smallint volatility_pct
        varchar rival_symbol FK
        int rival_ratio_bps
        json profile_json
    }
    competitions {
        int id PK
        varchar name
        datetime starts_at
        datetime ends_at
        enum status
        bigint initial_cash_cents
        datetime last_tick_at
        datetime next_tick_at
        datetime next_event_at
        datetime worker_heartbeat_at
        smallint clock_rate
        datetime clock_real_at
        datetime clock_sim_at
        datetime lively_until
    }
    corporate_action_entries {
        int action_id PK,FK
        bigint membership_id PK,FK
        bigint long_before
        bigint long_after
        bigint short_before
        bigint short_after
        bigint cost_before_cents
        bigint cost_after_cents
        bigint cash_cents
    }
    corporate_actions {
        int id PK
        int competition_id FK
        varchar symbol FK
        int ratio
        int price_before_cents
        int price_after_cents
        datetime effective_at
        bigint last_fill_id
        bigint last_order_id
        int cancelled_orders
        bigint cash_in_lieu_cents
        int retired_shares
    }
    daily_reference {
        int competition_id PK,FK
        varchar symbol PK,FK
        date trade_date PK
        int ref_cents
    }
    equity_points {
        bigint membership_id PK,FK
        datetime at PK
        bigint equity_cents
    }
    event_impacts {
        char event_id PK,FK
        varchar symbol PK,FK
        int impact_bps
    }
    fact_trading_daily {
        int competition_id PK,FK
        date trade_date PK
        varchar symbol PK,FK
        enum side PK
        enum trader_type PK
        int fills
        bigint quantity
        bigint turnover_cents
        bigint fee_cents
    }
    game_events {
        char id PK
        int competition_id FK
        json payload
        datetime active_at
        datetime expires_at
        datetime created_at
        bigint actor_user_id FK
        bigint api_key_id FK
        varchar idempotency_key
        char request_hash
        varchar reason
        datetime cancelled_at
        bigint cancelled_by_user_id FK
        varchar cancel_reason
    }
    game_rounds {
        int id PK
        bigint started_by FK
        datetime starts_at
        datetime ends_at
        datetime settled_at
        tinyint manual_end
        tinyint is_final
        bigint first_order_id
    }
    market_batches {
        bigint id PK
        int competition_id FK
        datetime slot_at
    }
    memberships {
        bigint id PK
        int competition_id FK
        bigint user_id FK
        bigint cash_cents
        bigint initial_cash_cents
    }
    oauth_store {
        char id PK
        enum kind
        char client_id
        bigint user_id FK
        bigint api_key_id FK
        varchar source
        json payload
        datetime expires_at
        datetime used_at
        datetime created_at
    }
    orders {
        bigint id PK
        bigint membership_id FK
        varchar symbol FK
        enum side
        int quantity
        bigint batch_id FK
        int price_cents
        bigint amount_cents
        bigint fee_cents
        datetime created_at
        enum source
        bigint instruction_id FK
        bigint fill_id FK
    }
    positions {
        bigint membership_id PK,FK
        varchar symbol PK,FK
        bigint quantity
        bigint cost_basis_cents
        bigint loan_cents
        datetime panic_until
    }
    price_bars {
        int competition_id PK,FK
        varchar symbol PK,FK
        datetime bucket_at PK
        int open_cents
        int high_cents
        int low_cents
        int close_cents
        smallint n
        datetime first_at
        datetime last_at
        tinyint gap_inside
        bigint volume
        int fills
    }
    price_bars_1h {
        int competition_id PK,FK
        varchar symbol PK,FK
        datetime bucket_at PK
        int open_cents
        int high_cents
        int low_cents
        int close_cents
        smallint n
        datetime first_at
        datetime last_at
        tinyint gap_inside
        bigint volume
        int fills
    }
    prices {
        bigint batch_id PK,FK
        varchar symbol PK,FK
        int price_cents
        int change_bps
        int noise_bps
        int event_bps
        int fair_cents
        decimal anchor_cents
        int transient_bps
        decimal trend_bps
    }
    round_entries {
        int round_id PK,FK
        bigint membership_id PK,FK
        bigint start_equity_cents
        bigint start_grants_cents
        bigint profit_cents
        int final_rank
    }
    short_positions {
        bigint membership_id PK,FK
        varchar symbol PK,FK
        bigint quantity
        bigint proceeds_cents
        bigint collateral_cents
        varchar risk_error
        tinyint leverage
    }
    trade_fills {
        bigint id PK
        int competition_id FK
        varchar symbol FK
        date trade_date FK
        bigint batch_id FK
        int price_cents
        int quantity
        bigint buy_instruction_id FK
        bigint sell_instruction_id FK
        bigint buyer_membership_id FK
        bigint seller_membership_id FK
        enum taker_side
        bigint buyer_fee_cents
        bigint seller_fee_cents
        datetime created_at
    }
    trade_instructions {
        bigint id PK
        bigint membership_id FK
        varchar symbol FK
        enum side
        enum order_type
        int quantity
        int filled_quantity
        int limit_price_cents
        enum status
        bigint reserved_cash_cents
        varchar idempotency_key
        char request_hash
        datetime created_at
        datetime completed_at
        varchar reason
        enum time_in_force
        int protect_price_cents
        enum channel
        tinyint leverage
    }
    users {
        bigint id PK
        varchar name
        varchar username UK
        varchar password_hash
        enum role
        enum bot_kind UK
        tinyint is_demo
        varchar avatar
        enum avatar_mime
        mediumblob avatar_bytes
        datetime created_at
        datetime last_seen_at
    }
```
