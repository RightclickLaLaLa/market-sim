# Starts the live market over (bin/reset-market.php): every account, API key, trade, order, event and quote is deleted;
# companies, the competition and the market bots are rebuilt, with -HistoryDays of simulated 5-second quotes before
# the new start. Order: pause auto-deploy, backup (prereset-*.sql.gz), stop site and worker, clear sessions and
# caches, reset, start, fill the short gap between the rebuild and the worker's first tick, resume auto-deploy.
# If the reset fails the site stays stopped; restore with
#   scripts/restore.ps1 -BackupFile <the prereset file> -Database market_sim -Force   then scripts/start.ps1
param([ValidateRange(0,60)][int]$HistoryDays = 30, [switch]$Yes)
$ErrorActionPreference = 'Stop'
if (-not $Yes) { throw 'This deletes every account, trade and quote of the live market. Run again with -Yes.' }
$projectRoot = Split-Path -Parent $PSScriptRoot
$runtimeRoot = [IO.Path]::GetFullPath((Join-Path $projectRoot '../../work/runtime'))
$php = Join-Path $runtimeRoot 'php/php.exe'
$pause = [IO.Path]::GetFullPath((Join-Path $projectRoot '../../work/auto-deploy/PAUSE'))
function Invoke-Php { $ErrorActionPreference = 'Continue'; & $php @args; if ($LASTEXITCODE -ne 0) { throw "php $($args -join ' ') failed ($LASTEXITCODE)" } }

New-Item -ItemType File -Force -Path $pause | Out-Null
& (Join-Path $PSScriptRoot 'backup.ps1') -Prefix prereset -Keep 5
& (Join-Path $PSScriptRoot 'stop.ps1')
Get-ChildItem -LiteralPath (Join-Path $runtimeRoot 'sessions') -Filter 'sess_*' -File | Remove-Item -Force
Get-ChildItem -LiteralPath (Join-Path $projectRoot 'storage/cache') -File | Remove-Item -Force
Invoke-Php (Join-Path $projectRoot 'bin/reset-market.php') '--confirm=market_sim' "--history-days=$HistoryDays"
& (Join-Path $PSScriptRoot 'start.ps1')
Start-Sleep 15
Invoke-Php (Join-Path $projectRoot 'bin/backfill-gaps.php') '--apply'
Remove-Item -LiteralPath $pause -Force
Write-Output 'Market reset. Register the admin account on the site, then: php bin/admin.php promote --username=<name>'
