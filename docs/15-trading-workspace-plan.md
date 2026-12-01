# Trading workspace implementation plan

> For agentic workers: use subagent-driven-development task by task, with spec and code review.

Goal: implement the approved design in docs/14-trading-workspace-design.md without changing real users' existing assets.

Architecture: TradingEngine owns validation, reservation, fill, cancellation and short margin. GameService integrates snapshots, ranking and each quote tick. Browser work uses the same authenticated API and preserves uncertain-response idempotency.

Tech stack: PHP 8.4, MySQL 8.4, vanilla JavaScript/CSS, Playwright Chrome.

No Git repository is configured, so verification and source packaging replace commit steps.

## 1. Trading backend

- [x] Create tests/trading.php, restricted to database market_sim_test. Assert untriggered buy reserves cash; competing buy cannot spend it; trigger fills at quote; repeated key returns same instruction; repeated cancel releases once; short locks twice proceeds using own cash equal to proceeds; cover realizes profit; maintenance under 130% forces cover before new matching; short price gap insufficient margin cancels; all ownership and scope checks hold.
- [x] Run `work/runtime/php/php.exe outputs/market-sim/tests/trading.php` with MARKET_DB_CONFIG set to storage/db.test.php. Capture expected failure before implementation.
- [x] Add src/TradingEngine.php and database/trading-schema.sql plus idempotent src/TradingMigration.php, called by bin/setup.php. Existing orders remain executions; new trade_instructions reference execution, short_positions track quantity, proceeds/collateral. Keep old market buy/sell API response fields compatible.
- [x] GameService::order delegates to engine; cancelOrder delegates ownership-checked cancel; tick runs risk and matching after full batch insert; portfolio/rankings include collateral minus short liability. Add pending instruction/short fields without removing existing snapshot keys.
- [x] Validate under shared competition row lock, membership locks, integer cents, four sides buy/sell/short/cover, order_type market/limit, limit_price_cents, idempotency key; reject invalid types and overspending/overselling/overcovering. Active pending reservations reduce available resources, never equity. Cover pro-rata collateral release cannot make cash negative.
- [x] Run focused tests and old game/funding tests against isolated database; fix regressions.

## 2. API and trading interface

- [x] public/game-api.php adds action cancel_order with instruction_id. agent-api.php adds resource instructions GET and action cancel_order POST under trade scope. OpenAPI documents four sides, types and price cents.
- [x] public/index.php and game.css replace marketing heading/onboarding with concise account strip and dense three-column workspace. Existing auth, API-key and admin controls remain operational. Add bottom instructions/executions/holdings tabs, stock filter, fixed four-direction order ticket, type/price/quantity controls and confirmation dialog.
- [x] game.js preserves refreshAfterWrite, per-user pending request retry, stale quote/read failure trading guard, login checks and focus stability. Extend uncertainty retry to limit orders and cancellation; never label pending instruction as execution. Use direction text consistently throughout.
- [x] Browser test on isolated PHP server: register, long buy/sell, limit queue/cancel, short/cover, narrow 375px, desktop 1440px, no horizontal overflow or JS errors. Check guest cannot operate.

## 3. Review and release

- [x] Review spec coverage then transaction/margin/concurrency correctness. Run simultaneous orders/cancel tests on isolated database, full applicable PHP suites, syntax and JavaScript parsing.
- [x] Stop app worker/server briefly, back up real database privately under work/db-backups using installed mysqldump and private configuration without printing credentials; execute additive setup migration then restart app. Check ten companies, preserved accounts/ledger, quote progress, root HTTP and anonymous UI. Preserve cloudflared service and all unrelated routes.
- [x] Update README, design status, API references and database design/export. Build clean source ZIP using work/package.py, excluding private runtime/storage/backups.
- [x] Record verified commands, results, screenshots and any material limitations in docs/16-trading-workspace-verification.md.
