# 交易工作台驗收

日期：2026-11-25（Asia/Taipei）。正式入口：https://rightclickhohoho.dpdns.org/

## 已上線

- 桌面行情表／走勢／固定下單三欄，下方委託、成交、庫存分頁；手機行情、交易、帳戶分頁。
- 移除首頁標語與宣傳卡片；紅漲綠跌並保留正負數值。簡短欄位、價格與數量對齊、中文狀態與取消原因。
- 買進／賣出／放空／買回，均可市價或限價。限價觸價後依最新完整報價全數成交，未觸價保留至撤銷。
- 現金、現股、空單數量圈存與撤單；所有待成交委託持續顯示，另顯示最近 100 筆完成委託。
- 放空自有保證金 100%，收入鎖定；維持率低於 130% 時先撤銷相關空單委託，再自動買回。空單維持率、異常提示與強制買回來源可見。
- Agent API 同步支援四方向、限價、委託查詢與撤單，OpenAPI 版本 2.0.0。
- 未登入可看不可操作；既有正式帳戶、現金、現股與歷史紀錄保留。新帳號一次 10 萬，無自行儲值功能。

## 實際執行的檢查

所有註冊、發放與交易測試僅使用 market_sim_test。正式站驗收只做匿名 GET，沒有新增正式測試帳號。

| 檢查 | 結果 |
|---|---|
| tests/trading.php | 62 assertions，包含 28 個原有交易斷言；掛單／圈存／成交／撤單、部分買回、強制平倉及審查回歸通過 |
| tests/funding.php | 24 assertions，管理員發放、獲利計算與冪等通過 |
| tests/agent.php | 37 assertions，讀寫權限、撤單限制、委託查詢與審計通過 |
| tests/trading-api.php | 13 assertions，真實 HTTP 掛單、重試、跨帳號取消拒絕、撤單與放空／買回通過 |
| tests/concurrency.py | 分離 MySQL 連線，現股超買／超賣與重複投遞通過 |
| tests/trading-concurrency.py | 並行圈存、重複撤單、放空資金限制、買回限制、重複投遞、撤單與撮合同時發生通過 |
| tests/public-policy.py | 公開行情、私人操作限制、一次性本金及禁止自行儲值通過 |
| tests/simple-auth.php | 12 assertions，名稱／密碼及中文名稱通過 |
| tests/market-window.php、fast-market.php、unlimited-market.php | 不限期、2099 年仍可交易、5 秒行情／30 秒事件與價格變化上限通過 |
| tests/trading-ui-browser.cjs | 桌面／375px、四方向、限價分幣、掛單／撤單、網路中斷後重整重試、表單與撤單焦點、異常提示通過；所有寫入均攔截模擬 |
| tests/trading-ui-real-browser.cjs | 8098 隔離伺服器與 worker；實際註冊、四方向市價、限價掛單／撤單、庫存／成交與手機操作通過，無 JavaScript 錯誤 |
| Cloudflare 實際 Chrome | HTTPS 200、10 公司、worker 在線、不限期、行情批次持續推進、匿名不可下單、桌面與手機無頁面橫向溢出 |
| 語法 | src、public、bin 全部 PHP 通過；game.js 解析通過 |
| 正式資料對帳 | 初始本金流水差異 0、現金流水差異 0、Rightclick 管理員身分保留 |

審查發現的內部強制平倉識別碼衝突、超過 100 筆紀錄後舊掛單消失、異常風控自動恢復、異常提示缺少及撤單焦點遺失，都已修正；前三項有獨立失敗再通過的後端回歸，確認視窗焦點亦有瀏覽器失敗再通過的回歸。

## 部署與資料

正式資料庫先建立私人 mysqldump 備份，再套用可重複執行的增量遷移。新增 trade_instructions 與 short_positions，擴充成交方向與成交來源；目前共 20 張表、32 個外鍵，database-schema.json 已重新匯出，無使用者資料或憑證。正式 PHP 服務及市場 worker 已重啟，Cloudflare 路由未變更；隔離測試服務完成後已停止。

畫面：trading-desktop.png、trading-mobile.png 為隔離登入驗收；trading-live-desktop.png、trading-live-mobile.png 為正式站匿名驗收。

## 模擬範圍

以程式行情觸發撮合，沒有玩家間撮合、五檔委託簿、部分成交、借券費、利息或稅費。行情每 5 秒更新，前景頁面每秒同步。自訂保證金規則不是實際券商融券制度。

若異常資料讓買回成本超出鎖定款項，會保留部位、記錄 risk_error 並停止該空單的自動風控與撮合，畫面提示聯絡管理員；不會自動補款或隱藏虧損。這類異常的修復目前需由維護者檢查帳務後處理，沒有一鍵清除介面。
