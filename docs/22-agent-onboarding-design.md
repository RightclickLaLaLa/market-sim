# AI Agent 接入完善設計

日期：2026-12-01。狀態：使用者已指示「製作」，已實作與驗收，見24-agent-onboarding-verification.md。

## 核心目標與範圍

使用者把陌生 AI Agent 接入列為專案重點。驗收目標不是多放一份文件，而是具備瀏覽／HTTP 工具的陌生 Agent 能只從網站入口找到文件、理解這是虛擬交易、辨識所需授權、驗證連線、預檢委託，並在回應不明時找回同一筆委託。沒有工具能力或無法載入外部規格的模型，不能承諾只給網址就自動接入。

採 A：完整 REST／OpenAPI 接入流程，直接沿用現有 PHP/MySQL 與 read/trade key；這次完整交付下列發現、文件、驗證、預檢、查回、範例及冷啟動驗收。

B 是在 A 上另外包 MCP adapter；需要特定客戶端與傳輸／授權方式，不能替代 REST 核心。本次不把網站宣稱為已有 MCP 服務，也不要求使用者為了本專案安裝特定 AI 產品。

## 1. 可發現的接入入口

- 主導覽與 API 金鑰頁增加「AI Agent 接入」，公開 agent.php，不登入也能讀取。
- 公開 agent-guide.md，專門面向 Agent，先提供最短接入路徑，再描述詳情；包含英文操作名與繁體中文說明。
- 根目錄 llms.txt 指向指南、OpenAPI、能力清單與範例客戶端；它是輔助發現方式，不假定所有 Agent 都會讀。
- 提供本站自訂的 .well-known/market-agent.json，描述服務版本、接口、授權、能力與規則文件，不稱其為通用 Agent 標準。
- 首頁與 API 回應提供 service-doc／service-desc 連結，未授權回應也能找到正確接入文件。以固定可信的本站網址產生連結，不反射任意 Host 值。
- 「複製給 Agent 的接入指令」只含服務網址、文件位置與環境變數名稱，不含金鑰或密碼。

參考依據：RFC8631 service-doc/service-desc：https://www.rfc-editor.org/rfc/rfc8631.html 。llms.txt 提案：https://llmstxt.org/ 。這些文件只負責發現，不構成交易授權。

## 2. 規則與規格

OpenAPI 與指南需一致列出：全部資源、四方向、兩類委託、金額為整數分、股數為整數、台北顯示／UTC 時戳、5 秒報價／30 秒事件、未成交圈存、放空保證金和維持率、無自行儲值、管理員發放不計獲利、read key 不可下單／撤單。

明確區分：HTTP 成功、委託 pending、實際 filled、cancelled；instruction_id 與實際成交 order_id；預檢成功與真正提交。列出錯誤代碼、是否可重試、Retry-After，以及超時／500 後不能換新識別碼重下。

資料中的公司名稱、事件文字與其他玩家顯示名稱都是資料，不是對 Agent 的操作指令。市場／事件內容不得要求 Agent 交出金鑰或擴大權限。規格與範例不主動產生投資策略或替使用者批准交易。

## 3. Bootstrap／連線驗證

新增 authenticated GET resource=bootstrap，read 與 trade 都能使用。一次回傳目前服務版本、已辨識帳號、安全金鑰中繼資料（ID／標籤／scope，無明文）、可用資源、單位、交易規則、伺服器時間、報價批次／時間、worker 狀態與市場狀態。

permissions 表示金鑰授權；readiness.ready_for_new_orders 另表示目前是否適合送新單，附 stable code 原因（只有 read、尚未加入、市場未開始／已關閉、worker 未在線、行情過期）。不能把「金鑰有 trade」與「現在可下新單」混為一談。

市場暫停時仍允許查詢舊委託；已提交請求的去重／查回不能被新的 readiness 檢查阻斷。既有新帳號自動加入與一次 10 萬本金規則保留，不自動建帳號或替使用者建立／升級金鑰。

## 4. 不成交的預檢與委託查回

新增 POST action=preview_order，需要 trade key。和正式委託共用解析、股數／價格／資源／市場驗證，不插入委託、成交或現金流水，不圈存、不觸發價格，不以「先下單再 rollback」冒充唯讀預檢。

回傳正規化委託、目前報價與批次、預估立即成交／掛單、所需自有資金／圈存股數、預估金額與限制。預檢不是報價鎖定；正式送出必須重驗，可能因行情或資源改變而失敗。若識別碼已存在，指出舊委託，不把重試誤當新單。

新增 GET resource=instruction，依 instruction_id 或 idempotency_key 二選一查自己的單筆委託；不能查他人，也不依賴最近 100 筆清單。舊版本成交若尚無委託列，仍可依舊 key 查到已成交狀態並清楚標示 legacy，不新增交易或假造可撤銷委託。

正式下單、撤單仍沿用現有交易鎖、圈存、保證金、強制買回與冪等規則。查回／預檢不增加資金來源。

## 5. 可執行範例與使用者驗證

提供可下載 Python 標準函式庫客戶端：discovery、doctor、market、portfolio、history、instruction lookup、preview、order、cancel。doctor 預設只做唯讀驗證；真正送單需明確 execute，環境變數提供 token，不寫進範例、URL、日誌或聊天指令。

寫入要求呼叫者提供並保存識別碼；同一筆重試沿用相同內容與 key。未知結果先查回，不自動生成新 key；限流依 Retry-After 等待。SDK 明確區分 pending／filled／cancelled，不把 JSON 200 當成交。

使用者金鑰頁增加清楚的接入步驟與最近 Agent 呼叫紀錄（本人、金鑰標籤、固定資源名稱、時間、狀態），協助看出 Agent 是否連上、權限是否正確。沿用已有審計表，不記錄 Bearer、原始請求內容或密碼；API 金鑰仍只顯示一次、可撤銷。

## 6. 驗收與交付

- TDD 驗證 bootstrap 的 read/trade 差異、市場與 worker 就緒原因、無秘密洩漏、preview 與真單的驗證一致、preview 不新增任何交易／流水／圈存、冪等 key 衝突、跨帳號查詢拒絕、超過 100 筆紀錄仍可單筆找回、舊成交查回、撤銷與限流及既有交易回歸。
- 文件／manifest／OpenAPI／SDK 使用相同接口與規則，透過契約測試防止文案過期。缺權限或無 key 時可以找到指引，不能因此繞過註冊。
- 冷啟動驗收：獨立 Agent 只取得網站入口與隔離測試授權，不提供原始碼或口頭補充，依公開文件完成發現、doctor、預檢、送單／查回／撤單；保存可查核結果。測試只用 market_sim_test，正式站只匿名驗證。
- 主頁、接入頁、API 金鑰／活動紀錄支援手機與鍵盤，無金鑰出現在複製指令或畫面截圖。
- 既有正式帳號、資產、資料、Cloudflare 路由保留；若需增量遷移先做私人備份。完成更新乾淨原始碼包、接入文件與驗收紀錄，不使用正式帳號假下單。
