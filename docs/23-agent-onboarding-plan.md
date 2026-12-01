# Agent onboarding implementation plan

> Agentic workers: execute with subagent-driven-development, then spec and correctness review.

Goal: complete approved design22 so a fresh HTTP-capable agent discovers and uses the service without oral instructions or source access.

Architecture: AgentDiscovery provides public capabilities and links. TradingEngine shares request/context/feasibility validation between preview and real order; AgentOnboarding composes bootstrap readiness. The authenticated HTTP boundary exposes bootstrap/preview/single instruction and audit metadata without changing old outputs. A standalone stdlib Python client implements deliberate execution and uncertain-result recovery.

Tech: PHP8.4/MySQL8.4/vanillaHTML/CSS/JS and Pythonstdlib; no MCP server or new authentication scheme. No Git repository; package source and verification record instead.

## 1 Backend (backend worker)

- [x] Write tests/agent-onboarding.php on guarded market_sim_test, first capture missing preview/bootstrap/lookup RED. Assert preview has zero membership/position/instruction/order/ledger mutations and zero auto-increment-consuming inserts; invalid preview and order share validation; legacy/current key replay, >100 history, owned-only lookup; bootstrap read/trade/new-order readiness; canceled/revoked/rate limit behavior.
- [x] TradingEngine::preview(userId,input,now) and ::lookup(userId,query) share normalize/locked context and feasibility with ::order. No write-then-rollback preview. Preview takes same order fields incl stable idempotency_key; returns {preview_only:true,valid:true,normalized_order,quote:{batch_id,price_cents,at},expected_status,required_cash_cents,reserved_shares,estimated_amount_cents,existing_instruction?,warnings}. An existing matching key returns replay metadata; differing hash409.
- [x] Add src/AgentOnboarding.php bootstrap(PDO,key,now), APIversion2.2.0, no secret fields. Bootstrap {api_version,user,key:{id,label,scope},permissions:{read,trade,funding:false},readiness:{ready_for_new_orders,reasons},market:{status,worker_online,quote_age_seconds,quote_batch_id,last_quote_at},membership,links,rules,server_time}. Exact key fields can be added compatibly; communicate early. Quote batch and timestamp must come from one consistent snapshot.
- [x] public/agent-api.php GET bootstrap/instruction; POST preview_order trade-only. Keep old GET/POST behavior and rate/audit gates. Add X-Request-ID, RFC Link headers, safe401 discovery links, additive error metadata retryable/recovery_action preserving error/code; 500/timeout outcomes not silently retried as new orders.
- [x] AgentAudit::listOwn(userId,limit50) exposes safe user-owned method/resource/status/time/keylabel/orderID; public/game-api.php GET api_activity requires login, returns {activity:[...]}. Parent owns UI only; worker owns game-api edits. Existing key role/funding scope unchanged.
- [x] Focused backend then existing trading62/funding24/agent39/history/public-policy as needed, sequential exclusive testDB. Stage any schema change for parent; avoid migration if not needed. No main mutations.

## 2 Client (client worker)

- [x] Write stdlib unittest with local mocked HTTP fixtures, capture RED before public/downloads/market_agent.py. No testDB or real POST while backend tests active.
- [x] Client loads MARKET_BASE_URL(default canonicalHTTPS) and MARKET_AGENT_TOKEN, uses configured origin even when docs OpenAPI servers list production. URLs discovered via root-relative links, reject credential forwarding across origins and unsafe redirects, permit HTTP loopback only for local tests.
- [x] CLI discovery(no key)/doctor(read-only)/market/portfolio/history/instruction/preview/order/cancel. For order and cancel require --execute; preview requires trade key but writes nothing. Key from env only; no key CLI arguments/file/logging. Preserve caller-provided idempotency key and exact payload. Network or5xx writes raise outcome_unknown with lookup instructions; never new-key automatic replay. Rate429 honors Retry-After for bounded read retries, not unbounded loops. Client methods expose pending/filled/cancelled correctly.
- [x] Contract aligned with worker1; tests transport failures, JSON/HTTP errors, no silent writes, auth leakage, scope/doctor readiness, limitcents/UUID validation, samepayload retry/lookup semantics. Provide Python examples using stable payload, no magic credentials or paid dependencies.

## 3 Discovery/UI/docs (parent)

- [x] Public AgentDiscovery::manifest() includes api_version,links,rules,resources,auth,limits from existing MarketRules/constants. agent-info.php public GET, no DB/session. /.well-known/market-agent.json is a small static pointer document; llms.txt indexes guide/OpenAPI/client. Root-relative links keep test/staging origins isolated.
- [x] Public agent.php + agent.css/js for human onboarding and copy-agent-instructions, no tokens in copied text. Main nav/API-key page link. HTML/API service-doc/service-desc/service-meta links. Guide in public/agent-guide.md with discovery→authorize→bootstrap→read→preview→execute→lookup/cancel lifecycle, canonical examples and clear base override.
- [x] Existing key page adds safe last50 calls via api_activity; preserve one-time key display, revocation, read/trade choice, guest gating. Browser verifies keyboard/mobile, copy does not include key, safeescaped audit labels.
- [x] OpenAPI2.2.0 documents new GET resources, preview response, lookup current/legacy,bootstrap permissions/readiness,rates/errors/recovery. Contract tests linkvalidity/scopes/rules against machine discovery. No false claims every AI auto-loads llms or service is MCP.

## 4 Independent acceptance/release

- [x] Run backend tests then start8098 PHP+worker with db.test.php. Create isolated coldstart fixture + read/trade keys privately; never print tokens. Backend provides no oral usage beyond URL/owner test authorization.
- [x] Fresh fork-none Agent receives only test entry URL and private local credential configuration location (no source/schema help); use public docs+client to discover,doctor,preview,place limited test order,lookup,cancel. Restrict all operations to8098; save sanitized evidence and parent independently confirms actual rows. If independent agent cannot complete, fix docs/protocol and retry honestly.
- [x] Spec/correctness reviewer audits zero-write preview, rule drift, lookup ownership, public discover auth, SDK redirect/retry security and coldstart claims; fix important issues with regressions.
- [x] Verify production anonymously only, preserve2 real users/assets/admin and ledger. Restart mainworker if its loaded engine changed; private backup beforeanyDDL. Stop isolated processes. PHP/JS/Pythonlint, HTTP and browser tests, cleanZIP excludesstorage/runtime/privatecredentials.
- [x] docs24 final onboarding usage+verification, README/OpenAPIupdated, design/plan status complete only after checks.
