# Agent API

API2.2.0：第一次接入先讀公開 [Agent指南](https://rightclickhohoho.dpdns.org/agent-guide.md) 與 [能力清單](https://rightclickhohoho.dpdns.org/agent-info.php)。新增bootstrap、preview_order、單筆instruction查回與Python客戶端；完整使用與驗收見24-agent-onboarding-verification.md。以下原有接口仍相容。

正式帳號只需唯一名稱與密碼，在「API 金鑰」建立 key。示範帳號無法建立金鑰。`read` 只能查詢；`trade` 可查詢、加入、下單及撤單。建立時只顯示一次完整 token，請立即保存在自己的秘密管理工具。清單只顯示標籤、權限及使用時間；遺失時撤銷並建立新金鑰。

Base URL: `https://rightclickhohoho.dpdns.org/agent-api.php`

機器可讀契約：[OpenAPI 3.1](https://rightclickhohoho.dpdns.org/agent-openapi.json)。

每次請求帶 `Authorization: Bearer YOUR_TOKEN`。不使用網站 session 或 CSRF，不接受網址中的 token，也不開放任意來源 CORS。請使用 HTTPS，勿把金鑰寫進程式碼、網址、對話或日誌。以下範例以環境變數 `MARKET_AGENT_TOKEN` 載入金鑰。

| Method | Request | Response fields |
|---|---|---|
| GET | `?resource=status` | `server_time`, `worker_online`, `competition`, `user` (id/name) |
| GET | `?resource=market` | `competition`, `companies`, `server_time`, `worker_online` |
| GET | `?resource=portfolio` | `membership`, `portfolio`, `server_time` |
| GET | `?resource=orders` | `orders` (own latest 100) |
| GET | `?resource=instructions` | `instructions`（自己的全部待成交委託＋最近 100 筆完成委託） |
| GET | `?resource=events` | `events` (latest 100) |
| GET | `?resource=leaderboard` | `leaderboard` |
| POST | `{"action":"join"}` | `{"ok":true}` |
| POST | `{"action":"order","symbol":"RCAI","side":"buy","quantity":10,"idempotency_key":"my-order-0001"}` | `{"ok":true,"order":{...}}` |
| POST | `{"action":"cancel_order","instruction_id":123}` | `{"ok":true,"instruction":{...}}`，重複撤單回傳相同委託的最新狀態 |

未加入時 `membership`/`portfolio` 為 null，訂單為空陣列。所有價格及金額為整數分；`quantity` 必須是 1–1,000,000 的 JSON 整數。`side` 為 `buy`／`sell`／`short`／`cover`（買進／賣出／放空／買回），股票代號請取自 market 回應。時間使用 UTC ISO 8601。

`time_in_force`（2026-12-04）比照台股逐筆交易：`ROD` 當日有效（台北日期結束自動取消，`expired_end_of_day`）、`IOC` 立即成交否則取消剩餘、`FOK` 必須立即全部成交否則整筆拒絕（`fok_not_filled`）。預設限價 `ROD`、市價 `IOC`。市價 `ROD` 未成交的部分以市價單留在委託簿，優先於所有限價單成交，成交價為同側最佳限價，並以當日漲停價圈存資金。限價須符合台股升降單位（2026-12-04；10 元以下 0.01、50 元以下 0.05、100 元以下 0.1、500 元以下 0.5、1000 元以下 1、以上 5 元），不符回 `invalid_tick_size`；漲跌停價也取到升降單位內。`order_type` 預設 `market`；指定 `limit` 時必須提供整數 `limit_price_cents`（至少 100 分）。買進／買回於報價不高於限價時成交；賣出／放空於報價不低於限價時成交。每 5 秒報價後依時間順序全數撮合，以報價成交；不支援部分成交。限價委託會持續保留至成交或撤單。

下單回應中的 `order.status` 為 `pending`／`filled`／`cancelled`，不能將 HTTP 200 當成已成交。`instruction_id` 永遠是委託 ID，撤單使用此值；已成交回應的 `id` 保留為實際成交 ID，以相容舊介面。尚未成交時沒有成交價與金額，稽核也不會誤填成交外鍵。

放空需等額自有保證金，連同賣出收入鎖定；維持率低於 130% 時，worker 先撤銷對應放空／買回掛單，再強制買回。`portfolio.available_cash_cents` 已扣除未成交圈存，`short_collateral_cents` 包含自有保證金及賣出收入總鎖定款。資產淨值包含空單鎖定款減買回負債，管理員發放仍不算獲利。這是專題簡化規則，沒有借券費、利息及稅費。

下單前先檢查競賽及行情更新時間。加入不會重複發放本金。網站與 agent 共用帳戶、資金及持股；所有金鑰共用同一會員的訂單去重。`idempotency_key` 為 8–64 個英數、底線或連字號：同一筆操作重試必須使用相同識別碼及內容，新的操作則使用新的識別碼。成功回應遺失或收到 500 時也應沿用原識別碼，避免重複成交。

```sh
curl 'https://rightclickhohoho.dpdns.org/agent-api.php?resource=portfolio' \
  -H "Authorization: Bearer $MARKET_AGENT_TOKEN"

curl 'https://rightclickhohoho.dpdns.org/agent-api.php' \
  -H "Authorization: Bearer $MARKET_AGENT_TOKEN" \
  -H 'Content-Type: application/json' \
  --data '{"action":"order","symbol":"RCAI","side":"buy","quantity":10,"idempotency_key":"my-order-0001"}'
```

Python 標準函式庫範例（先使用 trade 金鑰加入）：

```python
import json
import os
import urllib.error
import urllib.request

base = "https://rightclickhohoho.dpdns.org/agent-api.php"
token = os.environ["MARKET_AGENT_TOKEN"]

def request(payload=None, resource="status"):
    body = None if payload is None else json.dumps(payload).encode()
    url = base + ("?resource=" + resource if body is None else "")
    req = urllib.request.Request(url, data=body, headers={
        "Authorization": "Bearer " + token,
        "Content-Type": "application/json",
    })
    try:
        with urllib.request.urlopen(req, timeout=15) as response:
            return json.load(response)
    except urllib.error.HTTPError as error:
        # Log the stable error code only; never log req.headers or the token.
        detail = json.load(error)
        print(error.code, detail.get("code"), error.headers.get("Retry-After"))
        raise RuntimeError(detail.get("code", "request_failed")) from None

request({"action": "join"})
order = request({"action": "order", "symbol": "RCAI", "side": "buy",
                 "quantity": 10, "idempotency_key": "my-order-0001"})
print(order)
```

錯誤回應為 `{"error":"人類可讀訊息","code":"stable_code"}`。請依 `code` 判斷，不依訊息文字。

| HTTP | Typical codes | Handling |
|---|---|---|
| 400 | `invalid_json` | 修正 JSON |
| 401 | `invalid_token` | 提供有效、未撤銷的 Bearer 金鑰 |
| 403 | `insufficient_scope` | 寫入需 trade 金鑰 |
| 405 | `method_not_allowed` | 使用 GET/POST |
| 409 | `not_joined`, `key_conflict`, `insufficient_cash`, `insufficient_shares`, `stale_market`, `competition_closed`, `competition_not_started` | 依帳戶及競賽狀態處理 |
| 413/415 | `payload_too_large`, `unsupported_media_type` | JSON 內容上限 8192 bytes，使用 application/json |
| 422 | `invalid_resource`, `invalid_action`, `invalid_body`, `invalid_symbol`, `invalid_side`, `invalid_quantity`, `invalid_key` | 修正輸入 |
| 429 | `rate_limited` | 等待 `Retry-After` 秒後重試 |
| 500 | `server_error` | 稍後重試；下單保留同一識別碼 |

每把金鑰採 60 秒視窗、最多 60 次請求，包含已通過認證但操作失敗的請求。交易鎖保證平行請求共用額度；429 不會執行交易。每次認得有效金鑰的請求都更新使用時間並留下稽核：金鑰與使用者 ID、固定路由名稱、方法、狀態及可選訂單 ID。不記錄 token、Authorization、原始 URL 或請求內容。資料庫僅儲存 token 的 SHA-256 摘要。

網頁金鑰管理使用 session + CSRF：`GET game-api.php?resource=api_keys`、`POST {"action":"create_api_key","label":"My bot","scope":"read"}`、`POST {"action":"revoke_api_key","id":123}`。撤銷立即阻止後續認證，稽核歷史保留。
