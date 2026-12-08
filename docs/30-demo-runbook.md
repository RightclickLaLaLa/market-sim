# Demo 當天操作手冊

給 Demo 當天用：全班同學同時連線，加上幾個 AI Agent 一起交易。所有指令都在 PowerShell 中執行，工作目錄是 `C:\Users\Administrator\Desktop\market-sim\outputs\market-sim`。

## 1. 承載能力（2026-12-05 實測）

| 情境 | 結果 |
|---|---|
| 150 位訪客透過 Apache 每秒輪詢（唯讀） | 140 req/s，p50 18 ms、p95 50 ms、p99 74 ms，零錯誤 |
| 同時有 40 人在測試庫交易（每 3 秒一張單） | 快照 p50 6 ms；下單 p50 15 ms、p95 84 ms |
| worker tick（持有市場鎖） | 約 120–190 ms |
| MySQL | buffer pool 1 GB（正式資料約 0.6 GB），max_connections 300 |
| Apache | mod_fcgid 最多 32 個 php-cgi，所以網站最多同時使用 32 條資料庫連線 |
| 註冊／登入限制 | 每個帳號 10 次／10 分鐘；每個來源 IP 300 次／10 分鐘（全班共用校園 IP 也夠用） |
| Agent API | 每把金鑰 60 次請求／分鐘，超過回 429 和 `Retry-After` |

2026-12-08 另外用 40 個真的 Chrome 手機頁面從外網開正式網站（經 Cloudflare）：每秒 42 個請求、p50 312 ms、p95 380 ms、零錯誤。本機測試庫：35 人同時按「開始玩」全部成功（最慢 0.65 秒）；35 人每 3 秒下一張單，p95 85 ms。

Apache 剛重新啟動時，php-cgi 要逐一啟動，前幾秒偶爾會有約 1 秒的延遲。上台前先暖機（見 2.3）。

## 2. Demo 前

### 2.1 前一天

- 不再部署新程式。如果一定要部署，部署後要跑完整測試和 2.2 的檢查。
- 手動備份一次：`powershell -ExecutionPolicy Bypass -File scripts\backup.ps1`，然後確認 `work\db-backups\backup.log` 最後一行是 `OK`。
- 確認上台的人有管理員帳號，登入後在走勢圖下方看得到「展示控制」。沒有的話在主機執行 `php bin/admin.php promote --username=帳號`。
- 準備好要給同學的網址：https://rightclickhohoho.dpdns.org/ ，投影機則開大螢幕頁：https://rightclickhohoho.dpdns.org/screen.php （畫面會自帶加入 QR code，滑鼠移到右下角可按「全螢幕」）。
- 先建立要給 Agent 用的 API 金鑰：登入網站後到「API 金鑰」頁建立，權限選「交易：包含讀取與代下單」。說明頁在 `/agent.php`。

### 2.2 當天早上的檢查

```powershell
Get-Service MarketSimMySQL,MarketSimApache,Cloudflared | Format-Table Name,Status
Get-ScheduledTask MarketSimWorker,MarketSimWatchdog,MarketSimBackup | Format-Table TaskName,State
```

三個服務都要是 `Running`，MarketSimWorker 要是 `Running`。

```powershell
$s = Invoke-RestMethod http://127.0.0.1:8080/game-api.php?view=lite
"worker_online=$($s.worker_online) last_quote=$($s.last_quote_at) server=$($s.server_time)"
```

`worker_online` 要是 `True`，而且 `last_quote_at` 和 `server_time` 相差不超過 10 秒。

```powershell
Get-Content ..\..\work\runtime\php-error.log -Tail 20
```

確認最近沒有 `Too many connections` 或 `Fatal error`。測試庫留下的 `Trading risk: ... membership 6 symbol RCAI` 是測試刻意製造的情境，不用理會。

### 2.3 上台前 5 分鐘：暖機

```powershell
python tests\load-test.py http://127.0.0.1:8080 30 10
```

這是唯讀測試，讓 php-cgi 程序先啟動好。錯誤數要是 0。

## 3. Demo 進行中

### 3.1 15 分鐘流程

平常 15 分鐘一檔股票上下約 1%，看不出來，所以開場時由管理員按「展示控制」的「開始 20 分鐘」。**當天只開一次**：開一次大盤約漲 5%，每日漲停是 10%，彩排請在前一天做。市場時鐘保持 **1×**：加速時一則消息幾秒就結束，看不清楚。

| 時間 | 做什麼 | 觀眾看到什麼 |
|---|---|---|
| 0–2 分 | 投影機開 `/screen.php`；同學掃 QR code、按「開始玩」、填名字加入 | 大螢幕海浪隨加入人數上升，同學的名字一個個浮出 |
| 2–7 分 | 管理員在手機「展示控制」按「比一局：手動結束」（或 5／10 分鐘，會自動開展示模式）；同學可買進、放空並開 1×–5× 槓桿搶排名，想收尾時管理員隨時按「結束這一局」 | 大螢幕切換為計時＋十家公司色塊＋即時前 9 名；5 人合力滿倉可將個股拉向漲停；結束瞬間全場一起看前三名頒獎台 |
| 7–10 分 | 點進右鍵AI 與元智AI，管理員發「好消息」並往下滑看「誰在買賣」與財務報表 | 兩家公司反向連動；大股東與最新交易是在場同學；「我的」頁看總資產走勢線與持股今天賺賠 |
| 10–13 分 | 全市場「壞消息」再接「好消息」（間隔 30 秒以上） | 回首頁看十家色塊一起轉綠、再轉回紅色 |
| 13–15 分 | 看排行榜，再切到進階模式的「市場分析」和「管理」的登入紀錄 | 一局／今日名次、資料倉儲、資料探勘、登入人數 |

### 3.2 注意事項


- **不要**在 Demo 期間對測試庫跑負載測試：測試庫和正式站共用同一台 MySQL。
- 一般的觀察方式：開「市場分析」頁和排行榜；需要時再看上面的 `worker_online`。

## 4. 狀況處理

| 症狀 | 先檢查 | 處理 | 預估恢復時間 |
|---|---|---|---|
| 報價停住，畫面顯示「行情更新延遲，交易暫停」 | 2.2 的 `worker_online` | `Start-ScheduledTask MarketSimWorker`（worker 連續失敗 15 次會自己結束並由排程重啟；watchdog 每分鐘也會檢查） | 數秒到 1 分鐘 |
| 網站完全打不開（本機也不行） | `Get-Service MarketSimApache` | `Restart-Service MarketSimApache -Force`，再做 2.3 暖機 | 約 6 秒 |
| 本機可以、外網不行 | `Get-Service Cloudflared` | `Restart-Service Cloudflared` | 約 10 秒 |
| 所有 API 回「暫時無法完成操作」 | `Get-Service MarketSimMySQL`、php-error.log | `Restart-Service MarketSimMySQL -Force`，接著 `Start-ScheduledTask MarketSimWorker` | 約 20–30 秒 |
| 同學註冊時看到「嘗試過於頻繁」 | 是否同一帳號一直輸錯密碼（每帳號 10 次） | 等 10 分鐘，或改用別的帳號名稱 | — |
| Agent 收到 429 | 是否超過每把金鑰每分鐘 60 次 | 讓 Agent 依 `Retry-After` 等待；有需要就多發幾把金鑰 | — |
| 有人惡意洗單或灌資金 | 管理頁 | 管理員可以終止市場事件；資金只有管理員能發放 | — |

最壞情況（資料損壞）：用 `scripts\restore.ps1` 還原最近一次備份，再用 binlog 補到故障前（見課程報告 §6.1）。

## 5. Demo 後

- 手動備份一次，留存 Demo 當天的完整資料，供報告使用。
- 「市場分析」頁的 OLAP 與資料探勘結果會反映當天的真實交易，可以截圖放進報告。
