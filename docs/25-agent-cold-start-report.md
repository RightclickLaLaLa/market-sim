# Independent unfamiliar-agent acceptance test

Result: PASS. Completed using the isolated site's public entry page, linked public guide/discovery metadata, and downloaded Python client. No parent source, tests, internal documentation, main database, real browser session, production origin, other account, join, or funding action was used.

## Discovery and identity
- Origin throughout: http://127.0.0.1:8098/
- Discovered /agent.php from / navigation and service-doc, then /agent-guide.md, /agent-info.php, and /downloads/market_agent.py through published links.
- Public client --help plus order/cancel/instruction --help supplied required flags. Python 3.14.5 ran it without packages.
- GET agent-api.php resource=bootstrap (doctor): recognized user_id 5 and key_id 4, matching private configuration. Scope trade; read=true, trade=true, funding=false.
- Readiness=true with no reasons; active market, online worker, quote age 4s at bootstrap.
- GET resource=market: NOVA quote 12559 cents (NT$125.59), batch 45. GET resource=portfolio: available 10000000 cents, reserved 0, no positions.

## Exactly one intended instruction
- Persisted intended-order.json before preflight/submission.
- Intent: buy 1 NOVA share, limit_price_cents=100 (NT$1.00), order_type=limit.
- Saved idempotency_key: cold-start-9d78a10d-8010-4b4c-9fe0-21990bc1ff54
- POST action=preview_order: valid=true, preview_only=true; quote 12709 cents/batch 47; required_cash_cents=100; expected_status=pending. Preview estimated_amount_cents=12709 uses the quote, while required cash uses the limit; this distinction could use clearer labeling for readers.
- POST action=order with the same intent/key and explicit --execute, once: pending, instruction_id=107, order_id=null, created_at=2026-12-01T13:26:53+00:00.
- GET resource=instruction by saved idempotency_key: found instruction_id=107, pending, no execution ID.
- POST action=cancel_order with instruction_id=107 and explicit --execute: cancelled, reason=user_cancelled, completed_at=2026-12-01T13:27:12+00:00.
- Fresh GET resource=instruction by instruction_id=107: cancelled, order_id=null.
- Fresh GET resource=portfolio: cash and available cash both 10000000 cents, reserved_cash_cents=0, positions and short_positions empty. No fill occurred.

## Obstacles and limits
- No discoverability blocker: all protocol knowledge required for the authorized flow was published and reachable from the starting page; no protocol hints were requested from parent.
- Local tooling issue: PowerShell Invoke-WebRequest exposed the Python download as bytes when reading Content; saving with -OutFile fixed it. This was a download-handling issue, not a market/client failure.
- The CLI help displayed a malformed dash in its 8-64 character explanation under the console encoding; flags remained legible.
- Local response handling initially checked an order wrapper for an instruction lookup; actual lookup JSON clearly used instruction. Corrected locally before cancellation; it caused no additional write.
- This acceptance test validates only the expressly authorized one-order pending/cancellation flow, not fills, other directions, funding, or rate-limit recovery.

Evidence files: doctor.json, market.json, portfolio.json, intended-order.json, preview.json, submission.json, lookup-by-key.json, cancellation.json, verified-instruction.json, final-portfolio.json. All evidence is sanitized and contains no token or Authorization header.

Parent follow-up: pending-preview amount labeling was clarified with amount_basis and a RED/GREEN regression; Windows help range markers now use ASCII. The private test key was revoked after acceptance.
