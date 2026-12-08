> 2026-11-25：已清除正式網站的 27 個測試帳號，保留 Rightclick、Tim；市場改為真正不限期（ends_at=NULL）。目前資料庫設計見 [docs/13-current-database-design.md](docs/13-current-database-design.md)。

# 潮汐市場：公開行情與帳號制模擬投資競賽

2026-12-01 AI Agent 接入已完善：[公開入口](https://rightclickhohoho.dpdns.org/agent.php)、機器指南／能力清單、bootstrap、零成交預檢、依識別碼查回、標準函式庫Python客戶端及本人活動紀錄。獨立陌生Agent已依公開文件完成隔離市場預檢→掛單→查回→撤單；操作與證據見 [docs/24-agent-onboarding-verification.md](docs/24-agent-onboarding-verification.md)。

2026-12-01：歷史圖表已支援快捷時長、自訂日期／最近 N 時長、獨立資料間隔、折線／報價 K 線、縮放拖曳與回到即時；手機直接選股、固定確認區及庫存快捷賣出／買回同步上線。操作、API 與驗收見 [docs/20-history-ux-verification.md](docs/20-history-ux-verification.md)。

2026-11-25 交易工作台更新：桌面行情／走勢／下單三欄、手機行情／交易／帳戶分頁；買進、賣出、放空、買回均支援市價及可撤銷的限價委託。放空需 100% 自有保證金，賣出款鎖定，維持率低於 130% 由市場 worker 強制買回。這是課程專題的簡化規則，沒有借券費、部分成交或玩家間委託簿。完整規則見 [docs/14-trading-workspace-design.md](docs/14-trading-workspace-design.md)。

**有效期別與流動性（2026-12-04）**：委託可選台股的 ROD（當日有效）／IOC（立即成交否則取消）／FOK（全部成交否則取消），市價 ROD 的剩餘股數以市價單留在委託簿並以漲停價圈存；造市深度加 4 倍，下單「最大」改依委託簿與圈存方式計算。見報告 9.3.3 節。

**課程期末報告素材**：[docs/29 資料庫期末專題報告](docs/29-database-course-report.md)（需求、ER、正規化、交易與並行控制、復原、查詢最佳化實驗、1 分鐘 K 線彙總表、負載測試）、[ER 圖](docs/er-diagram.md)。

**市場分析頁與課程示範**（報告 5.1、6.1、7.2、7.3、9.1.1、9.4、9.5 節）：網頁「市場分析」（`#analytics`，未登入可看）以星狀綱要事實表 `fact_trading_daily`（`database/warehouse.sql`、`src/Warehouse.php`，`trade_fills` 觸發器維護）提供 ROLLUP 上捲／下鑽與 CUBE 交叉表，下半部是資料探勘（迴歸、異常偵測、相關分群、k-means、關聯規則；`src/MarketMining.php`，結果快取 60 秒）。委託表的 `channel` 欄區分網頁與 API（Agent）下單。命令列示範：`bin/transaction-demo.php`（兩階段鎖、死結、隔離等級，僅測試庫）、`bin/pitr-drill.php`（備份＋binlog 時間點還原，僅測試庫）、`bin/nosql-demo.php`（JSON_TABLE 與遞迴 CTE 圖形查詢，唯讀）。

**委託簿市場（2026-12-02，整合組員 Tim 版本的優點）**：價格改由委託簿撮合決定（價格→時間優先、可部分成交、不與自己成交），每筆成交買賣雙方各收 0.0399% 手續費，漲跌停為台北日期參考價 ±10%。5 個市場機器人（造市商、散戶、動能派、價值派、恐慌賣壓）提供流動性，和玩家走同一套撮合與手續費、不列入排名；原本的事件與雜訊改為推動機器人參考的隱藏合理價。行情頁有五檔委託簿（點價格帶入限價）與公開成交明細，成交頁可下載 CSV。資料庫層另有 5 個防護觸發器（`database/orderbook-guards.sql`）與 14 項一致性稽核（`src/IntegrityAudit.php`）。Agent API 升為 3.0.0。設計與量測見報告 9.2 節。

**1 分鐘 K 線彙總表**：`price_bars_1m` 由 `prices` 上的觸發器在同一筆交易中維護（`database/history-bars.sql`、`src/HistoryBars.php`）。走勢圖的間隔是 60 秒以上時改讀這張表，完整歷史查詢約從 330 ms 降到 50 ms；`tests/history-bars.php` 會確認它和原始報價逐筆一致（唯讀，正式庫也可以跑）。整小時倍數的間隔再改讀 `price_bars_1h`（全部歷史約 235 → 25 ms），成交量讀每分鐘成交量表 `fill_volume_1m`（由 `trade_fills` 的觸發器維護），首頁快照的查詢從 97 個合併成 33 個；量測見 `docs/29-database-course-report.md` 第 7.1 節。建立觸發器需要 MySQL 的 `log_bin_trust_function_creators=1`，`scripts/setup-local.ps1` 產生的設定檔已經包含這一項。

網站：**https://rightclickhohoho.dpdns.org/**  
本機：http://127.0.0.1:8080  
原 market 子網域保留為相容入口。

## 使用方式

1. 未登入可看 10 間公司的行情、走勢、事件與排行榜，不能買賣或操作私人帳戶。
2. 按「開始玩」填名字就能玩；也可以用「名稱＋密碼」註冊／登入。名稱可用中文，1–40 字、不可重複；密碼至少 8 字元。不需要另一個使用者名稱、Email、學號或驗證信。
3. 新註冊帳號自動加入目前進行中的競賽，取得一次 **10 萬元**虛擬本金。重複登入、join 或重送請求不會補發。
4. 選公司、閱讀事件、輸入股數，檢查後確認買入／賣出；個人資產頁顯示持股、成交與發放紀錄。
5. 玩家沒有儲值、重設本金、每日領錢或自動補款功能。資金不足時由管理員視情況手動發放，須填金額與原因。

本機目前已將 **Rightclick** 設為管理員。請以該名稱及原密碼登入，進入「管理」。本專案不保存或公開其明文密碼。重新部署時不會自動把同名新帳號升權。

名稱是帳號唯一識別，不是自然人身分驗證。舊版已註冊帳號可使用原帳號字串登入；舊資料與餘額保留。舊體驗帳號不能操作或列入正式排行。

## 簡單模式與進階模式（2026-12-08）

網站預設是**簡單模式**，給沒買過股票的人用，以手機為主。頂欄的「進階」切到**進階模式**：K 線（含歷史最高、最低線）、五檔、限價單、ROD／IOC／FOK、放空、委託與成交紀錄、市場分析、AI Agent。選擇存在瀏覽器的 `localStorage`（`tide-mode`）。兩種模式的畫面用 `simple-only`／`advanced-only` 與 `body[data-mode]` 區分。

簡單模式的頁面：

- **首頁**（`#market`）：大盤、十家公司的色塊（漲紅跌綠，顏色越深漲跌越大）、剛剛誰買了什麼。點色塊會展開成公司頁。
- **公司頁**（`#stock-RCAI`）：走勢線（含時間／價格橫縱軸、最高、最低和自己的買賣點）、最近的消息、誰在買賣、持有最多的人、公司在做什麼、拉漲停約需金額、營收、獲利、本益比、股利、財務報表。底部固定「買進」「賣出」「放空」「買回」。
- **下單**：滑桿選保證金金額或股數，支援 **1×／2×／3×／5× 槓桿**（多空皆可）與放空／買回，用市價 IOC，走同一套撮合、手續費與重送保護。成交後有浪潮動畫、持股名次和成就。
- **我的、排行榜**：總資產走勢線（滑動看各時間點）、每檔持股今天賺賠、成就、一局制與今日排行、再賺多少就超過前一名。

程式：`public/parts.js`（共用熱力圖與頒獎台）、`public/simple.js`（首頁、公司頁、下單）、`public/company.js`（公司資料、財報、誰在買賣）、`public/simple-chart.js`（走勢線）、`public/round.js`／`public/round.css`（手機倒數條、頒獎台、總資產線）、`public/screen.php`／`public/screen.js`／`public/screen.css`（課堂投影大螢幕）、`public/motion.js`（數字滾動、浪潮、局部更新）、`public/simple.css`、`public/company.css`。數字字型是 Barlow（OFL 授權，`public/vendor/barlow/`）；QR code 是 qrcode-generator（MIT 授權，`public/vendor/qrcode/`）。

**公司資料與誰在買賣**：`GET game-api.php?resource=insight&symbol=RCAI`（公開，快取 3 秒，`src/MarketInsight.php`），讀 `trade_fills`、`orders`、`positions` 和 `price_bars_1h`，只顯示排行榜上本來就公開的名字。代號給 `TIDE` 會回全市場的最新交易和最多人持有的股票。

**財務報表**：`database/fundamentals.sql` 的四張表 `company_details`、`company_products`、`company_financials`、`company_dividends` 和檢視表 `v_company_financials`（用視窗函數算年增率與近四季合計）。數字是虛構的，由 `config/market.php` 的 `about` 經 `src/CompanyFundamentals.php` 產生，`bin/setup.php` 重跑結果相同。財報不影響股價。

**直接開始玩**：訪客按「開始玩」，填一個名字（可留空）就有帳號和 10 萬元，不用註冊和密碼（`Users::quick`、動作 `quick_start`）。登入狀態存在瀏覽器 30 天；清除瀏覽資料、用無痕視窗或換手機就回不到原帳號。名字重複會自動加數字。要密碼或 API 金鑰的人仍可用 `?auth=register` 註冊。

**登入紀錄**：管理員的「管理」頁顯示目前在線人數、今天登入人數和最近 100 筆登入（時間、玩家、方式、裝置種類、最後在線），存在 `login_log`（`src/LoginLog.php`），不存 IP。

**排行榜**：簡單模式預設只比「今天加入」的人，可切到全部。還沒交易過的人不列入。

**展示模式**：平常 15 分鐘內一檔股票上下約 1%，課堂上看不出來。管理員在走勢圖下方按「開始 20 分鐘」後，消息改為每 20–45 秒一則、影響 3 倍，短期波動 4 倍，大盤 15 分鐘平均漲約 4%，時間到自動恢復（`competitions.lively_until`、`PriceModel::LIVELY_*`）。模擬 15 分鐘：一檔上下約 7%，約 7% 的股票收跌。每日漲跌停 ±10% 不變，所以同一天不要連開很多次。

**發布消息按鈕**：管理員在首頁或公司頁的走勢圖下方可以對目前的公司或全市場發布「好消息」「壞消息」。每則是 60 秒的高強度事件（展示模式中 30 秒），本機實測約 70 秒漲 2%，對手反向約 1%；兩則間隔 30 秒、同時最多 3 則，紀錄在「事件管理」。展示流程見 [docs/30](docs/30-demo-runbook.md)。

**課堂大螢幕與一局制**：`/screen.php` 給投影機用（免登入），顯示加入 QR code、海浪玩家大廳、比賽計時、十家公司色塊與即時前 9 名，結束自動揭曉前三名頒獎台。管理員在手機「展示控制」可選 **手動結束**（不限時，隨時按「結束這一局」公布名次）或 **5 分鐘／10 分鐘**，所有人從開局當下 0% 算起並同步開展示模式；時間到或手動結束後由 worker 結算名次並保留顯示 10 分鐘（`database/rounds.sql`、`src/Rounds.php`）。

**槓桿與玩家盤口深度**：多單與空單皆支援 **1×／2×／3×／5× 槓桿**（`src/Leverage.php`、`positions.loan_cents`、`trade_instructions.leverage`、`short_positions.leverage`），融資借款不計入總資產，虧損達維持線時由 worker 自動平倉，維持所有 14 項帳務稽核為 0 違規。造市商盤口深度依 `competitions.initial_cash_cents` 縮放（平均約 4–5 位玩家滿倉即可推到 ±10% 漲跌停），且真實玩家買賣流會帶動合理價，讓全班合力拉抬或砸盤真正留得住。

**總資產走勢線與持股今日賺賠**：worker 每 15 秒記錄在線玩家的總資產、每小時記錄所有玩家（`equity_points`、`src/EquityHistory.php`），供「我的」頁透過 `GET game-api.php?resource=equity` 畫出今天／全部的總資產曲線；每檔持股亦依今日參考價與當日買賣計算今日損益（`day_pnl_cents`）。

**玩家大頭貼**：開始玩或到「我的 → 換頭像」可挑選內建預設頭像（`public/avatars/presets/`）或上傳自己的圖片；前端先在瀏覽器裁切壓縮成 256×256 JPEG 後上傳到 `public/avatar.php`，後端驗證真實圖檔並存進 MySQL `user_avatars`（`src/Avatars.php`），以不透明權杖與長期快取標頭提供，同步顯示在頂欄、排行榜、大股東、最新交易與大螢幕。

**股票代號**：2026-12-08 起 NOVA 改為 **RCAI**（右鍵AI）、CHIP 改為 **YZAI**（元智AI）。`bin/setup.php` 讀 `config/market.php` 的 `renamed_symbols`，用 `src/SymbolRename.php` 在一筆交易內改掉所有資料表，改完跑一致性稽核，有差異就全部退回。

## 市場速度與波動

報價每 **5 秒**記錄一次最後成交價，前景畫面每 **1 秒**同步；單次變動上限 **±2.5%**，每日漲跌停 **±10%**。價格採台股**升降單位**（10 元以下 0.01、50 元以下 0.05、100 元以下 0.1、500 元以下 0.5、1000 元以下 1、以上 5 元）：限價不在格點上會被拒絕（`invalid_tick_size`），漲跌停價也取到格點內，資料庫觸發器擋下任何不在格點上的成交。

**價格模型 v4（2026-12-02）**：機器人報價圍繞一個隱藏的合理價，合理價＝基本面價值 ×（1＋趨勢＋短期情緒）。新聞的 60% 影響價格，其中四分之一永久改變基本面、其餘是會在約 3 分鐘內消退一半的過度反應；短期情緒另有隨機波動（約 1%，部分全市場同步）；基本面以 5 天半衰期緩慢回到公司的長期價值，避免股價長期漂移到接近 0。新聞改為隨機間隔、平均約 4 分鐘一則，公司消息最多、全市場消息最少，強度多為小幅；標題依強度挑選（共 84 句，數字隨強度放大），最近 12 則用過的標題會避開。模擬比較：舊模型每小時振幅約 20%、每天都碰到漲跌停；v4 每小時約 5%、每天約 10–11%，約 5–10% 的日子碰到漲跌停（2026-12-03 由最初的「約 2.5%／小時」調為中等波動，散戶機器人每 5 秒下單機率也由 25% 提高到 60%，讓最後成交價更常更新）。2026-12-04 再加入「數小時級趨勢」：約 1 小時消退一半、幅度約 2% 的慢波動（40% 全市場同步），一天會有幾波明顯的漲跌，平均日振幅約 14%。可用 `php bin/price-model-sim.php` 重跑比較。**2026-12-04 第二次調整（更接近真實）**：正式資料顯示日振幅 13–17%、一天常有一半股票碰到漲跌停，遠高於台股大型股的 2–4%。因此新聞影響價格的比例由 60% 降為 30%（永久部分 20%）、短期情緒由約 1% 降為 0.2%、數小時趨勢由約 2% 降為 0.5%；長期價值也會隨新聞的永久部分移動，並以每年約 8% 的速度每日成長，不再被固定在某個數字（以前好消息或壞消息幾天後就被拉回去）。造市商最近一檔改為一個升降單位寬，買賣價差由 0.3% 縮到一格。模擬結果：平均日振幅 14.3% → 4.8%、日報酬標準差 4.0% → 1.4%、碰到漲跌停的日子 36% → 0%；含機器人的 1 小時實跑：價差 31 → 19 bps、每小時區間 6.2% → 3.4%（詳見報告 9.3.4 節）。**長期成長（2026-12-08）**：改為每 5 秒一點一點成長，平均每天約 1%（原本每年 8%，看不出來）。離線模擬 40 次、每次 7 天，39 次結束時高於起點，平均約 +6.6%；單日仍可能下跌。舊的快速市場規則見 [docs/12-fast-market.md](docs/12-fast-market.md)。

**停機空白補資料**：主機關機期間沒有報價，圖表會出現空白。`php bin/backfill-gaps.php` 先列出超過 10 秒的空白（乾跑；最早期每 30 秒出價的時段只算超過 30 秒的），加 `--apply` 才寫入：每段空白從關機前最後一筆報價畫到開機後第一筆，中間以價格模型 v4 的中等波動模擬（短期情緒、新聞衝擊、每 5 秒 ±2.5% 與每日 ±10% 限制），只寫 `market_batches`／`prices`（K 線由觸發器同步），不產生任何成交、委託或現金變動。每段補過的空白記錄在 `history_backfills`，可分辨哪些是模擬資料。模型改變後可用 `--redo --apply` 刪掉先前補的模擬資料（真實報價不受影響）並重畫。

## 10 間公司與競爭連動

| 產業 | 公司 | 競爭對手 |
|---|---|---|
| 科技 | 右鍵AI RCAI | 元智AI YZAI |
| 能源 | 日曜能源 SUN | 綠川電力 GRID |
| 消費 | 森日生活 MORI | 味境食品 TASTE |
| 汽車／移動 | 峰岳汽車 APEX | 伏特動力 VOLT |
| 金融 | 安信金融 BANK | 新程金控 NEXO |

以上每列是雙向競爭關係，共 10 間、5 組。公司詳情會顯示對手。部分公司消息的直接事件影響會以 **50% 反向**傳給對手：例如 RCAI 事件偏移 +0.20%，YZAI 偏移 −0.10%。中性消息不產生反向影響；整體市場／產業事件對受影響公司直接作用，不另外反向套用。

**公司規模與潮汐指數（2026-12-04）**：每間公司有虛構的發行股數與波動倍數（`config/market.php`）。市值＝股數 × 股價；大公司的造市掛單較深、較難推動，波動倍數放大或縮小該股的隨機情緒。行情列表最上方（手機是最上面一排的第一個）的**大盤**就是 TIDE 潮汐指數，依市值加權，初始為 1000，點開可看走勢、今日漲跌家數與各股權重。市值、發行股數、權重、波動與競爭對手收在圖表下方的「公司資料」。

**走勢圖的時間範圍（2026-12-08）**：每個範圍固定一種 K 線大小，畫面上約 30–170 根：15 分（每 30 秒）、1 小時（每 1 分）、4 小時（每 5 分）、1 日（每 15 分）、1 週（每 1 小時）、1 月（每 1 天）。4 小時以內預設畫折線，1 日以上畫 K 線。主機停機時，圖會往前補到滿，不會只剩幾根。

| 股票 | 發行股數 | 波動 | | 股票 | 發行股數 | 波動 |
|---|---|---|---|---|---|---|
| RCAI | 2.6 億 | 120% | | APEX | 2.0 億 | 100% |
| YZAI | 1.8 億 | 130% | | VOLT | 0.6 億 | 150% |
| SUN | 0.9 億 | 140% | | BANK | 3.5 億 | 70% |
| GRID | 1.2 億 | 90% | | NEXO | 2.2 億 | 75% |
| MORI | 1.1 億 | 85% | | TASTE | 0.7 億 | 110% |

**走勢圖（TradingView Lightweight Charts，Apache-2.0）**：K 線／折線／面積、成交量、MA5／MA20、自己的成交點（買／賣／空／回）、未成交限價委託線（圖下可直接撤單）、參考價與漲跌停虛線、持股成本線、圖例（含當時消息）；拖曳平移，Ctrl＋滾輪、雙指或拖曳時間軸縮放，拖到最左邊自動載入更早資料。台北時間。原本的自訂日期欄位改由往回拖曳取代。帳戶／庫存的「賣出」「買回」直接在原頁彈出下單面板（全部／一半／1/4、市價或限價、預估入帳與已實現損益），不再跳到交易頁。

這是虛構教學規則。事件影響的是合理價，實際成交價由委託簿決定，事件偏移不是保證漲跌幅。模板消息規則版本為 4，舊消息紀錄保留。尚未接 AI 模型或真實股票資料。

## 資金、排名與管理員

- 初始本金、交易、管理員發放使用獨立現金流水類型，皆以整數分計算。
- 管理員每筆可發放 1–100,000 元；指定帳號、金額及 2–200 字原因後確認。只有後端驗證為 admin 的帳號能執行。
- 發放有管理員、收款會員、金額、原因、時間、唯一請求識別碼；重送同一筆只入帳一次。斷線可確認原筆，不會新增一筆。
- 發放計入投入本金，不算投資獲利；報酬率基準為個別初始本金加累計發放。排名維持總資產排序，另顯示累計發放供比較。
- 舊帳號實際初始本金及現金保留，不會因新規則改成 10 萬而被扣款或錯算報酬。
- 管理員角色由本機 CLI 指定，不由註冊順序、前端欄位或 agent 決定；角色異動另有審計。

```powershell
& '../../work/runtime/php/php.exe' bin/admin.php promote '--username=Rightclick'
# 移除管理員權限：
& '../../work/runtime/php/php.exe' bin/admin.php demote '--username=Rightclick'
```

詳細管理說明：[docs/10-admin-funding.md](docs/10-admin-funding.md)。

## Agent API

登入後至「API 金鑰」建立 read／trade 金鑰，明文只顯示一次，可撤銷。agent 不需取得你的密碼。

- API：`https://rightclickhohoho.dpdns.org/agent-api.php`
- OpenAPI：`agent-openapi.json`（網頁提供帶版本的規格連結，避免舊快取）
- 用法：[docs/07-agent-api-reference.md](docs/07-agent-api-reference.md)

```bash
curl 'https://rightclickhohoho.dpdns.org/agent-api.php?resource=market' \
  -H 'Authorization: Bearer YOUR_API_KEY'
```

read 可讀市場、本人資產、訂單、事件與排行；trade 另可加入及下單。即使擁有人是管理員，trade 金鑰也不能發放資金。新訂單用新 idempotency_key；重試原筆沿用原 key，網頁與 agent 共用帳本與去重。

金鑰只存 SHA-256 雜湊，每把每分鐘 60 次，超過回 429／Retry-After；agent_audit 不記錄密碼或 Bearer 原文。金鑰不可放到公開文件或版本庫。

## 啟停與部署

Apache 2.4（mod_fcgid，最多 32 個 php-cgi 同時處理請求）＋ PHP 8.4.27（opcache、PDO MySQL、Argon2id）＋ MySQL 8.4.13 InnoDB。執行環境都放在工作區的 `work/runtime`（apache、php、mysql、mysql-data），專案要放在 `outputs/market-sim`，搬移時保持 `../../work/runtime` 的相對位置。

**常駐安裝（以系統管理員執行一次，重複執行也安全）：**

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File .\scripts\install-services.ps1
```

| 項目 | 類型 | 行為 |
|---|---|---|
| MarketSimMySQL | Windows 服務 | 開機自動啟動；異常終止後 5／10／30 秒自動重啟 |
| MarketSimApache | Windows 服務 | 開機自動啟動、依賴 MySQL；異常終止後自動重啟；只聽 127.0.0.1:8080 |
| MarketSimWorker | 排程工作（SYSTEM） | 開機啟動並每分鐘檢查，worker 停止時一分鐘內重新啟動；連續 15 次失敗會自行結束以重建 DB 連線 |
| MarketSimWatchdog | 排程工作（SYSTEM） | 每分鐘把停住的服務拉起來，並優雅關閉卡住資料檔的孤兒 mysqld |
| MarketSimBackup | 排程工作（SYSTEM） | 每天 04:00 用 mysqldump 備份到 `work/db-backups`，保留 14 份 |

已實測：強制終止 worker 50 秒內恢復、Apache 6 秒、MySQL 孤兒程序約 106 秒恢復報價。重新開機尚未實測。

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File .\scripts\start.ps1
powershell -NoProfile -ExecutionPolicy Bypass -File .\scripts\stop.ps1            # 停網站與 worker（會停用 worker 排程，直到 start）
powershell -NoProfile -ExecutionPolicy Bypass -File .\scripts\stop.ps1 -Database  # 一併停 MySQL
powershell -NoProfile -ExecutionPolicy Bypass -File .\scripts\install-services.ps1 -Uninstall  # 移除服務，改回手動模式
```

**備份與還原：** `scripts/backup.ps1` 隨時可手動執行。設定系統環境變數 `MARKET_BACKUP_COPY_TO`（例如外接硬碟或雲端同步資料夾），每份備份就會另外複製一份到那裡。`scripts/restore.ps1 -BackupFile <檔案>` 預設還原到獨立的 `market_sim_restore` 供檢查；要覆蓋正式資料庫必須先停站，並加 `-Database market_sim -Force`。

**Demo 當天：** 檢查清單、暖機與狀況處理見 [docs/30-demo-runbook.md](docs/30-demo-runbook.md)。寫入負載測試：`php tests/load-write.php run 40 30`（只能對測試庫執行，最多 40 條連線）。

**負載測試：** `python tests/load-test.py http://127.0.0.1:8080 150 25` 模擬 150 位每秒輪詢的訪客（唯讀）。實測：舊 PHP 內建伺服器 50 人時中位數 1.4 秒、p95 12.5 秒；Apache 在 150 人時中位數 48 毫秒、約 125 req/s、零錯誤。

Cloudflare 主網域根路由轉到本機 8080，原 `/rpc`、`/relayer`、`/ai` 路由保留。公開 HTTP 會轉成 HTTPS，session 使用 Secure／HttpOnly／SameSite。Cloudflared 原本就是自動啟動的服務。Apache 日誌在 `work/runtime/apache/logs`，每天換一個檔案。

## 協作與自動部署

推到 GitHub `main` 的修改會在 5 分鐘內自動上線（排程工作 `MarketSimAutoDeploy`，`scripts/auto-deploy.ps1`）：

1. 先備份正式資料庫（`work/db-backups/predeploy-*.sql.gz`，保留最近 20 份，與每日備份分開），並把目前執行的版本標成 `predeploy/<時間>` 標籤；備份失敗就不部署。
2. 對新版本每個改動的 PHP 檔做語法檢查；有錯就跳過這個版本，等下一個修正的提交。
3. 合併、執行 `bin/setup.php`、重啟 worker 與 Apache，接著檢查首頁回 200、`mcp.php` 回 401；失敗就把程式退回上一版。資料庫不會自動還原（會遺失之後的成交），需要時用 `scripts/restore.ps1` 手動還原。

紀錄在 `work/auto-deploy/auto-deploy.log`。要暫停自動部署，建立 `work/auto-deploy/PAUSE` 檔案。Apache 設定（`scripts/setup-apache.ps1`）的變更不會自動套用。請在自己的分支開發、測試通過再合併到 `main`。

## 測試與文件

以下破壞性測試只允許獨立 market_sim_test，不能改指正式資料。

```powershell
$php = '../../work/runtime/php/php.exe'
& $php tests/run.php
& $php tests/price-model.php
& $php tests/competition-events.php
$env:MARKET_DB_CONFIG = (Resolve-Path storage/db.test.php).Path
& $php tests/game.php
python tests/concurrency.py $php
python tests/public-policy.py $php
& $php tests/funding.php
& $php tests/agent.php
& $php tests/history.php
& $php tests/history-bars.php
python tests/history-http.py $php
& $php tests/trading.php
& $php tests/reset-clock.php
& $php tests/trading-api.php
python tests/trading-concurrency.py $php
& $php tests/simple-auth.php
& $php tests/catalog-migration.php
& $php tests/agent-onboarding.php
& $php tests/agent-onboarding-http.php
& $php tests/agent-discovery.php
& $php tests/agent-page-nojs.php
& $php tests/market-interventions.php
& $php tests/market-interventions-concurrency.php
& $php tests/market-interventions-http.php
& $php tests/market-interventions-effects.php
& $php tests/company-profiles.php
& $php tests/time-in-force.php
& $php tests/market.php
& $php tests/linked-market.php
& $php tests/warehouse.php
& $php tests/mining.php
& $php tests/snapshot-cache.php
& $php tests/symbol-rename.php
& $php tests/quick-start.php
& $php tests/insight.php
Remove-Item Env:MARKET_DB_CONFIG
```

瀏覽器測試（需 Chrome，API 以模擬資料回應）：`node tests/history-chart-browser.cjs`、`$env:MARKET_URL='http://127.0.0.1:8080'; node tests/trading-ux-browser.cjs`、`node tests/simple-mode-browser.cjs`（手機簡單模式）。

game.php 重建測試資料；market／linked-market 使用測試時鐘，最後執行。已驗證雙欄中文名稱註冊、權限、一次性本金、並行買賣、管理員發放、重送與斷線、競爭影響、10 公司歷史遷移及桌面／手機實際操作。

最新需求與規則：[09](docs/09-public-view-and-funding.md)、[10](docs/10-admin-funding.md)、[11](docs/11-competitor-market.md)。早期文件保留為歷程，不代表目前限制。仍為一場預建競賽，沒有競賽建立／重設管理頁或密碼找回。

## 管理員市場事件 Agent（API 2.3.0）

管理員可另外建立 `market_events` 專用金鑰，交給具 HTTP 能力的外部 Agent；這不會啟動伺服器內的 AI 模型。接入頁提供獨立事件指令，不含金鑰，固定使用目前網站 origin。一般 read／trade 金鑰不具事件權限，事件金鑰也不能交易、加入、發放資金或查私人交易資料；每次使用會重新驗證管理員角色。

先 bootstrap 確認 `permissions.market_events` 與 `readiness.ready_for_market_events`，再 `preview_market_event`，有管理員對具體事件的明確授權後才 `publish_market_event`。程式依分級選定並保存效果，不能指定股價或任意 bps。事件在下一個 5 秒批次起生效，期限 15–120 秒、5 秒倍數。每帳號跨金鑰冷卻 30 秒，最多 3 則未結束事件，全市場最多 5 則，包含待生效事件。

`GET resource=market_interventions` 查本人審計，可用原 `idempotency_key` 回查不明結果；同帳號跨 key 去重，同 key 不同內容回 409。`cancel_market_event` 只能終止本人事件，網頁管理員可終止所有管理員 Agent 事件。終止只停止後續報價影響，不回寫歷史；撤銷金鑰不會終止已發布事件。公開消息標示管理員 Agent 與發布者，原因與金鑰標籤只在私人審計顯示。

完整契約與 Python 指令見 [公開指南](public/agent-guide.md)、[OpenAPI](public/agent-openapi.json)，設計見 [26](docs/26-market-event-agent-design.md)、實作計畫見 [27](docs/27-market-event-agent-plan.md)、驗收見 [28](docs/28-market-event-agent-verification.md)。正式網站不發布範例事件；隔離驗收另需明確授權。
