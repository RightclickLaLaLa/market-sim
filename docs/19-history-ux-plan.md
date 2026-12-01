# History and trading UX implementation plan

> Agentic workers: use subagent-driven-development with specification and correctness review.

Goal: implement approved docs/18-history-and-trading-ux-design.md with real timestamp ranges, bounded OHLC history and usable trading controls.

Architecture: HistoryService validates public requests and computes bounded timestamp-aligned OHLC plus gaps. HistoryChart is an independent vanilla SVG component with its own controls and request lifecycle. Existing game.js remains responsible for the latest quote, authenticated order safety, position shortcuts and trading layout. Backward-compatible complete snapshots remain available; UI requests a lighter snapshot.

Tech: PHP8.4/MySQL8.4/vanillaJS/CSS, local Playwright Chrome for app validation. No Git repo, no new system services.

## 1 History API

- [x] Write tests/history.php against market_sim_test with deterministic quoted timestamps, missing periods and timezone boundaries. Capture RED before production implementation. Validate all/explicit ranges, ISO timezone input, integer interval allowlist, invalid symbol/time/order, 1200 point ceiling, partial candles and actual OHLC.
- [x] Add src/HistoryService.php with query(symbol,from,to,interval). HTTP GET resource=history supports symbol, from/to RFC3339, range=all, interval=auto|5|30|60|300|900|3600|86400. Bounds response from stored market1 data; no fabricated samples or trade volume. Intervals use Taipei midnight alignment. Overfine manual request returns 422 code interval_too_fine and suggested interval. Automatic can grow above1day for all history.
- [x] Response fields: symbol, available:{from,to}, requested:{from,to}, interval_seconds, points:[{at,open_cents,high_cents,low_cents,close_cents,count,first_at,last_at,gap_before,incomplete}], gaps:[{from,to}], has_partial_bar, server_time. ISO timestamps everywhere, integer cents. Max1200 returnedpoints; query must bound scanned/output materialization and not fetch every raw quote into PHP.
- [x] Route before full snapshot to avoid unrelated private reads. Add GameService::snapshot optional lite flag (defaultfalse); lite omits company history and sends latest 20 events, full legacy default preserved. game-api GET view=lite calls it; Agent API history readresource if straightforward but old resources unchanged.
- [x] Run focused history tests and old game/agent tests sequentially on isolated DB. Do not mutate main or run setup there without parent.

## 2 History component

- [x] Before implementation create failing browser contract assertions. Add public/history-chart.js and history-chart.css; global MarketHistoryChart class, constructor(container,{symbol}), setSymbol(symbol), updateQuote(company,batchTime) with only newbatch refreshes. Own toolbar and chart DOM; no index/game.js edits by component worker.
- [x] Presets 5m15m1h4h1d1w1moall; custom datetime-local Taipei and lastN minute/hour/day inputs; independent intervals, auto, line/candle; preserve preferences locally and selection across stock switches.
- [x] Real timestamp axis with dates and gaps, partialOHLC and tooltip/crosshair, drag/zoom with explicit buttons/touch-compatible alternatives, reset and returntolive; no automatic jumps in historical mode. Abort stale requests and version identity guards, clear load/empty/error states, no fakevolume.
- [x] Mock API browser tests verify query semantics, switching symbols outoforder, pausedhistory, persistedpreferences, gaps, tooltips, mobile375 and nooverflow. Real isolated API integration later after backendrelease.

## 3 Trading UX integration (parent)

- [x] index.php loads versioned newassets and chartcontainer; game.js instantiates chart once, setSymbol on actualchange, updateQuote onlyfreshbatch, removes legacychart rerenders, requests view=lite.
- [x] Replace directionselect visually with accessible fourdirection buttons synchronized existingselect; add mobile/desktopticket stock selector. Flatprice neutral and clearly label changes vs lastquote.
- [x] Mobile fixed estimate/confirm rail above bottomnav, keyboard/safearea-aware, shared submit button with enough document padding; inputs stay stable during polling. Position sell/cover shortcuts prefill unreserved quantity with mandatory confirmation. Pending/history instructiontabs preserve allpendingcancel controls and focus.
- [x] Meaningful browser regression asserts previous missing controls fail, then use isolated8098 worker for registration/order/position/cancel/mobileflows. All pending retry, CSRF, key/admin pages and guestread protections preserved.

## 4 Review/release

- [x] Spec review then correctness review with a reviewer. Fix race/timeout/querybounds/transaction/keyboard issues and run focused regressions. Private DBbackup beforeanyindexmigration. Additive schemaonly if query evidence needs it; parentownsproductionmigration/restart.
- [x] Run applicable backend/API/tradingconcurrency tests with no concurrenttestworker resets; lintallPHP and JS; desktop+mobile browser on isolated server. Anonymous Cloudflare smoke requiresnewhistoryscope, gapsandquotes, no productiontrade/accounts.
- [x] Update README, currentdesign, OpenAPI/historyreference, verification/screenshots and clean sourcezip. Stopisolatedworker/server and leaveproductionrunning. Markapproveddesigncompleteonlyafterallchecks.
