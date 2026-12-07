# ER 圖（由 bin/er-diagram.php 依實際資料庫產生）

資料庫 `market_sim`：36 張表、70 個外鍵。PK＝主鍵、FK＝外鍵、UK＝唯一鍵。

```mermaid
erDiagram
    users ||--o{ admin_grants : "actor_user_id"
    memberships ||--o{ admin_grants : "membership_id"
    users ||--o{ admin_role_audit : "user_id"
    api_keys ||--o{ agent_audit : "api_key_id"
    users ||--o{ agent_audit : "user_id"
    orders |o--o{ agent_audit : "order_id"
    users ||--o{ api_keys : "user_id"
    memberships ||--o{ bot_state : "membership_id"
    companies ||--o{ bot_state : "symbol"
    memberships ||--o{ cash_ledger : "membership_id"
    orders |o--o| cash_ledger : "order_id"
    corporate_actions |o--o{ cash_ledger : "corporate_action_id"
    admin_grants |o--o| cash_ledger : "grant_id"
    companies ||--o{ company_relationships : "company_symbol"
    companies ||--o{ company_relationships : "rival_symbol"
    corporate_actions ||--o{ corporate_action_entries : "action_id"
    memberships ||--o{ corporate_action_entries : "membership_id"
    competitions ||--o{ corporate_actions : "competition_id"
    companies ||--o{ corporate_actions : "symbol"
    competitions ||--o{ daily_reference : "competition_id"
    companies ||--o{ daily_reference : "symbol"
    game_events ||--o{ event_impacts : "event_id"
    companies ||--o{ event_impacts : "symbol"
    competitions ||--o{ fact_trading_daily : "competition_id"
    dim_date ||--o{ fact_trading_daily : "trade_date"
    companies ||--o{ fact_trading_daily : "symbol"
    competitions ||--o{ fill_volume_1m : "competition_id"
    companies ||--o{ fill_volume_1m : "symbol"
    memberships ||--o| final_results : "membership_id"
    market_batches ||--o{ final_results : "batch_id"
    competitions ||--o{ game_events : "competition_id"
    competitions ||--o{ history_backfills : "competition_id"
    competitions ||--o{ market_batches : "competition_id"
    users ||--o| market_bots : "user_id"
    competitions ||--o{ market_clock_changes : "competition_id"
    users ||--o{ market_clock_changes : "actor_user_id"
    competitions ||--o{ market_interventions : "competition_id"
    users ||--o{ market_interventions : "actor_user_id"
    api_keys ||--o{ market_interventions : "api_key_id"
    game_events ||--o| market_interventions : "event_id"
    users |o--o{ market_interventions : "cancelled_by_user_id"
    competitions ||--o{ memberships : "competition_id"
    users ||--o{ memberships : "user_id"
    oauth_clients ||--o{ oauth_codes : "client_id"
    users ||--o{ oauth_codes : "user_id"
    api_keys |o--o{ oauth_codes : "api_key_id"
    trade_fills |o--o{ orders : "fill_id"
    memberships ||--o{ orders : "membership_id"
    companies ||--o{ orders : "symbol"
    market_batches ||--o{ orders : "batch_id"
    trade_instructions |o--o{ orders : "instruction_id"
    memberships ||--o{ positions : "membership_id"
    companies ||--o{ positions : "symbol"
    competitions ||--o{ price_bars_1h : "competition_id"
    companies ||--o{ price_bars_1h : "symbol"
    competitions ||--o{ price_bars_1m : "competition_id"
    companies ||--o{ price_bars_1m : "symbol"
    market_batches ||--o{ prices : "batch_id"
    companies ||--o{ prices : "symbol"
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
    orders |o--o| trade_instructions : "order_id"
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
    admin_role_audit {
        bigint id PK
        bigint user_id FK
        enum previous_role
        enum new_role
        varchar source
        datetime created_at
    }
    agent_audit {
        bigint id PK
        bigint api_key_id FK
        bigint user_id FK
        varchar resource
        varchar method
        smallint status_code
        bigint order_id FK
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
    auth_limits {
        char key_hash PK
        datetime window_started_at
        int attempt_count
        datetime last_attempt_at
    }
    bot_state {
        bigint membership_id PK,FK
        varchar symbol PK,FK
        datetime panic_until
    }
    cash_ledger {
        bigint id PK
        bigint membership_id FK
        bigint order_id FK,UK
        bigint delta_cents
        bigint balance_after_cents
        bigint grant_id FK,UK
        enum entry_type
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
    }
    company_relationships {
        varchar company_symbol PK,FK
        varchar rival_symbol PK,FK
        int ratio_bps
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
        enum kind
        int ratio
        int price_before_cents
        int price_after_cents
        datetime effective_at
        bigint last_fill_id
        bigint last_order_id
        bigint last_batch_id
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
    dim_date {
        date date_key PK
        smallint year
        tinyint quarter
        char month_key
        date week_start
        tinyint day_of_week
        tinyint is_weekend
    }
    event_impacts {
        char event_id PK,FK
        varchar symbol PK,FK
        int impact_bps
    }
    fact_trading_daily {
        int competition_id PK,FK
        date trade_date PK,FK
        varchar symbol PK,FK
        enum side PK
        enum trader_type PK
        int fills
        bigint quantity
        bigint turnover_cents
        bigint fee_cents
    }
    fill_volume_1m {
        int competition_id PK,FK
        varchar symbol PK,FK
        datetime bucket_at PK
        bigint volume
        int fills
    }
    final_results {
        bigint membership_id PK,FK
        bigint batch_id FK
        bigint cash_cents
        bigint holdings_value_cents
        bigint equity_cents
        int final_rank
    }
    game_events {
        char id PK
        int competition_id FK
        json payload
        datetime active_at
        datetime expires_at
        datetime generation_slot
        varchar generation_kind
    }
    history_backfills {
        int id PK
        int competition_id FK
        datetime gap_from
        datetime gap_to
        int slots
        bigint seed
        datetime created_at
    }
    market_batches {
        bigint id PK
        int competition_id FK
        datetime slot_at
    }
    market_bots {
        bigint user_id PK,FK
        enum kind UK
        varchar description
    }
    market_clock_changes {
        int id PK
        int competition_id FK
        bigint actor_user_id FK
        smallint old_rate
        smallint new_rate
        varchar reason
        datetime real_at
        datetime sim_at
        timestamp created_at
    }
    market_interventions {
        bigint id PK
        int competition_id FK
        bigint actor_user_id FK
        bigint api_key_id FK
        char event_id FK,UK
        varchar idempotency_key
        char request_hash
        varchar reason
        datetime created_at
        datetime cancelled_at
        bigint cancelled_by_user_id FK
        varchar cancel_reason
    }
    memberships {
        bigint id PK
        int competition_id FK
        bigint user_id FK
        bigint cash_cents
        bigint initial_cash_cents
    }
    oauth_clients {
        char client_id PK
        varchar client_name
        json redirect_uris
        varchar source
        datetime created_at
    }
    oauth_codes {
        char code_hash PK
        char client_id FK
        bigint user_id FK
        varchar redirect_uri
        char code_challenge
        enum scope
        varchar resource
        datetime expires_at
        datetime used_at
        bigint api_key_id FK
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
        varchar idempotency_key
        char request_hash
        datetime created_at
        enum source
        bigint fee_cents
        bigint instruction_id FK
        bigint fill_id FK
    }
    positions {
        bigint membership_id PK,FK
        varchar symbol PK,FK
        bigint quantity
        bigint cost_basis_cents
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
    }
    price_bars_1m {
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
    short_positions {
        bigint membership_id PK,FK
        varchar symbol PK,FK
        bigint quantity
        bigint proceeds_cents
        bigint collateral_cents
        varchar risk_error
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
        bigint order_id FK,UK
        enum time_in_force
        int protect_price_cents
        enum channel
    }
    users {
        bigint id PK
        varchar name
        varchar username UK
        varchar email UK
        varchar password_hash
        tinyint is_demo
        datetime created_at
        enum role
    }
```
