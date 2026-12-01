> 最新狀態：已改為強制帳號制，取消遊客／體驗帳號；識別方式為唯一帳號＋姓名＋密碼，並新增 agent API。此文件保留先前階段的規劃／驗證，現況請看 README 與 06–08 文件。

# 可操作投資競賽 MVP 設計與實作計畫

本次依使用者「實際試做、介面直觀」要求實作原已選定的方案二。不接 AI、不變更 Cloudflare。PHP 8.4 + MySQL 8.4 InnoDB；開發 HTTP 入口仍用 PHP 內建伺服器，Apache 正式部署另行處理。

## 體驗與視覺

首頁直接顯示市場，不先要求登入。主要導覽：市場總覽、我的資產、排行榜、事件中心。提供一鍵建立獨立體驗帳號及正式註冊登入；帳號未參賽時顯示取得 100 萬虛擬本金的加入按鈕。市場選公司後顯示走勢、相關事件與買賣區。買賣表單有可用現金／持股、股數、快捷比例、估算金額、確認步驟與成交回饋；實際價由伺服器決定。空白、載入、錯誤、過期行情皆有明確提示。

沿用深海藍品牌，採淺灰藍背景、白色主要區域、明確邊界；數據使用等寬數字，中文標題／本文使用系統黑體。色彩：ink #182e43、primary #225c8b、background #f3f6f8、border #dce4eb、利多 #ac3d41、利空 #24745b。漲跌同時使用正負號與文字；一般文字至少 14px、本文 16px、主要操作 44px 以上。簽名元素是可點選的六家公司市場列表，價格、走勢與交易在同一工作區連動。手機改成單欄與清晰導覽，買賣表單不受固定元素遮擋。使用 native dialog 提供鍵盤與 Escape 關閉，不用提示文字代替 label。

## API 合約（public/game-api.php）

GET 回傳：

```json
{
  "server_time":"UTC ISO8601", "worker_online":true,
  "user":{"id":1,"name":"玩家","email":"...","is_demo":false},
  "competition":{"id":1,"name":"秋季模擬投資挑戰","status":"active","starts_at":"ISO","ends_at":"ISO","initial_cash_cents":100000000,"last_tick_at":"ISO","next_tick_at":"ISO","next_event_at":"ISO"},
  "membership":{"id":1,"cash_cents":100000000},
  "portfolio":{"cash_cents":100000000,"holdings_value_cents":0,"equity_cents":100000000,"profit_cents":0,"return_pct":0,"rank":1,"positions":[]},
  "companies":[{"symbol":"NOVA","name":"星河科技","sector":"科技","price_cents":12500,"change_bps":12,"history":[{"at":"ISO","price_cents":12500}],"owned_quantity":0}],
  "events":[{"id":"uuid","title":"...","sentiment":"positive","scope":"market","target_name":"全市場","affected_symbols":["NOVA"],"impact_bps":10,"active_at":"ISO","expires_at":"ISO","trigger":"scheduled"}],
  "orders":[{"id":1,"symbol":"NOVA","company_name":"星河科技","side":"buy","quantity":10,"price_cents":12500,"amount_cents":125000,"created_at":"ISO"}],
  "leaderboard":[{"rank":1,"name":"玩家","is_me":true,"is_demo":false,"equity_cents":100000000,"return_pct":0}]
}
```

未登入 user／membership／portfolio 為 null，orders 為空。position：symbol、name、quantity、cost_basis_cents、market_value_cents、unrealized_cents。所有金額以整數分傳輸，顯示格式 NT$；1,000,000 元 = 100,000,000 分。GET 可給訪客市場與排行榜，不包含他人 email／現金／訂單。

POST `application/json` + X-CSRF-Token（index.php meta csrf-token），回傳 `{ok:true, ...}`；失敗 `{error:"中文訊息", code:"..."}`，狀態碼對應錯誤。動作：

- `{action:"demo"}`：建立新的個人體驗帳號並加入，不共用其他人的體驗帳號。
- `{action:"register",name,email,password}`：建立帳號並登入；密碼至少 8 字元。
- `{action:"login",email,password}`／`{action:"logout"}`。
- `{action:"join"}`：加入唯一展示競賽，初始本金只發一次。
- `{action:"order",symbol,side:"buy"或"sell",quantity:整數,idempotency_key:UUID}`：回傳 `{ok:true,order:{id,symbol,side,quantity,price_cents,amount_cents,created_at}}`；重送相同內容回原結果，變更內容 409。

使用 session CSRF、註冊及登入時 regenerate_id、PDO 真預備查詢；型別、股數與競賽狀態由後端檢查。資料外洩、stack trace 不傳前端。

## 後端與排程

獨立本機 MySQL 綁定 127.0.0.1:3307，資料在 work/runtime/mysql-data；帳密放 storage/db.local.php 並排除壓縮檔。schema、seed、setup script 可重建；不改變既有 MySQL／Cloudflare 服務。worker 每 2 秒檢查：價格每 30 秒一批、事件每 120 秒一則；排程與交易先鎖 competition，所有價格完整寫入才 commit。測試透過注入 Randomizer 固定序列；正式用隨機來源。停機不大量補發。

使用者、競賽、參賽者、公司、價格批次、歷史價格、事件／影響清單、持股、訂單、現金流水、最終快照採關聯表。歷史走勢初始提供 30 個明確標示的模擬暖身批次，非真實市場資料。排行榜的示範對手以資料庫內實際持股估值，名稱標示示範。

## 任務與驗收

- [x] MySQL 可攜式環境、PHP PDO extension、schema 與獨立應用帳號；先寫 integration test 驗證缺少 service 的失敗。
- [x] GameService：註冊登入、加入去重、交易／成本／流水、重送去重、快照與排名；資料庫交易測試。
- [x] 市場排程：事件續接既有 EventProvider，整數價格公式、事件有效期、批次去重與陳舊行情拒單；兩獨立 DB 連線測試。
- [x] 前端：建立視覺元件、導覽、行情／走勢、交易確認、資產、紀錄、排名、事件與手機版；瀏覽器完成完整體驗交易流程。
- [x] 啟動停止包含本專案 worker 與 DB 的安全生命週期，保留原事件原型；不覆蓋原 Tunnel。
- [x] 核心回歸、HTTP、DB 併發、重送、收盤、前端桌面／手機／鍵盤檢查，更新文件與 source zip。
