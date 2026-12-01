> 最新規則以 README、09–11 文件為準：未登入可看不可操作；名稱＋密碼；新帳號 10 萬；主網域根路由；10 間公司；Rightclick 已設管理員。以下保留前期設計與驗證。

# 強制帳號與 AI agent 接入

最終選擇：自訂唯一帳號＋姓名＋密碼，不需要電子郵件或學號。username 正規化為小寫，限 3–32 個英文字母、數字或底線，資料庫 UNIQUE；姓名可重複。每筆帳號有不可變 user_id，以外鍵串聯參賽、交易、資產、API 金鑰與審計。這能識別資料所有者，不等同證明自然人身分或保證一人僅持有一個帳號。

## 存取界線

- 未登入首頁只顯示登入／註冊頁，沒有市場、資產、事件或排名資料。未登入 GET game-api.php 回 401。
- POST demo 功能停用；既有 is_demo 帳號 session 失效，不能透過舊 API 重建體驗帳號。
- legacy event-lab.php 與 api.php 需登入才能讀寫，不能成為匿名繞過入口。
- 真實註冊使用者才可取得本金、操作交易與建立 API 金鑰。示範對手只作標示，不提供公開登入。

## 網頁端金鑰管理（game-api.php，需 session + CSRF）

- `POST {action:"create_api_key",label:"我的 agent",scope:"read"或"trade"}` 回 `{ok:true,token:"mkt_...",key:{id,label,scope,created_at,last_used_at:null,revoked_at:null}}`。token 僅這次回傳，列表不再顯示。
- `POST {action:"revoke_api_key",id:整數}` 撤銷本人金鑰，已撤銷重送仍成功。
- `GET ?resource=api_keys` 回 `{keys:[{id,label,scope,created_at,last_used_at,revoked_at}]}`，只限本人。
- read 金鑰只讀；trade 金鑰包含讀取與下單。畫面明確提示保密及代下單權限，明文 token 不寫進 HTML、log、文件或版本庫。

## Agent HTTP API（public/agent-api.php）

所有請求需 `Authorization: Bearer mkt_...`；不接受 query token，不使用瀏覽器 session 或 CSRF，不設跨來源萬用 CORS。

- `GET ?resource=status`：server_time、worker_online、competition、user（id/name，無 email）。
- `GET ?resource=market`：competition、companies、server_time、worker_online。
- `GET ?resource=portfolio`：membership、portfolio、server_time。
- `GET ?resource=orders`：orders（最多 100 筆）。
- `GET ?resource=events`：events（最多 100 筆）。
- `GET ?resource=leaderboard`：leaderboard。
- `POST {action:"join"}`：加入目前競賽（trade scope）。
- `POST {action:"order",symbol,side,quantity,idempotency_key}`：與網頁共用 GameService::order，trade scope，傳輸整數分與股數，回 `{ok:true,order:{...}}`。

非法／撤銷 token：401；read scope 嘗試寫入：403；錯誤內容：422；餘額／股數／狀態／重送衝突：409。每 key 每分鐘最多 60 次，超過 429 + Retry-After。認證後最多回傳本人訂單及資產。每次成功認證更新 last_used_at。

## 資料庫

`api_keys`：id、user_id FK、token_hash CHAR(64) UNIQUE、label VARCHAR(60)、scope ENUM(read,trade)、created_at、last_used_at、revoked_at、rate_window_at、rate_count。token 用 random_bytes(32) 產生，DB 只存 SHA-256 雜湊；驗證不依賴模型或外部金鑰服務。撤銷可追溯，不刪除歷史。

`agent_audit`：id、api_key_id FK、user_id FK、resource/action、method、status_code、order_id nullable、created_at。記錄讀取／下單結果，無 Authorization 原文或密碼。Agent 和網頁下單共用 membership 內唯一 idempotency_key，不能跨入口重複成交。

## 驗收

- [x] 未登入所有資料端點拒絕，demo 停用，舊 demo session 失效。
- [x] 唯一個體識別註冊、重複註冊拒絕；身分認證強度與限制明示。
- [x] UI 可建立只讀／交易金鑰、明文只顯示一次、查看／撤銷。
- [x] 只讀 key 不能下單，撤銷 key 立即失效，不能存取他人資產。
- [x] Agent 買賣與 UI 同一帳本；同 key 重送與跨入口重送不重複成交。
- [x] 速率限制與審計記錄可驗證；文件與測試沒有任何可用 token。
- [x] Cloudflare 公開 HTTPS 登入／交易／agent API 通過，舊有路由保留。

## 公開入口與登入限制

Cloudflare 獨立 market 子網域已設定，原路由保留。登入／註冊採 DB 持久化限流：每帳號 10 次／10 分鐘、每來源 50 次／10 分鐘，成功會重置帳號失敗累積桶但不重置來源。限制桶只存識別雜湊；換 session 不會繞過。HTTPS session 使用 Secure、HttpOnly、SameSite=Strict。
