> 最新補充：註冊／登入只有「名稱＋密碼」；主入口為 https://rightclickhohoho.dpdns.org/；公司已增至 10 間、5 組競爭對手。

# 公開瀏覽、10 萬初始資金與管理員發放

本次最新需求取代前一版「全部資料需登入」。匿名可看公開行情、事件、排行；交易、個人資產、金鑰與管理功能仍需登入。取消所有玩家自行儲值、每日領錢、重設資金等入口。

## 資金規則

- 新帳號在競賽運作期間註冊，自動加入並只發一次 NT$100,000（10,000,000 分）。join 重送／重複登入不得再發。
- 舊帳號餘額與交易不扣減。memberships.initial_cash_cents 保存當時實際初始本金，避免把原百萬帳號誤算成大幅獲利。
- 管理員可以對已參賽帳號手動發放額外虛擬資金，須指定金額、原因並確認。每筆 1–100,000 元，避免輸入錯誤；不提供玩家申請即自動領取或自行儲值。
- 發放同一請求重送只生效一次；每筆紀錄 actor、recipient、amount、reason、request key、timestamp，現金流水以 grant_id 唯一關聯。
- 管理員發放計入投入本金，不當作投資獲利。報酬率基準為初始本金＋累計發放。排行榜維持總資產排序，明確標示累計額外發放供比較。
- 競賽關閉後不可發放，避免改寫既有最終結果。

## 身分與權限

users.role = player/admin，預設 player。只允許本機 CLI 指定既有帳號為 admin；不把第一個註冊者自動升權，不接受註冊 payload 設 role。管理員帳號由使用者明確指定為 Rightclick，已設定。

網頁 API（session + CSRF）：

- GET game-api.php：匿名回傳公開 snapshot，user/membership/portfolio 為 null，orders 與 funding_history 為空，不包含他人私有資料。
- GET ?resource=api_keys：仍限本人登入。
- GET ?resource=admin：AdminFunding::summary(actorId, now)；非管理員 403。回 `{members:[...],grants:[...]}`。
- POST `{action:"admin_grant",username,amount_cents,reason,idempotency_key}`：AdminFunding::grant(actorId, username, amountCents, reason, key, now)，回 `{ok:true,grant:{id,username,amount_cents,reason,created_at}}`。
- 未登入 join/order/create_api_key/revoke_api_key/admin_grant 一律 401。一般玩家 admin_grant 一律 403。
- Agent API 只讀／交易金鑰維持既有範圍，不能發放資金，即使金鑰擁有人是 admin。

## 前端

首頁直接看市場，右上登入／註冊（`?auth=login/register`）。訪客買賣停用並有清楚登入提示。資產／金鑰頁為登入提示，不觸發未授權查詢。註冊後立刻顯示 10 萬餘額，無重複領取入口。

管理員才顯示「資金管理」導覽，可查參賽帳號、現金／市值／已發放額度，選帳號、金額、原因後確認。成功顯示發放紀錄；玩家資產頁可查看自己的額外發放紀錄。UI 不出現任何玩家儲值功能。

## DB 與服務合約

users.role、memberships.initial_cash_cents；admin_grants（actor_user_id、membership_id、amount_cents、reason、idempotency_key、request_hash、created_at；UNIQUE(actor_user_id,idempotency_key)）；cash_ledger.grant_id UNIQUE 以及 entry_type（initial/trade/admin_grant）。金額全以整數分處理，發放與流水同一交易，先鎖 competition 再鎖 membership。

AdminFunding(PDO) 的 summary/grant 如上。summary.members：username/name/user_id/membership_id/cash_cents/holdings_value_cents/initial_cash_cents/grants_cents/equity_cents。summary.grants：id、username、name、actor_username、amount_cents、reason、created_at。user snapshot 新增 role、funding_history；portfolio 新增 initial_cash_cents、grants_cents、invested_cents。

## 驗收

- [x] 匿名可看行情與事件排行，但所有寫入／私有資產／金鑰／管理操作仍拒絕。
- [x] 新註冊自動領 10 萬，重複 join／登入不增加；舊帳號本金與資料保持原值。
- [x] 玩家不能自行儲值或偽造角色，agent 不能發放資金。
- [x] 管理員發放、審計、流水與重送去重正確；發放不計入投資獲利。
- [x] 桌面／手機註冊交易、管理員發放流程及公開 Cloudflare 驗證。
