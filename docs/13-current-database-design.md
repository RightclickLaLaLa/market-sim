# 目前資料庫設計與不限期市場

更新：2026-11-25。以下依實際 MySQL 結構與程式整理，不是尚未實作的提案。精確欄位、型別、主鍵與外鍵見 database-schema.json；SQL 位於 database/。

## 本次維護

先辨識並備份 27 個已知示範／自動化測試帳號，再於同一交易中刪除其關聯資料。保留 Rightclick（admin）、Tim（player）的原 ID、密碼雜湊、資產、持股、交易、金鑰與歷史資料。

本次刪除範圍包括 25 筆測試會員、38 筆測試訂單、9 把測試 key、20 筆 agent 審計、63 筆測試金流、18 筆測試持股及 12 筆測試結算。正式資料的現金與初始本金流水均核對零差異。私人備份保存在工作區 work/db-backups，不包含在原始碼包。

沿用目前市場 id=1，名稱改為「常駐模擬市場」，status=active、ends_at=NULL。這是原市場重新開放，並未重設正式帳戶或股票價格。行情每 5 秒、事件每 30 秒更新；新帳號仍只取得一次 10 萬元。

## 技術與規模

- MySQL 8.4、InnoDB、utf8mb4，20 張表、32 個外鍵關係（含本日交易工作台擴充）。
- PHP 透過 PDO 真正預備陳述式讀寫，不把帳本放在瀏覽器或 JSON 檔。
- 金額用整數分：100,000 元 = 10,000,000 cents。股數用整數，影響用 bps（100 bps=1%）。
- DB／API 使用 UTC，畫面轉成 Asia/Taipei。
- 正式 market_sim 與破壞性測試 market_sim_test 分開。

## 各資料表

| 表 | 重要欄位／鍵 | 功能 |
|---|---|---|
| users | id PK；username UNIQUE；name、password_hash、role、is_demo | 使用者與管理員身分。新介面只有名稱／密碼；username 承接唯一登入名稱，name 是顯示值。密碼為 Argon2id 雜湊。email 為舊版保留欄位，現在不用 |
| auth_limits | key_hash PK；window_started_at、attempt_count | 帳號／來源的持久化登入限制，識別值存雜湊，不因換 session 消失 |
| competitions | id PK；name、starts_at、ends_at nullable、status、initial_cash_cents、排程時間 | 市場生命週期與初始資金；ends_at=NULL 為不限期，仍可透過明確 closed 狀態停止 |
| memberships | id PK；competition_id FK、user_id FK；UNIQUE(competition_id,user_id)；cash_cents、initial_cash_cents | 每人每市場一個投資帳戶。保存現金與當時實際發給的本金，讓舊帳號不受新本金規則影響 |
| companies | symbol PK；name、sector_code、sector、initial_price_cents | 10 間虛構公司與基礎資訊 |
| company_relationships | PK(company_symbol,rival_symbol)；兩欄均 FK→companies；ratio_bps | 公司對公司關係。目前 5 組雙向競爭，共 10 筆有向關係，影響比例 5000 bps（50%） |
| market_batches | id PK；competition_id FK；UNIQUE(competition_id,slot_at) | 每次完整行情批次，不讓同一時段重複寫入 |
| prices | PK(batch_id,symbol)；兩欄均 FK；price_cents、change_bps、noise_bps、event_bps | 每批每公司只有一個報價，保存噪音及事件部分以便說明價格來源 |
| game_events | id UUID PK；competition_id FK；payload JSON、active_at、expires_at、generation_slot UNIQUE（市場內） | 事件文字、範圍、期限、版本與直接／競爭影響的原始輸出 |
| event_impacts | PK(event_id,symbol)；事件與公司 FK；impact_bps | 事件對各家公司實際影響。公司正面消息可同時有本身正偏移與對手負偏移 |
| positions | PK(membership_id,symbol)；會員與公司 FK；quantity、cost_basis_cents | 目前持股與成本。會員和公司之間的多對多關聯表 |
| short_positions | PK(membership_id,symbol)；會員與公司 FK；quantity、proceeds_cents、collateral_cents、risk_error | 獨立空頭部位；自有保證金與賣出款鎖定保存，買回時依股數比例釋放；異常狀態停止自動處理 |
| trade_instructions | id PK；membership_id、symbol、order_id FK；方向、類型、限價、數量、狀態、圈存、冪等鍵、時間、原因 | 接單與成交分離；四方向市價／限價，待成交委託可撤銷，成交後引用 orders。查詢包含所有待成交委託及最近 100 筆已完成委託 |
| orders | id PK；membership_id、symbol、batch_id FK；side、quantity、price_cents、amount_cents、idempotency_key、request_hash | 不可重複成交的訂單紀錄；保存實際成交價及行情批次，之後價格改變不會改寫成交 |
| cash_ledger | id PK；membership_id FK；order_id UNIQUE FK、grant_id UNIQUE FK；entry_type、delta_cents、balance_after_cents | 現金流水：initial／trade／admin_grant。用來對帳，不只保存一個可被隨意修改的餘額 |
| admin_grants | id PK；actor_user_id FK、membership_id FK；amount_cents、reason、request key/hash、created_at | 管理員額外發放。UNIQUE(actor_user_id,idempotency_key)，重送只入帳一次 |
| admin_role_audit | id PK；user_id FK；previous_role、new_role、source、created_at | 追查管理員升權／降權，不以第一個註冊者自動升權 |
| api_keys | id PK；user_id FK；token_hash UNIQUE、scope、revoked_at、使用與限流欄位 | agent 的 read／trade 金鑰；資料庫只保存 SHA-256 雜湊，不保存可用明文 |
| agent_audit | id PK；api_key_id、user_id、order_id FK；resource、method、status_code、created_at | 追查哪把 key、哪個使用者做了什麼，及對應成交；不記錄 Bearer 原文 |
| final_results | membership_id PK/FK；batch_id FK；cash、市值、總資產、final_rank | 原有限期競賽的結算快照。不刪除正式帳號既有快照；不限期市場不再自動產生到期結算 |

## 核心 ER 關係

```mermaid
erDiagram
    users ||--o{ memberships : participates
    competitions ||--o{ memberships : contains
    memberships ||--o{ positions : holds
    companies ||--o{ positions : owned
    memberships ||--o{ short_positions : shorts
    companies ||--o{ short_positions : borrowed
    memberships ||--o{ trade_instructions : instructs
    companies ||--o{ trade_instructions : targets
    orders o|--o| trade_instructions : filled_by
    memberships ||--o{ orders : submits
    market_batches ||--o{ prices : contains
    companies ||--o{ prices : quoted
    market_batches ||--o{ orders : executes_at
    competitions ||--o{ game_events : generates
    game_events ||--o{ event_impacts : expands_to
    companies ||--o{ event_impacts : affected_by
    companies ||--o{ company_relationships : source
    companies ||--o{ company_relationships : rival
    memberships ||--o{ cash_ledger : accounts
    orders o|--o| cash_ledger : settles
    users ||--o{ admin_grants : issues
    memberships ||--o{ admin_grants : receives
    admin_grants o|--o| cash_ledger : credits
    users ||--o{ api_keys : owns
    api_keys ||--o{ agent_audit : authorizes
    users ||--o{ admin_role_audit : records_role
    memberships ||--o| final_results : settled
```

## 三個重要資料流程

**註冊與初始資金：** 建立 users → 加入 memberships → 寫 initial 現金流水，同一 transaction 完成。會員唯一鍵及加入流程確保同一帳號重複 join 不會再發本金。

**買賣：** 先鎖市場，再鎖會員與持股；取得最新完整批次，檢查錢／股數，寫 orders、更新現金與持股、追加 cash_ledger，全部成功才 commit。訂單保存會員內唯一 idempotency_key 與內容雜湊；同請求重試回原結果，改內容則拒絕。

**管理員發放：** 後端驗證 users.role=admin，寫 admin_grants、增加會員現金、寫 grant_id 唯一流水，同一 transaction 提交。發放列入投入本金，不計成投資獲利。報酬率=(總資產−初始本金−累計發放)/(初始本金＋累計發放)。玩家和 agent trade 金鑰都不能自行發放。

## 實作界線與後續正規化

- 目前程式固定一個市場 id=1，不是完整多市場／多輪管理系統。若將來同時開多場，需把市場選擇抽為參數並擴充結算快照的輪次鍵。
- 產業代碼與名稱目前同存 companies，可再抽成 sectors 表，避免產業名稱重複。
- name／username 及 email 有早期相容用途；不是目前註冊表單額外要求的資料。
- 公司競爭規則由程式設定載入，company_relationships 保存對照；尚未提供在管理頁編輯關係的功能。
- 不限期不代表歷史資料無上限；全天運作會新增約 172,800 筆 prices／日。目前保留原始報價，尚未做分鐘／日彙總或自動封存。

本次測試涵蓋 NULL 到期日、2099 年仍可更新／註冊／交易／發放、原有限期結束邏輯，以及公開頁面的不限期文字與即時報價；沒有為驗證而在正式市場新增測試帳號。
