# 管理員市場事件 Agent 驗收紀錄

日期：2026-12-01。對應設計 [26](26-market-event-agent-design.md)、計畫 [27](27-market-event-agent-plan.md)。所有寫入只在 `market_sim_test`；正式網站沒有建立事件金鑰或發布事件。

## 審查後修正

- **終止已到期事件不再改寫審計**：原本對自然到期的事件呼叫終止，會被標成「已終止」並寫入終止人與原因，與事實不符。現在已到期事件維持 `expired`，不寫入 `cancelled_at`，回應仍為成功（網頁與 SDK 原本就把 `expired` 視為結束狀態）。
- **管理紀錄查詢有上限**：原本讀取全部介入紀錄後才在 PHP 篩選，歷史越多越慢。改為兩個查詢：全部未結束事件＋最近 100 筆歷史，未結束事件永遠不會被歷史擠掉。
- **測試不再依賴執行順序或殘留資料**：
  - `tests/market-interventions.php`：同秒排程事件若已存在就沿用，不再撞唯一鍵。
  - `tests/market.php`：清空事件前先刪 `market_interventions`（外鍵安全），插入 `game_events` 改用明確欄位清單（相容新增的 `generation_kind`）。
- 新增斷言：終止已到期事件為 no-op、管理列表顯示全部未結束事件（市場介入測試由 36 增為 39 項）。

## 自動化測試

依 README 順序在 `market_sim_test` 全部通過：run、competition-events、game、concurrency、public-policy、funding、agent、history、history-http、trading、reset-clock、trading-api、trading-concurrency、simple-auth、catalog-migration、agent-onboarding、agent-onboarding-http、agent-discovery（645）、market-interventions（39）、market-interventions-concurrency、market-interventions-http（30）、market-interventions-effects（54）、market、linked-market；Python 客戶端 18＋7 項；瀏覽器 `market-event-ui.cjs`（寫入皆為模擬）。

## 隔離端到端（127.0.0.1:8098，測試資料庫＋真 worker）

以 `work/prepare-event-agent-cold-start.php` 建立隔離管理員與 `market_events` 金鑰，只用公開 Python 客戶端操作：

| 步驟 | 結果 |
|---|---|
| doctor | `permissions.market_events=true`、`trade=false`、`funding=false`；`ready_for_market_events=true` |
| event-preview（公司 NOVA 中性 15 秒） | `preview_only`，影響範圍 [0,0]，無寫入 |
| event-publish 未加 `--execute` | 本機拒絕 `execute_required` |
| event-publish | 排程於下一個 5 秒批次；同 key 重送回同一事件 |
| 30 秒內再發布 | 429 冷卻 |
| 公開消息 | `source=admin_agent`、顯示發布者名稱，中文標題正確 |
| 產業 tech 低強度利多 60 秒 | 17 bps 套用於 NOVA、CHIP |
| 生效 2 批後終止 | 14:37:35、14:37:40 兩批 event_bps=17；14:37:44 終止後 14:37:45 起為 0 |
| 重複終止 | 保留第一次原因 |
| 事件金鑰讀 portfolio | 403 `insufficient_scope` |

驗收後已停止 8098 server／worker、撤銷測試金鑰並刪除憑證檔。

## 正式網站匿名檢查

`/.well-known/market-agent.json`、`agent-openapi.json`（版本 2.3.0）、`llms.txt`、`agent-guide.md`、`agent.php` 皆 200 且含 `market_events`；未帶金鑰 POST `publish_market_event` 回 401。正式資料庫已具備 `market_interventions`（0 筆）；遷移前備份為 `work/db-backups/before-trading-20261201-135940.sql`。

## 獨立 Agent 冷啟動（2026-12-01 14:51 UTC）

另啟一個全新、不知道專案內容的 Agent，只能讀 http://127.0.0.1:8098 的公開頁面，並禁止讀取原始碼，只給它憑證檔和一則事件授權。它依序讀了 agent.php → agent.js → agent-guide.md（第 10 節，約 3 次讀取後就理解流程）→ agent-info／llms.txt／.well-known → 下載的 market_agent.py → OpenAPI。

用公開 Python 客戶端一次完成：doctor（market_events=true、trade/funding=false、ready_for_market_events=true）→ 預檢（公司 NOVA 中性 15 秒，[0,0]）→ 發布（scheduled，ed8ed952-…）→ 依識別碼查回 → 終止 → 最終查回為 cancelled。過程沒有錯誤也沒有重試。維護者另外核對：只有 1 筆介入紀錄，終止人與原因正確，影響為 0 bps，沒有任何委託或持倉，唯一一筆現金流水是測試帳號註冊時的初始本金；憑證檔以外的檔案都沒有金鑰。

### 依回饋修正

- **生效前終止，expires_at 早於 active_at**：已修正。現在終止時的到期時間會夾在 [active_at, 原到期] 之間，尚未生效的事件變成空區間，永遠不會影響報價。新增測試斷言（市場介入測試共 40 項）。
- 指南第 10 節補充三點：終止已到期事件會回 `expired`（不是錯誤）；生效前終止的時間語意；事件金鑰的 `permissions.read` 只涵蓋公開資源，交易相關的 readiness 欄位可以忽略。
- 不修改：OpenAPI 預檢／發布請求其實已設 `additionalProperties:false`（是 Agent 誤讀）。報價時間晚於伺服器時間，是因為測試資料庫留有其他測試建立的未來批次，正式環境沒有這個問題。
- 後續已修正的非阻擋問題：
  - **agent.php 不靠 JS 也能看到指令**：兩段可複製指令改由 `src/AgentPrompts.php` 在伺服器端產生，網址用請求的 Host（經 Cloudflare 時依 `X-Forwarded-Proto` 判斷為 https）；格式不正確的 Host 不會寫進頁面。瀏覽器中仍由 agent.js 依 `location.origin` 重新產生。新增 `tests/agent-page-nojs.php`（10 項）。正式網站兩個網域用純 HTTP 讀取都能拿到完整指令。
  - **doctor 加上結論**：Python 客戶端回傳 `doctor_summary`，包含 `key_kind`、`can_trade_now`、`can_publish_events_now`、只列出與此金鑰類型相關的 `blocking_reasons`，以及 `next_step`。指南已說明，SDK 測試已涵蓋。
  - **指南數字前補空格**：英文段落修正 19 處（例如 every 5s、HTTP 200、version 2.3.0），程式碼與識別字不變。

驗收後已停止 8098 的 server 和 worker，並刪除憑證檔（測試金鑰也隨後續 game.php 重建測試資料一併清除）。修正後全套測試再跑一次，全部通過。

## 尚未完成

- 原始碼 ZIP 與目前資料庫結構匯出尚未重新產生。
