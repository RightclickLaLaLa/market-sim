> 最新狀態：已改為強制帳號制，取消遊客／體驗帳號；識別方式為唯一帳號＋姓名＋密碼，並新增 agent API。此文件保留先前階段的規劃／驗證，現況請看 README 與 06–08 文件。

> 狀態更新：可操作的 PHP＋MySQL MVP 已完成，最新交付範圍與啟動方式請看 README.md、04-mvp-design.md 與 05-mvp-verification.md。本文件保留原始分階段規劃，部分「本次事件原型」段落屬較早階段。

# AI 事件驅動的模擬投資競賽平台：專案規劃

規劃日期：2026-11-17。這份文件區分已實作的事件原型與後續競賽系統；不代表整套系統已完成。

## 目標與範圍

提供同學以相同虛擬本金參加投資競賽的資料庫應用。使用 6 家虛構公司、3 個產業、初始本金 1,000,000 元、整數股、市價立即成交。玩家買賣不推動股價。先以模板產生事件，之後替換事件提供者串接 AI；價格、交易及會計規則始終由程式執行。

課綱依據：需求分析、概念／邏輯設計、資料庫建置、應用程式、15 分鐘背景與系統展示、書面報告；使用 MySQL，後端 PHP、伺服器 Apache。另行選用資料庫須取得教師認可。個人彈性學習報告與本小組專題不同。

## 系統架構

```text
玩家瀏覽器 ─ HTTPS / Cloudflare Tunnel（之後設定）─ Apache public/
                                                       │
                                                  PHP API ─ MySQL 8.4 / InnoDB
                                                       │
背景 PHP worker ─ 每 30 秒更新價格／每 120 秒新增事件 ─────┘
                 │
                 └ EventProvider：模板（現在）→ AI（後續）
```

Apache 負責 HTTP；worker 在沒有瀏覽器連線時也繼續執行。正式系統使用 MySQL 的批次鍵、資料庫交易及列鎖；不依賴瀏覽器 setInterval 修改市場。開發原型使用 PHP 內建伺服器和檔案儲存，尚無 Apache／MySQL 整合。前端輪詢僅讀取結果。

## 本次交付：事件產生器原型

- 純 PHP 8.2+，不需 Composer、不呼叫 AI。
- 事件提供者介面、可重現的種子測試、固定資料結構。
- 全市場、產業、公司三類；利多、利空、中性三種；標題與方向由一致的模板決定。
- 影響強度由程式抽樣成整數基點（1 bps = 0.01%），每次價格更新的事件偏移上限 40 bps；持續 3–8 個 30 秒週期。此為教學假設，不是經校準的金融模型。
- worker 預設每 120 秒新增一則，手動產生不改變原排程；重啟後只補一則，跳過停機期間的歷史事件，避免大量瞬間補發。
- 事件保留上限 100 筆；過期事件留在近期紀錄、但不再有效。累計筆數另存。
- 網頁可依事件範圍與方向手動產生、查看有效／到期事件與 JSON 下載。
- 檔案鎖序列化所有新增作業，暫存檔加 rename 寫入；損壞資料會回報錯誤，不靜默重置。
- 此原型不計算股價、不含帳號／競賽／交易、不作為公開的管理後台。寫入需要同源 session CSRF token；正式版還需管理員登入與權限。

## 市場與交易規則（後續實作）

1. 所有資料庫時間使用 UTC，畫面顯示 Asia/Taipei。競賽運作區間為 starts_at <= now < ends_at。
2. 每 30 秒一個價格批次。事件 active_at <= tick_at < expires_at 才計入；正負事件可相抵，同一事件對每家公司每批次最多套用一次。
3. 價格報酬率以 bps 計算：市場噪音（±10）＋個股噪音（±20）＋有效事件 bps 總和（截斷至 ±100）。最終單次變動截斷 ±150 bps。
4. 新價格 = 前價 × (10000 + bps) / 10000，四捨五入到分，最低 1.00 元。正式運算用整數分及整數 bps，避免浮點金額誤差。使用上述期限與偏移不代表利多後價格必漲。
5. 六家公司只屬於一個產業；市場／產業／公司事件先展開成明確的公司影響清單再入庫。AI 不得直接輸出或寫入成交價。
6. 每場競賽有獨立行情，參賽者共用該場行情。排行榜依現金＋持股按同一最新完整批次估值排序；同分並列，畫面以會員 ID 穩定排序。
7. 下單以後端執行交易時取得的最新完整批次成交，前端顯示價僅供參考。訂單回傳實際價格與批次；不允許放空、借款、零股小數或負數；第一版手續費為 0。
8. 買賣依固定順序鎖定 competition → membership → portfolio position，確定競賽仍在運作，檢查可用資金／股數。成交、現金流水、持股及訂單結果同一 transaction commit。
9. 每筆訂單帶 membership 內唯一 idempotency_key；網路重送回傳原結果。相同 key、不同請求內容回傳 409。資料庫死鎖可有限重試，不能重複成交。
10. 收盤鎖定 competition，同一 transaction 使用最後一個 ends_at 以前的完整行情批次建立資產與排名快照，標記 closed。結束時間判斷在每次下單都執行，不能只靠 worker。
11. worker 停機後不補發歷史交易或事件；價格從目前時段恢復，紀錄跳過的批次。記錄 heartbeat，畫面行情落後超過 90 秒時提示；下單拒絕過期報價直到恢復。

## 資料模型

| 資料表 | 主要欄位、限制與用途 |
|---|---|
| users | id、email UNIQUE、password_hash、role；密碼 password_hash/password_verify |
| competitions | id、name、starts_at、ends_at、status、initial_cash_cents；CHECK ends_at > starts_at |
| memberships | id、competition_id、user_id、cash_cents；UNIQUE(competition_id,user_id)、cash >= 0；應用程式限制同時一場 |
| sectors | id、code UNIQUE、name |
| companies | id、symbol UNIQUE、sector_id、name、initial_price_cents > 0 |
| market_batches | id、competition_id、slot_at、status、seed；UNIQUE(competition_id,slot_at) |
| prices | batch_id、company_id、price_cents、noise_bps、event_bps；PK(batch_id,company_id) |
| events | id、competition_id、source、template_id、title、scope、sentiment、strength、active_at、expires_at、generation_slot；UNIQUE(competition_id,generation_slot) 用於排程，手動 slot 為 NULL |
| event_impacts | event_id、company_id、impact_bps；PK(event_id,company_id)，固定受影響清單 |
| positions | membership_id、company_id、quantity、cost_basis_cents；PK(membership_id,company_id)，非負限制 |
| orders | id、membership_id、company_id、side、quantity、batch_id、price_cents、amount_cents、idempotency_key、request_hash、created_at；UNIQUE(membership_id,idempotency_key) |
| cash_ledger | id、membership_id、order_id UNIQUE、delta_cents、balance_after_cents；可對帳 |
| final_results | competition_id、membership_id、batch_id、cash_cents、holdings_value_cents、total_equity_cents、rank；PK(competition_id,membership_id) |
| worker_runs | id、job_type、competition_id、slot_at、status、started_at、finished_at、error_code；追查與 heartbeat |

索引：orders(membership_id,created_at,id)、events(competition_id,active_at,expires_at)、market_batches(competition_id,status,slot_at)、memberships(user_id,competition_id)。持股平均成本由 cost_basis_cents / quantity 顯示；賣出依比例扣成本，清倉時歸零。現金流水可與初始本金＋交易金額核對。

ER 關係：User 1:N Membership N:1 Competition；Sector 1:N Company；Competition 1:N MarketBatch 1:N Price N:1 Company；Competition 1:N Event 1:N EventImpact N:1 Company；Membership 1:N Order／CashLedger／Position；Competition 1:N FinalResult。

## 頁面與 API

| 頁面 | 主要操作／介面 |
|---|---|
| 登入／註冊 | POST /api/auth/register、login、logout；session、CSRF、密碼雜湊 |
| 競賽大廳 | GET /api/competitions、POST /api/competitions/{id}/join |
| 市場總覽 | GET /api/competitions/{id}/market；回傳完整 batch_id 與時間 |
| 公司詳情 | GET /api/competitions/{id}/companies/{symbol}/prices、events |
| 交易 | POST /api/orders；quantity、side、company_id、idempotency_key |
| 個人資產／紀錄 | GET /api/portfolio、orders；僅本人資料、分頁 |
| 排行榜／最終成績 | GET /api/competitions/{id}/leaderboard、results |
| 管理 | POST /api/admin/competitions、事件注入；角色檢查、審計紀錄 |

## 分階段交付與驗收

### P0：事件原型（本次）
產生器、介面、背景 worker、操作頁、測試、啟動說明。驗收：不開瀏覽器仍持續產生；方向與文字相符；有效期與影響範圍正確；並行產生不遺失；錯誤輸入被拒絕。

### P1：MySQL 與帳號／競賽
建立 schema.sql、seed.sql、PDO connection、帳號 session、管理員建立競賽、玩家加入。驗收：重複加入不重複發本金；未登入無法交易；一般玩家不能進管理 API。以測試資料庫執行 integration tests，不能拿正式資料做破壞性測試。

### P2：行情引擎
移植 FileEventStore 至 MySQL repository；worker 定時事件與價格原子批次，事件影響展開。驗收：相同 seed／輸入產生同結果；事件到期不計入；同 slot 執行兩次只有一份完整批次；中途失敗 rollback，前端不見半套行情；跨事件相抵與上限測試。

### P3：交易與資產
市價交易、流水、持股、前端交易表單。驗收：買進／部分賣出／清倉，餘額及成本對帳；兩連線同時買進不能超支、同時賣出不能超賣；重送同一 key 只成交一次；收盤瞬間與陳舊行情拒單。

### P4：排名與收盤
即時估值、同批次排行榜、不可變最終快照。驗收：價格更新時排名不混用批次；收盤重跑不重建結果；同分並列、零交易玩家與全現金玩家正確。

### P5：整合、展示、文件
Apache 指向 public/；Windows 排程器啟動單一 worker（可採服務監控）；部署 MySQL 8.4、啟用 pdo_mysql；環境變數保存帳密。導出 ER 圖、資料字典、測試證據與書面報告；準備可重現的固定種子展示資料與備份還原腳本。

15 分鐘展示配置：背景與需求 2 分鐘、ER／交易設計 3 分鐘、事件與多人交易展示 6 分鐘、並行與失敗案例 2 分鐘、限制及後續 AI 2 分鐘。課綱暫定 12/9、12/16 發表；實際時程以課堂公告為準。

## Cloudflare Tunnel 盤點與部署規劃

本機已找到 C:\Program Files (x86)\cloudflared\cloudflared.exe，版本 2026.3.0；Cloudflared 服務 Running、Auto。使用者 .cloudflared 目錄有 config.yml、cert.pem 與隧道憑證 JSON。未讀取或複製憑證內容。

已檢視設定的 hostname/service 欄位：同一既有網域有 4 條規則，分別轉送 127.0.0.1:8545、8790、8787、80。未修改設定、DNS 或重啟服務。只確認服務執行，不代表外部網域可連線或每條規則都會被匹配；未對現有專案進行連線測試。

正式展示建議獨立子網域對應本專案 Apache，例如 localhost:8080；不要直接附加重複 hostname 規則或覆蓋既有服務。先確認 ingress path／hostname 匹配，再以 cloudflared tunnel ingress validate 及 ingress rule 檢查，之後才配置網域。MySQL 僅本機，不透過 Tunnel 曝露。Cloudflare 是入口，本機電腦、Apache、MySQL、worker 都必須保持開機。

參考：[Cloudflare Tunnel](https://developers.cloudflare.com/tunnel/)、[Ingress 設定](https://developers.cloudflare.com/tunnel/features/locally-managed-tunnels/configuration-file/)、[PHP 官方 Windows 發行](https://windows.php.net/downloads/releases/)。

## 後續 AI 替換

保留 EventProvider，新增 AiEventProvider 與輸入驗證：只接受既有 company／sector ID、enum、允許強度及期限；模型不得操作資料庫。AI 呼叫在 DB transaction 外完成，逾時／拒絕／非法結果使用模板 fallback；依 generation_slot 去重。來源、模型、規則版本與原始回應另存管理記錄。API 金鑰僅後端環境變數，不進前端與版本庫。此階段不訓練預測模型。
