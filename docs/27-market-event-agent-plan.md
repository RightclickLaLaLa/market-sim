# Market-event Agent implementation plan

> Agentic workers: use subagent-driven-development with spec and correctness review.

Goal: implement approved design26: administrator-only external Agent keys publish bounded transparent events; engine controls all price effects.

Architecture: MarketInterventions centralizes normalization, preview, quota/readiness and atomic publish/cancel; ApiKeys adds market_events and validates live admin role. Existing game_events/event_impacts feed the unchanged price engine and rival behavior. UI/SDK/docs expose a separate lifecycle, never private trading authority.

Tech: PHP8.4/MySQL8.4/vanillaJS/Pythonstdlib. No hosted AI inference or MCP daemon. Preserve existing real users/assets/routes; no production test events.

## 1 Backend and migration

- [x] Write failing isolated tests/market-interventions.php before implementation; test role/scope creation/auth/demotion/revocation, readonly preview, targets/ranges/TTL, samekey replay, conflicts, cooldown peractor acrosskeys,3peractor/5global, nextslot and natural-event coexistence, cancellation ownership/adminoverride, effect expiry/rival/pricecap.
- [x] Create database/market-interventions.sql and src/MarketInterventionMigration.php. Add api_keys enum market_events, game_events.generation_kind default scheduled and UNIQUE(competition_id,generation_kind,generation_slot), remove old unique safely using metadata, add market_interventions FK/audit/idempotency fields. Repeat migration and prove oldrows unchanged. Notify parent ready BEFORE hot integration/newtable references.
- [x] Create src/MarketInterventions.php. API contract: listOwn(userId), listAdmin(userId), preview(userId,keyId,input,now), publish(...), cancel(userId,keyId,eventId,reason,now,adminOverride=false). Actual method signatures may be clarified early. publish returns {event_id,status,actor_name,scope,target_id,title,sentiment,strength,impact_bps,active_at,expires_at,reason,created_at,cancelled_at,cancelled_by_user_id,event:{...}}; API wraps intervention. Preview wraps {preview_only:true,valid:true,normalized_event,impact_range_bps,affected_symbols,...}. No writes/randomvalue allocation in preview.
- [x] Inputs scope/target_id/sentiment/strength/title6–140/reason5–300/duration_seconds15–120 multiple5/idempotency_key8–64. Reject unknown direct price/effect fields. Neutralstrengthnone. Resolve configured rival50% and low10–25/medium26–60/high61–100bps server-side once. Use next5s slot strictlyafter acceptance for active_at; expiry from active. Natural schedule continues.
- [x] Publish locks market→key/user/membership as appropriate consistently; rechecks liveadmin/unrevokedkey/scope and marketfreshworker; replay before quota/state checks after authorization.30sec peractor, max3outstandingactor and5global includes futureactive events, no multiplekey bypass. Cancel stops future impacts, preserves historicalprices/orders, recordsfirstactor/reason/time; repeatedcancel safe. APIkey maycancel only ownactor; humanadminoverrideany Agent event via CSRF route.
- [x] ApiKeys create/auth/requireMarketEvents currentrole; agent-api GET market_interventions onlyeventscope, POSTpreview_market_event/publish_market_event/cancel_market_event. Eventscope GET allowbootstrap/status/market/history/events/leaderboard/market_interventions, denyprivateportfolio/orders/instructions/lookup; POST deniesjoin/trade/previewtrade/funding. Ordinaryscopesdeny eventactions evenadminowned.
- [x] AgentOnboarding addspermissions.market_events,readiness.ready_for_market_events/event_reasons; eventscopemembership=null, no cash. Include eventtargets/quotas/rules, APIversionAgentDiscovery::VERSION. Web GET admin_market_events and POSTadmin_cancel_market_event role+CSRF; no manualpublishnecessary.
- [x] Wire migration bin/setup and tests/game FK-safe test cleanup. Run focusedTDD, HTTP authorization and oldtrading/agent/funding. Backendexclusive_testDB untilrelease; no main mutations.

## 2 SDK

- [x] RED tests then public/downloads/market_agent.py adds market-interventions,event-preview,event-publish,event-cancel. Call event fields via --scope --target-id --sentiment --strength --title --reason --duration-seconds --idempotency-key. Publish/cancel require--execute; event preview cannotexecute. --event-id UUID forcancel+reason.
- [x] Unknown/malformed successful event writes ->outcome_unknown, preservekey/payload; no retrynewkey/redirect. List accepts optional idempotency_key for own recovery. Bootstrapdoctor accepts new eventpermission/readiness but nottrade/funding. Existing18SDKtests staygreen. No DB/live writes whilebackendtests active.

## 3 UI, public contract and docs (parent)

- [x] After mainadditivemigration, admin seesmarket_events keyoption; playerscannotseeoption. Correctlabel/dangerexplanation andseparateAPIrolecopy; existingkeymetadata andsecret-once behavior preserved.
- [x] Adminroute #market-events with recentpublished/activeevents,source/keylabel/reason/effectrange/time and two-steptermination reason input. All active/future events visible evenhistory>100. Publish notneededonweb; humansauthorizeexternalAgentviaitskey. Publicmarketmessages display administratorAgent/actor source and cancelledstatus, escapedstrings.
- [x] AgentDiscovery/guide/entry/llms/wellknown/OpenAPI2.3.0 adds new distinctscope,actions,eventlimitsandtargetcatalog. Tradeinstructioncopy unchanged; separate eventAgentcopy no secrets. SDKcmdexamplesmatchclient--help.
- [x] MockbrowserTDD verifiesadminonlyoption+route,playerdenial,publicsource,confirmation/cancel reason,keyboard/mobile,ordinarytrade unaffected.

## 4 Review and deploy

- [x] Private mainmysqldump beforeDDL. Review/additive migration main whileoldworkerscheduleddefaultcompatible; do notcreate main eventkeys orpublish sampleevents. Restartservice/worker once codechecks pass.
- [x] Reviewer spec then concurrency/role/clock/generationunique/idempotency/previewzero-write/effectcaps/security. Fiximportantregressions beforefinal.
- [x] Isolated8098server+worker, ownadminfixture andmarket_eventskey inprivateenv. IndependentfreshAgent onlypublicdocs+owner's explicit oneevent test goal: preview,publishcompanyneutralnone15s,find,terminate. Neverproduction. Parentverifyeventsource/impacts/audit andzerofinancialmutations; revokefixturekey and stoptestprocesses.
- [~] FinalPHP/JS/Pythonlint+backend/API/SDK/browser suites, sourceZIP no secrets, docs28 verification andcurrentDBexport. Updateapprovedspec/plan onlyafterdone. Productionanonymous smoke showsdiscovery/rules/sourceformat; adminauthorizationvalidated onlyon_test.


狀態（2026-12-01）：完成項目已勾選；[~] 為部分完成，見 [28 驗收紀錄](28-market-event-agent-verification.md)「尚未完成」。
