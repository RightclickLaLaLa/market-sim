# One-time setup (run as Administrator): the MarketSimAutoDeploy scheduled task runs scripts/auto-deploy.ps1
# as SYSTEM every 5 minutes, deploying new commits on GitHub's main (see that script for the safeguards).
# -Uninstall removes the task. To pause without uninstalling, create work/auto-deploy/PAUSE.
param([switch]$Uninstall)
$ErrorActionPreference = 'Stop'
if (-not ([Security.Principal.WindowsPrincipal][Security.Principal.WindowsIdentity]::GetCurrent()).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) { throw 'Run this script as Administrator.' }
if ($Uninstall) { Unregister-ScheduledTask -TaskName MarketSimAutoDeploy -Confirm:$false -ErrorAction SilentlyContinue; Write-Output 'Removed MarketSimAutoDeploy.'; return }
$projectRoot = Split-Path -Parent $PSScriptRoot
$action = New-ScheduledTaskAction -Execute 'powershell.exe' -Argument "-NoProfile -NonInteractive -ExecutionPolicy Bypass -File `"$(Join-Path $PSScriptRoot 'auto-deploy.ps1')`"" -WorkingDirectory $projectRoot
$every5 = New-ScheduledTaskTrigger -Once -At (Get-Date).Date -RepetitionInterval (New-TimeSpan -Minutes 5)
$settings = New-ScheduledTaskSettingsSet -MultipleInstances IgnoreNew -ExecutionTimeLimit (New-TimeSpan -Minutes 20) -StartWhenAvailable -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries
$principal = New-ScheduledTaskPrincipal -UserId 'SYSTEM' -LogonType ServiceAccount -RunLevel Highest
Register-ScheduledTask -TaskName MarketSimAutoDeploy -Action $action -Trigger $every5 -Settings $settings -Principal $principal -Description 'Market-sim: deploy new commits on GitHub main after a database backup; rolls back on a failed health check.' -Force | Out-Null
Write-Output 'MarketSimAutoDeploy registered (every 5 minutes). Log: work/auto-deploy/auto-deploy.log'
