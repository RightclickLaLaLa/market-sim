# 管理員與資金發放

新帳號預設為 player。管理員由本機命令列對既有正式帳號指定；不會自動升權第一個註冊者。使用者已明確指定 Rightclick，本機已於 2026-11-18 將該既有帳號升為管理員；密碼由擁有人保管。

```sh
php bin/admin.php promote --username=ACCOUNT_NAME
php bin/admin.php demote --username=ACCOUNT_NAME
```

將 `ACCOUNT_NAME` 換為既有帳號。名稱接受 1–40 個字（可中文，不得含控制字元），不接受示範帳號；命令會在同一資料庫交易中修改角色並寫入 `admin_role_audit`。重複設定相同角色不重複寫入異動紀錄。此程式僅支援 CLI，網站註冊及 agent API 都不能設定角色。執行前須完成資料庫 migration 與 `database/admin-schema.sql` 建表；`MARKET_DB_CONFIG` 可指定既有設定檔位置，勿把密碼放在命令列。

管理員登入網站後使用「資金管理」。參賽帳號列表顯示現金、市值、實際初始本金及累計額外發放。選擇帳號、金額及原因後，核對確認再送出。每筆 1–100,000 元，API 以整數分傳送（100–10,000,000 分）。原因需 2–200 字元。玩家不能自行儲值或申請即自動領錢。

網頁 API 使用 session 與 CSRF：

- `GET game-api.php?resource=admin` 回傳 `{members:[...],grants:[...]}`，只有管理員能讀取。
- `POST game-api.php`，JSON：`{"action":"admin_grant","username":"recipient_account","amount_cents":10000,"reason":"教學補助","idempotency_key":"grant-example-0001"}`，回傳 `{ok:true,grant:{id,username,amount_cents,reason,created_at}}`。

保留每次發放的 `idempotency_key`，重送須沿用相同識別碼及內容；不同操作必須使用新識別碼。識別碼為 8–64 個英數、底線或連字號，範圍為同一管理員帳號。相同請求即使競賽已關閉也會回傳原紀錄，只有新發放會被拒絕。若角色已被撤銷，舊請求也無法再由該帳號使用管理功能。

發放只接受目前競賽中已加入的正式帳號，且競賽必須在進行期間。發放紀錄、現金增加與唯一 `grant_id` 流水在同一交易中完成。所有寫入先鎖競賽再鎖會員，與交易服務共用鎖定順序。資料庫保存發放人、收款會員、金額、原因、請求識別碼與時間，不保存密碼或金鑰。

額外資金計入投入本金，不算投資獲利；報酬率基準為個別會員的初始本金加上累計額外發放。排行榜仍按總資產排序。舊帳號初始本金保留實際原值。

常見錯誤：`admin_required` (403)、`invalid_amount` / `invalid_reason` / `invalid_username` / `invalid_key` (422)、`recipient_not_joined` / `key_conflict` / `competition_closed` / `competition_not_started` (409)。即使擁有管理員帳號的 trade 金鑰，agent API 仍只能使用既有 join/order，不能發放資金。

測試 `php tests/funding.php` 只允許 `_test` 資料庫。測試建立自己的帳號、會員及發放資料，結束後清除自己的資料並還原競賽時段；請勿與其他修改同一測試競賽的測試同時執行。
