# 資料庫管理實務（IM321）期末專題：潮汐市場

> 依課程大綱「需求分析 → 概念設計 → 邏輯設計 → 資料庫建置 → 應用程式開發」整理，並對應課堂主題（索引、查詢最佳化、交易管理、並行控制與復原、資料倉儲）。數字皆為 2026-12-02 在實際系統上量測。

## 0. 摘要

潮汐市場是一個多人模擬股票投資競賽網站，以 **MySQL 8.4（InnoDB）＋ PHP 8.4 ＋ Apache 2.4** 開發，已透過 Cloudflare Tunnel 公開上線（https://rightclickhohoho.dpdns.org/）。系統有 10 間虛構公司。價格由**委託簿撮合**決定：玩家、外部 Agent 與 5 個市場機器人（造市商、散戶、動能派、價值派、恐慌賣壓）的買賣單依「價格優先、時間優先」成交，可部分成交，每筆收手續費，並有 ±10% 漲跌停。每 30 秒產生一則市場事件，事件透過機器人參考的「合理價」影響股價。管理員可發放資金；外部 AI Agent 可用 API 金鑰讀取行情、下單，或（管理員專用）發布市場事件。

| 規模（正式資料庫） | 數值 |
|---|---|
| 資料表／外鍵 | 29 張／57 個（含委託簿成交表、每日參考價、1 分鐘／1 小時 K 線與每分鐘成交量彙總表） |
| 資料庫層防護 | 8 個觸發器（5 個防護＋3 個 K 線維護）、14 項一致性稽核查詢 |
| 報價列數（prices） | 約 53 萬，每天增加約 17 萬 |
| 同時在線能力 | 150 位每秒輪詢的訪客：中位數 48 ms、零錯誤 |
| 自動化測試 | 35 組（PHP／Python／瀏覽器），含並行控制、冪等與 K 線一致性測試 |

## 1. 需求分析

### 1.1 使用者角色

| 角色 | 能做什麼 |
|---|---|
| 訪客 | 看行情、走勢圖、市場消息、排行榜；不能交易 |
| 玩家 | 以「名稱＋密碼」註冊，自動取得一次 10 萬元虛擬本金；下單、撤單、看自己的持股與交易紀錄 |
| 管理員 | 以上全部，另可發放資金（須填原因、全程審計）、終止市場事件 |
| 外部 Agent | 以使用者建立的 API 金鑰（read／trade／market_events 三種權限）透過 HTTP 操作 |

### 1.2 功能需求

| 編號 | 需求 | 對應資料表 |
|---|---|---|
| F1 | 註冊／登入，密碼以 Argon2id 雜湊保存，登入失敗次數限制 | users、auth_limits |
| F2 | 每人每場競賽一個投資帳戶，初始本金只發一次 | memberships、cash_ledger |
| F3 | 每 5 秒產生 10 檔股票的新報價，保留完整歷史 | market_batches、prices |
| F4 | 隨機間隔（平均約 4 分鐘）產生市場事件，標題依強度挑選，事件影響個股與其競爭對手 | game_events、event_impacts、company_relationships |
| F5 | 市價／限價買賣、放空與回補，限價單可撤銷；委託簿撮合（價格→時間優先、部分成交、不與自己成交） | trade_instructions、trade_fills、orders、positions、short_positions |
| F5a | 手續費 0.0399%（買賣雙方每筆收）；漲跌停為每日參考價 ±10% | trade_fills、daily_reference |
| F6 | 所有現金異動都有流水帳，可對帳 | cash_ledger |
| F7 | 管理員發放資金，同一請求重送只入帳一次 | admin_grants、admin_role_audit |
| F8 | API 金鑰（只存雜湊）、Agent 操作審計 | api_keys、agent_audit |
| F9 | 管理員 Agent 發布／終止市場事件 | market_interventions |
| F10 | 排行榜與歷史走勢圖（K 線） | 由 memberships、positions、prices 查詢產生 |
| F11 | 市場機器人提供流動性，與玩家走同一套撮合與手續費，不列入排名 | market_bots、bot_state、memberships |
| F12 | 公開成交明細（買賣雙方、價格、股數）；玩家可下載自己的成交明細 CSV | trade_fills、orders |

### 1.3 非功能需求

- **一致性**：任何並行操作都不能超賣、超支或重複入帳（第 5 節）。
- **可用性**：開機自動啟動、程式掛掉自動恢復（第 8 節）。
- **效能**：上百人同時在線仍維持低延遲（第 8 節）。
- **安全**：密碼雜湊、CSRF 防護、Session Cookie 為 Secure／HttpOnly／SameSite=Strict、所有 SQL 皆用預備陳述式。

## 2. 概念設計（ER 模型）

完整 ER 圖（26 張表）見 [er-diagram.md](er-diagram.md)，由 `bin/er-diagram.php` 直接讀取資料庫結構產生，保證與實際系統一致。以下是核心實體：

```mermaid
erDiagram
    users ||--o{ memberships : "參加"
    competitions ||--o{ memberships : "包含"
    competitions ||--o{ market_batches : "每5秒一批"
    market_batches ||--o{ prices : "每批10檔"
    companies ||--o{ prices : "報價"
    companies ||--o{ company_relationships : "競爭對手"
    memberships ||--o{ orders : "下單"
    memberships ||--o{ positions : "持有"
    memberships ||--o{ cash_ledger : "現金流水"
    orders |o--o| cash_ledger : "成交入帳"
    competitions ||--o{ game_events : "市場事件"
    game_events ||--o{ event_impacts : "影響個股"
    users ||--o{ api_keys : "建立金鑰"
```

設計重點：

- **users 與 competitions 是多對多**，以關聯實體 memberships 表示，並以 `UNIQUE(competition_id, user_id)` 保證一人一場只有一個帳戶。
- **companies 自身的多對多**（競爭對手）以 company_relationships 表示，並以 `CHECK(company_symbol <> rival_symbol)` 禁止自己對自己。
- **弱實體**：prices 依附於 market_batches，主鍵為 `(batch_id, symbol)`；event_impacts 依附於 game_events，主鍵為 `(event_id, symbol)`。

## 3. 邏輯設計

### 3.1 關聯綱要（核心表）

```
users(id PK, username UK, name, password_hash, role, is_demo)
competitions(id PK, name, status, starts_at, ends_at, initial_cash_cents, last_tick_at, ...)
memberships(id PK, competition_id FK, user_id FK, cash_cents, initial_cash_cents, UK(competition_id,user_id))
companies(symbol PK, name, sector_code, sector, initial_price_cents, shares_outstanding, volatility_pct)
market_batches(id PK, competition_id FK, slot_at, UK(competition_id,slot_at))
prices(batch_id PK/FK, symbol PK/FK, price_cents, change_bps, noise_bps, event_bps)
orders(id PK, membership_id FK, symbol FK, batch_id FK, side, quantity, price_cents, idempotency_key, UK(membership_id,idempotency_key))
positions(membership_id PK/FK, symbol PK/FK, quantity, cost_basis_cents)
cash_ledger(id PK, membership_id FK, order_id FK UK, grant_id FK UK, entry_type, delta_cents, balance_after_cents)
trade_instructions(id PK, membership_id FK, symbol FK, side, order_type, quantity, filled_quantity, limit_price_cents,
                   status, reserved_cash_cents, idempotency_key, UK(membership_id,idempotency_key))   -- 委託（也是委託簿）
trade_fills(id PK, (competition_id,symbol,trade_date) FK→daily_reference, batch_id FK, price_cents, quantity,
            buy_instruction_id FK, sell_instruction_id FK, buyer_membership_id FK, seller_membership_id FK,
            taker_side, buyer_fee_cents, seller_fee_cents)                                         -- 每一筆撮合
daily_reference(competition_id PK/FK, symbol PK/FK, trade_date PK, ref_cents)                       -- 漲跌停基準
market_bots(user_id PK/FK, kind UK, description)
```

`orders` 現在是「玩家的成交明細」：一筆委託分多次成交就有多列，各自指向 `trade_fills`（`UK(fill_id, membership_id)`）。`trade_fills` 對 `daily_reference` 是**三欄複合外鍵**，因此任何成交都一定有當天的參考價可以檢查漲跌停。

### 3.2 正規化分析

以 prices 為例，函數相依只有 `(batch_id, symbol) → price_cents, change_bps, noise_bps, event_bps`。報價時間 `slot_at` 只依賴 batch_id，所以放在 market_batches，而不是在每一列 prices 重複存一次（否則會有遞移相依、違反 3NF）。其餘表同理：每個非鍵屬性完全且只依賴整個主鍵，**符合 3NF，大多數表也符合 BCNF**。

### 3.3 刻意的反正規化（及其一致性保證）

| 欄位 | 可由什麼推導 | 為什麼仍保存 | 如何保證一致 |
|---|---|---|---|
| memberships.cash_cents | cash_ledger 的 delta 總和 | 每次下單都要檢查餘額，不能每次加總整本流水帳 | 餘額與流水在**同一筆交易**中更新；測試 `game.php` 會核對「流水加總＝餘額」 |
| cash_ledger.balance_after_cents | 前面所有 delta 的累加 | 查帳時可直接看到每筆後的餘額 | 同上，同一筆交易寫入 |
| positions | orders 的累計 | 持股與成本每秒都要讀 | 成交與持股在同一筆交易更新 |
| 玩家的 orders 與 cash_ledger 列 | trade_fills（每筆成交已有雙方價量與手續費） | 玩家要看自己的成交與流水帳 | 成交時同一筆交易寫入；稽核 `one_statement_row_per_player_fill`、`player_cash_equals_ledger`。**機器人刻意不寫**這兩種列（見第 9.2 節），其現金改由 `bot_cash_equals_tape` 從成交表推算核對 |
| prices.price_cents（每 5 秒報價） | 該時間點之前最後一筆 trade_fills 的價格 | 走勢圖、排行榜估值、K 線彙總都以 5 秒為單位 | worker 每 5 秒在同一筆交易中寫入 |
| price_bars_1m（1 分鐘 K 線） | prices 依分鐘彙總 | 走勢圖不必每次掃描數十萬筆 5 秒報價（第 9 節） | prices 上的觸發器在**同一筆交易**中重算受影響的分鐘；`HistoryBars::audit` 用 `EXCEPT` 比對全表，正式資料差異為 0 |
| price_bars_1h（1 小時 K 線） | price_bars_1m 依小時彙總 | 長期走勢（1 小時以上間隔）只需讀 1/60 的列 | 1m 程序重算該分鐘後，接著重算所屬的那一小時（同一筆交易）；`HistoryBars::auditHours` 全表比對 |
| fill_volume_1m（每分鐘成交量） | trade_fills 依分鐘加總 | 走勢圖的成交量不必掃描全部成交 | trade_fills 的 AFTER INSERT／DELETE 觸發器同步增減；`HistoryBars::auditVolume` 全表比對 |
| game_events.payload（JSON） | — | 事件是「文件」，欄位隨規則版本演進 | 需要查詢的部分（影響哪支股票、幾 bps）另外正規化到 event_impacts |

### 3.4 完整性限制

- **主鍵／外鍵**：57 個外鍵，全部由 InnoDB 強制，包含 trade_fills → daily_reference 的三欄複合外鍵。
- **唯一鍵當業務規則**：`UNIQUE(membership_id, idempotency_key)` 讓同一筆請求重送只成交一次；`cash_ledger.order_id UNIQUE` 讓一筆成交只入帳一次。
- **CHECK**：`cash_cents >= 0`（不能透支）、`price_cents >= 100`、`quantity > 0`、發放金額 100～10,000,000 分；K 線表要求 `low ≤ open, close ≤ high`。
- **CHECK（委託簿）**：`filled_quantity` 介於 0 與 `quantity`；限價單必有限價、市價單必無限價；成交的買方≠賣方、手續費 ≥ 0、價格 ≥ 1 元。
- **防護觸發器**（`database/orderbook-guards.sql`）：程式本身已經檢查過，這是**最後一道防線**，就算有人直接下 SQL 也擋得住：

| 觸發器 | 擋下什麼 |
|---|---|
| `instructions_guard_bi` | 新委託圈存的錢超過可用現金、賣出超過未圈存持股、回補超過空單 |
| `instructions_guard_bu` | 已成交／已撤銷的委託被改回來；成交量減少；「已成交」但數量不足；有成交紀錄的委託被改價格或方向；圈存增加超過可用現金 |
| `memberships_guard_bu` | 現金降到低於掛單圈存的總額 |
| `cash_ledger_guard_bi` | 流水帳的「交易後餘額」與帳戶現金不一致（代表有遺失或重複的更新） |
| `trade_fills_guard_bi` | 成交價超出當日漲跌停（取到升降單位內）、不在升降單位格點上，或比任一方的限價更差 |

  `tests/trading.php` 逐一用直接寫 SQL 的方式嘗試這些違規，確認都被拒絕。
- **一致性稽核**（`src/IntegrityAudit.php`）：15 條唯讀查詢，各自計算「違規列數」，例如流水加總＝現金、持股＝成交累計、委託成交量＝成交表加總、圈存金額符合公式、成交都在漲跌停內、委託簿沒有交叉。測試結束與正式環境都可以跑，健康時全部為 0。
- **觸發器（衍生資料）**：`prices` 的 INSERT／UPDATE／DELETE 觸發器呼叫預存程序 `refresh_price_bar_1m`，維護 K 線彙總（第 9.1 節）。

## 4. 資料庫建置

- 建表 SQL 在 `database/*.sql`；結構升級寫成可重複執行的 migration（`src/*Migration.php`），重複跑不會改動既有資料，並有測試驗證。
- 型別選擇：金額一律存**整數分**（BIGINT），避免浮點誤差；時間一律存 UTC（DATETIME），畫面再轉台北時間；字元集 utf8mb4（支援中文名稱）。
- 正式資料庫 `market_sim` 與破壞性測試用的 `market_sim_test` 完全分開，測試程式會先確認自己連到的是 `_test`。

## 5. 交易管理與並行控制

**情境**：同一位玩家在兩個分頁同時按下「買進」，或網路重送同一個請求。若沒有控制，就會出現「遺失更新」：兩筆交易都讀到同一個餘額、都判斷錢夠，最後超支。

**做法**：

1. **悲觀鎖、固定加鎖順序**：下單、撤單、發放資金、事件發布、worker 產生報價，全部先 `SELECT … FROM competitions WHERE id=1 FOR UPDATE`（市場鎖），再鎖該會員的 memberships 列，最後才鎖持股或委託列。每條路徑都按相同順序加鎖，所以不會形成循環等待（死結）。
2. **隔離等級**：InnoDB 預設的 REPEATABLE READ；需要寫入的讀取一律用 `FOR UPDATE` 取得最新值並鎖住。
3. **冪等鍵（exactly-once）**：每筆下單、發放、事件發布都帶 `idempotency_key`，資料庫以 UNIQUE 限制擋下重複。重送同樣內容會回傳原結果，同一個 key 搭配不同內容則回 409。
4. **原子性**：成交、扣款、持股、流水帳在同一個 `BEGIN … COMMIT` 中完成，任何一步失敗就整筆 `ROLLBACK`。
5. **撮合也在市場鎖內**：新委託進來後，在同一筆交易裡依序找對手掛單（`ORDER BY limit_price_cents, id … FOR UPDATE`），每撮合一筆就設一個 **SAVEPOINT**。若某一方在成交當下資源不足（例如掛單者的錢已不夠），只回滾這一筆成交並撤掉那張委託，其餘已完成的成交保留，然後繼續撮合下一張。

**與組員 Tim 的版本比較（樂觀 vs 悲觀並行控制）**：Tim 用 Cloudflare D1（SQLite），D1 只能一次送出一批 SQL，**不能**在交易中途持有鎖。所以他用樂觀並行控制：先讀 `market_state.match_seq`，寫入時 `UPDATE … WHERE match_seq=舊值`，再用一張 `transaction_guard` 表的 CHECK 讓「版本已被別人改掉」的整批寫入失敗後重試。MySQL 支援互動式交易與列鎖，所以我們用悲觀鎖讓所有寫入排隊。前者在衝突少時吞吐量高、但衝突時要重做；後者實作簡單、不會重做，代價是同一時間只有一筆寫入（第 9.2 節的量測顯示每次 worker 出價約占用鎖 100 ms）。

**驗證**（實際用多條 MySQL 連線同時送出請求）：

| 測試 | 驗證內容 |
|---|---|
| tests/concurrency.py | 並行下單不會超支、超賣，也不會重複成交 |
| tests/trading-concurrency.py | 圈存（含手續費）、重複撤單、放空保證金、撤單與「造市商新報價撮合」搶同一筆委託，最後跑一次完整稽核 |
| tests/trading.php | 價格→時間優先、部分成交、不與自己成交、漲跌停、手續費、強制回補，以及 8 種直接寫 SQL 的違規全被觸發器拒絕 |
| tests/market-interventions-concurrency.php | 兩把金鑰同時重送同一事件只產生一筆、鎖等待逾時 |

## 6. 復原管理

- **當機復原（InnoDB redo／undo log）**：實測強制終止 MySQL，服務自動重啟並完成當機復原，沒有遺失已提交的交易。worker 偵測到連線失效後自行結束，由排程重新啟動。
- **備份**：`scripts/backup.ps1` 每天 04:00 執行 `mysqldump --single-transaction`。它利用 InnoDB 的 MVCC 取得一致性快照，**備份期間網站照常運作、不鎖表**。產出 gzip 壓縮檔（約 5.3 MB），保留 14 份。
- **還原驗證**：用 `scripts/restore.ps1` 把備份還原到獨立的資料庫，21 張表逐一比對列數。唯一的差異是備份之後 worker 新增的 4 批報價（40 列 prices），使用者數與現金總額完全一致。
- **RPO／RTO**：單靠每日備份最多遺失一天（RPO＝24 小時），還原約需 1 分鐘。MySQL 8.4 的 binary log 已開啟（ROW 格式、保留 30 天），理論上可用「每日備份＋重播 binlog」做時間點還原，把 RPO 降到接近 0，但這個流程**尚未實際演練**。

## 7. 查詢處理與最佳化（實驗）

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

**結論**：瓶頸不在「怎麼找到列」，而在「每次都要處理 5.3 萬列」，而且每天還會多 1.7 萬列。索引救不了，所以**沒有採用覆蓋索引**（只會白佔空間）。根本解法是**預先彙總**：把 5 秒報價先算成 1 分鐘 K 線存起來，查詢量就會少 12 倍。這正是資料倉儲的概念，已在第 9 節實作：同一個查詢從 328 ms 降到 47 ms。

相對地，索引用得好的例子：取得某檔股票最早／最新一筆報價時，利用 `market_batches(competition_id, slot_at)` 索引加上 `LIMIT 1`，只要 0.4～2 ms，不必掃描全部歷史。

### 7.1 第二輪查詢最佳化（2026-12-05）

先在正式庫用 `SET profiling=1`（market_app 帳號即可）逐一量測每個頁面實際送出的查詢，找出四個問題；修改後把 12/04 的正式備份還原到**測試資料庫**（308 萬筆報價、14 萬筆成交、1.15 萬則事件），新舊程式碼在同一份資料上比較（5 次取最佳）：

| 問題 | 原因（EXPLAIN／profiling） | 做法 | 舊 | 新 |
|---|---|---|---|---|
| 最新事件 `ORDER BY active_at DESC, id DESC LIMIT 100` | 既有索引是 `(competition_id, active_at, expires_at)`，排序鍵對不上，`Using filesort` 排序全部事件 | 新增索引 `events_recent(competition_id, active_at, id)`，改為 `Backward index scan`，讀 100 列就停 | 20.1 ms | **0.62 ms** |
| 首頁快照的 N+1 查詢 | 每家公司各查一次可用股數（4 個查詢）與 60 筆走勢（1 個查詢），另外現金又查兩次 | `TradingEngine::allResources` 一次取回全部股票；走勢改成「最近 60 批」一次 JOIN | 97 個查詢、29.7 ms | **33 個查詢、10.8 ms** |
| 走勢圖成交量 | 每次 `GROUP BY` 掃描範圍內全部成交 | 每分鐘成交量表 `fill_volume_1m`（觸發器維護），頭尾不完整的分鐘仍讀原始成交 | 1 日 31.8 ms | **18.6 ms** |
| 全部歷史（1 小時間隔） | 讀 25.9 萬根 1 分鐘 K 線再彙總 | 1 小時 K 線表 `price_bars_1h`，整小時讀它，頭尾不完整的小時讀分鐘 K 線 | 235 ms | **24.8 ms** |
| 潮汐指數（1 日） | 依時間讀所有公司的分鐘 K 線，主鍵 `(competition, symbol, time)` 無法依時間範圍掃描 | 新增索引 `bars_time(competition_id, bucket_at)` | 47.7 ms | **34.7 ms** |

正確性：`tests/history-bars.php` 在同一個一致性快照中比對「彙總表路徑」與「原始資料路徑」的完整 JSON（K 線、缺口、成交量）。在還原的正式資料上 300 組隨機查詢逐位元相同（合計 18.1 s 對 71.5 s）；另在測試庫以真實的 tick 產生 4 天、含數小時停機、30 秒與 60 秒間隔、不規則間隔的資料，三組亂數種子共 1,081 組查詢也全部相同。三張彙總表各有 `EXCEPT` 全表稽核，結果皆為 0。

量測時也發現一個隱藏問題：升級時原本只檢查「彙總表是否為空」來決定要不要回填，若彙總表殘留舊資料就不會重建。改為比對總數（報價筆數＝分鐘 K 線 `SUM(n)`＝小時 K 線 `SUM(n)`；成交筆數與股數＝每分鐘成交量的加總），只花 0.7 秒，不一致就在市場鎖內重建。

**沒有做的**：潮汐指數的 1 小時間隔仍讀分鐘 K 線（203 ms）。指數的高低點取自「十檔都有報價的每分鐘」收盤，小時 K 線沒有這個資訊，改用它會讓結果改變，所以保留。

## 8. 系統效能與可用性

### 8.1 多人同時在線

原本使用 PHP 內建伺服器，它一次只能處理一個請求。改為 **Apache 2.4 ＋ mod_fcgid（最多 32 個 php-cgi 並行）＋ opcache**。用 `tests/load-test.py` 模擬每秒輪詢一次的訪客（與網頁行為相同）：

| 同時在線 | 舊伺服器 中位數／p95 | Apache 中位數／p95 | Apache 吞吐量 |
|---|---|---|---|
| 50 人 | 1.4 s／12.5 s | **41 ms**／1.0 s | 47 req/s |
| 100 人 | 2.7 s／16.5 s | **45 ms**／1.1 s | 90 req/s |
| 150 人 | 4.2 s／10.4 s | **48 ms**／1.3 s | 126 req/s |

### 8.2 自動恢復

過去 11/16～12/01 曾停機 7 次、合計約 284 小時，原因是每次都要有人手動啟動。現在：

| 元件 | 機制 | 實測恢復時間 |
|---|---|---|
| MySQL | Windows 服務，異常終止自動重啟 | 自動重啟＋當機復原 |
| Apache | Windows 服務，異常終止自動重啟 | 6 秒 |
| worker | 排程工作，每分鐘檢查 | 50 秒 |
| 孤兒 MySQL 程序擋住重啟 | watchdog 排程優雅關閉後重啟 | 約 106 秒恢復報價 |

## 9. 進階主題

### 9.1 資料倉儲：1 分鐘 K 線彙總表（已實作）

**設計**：`price_bars_1m(competition_id, symbol, bucket_at, open, high, low, close, n, first_at, last_at, gap_inside)` 是事實表，公司（companies）與時間（分鐘）是維度。主鍵 `(competition_id, symbol, bucket_at)` 同時就是查詢用的叢集索引。`prices` 仍是唯一的真實來源，K 線表是可以隨時重建的衍生資料。

**怎麼維持一致**：

- `prices` 上有 AFTER INSERT／UPDATE／DELETE 三個觸發器，呼叫預存程序 `refresh_price_bar_1m`，從原始報價**重算**該股票那一分鐘（最多 12 筆），不是累加。所以不論插入順序、補資料或刪除，結果都和重算一致。
- 觸發器和寫入報價在**同一筆交易**裡執行，worker 提交後 K 線立即可見，不會有「報價有了、K 線還沒更新」的中間狀態。
- `HistoryBars::audit()` 用 `EXCEPT` 把整張表和重新彙總的結果互相比對。正式資料 49,920 根 K 線、57.8 萬筆報價，**差異 0**；手動竄改一列後稽核立即抓到，`rebuild()` 可以重建。
- 結構升級時若資料表是空的，會在持有市場鎖的情況下一次回填全部歷史。

**查詢改寫**：間隔為整分鐘倍數（60 秒以上）時改讀 K 線表；5 秒、30 秒仍讀原始報價。查詢範圍若切在分鐘中間，頭尾兩個不完整的分鐘仍從原始報價計算，其餘整分鐘才讀彙總表，所以結果與原本的查詢**完全相同**。`tests/history-bars.php` 在同一個一致性快照（`START TRANSACTION WITH CONSISTENT SNAPSHOT`）中，用隨機範圍、隨機秒數與微秒、隨機間隔比對兩種路徑的完整 JSON 輸出。

| 量測（正式資料） | 原始報價 | K 線表 |
|---|---|---|
| 「全部歷史」1 小時 K 線，資料庫端 | 328 ms | **47 ms** |
| 同上，經 Apache 的 API 回應 | 約 350 ms | **約 50 ms** |
| 271 組隨機查詢合計（輸出逐位元相同） | 9.6 s | **2.1 s** |
| 需處理的列數 | 57.8 萬筆報價 | 4.99 萬根 K 線（約 1/12），表大小 5.0 MB |

**延伸（2026-12-05）**：再加一層 `price_bars_1h`（由分鐘 K 線彙總，同一筆交易中維護）與每分鐘成交量 `fill_volume_1m`（trade_fills 的觸發器維護）。間隔為整小時倍數時，查詢由「頭尾原始報價＋頭尾分鐘 K 線＋中間整小時 K 線」組成；小時內的缺口只在標記 `gap_inside` 的小時才回原始報價查。量測見第 7.1 節。

**實作中遇到的兩個問題**（適合在報告中說明「量測→發現→修正」）：

1. **觸發器造成 90 秒鎖住市場**：網站每次啟動都會同步商品目錄，對全部 57.8 萬筆報價執行一次「值不變」的 `INSERT … ON DUPLICATE KEY UPDATE`。MySQL 對這種情況仍會觸發 UPDATE 觸發器，等於呼叫預存程序 57.8 萬次，而且全程持有市場鎖。結果 setup 花了 91 秒，worker 等鎖逾時，正式報價中斷約 90 秒（之後自動恢復）。修正方法是讓觸發器先比較 `OLD` 與 `NEW`，沒有實際變更就跳過，setup 降回 2.9 秒。
2. **LATERAL 子查詢用不到範圍索引**：計算「分鐘內的缺口」時，原本對每個有缺口的分鐘做 LATERAL 子查詢。`EXPLAIN ANALYZE` 顯示，MySQL 對引用外部欄位的條件無法使用 `slot_at` 的範圍索引，每次都掃描 57,843 列，整個查詢反而變成 2 秒。改成先列出有缺口的分鐘，在 PHP 中把相鄰分鐘合併成區間，再用一個多區間條件（`slot_at BETWEEN … OR …`）一次做索引範圍掃描，降到 47 ms。

### 9.2 委託簿市場與市場機器人（整合組員版本的優點）

組員 Tim 用 Workers＋D1 做了另一個版本，價格由委託簿撮合產生。我們把他的優點移植到 MySQL 版本，並保留我們原有的事件系統：

- **合理價（隱藏）**：原本直接決定報價的「事件＋雜訊」模型，改為只推動每檔股票的合理價 `prices.fair_cents`；它每個 tick 會往當日參考價回拉 1% 的差距，並限制在漲跌停內。
- **造市商**：每 5 秒在「最後成交價往合理價拉近 30%」的位置上下各掛 8 檔（0.25%～10%），每檔大小讓「推動 1% 價格約需半個起始本金」。已有成交的掛單不改價，而是撤掉重掛（觸發器 `terms_locked` 也會擋）。
- **其他機器人**：散戶隨機小額市價單、動能派追 6 次報價的趨勢、價值派在偏離合理價 2% 時反向交易、恐慌賣壓在重大利空後拋售 20 秒。它們都是真的帳戶，有現金與持股、付手續費、受所有防護觸發器限制。
- **公開報價**：每 5 秒記錄「最後成交價」到 prices，所以走勢圖、K 線彙總表、排行榜都不用改。

**量測與調整**（測試資料庫模擬）：

| 項目 | 結果 |
|---|---|
| 每次 worker 出價（含 10 檔重新掛單、機器人下單、撮合），正式資料量 | 約 100 ms。第一版 248 ms：每檔股票各查一次「目前有效的事件影響」，在 58 萬筆報價、8 千則事件的正式資料上每次 12.5 ms。改成一次查完 10 檔，並把時間範圍限縮在最近 1 小時（事件最長 2 分鐘），再加上「只在報價真的跨越對手時才撮合、沒變的掛單不更新」後降到約 100 ms。舊版行情 worker 光查事件影響就要約 125 ms |
| 正式資料遷移演練（還原到獨立資料庫） | 遷移 3.4 秒；模擬 1 小時後 14 項稽核全為 0，兩位玩家的現金與持股完全保留 |
| 模擬 2 小時（1,440 次出價） | 10 檔的日漲跌都在 ±10% 內來回，沒有卡在漲跌停；14 項稽核全為 0 |
| 資料成長 | 原本約 8 MB／小時，改成「機器人之間的成交只寫 trade_fills、不寫 orders 與 cash_ledger」後約 3 MB／小時（約 75 MB／天） |

**過程中稽核抓到的問題**：第一版造市商會「就地改價」以保留掛單的時間優先，但這會讓已部分成交的委託，限價事後被改掉，導致歷史成交看起來比限價還差（稽核 `fills_respect_limits` 一次出現 1,743 筆）。修正方式是：有成交紀錄的委託不能再改價（新增觸發器檢查），造市商改為撤單重掛。這是「讓資料庫自己守住規則」比「只靠程式檢查」更可靠的實例。

### 9.3 價格模型 v4 與事件產生的改進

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

### 9.3.1 停機空白補資料與稽核效能

主機關機時 worker 不會產生報價，`market_batches` 之間出現 6–134 小時的空白，圖表上是一段空白（共 10 段、約 292 小時）。`bin/backfill-gaps.php` 為每段空白產生模擬報價：

- 以關機前最後一筆與開機後第一筆真實報價為兩端，對數價格走「直線＋布朗橋」，再加上價格模型 v4 的短期情緒（均值回歸、30% 全市場同步）與新聞衝擊，兩端都準確接上真實報價。
- 套用與真實出價相同的限制：每 5 秒 ±2.5%、每個台北交易日 ±10%，價格不低於 1 元；約 40% 的 5 秒報價沿用上一筆，模擬「最後成交價」沒更新。
- 每 10 分鐘的報價一個交易寫入，不會長時間卡住正在運作的 worker；寫入 `prices` 時觸發器同步更新 `price_bars_1m`。
- 只寫報價，不寫成交、委託、現金或事件，所以資產與稽核不受影響；`history_backfills` 記錄每段補過的空白、筆數與亂數種子，模擬資料可追溯也可重現。
- 模型加入趨勢後，以 `--redo` 依 `history_backfills` 只刪除每段空白「內部」的模擬報價（兩端真實報價保留，刪除觸發器同步更新 K 線），再用新模型重畫；同時補上重啟網站留下的 20 秒小空白。

同時發現稽核 `filled_quantity_equals_fills` 在 15 萬筆委託上要跑超過 10 分鐘：子查詢 `buy_instruction_id=i.id OR sell_instruction_id=i.id` 讓 MySQL 無法使用索引。改為把成交表依買方、賣方各掃一次（`UNION ALL` 後 `GROUP BY`）再與委託表連接，結果相同，正式資料上降到約 0.7 秒，14 項稽核合計約 1.2 秒。

### 9.3.2 公司規模、潮汐指數與 TradingView 圖表（2026-12-04）

參考組員 Tim 版本「每檔股票各自的流動性與波動」設定，替 10 間公司加上虛構的規模與個性：

- `companies.shares_outstanding`（發行股數）與 `volatility_pct`（波動倍數，100＝平均）。來源是 `config/market.php`，每次 setup 由 `CompanyProfiles::sync` 寫入；欄位由遷移自動新增，舊資料不需重建。
- **市值**＝發行股數 × 股價，不另外存欄位，避免和報價不一致（是由 `prices` 推導的值）。
- **造市深度**：造市商每檔的掛單量 ＝ 平均量 × √(市值 ÷ 平均市值)，限制在 40%–250%。大公司要推動 1% 需要更多資金，小公司較容易被拉抬。
- **個股波動**：價格模型的短期情緒與趨勢雜訊乘上 `volatility_pct`；例如 VOLT 150%、BANK 70%。
- **潮汐指數 TIDE**：市值加權，全部股票回到初始價時為 1000：`1000 × Σ(股數 × 現價) ÷ Σ(股數 × 初始價)`。指數不另存表，歷史走勢在查詢時由 `price_bars_1m`（整分鐘間隔，`HAVING COUNT(*)=公司數` 只取十檔都有資料的分鐘）或原始 `prices` 彙總算出；正式資料上 1 週約 0.37 秒、全部歷史約 0.2 秒。
- **成交量與消息標記**：歷史 API 另回傳每根 K 線的成交股數（`trade_fills` 依時間分桶加總）及區間內影響這檔股票的消息（`event_impacts`）。為此在 `trade_fills` 加索引 `(competition_id, symbol, created_at)`，避免依時間掃描全表。

前端走勢圖改用 TradingView 開源的 **Lightweight Charts 5.3**（Apache-2.0，檔案放在 `public/vendor/lightweight-charts`，保留授權檔與圖上的 TradingView 標誌作為署名）。參考它的教學範例加入：圖例（開高低收、漲跌、成交量、該根消息）、成交量窗格、MA5／MA20、自己的成交點與未成交限價委託線、參考價／漲跌停／持股平均成本價線、浮水印、往左拖到底自動載入更早資料，以及新報價即時更新。網站的 CSP 只允許自家腳本，所以函式庫放在本機而非 CDN；它為標誌插入的那段樣式以 SHA-256 雜湊個別放行。

### 9.3.3 更接近真實的下單：流動性與有效期別（2026-12-04）

實測時發現用全部資金「最大」買進，只成交約 2 萬元就因為 `partial_no_liquidity` 取消：造市商在漲停附近只掛很薄的賣單，市價單吃完五檔就停了。比照台股做了三件事：

- **造市深度加 4 倍**：造市商每 1% 價格區間的掛單金額由 5 萬元提高到 20 萬元（`MarketBots::NOTIONAL_PER_PCT_CENTS`），一般公司用整筆起始資金 10 萬元買進只會推動約 0.4%–2%。其他機器人的下單量維持原尺度（`BOT_NOTIONAL_PER_PCT_CENTS`），所以價格動態不變；造市商每檔的買單資金上限為總資金 ÷ 公司數，避免單一股票把它的錢圈存光。
- **有效期別 ROD／IOC／FOK**：`trade_instructions` 新增 `time_in_force`（NULL 代表舊資料，限價視為 ROD、市價視為 IOC）。ROD 當日有效，台北日期換日後第一個 tick 由 `TradingEngine::expireDay` 取消（`expired_end_of_day`）；IOC 立即成交否則取消剩餘；FOK 在寫入任何資料前先試算委託簿，不能全部成交就整筆拒絕（`fok_not_filled`）。
- **市價 ROD**：未成交的部分以市價單留在委託簿，依台股規則**優先於所有限價單**成交；成交價取同側最佳限價（相當於證交所的「轉換參考價」），一定落在當日漲跌停內。買方資金以當日漲停價圈存（新欄位 `protect_price_cents`），每次成交後依剩餘股數縮小，資料庫的圈存觸發器與一致性稽核都改用 `COALESCE(limit_price_cents, protect_price_cents)` 驗證。

下單介面的「最大」也改為看委託簿：限價以限價圈存計算，市價 ROD 和券商一樣以漲停價計算，市價 IOC／FOK 則逐檔走過可見的五檔、在資金內能成交多少就填多少；預估金額顯示前五檔可立即成交的股數與均價，並說明剩餘股數會留在委託簿或被取消。`tests/time-in-force.php` 驗證以上規則（66 項）。在測試資料庫各跑 720 個 tick（1 小時）比較：每 tick 標準差 18.3 → 16.8 bps、每小時高低幅度 7.9% → 6.1%、每分鐘成交 95 → 79 筆，走勢略為平穩但仍有明顯波動，一致性稽核皆為 0。

### 9.3.4 價格真實度：升降單位、降低波動、會累積的長期價值（2026-12-04）

**問題（正式資料唯讀統計，2026-12-04）**：過去 24 小時 10 檔的日內高低幅度 13–17%，12/2 有 8 檔、12/4 有 5 檔碰到漲跌停；台股大型股通常是 2–4%。成交價可以落在任何一分錢，沒有升降單位；造市商最近一檔離中心價 0.15%，買賣價差 0.3%。另外 `companies.long_run_cents` 自價格模型 v4 上線後就固定不變，新聞的永久影響約 5 天就被拉回去。

**升降單位**（`MarketRules::tick`）：10 元以下 0.01、50 元以下 0.05、100 元以下 0.1、500 元以下 0.5、1000 元以下 1、以上 5 元。每個區間的分界都是下一級升降單位的倍數，所以進位、捨去不會跑出格點。

- 下單：限價不在格點上回 `invalid_tick_size`，訊息附上上下兩個合法價格；下單介面也先擋下。
- 漲跌停：漲停價往下、跌停價往上取到格點，兩者都不超過 ±10%。
- 資料庫：`trade_fills_guard_bi` 依同樣規則重算漲跌停，並拒絕不在格點上的成交（`tick_size`）。因為主機開了 binary log，建立預存函式需要額外權限，所以把升降單位表直接寫在觸發器裡。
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

### 9.4 NoSQL 對照

game_events.payload 用 JSON 存事件文件，屬於「關聯式資料庫中的文件模型」；需要被查詢、彙總的欄位則正規化到 event_impacts。這是 RDBMS 與文件資料庫取捨的實例。

## 10. 15 分鐘報告建議流程

| 時間 | 內容 |
|---|---|
| 0–2 分 | 背景與需求：角色、功能（第 1 節） |
| 2–5 分 | ER 圖、正規化與刻意反正規化（第 2、3 節） |
| 5–9 分 | 系統展示：未登入看行情與五檔委託簿 → 註冊領本金 → 市價單吃掉多檔掛單（看成交明細與手續費）→ 點委託簿價格掛限價單 → 帳戶、流水與 CSV 匯出 → 排行榜與機器人 |
| 9–12 分 | 交易與並行控制：兩分頁同時下單不會超支、重送只成交一次；直接寫 SQL 違規被觸發器擋下；樂觀 vs 悲觀並行控制（第 3.4、5 節） |
| 12–14 分 | 查詢最佳化實驗與 K 線彙總表、負載測試、自動恢復（第 7、8、9 節） |
| 14–15 分 | 限制與未來工作 |

## 11. 限制與未來工作

- 備份目前只存在同一顆硬碟；可設定 `MARKET_BACKUP_COPY_TO` 另存一份到外部位置。binary log 已開啟，但「備份＋binlog」的時間點還原尚未演練。
- 重新開機後的自動啟動已設定完成，但尚未實際重新開機驗證。
- 單一伺服器部署，尚未做資料庫複寫或負載平衡。
- 所有寫入共用一把市場鎖；worker 每次出價約占用 100 ms。玩家很多時可以改成「每檔股票一把鎖」。
- 成交表每天約增加 75 MB；長期營運需要依日期分割（partition）或把舊成交搬到彙總表。
