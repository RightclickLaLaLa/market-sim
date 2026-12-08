# 十家公司與競爭關係

本市場中的公司、新聞與競爭效應皆為虛構遊戲設定，不代表真實企業或投資預測。

| 產業 | 公司 | 競爭公司 |
| --- | --- | --- |
| 科技 | NOVA 右鍵AI | CHIP 元智AI |
| 能源 | SUN 日曜能源 | GRID 綠川電力 |
| 消費 | MORI 森日生活 | TASTE 味境食品 |
| 移動 | APEX 峰岳汽車 | VOLT 伏特動力 |
| 金融 | BANK 安信金融 | NEXO 新程金控 |

競爭關係為雙向。單一公司的利多事件，讓該公司獲得正向事件影響，競爭公司獲得相反方向、50% 強度的事件影響；利空事件則相反。以整數基點計算，半基點向遠離零的方向四捨五入，例如 +11 bps 對應 -6 bps、-11 bps 對應 +6 bps。中立事件沒有額外競爭影響。

全市場與產業事件直接以同一方向影響範圍內的十家或兩家公司，不另外套用競爭反向效果。事件效應會與其他有效事件相加，再經每檔股票 ±100 bps 事件上限與隨機波動計算價格，所以畫面漲跌不保證與單一新聞一致。事件到期後該事件不再影響新行情。

`config/market.php` 定義公司起始價格、五個產業及雙向 `rivals`（`symbol`、`ratio_bps`）。事件保留 `impact_bps` 作為主要直接效果，並提供 `direct_symbols`、`affected_symbols`、`effects`（`symbol`、有正負號的 `impact_bps`、`kind`）及 `rival_impacts`。`affected_symbols` 包含直接公司及受到影響的競爭公司；事件資料可追溯兩者。資料庫 `event_impacts` 儲存各公司的實際有號效果，價格程序逐檔加總。

新安裝由 `GameService::seed()` 建立十家公司的三十筆暖身行情。既有安裝先建立 `database/relationships.sql`，再於 seed 後執行 `MarketSim\MarketCatalog::sync(PDO $db, array $market): void`。此方法在交易內鎖定 competition rows（與 worker 使用相同鎖），補足公司、雙向關係，以及所有既有批次缺少的價格。新增股票的歷史補值使用公司起始價格，變動、雜訊與事件基點皆為零；這些平坦歷史是補值，並非已發生的交易走勢。公司名稱以 `config/market.php` 為準，改名後執行 `bin/setup.php` 就會更新（代號不變）；其他已存在的公司資料、報價、持倉、訂單及玩家資金不會重寫。重複執行不改變既有價格。若呼叫端已開啟交易，sync 使用該交易，由呼叫端負責提交或回復；否則 sync 自行管理交易。DDL 必須在 sync 交易之前完成。

驗證：`tests/competition-events.php` 覆蓋十家公司、五組雙向關係、利多利空與中立、全市場與產業範圍、事件完整影響清單及 seeded Randomizer 可重現性；`tests/catalog-migration.php` 在隔離 `_test` 資料庫的回復交易中，覆蓋升級補值、原行情／持倉／資金保留及重跑不變性。
