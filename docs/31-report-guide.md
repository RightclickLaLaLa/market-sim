# 報告導覽：先學這 6 個檔案就夠了

給要上台的人看。不用讀完整個專案，照這份的順序讀，就能講清楚「這個系統怎麼運作」和「資料庫做了什麼」。

## 一句話

很多人同時買賣虛構股票。**每一筆買賣都在一個資料庫交易裡完成，錢和股票不會算錯，就算程式寫錯，資料庫也會擋下來。**

## 整體怎麼運作

```mermaid
flowchart LR
  A[手機、電腦、AI] -->|每秒查詢、下單| B[game-api.php<br/>agent-api.php、mcp.php]
  B --> C[GameService<br/>總管]
  W[market-worker.php<br/>每 5 秒一次] --> C
  C --> D[TradingEngine<br/>下單與撮合]
  D --> E[(MySQL<br/>27 張表、11 個觸發器)]
```

- **網站**：使用者按買進，瀏覽器呼叫 `public/game-api.php`。
- **背景程式**：`bin/market-worker.php` 每 5 秒產生一次報價，順便讓機器人交易。
- 兩邊用的是**同一套**下單程式，機器人沒有特權。

## 先讀這 6 個檔案（照順序）

| 順序 | 檔案 | 看什麼 |
|---|---|---|
| 1 | `database/schema.sql` | 資料表長什麼樣子。先看下面的 8 張主要表 |
| 2 | `src/Db.php` | 查詢用的小工具：`rows`、`row`、`value`、`run`，還有交易 `tx` 和市場鎖 `lockMarket` |
| 3 | `src/TradingEngine.php` | 只看 `order()`、`match()`、`settle()`、`settleParty()` 四個函式 |
| 4 | `database/triggers.sql` | 資料庫自己擋錯的規則，只有 92 行 |
| 5 | `src/GameService.php` | 只看 `tick()` 和 `quote()`：每 5 秒發生什麼事 |
| 6 | `src/IntegrityAudit.php` | 16 條對帳查詢，健康時全部是 0 |

其他檔案是附加功能（AI 接入、頭像、財報、報表、畫面），被問到再查最後一節。

## 8 張主要的表

| 表 | 存什麼 |
|---|---|
| `users` | 帳號（玩家、管理員、5 個機器人） |
| `memberships` | 一個人在比賽裡的**現金** |
| `companies` | 10 間公司 |
| `prices` | 每 5 秒每間公司一筆報價 |
| `trade_instructions` | **委託**：誰想買賣什麼、多少、成交了幾股、圈存多少錢 |
| `trade_fills` | **成交**：一筆同時記買方和賣方 |
| `positions` | 每個人現在有多少股 |
| `cash_ledger` | **總帳**：每次現金增減都記一筆，只增不改 |

關係：一個 `users` 有一個 `memberships`；一個 `memberships` 有很多委託；一筆成交連到兩張委託（買和賣）。完整的圖在 [er-diagram.md](er-diagram.md)。

## 最重要的流程：按下「買進」之後

全部在**同一個交易**裡，任何一步失敗就全部復原：

1. **鎖住市場**：`SELECT * FROM competitions WHERE id=1 FOR UPDATE`。大家排隊，一次處理一張單。
2. **是不是重送？** 每張單有一個 `idempotency_key`。網路斷線重按，同一個 key 只會成交一次。
3. **檢查**：市場有沒有開、價格有沒有在漲跌停內、錢夠不夠。
4. **寫入委託**，同時圈存需要的錢。
5. **撮合**：找對面價格最好的，價格一樣就找最早掛的（價格優先、時間優先）。
6. **交割**：寫成交紀錄，買方扣錢加股票，賣方加錢減股票，各寫一筆總帳。
7. 提交。

## 每 5 秒發生什麼

`GameService::tick()`：時間到就發新聞 → 算每間公司的合理價 → 換日取消舊委託 → 虧太多的槓桿部位強制平倉 → 5 個機器人依合理價買賣 → **最後成交價**就是新報價。

所以新聞不是直接改股價，而是影響機器人願意出的價格，再由真的成交決定股價。

## 對應到課程

| 課程主題 | 我們的例子 | 在哪裡 |
|---|---|---|
| 主鍵、外鍵、CHECK | 55 個外鍵、35 個 CHECK，例如現金不能是負的 | `database/schema.sql` |
| 交易、鎖 | 下單整段是一個交易，先鎖市場 | `src/TradingEngine.php` 的 `order()` |
| 觸發器 | 8 個：6 個擋錯、2 個自動彙總 | `database/triggers.sql` |
| 檢視表 | 4 個，例如總資產 `v_account_equity` | `database/views.sql` |
| 資料倉儲 | 星狀綱要的事實表 `fact_trading_daily`，用 ROLLUP 看日、公司、身分 | `src/Analytics.php` 的 `Warehouse` |
| 資料探勘 | 迴歸、異常偵測、k-means、關聯規則 | `src/Analytics.php` 的 `MarketMining` |
| 死結、隔離等級 | 用真的兩條連線示範 | `bin/transaction-demo.php` |
| 備份還原 | 誤刪三張表後，用備份加 binlog 救回來 | `bin/pitr-drill.php` |

最後兩個只能在測試資料庫執行。

## 現場可以打的 4 個查詢

```sql
-- 1. 誰最有錢（總資產由檢視表算好）
SELECT name, cash_cents/100 AS 現金, equity_cents/100 AS 總資產
FROM v_account_equity WHERE bot_kind IS NULL ORDER BY equity_cents DESC LIMIT 5;

-- 2. 最新 5 筆成交，看得到買方和賣方
SELECT symbol, price_cents/100 AS 價格, quantity, buyer, seller FROM v_public_tape ORDER BY id DESC LIMIT 5;

-- 3. 對帳：每個玩家的現金要等於總帳加總，查不到任何一列才是對的
SELECT m.id, m.cash_cents, SUM(l.delta_cents) AS 總帳加總
FROM memberships m JOIN users u ON u.id = m.user_id JOIN cash_ledger l ON l.membership_id = m.id
WHERE u.role <> 'bot' GROUP BY m.id HAVING m.cash_cents <> 總帳加總;

-- 4. 資料倉儲：各公司成交量，最後一列是全部合計
SELECT COALESCE(symbol, '全部') AS 公司, SUM(quantity) AS 股數
FROM fact_trading_daily WHERE side = 'buy' GROUP BY symbol WITH ROLLUP;
```

想示範「資料庫會擋」，**只在測試資料庫**執行，會看到 `reserved_exceeds_cash` 錯誤：

```sql
UPDATE memberships SET cash_cents = -1 WHERE id = 1;
```

## 老師可能會問

- **兩個人同時搶最後一股怎麼辦？** 每張單都先鎖市場，第二個人要等第一個人做完，再用最新的資料檢查。
- **全部排隊不會慢嗎？** 每張單只鎖很短的時間。12/05 實測 40 人同時交易，一半的下單在 15 毫秒內完成，95% 在 84 毫秒內。
- **為什麼錢用「分」存整數？** 小數會有誤差，整數加減一定準。
- **程式檢查過了，為什麼還要觸發器？** 程式可能有錯，也可能有人直接下 SQL。觸發器是最後一道防線。
- **為什麼現金和總帳都存，不是重複嗎？** 現金是為了快，總帳是為了查得到原因。兩個在同一個交易裡更新，再用觸發器和對帳確認相等。
- **為什麼 K 線另外存一張表？** 每 5 秒一筆報價，資料很多。`price_bars` 先彙總成每分鐘一根，查詢快很多，由觸發器自動維護。

## 其他功能在哪個檔案

| 功能 | 後端 | 畫面 |
|---|---|---|
| 簡單模式（預設） | `game-api.php` | `simple.js`、`simple-chart.js`、`company.js` |
| 進階模式（K 線、五檔、限價、放空） | `game-api.php` | `advanced.js`、`history-chart.js` |
| 兩種模式共用 | — | `parts.js`（格式、表格）、`motion.js`（動畫、局部更新）、`game.js`（登入狀態、每秒更新） |
| 一局比賽、大螢幕 | `src/Rounds.php` | `round.js`、`screen.php`、`screen.js` |
| 槓桿、放空、強制平倉 | `src/TradingEngine.php` 的 `marginCalls()` | 下單畫面 |
| 機器人、股價模型 | `src/MarketBots.php`、`src/PriceModel.php` | — |
| 新聞 | `src/MarketNews.php` | `admin.js` |
| 公司資料、財報、誰在買賣 | `src/CompanyInfo.php` | `company.js` |
| 帳號、頭像、登入紀錄 | `src/Auth.php` | `auth.js`、`admin.js` |
| 市場分析 | `src/Analytics.php` | `analytics.js` |
| AI 接入 | `src/Agent.php`、`src/OAuth.php` | `agent.php` |
