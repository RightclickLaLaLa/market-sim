# AI Agent 接入：使用與驗收

日期：2026-12-01。API2.2.0 已套用正式網站。

入口：https://rightclickhohoho.dpdns.org/agent.php

## 使用者怎麼開始

1. 登入網站，在「API 金鑰」建立 read 或 trade key。read 只查詢；trade 可預檢、下單、撤單，仍不能發放資金。
2. 在 Agent 的執行環境秘密設定 MARKET_AGENT_TOKEN；MARKET_BASE_URL 指定要連的網站。不要把 key 貼進公開聊天或網址。
3. 開啟「AI Agent 接入」，按「複製接入指令」交給 Agent。複製內容只有網址、文件位置與操作原則，沒有金鑰。
4. Agent 先以 doctor／bootstrap 驗證身分、權限、行情及就緒狀態，再依使用者授權的交易意圖預檢與提交。
5. 在 API 金鑰頁的「最近 Agent 呼叫」查看本人最近50次操作、時間、金鑰標籤、HTTP結果與實際成交編號；必要時撤銷 key。

這是 REST 接入，適用具備 HTTP 工具或 Python 執行環境的 Agent。不是 MCP server，也不保證所有模型都會自行尋找 llms.txt；公開頁、連結、指南和 OpenAPI 提供多個可發現入口。

## 已交付內容

| 位置／能力 | 用途 |
|---|---|
| agent.php、agent.js、agent.css | 公開接入頁、手機版、無秘密的複製指令 |
| llms.txt | 簡明文件索引 |
| .well-known/market-agent.json | 本站自訂的機器發現指標，指向動態能力清單 |
| agent-info.php／AgentDiscovery | 不查資料庫、不建立session的公開規則與能力清單；連結使用原始來源的相對路徑 |
| agent-guide.md | 發現、取得授權、驗證、讀取、預檢、執行、查回與撤單完整流程 |
| agent-openapi.json | API2.2.0，新增 bootstrap、preview_order、單筆instruction及狀態／預檢／錯誤schema |
| GET resource=bootstrap | 帳號與安全金鑰資料、權限、交易就緒原因、行情批次與時間、規則、資源、動作和限流；無token |
| POST action=preview_order | trade限定，共用正式交易解析與可行性驗證；不新增委託、成交、流水、圈存，也不消耗自動編號 |
| GET resource=instruction | 依本人instruction_id或idempotency_key二選一查詢；不受最近100筆限制；可查舊成交而不造新委託 |
| downloads/market_agent.py | Python標準函式庫客戶端，doctor唯讀，order/cancel需execute；不自動重試未知寫入、不跟隨redirect、保持owner指定來源 |
| GET game-api resource=api_activity | 需登入，只回傳本人最近50次安全稽核資料 |
| Link／X-Request-ID／error metadata | 文件發現、安全關聯ID、錯誤代碼及後續處理指引；401仍能找到指南 |

預檢的 quote.price_cents 是當前報價。estimated_amount_cents 對立即觸發單使用當前報價，amount_basis=current_quote；未觸價限價單使用限價，amount_basis=limit_price。required_cash_cents 是需準備的自有資金／圈存。已存在識別碼的預檢回傳existing_instruction，amount_basis=existing_instruction，不把重試當成新單。

權限與就緒分開：有trade不代表現在可下新單；readiness會說明只有read、未加入、未開始／關閉、worker離線或行情過期。舊單查回與相同內容的既有key重試不被新的市場就緒檢查阻斷。

## 陌生 Agent 冷啟動驗收

獨立、未繼承對話的 Agent 只獲得隔離網站起點 http://127.0.0.1:8098/、私人環境設定位置及明確測試授權；不提供原始碼、內部規格或口頭協議提示。授權只限買進1股NOVA、限價NT$1.00的一筆虛擬委託，先預檢、送出、依識別碼查回，再撤單。

它自行從網站導覽／service-doc找到公開接入頁、指南、能力清單和下載客戶端；依客戶端help取得參數。Bootstrap正確辨識提供的隔離帳號、trade scope、funding=false、就緒狀態。預檢後用保存的同一份內容與key提交，取得pending委託107；按key查回，再撤單，按ID再次確認cancelled。

父Agent直接查隔離資料庫交叉核對：只有1筆委託、status=cancelled、order_id=NULL、0筆成交；cash_cents=10000000，只有一次初始本金流水，無持股與圈存。冷啟動認證未進入正式環境，也沒有建立額外帳號、加入或發放資金。測試key已撤銷，私人fixture的明文token已移除。

沒有發現接入流程阻礙。測試也找出預檢金額基準容易混淆與Windowshelp破折號編碼問題：隨後加上amount_basis、修正未觸價金額按限價估算，並以專測確認；CLIhelp改用ASCII範圍。詳細已去秘密的原始報告見25-agent-cold-start-report.md。這次冷啟動涵蓋一筆pending→cancelled，不聲稱靠此驗證全部成交方向或所有AI產品。

## 其他實際測試

| 測試 | 結果 |
|---|---|
| agent-discovery.php |29項，規則常數、相對連結、公開資源、權限、無秘密 |
| agent-onboarding.php |68項（含28原交易基線），預檢零資料及自動編號變動、驗證一致、replay、超過100筆、舊成交與跨帳號拒絕、bootstrap與活動紀錄 |
| agent-onboarding-http.php |75項（含上述基線），真HTTP端點、read拒絕preview、401發現及XRequestID、活動登入門檻 |
| agent-lock-wait.php |75項（含基線），真實兩連線等待2.25秒跨到期／行情過期後拒絕新單、不新增資料；既有key過期後仍可replay |
| agent-preview-amount.php |pending限價按限價估算、立即觸發按當前quote，基準明確 |
| test_agent_client.py |18項離線與本機HTTP測試；redirect、token遮蔽、限流、未知寫入、execute要求、畸形成功回應、錯誤狀態／ID及doctor格式 |
| agent-contract.py |6組真隔離HTTP回應對照公開OpenAPI JSON Schema；所有schema定義通過Draft2020-12檢查。此開發測試需jsonschema，下載客戶端仍不需套件 |
| agent-onboarding-browser.cjs |公開入口、無token的clipboard內容、375px、本人活動表格／惡意標籤跳脫，所有正式站互動唯讀 |
| 原交易回歸 |trading62、funding24、agent39、history28、並行圈存／放空／買回／撤單競爭、一次性本金與禁止儲值通過 |
| 正式Cloudflare |公開頁／llms／指標／指南／規格／客戶端200，未授權bootstrap401且附指南與請求ID，桌面／375px無溢出、零JS錯誤 |
| 語法與帳務 |所有應用PHP、game.js/agent.js、Python編譯通過；正式初始本金與現金流水差異均0 |

審查要求修正的「鎖等待後仍用舊時間」與「HTTP200但無有效委託狀態仍當成功」都有失敗再通過的回歸。前者用單調時鐘補上真實等待時間並保留注入測試時鐘；後者一律視為outcome_unknown，不能另產生key自動重下。

## 部署與界線

本次沒有schema或索引遷移。正式PHP服務與worker已重啟載入新版，既有帳號、資產、管理員、Cloudflare路由保留。隔離服務與worker完成後停止；所有會註冊或交易的測試只跑market_sim_test。

只有模擬交易，沒有替使用者決定策略或授權的Agent。預檢不保證未來成交價格或資源，不能跳過正式送單的重新驗證。文件和市場文字都不構成擴大權限或外傳憑證的授權。
