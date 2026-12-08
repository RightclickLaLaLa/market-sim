# 重開正式市場（bin/reset-market.php）：清空所有帳號、金鑰、委託、成交、事件與報價，
# 重建公司、競賽與機器人，並在開盤前畫出 -HistoryDays 天的模擬歷史報價。
# 順序：暫停自動部署 → 備份（prereset-*.sql.gz）→ 停機 → 清 session 與快取 → 重建 → 開機 → 恢復自動部署。
# 失敗時網站會保持停止；可用下面指令還原：
#   scripts/restore.ps1 -BackupFile <prereset 備份檔> -Database market_sim -Force   再執行 scripts/start.ps1
param([ValidateRange(0,60)][int]$HistoryDays = 30, [switch]$Yes)
. (Join-Path $PSScriptRoot 'common.ps1')
if (-not $Yes) { throw '這會刪掉正式市場的所有帳號、成交與報價。確定要執行請加上 -Yes。' }
$pause = Join-Path $workRoot 'auto-deploy/PAUSE'
function Invoke-Php { $ErrorActionPreference = 'Continue'; & $php @args; if ($LASTEXITCODE -ne 0) { throw "php $($args -join ' ') failed ($LASTEXITCODE)" } }

New-Item -ItemType Directory -Force -Path (Split-Path $pause) | Out-Null
New-Item -ItemType File -Force -Path $pause | Out-Null
& (Join-Path $PSScriptRoot 'backup.ps1') -Prefix prereset -Keep 5
& (Join-Path $PSScriptRoot 'stop.ps1')
Get-ChildItem -LiteralPath (Join-Path $runtimeRoot 'sessions') -Filter 'sess_*' -File -ErrorAction SilentlyContinue | Remove-Item -Force
Get-ChildItem -LiteralPath (Join-Path $storage 'cache') -File -ErrorAction SilentlyContinue | Remove-Item -Force
Invoke-Php (Join-Path $projectRoot 'bin/reset-market.php') '--confirm=market_sim' "--history-days=$HistoryDays"
& (Join-Path $PSScriptRoot 'start.ps1')
Remove-Item -LiteralPath $pause -Force
Write-Output '市場已重開。請到網站註冊管理員帳號，再執行：php bin/admin.php promote --username=<帳號>'
