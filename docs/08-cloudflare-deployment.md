> 最新規則以 README、09–11 文件為準：未登入可看不可操作；名稱＋密碼；新帳號 10 萬；主網域根路由；10 間公司；Rightclick 已設管理員。以下保留前期設計與驗證。

# Cloudflare 公開入口與帳號／agent 驗證

更新：2026-11-17（Asia/Taipei）。

## 公開網址

- 網站：https://market.rightclickhohoho.dpdns.org/
- Agent API：https://market.rightclickhohoho.dpdns.org/agent-api.php
- OpenAPI 3.1：https://market.rightclickhohoho.dpdns.org/agent-openapi.json
- 使用說明：07-agent-api-reference.md

這是既有 locally-managed Tunnel 的新獨立 hostname，轉送 `http://127.0.0.1:8080`。沒有覆蓋原 hostname 的服務，沒有使用會覆寫 DNS 的 --overwrite-dns。舊 `/rpc.*`、`/relayer.*`、`/ai.*` 與原網站根路由，仍分別指向 8545、8790、8787、80。

## 實際設定

1. 檢查 Cloudflared 服務為 Running／Auto，確定讀取 Administrator 的 .cloudflared/config.yml，使用本機設定而非 token-managed 遠端設定。
2. 將原設定備份至工作區 work/cloudflare/config-before-market-*.yml；沒有複製或展示 cert.pem／Tunnel 憑證內容。
3. 建立候選設定，在既有路由前新增 market hostname → 127.0.0.1:8080。
4. `cloudflared tunnel ingress validate` 通過，`ingress rule` 分別確認新舊 hostname 與路徑。
5. 使用既有 Tunnel 建立新的 CNAME，套用設定並重新啟動原 Cloudflared 服務。
6. 公開 DNS 查詢成功，首頁回 HTTP 200、Server: cloudflare，取得 CF-RAY；真實 Chrome 使用有效 HTTPS 憑證開啟。
7. 發現公開 HTTP 入口原先回 200，已改為 308 轉 HTTPS；HTTPS 回應附 HSTS（一天），session Cookie 為 Secure／HttpOnly／SameSite=Strict。

原始碼的 MARKET_PUBLIC_HOST 預設為目前公開 hostname；換網域時需調整此環境變數。Cloudflare 終止 TLS，後端依 X-Forwarded-Proto 處理 HTTPS 入口。本機 127.0.0.1 的開發存取仍可用 HTTP。

## 強制帳號

- 匿名首頁只包含登入／註冊表單，不載入市場資料或遊戲腳本。
- GET game-api.php 未登入回 401，POST demo 回 403；舊體驗 session 也被拒絕。
- 舊事件實驗室和 api.php 都加上註冊帳號檢查，不能繞過入口。
- 註冊欄位是唯一自訂帳號、姓名、密碼，不要求 email、學號或驗證信；大小寫視為同一帳號。
- 早期沒有 username 的測試帳號及舊體驗資料保留於 DB，但不提供登入／交易或列入新排行榜。
- 登入／註冊限制儲存於 auth_limits，依帳號與來源雜湊分桶；重新取得 session 不會清空限制。以獨占 upsert 與固定鎖定順序避免同一桶並行升級鎖的問題。

## 公開 HTTPS 完整流程驗證

實際以 Chrome 進入公開 hostname，完成：

1. 確認匿名資料 API 401、首頁只有登入表單。
2. 註冊唯一帳號，登入後加入競賽，領取一次 100 萬元虛擬本金。
3. 立即買 1 股、再賣 1 股，驗證最新持股已更新。
4. 從網頁建立 read 與 trade 金鑰，核對一次性顯示後隱藏會清空欄位。
5. read key 可讀 status，嘗試交易回 403。
6. trade key 買 2 股；以同 key 重送、再經網頁 API 重送，均取得原成交 ID，只增加一次持股。
7. 取得本人的 orders／portfolio，確認三筆實際成交與剩餘 2 股。
8. 撤銷兩把測試 key，立刻回 401；重新整理後不再顯示明文。
9. 取得 OpenAPI JSON，登出後回登入牆與資料 API 401，沒有 JavaScript pageerror。

另以 390px Chrome 驗證註冊、加入、金鑰建立／撤銷、長姓名（40 字元）及長金鑰名稱（60 字元）不造成整頁水平溢出。

外網延遲也暴露並修復兩個操作時序問題：SSR 加入按鈕先停用，等腳本與行情載入完成才啟用；寫入後等待既有讀取結束，再強制取得一份新快照，避免舊輪詢回應覆蓋剛成交的持股。使用刻意延遲的舊 GET 重現後，已驗證買進立即賣出成功。CSS／JS 加版本查詢參數，避免 Cloudflare 繼續使用舊資產。

## 回歸與審查

- 29 個 PHP 檔案 lint 通過，JS syntax 通過。
- 原事件核心 11,586 次斷言。
- MySQL 遊戲整合 27 項斷言、獨立連線防超支／超賣／重複成交。
- 強制帳號、唯一帳號、登入／登出、CSRF、舊 session／舊入口拒絕。
- 持久化登入限制：跨 limiter instance、成功重置及到期皆通過。
- Agent 33 項整合斷言：hash-only、owner 隔離、scope、撤銷、HTTP、速率限制及 Retry-After、隱私和審計。
- 事件尚未生效／有效／到期的六家公司影響、批次原子完整及去重。
- 註冊後的舊事件 API、24 次並行檔案寫入與無瀏覽器排程測試通過。
- OpenAPI JSON 與 61 個本地參照驗證通過。
- 獨立後端及 UI 審查的具體問題已修復；交易帳本仍由同一 GameService 處理。

## 運作界線

Cloudflared 仍是原有自動啟動服務；本專案 PHP 網站、MySQL、market worker 由 start.ps1 啟動。電腦與這些程序必須持續運作，關機或停止後公開網址將無法提供正常服務。

目前入口仍是 PHP 開發伺服器，尚未配置 Apache；目前一場預建競賽，沒有管理員競賽建立／重設、密碼找回或自然人驗證。此版供課程專題試作。

設定備份與 runtime 內的私有檔不包含在 source zip；金鑰、密碼、DB 內容與 Tunnel 憑證均不隨原始碼交付。

參考：[Cloudflare 設定檔與路由驗證](https://developers.cloudflare.com/tunnel/features/locally-managed-tunnels/configuration-file/)。
