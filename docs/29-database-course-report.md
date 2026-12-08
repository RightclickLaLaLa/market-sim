# 資料庫管理實務（IM321）期末專題：潮汐市場

> 依課程大綱「需求分析 → 系統架構 → 概念設計 → 邏輯設計 → 資料庫建置」整理，並對應課堂主題（索引、查詢最佳化、交易管理、並行控制與復原、資料倉儲、NoSQL、資料探勘）。每個量測都標註日期；沒有特別標註的規模數字是 **2026-12-06** 在正式資料庫上的唯讀統計。價格模型與市場規則的演進細節放在附錄 A。

## 0. 摘要

> **2026-12-08 資料庫簡化**：資料表由 44 張合併成 26 張；同一天為了走勢圖效能加回小時 K 線 `price_bars_1h`（第 10.1.2 節），現為 27 張，觸發器 11 個，功能不變。第 3、4 節已經是新的結構。第 8 節以後的效能數字與附錄是當時舊結構的量測，文中的舊表名請對照下表。想快速看懂系統，先讀 [31 報告導覽](31-report-guide.md)。
>
> | 舊的表 | 現在放在哪裡 |
> |---|---|
> | price_bars_1m、fill_volume_1m | 合併成 `price_bars`（每分鐘一列，含成交量與 `gap_inside`） |
> | price_bars_1h | 保留：小時 K 線（含成交量），看一週以上的走勢讀它（第 10.1.2 節） |
> | login_log、agent_audit、admin_role_audit、market_clock_changes | 合併成 `audit_log`，用 `category` 區分 |
> | market_interventions | 併入 `game_events`（管理員發布的事件才有 `actor_user_id`） |
> | market_bots、user_avatars | 併入 `users` 的欄位 |
> | company_relationships、company_details、company_products、company_financials、company_dividends | 併入 `companies`（對手是 `rival_symbol`，財報是 `profile_json`） |
> | oauth_clients、oauth_codes | 合併成 `oauth_store` |
> | bot_state | 併入 `positions.panic_until` |
> | final_results | 併入 `game_rounds`、`round_entries`（`is_final=1`） |
> | auth_limits | 改用快取檔，不放資料庫 |
> | dim_date | 不再需要，日期直接用 SQL 函數算 |
> | history_backfills | 一次性工具的紀錄，工具和表都刪掉了 |

潮汐市場是一個多人模擬股票投資競賽網站，以 **MySQL 8.4（InnoDB）＋ PHP 8.4 ＋ Apache 2.4** 開發，已透過 Cloudflare Tunnel 公開上線（https://rightclickhohoho.dpdns.org/）。系統有 10 間虛構公司，價格由**委託簿撮合**決定：玩家、外部 AI Agent 與 5 個市場機器人的買賣單依「價格優先、時間優先」成交，可部分成交，並有手續費、±10% 漲跌停與台股升降單位。市場事件（新聞）透過機器人參考的「合理價」影響股價。

**題目定位**：真實股市的變因（新聞、其他參與者、時間）研究者無法介入，也無法事後拆解，AI Agent 在真實市場練習交易既有風險、也看不出「是哪個變因造成這次的結果」。潮汐市場是給 Agent 練習交易的**可介入、可觀察的模擬市場**：規則全部公開、只用虛擬資金；研究者可以**指定**新聞事件（對象、利多利空、強度、持續時間）與市場時間流速；每一筆報價的變動都分解成雜訊、事件、趨勢等成分存進資料庫，每一個 Agent 動作都有審計紀錄，所以事後可以用 SQL 追溯「這次漲跌和 Agent 的這筆交易，跟哪個事件有關」。Agent 透過標準 **MCP（Model Context Protocol）** 接入：在 Claude、Cursor、VS Code 等工具貼上網址、登入並按「允許」即可交易。這個市場刻意保留其他參與者與隨機雜訊，所以它**不是**每次結果都相同的封閉實驗環境；能控制與不能控制的變因整理在第 1.0 節。

設計上最重要的三個決定：

1. **資料庫自己守住帳務規則**：程式檢查之外，還有 6 個防護觸發器與 36 個 CHECK，就算有人直接下 SQL 也不能透支、超賣或成交在漲跌停外；另有 16 條一致性稽核查詢定期核對（第 2.4 節）。
2. **所有寫入在一把市場鎖下排隊**（悲觀並行控制，固定加鎖順序），用冪等鍵保證重送只成交一次（第 6 節）。
3. **原始紀錄不改寫，衍生資料由觸發器在同一筆交易維護**：K 線、每分鐘成交量、星狀綱要事實表都可以隨時從原始資料重建，並有全表稽核（第 10.1 節）。

| 規模（正式資料庫，2026-12-06） | 數值 |
|---|---|
| 資料表／外鍵／CHECK／檢視表 | 27 張／57 個／36 個／4 個（2026-12-08） |
| 觸發器／預存程序與函式 | 11 個（6 個防護＋5 個衍生資料維護）／7 個（2026-12-08） |
| 一致性稽核 | 16 條唯讀查詢，健康時全部為 0；彙總表另有 `EXCEPT` 全表稽核 |
| 資料量 | 報價 323 萬列、委託 47 萬筆、成交 23 萬筆、事件 1.2 萬則；資料庫共 613 MB；營運期間 2026-11-16 起 |
| 同時在線能力 | 150 位每秒輪詢的訪客 p50 18 ms、零錯誤；40 人同時交易時快照 p50 7 ms（第 9.1 節，2026-12-05） |
| 自動化測試 | 54 個測試程式（PHP／Python／瀏覽器），含並行控制、冪等、觸發器、彙總表與公司行動 |

## 1. 需求分析

### 1.0 動機與題目定位

**問題**：想讓 AI Agent 學會買賣股票，最直接的做法是接上真實券商，但真實市場有三個困難：會賠真錢；變因（新聞、其他人的交易、總體環境）研究者無法介入；事後也無法拆解一次漲跌是由哪個變因造成。

**本專題的做法**：建一個規則公開、可介入、可觀察的模擬市場，並用 Agent 工具普遍支援的標準介面（MCP）開放接入。三個主張與對應的實作：

| 主張 | 具體內容 | 實作與驗證 |
|---|---|---|
| **可介入**：研究者能主動施加變因 | 發布市場事件：對象（整體市場、產業、單一公司）、利多／利空／中性、強度（低／中／高，分別對應 10–25、26–60、61–100 個基點的區間，實際值在區間內抽出並記錄在 `event_impacts`）、持續時間；可預檢、可提前終止。調整市場時鐘倍率（1×–120×），加速跨日情境（漲跌停重設、當日有效委託到期） | `game_events`、`audit_log`；`market-interventions*.php`（4 個）、`market-clock.php` |
| **可觀察**：變因與結果都留下可查詢的紀錄 | 每 5 秒每檔股票的報價都拆成雜訊、事件、短期情緒、趨勢、合理價等欄位存進 `prices`；事件對每檔股票的影響存在 `event_impacts`；Agent 每個請求寫入 `audit_log`；所有委託、成交、現金流水都保留 | `prices`、`event_impacts`、`audit_log`、`trade_fills`、`cash_ledger`；16 條一致性稽核 |
| **標準接入**：任何支援 MCP 的 Agent 都能直接使用 | MCP Streamable HTTP 端點 `mcp.php`，18 個工具；OAuth 2.1 授權（動態註冊、授權碼＋PKCE），使用者只需貼網址、登入、按「允許」；授權結果就是一把可撤銷的 API 金鑰 | `oauth_store`、`api_keys`；`mcp-http.php`、`oauth-http.php`，並以官方 MCP Python SDK 端對端驗證 |

**刻意不控制的變因（範圍界定）**：這個市場是「共享、持續運作」的市場，不是封閉的重播環境：

- **其他參與者**：玩家、其他 Agent 與 5 個市場機器人和受測 Agent 在同一個委託簿交易，彼此會影響價格。這是為了讓 Agent 面對真實的流動性與對手，而不是對著固定的價格序列。
- **自動事件**：系統平均約每 4 分鐘自動產生一則隨機新聞（F4），與研究者發布的事件並存；研究者發布的事件有 `actor_user_id`，自動事件沒有（一個條件就能分開）。
- **隨機雜訊**：報價的雜訊項不固定亂數種子，同樣的起始狀態跑兩次結果不同。
- **沒有回合重置**：市場持續運作，不能回到某個時間點重來一次。

因此本系統支援的是「**介入一個變因，觀察並追溯它的影響**」（例如對 NOVA 發布高強度利空，從 `event_impacts`、`prices.event_bps` 與 Agent 的成交紀錄看反應），而不是「固定其他一切、只改一個變數、精確重播比較」的對照實驗。後者需要可重現的回合（固定種子、獨立的競賽），列在第 12 節的未來工作；綱要已經以 `competition_id` 外鍵保留多場競賽的擴充空間。

### 1.1 使用者角色

| 角色 | 能做什麼 |
|---|---|
| 訪客 | 看行情、五檔委託簿、走勢圖、市場消息、排行榜、市場分析；不能交易 |
| 玩家 | 以「名稱＋密碼」註冊，自動取得一次 10 萬元虛擬本金；下單、撤單、看自己的持股、委託與成交，下載成交明細 |
| 管理員 | 以上全部，另可發放資金（須填原因、全程審計）、發布或終止市場事件 |
| 外部 Agent | 透過 MCP（貼網址後以 OAuth 登入授權）或 HTTP API（使用者建立的 API 金鑰）讀取行情、下單；權限分 read／trade／market_events 三種 |
| 市場機器人 | 系統內建的 5 個帳戶（造市商、散戶、動能派、價值派、恐慌賣壓），提供流動性；與玩家走同一套撮合、手續費與資料庫防護，不列入排名 |

### 1.2 功能需求與追溯

每項需求對應到儲存它的資料表，以及驗證它的自動化測試，讓「需求 → 設計 → 驗證」可以逐項追溯。

| 編號 | 需求 | 對應資料表 | 驗證 |
|---|---|---|---|
| F1 | 註冊／登入，密碼以 Argon2id 雜湊保存，登入失敗次數限制 | users（登入次數存在快取檔） | `simple-auth.php`、`throttle.php` |
| F2 | 每人每場競賽一個投資帳戶，初始本金只發一次 | memberships、cash_ledger | `game.php` |
| F3 | 每 5 秒發布 10 檔股票的報價，保留完整歷史 | market_batches、prices | `market.php`、`price-model.php` |
| F4 | 隨機間隔（平均約 4 分鐘）產生市場事件，影響個股與其競爭對手 | game_events、event_impacts、companies | `competition-events.php` |
| F5 | 市價／限價買賣、放空與回補，可撤單；委託簿撮合（價格→時間優先、部分成交、不與自己成交）；有效期別 ROD／IOC／FOK | trade_instructions、trade_fills、orders、positions、short_positions | `trading.php`、`time-in-force.php`、`trading-concurrency.py` |
| F6 | 手續費 0.0399%（買賣雙方每筆收）；漲跌停為每日參考價 ±10%；價格符合台股升降單位 | trade_fills、daily_reference | `trading.php`、`price-model.php` |
| F7 | 所有玩家的現金異動都有流水帳，可對帳 | cash_ledger | `game.php`＋稽核 `player_cash_equals_ledger` |
| F8 | 管理員發放資金，同一請求重送只入帳一次 | admin_grants、audit_log | `funding.php` |
| F9 | API 金鑰（只存雜湊）與 Agent 操作審計 | api_keys、audit_log | `agent.php`、`agent-onboarding.php` |
| F10 | 管理員 Agent 發布／終止市場事件 | game_events | `market-interventions*.php`（4 個） |
| F11 | 排行榜（依報酬率）、歷史走勢圖（K 線、成交量、消息標記） | price_bars | `history.php`、`history-bars.php`、`snapshot-cache.php` |
| F12 | 市場機器人提供流動性 | users、positions | `game.php`（五個機器人建立且冪等）、`corporate-actions.php`（現金下限與減碼） |
| F13 | 公開成交明細；玩家可下載自己的成交 CSV | trade_fills、orders | `trading.php` |
| F14 | 市場分析：OLAP 報表與資料探勘 | fact_trading_daily | `warehouse.php`、`mining.php` |
| F15 | 公司行動：反分割（併股）且不改寫歷史紀錄 | corporate_actions、corporate_action_entries | `corporate-actions.php` |
| F16 | 標準 Agent 接入：MCP 端點（18 個工具，與 HTTP API 一一對應）；OAuth 2.1 授權，使用者貼網址、登入、按「允許」即可，授權結果是一把可撤銷的 API 金鑰 | oauth_store、api_keys、audit_log | `mcp-http.php`、`oauth-http.php`；官方 MCP Python SDK 端對端 |
| F17 | 市場時鐘：管理員調整時間流速（1×–120×），市場時間不可倒退，每次變更留紀錄 | competitions、audit_log | `market-clock.php` |

### 1.3 業務規則

以下規則直接影響資料庫設計，每一條都說明由哪一層負責保證（第 2.4 節的三層防護）：

| 規則 | 由誰保證 |
|---|---|
| 現金不能為負；掛單圈存的錢不能超過現金 | CHECK `cash_cents >= 0`＋觸發器 `instructions_guard_bi`、`memberships_guard_bu` |
| 不能賣出超過未被掛單占用的持股，不能回補超過空單 | 觸發器 `instructions_guard_bi`／`_bu` |
| 已成交的委託不能被改價、改方向或改回未成交 | 觸發器 `instructions_guard_bu` |
| 成交價必須在當日漲跌停內、在升降單位格點上，且不比任一方的限價差 | 三欄複合外鍵 `trade_fills → daily_reference`＋觸發器 `trade_fills_guard_bi` |
| 同一請求重送只處理一次 | UNIQUE `(membership_id, idempotency_key)` |
| 一筆成交只入帳一次；流水帳的「交易後餘額」必須等於帳戶現金 | UNIQUE `cash_ledger.order_id`＋觸發器 `cash_ledger_guard_bi` |
| 放空要鎖定賣出所得並另付保證金；維持率不足強制回補 | 程式（`TradingEngine`）＋稽核 `player_shorts_equal_executions` |
| 排行榜依報酬率排序，報酬率＝（資產淨值－本金）÷本金，本金＝初始資金＋管理員發放；拿到補助不會讓排名變好 | 程式（`GameService::rankings` 以交叉相乘做精確比較，同報酬同名次）＋測試 `views.php` |

### 1.4 非功能需求

| 需求 | 目標 | 實際（量測日） | 見 |
|---|---|---|---|
| 一致性 | 任何並行操作都不能超賣、超支或重複入帳 | 並行測試與 16 條稽核在正式資料上皆為 0（12/06） | 第 6 節 |
| 效能 | 150 人同時輪詢時一般請求 p95 < 200 ms | p50 18 ms、p95 50 ms、零錯誤（12/05） | 第 9.1 節 |
| 可用性 | 元件掛掉不需人工介入 | MySQL、Apache 自動重啟，worker 最慢 1 分鐘內恢復（12/02） | 第 9.2 節 |
| 可復原性 | 每日備份；能還原到最後一筆已提交的交易 | 每日備份＋binlog 時間點還原演練 31/31 張表相同（12/05） | 第 7 節 |
| 安全 | 密碼與金鑰不以明文保存；最小權限 | Argon2id、金鑰只存 SHA-256、應用程式帳號不用 root | 第 2.5 節 |
| 易用性 | 第一次來的人不看說明也能完成第一筆交易 | 訪客說明列、新手三步驟（第一筆委託後自動消失）、委託種類與有效期別即時說明、送出前確認視窗、成交結果浮動通知；以全新帳號在桌機與手機走完註冊→下單→帳戶→排行榜（12/06） | — |
| 可稽核性 | 每一筆資金與成交都可追溯 | 流水帳、成交紀錄、Agent 審計、公司行動逐帳戶紀錄 | 第 4 節 |

### 1.5 限制與假設

- 單一伺服器（Windows Server，個人主機），MySQL 與網站在同一台；對外經由 Cloudflare Tunnel，不開放任何入站連接埠。
- 只有一場進行中的競賽（`competitions.id = 1`），但綱要以 `competition_id` 外鍵保留多場競賽的擴充性。
- 市場是共享且持續運作的：所有參與者在同一個委託簿交易、報價雜訊不固定種子、沒有回合重置。系統支援「介入變因並追溯影響」，不支援精確重播的對照實驗（第 1.0 節）。
- 虛擬資金，金額一律以整數「分」保存；時間一律存 UTC，畫面轉台北時間；「交易日」以台北日期為準。
- 主機會被定期暫停（夜間），期間沒有報價；恢復後由 worker 自動接續，空白可用補資料工具重建（附錄 A.2）。

## 2. 系統架構

### 2.1 元件與部署

```mermaid
flowchart LR
    subgraph Clients["使用者端"]
        B["瀏覽器<br/>（訪客／玩家／管理員）"]
        AG["外部 AI Agent<br/>（API 金鑰）"]
    end
    CF["Cloudflare Tunnel<br/>（HTTPS，無入站連接埠）"]
    subgraph Host["Windows Server（單機）"]
        subgraph Web["Apache 2.4 服務＋mod_fcgid（32 個 php-cgi）＋opcache"]
            IDX["index.php<br/>頁面"]
            GAPI["game-api.php<br/>Session＋CSRF"]
            AAPI["agent-api.php<br/>Bearer 金鑰"]
        end
        SVC["領域服務（src/）<br/>GameService・TradingEngine<br/>HistoryService・Warehouse・MarketMining"]
        CACHE[("快照快取<br/>storage/cache")]
        W["market-worker.php<br/>排程工作，每 5 秒一個 tick"]
        subgraph DB["MySQL 8.4 服務（InnoDB）"]
            P[("market_sim<br/>正式")]
            T[("market_sim_test<br/>測試")]
        end
        OPS["排程：每日備份 04:00<br/>watchdog・worker 監看"]
    end
    B --> CF
    AG --> CF
    CF --> IDX & GAPI & AAPI
    GAPI --> SVC
    AAPI --> SVC
    SVC <--> CACHE
    SVC --> P
    W --> SVC
    OPS -.-> P
```

| 層 | 元件 | 職責 |
|---|---|---|
| 展示 | `public/index.php`、`game.js`、`history-chart.js`、`analytics.js` | 頁面與互動；每秒輪詢一次快照 API |
| 介面 | `game-api.php`（瀏覽器，Session Cookie＋CSRF token）、`agent-api.php`（Agent，Bearer API 金鑰＋權限範圍＋速率限制）、`mcp.php`（MCP，與 `agent-api.php` 共用 `AgentGateway`）、`oauth-*.php`（OAuth 授權） | 驗證身分與權限，把請求轉成服務呼叫，回傳 JSON |
| 領域服務 | `GameService`（交易包裝、tick、快照）、`TradingEngine`（委託、撮合、交割）、`MarketBots`、`PriceModel`、`HistoryService`、`Warehouse`、`MarketMining`、`CorporateActions`、`IntegrityAudit` | 業務規則；所有寫入都在 `Db::tx` 交易中、先取得市場鎖 |
| 背景程序 | `bin/market-worker.php`（排程工作 MarketSimWorker） | 每 5 秒：產生事件、更新合理價、機器人下單與撮合、發布報價 |
| 資料 | MySQL 8.4，正式與測試兩個資料庫 | 綱要、觸發器、預存程序、彙總表 |
| 維運 | `scripts/backup.ps1`、`restore.ps1`、`watchdog.ps1`、`bin/setup.php` | 備份、還原、自動恢復、可重複執行的結構升級 |

**為什麼是這個架構**：

- **單一資料庫＋單一寫入順序**：一致性比吞吐量重要（帳務不能錯），一場競賽的寫入量也不大（約每秒數十筆），所以選擇讓所有寫入在一把市場鎖下排隊，而不是分散式或樂觀並行控制（第 6 節有與組員 D1 版本的比較）。
- **讀寫分流在應用層**：每個人每秒都輪詢，但行情、委託簿、排行榜對每個人都一樣。快照拆成「公共部分」（每個報價批次算一次、存檔案快取）與「個人部分」（每次查），讀取量因此和人數成線性而非平方關係（第 9.1.1 節）。
- **背景程序與網站共用同一套服務與規則**：worker 和網站呼叫同一個 `TradingEngine`，機器人與玩家受同樣的觸發器限制，沒有「後門」寫入路徑。

### 2.2 一筆委託的資料流

```mermaid
sequenceDiagram
    participant U as 玩家／Agent
    participant A as game-api／agent-api
    participant E as TradingEngine
    participant D as MySQL
    U->>A: POST 委託（含 idempotency_key）
    A->>E: order()
    E->>D: BEGIN；SELECT competitions FOR UPDATE（市場鎖）
    E->>D: SELECT memberships FOR UPDATE
    E->>D: 冪等檢查：(membership_id, idempotency_key) 已存在就回傳原結果
    E->>D: INSERT trade_instructions（圈存現金）→ 觸發器檢查可用現金／持股
    loop 對手掛單（價格→時間優先，FOR UPDATE）
        E->>D: SAVEPOINT
        E->>D: INSERT trade_fills → 觸發器檢查漲跌停、升降單位、限價<br/>（衍生：每分鐘成交量、事實表）
        E->>D: 更新雙方委託、現金、持股；玩家寫 orders 與 cash_ledger
    end
    E->>D: COMMIT
    E-->>A: 委託狀態、成交明細
    A-->>U: JSON；清除公共快照快取
```

任何一步失敗就整筆 ROLLBACK；某一筆對手成交失敗（例如對方的錢已不夠）只回滾到該 SAVEPOINT、撤掉那張對手委託，再繼續撮合。

### 2.3 背景程序：worker 的一個 tick

worker 每秒呼叫一次 `GameService::tick`，大多數呼叫只更新心跳；每 5 秒的報價時段才做完整工作，全部在**一筆交易、市場鎖內**完成：

1. 若到了事件時間：寫入 `game_events`（JSON 文件）與 `event_impacts`（正規化的影響）。
2. 新增一個 `market_batches`，用價格模型算出每檔股票的合理價（附錄 A.1）。
3. 機器人依合理價重新掛單、下單，經由 `TradingEngine` 撮合。
4. 以最後成交價發布 10 筆 `prices`；觸發器同步更新 1 分鐘、1 小時 K 線。
5. 換日時寫入新的 `daily_reference`（漲跌停基準），取消 ROD 到期的委託。

一次 tick 約 140–190 ms（第 9.1.1 節），期間其他寫入排隊等待市場鎖。

### 2.4 三層資料防護

| 層 | 做法 | 抓什麼 | 例子 |
|---|---|---|---|
| 1. 應用程式 | `TradingEngine` 在下單前檢查並回傳可讀的錯誤 | 使用者錯誤 | 「可用現金不足」、`invalid_tick_size` 附上合法價格 |
| 2. 資料庫限制 | 外鍵、UNIQUE、CHECK、5 個 BEFORE 觸發器 | 程式錯誤、直接寫 SQL、並行競態 | 圈存超過現金、成交在漲跌停外、已成交的委託被改價 |
| 3. 一致性稽核 | `IntegrityAudit` 16 條唯讀查詢；彙總表的 `EXCEPT` 全表比對 | 跨列、跨表、跨時間的不變量（觸發器做不到或太貴的） | 流水加總＝現金、持股＝成交累計、委託簿沒有交叉 |

第 2 層是「最後一道防線」；第 3 層是「事後證明」。它們抓到過真實的錯誤（第 11 節），例如造市商就地改價造成 1,743 筆成交比限價還差，就是第 3 層發現、再補進第 2 層。

### 2.5 安全與權限（DCL）

| 項目 | 做法 |
|---|---|
| 資料庫帳號 | 應用程式只用 `market_app@127.0.0.1`：`GRANT ALL ON market_sim.*` 與 `market_sim_test.*`，沒有任何全域權限（`USAGE ON *.*`），不能讀其他資料庫，也沒有 `BINLOG_ADMIN`、`PROCESS` 等管理權限；root 只用於安裝 |
| 連線來源 | 只允許 127.0.0.1；MySQL 不對外開放，網站經 Cloudflare Tunnel 對外 |
| 測試隔離 | 測試程式先確認自己連到的資料庫名稱是 `market_sim_test` 才會執行；快取鍵包含資料庫名稱 |
| 密碼與金鑰 | 密碼 Argon2id；API 金鑰只存 SHA-256 雜湊（`api_keys.token_hash` UNIQUE），可撤銷，權限分 read／trade／market_events |
| 應用程式權限 | 角色存在 `users.role`，變更寫入 `audit_log`；管理員發放資金寫入 `admin_grants`（含原因與冪等鍵） |
| OAuth | 只接受公開客戶端＋PKCE（S256）；回呼只允許已登記的網址或本機 loopback；授權碼 120 秒、只能用一次，重放會撤銷已發出的金鑰；動態註冊每個來源每小時 30 次；授權頁有自己的登入與 CSRF，禁止被嵌入框架 |
| 審計 | Agent 每個請求寫入 `audit_log`（金鑰、資源、狀態碼、委託）；Agent 發布的事件記在 `game_events`（誰、哪把金鑰、原因） |
| SQL 注入與網頁 | 所有 SQL 皆用預備陳述式；CSRF token；Session Cookie 為 Secure／HttpOnly／SameSite=Strict；CSP 只允許自家腳本 |

最小權限的代價也在報告中出現過：時間點還原不能直接用 `mysqlbinlog | mysql` 重播（需要 `BINLOG_ADMIN`），所以改成解碼後以一般 SQL 重做（第 7.1 節）；還原備份到檢查用資料庫時，觸發器的 `DEFINER=market_app` 也需要另外處理（第 11 節）。

## 3. 概念設計（ER 模型）

完整 ER 圖（27 張表）見 [er-diagram.md](er-diagram.md)，由 `bin/er-diagram.php` 直接讀取資料庫結構產生，保證與實際系統一致。以下是核心實體，依「帳戶」「委託簿交易」「報價與事件」三組畫出：

```mermaid
erDiagram
    users ||--o{ memberships : "參加"
    competitions ||--o{ memberships : "包含"
    users ||--o{ api_keys : "建立金鑰"
    memberships ||--o{ cash_ledger : "現金流水"
    memberships ||--o{ positions : "持股"
    memberships ||--o{ short_positions : "空單"
    memberships ||--o{ trade_instructions : "委託"
    trade_instructions ||--o{ trade_fills : "買方委託"
    trade_instructions ||--o{ trade_fills : "賣方委託"
    daily_reference ||--o{ trade_fills : "當日漲跌停"
    trade_fills ||--o{ orders : "玩家的成交明細"
    orders |o--o| cash_ledger : "成交入帳"
    companies ||--o{ trade_instructions : "標的"
    companies ||--o{ daily_reference : "每日參考價"
    competitions ||--o{ market_batches : "每5秒一批"
    market_batches ||--o{ prices : "每批10檔"
    companies ||--o{ prices : "報價"
    companies |o--o{ companies : "競爭對手"
    competitions ||--o{ game_events : "市場事件"
    game_events ||--o{ event_impacts : "影響個股"
    companies ||--o{ corporate_actions : "公司行動"
    corporate_actions ||--o{ corporate_action_entries : "每個帳戶"
```

設計重點：

- **users 與 competitions 是多對多**，以關聯實體 memberships 表示，並以 `UNIQUE(competition_id, user_id)` 保證一人一場只有一個帳戶。帳戶相關的一切（現金、持股、委託）都掛在 memberships 而不是 users，所以將來開新的一場競賽不必改綱要。
- **委託與成交分開**：`trade_instructions` 是「想要什麼」（委託簿上的一張單，可部分成交、撤銷），`trade_fills` 是「實際發生什麼」（每一次撮合）。一張委託可以有多筆成交；一筆成交同時連到一張買方委託與一張賣方委託，所以 trade_fills 與 trade_instructions 之間有**兩個**一對多關係。
- **玩家與機器人共用同一套實體**：機器人也是 users／memberships，只用 `users.bot_kind` 標記類型。這樣撮合與防護不需要區分兩種帳戶；唯一的差別是機器人之間的成交不寫 orders 與 cash_ledger（第 10.2 節）。
- **companies 自身的關聯**（競爭對手）：每間公司只有一個對手，所以用 `companies.rival_symbol` 外鍵指回自己這張表，不需要另外的關聯表。
- **弱實體**：prices 依附於 market_batches，主鍵為 `(batch_id, symbol)`；event_impacts 依附於 game_events；corporate_action_entries 依附於 corporate_actions，主鍵為 `(action_id, membership_id)`。
- **衍生實體**：K 線與每分鐘成交量（`price_bars`）、事實表沒有畫在核心圖中，它們都可以由 prices 或 trade_fills 完全重建（第 10.1 節）。

## 4. 邏輯設計

### 4.1 關聯綱要

```
-- 帳戶
users(id PK, name, username UK, password_hash, role, bot_kind UK, is_demo, avatar, avatar_mime, avatar_bytes,
    created_at, last_seen_at)
competitions(id PK, name, starts_at, ends_at, status, initial_cash_cents, last_tick_at, next_tick_at,
    next_event_at, worker_heartbeat_at, clock_rate, clock_real_at, clock_sim_at, lively_until)
memberships(id PK, competition_id FK, user_id FK, cash_cents, initial_cash_cents, UK(competition_id,user_id))
api_keys(id PK, user_id FK, token_hash UK, label, scope, created_at, last_used_at, revoked_at, rate_window_at,
    rate_count)

-- 公司與報價
companies(symbol PK, name, sector_code, sector, initial_price_cents, long_run_cents, shares_outstanding,
    volatility_pct, rival_symbol FK, rival_ratio_bps, profile_json)
market_batches(id PK, competition_id FK, slot_at, UK(competition_id,slot_at))
prices(batch_id PK/FK, symbol PK/FK, price_cents, change_bps, noise_bps, event_bps, fair_cents, anchor_cents,
    transient_bps, trend_bps)
daily_reference(competition_id PK/FK, symbol PK/FK, trade_date PK, ref_cents)
game_events(id PK, competition_id FK, payload, active_at, expires_at, created_at, actor_user_id FK, api_key_id
    FK, idempotency_key, request_hash, reason, cancelled_at, cancelled_by_user_id FK, cancel_reason,
    UK(actor_user_id,idempotency_key))
event_impacts(event_id PK/FK, symbol PK/FK, impact_bps)

-- 委託簿交易
trade_instructions(id PK, membership_id FK, symbol FK, side, order_type, quantity, filled_quantity,
    limit_price_cents, status, reserved_cash_cents, idempotency_key, request_hash, created_at, completed_at,
    reason, time_in_force, protect_price_cents, channel, leverage, UK(membership_id,idempotency_key))
trade_fills(id PK, competition_id FK, symbol FK, trade_date FK, batch_id FK, price_cents, quantity,
    buy_instruction_id FK, sell_instruction_id FK, buyer_membership_id FK, seller_membership_id FK, taker_side,
    buyer_fee_cents, seller_fee_cents, created_at)
orders(id PK, membership_id FK, symbol FK, side, quantity, batch_id FK, price_cents, amount_cents, fee_cents,
    created_at, source, instruction_id FK, fill_id FK, UK(fill_id,membership_id))
positions(membership_id PK/FK, symbol PK/FK, quantity, cost_basis_cents, loan_cents, panic_until)
short_positions(membership_id PK/FK, symbol PK/FK, quantity, proceeds_cents, collateral_cents, risk_error,
    leverage)
cash_ledger(id PK, membership_id FK, entry_type, delta_cents, balance_after_cents, order_id FK/UK, grant_id
    FK/UK, corporate_action_id FK)

-- 一局比賽與資產走勢
game_rounds(id PK, started_by FK, starts_at, ends_at, settled_at, manual_end, is_final, first_order_id)
round_entries(round_id PK/FK, membership_id PK/FK, start_equity_cents, start_grants_cents, profit_cents,
    final_rank)
equity_points(membership_id PK/FK, at PK, equity_cents)

-- 管理、紀錄與 AI 授權
admin_grants(id PK, actor_user_id FK, membership_id FK, amount_cents, reason, idempotency_key, request_hash,
    created_at, UK(actor_user_id,idempotency_key))
audit_log(id PK, category, user_id FK, api_key_id FK, order_id FK, meta, created_at)
oauth_store(id PK, kind, client_id, user_id FK, api_key_id FK, source, payload, expires_at, used_at,
    created_at)

-- 公司行動（合股）
corporate_actions(id PK, competition_id FK, symbol FK, ratio, price_before_cents, price_after_cents,
    effective_at, last_fill_id, last_order_id, cancelled_orders, cash_in_lieu_cents, retired_shares)
corporate_action_entries(action_id PK/FK, membership_id PK/FK, long_before, long_after, short_before,
    short_after, cost_before_cents, cost_after_cents, cash_cents)

-- 衍生資料（可以從原始資料重建）
price_bars(competition_id PK/FK, symbol PK/FK, bucket_at PK, open_cents, high_cents, low_cents, close_cents,
    n, first_at, last_at, volume, fills)
fact_trading_daily(competition_id PK/FK, trade_date PK, symbol PK/FK, side PK, trader_type PK, fills,
    quantity, turnover_cents, fee_cents)
```

`orders` 現在是「玩家的成交明細」：一筆委託分多次成交就有多列，各自指向 `trade_fills`（`UK(fill_id, membership_id)`）。`trade_fills` 對 `daily_reference` 是**三欄複合外鍵**，因此任何成交都一定有當天的參考價可以檢查漲跌停。

### 4.2 正規化分析

逐表列出主要的函數相依（FD）。若每個 FD 的左邊都是候選鍵，該表就符合 BCNF。

| 表 | 主要函數相依 | 候選鍵 | 正規化程度 |
|---|---|---|---|
| users | id → 其餘；username → id；bot_kind → id | id、username、bot_kind | BCNF |
| memberships | id → competition_id, user_id, cash…；(competition_id, user_id) → id | id、(competition_id, user_id) | BCNF |
| market_batches | id → competition_id, slot_at；(competition_id, slot_at) → id | 兩者 | BCNF |
| prices | (batch_id, symbol) → price, fair, anchor… | (batch_id, symbol) | BCNF。報價時間 `slot_at` 只依賴 batch_id，所以放在 market_batches；若放在 prices 就會有部分相依（違反 2NF） |
| positions、short_positions | (membership_id, symbol) → 數量、成本 | 同左 | BCNF |
| trade_instructions | id → 其餘；(membership_id, idempotency_key) → id | 兩者 | 3NF；`reserved_cash_cents` 可由數量、限價、手續費推導（刻意保存，見 4.3） |
| cash_ledger | id → 其餘；order_id → id；grant_id → id | id、order_id、grant_id | BCNF；`balance_after_cents` 是衍生值（見 4.3） |
| event_impacts、daily_reference | 整個主鍵 → 唯一的非鍵屬性 | 主鍵 | BCNF |
| **companies** | symbol → name, sector_code, sector…；**sector_code → sector** | symbol | **2NF，不是 3NF**（遞移相依） |
| **trade_fills** | id → 其餘；**buy_instruction_id → buyer_membership_id**；**sell_instruction_id → seller_membership_id**；**created_at → trade_date** | id | **2NF，不是 3NF**（遞移相依） |
| **orders** | (fill_id, membership_id) → side, quantity, price, fee… | id、(fill_id, membership_id) | 價量可由 trade_fills 推導（反正規化，見 4.3） |
| **game_events** | id → payload（JSON，內含 `effects` 陣列） | id | **嚴格來說不符合 1NF**：payload 裡有重複群組 |

不符合 3NF 的四處都是**刻意的**，理由與一致性保證列在 4.3。以 companies 為例：只有 10 列、內容由設定檔 `config/market.php` 同步寫入，產業名稱在每次快照都要顯示；拆出 `sectors(sector_code, sector)` 表在理論上更乾淨，但這兩個欄位永遠由同一份設定一起寫入，不會出現更新異常，所以保留。若產業會被單獨改名，就應該拆表。

### 4.3 刻意的反正規化（及其一致性保證）

| 欄位 | 可由什麼推導 | 為什麼仍保存 | 如何保證一致 |
|---|---|---|---|
| memberships.cash_cents | cash_ledger 的 delta 總和 | 每次下單都要檢查餘額，不能每次加總整本流水帳 | 餘額與流水在**同一筆交易**中更新；觸發器 `cash_ledger_guard_bi` 要求「交易後餘額＝帳戶現金」；稽核 `player_cash_equals_ledger` |
| cash_ledger.balance_after_cents | 前面所有 delta 的累加 | 查帳時可直接看到每筆後的餘額 | 同上；稽核 `ledger_balance_chain` |
| positions | 成交的累計 | 持股與成本每秒都要讀 | 成交與持股在同一筆交易更新；稽核 `player_shares_equal_executions` |
| trade_instructions.reserved_cash_cents | 剩餘股數 × 限價（或漲停價）＋手續費 | 觸發器要以「現金 − 圈存總和」判斷可用現金，每次都重算公式太貴 | 觸發器 `instructions_guard_*`；稽核 `reservation_formula`、`reservations_within_cash` |
| trade_fills.buyer_／seller_membership_id | 買方／賣方委託的 membership_id | 「某人的全部成交」是最常見的查詢之一，有了它可以用索引 `(buyer_membership_id, id)` 直接找，不必先連接 47 萬筆委託 | 撮合時以同一個 INSERT 從委託取值寫入；稽核 `fill_parties_match_instructions` 核對兩欄等於兩張委託的帳戶（12/06 新增，正式資料 23 萬筆 0.5 秒） |
| trade_fills.trade_date | created_at 換成台北日期 | 它是對 `daily_reference` 三欄外鍵的一部分，讓「成交一定有當日參考價」由外鍵保證 | 撮合時由同一個時間計算；觸發器以它取當日參考價檢查漲跌停 |
| 玩家的 orders 與 cash_ledger 列 | trade_fills（每筆成交已有雙方價量與手續費） | 玩家要看自己的成交與流水帳 | 成交時同一筆交易寫入；稽核 `one_statement_row_per_player_fill`。**機器人刻意不寫**這兩種列（第 10.2 節），其現金改由 `bot_cash_equals_tape` 從成交表推算核對 |
| companies.sector | sector_code | 見 4.2 | 由設定檔同步，兩欄同時寫入 |
| prices.price_cents（每 5 秒報價） | 該時間點之前最後一筆 trade_fills 的價格 | 走勢圖、排行榜估值、K 線彙總都以 5 秒為單位 | worker 每 5 秒在同一筆交易中寫入 |
| price_bars | prices 與 trade_fills 依分鐘彙總 | 走勢圖不必每次掃描數百萬筆 5 秒報價（第 10.1 節） | 觸發器 `prices_ai`、`trade_fills_ai` 在**同一筆交易**中更新那一分鐘；`Derived::audit` 用 `EXCEPT` 全表比對 |
| fact_trading_daily | trade_fills 依日彙總 | OLAP 報表 | `trade_fills` 的觸發器 `trade_fills_ai` 在同一筆交易累加；`Derived::audit` 全表比對 |
| game_events.payload、companies.profile_json、audit_log.meta（JSON） | — | 內容是「文件」：事件欄位隨規則版本演進，財報一次讀一整份，紀錄每一類的欄位不同；都不會拿來做外鍵或帳務計算（第 10.5 節） | 需要查詢的部分（影響哪支股票、幾 bps）另外正規化到 event_impacts |
| corporate_actions.price_after_cents | price_before × ratio | 讓紀錄自己可讀 | CHECK `price_after_cents = price_before_cents * ratio` |

### 4.4 完整性限制

- **主鍵／外鍵**：65 個外鍵，全部由 InnoDB 強制，包含 trade_fills → daily_reference 的三欄複合外鍵。
- **唯一鍵當業務規則**：`UNIQUE(membership_id, idempotency_key)` 讓同一筆請求重送只成交一次；`cash_ledger.order_id UNIQUE` 讓一筆成交只入帳一次。
- **CHECK**：`cash_cents >= 0`（不能透支）、`price_cents >= 100`、`quantity > 0`、發放金額 100～10,000,000 分；K 線表要求 `low ≤ open, close ≤ high`。
- **CHECK（委託簿）**：`filled_quantity` 介於 0 與 `quantity`；限價單必有限價、市價單必無限價；成交的買方≠賣方、手續費 ≥ 0、價格 ≥ 1 元。
- **防護觸發器**（`database/triggers.sql`）：程式本身已經檢查過，這是**最後一道防線**，就算有人直接下 SQL 也擋得住：

| 觸發器 | 擋下什麼 |
|---|---|
| `instructions_guard_bi` | 新委託圈存的錢超過可用現金、賣出超過未圈存持股、回補超過空單 |
| `instructions_guard_bu` | 已成交／已撤銷的委託被改回來；成交量減少；「已成交」但數量不足；有成交紀錄的委託被改價格或方向；圈存增加超過可用現金 |
| `memberships_guard_bu` | 現金降到低於掛單圈存的總額 |
| `cash_ledger_guard_bi` | 流水帳的「交易後餘額」與帳戶現金不一致（代表有遺失或重複的更新） |
| `trade_fills_guard_bi` | 成交價超出當日漲跌停（取到升降單位內）、不在升降單位格點上，或比任一方的限價更差 |
| `competitions_clock_guard_bu` | 市場時間倒退 |

  `tests/trading.php` 逐一用直接寫 SQL 的方式嘗試這些違規，確認都被拒絕。
- **一致性稽核**（`src/IntegrityAudit.php`）：16 條唯讀查詢，各自計算「違規列數」，例如流水加總＝現金、持股＝成交累計、委託成交量＝成交表加總、圈存金額符合公式、成交都在漲跌停內、委託簿沒有交叉。測試結束與正式環境都可以跑，健康時全部為 0。
- **觸發器（衍生資料）**：`prices_ai` 把新報價併入那一分鐘的 K 線；`trade_fills_ai` 更新成交量與資料倉儲的事實表（第 10.1 節）。

### 4.5 索引設計

除主鍵外共有 61 個次要索引（含外鍵與 UNIQUE 自動建立的）。下表列出為特定查詢設計的索引；其餘主要是外鍵所需的索引。

| 索引 | 欄位 | 服務的查詢 | 依據 |
|---|---|---|---|
| `trade_instructions.book` | (symbol, status, order_type, side, limit_price_cents, id) | 撮合時找對手最佳掛單：`WHERE symbol=? AND status='pending' AND side=? ORDER BY limit_price_cents, id … FOR UPDATE` | 等值欄位在前、排序欄位在後，排序直接沿索引讀，不需 filesort；也就是「價格→時間優先」 |
| `trade_instructions.membership_id_2` | (membership_id, status, symbol) | 防護觸發器每次都要加總某會員「掛單中」的圈存與股數；「我的未成交委託」 | 觸發器逐列執行，必須是索引查找 |
| UK `trade_instructions(membership_id, idempotency_key)` | — | 冪等檢查 | UNIQUE 同時是業務規則（第 6 節） |
| `trade_fills.competition_id` | (competition_id, symbol, id) | 每檔股票的最後成交價：`ORDER BY id DESC LIMIT 1` | 反向讀一列就停 |
| `trade_fills.competition_id_2` | (competition_id, symbol, trade_date) | 三欄外鍵；某檔某日的成交（第 8.2 節 Q1） | 等值查找，成本 2,034 對全表掃描 16,385 |
| `trade_fills` 的時間索引 | (competition_id, symbol, created_at) | 走勢圖各時間區間的成交量 | 加入前依時間要掃全表（附錄 A.3） |
| `trade_fills.buyer_／seller_membership_id` | (membership_id, id) | 某人的成交、CSV 匯出 | 搭配 4.3 的反正規化欄位 |
| UK `market_batches(competition_id, slot_at)` | — | 最新一批、某時間範圍的報價 | `LIMIT 1` 取最新／最早只要 0.4–2 ms（第 8 節） |
| `price_bars(competition_id, bucket_at)` | (competition_id, bucket_at) | 潮汐指數：依時間讀所有公司的 K 線 | 主鍵以 symbol 開頭，無法依時間範圍掃描；47.7 → 34.7 ms（第 8.1 節） |
| `game_events.competition_id` | (competition_id, active_at) | 最新 100 則消息 `ORDER BY active_at DESC, id DESC` | 原本 filesort 全部事件，改成反向索引掃描：20.1 → 0.62 ms（第 8.1 節） |
| UK `game_events(actor_user_id, idempotency_key)` | — | 管理員重送同一則事件只發布一次 | 排程新聞在市場鎖下依 `next_event_at` 產生，不會重複 |
| `orders.membership_id` | (membership_id, created_at) | 玩家的成交明細分頁 | |
| UK `api_keys.token_hash` | — | 每個 Agent 請求的身分驗證 | 以雜湊值查找，不存明文 |

**刻意不建的索引**（量測後判斷不值得）：

- 走勢圖全部歷史的覆蓋索引 `prices(symbol, batch_id, price_cents)`：只快 2 ms，卻多 13.5 MB；瓶頸是列數，改用彙總表解決（第 8 節）。
- `trade_fills(quantity)`：`quantity >= 50` 的選擇度 36%，回主表的隨機讀取會比循序掃描貴（第 8.2 節）。

### 4.6 檢視表（VIEW）

`database/views.sql` 定義 4 個檢視表，**網站實際透過它們讀取**，所以檢視表的定義就是系統使用中的定義，不是另外寫給報告看的查詢：

| 檢視表 | 內容 | 使用者 |
|---|---|---|
| `v_latest_quotes` | 每家公司最新一批的報價、合理價與產業 | 下面兩個檢視表；ad hoc 查詢 |
| `v_account_equity` | 每個帳戶的現金、持股市值、空單鎖定款與負債、補助款、總資產（以最新報價估值） | 機器人資產列表（`GameService::bots`）；測試以它核對排行榜 |
| `v_public_tape` | 每筆成交與買賣雙方的顯示名稱、是否為機器人 | 首頁「市場成交」（`GameService::trades`） |
| `v_player_statement` | 玩家每筆成交的公司名稱、金額、手續費與現金變動（連接流水帳） | 成交明細 CSV 匯出（`GameService::tradeStatement`） |

設計考量：

- **「最新」依時間而不是依編號**：`v_latest_quotes` 以 `ORDER BY slot_at DESC LIMIT 1` 找最新一批。補資料工具會替過去的空白插入「編號較大、時間較早」的批次，若用 `MAX(id)` 就會取到舊報價；`tests/views.php` 刻意插入這種批次驗證。
- **可合併的檢視表才放在熱路徑**：`v_public_tape` 與 `v_player_statement` 只有 JOIN，MySQL 會把它們合併進外層查詢（`EXPLAIN FORMAT=TREE` 看不到 Materialize），所以 `WHERE symbol=? ORDER BY id DESC LIMIT 30` 仍然用 `trade_fills` 的索引。`v_account_equity` 含 `GROUP BY`，會被物化成暫存表，所以只用在列數很少的機器人列表；每秒被大量輪詢的排行榜仍用參數化的集合式查詢（第 9.1.1 節），測試確認兩者對每位玩家的結果相同。
- **權限的延伸**：檢視表也能當作「只露出部分欄位」的介面，例如 `v_public_tape` 只有顯示名稱，沒有帳號、Email 等欄位。若將來要開放唯讀帳號給分析工具，可以只 `GRANT SELECT` 這些檢視表。

## 5. 資料庫建置

- 建表 SQL 在 `database/*.sql`；`src/Schema.php` 依序執行，重複跑不會改動既有資料；舊版資料庫由 `bin/upgrade.php` 搬到新結構，對帳無誤才刪舊表。
- 型別選擇：金額一律存**整數分**（BIGINT），避免浮點誤差；時間一律存 UTC（DATETIME），畫面再轉台北時間；字元集 utf8mb4（支援中文名稱）。
- 正式資料庫 `market_sim` 與破壞性測試用的 `market_sim_test` 完全分開，測試程式會先確認自己連到的是 `_test`。
- **安裝環境與課程教學的對照**：課程安裝教學是 Apache Lounge 的 Apache 2.4、windows.php.net 的 PHP（修改 `php.ini` 開啟擴充、設定 `date.timezone`）與 MySQL。本專案用的是同一組元件（Apache 2.4、PHP 8.4、MySQL 8.4），差別在於：三者都註冊成 Windows 服務並設定異常自動重啟（9.2 節）；PHP 以 mod_fcgid 執行並開啟 opcache，才能同時服務上百位訪客（9.1 節）；`php.ini` 開啟的是 `pdo_mysql`；應用程式只用權限限定在兩個資料庫的 `market_app` 帳號，不用 root；時區統一存 UTC，畫面才轉台北時間，所以不依賴 `date.timezone`。

## 6. 交易管理與並行控制

**情境**：同一位玩家在兩個分頁同時按下「買進」，或網路重送同一個請求。若沒有控制，就會出現「遺失更新」：兩筆交易都讀到同一個餘額、都判斷錢夠，最後超支。

**做法**：

1. **悲觀鎖、固定加鎖順序**：下單、撤單、發放資金、事件發布、worker 產生報價，全部先 `SELECT … FROM competitions WHERE id=1 FOR UPDATE`（市場鎖），再鎖該會員的 memberships 列，最後才鎖持股或委託列。每條路徑都按相同順序加鎖，所以不會形成循環等待（死結）。
2. **隔離等級**：InnoDB 預設的 REPEATABLE READ；需要寫入的讀取一律用 `FOR UPDATE` 取得最新值並鎖住。
3. **冪等鍵（exactly-once）**：每筆下單、發放、事件發布都帶 `idempotency_key`，資料庫以 UNIQUE 限制擋下重複。重送同樣內容會回傳原結果，同一個 key 搭配不同內容則回 409。
4. **原子性**：成交、扣款、持股、流水帳在同一個 `BEGIN … COMMIT` 中完成，任何一步失敗就整筆 `ROLLBACK`。
5. **撮合也在市場鎖內**：新委託進來後，在同一筆交易裡依序找對手掛單（`ORDER BY limit_price_cents, id … FOR UPDATE`），每撮合一筆就設一個 **SAVEPOINT**。若某一方在成交當下資源不足（例如掛單者的錢已不夠），只回滾這一筆成交並撤掉那張委託，其餘已完成的成交保留，然後繼續撮合下一張。

**與組員 Tim 的版本比較（樂觀 vs 悲觀並行控制）**：Tim 用 Cloudflare D1（SQLite），D1 只能一次送出一批 SQL，**不能**在交易中途持有鎖。所以他用樂觀並行控制：先讀 `market_state.match_seq`，寫入時 `UPDATE … WHERE match_seq=舊值`，再用一張 `transaction_guard` 表的 CHECK 讓「版本已被別人改掉」的整批寫入失敗後重試。MySQL 支援互動式交易與列鎖，所以我們用悲觀鎖讓所有寫入排隊。前者在衝突少時吞吐量高、但衝突時要重做；後者實作簡單、不會重做，代價是同一時間只有一筆寫入（第 10.2 節的量測顯示每次 worker 出價約占用鎖 100 ms）。

**驗證**（實際用多條 MySQL 連線同時送出請求）：

| 測試 | 驗證內容 |
|---|---|
| tests/concurrency.py | 並行下單不會超支、超賣，也不會重複成交 |
| tests/trading-concurrency.py | 圈存（含手續費）、重複撤單、放空保證金、撤單與「造市商新報價撮合」搶同一筆委託，最後跑一次完整稽核 |
| tests/trading.php | 價格→時間優先、部分成交、不與自己成交、漲跌停、手續費、強制回補，以及 8 種直接寫 SQL 的違規全被觸發器拒絕 |
| tests/market-interventions-concurrency.php | 兩把金鑰同時重送同一事件只產生一筆、鎖等待逾時 |

### 6.1 實際觀察：嚴格兩階段鎖、MVCC、死結與隔離等級（課程第 05 章）

`bin/transaction-demo.php` 在測試資料庫開一張暫存表（A、B 兩列，各 1000），用 2～3 個**真正的 MySQL 連線**（各自一個子程序）依固定時間表送出 SQL，印出每個敘述的開始、結束時間與讀到的值，結束後刪除暫存表。七個情境的實際結果：

| 情境 | 觀察到的結果 | 對應課程概念 |
|---|---|---|
| 兩筆交易都先讀再寫（沒有鎖） | 都讀到 1000、各扣 100，最後 **900**（少扣一次） | 遺失更新 |
| 同樣流程改用 `SELECT … FOR UPDATE` | T2 的讀取**等待 292 ms**，T1 提交後讀到 900，最後 800 | 嚴格兩階段鎖：鎖持有到提交才釋放 |
| T1 改成 500、800 ms 後才提交 | T2 的一般讀取**不等待**、讀到舊值 1000；`FOR SHARE` 讀取等待 494 ms 後讀到 500 | MVCC 一致性讀取 vs. 共享鎖 |
| T1 鎖 A 再要 B、T2 鎖 B 再要 A | InnoDB 偵測到循環等待，T2 收到**錯誤 1213** 被回滾，T1 繼續完成 | 等待圖與死結偵測 |
| 兩筆都先鎖 A 再鎖 B | T2 排隊等待 496 ms，**沒有死結** | 本專案的做法：固定加鎖順序（先市場、再會員） |
| READ UNCOMMITTED vs. READ COMMITTED | RU 讀到未提交、之後被回滾的 1；RC 讀到 1000 | 髒讀 |
| READ COMMITTED vs. REPEATABLE READ | 同一交易讀兩次，中間別人改成 700 並提交：RC 第二次讀到 700，RR 兩次都是 1000 | 不可重複讀 |

第 4、5 列說明了第 6 節「固定加鎖順序」的理由：同樣兩把鎖，順序相反就會死結，順序一致只會排隊。

## 7. 復原管理

- **當機復原（InnoDB redo／undo log）**：實測強制終止 MySQL，服務自動重啟並完成當機復原，沒有遺失已提交的交易。worker 每次 tick 失敗後就丟棄連線，下一次 tick 重新連線；MySQL 持續無法連線時，連續失敗 15 次才退出，由排程在 1 分鐘內重新啟動。12/05 曾發生斷線在交易中途、PDO 仍認為交易進行中，舊版因此每次 tick 都失敗、報價多停約 15 秒；12/06 修正後，`tests/worker-reconnect.php` 直接 `KILL` worker 的連線，約 2 秒恢復報價（舊版不會恢復，測試失敗）。
- **備份**：`scripts/backup.ps1` 每天 04:00 執行 `mysqldump --single-transaction`。它利用 InnoDB 的 MVCC 取得一致性快照，**備份期間網站照常運作、不鎖表**。產出 gzip 壓縮檔（12/06 為 65.7 MB），保留 14 份。
- **還原驗證**：用 `scripts/restore.ps1` 把備份還原到獨立的資料庫，當時的 21 張表逐一比對列數（12/02）。唯一的差異是備份之後 worker 新增的 4 批報價（40 列 prices），使用者數與現金總額完全一致。
- **RPO／RTO**：單靠每日備份最多遺失一天（RPO＝24 小時），還原約需 1 分鐘。MySQL 8.4 的 binary log 已開啟（ROW 格式、保留 30 天），「備份＋重播 binlog」的時間點還原已在測試資料庫演練（7.1 節），RPO 可降到最後一筆已提交的交易。

### 7.1 時間點還原（PITR）演練（課程第 05 章：redo）

`bin/pitr-drill.php` 只能在測試資料庫執行，模擬「備份之後又營運了一段時間，然後有人誤刪資料表」：

1. 先讓市場跑一段時間，用 `mysqldump --single-transaction --routines --triggers` 備份（對應每日備份）。
2. 記下時間 T0，繼續營運：worker 產生報價、玩家從網頁下單、Agent 從 API 下單。記錄此時每張表的 `CHECKSUM TABLE` 當作「正確答案」。
3. **災難**：`DROP TABLE orders, cash_ledger, trade_fills`。
4. 還原備份。此時 31 張表中有 **13 張與正確答案不同**：備份之後的交易全部遺失。
5. 用 `mysqlbinlog --base64-output=DECODE-ROWS --verbose` 解出 T0 到災難前的 ROW 事件，把每個 `BEGIN … COMMIT` 依序重做成一筆交易（INSERT／UPDATE／DELETE 以主鍵比對）。K 線、成交量與事實表這些衍生表不直接重做，而是讓觸發器隨著原始資料重建，和正式系統的維護方式相同。
6. 結果：**31 張表全部與正確答案相同**，K 線與事實表稽核皆為 0。兩次演練分別重做 42 筆交易、6,423 列異動，還原＋重做共 2.9～4.7 秒。

**為什麼不用 `mysqlbinlog | mysql` 直接重播**：應用程式帳號 `market_app` 只擁有兩個資料庫的權限，沒有重播 binlog 需要的 `BINLOG_ADMIN`／`REPLICATION_APPLIER` 權限。這也是刻意的最小權限設計，所以演練改成「解碼成可讀的列異動，再以一般 SQL 重做」，順便讓重做（redo）的內容可以被檢查。

## 8. 查詢處理與最佳化（實驗）

**對象**：走勢圖的「全部歷史」查詢，是負載測試中最慢的請求（單次約 0.3 秒）。

`EXPLAIN ANALYZE` 顯示的執行計畫：

```
Window aggregate (LAG)                         actual rows=53044  time=119..148 ms
 └ Sort: b.slot_at                             actual rows=53044
    └ Nested loop inner join                   actual rows=53044  time=97 ms
       ├ Index lookup on p using symbol         actual rows=53044  (估計 rows=1)
       └ Single-row index lookup on b PRIMARY   loops=53044
```

觀察：最佳化器的估計值（rows=1）和實際值（53,044）差很多，代表統計資料過時；另外 `symbol` 索引不包含 `price_cents`，每列都要回主表再查一次。

在**備份還原出的副本**上比較四種做法（7 次取最佳，不動正式資料庫）：

| 做法 | 時間 | 代價 |
|---|---|---|
| 原始 | 122.9 ms | — |
| `ANALYZE TABLE` 更新統計 | 122.8 ms | 無 |
| 加覆蓋索引 `(symbol, batch_id, price_cents)` | 120.9 ms | 索引多 13.5 MB，建立約 1 秒 |
| `STRAIGHT_JOIN` 強制改由 market_batches 開始 | 約 121 ms | 無 |

**結論**：瓶頸不在「怎麼找到列」，而在「每次都要處理 5.3 萬列」，而且每天還會多 1.7 萬列。索引救不了，所以**沒有採用覆蓋索引**（只會白佔空間）。根本解法是**預先彙總**：把 5 秒報價先算成 1 分鐘 K 線存起來，查詢量就會少 12 倍。這正是資料倉儲的概念，已在第 10.1 節實作：同一個查詢從 328 ms 降到 47 ms。

相對地，索引用得好的例子：取得某檔股票最早／最新一筆報價時，利用 `market_batches(competition_id, slot_at)` 索引加上 `LIMIT 1`，只要 0.4～2 ms，不必掃描全部歷史。

### 8.1 第二輪查詢最佳化（2026-12-05）

先在正式庫用 `SET profiling=1`（market_app 帳號即可）逐一量測每個頁面實際送出的查詢，找出四個問題；修改後把 12/04 的正式備份還原到**測試資料庫**（308 萬筆報價、14 萬筆成交、1.15 萬則事件），新舊程式碼在同一份資料上比較（5 次取最佳）：

| 問題 | 原因（EXPLAIN／profiling） | 做法 | 舊 | 新 |
|---|---|---|---|---|
| 最新事件 `ORDER BY active_at DESC, id DESC LIMIT 100` | 既有索引是 `(competition_id, active_at, expires_at)`，排序鍵對不上，`Using filesort` 排序全部事件 | 新增索引 `events_recent(competition_id, active_at, id)`，改為 `Backward index scan`，讀 100 列就停 | 20.1 ms | **0.62 ms** |
| 首頁快照的 N+1 查詢 | 每家公司各查一次可用股數（4 個查詢）與 60 筆走勢（1 個查詢），另外現金又查兩次 | `TradingEngine::resources` 一次取回全部股票；走勢改成「最近 60 批」一次 JOIN | 97 個查詢、29.7 ms | **33 個查詢、10.8 ms** |
| 走勢圖成交量 | 每次 `GROUP BY` 掃描範圍內全部成交 | 每分鐘成交量表 `fill_volume_1m`（觸發器維護），頭尾不完整的分鐘仍讀原始成交 | 1 日 31.8 ms | **18.6 ms** |
| 全部歷史（1 小時間隔） | 讀 25.9 萬根 1 分鐘 K 線再彙總 | 1 小時 K 線表 `price_bars_1h`，整小時讀它，頭尾不完整的小時讀分鐘 K 線 | 235 ms | **24.8 ms** |
| 潮汐指數（1 日） | 依時間讀所有公司的分鐘 K 線，主鍵 `(competition, symbol, time)` 無法依時間範圍掃描 | 新增索引 `bars_time(competition_id, bucket_at)` | 47.7 ms | **34.7 ms** |

正確性：`tests/history-bars.php` 在同一個一致性快照中比對「彙總表路徑」與「原始資料路徑」的完整 JSON（K 線、缺口、成交量）。在還原的正式資料上 300 組隨機查詢逐位元相同（合計 18.1 s 對 71.5 s）；另在測試庫以真實的 tick 產生 4 天、含數小時停機、30 秒與 60 秒間隔、不規則間隔的資料，三組亂數種子共 1,081 組查詢也全部相同。三張彙總表各有 `EXCEPT` 全表稽核，結果皆為 0。

量測時也發現一個隱藏問題：升級時原本只檢查「彙總表是否為空」來決定要不要回填，若彙總表殘留舊資料就不會重建。改為比對總數（報價筆數＝分鐘 K 線 `SUM(n)`＝小時 K 線 `SUM(n)`；成交筆數與股數＝每分鐘成交量的加總），只花 0.7 秒，不一致就在市場鎖內重建。

**後來改做的（2026-12-08）**：潮汐指數的 1 小時以上間隔也改讀小時 K 線（627 → 12 ms），代價是指數 K 線的高低點改取「每小時」的開盤與收盤，不再細到每分鐘；指數本來就只用各單位的開收近似高低點，簡單模式的折線只畫收盤，不受影響。見第 10.1.2 節。

### 8.2 課本成本模型 vs. MySQL 最佳化器（課程第 03、04 章）

在正式資料庫（唯讀）用 `information_schema` 取得統計值：`trade_fills` 共 r = 160,839 列、平均列長 121 B、資料 1,187 頁（16 KB／頁），所以每頁約 bfr ≈ 135 列；不同股票 10 檔、不同交易日 4 天。

**Q1：某檔股票某一天的成交明細與買方名稱**

關聯代數（先選擇、再合併，選擇條件下推到成交表）：

π<sub>name, price, quantity</sub>( σ<sub>symbol='NOVA' ∧ trade_date='2026-12-05'</sub>(trade_fills) ⋈<sub>buyer_membership_id = id</sub> memberships ⋈<sub>user_id = id</sub> users )

- **選擇度估計**：課本的均勻分布假設得到 r ÷ (10 × 4) ≈ 4,021 列；實際是 **1,937 列**（今天才過半天）。MySQL 的估計也是 1,937，因為對等值範圍它會實際「探查索引」（index dive），不是只用平均值。
- **存取方法比較**（`EXPLAIN ANALYZE`，5 次取最佳）：

| 方法（課本代號） | MySQL 成本 | 時間 |
|---|---|---|
| 複合索引 `(competition_id, symbol, trade_date)` 等值查找＋主鍵查會員、使用者（S6＋J2 索引巢狀迴圈）— 最佳化器的選擇 | 2,034 | 3.12 ms |
| 強制全表掃描（S1 線性搜尋）＋雜湊合併 | 16,385 | 20.15 ms |
| 同一個索引＋雜湊合併 | — | 2.39 ms |
| 強制用只有前綴可用的 `(symbol, created_at)` 索引再過濾日期 | — | 16.59 ms |

  全表掃描要讀 1,187 頁；索引只讀命中的區段。因為成交依時間寫入、主鍵遞增，同一天同一檔的列在實體上相鄰，回主表的成本遠低於課本「每列一次 I/O」的最壞估計。
- **查詢樹的改寫**：`EXPLAIN FORMAT=TREE` 可看到最佳化器把衍生資料表合併進外層、把產業條件推到 `companies`、把日期條件推到成交表，也就是課本的「選擇下推」與「合併衍生表」。

**Q2：`quantity >= 50` 的成交有幾筆** — 沒有適用索引，只能全表掃描（18.3 ms）。選擇度 36%（57,214 列），即使建索引，回主表的隨機讀取也會比循序掃描貴，所以不建。

**除法（÷）：「每個產業都買過」的交易者** — 用兩種 SQL 表達：雙重 `NOT EXISTS`（不存在一個產業是他沒買過的）216 ms，`GROUP BY … HAVING COUNT(DISTINCT sector) = 5` 213 ms。目前結果只有 5 個市場機器人；Demo 時有更多玩家會更有意思。

### 8.3 B+ 樹的階數與高度（課程第 02 章）

InnoDB 的資料與索引都是 B+ 樹（主鍵即叢集索引）。在正式資料庫上，以「3,000 次點查詢前後 `Innodb_buffer_pool_read_requests` 的差值 ÷ 3,000」估計每次查詢讀了幾頁（7 次取最小）：

| 查詢 | 每次讀取頁數 | 解讀 |
|---|---|---|
| `companies` 主鍵（10 列） | 1.00 | 整張表一頁，樹高 1 |
| `trade_fills` 主鍵（16 萬列） | 3.0 | 樹高 3 |
| `prices` 主鍵（311 萬列） | 3.35～3.39 | 樹高 3（部分查詢跨頁） |
| `trade_fills` 次要索引、覆蓋查詢 | 3.01* | 次要索引本身也是 3 層 |
| 次要索引 → 回叢集索引取整列 | 7.07* | 3＋3＋1：兩棵樹各走一次，這就是覆蓋索引省下的成本 |

\* 關閉最佳化器的索引探查（`eq_range_index_dive_limit=1`）後的值；開啟時多出約 4 頁，是最佳化器估計列數時自己讀的。

**理論值**：課本公式 p·P<sub>b</sub> ＋ (p−1)·V ≤ B，以 B = 16,384、指標 4 B、鍵 13 B 計算，內部節點階數 p ≤ 964。InnoDB 每筆紀錄還有約 5 B 標頭，`trade_fills` 主鍵（8 B）內部節點實際約可放 900 個子節點：1,187 個葉節點 → 2 個內部節點 → 根，共 3 層，與量測相符。`prices` 葉節點 10,991 頁（每頁約 283 列），內部節點約 700 階，3 層樹最多可容納約 700² × 283 ≈ 1.39 億列，以每天 17 萬筆報價計約 800 天後才會長到第 4 層。

### 8.4 稽核查詢的最佳化（2026-12-04）

同時發現稽核 `filled_quantity_equals_fills` 在 15 萬筆委託上要跑超過 10 分鐘：子查詢 `buy_instruction_id=i.id OR sell_instruction_id=i.id` 讓 MySQL 無法使用索引。改為把成交表依買方、賣方各掃一次（`UNION ALL` 後 `GROUP BY`）再與委託表連接，結果相同，正式資料上降到約 0.7 秒，當時 14 項稽核合計約 1.2 秒。

## 9. 系統效能與可用性

### 9.1 多人同時在線

原本使用 PHP 內建伺服器，它一次只能處理一個請求。改為 **Apache 2.4 ＋ mod_fcgid（最多 32 個 php-cgi 並行）＋ opcache**。用 `tests/load-test.py` 模擬每秒輪詢一次的訪客（與網頁行為相同）：

| 同時在線 | 舊伺服器 中位數／p95 | Apache 中位數／p95 | Apache 吞吐量 |
|---|---|---|---|
| 50 人 | 1.4 s／12.5 s | **41 ms**／1.0 s | 47 req/s |
| 100 人 | 2.7 s／16.5 s | **45 ms**／1.1 s | 90 req/s |
| 150 人 | 4.2 s／10.4 s | **48 ms**／1.3 s | 126 req/s |

### 9.1.1 寫入負載與架構調整（2026-12-05）

9.1 只測了唯讀輪詢。Demo 時全班同學加上幾個 Agent 會同時下單，所以另寫 `tests/load-write.php`：N 個玩家程序每秒讀一次快照、每 3 秒下一張市價單，同時有一個 worker 在跑。測試資料庫和正式站共用同一台 MySQL，所以這個工具把同時連線數上限設為 40，並且在剩餘連線少於 60 時拒絕執行。

剖析後找到三個瓶頸：

| 問題 | 原因 | 調整 |
|---|---|---|
| 排行榜 N+1 | 每位成員各查一次空單（`shortPositions`），150 位成員時每次輪詢要 177 個查詢；每個人每秒都輪詢，總負載與「人數²」成正比 | 改為**一個集合式查詢**：持股、空單（鎖定款－負債）、補助款各用一個 `GROUP BY` 子查詢彙總後 `LEFT JOIN` |
| 每次輪詢重算公共資料 | 行情、委託簿、指數、排行榜、新聞、成交紀錄對每個人都一樣，卻每次都重算 | 快照拆成**公共部分**（每次報價批次算一次，放在共用檔案快取）與**個人部分**（帳戶、委託，每次查）。下單、取消、新報價批次、新聞、發放資金都會在 commit 後清除快取；TTL 2 秒只是競態的上限。快取鍵包含資料庫名稱，測試資料不會混進正式站 |
| worker 持有市場鎖太久 | 每個 tick 有 400–600 個小查詢；其中「最新成交價」與「漲跌停帶」被重複查數百次，動能機器人每檔股票對整段報價歷史做 filesort | 同一個 tick 內記住最新成交價與漲跌停帶（每筆成交都經 `settle()`，所以會即時更新）、近 5 次報價一次讀完、10 筆報價改為一個多列 `INSERT`；造市商改價時，連續的原地改單合併成一個 `UPDATE … CASE … ORDER BY FIELD(id, …)`（約 86 句變成 12 句）。防護觸發器仍然逐列、依計畫順序檢查，而且每一列都看得到前面列的新值，所以「先縮單再加單」的保證不變（已用「先加後縮會被擋下」的反例驗證） |

測試資料庫還原正式備份後（157 位成員、40 人同時交易、30 秒）：

| 指標 | 調整前 | 調整後 |
|---|---|---|
| 單次快照查詢數（150 位成員） | 202 | 24（未快取）；快取命中時只剩個人部分 |
| 快照延遲 p50／p95 | 32–40／52–67 ms | **6.6–7.1／16–18 ms** |
| tick（持有市場鎖）p50 | 213–235 ms | **164–187 ms** |
| 下單 p50 | 15–18 ms | 15 ms（p95 主要是在等 tick 釋放鎖） |

`tests/snapshot-cache.php` 驗證：每種觀看者（匿名、持股、放空）的快取結果都與未快取逐欄相同；排行榜權益等於各玩家自己的投資組合權益；寫入後快取會被清除；新報價批次會讓舊值失效。

部署之後透過 Apache 重測 9.1 的唯讀情境：150 位訪客每秒輪詢，p50 從 48 ms 降到 **18 ms**、p95 從 1.3 s 降到 **50 ms**，p99 74 ms，零錯誤。測試期間另有 40 人在測試庫同時交易。

MySQL 設定也一併調整：`innodb_buffer_pool_size` 從預設 128 MB 調到 1 GB（正式資料約 0.6 GB，可以整個放進記憶體；之前「最新成交價」這種單列查詢會因為讀磁碟而要 2 ms），`max_connections` 從 151 調到 300。

### 9.2 自動恢復

過去 11/16～12/01 曾停機 7 次、合計約 284 小時，原因是每次都要有人手動啟動。現在：

| 元件 | 機制 | 實測恢復時間 |
|---|---|---|
| MySQL | Windows 服務，異常終止自動重啟 | 自動重啟＋當機復原 |
| Apache | Windows 服務，異常終止自動重啟 | 6 秒 |
| worker | 排程工作，每分鐘檢查 | 50 秒 |
| 孤兒 MySQL 程序擋住重啟 | watchdog 排程優雅關閉後重啟 | 約 106 秒恢復報價 |

## 10. 進階主題

### 10.1 資料倉儲：1 分鐘 K 線彙總表（已實作）

**設計**：`price_bars_1m(competition_id, symbol, bucket_at, open, high, low, close, n, first_at, last_at, gap_inside)` 是事實表，公司（companies）與時間（分鐘）是維度。主鍵 `(competition_id, symbol, bucket_at)` 同時就是查詢用的叢集索引。`prices` 仍是唯一的真實來源，K 線表是可以隨時重建的衍生資料。

**怎麼維持一致**：

- `prices` 上有 AFTER INSERT／UPDATE／DELETE 三個觸發器，呼叫預存程序 `refresh_minute_bar`（量測當時叫 `refresh_price_bar_1m`），從原始報價**重算**該股票那一分鐘（最多 12 筆），再由 `refresh_hour_bar` 用那一小時的分鐘 K 線重算小時 K 線，不是累加。所以不論插入順序、補資料或刪除，結果都和重算一致。
- 觸發器和寫入報價在**同一筆交易**裡執行，worker 提交後 K 線立即可見，不會有「報價有了、K 線還沒更新」的中間狀態。
- `Derived::audit()`（量測當時叫 `HistoryBars::audit`）用 `EXCEPT` 把整張表和重新彙總的結果互相比對。正式資料 49,920 根 K 線、57.8 萬筆報價，**差異 0**；手動竄改一列後稽核立即抓到，`Derived::rebuild()` 可以重建。
- 結構升級時若資料表是空的，會在持有市場鎖的情況下一次回填全部歷史。

**查詢改寫**：間隔為整分鐘倍數（60 秒以上）時改讀 K 線表；5 秒、30 秒仍讀原始報價。查詢範圍若切在分鐘中間，頭尾兩個不完整的分鐘仍從原始報價計算，其餘整分鐘才讀彙總表，所以結果與原本的查詢**完全相同**。`tests/history-bars.php` 在同一個一致性快照（`START TRANSACTION WITH CONSISTENT SNAPSHOT`）中，用隨機範圍、隨機秒數與微秒、隨機間隔比對兩種路徑的完整 JSON 輸出。

| 量測（正式資料，12/02） | 原始報價 | K 線表 |
|---|---|---|
| 「全部歷史」1 小時 K 線，資料庫端 | 328 ms | **47 ms** |
| 同上，經 Apache 的 API 回應 | 約 350 ms | **約 50 ms** |
| 271 組隨機查詢合計（輸出逐位元相同） | 9.6 s | **2.1 s** |
| 需處理的列數 | 57.8 萬筆報價 | 4.99 萬根 K 線（約 1/12），表大小 5.0 MB |

**延伸（2026-12-05）**：再加一層 `price_bars_1h`（由分鐘 K 線彙總，同一筆交易中維護）與每分鐘成交量（當時是 `fill_volume_1m`，簡化後併入 `price_bars` 的 `volume` 欄，由 trade_fills 的觸發器維護）。間隔為整小時倍數時，查詢由「頭尾原始報價＋頭尾分鐘 K 線＋中間整小時 K 線」組成；小時內的缺口只在標記 `gap_inside` 的小時才回原始報價查。量測見第 8.1 節。

**實作中遇到的兩個問題**（適合在報告中說明「量測→發現→修正」）：

1. **觸發器造成 90 秒鎖住市場**：網站每次啟動都會同步商品目錄，對全部 57.8 萬筆報價執行一次「值不變」的 `INSERT … ON DUPLICATE KEY UPDATE`。MySQL 對這種情況仍會觸發 UPDATE 觸發器，等於呼叫預存程序 57.8 萬次，而且全程持有市場鎖。結果 setup 花了 91 秒，worker 等鎖逾時，正式報價中斷約 90 秒（之後自動恢復）。修正方法是讓觸發器先比較 `OLD` 與 `NEW`，沒有實際變更就跳過，setup 降回 2.9 秒。
2. **LATERAL 子查詢用不到範圍索引**：計算「分鐘內的缺口」時，原本對每個有缺口的分鐘做 LATERAL 子查詢。`EXPLAIN ANALYZE` 顯示，MySQL 對引用外部欄位的條件無法使用 `slot_at` 的範圍索引，每次都掃描 57,843 列，整個查詢反而變成 2 秒。改成先列出有缺口的分鐘，在 PHP 中把相鄰分鐘合併成區間，再用一個多區間條件（`slot_at BETWEEN … OR …`）一次做索引範圍掃描，降到 47 ms。

### 10.1.2 簡化後重做：三層 K 線與精確缺口（2026-12-08）

**發生什麼事**：資料庫簡化（45 → 26 張表）把 `price_bars_1h` 刪掉，分鐘 K 線的觸發器也從「重算」改成「累加」，而且只剩 AFTER INSERT。結果：

- 看一週以上的走勢又變回讀全部分鐘 K 線（每檔 4.3 萬根），第 8.1、10.1 節的最佳化幾乎退回原點。正式站實測「全部歷史」API 回應約 330 ms，潮汐指數約 730 ms。
- 報價被修改或刪除時，K 線不會跟著變；缺口只能定位到「哪一分鐘少了報價」，查詢範圍切在分鐘中間時，頭尾的分鐘會整根算進來。

**重做的方式**（表仍維持精簡，只加回一張）：

1. `price_bars` 加上 `gap_inside`（這一分鐘裡有兩筆相鄰報價隔超過 5 秒），新增 `price_bars_1h`（同欄位，含成交量）。
2. `prices` 上的 AFTER INSERT／UPDATE／DELETE 觸發器呼叫 `refresh_minute_bar`：從原始報價重算那一分鐘，再呼叫 `refresh_hour_bar` 用該小時的分鐘 K 線重算那一小時。成交的觸發器同時累加分鐘與小時的成交量，刪除成交時扣回。大量寫入（重開市場、合股）用 `SET @market_bulk=1` 跳過逐筆重算，寫完整批重建。
3. 查詢由「單位」組成：頭尾不完整的分鐘讀原始報價，完整的分鐘讀 `price_bars`，間隔是整小時倍數時，完整的小時讀 `price_bars_1h`。缺口：相鄰單位之間直接比較；單位內的缺口只對 `gap_inside` 的單位回原始報價，併成多段範圍一次索引掃描（第 10.1 節 LATERAL 教訓）。
4. 開盤、收盤原本用 `GROUP_CONCAT` 排序後取第一個；改成把「第幾分鐘」和價格併成一個整數（`分鐘序號 × 10¹⁰ + 價格`），取 `MIN`／`MAX` 再取餘數，聚合從 33 ms 降到 10 ms 左右。有缺口的單位也在同一個查詢裡用 `GROUP_CONCAT` 列出，不必再算一次。
5. 查詢範圍的微秒：DATETIME 欄位和帶微秒的字串比較時，MySQL 會先把字串**四捨五入到秒**，所以 `slot_at >= '07:56:15.111561'` 會把 07:56:15 那一筆算進來。改用 `CAST(? AS DATETIME(6))` 精確比較。這是新的對照測試抓到的。

**量測**（測試資料庫，`bin/reset-market.php` 產生 30 天、51.8 萬批、518 萬筆報價，和正式站同規模；同一份資料比較簡化版與重做版，5 次取最佳，資料庫端）：

| 查詢 | 簡化版 | 重做後 |
|---|---|---|
| 個股「全部歷史」1 小時 | 250 ms | **9.5 ms** |
| 個股「全部歷史」日 K | 250 ms | **6.5 ms** |
| 個股 7 天、15 分鐘 | 69 ms | **47 ms** |
| 個股 18 小時、1 分鐘 | 19 ms | **12 ms** |
| 潮汐指數「全部歷史」1 小時 | 626 ms | **12 ms** |
| 潮汐指數 7 天、15 分鐘 | 201 ms | **128 ms** |

**正確性**（`tests/history-equivalence.php`）：先對報價做 40 次破壞性改動（刪掉一分鐘內幾筆、刪掉跨小時的一大段、改價、刪掉再倒著補回、整批報價消失），每一次都經過觸發器；之後 `Derived::audit()` 用 `EXCEPT` 比對分 K、時 K、事實表與整批重算的結果，差異 0。再用 300 組隨機範圍（隨機到微秒、隨機間隔、含「全部歷史」）比較「K 線路徑」與「直接掃原始報價」的完整輸出（K 線、筆數、缺口位置、成交量），兩組亂數各約 290 組可比較的查詢全部逐欄位相同（共 240 組走小時 K 線、比對 4,285 個缺口）。最後讓 worker 在測試庫實際跑 2.5 分鐘（187 筆成交），三張彙總表稽核仍為 0；再用 300 組切在成交分鐘中間的範圍比對成交量（合計 20,143 股），全部相同。

### 10.1.1 星狀綱要與 OLAP：「市場分析」頁（課程第 06 章）

K 線表回答的是「某檔股票的價格」；要回答「哪個產業、哪類交易者在買賣」，需要以成交為中心的多維度模型。

**星狀綱要**：

- **事實表** `fact_trading_daily`，粒度為「競賽 × 交易日 × 股票 × 買／賣方 × 交易者類型」，度量為成交筆數、股數、成交值、手續費。
- **維度**：日期 `dim_date`（日 → 週 → 月 → 季 → 年）、公司 `companies`（公司 → 產業；產業直接放在公司表，是星狀而不是雪花狀）、交易者類型（玩家／Agent／機器人）。
- **交易者類型怎麼來**：委託表新增 `channel ENUM('web','api')`，從 API 金鑰下的單記為 `api`。機器人看帳號角色，其餘依 channel 分成玩家與 Agent。舊資料依 `audit_log` 的紀錄回填。

**維護與一致性**：和 K 線表相同的做法。`trade_fills` 的 AFTER INSERT／DELETE 觸發器在同一筆交易中把買方、賣方各累加或扣回一列。`Warehouse::audit()` 用 `EXCEPT` 與重新彙總的結果比對，在還原的正式資料上差異為 0；升級時比對總數，不一致就在市場鎖內重建（約 4.2 秒）。

**OLAP 操作**（網頁「市場分析」，未登入也能看，只有彙總數字）：

| 操作 | 實作 | 時間 |
|---|---|---|
| 上捲／下鑽（roll-up／drill-down） | `GROUP BY c.sector, f.symbol WITH ROLLUP`，用 `GROUPING()` 分辨小計列；點產業小計展開公司 | 約 1 ms |
| 時間階層 | `ROLLUP(month_key, week_start, date_key)`：月 → 週 → 日 | 約 1 ms |
| 切片／切塊（slice／dice） | 期間（全部／7 天／最近一日）與買方類型篩選 | — |
| CUBE | MySQL 沒有 `CUBE`，改寫為 `ROLLUP(產業, 類型) UNION ALL GROUP BY 類型`，得到「產業 × 交易者」交叉表與兩個方向的合計 | 約 1.5 ms |

每張報表都可展開「顯示 SQL」，看到實際執行的查詢、參數與耗時。CUBE 表顯示各類交易者的**淨買超**：每筆成交同時有一買一賣，所以「合計」欄必為 0，這也是一個自然的一致性檢查。`tests/warehouse.php`（22 項）驗證網頁與 API 下單被標成不同類型、事實表與成交逐列一致、ROLLUP 與 CUBE 的合計等於原始成交、竄改後稽核抓得到並能重建。

### 10.2 委託簿市場與市場機器人（整合組員版本的優點）

組員 Tim 用 Workers＋D1 做了另一個版本，價格由委託簿撮合產生。我們把他的優點移植到 MySQL 版本，並保留我們原有的事件系統：

- **合理價（隱藏）**：原本直接決定報價的「事件＋雜訊」模型，改為只推動每檔股票的合理價 `prices.fair_cents`；它每個 tick 會往當日參考價回拉 1% 的差距，並限制在漲跌停內。
- **造市商**：每 5 秒在「最後成交價往合理價拉近 30%」的位置上下各掛 8 檔（0.25%～10%），每檔大小讓「推動 1% 價格約需半個起始本金」。已有成交的掛單不改價，而是撤掉重掛（觸發器 `terms_locked` 也會擋）。
- **其他機器人**：散戶隨機小額市價單、動能派追 6 次報價的趨勢、價值派在偏離合理價 2% 時反向交易、恐慌賣壓在重大利空後拋售 20 秒。它們都是真的帳戶，有現金與持股、付手續費、受所有防護觸發器限制。
- **公開報價**：每 5 秒記錄「最後成交價」到 prices，所以走勢圖、K 線彙總表、排行榜都不用改。

**量測與調整**（測試資料庫模擬）：

| 項目 | 結果 |
|---|---|
| 每次 worker 出價（含 10 檔重新掛單、機器人下單、撮合），正式資料量 | 約 100 ms。第一版 248 ms：每檔股票各查一次「目前有效的事件影響」，在 58 萬筆報價、8 千則事件的正式資料上每次 12.5 ms。改成一次查完 10 檔，並把時間範圍限縮在最近 1 小時（事件最長 2 分鐘），再加上「只在報價真的跨越對手時才撮合、沒變的掛單不更新」後降到約 100 ms。舊版行情 worker 光查事件影響就要約 125 ms |
| 正式資料遷移演練（還原到獨立資料庫） | 遷移 3.4 秒；模擬 1 小時後當時的 14 項稽核全為 0，兩位玩家的現金與持股完全保留 |
| 模擬 2 小時（1,440 次出價） | 10 檔的日漲跌都在 ±10% 內來回，沒有卡在漲跌停；當時的 14 項稽核全為 0 |
| 資料成長 | 原本約 8 MB／小時，改成「機器人之間的成交只寫 trade_fills、不寫 orders 與 cash_ledger」後約 3 MB／小時（約 75 MB／天） |

**過程中稽核抓到的問題**：第一版造市商會「就地改價」以保留掛單的時間優先，但這會讓已部分成交的委託，限價事後被改掉，導致歷史成交看起來比限價還差（稽核 `fills_respect_limits` 一次出現 1,743 筆）。修正方式是：有成交紀錄的委託不能再改價（新增觸發器檢查），造市商改為撤單重掛。這是「讓資料庫自己守住規則」比「只靠程式檢查」更可靠的實例。

### 10.3 市場規則的資料庫實作

價格模型與市場規則的演進（波動參數、事件比重、圖表）放在附錄 A；這裡只整理其中與資料庫設計有關的決定：

| 規則 | 資料庫上的做法 | 為什麼 |
|---|---|---|
| 台股升降單位（10 元以下 0.01 … 1000 元以上 5 元） | `trade_fills_guard_bi` 依同一張表重算漲跌停，並拒絕不在格點上的成交；稽核新增 `resting_orders_on_tick` 檢查掛單；舊的歷史成交早於規則，不檢查 | 規則一旦寫進觸發器，任何寫入路徑都逃不掉。當時誤以為開啟 binary log 後不能建立預存函式，所以把表直接寫在觸發器裡；後來（12/05）發現只要宣告 `READS SQL DATA` 就可以，事實表的 `trader_type_of` 就是這樣建的 |
| 有效期別 ROD／IOC／FOK | `trade_instructions.time_in_force`（NULL 代表舊資料，依委託類型推定）；市價 ROD 以漲停價圈存（`protect_price_cents`），觸發器與稽核都改用 `COALESCE(limit_price_cents, protect_price_cents)` | 新欄位可為 NULL，舊資料不需遷移就有明確意義 |
| 基本面與長期價值會累積小數 | `prices.anchor_cents`、`trend_bps`、`companies.long_run_cents` 用 DECIMAL | 每 5 秒的衰減不到 1 bps，用整數會被捨入成永遠不動 |
| 停機空白補模擬報價 | 只寫 prices（不寫成交、委託、現金），`history_backfills` 記錄每段空白的範圍、筆數與亂數種子 | 模擬資料可追溯、可重現、可刪除重畫（`--redo`），且不影響帳務與稽核 |
| 公司規模 | `companies.shares_outstanding`；市值不存欄位，查詢時以「股數 × 最新報價」算出 | 市值是衍生值，存下來就會和報價不一致 |

### 10.4 公司行動：反分割（併股）與機器人現金下限（2026-12-06）

**問題（正式資料唯讀統計，2026-12-06）**：價格模型 v4 上線後市場已經穩定（成交價與合理價平均只差 9–15 bps，12/3 起每天參考價變動在 ±3% 內），但舊引擎時期留下的跌幅讓四檔股票只剩開盤價的 5–37%：SUN 3.41 元、CHIP 13.95 元、MORI 15.15 元、TASTE 21.00 元。依台股升降單位，一檔在這些價位是 24–36 bps，其他股票是 11–19 bps。結果是：

- 雜訊被放大：MORI 的波動設定只有平均的 85%，一分鐘標準差卻是 GRID 的兩倍多；
- 價差至少一檔，一次買賣來回的成本約 0.3%，是手續費的好幾倍；
- 長期價值已經跟著跌到目前水準，不會自己回升。把它直接改回開盤價也不行：價格會在幾週內可預期地漲好幾倍，玩家可以輕鬆套利。

**作法：反分割**（`src/CorporateActions.php`、`bin/reverse-split.php`）。依真實市場的做法，把每 k 股合併成 1 股、價格乘以 k，任何人的權益都不變：SUN 20 股併 1 股（68.20 元）、CHIP 與 MORI 5 股併 1 股（約 70、76 元）、TASTE 4 股併 1 股（84 元）。新價位落在 50–100 元區間，一檔 0.1 元等於 12–15 bps。

一個股票在一筆交易內完成，持有市場鎖（`competitions FOR UPDATE`）：

1. 取消這檔股票所有未成交委託，釋放圈存。真實交易所在分割時也會這樣做，因為舊價格和舊股數已經失去意義。
2. 持股與空單除以 k，不足 k 股的零股以最後成交價現金結算（cash in lieu），由造市商承接。空單的零股視為向造市商回補，依比例釋放鎖定的放空所得與保證金（與 `TradingEngine` 部分回補的算法相同）。造市商自己剩下的不足 k 股註銷，並記錄在 `retired_shares`。
3. 現金變動寫入 `cash_ledger`，新類型 `corporate_action`，以外鍵指回 `corporate_actions`。
4. 跟這檔股票價格有關的資料都乘以 k：全部歷史報價、合理價、基本面、1 分鐘與 1 小時 K 線、每日參考價、開盤價、長期價值；虛構發行股數則除以 k，所以市值、潮汐指數與圖表都保持連續。`MarketCatalog::sync` 每次啟動會從 `config/market.php` 重設發行股數，因此改成除以 `corporate_actions` 累計的倍數。

**原始紀錄不改寫**。成交紀錄（`trade_fills`）與玩家對帳單（`orders`）保留成交當時的單位，跟真實券商的對帳單一樣。改用兩張表記錄單位在哪裡改變：

- `corporate_actions`：倍數、前後價格、分界點（`last_fill_id`、`last_order_id`、`last_batch_id`、`effective_at`）、取消委託數、零股現金與註銷股數。CHECK 確保 `price_after = price_before × ratio`。
- `corporate_action_entries`：每個帳戶的前後持股、空單、成本與零股現金。CHECK 確保分割後的數量不會變多。

一致性稽核因此改寫三條：

- `player_shares_equal_executions`、`player_shorts_equal_executions`：持股 = 最近一次公司行動記下的數量 + 分界之後的對帳單。
- `bot_cash_equals_tape`：機器人現金 = 初始資金 + 成交紀錄 + 零股現金。
- `fills_inside_daily_limit`：分界之前的成交價乘上之後各次分割的倍數，再跟（已換算的）參考價比較。

圖表的成交量讀自原始成交紀錄，所以在查詢時把分割前的股數除以 k。

**K 線觸發器**：重算歷史報價會讓 `prices_bar_au` 對 32 萬列各跑一次 `refresh_price_bar_1m`。觸發器改為在 session 變數 `@market_rescale` 有值時跳過，再由同一筆交易直接把 K 線乘以 k。結果相同，而且不需要 DDL，所以不必在交易中間刪除、重建觸發器。

**演練**（`bin/reverse-split.php` 預設只演練，結束時 rollback；加上 `--apply` 才寫入）：在還原的正式備份上（12/6 12:09），四檔各約 2.8–6 秒，每檔重算 319,402 筆報價。在交易內檢查：每個帳戶的「持股市值 + 空單鎖定 + 現金」前後相同，唯一的差額是造市商註銷的零股（共 NT$180.42）；15 條一致性稽核為 0。正式套用到測試資料庫後再檢查：

- 1 分鐘、1 小時 K 線與成交量摘要表逐筆比對都是 0；
- 之後 60 個 tick 撮合正常，SUN 買賣價 66.50／66.60 元（一檔 15 bps）；
- 日線收盤價前後連續。

`tests/corporate-actions.php`（62 項）涵蓋：零股現金、空單部分回補、委託取消、K 線與參考價換算、稽核、分割後繼續交易，以及以下的機器人現金下限。

**正式套用（2026-12-06 14:49）與一次事故**：

- 套用前先備份，接著在正式資料庫演練一次（每檔約 8 秒，權益檢查與稽核都通過），再加上 `--apply` 套用（每檔約 3 秒）。
- 事故經過：套用後最初幾個 tick，`TradingEngine::lastPrice` 仍然取「最後一筆成交」，也就是舊單位的價格，於是 SUN 被發布為 3.39 元，造市商的中心價被拉到跌停附近，直到新單位的成交出現才恢復，約 20–40 秒。測試資料庫的驗證只看了 60 個 tick 之後的結果，所以沒有發現。
- 影響：偏離合理價 1% 以上的成交只發生在機器人之間（造市商約 −NT$490），沒有玩家的成交，也沒有觸發強制回補。所有玩家的權益與套用前相差都在 ±0.5% 以內，屬於一般市場波動。
- 修正：`lastPrice` 改為只採用最近一次公司行動之後的成交，否則採用（已換算的）最新報價。`tests/corporate-actions.php` 新增兩項：併股後的最後價格，以及併股後第一個 tick 的發布價格都必須是新單位；未修正的程式會讓這兩項失敗。

**價值派機器人的現金下限**：價值派原本只檢查「持股不超過起始的兩倍」，沒有檢查現金；10 檔都能加碼時總額超過它的資金，結果把現金花到只剩 2.8%，之後只能賣不能買，市場少了一個雙向交易的角色。現在動能派與價值派的可用現金低於起始資金 25% 時就停止買進，賣出仍然可以補回現金（`MarketBots::BUY_CASH_FLOOR_PCT`）。上線兩小時後發現這還不夠：價格大多貼著合理價，很少高出 2%，所以價值派既不能買也賣不出去，一直閒置。因此再補一條：現金低於下限時，持股超過起始部位的股票只要價格不低於合理價就賣出一些，直到現金回到下限以上（`MarketBots::needsCash`）。

### 10.5 NoSQL 對照（課程第 07 章）

**CAP 與一致性的選擇**：本系統是單一 MySQL 節點，沒有網路分割的問題，所以同時有一致性與可用性。若要擴充成多節點，帳務（現金、持股、成交）必須選 **CP**：寧可暫停交易，也不能讓兩個節點各自扣款。反過來，「市場分析」頁的資料探勘結果本來就快取 60 秒（10.6 節），屬於 **BASE／最終一致**：大家看到的可能是一分鐘前的結果，但伺服器不會因為很多人同時打開而被拖垮。同一個系統裡，依資料的性質選擇不同的一致性等級。

**四類 NoSQL 對應到本專案的資料**：

| 類型 | 代表產品 | 本專案中最像的資料 | 我們的做法 |
|---|---|---|---|
| 鍵值 | Redis | 分析結果快取、登入節流計數 | 快取用檔案＋檔案鎖（`ResultCache`），計數也存快取檔 |
| 文件 | MongoDB | 市場事件：每則新聞欄位不固定、會隨版本增加 | `game_events.payload` 存 JSON，要查詢的欄位正規化到 `event_impacts` |
| 寬欄／時間序列 | Cassandra | 每 5 秒一批的報價 | `prices` 與 K 線表的主鍵 `(competition, symbol, time)` 就是「分區鍵＋排序鍵」的設計 |
| 圖形 | Neo4j | 誰跟誰成交過、競爭對手關係 | 遞迴 CTE |

`bin/nosql-demo.php` 在正式資料庫上（唯讀）把同一個問題用 SQL 回答，並列出對應的 MongoDB 或 Cypher 查詢：

1. **schema-on-read**：11,620 則事件中，11,576 則有 21 個欄位（規則第 2～4 版，含 `effects` 陣列），44 則是第 1 版的 18 個欄位、沒有 `effects`。同一欄位裡並存兩種形狀的文件，舊資料不必遷移，這就是文件資料庫的彈性（40 ms）。
2. **JSON_TABLE ≈ MongoDB `$unwind`**：把每則事件的 `effects` 陣列攤平成列，統計直接影響 36,500 筆（平均 37.2 bps）、競爭對手影響 3,802 筆（22.9 bps），47 ms。
3. **正規化 vs. 文件**：「每檔股票被新聞影響幾次」用 `event_impacts` 表 39.8 ms，直接解析 JSON 59.4 ms，兩者結果完全相同。查詢頻繁的欄位正規化，換來索引與更快的彙總；文件資料庫若要一樣快，要替陣列欄位建多鍵索引。
4. **圖形查詢**：把「同一筆成交的買方與賣方」當成邊，用遞迴 CTE 從一位玩家出發做廣度搜尋，計算其他交易者離他幾手（對應 Cypher 的 `shortestPath((me)-[:TRADED_WITH*..4]-(other))`），約 300 ms。目前正式站只有一位真人玩家，所以只有機器人與他相連；Demo 時多人交易，這張圖才會真正有結構。遞迴 CTE 沒有「已拜訪」集合，只能用路徑字串避免繞圈，所以會列舉所有路徑；機器人與每個人都成交過，路徑數會隨深度暴增。圖形資料庫用相鄰指標與 BFS 的 visited 集合解決，這正是它擅長的工作。

### 10.6 資料探勘：「市場分析」頁下半部（課程第 08 章）

市場本身就是資料：新聞、每分鐘價格、每筆委託。五種方法都以 SQL 取出資料（視窗函數 `LAG`、`STDDEV_POP`、`GROUP_CONCAT`），在 PHP 計算模型，頁面同時顯示 SQL 與耗時。下表數字為 2026-12-05 10:32 的正式備份還原到測試資料庫後的結果：

| 方法 | 問題 | 結果 |
|---|---|---|
| **迴歸**（預測） | 新聞宣稱的影響（impact_bps）能預測實際漲跌嗎？ | n = 3,667。新聞後 1／5／30 分鐘的斜率 3.13／2.05／0.22，R² 0.27／0.06／0.00：短期過度反應、之後逐漸被雜訊與其他新聞蓋過（198 ms） |
| **異常偵測** | 哪一分鐘的漲跌不尋常？ | 對每檔股票的 1 分鐘報酬計算 z 分數，\|z\| ≥ 4 列為異常，並附上當時的新聞與主動成交的交易者類型。例如 GRID 一分鐘 +343 bps（z = 5.3），同時有「全球貿易協定」新聞；也有幾筆找不到新聞的異常（143 ms） |
| **階層式分群** | 股價一起動的公司，是同一個產業嗎？ | 58 個小時的報酬算出 Pearson 相關矩陣（熱圖），平均連結法合併成 5 群，與真實產業比對的純度 60%。全市場新聞讓所有股票一起動、競爭對手新聞造成負相關，所以不會完全等於產業（6 ms） |
| **k-means** | 交易者有哪幾種風格？ | 每位近 24 小時下過至少 3 張單的交易者，取下單頻率、平均股數、市價單比例、撤單比例、買進比例、放空比例、交易檔數，標準化後分成 k = 3 群（最遠點初始化，可重現）。需要至少 6 位交易者 |
| **關聯規則** | 買了 A 的人也會買 B 嗎？ | 每位玩家／Agent 買過的股票是一個購物籃，計算兩兩規則的支持度、信賴度與 lift。至少要 5 個購物籃，目前正式站只有 2 個，Demo 時才會有結果 |

**為 Demo 的多人連線設計**：Demo 時全班同學與數個 Agent 會同時連線。分析頁是公開頁面，若 50 人同時打開，k-means 這類較重的計算（約 0.7 秒）不能每人各算一次。`ResultCache` 把每種報表的結果存成檔案，60 秒內直接讀；過期時用檔案鎖讓**只有一個請求重新計算**，其他請求等它寫完再讀。OLAP 報表本身只要 1 ms 左右，不需要快取。資料不足時（例如分群需要 6 位交易者），頁面會說明還差多少，而不是顯示錯誤。`tests/mining.php` 建立 6 位玩家下單後，驗證規則的 lift 計算、k-means 的群大小加總、相關矩陣對角線、異常的 z 分數門檻與快取的過期重算。

## 11. 事故與教訓

開發與營運期間遇到的真實問題。共同點是：**大多數由量測或稽核發現，修正後都補上了測試或資料庫限制，讓同樣的錯誤不會再發生。**

| 日期 | 現象 | 怎麼發現 | 根本原因 | 修正 | 防止再發生 |
|---|---|---|---|---|---|
| 12/01 前 | 11/16～12/01 停機 7 次、共約 284 小時 | 報價時間軸的空白 | 每次開機都要有人手動啟動 | MySQL、Apache 註冊為服務，worker 排程每分鐘檢查（第 9.2 節） | 補資料工具把空白補上並記錄（附錄 A.2） |
| 12/01 | MySQL 無法重啟，報價停止 | worker 錯誤日誌 | 孤兒 mysqld 程序仍占用資料檔 | watchdog 先優雅關閉孤兒程序再重啟服務 | 排程每分鐘檢查 |
| 12/02 | 造市商留下的成交價比限價還差，共 1,743 筆 | 稽核 `fills_respect_limits` | 造市商「就地改價」保留時間優先，但已部分成交的委託限價被事後改掉 | 改成撤單重掛 | 觸發器 `instructions_guard_bu`：有成交紀錄的委託不能改價、改方向（第 10.2 節） |
| 12/02 | setup 執行 91 秒，市場被鎖住、報價中斷約 90 秒 | 正式環境的中斷 | 值不變的 `INSERT … ON DUPLICATE KEY UPDATE` 仍會觸發 UPDATE 觸發器，57.8 萬次預存程序呼叫都在市場鎖內 | 觸發器先比較 OLD／NEW，沒有變化就跳過；setup 降到 2.9 秒 | 第 10.1 節 |
| 12/02 | 走勢圖查詢反而變成 2 秒 | `EXPLAIN ANALYZE` | LATERAL 子查詢引用外部欄位時，MySQL 不能用範圍索引 | 先列出區間，再用多區間條件一次索引掃描（47 ms） | 第 10.1 節 |
| 12/04 | 一致性稽核在 15 萬筆委託上跑超過 10 分鐘 | 正式環境執行 | `buy_instruction_id=i.id OR sell_instruction_id=i.id` 讓 MySQL 無法使用索引 | 改成依買方、賣方各掃一次再 `UNION ALL`；0.7 秒 | 第 8.4 節 |
| 12/02 | 還原到檢查用資料庫時觸發器失敗 | 還原演練 | 備份中的觸發器帶有 `DEFINER=market_app`，還原帳號沒有該權限 | `restore.ps1` 還原到非正式資料庫時移除 DEFINER | 還原腳本 |
| 12/05 | 彙總表殘留舊資料時升級不會重建 | 量測查詢最佳化時 | 升級只檢查「彙總表是否為空」 | 改為比對總數（報價筆數＝K 線 `SUM(n)` 等），不一致就重建 | 第 8.1 節 |
| 12/05 | MySQL 斷線後 worker 多停約 15 秒 | worker 錯誤日誌 | 斷線發生在交易中途，PDO 仍認為交易進行中，之後每次開始交易都失敗，直到連續 15 次才退出重啟 | 每次 tick 失敗就丟棄連線、下一次重新連線 | `tests/worker-reconnect.php` 砍掉 worker 的連線，要求 5 秒內恢復（實測約 2 秒；舊版失敗）（第 7 節） |
| 12/06 | 併股後約 20–40 秒，SUN 被發布為舊單位的 3.39 元，造市商報價被拉到跌停附近 | 套用後即時監看 | `lastPrice` 取「最後一筆成交」，那筆成交還是舊單位 | `lastPrice` 只採用最近一次公司行動之後的成交 | 兩項回歸測試；未修正的程式會失敗（第 10.4 節） |
| 12/06 | 價值派機器人現金花到只剩 2.8%，之後閒置兩小時 | 正式資料唯讀統計 | 只限制單一股票的持股，沒有限制總現金；加上現金下限後，又因價格很少高出合理價 2% 而賣不出去 | 現金下限；低於下限時以合理價減碼補回現金 | 測試 `corporate-actions.php`（含舊程式會失敗的反例） |

**教訓**：

1. **觸發器的成本會被放大**：逐列觸發器乘上大量的「無實際變更」寫入，可以把一個 3 秒的動作變成 90 秒的全市場停頓。批次操作前要考慮觸發器，必要時用 session 變數讓它跳過（第 10.4 節的 `@market_rescale`）。
2. **稽核是設計的一部分**：最嚴重的資料錯誤（1,743 筆）不是測試抓到的，而是定期稽核。只靠程式檢查的規則，最後都補進了資料庫限制。
3. **「之後」的驗證不夠**：併股事故的測試只看了 60 個 tick 之後的結果。轉換類操作要特別驗證「轉換後的第一筆」。
4. **最小權限有代價，但值得**：PITR 不能直接重播 binlog、還原時 DEFINER 失敗，都是權限造成的麻煩；但換來應用程式帳號無法影響其他資料庫或伺服器設定。

## 12. 限制與未來工作

- **單一市場鎖**：所有寫入共用一把鎖，worker 每次 tick 約占用 140–190 ms。玩家很多時可以改成「每檔股票一把鎖」，但跨股票的現金檢查要重新設計。
- **單一伺服器**：沒有資料庫複寫或負載平衡；主機每晚會被暫停，期間沒有報價（恢復後 worker 自動接續，已觀察多次）。完整的重新開機自動啟動已設定，但尚未實際重新開機驗證。
- **備份**：只存在同一顆硬碟；可設定 `MARKET_BACKUP_COPY_TO` 另存一份到外部位置。時間點還原只在測試資料庫演練過，正式環境尚無自動化的還原腳本。
- **資料成長**：報價每天約 17 萬列、委託與成交每天各數萬筆，資料庫三週已 613 MB。長期營運需要依日期分割（partition），或把舊報價只保留 K 線彙總。
- **可重現的練習回合**：目前市場共享且持續運作，無法精確重播（第 1.0 節）。要支援對照實驗，可以把「一局」做成一場獨立競賽：在 `competitions` 加上亂數種子與情境參數（波動度、機器人組合、時鐘倍率、起始資金），worker 依競賽分別出價，並透過 MCP 開放開局、重設與成績查詢；綱要的 `competition_id` 外鍵已經預留這個擴充。
- **練習成績指標**：排行榜只算報酬率；可以從 `cash_ledger` 與 `prices` 加算最大回撤、勝率與交易次數，讓 Agent 比較不同次練習的表現。
- **正規化**：`companies` 的產業名稱若需要單獨改名，應拆出 `sectors` 表（第 4.2 節）。

## 附錄 A：價格模型與市場規則的演進

這部分記錄價格模型、事件產生與市場規則的調整過程與量測，和資料庫設計有關的決定已整理在第 10.3 節。

### A.1 價格模型 v4 與事件產生的改進

**問題（正式資料統計）**：

- 舊事件每 30 秒一則，一天 2,849 則，但標題只有 128 種；36% 是沒有影響的中性消息；標題與強度無關。
- 舊價格是「每 5 秒乘上一個隨機漲跌」的隨機漫步，波動約 0.45%／次。一週內 SUN 由 64 元跌到 2.95 元，VOLT 一天內高低差 12 倍。
- 換成委託簿後雖然有 ±10% 漲跌停，部署 4.5 小時內 10 檔仍有 6 檔碰到漲跌停。
- 價值派機器人持續承接下跌的股票，現金由 100 萬元剩 26 萬元；恐慌賣壓幾乎賣光持股。

**新模型**：合理價＝基本面價值 ×（1＋趨勢＋短期情緒）（趨勢於 12/4 加入，見下文）。

| 組成 | 行為 | 儲存 |
|---|---|---|
| 基本面價值 | 只被新聞永久改變（新聞影響的 25%），並以 5 天半衰期回到公司長期價值 | `prices.anchor_cents`（DECIMAL，保留小數分）、`companies.long_run_cents` |
| 短期情緒 | 新聞其餘 75% 的過度反應，加上隨機波動（標準差約 1%，30% 全市場同步），3 分鐘半衰期消退 | `prices.transient_bps` |
| 合理價 | 兩者相乘，再受每 5 秒 ±2.5% 與每日 ±10% 限制 | `prices.fair_cents` |

新聞有 60% 的影響傳到價格；`event_bps` 仍記錄原始影響，事件 API 與管理員 Agent 的強度範圍不變。長期價值以遷移當下的價格為準，所以換模型不會讓任何人的持股突然大漲或大跌。

**事件**：間隔改為指數分布（平均 240 秒、最短 45 秒、最長 720 秒）；比重為公司 50%、產業 35%、全市場 15%，中性消息 10%，強度小／中／大為 55／35／10%；標題依強度挑選（84 句，數字隨強度放大），最近 12 則用過的會避開，一類全用過時改用最久沒用的那句。

**機器人**：造市商價差由 0.5% 收窄為 0.3%，並依庫存偏移報價（持股過多就略為壓低報價）；價值派與動能派持股超過起始的 2 倍就不再加碼；恐慌賣壓平靜時會補回持股；散戶下單更頻繁但量更小。

**驗證**：

| 量測 | 舊模型 | 新模型 |
|---|---|---|
| 離線模擬 10 天 × 10 檔（3 組亂數種子）：平均日振幅 | 20% | 6.6–7.0% |
| 同上：碰到漲跌停的日子 | 100% | 0–1% |
| 同上：10 天後價格相對起點 | 0.71–1.22 倍 | 0.92–1.21 倍 |
| 正式資料還原副本，模擬 2 小時：10 檔平均價格區間 | 19.8% | 3.6% |
| 同上：每次出價耗時 | 125 ms | 93 ms |
| 同上：事件數／不同標題 | 240／100 | 30／30 |

仍存在的現象：約 73% 的 5 秒報價沒有新成交而維持不變，因為公開報價是「最後成交價」。`tests/price-model.php` 以 18,017 項斷言驗證半衰期、永久影響比例、漲跌停與事件比重。

**2026-12-03 調成中等波動**：上線一天後的正式資料顯示每小時振幅只有 2.8%、75% 的 5 秒報價不變，盯盤時看起來幾乎不動。因此把新聞傳到價格的比例由 40% 提高到 60%、短期情緒標準差由 0.4% 提高到 1%、半衰期由 10 分鐘縮短為 3 分鐘，散戶機器人每 5 秒下單機率由 25% 提高到 60%。

| 量測（正式資料 12/3 還原副本，模擬 2 小時） | 調整前 | 中等波動 |
|---|---|---|
| 每 15 分鐘平均價格區間 | 1.6% | 3.1% |
| 每小時平均價格區間 | 2.8% | 4.6% |
| 5 秒報價不變的比例 | 76% | 42% |
| 每分鐘成交筆數 | 30 | 74 |
| 每次出價耗時 | 150 ms | 154 ms |

離線模擬 10 天：每天平均振幅約 10–11%，約 4–11% 的日子碰到漲跌停，10 天後價格仍在起點的 0.97–1.14 倍；資料一致性稽核維持全部為 0。

**順帶修正的還原問題**：備份中的觸發器與預存程序帶有 `DEFINER=market_app`。還原到檢查用資料庫時，該帳號沒有權限，觸發器會失敗。`scripts/restore.ps1` 現在還原到非正式資料庫時會移除 DEFINER，改由還原帳號建立。

**2026-12-04 加入數小時級趨勢**：中等波動上線後，以「一週」範圍看圖仍像一條平線，因為短期情緒約 3 分鐘就消退一半，以小時計只剩小鋸齒。新增 `prices.trend_bps`（DECIMAL，保留小數 bps，因為每次只衰減不到 1 bps）：一個 1 小時半衰期、標準差 2% 的均值回歸過程，40% 全市場同步。離線模擬 10 天：平均日振幅由約 10.5% 提高到約 14%，每小時振幅由 5.3% 提高到 6.4%；約三分之一的日子會在某個時刻碰到漲跌停。


### A.2 停機空白補資料

主機關機時 worker 不會產生報價，`market_batches` 之間出現 6–134 小時的空白，圖表上是一段空白（共 10 段、約 292 小時）。當時用一次性工具（已完成任務並刪除）為每段空白產生模擬報價：

- 以關機前最後一筆與開機後第一筆真實報價為兩端，對數價格走「直線＋布朗橋」，再加上價格模型 v4 的短期情緒（均值回歸、30% 全市場同步）與新聞衝擊，兩端都準確接上真實報價。
- 套用與真實出價相同的限制：每 5 秒 ±2.5%、每個台北交易日 ±10%，價格不低於 1 元；約 40% 的 5 秒報價沿用上一筆，模擬「最後成交價」沒更新。
- 每 10 分鐘的報價一個交易寫入，不會長時間卡住正在運作的 worker；寫入 `prices` 時觸發器同步更新 `price_bars_1m`。
- 只寫報價，不寫成交、委託、現金或事件，所以資產與稽核不受影響；`history_backfills` 記錄每段補過的空白、筆數與亂數種子，模擬資料可追溯也可重現。
- 模型加入趨勢後，以 `--redo` 依 `history_backfills` 只刪除每段空白「內部」的模擬報價（兩端真實報價保留，刪除觸發器同步更新 K 線），再用新模型重畫；同時補上重啟網站留下的 20 秒小空白。

### A.3 公司規模、潮汐指數與 TradingView 圖表（2026-12-04）

參考組員 Tim 版本「每檔股票各自的流動性與波動」設定，替 10 間公司加上虛構的規模與個性：

- `companies.shares_outstanding`（發行股數）與 `volatility_pct`（波動倍數，100＝平均）。來源是 `config/market.php`，每次 setup 由 `CompanyProfiles::sync` 寫入；欄位由遷移自動新增，舊資料不需重建。
- **市值**＝發行股數 × 股價，不另外存欄位，避免和報價不一致（是由 `prices` 推導的值）。
- **造市深度**：造市商每檔的掛單量 ＝ 平均量 × √(市值 ÷ 平均市值)，限制在 40%–250%。大公司要推動 1% 需要更多資金，小公司較容易被拉抬。
- **個股波動**：價格模型的短期情緒與趨勢雜訊乘上 `volatility_pct`；例如 VOLT 150%、BANK 70%。
- **潮汐指數 TIDE**：市值加權，全部股票回到初始價時為 1000：`1000 × Σ(股數 × 現價) ÷ Σ(股數 × 初始價)`。指數不另存表，歷史走勢在查詢時由 `price_bars_1m`（整分鐘間隔，`HAVING COUNT(*)=公司數` 只取十檔都有資料的分鐘）或原始 `prices` 彙總算出；正式資料上 1 週約 0.37 秒、全部歷史約 0.2 秒。
- **成交量與消息標記**：歷史 API 另回傳每根 K 線的成交股數（`trade_fills` 依時間分桶加總）及區間內影響這檔股票的消息（`event_impacts`）。為此在 `trade_fills` 加索引 `(competition_id, symbol, created_at)`，避免依時間掃描全表。

前端走勢圖改用 TradingView 開源的 **Lightweight Charts 5.3**（Apache-2.0，檔案放在 `public/vendor/lightweight-charts`，保留授權檔與圖上的 TradingView 標誌作為署名）。參考它的教學範例加入：圖例（開高低收、漲跌、成交量、該根消息）、成交量窗格、MA5／MA20、自己的成交點與未成交限價委託線、參考價／漲跌停／持股平均成本價線、浮水印、往左拖到底自動載入更早資料，以及新報價即時更新。網站的 CSP 只允許自家腳本，所以函式庫放在本機而非 CDN；它為標誌插入的那段樣式以 SHA-256 雜湊個別放行。


### A.4 更接近真實的下單：流動性與有效期別（2026-12-04）

實測時發現用全部資金「最大」買進，只成交約 2 萬元就因為 `partial_no_liquidity` 取消：造市商在漲停附近只掛很薄的賣單，市價單吃完五檔就停了。比照台股做了三件事：

- **造市深度加 4 倍**：造市商每 1% 價格區間的掛單金額由 5 萬元提高到 20 萬元，一般公司用整筆起始資金 10 萬元買進只會推動約 0.4%–2%。其他機器人的下單量維持原尺度，所以價格動態不變；造市商每檔的買單資金上限為總資金 ÷ 公司數，避免單一股票把它的錢圈存光。
- **有效期別 ROD／IOC／FOK**：`trade_instructions` 新增 `time_in_force`（NULL 代表舊資料，限價視為 ROD、市價視為 IOC）。ROD 當日有效，台北日期換日後第一個 tick 由 `TradingEngine::expireDay` 取消（`expired_end_of_day`）；IOC 立即成交否則取消剩餘；FOK 在寫入任何資料前先試算委託簿，不能全部成交就整筆拒絕（`fok_not_filled`）。
- **市價 ROD**：未成交的部分以市價單留在委託簿，依台股規則**優先於所有限價單**成交；成交價取同側最佳限價（相當於證交所的「轉換參考價」），一定落在當日漲跌停內。買方資金以當日漲停價圈存（新欄位 `protect_price_cents`），每次成交後依剩餘股數縮小，資料庫的圈存觸發器與一致性稽核都改用 `COALESCE(limit_price_cents, protect_price_cents)` 驗證。

下單介面的「最大」也改為看委託簿：限價以限價圈存計算，市價 ROD 和券商一樣以漲停價計算，市價 IOC／FOK 則逐檔走過可見的五檔、在資金內能成交多少就填多少；預估金額顯示前五檔可立即成交的股數與均價，並說明剩餘股數會留在委託簿或被取消。`tests/time-in-force.php` 驗證以上規則（66 項）。在測試資料庫各跑 720 個 tick（1 小時）比較：每 tick 標準差 18.3 → 16.8 bps、每小時高低幅度 7.9% → 6.1%、每分鐘成交 95 → 79 筆，走勢略為平穩但仍有明顯波動，一致性稽核皆為 0。


### A.5 價格真實度：升降單位、降低波動、會累積的長期價值（2026-12-04）

**問題（正式資料唯讀統計，2026-12-04）**：過去 24 小時 10 檔的日內高低幅度 13–17%，12/2 有 8 檔、12/4 有 5 檔碰到漲跌停；台股大型股通常是 2–4%。成交價可以落在任何一分錢，沒有升降單位；造市商最近一檔離中心價 0.15%，買賣價差 0.3%。另外 `companies.long_run_cents` 自價格模型 v4 上線後就固定不變，新聞的永久影響約 5 天就被拉回去。

**升降單位**（`MarketRules::tick`）：10 元以下 0.01、50 元以下 0.05、100 元以下 0.1、500 元以下 0.5、1000 元以下 1、以上 5 元。每個區間的分界都是下一級升降單位的倍數，所以進位、捨去不會跑出格點。

- 下單：限價不在格點上回 `invalid_tick_size`，訊息附上上下兩個合法價格；下單介面也先擋下。
- 漲跌停：漲停價往下、跌停價往上取到格點，兩者都不超過 ±10%。
- 資料庫：`trade_fills_guard_bi` 依同樣規則重算漲跌停，並拒絕不在格點上的成交（`tick_size`）。升降單位表直接寫在觸發器裡（見第 10.3 節的說明）。
- 遷移：不在格點上的掛單在 setup 時取消，並釋放圈存（`tick_size_rules`）。一致性稽核新增第 15 條 `resting_orders_on_tick`；歷史成交早於這條規則，所以不檢查。

**價格模型參數**：新聞傳到價格的比例 60% → 30%，其中永久部分 25% → 20%；短期情緒標準差 1% → 0.2%；數小時趨勢標準差 2% → 0.5%。

**長期價值**：改為 DECIMAL(16,4)。新聞的永久部分會同時移動基本面與長期價值，所以 5 天的回拉不會再抵銷新聞。長期價值另外在每個台北交易日的第一個 tick 成長一次，年化約 8%；停機好幾天時會一次補上。

**造市商**：最近一檔改為「一個升降單位寬」：買價取中心價以下最近的格點，賣價再高一格，更深的檔位維持原來的金額。機器人的下單單位仍以 0.15% 那一檔計算，所以成交量的尺度不變。

| 量測 | 調整前 | 調整後 |
|---|---|---|
| 離線模擬 20 天 × 10 檔：平均日振幅 | 14.2% | 4.8% |
| 同上：日報酬標準差 | 3.7% | 1.4% |
| 同上：碰到漲跌停的日子 | 33% | 0% |
| 測試資料庫各跑 720 tick（1 小時）：每小時價格區間 | 6.2% | 3.4% |
| 同上：買賣價差（平均） | 31 bps | 19 bps |
| 同上：成交價與合理價的平均差距 | 32 bps | 14 bps |
| 同上：每 tick 標準差 | 16.8 bps | 12.3 bps |
| 同上：每分鐘成交筆數 | 78 | 72 |
| 同上：不在升降單位上的成交 | 4,247 筆 | 0 |
| 同上：每次出價耗時 | 167 ms | 140 ms |

代價：5 秒報價沒有變動的比例由 39% 升到 70%，因為價差只剩一格，成交多半在同一個價位來回。這接近真實市場，但盯盤時會覺得比較安靜。`tests/price-model.php` 新增升降單位表、格點上的漲跌停（參考價 1–2000 元）、長期價值與每日成長的斷言；`tests/trading.php` 驗證 `invalid_tick_size` 與觸發器的 `tick_size`。
