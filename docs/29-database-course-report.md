# 資料庫管理實務（IM321）期末專題：潮汐市場

> 依課程大綱「需求分析 → 概念設計 → 邏輯設計 → 資料庫建置 → 應用程式開發」整理，並對應課堂主題（索引、查詢最佳化、交易管理、並行控制與復原、資料倉儲）。數字皆為 2026-12-02 在實際系統上量測。

## 0. 摘要

潮汐市場是一個多人模擬股票投資競賽網站，以 **MySQL 8.4（InnoDB）＋ PHP 8.4 ＋ Apache 2.4** 開發，已透過 Cloudflare Tunnel 公開上線（https://rightclickhohoho.dpdns.org/）。系統有 10 間虛構公司，每 5 秒更新一次報價、每 30 秒產生一則市場事件。玩家可以市價或限價買進、賣出、放空、回補；管理員可發放資金；外部 AI Agent 可用 API 金鑰讀取行情、下單，或（管理員專用）發布市場事件。

| 規模（正式資料庫） | 數值 |
|---|---|
| 資料表／外鍵 | 22 張／39 個（含 1 分鐘 K 線彙總表） |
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
| F4 | 每 30 秒產生市場事件，事件影響個股與其競爭對手 | game_events、event_impacts、company_relationships |
| F5 | 市價／限價買賣、放空與回補，限價單可撤銷 | orders、trade_instructions、positions、short_positions |
| F6 | 所有現金異動都有流水帳，可對帳 | cash_ledger |
| F7 | 管理員發放資金，同一請求重送只入帳一次 | admin_grants、admin_role_audit |
| F8 | API 金鑰（只存雜湊）、Agent 操作審計 | api_keys、agent_audit |
| F9 | 管理員 Agent 發布／終止市場事件 | market_interventions |
| F10 | 排行榜與歷史走勢圖（K 線） | 由 memberships、positions、prices 查詢產生 |

### 1.3 非功能需求

- **一致性**：任何並行操作都不能超賣、超支或重複入帳（第 5 節）。
- **可用性**：開機自動啟動、程式掛掉自動恢復（第 8 節）。
- **效能**：上百人同時在線仍維持低延遲（第 8 節）。
- **安全**：密碼雜湊、CSRF 防護、Session Cookie 為 Secure／HttpOnly／SameSite=Strict、所有 SQL 皆用預備陳述式。

## 2. 概念設計（ER 模型）

完整 ER 圖（22 張表）見 [er-diagram.md](er-diagram.md)，由 `bin/er-diagram.php` 直接讀取資料庫結構產生，保證與實際系統一致。以下是核心實體：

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
companies(symbol PK, name, sector_code, sector, initial_price_cents)
market_batches(id PK, competition_id FK, slot_at, UK(competition_id,slot_at))
prices(batch_id PK/FK, symbol PK/FK, price_cents, change_bps, noise_bps, event_bps)
orders(id PK, membership_id FK, symbol FK, batch_id FK, side, quantity, price_cents, idempotency_key, UK(membership_id,idempotency_key))
positions(membership_id PK/FK, symbol PK/FK, quantity, cost_basis_cents)
cash_ledger(id PK, membership_id FK, order_id FK UK, grant_id FK UK, entry_type, delta_cents, balance_after_cents)
```

### 3.2 正規化分析

以 prices 為例，函數相依只有 `(batch_id, symbol) → price_cents, change_bps, noise_bps, event_bps`。報價時間 `slot_at` 只依賴 batch_id，所以放在 market_batches，而不是在每一列 prices 重複存一次（否則會有遞移相依、違反 3NF）。其餘表同理：每個非鍵屬性完全且只依賴整個主鍵，**符合 3NF，大多數表也符合 BCNF**。

### 3.3 刻意的反正規化（及其一致性保證）

| 欄位 | 可由什麼推導 | 為什麼仍保存 | 如何保證一致 |
|---|---|---|---|
| memberships.cash_cents | cash_ledger 的 delta 總和 | 每次下單都要檢查餘額，不能每次加總整本流水帳 | 餘額與流水在**同一筆交易**中更新；測試 `game.php` 會核對「流水加總＝餘額」 |
| cash_ledger.balance_after_cents | 前面所有 delta 的累加 | 查帳時可直接看到每筆後的餘額 | 同上，同一筆交易寫入 |
| positions | orders 的累計 | 持股與成本每秒都要讀 | 成交與持股在同一筆交易更新 |
| price_bars_1m（1 分鐘 K 線） | prices 依分鐘彙總 | 走勢圖不必每次掃描數十萬筆 5 秒報價（第 9 節） | prices 上的觸發器在**同一筆交易**中重算受影響的分鐘；`HistoryBars::audit` 用 `EXCEPT` 比對全表，正式資料差異為 0 |
| game_events.payload（JSON） | — | 事件是「文件」，欄位隨規則版本演進 | 需要查詢的部分（影響哪支股票、幾 bps）另外正規化到 event_impacts |

### 3.4 完整性限制

- **主鍵／外鍵**：39 個外鍵，全部由 InnoDB 強制。
- **唯一鍵當業務規則**：`UNIQUE(membership_id, idempotency_key)` 讓同一筆請求重送只成交一次；`cash_ledger.order_id UNIQUE` 讓一筆成交只入帳一次。
- **CHECK**：`cash_cents >= 0`（不能透支）、`price_cents >= 100`、`quantity > 0`、發放金額 100～10,000,000 分；K 線表要求 `low ≤ open, close ≤ high`。
- **觸發器**：`prices` 的 INSERT／UPDATE／DELETE 觸發器呼叫預存程序 `refresh_price_bar_1m`，維護衍生資料（第 9 節）。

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

**驗證**（實際用多條 MySQL 連線同時送出請求）：

| 測試 | 驗證內容 |
|---|---|
| tests/concurrency.py | 並行下單不會超支、超賣，也不會重複成交 |
| tests/trading-concurrency.py | 圈存、重複撤單、放空保證金、撤單與成交搶同一筆委託 |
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

**實作中遇到的兩個問題**（適合在報告中說明「量測→發現→修正」）：

1. **觸發器造成 90 秒鎖住市場**：網站每次啟動都會同步商品目錄，對全部 57.8 萬筆報價執行一次「值不變」的 `INSERT … ON DUPLICATE KEY UPDATE`。MySQL 對這種情況仍會觸發 UPDATE 觸發器，等於呼叫預存程序 57.8 萬次，而且全程持有市場鎖。結果 setup 花了 91 秒，worker 等鎖逾時，正式報價中斷約 90 秒（之後自動恢復）。修正方法是讓觸發器先比較 `OLD` 與 `NEW`，沒有實際變更就跳過，setup 降回 2.9 秒。
2. **LATERAL 子查詢用不到範圍索引**：計算「分鐘內的缺口」時，原本對每個有缺口的分鐘做 LATERAL 子查詢。`EXPLAIN ANALYZE` 顯示，MySQL 對引用外部欄位的條件無法使用 `slot_at` 的範圍索引，每次都掃描 57,843 列，整個查詢反而變成 2 秒。改成先列出有缺口的分鐘，在 PHP 中把相鄰分鐘合併成區間，再用一個多區間條件（`slot_at BETWEEN … OR …`）一次做索引範圍掃描，降到 47 ms。

### 9.2 NoSQL 對照

game_events.payload 用 JSON 存事件文件，屬於「關聯式資料庫中的文件模型」；需要被查詢、彙總的欄位則正規化到 event_impacts。這是 RDBMS 與文件資料庫取捨的實例。

## 10. 15 分鐘報告建議流程

| 時間 | 內容 |
|---|---|
| 0–2 分 | 背景與需求：角色、功能（第 1 節） |
| 2–5 分 | ER 圖、正規化與刻意反正規化（第 2、3 節） |
| 5–9 分 | 系統展示：未登入看行情 → 註冊領本金 → 下單（市價／限價）→ 帳戶與流水 → 管理員發放資金 → 排行榜與走勢圖 |
| 9–12 分 | 交易與並行控制：兩分頁同時下單不會超支、重送只成交一次（第 5 節） |
| 12–14 分 | 查詢最佳化實驗與 K 線彙總表、負載測試、自動恢復（第 7、8、9 節） |
| 14–15 分 | 限制與未來工作 |

## 11. 限制與未來工作

- 備份目前只存在同一顆硬碟；可設定 `MARKET_BACKUP_COPY_TO` 另存一份到外部位置。binary log 已開啟，但「備份＋binlog」的時間點還原尚未演練。
- 重新開機後的自動啟動已設定完成，但尚未實際重新開機驗證。
- 單一伺服器部署，尚未做資料庫複寫或負載平衡。
