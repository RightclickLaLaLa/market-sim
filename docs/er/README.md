# 報告用 ER 圖

| 檔案 | 內容 |
|---|---|
| `er-0-overview` | 圖 3-1　資料庫總覽：36 張表依主題分組 |
| `er-1-trading` | 圖 3-2　交易核心：帳戶、委託、撮合與帳務 |
| `er-2-market` | 圖 3-3　市場、報價與事件 |
| `er-3-access` | 圖 3-4　身分、權限與 Agent 接入 |
| `er-4-derived` | 圖 3-5　衍生資料與資料倉儲、公司行動 |

每張都有 SVG（可無限放大）與 PNG（2 倍解析度，可直接貼進 Word）。鴉爪表示法；表、欄位、主鍵、外鍵、唯一鍵與基數都直接讀自資料庫的 `information_schema`，只有版面位置在 `figures.cjs` 手動安排。被大量參照的 `companies`、`competitions` 在部分圖中只於欄位旁標「→ 表名」，不畫線。

結構變更後重新產生（唯讀查詢正式資料庫）：

```powershell
$env:MARKET_DB_CONFIG = "C:\Users\Administrator\Desktop\market-sim\outputs\market-sim\storage\db.local.php"
php bin/er-diagram.php --json=$env:TEMP\schema.json
node docs/er/render-er.cjs $env:TEMP\schema.json docs/er
```

`render-er.cjs` 最後會列出每個外鍵是否都出現在某張圖中；新增的表需要在 `figures.cjs` 補上中文名稱與位置。PNG 由 SVG 以瀏覽器截圖產生。
