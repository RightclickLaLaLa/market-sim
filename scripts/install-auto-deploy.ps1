# 一次性安裝（系統管理員）：每 5 分鐘執行 auto-deploy.ps1。-Uninstall 移除；暫停就建立 work/auto-deploy/PAUSE。
param([switch]$Uninstall)
. (Join-Path $PSScriptRoot 'common.ps1')
Assert-Admin
if ($Uninstall) { Unregister-ScheduledTask -TaskName MarketSimAutoDeploy -Confirm:$false -ErrorAction SilentlyContinue; Write-Output 'Removed MarketSimAutoDeploy.'; return }
Register-Script MarketSimAutoDeploy 'auto-deploy.ps1' (New-Every 5) 20
Write-Output 'MarketSimAutoDeploy registered (every 5 minutes). Log: work/auto-deploy/auto-deploy.log'
