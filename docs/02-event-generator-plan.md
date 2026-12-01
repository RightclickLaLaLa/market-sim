# Random Event Generator Implementation Plan

> **For agentic workers:** Use executing-plans to implement these steps inline; no delegation is needed for this small component.

**Goal:** Deliver a local PHP event lab with background generation, consistent event contracts and a replaceable provider.

**Architecture:** Templates provide narratives; PHP assigns targets, bps and lifetimes. A locked file store serializes manual and scheduled writes. A single CLI worker schedules independently of browser polling. The prototype needs neither MySQL nor AI.

**Tech Stack:** PHP 8.2+ Randomizer, native sessions, HTML/CSS/JavaScript, PowerShell launchers.

## Files and acceptance tasks

- [x] `tests/run.php`: first assert generator implementation is available; observe failure. Then verify deterministic seeded sequences, scope matching, polarity, duration, expiry boundary, valid IDs, invalid filters, record retention and due-slot deduplication. Run `php tests/run.php`; expected all checks PASS after implementation.
- [x] `config/market.php`: define six fictional companies, three sectors and scoped positive/negative/neutral templates. No real company names or live financial data.
- [x] `src/EventProvider.php`, `src/TemplateEventProvider.php`: `generate(DateTimeImmutable $now, ?string $scope = null, ?string $sentiment = null): array`; injected Randomizer, immutable market catalog, rule version and UTC timestamps.
- [x] `src/FileEventStore.php`: `snapshot()`, `generateNow()`, `runDue()`; serialize writes with flock, atomic rename, bounded 100-item history, reject corrupt files, deduplicate schedule. Store outside public/.
- [x] `public/api.php`: GET snapshot/download, POST manual generate; validate scope/sentiment, verify session CSRF and Content-Type; invalid values 422, unsupported method 405. No API secrets or stack traces.
- [x] `public/index.php`, `public/app.js`, `public/style.css`: event timeline, live status, filters, manual generate, download; fetch read-only state every two seconds; textContent for dynamic text, keyboard labels and mobile layout.
- [x] `bin/worker.php`, `bin/generate.php`: independent scheduler and JSON CLI generation, configurable interval 10–3600 seconds; seeded CLI mode for examples; worker can run once for task scheduling.
- [x] `scripts/start.ps1`, `scripts/stop.ps1`: use explicit PHP path or PATH, launch hidden local server and worker, record exact PIDs with start times, stop only matching recorded processes. Keep runtime and logs outside public/.
- [x] Verify PHP lint, core tests, actual HTTP contract including CSRF errors and JSON download, and short-interval worker test with no browser connected. Document Apache document root and prototype limitations in README.

## Design review

Scope excludes price simulation, users, trading and production exposure. Manual generation does not postpone scheduled generation. Default interval 120 seconds is independent from the planned 30-second price tick. Restart emits at most one overdue event. A future MySQL store and AI provider must retain the same public contract but not rely on file locks for distributed deployments.
