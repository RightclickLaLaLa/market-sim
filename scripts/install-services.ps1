# One-time setup (run as Administrator). Makes the site survive reboots and crashes:
#   MarketSimMySQL   Windows service, automatic start, restarts on failure
#   MarketSimApache  Windows service, automatic start, restarts on failure (Apache 2.4 + php-cgi pool)
#   MarketSimWorker  scheduled task as SYSTEM: at startup and every minute; ignored while already running,
#                    so a crashed or exited worker is back within a minute.
# Safe to re-run: existing services/task are reconfigured, data is never touched.
param([switch]$Uninstall)
$ErrorActionPreference = 'Stop'
if (-not ([Security.Principal.WindowsPrincipal][Security.Principal.WindowsIdentity]::GetCurrent()).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) { throw 'Run this script as Administrator.' }
$projectRoot = Split-Path -Parent $PSScriptRoot
$runtimeRoot = [IO.Path]::GetFullPath((Join-Path $projectRoot '../../work/runtime'))
$mysqld = Join-Path $runtimeRoot 'mysql/mysql-8.4.13-winx64/bin/mysqld.exe'
$httpd = Join-Path $runtimeRoot 'apache/bin/httpd.exe'
$httpdConf = Join-Path $runtimeRoot 'apache/conf/httpd.conf'
$php = Join-Path $runtimeRoot 'php/php.exe'
$storage = Join-Path $projectRoot 'storage'

function Set-Recovery([string]$name) {
    # restart after 5s, 10s, then 30s; failure counter resets daily
    & sc.exe failure $name reset= 86400 actions= restart/5000/restart/10000/restart/30000 | Out-Null
    & sc.exe failureflag $name 1 | Out-Null
    & sc.exe config $name start= auto | Out-Null
}
function Remove-ServiceIfPresent([string]$name) {
    if (Get-Service $name -ErrorAction SilentlyContinue) { Stop-Service $name -Force -ErrorAction SilentlyContinue; & sc.exe delete $name | Out-Null; Start-Sleep 2 }
}

if ($Uninstall) {
    Unregister-ScheduledTask -TaskName MarketSimBackup -Confirm:$false -ErrorAction SilentlyContinue
    Unregister-ScheduledTask -TaskName MarketSimWatchdog -Confirm:$false -ErrorAction SilentlyContinue
    Unregister-ScheduledTask -TaskName MarketSimWorker -Confirm:$false -ErrorAction SilentlyContinue
    Get-CimInstance Win32_Process -Filter "Name='php.exe'" | Where-Object { $_.CommandLine -like '*market-worker.php*' } | ForEach-Object { Stop-Process -Id $_.ProcessId -Force }
    Remove-ServiceIfPresent MarketSimApache
    Remove-ServiceIfPresent MarketSimMySQL
    Write-Output 'Removed MarketSimWorker task and MarketSimApache/MarketSimMySQL services. Use scripts/start.ps1 to run manually.'
    return
}

# 1. Stop anything started manually by the old scripts (graceful MySQL shutdown).
& (Join-Path $PSScriptRoot 'stop.ps1') -Database
Get-CimInstance Win32_Process -Filter "Name='php.exe'" | Where-Object { $_.CommandLine -like "*$projectRoot*" } | ForEach-Object { Stop-Process -Id $_.ProcessId -Force }

# 2. MySQL service (setup-local regenerates mysql-local.ini for the current folder first).
$iniPath = Join-Path $runtimeRoot 'mysql-local.ini'
if (-not (Test-Path -LiteralPath $iniPath)) { throw 'mysql-local.ini missing; run scripts/setup-local.ps1 once first.' }
Remove-ServiceIfPresent MarketSimMySQL
& $mysqld --install MarketSimMySQL "--defaults-file=$iniPath"
if ($LASTEXITCODE -ne 0) { throw 'MySQL service install failed.' }
Set-Recovery MarketSimMySQL
Start-Service MarketSimMySQL

# 3. Schema check + php.ini (setup-local starts nothing when the service is running).
& (Join-Path $PSScriptRoot 'setup-local.ps1')

# 4. Apache service.
& (Join-Path $PSScriptRoot 'setup-apache.ps1')
Remove-ServiceIfPresent MarketSimApache
& $httpd -k install -n MarketSimApache -f $httpdConf
if ($LASTEXITCODE -ne 0) { throw 'Apache service install failed.' }
& sc.exe config MarketSimApache depend= MarketSimMySQL | Out-Null
Set-Recovery MarketSimApache
Start-Service MarketSimApache

# 5. Worker supervisor task.
$cmd = "`"$php`" `"$(Join-Path $projectRoot 'bin/market-worker.php')`" >> `"$storage\worker.out.log`" 2>> `"$storage\worker.err.log`""
$action = New-ScheduledTaskAction -Execute 'cmd.exe' -Argument "/c `"$cmd`"" -WorkingDirectory $projectRoot
$boot = New-ScheduledTaskTrigger -AtStartup
$everyMinute = New-ScheduledTaskTrigger -Once -At (Get-Date).Date -RepetitionInterval (New-TimeSpan -Minutes 1)
$settings = New-ScheduledTaskSettingsSet -MultipleInstances IgnoreNew -ExecutionTimeLimit ([TimeSpan]::Zero) -StartWhenAvailable -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -RestartCount 999 -RestartInterval (New-TimeSpan -Minutes 1)
$principal = New-ScheduledTaskPrincipal -UserId 'SYSTEM' -LogonType ServiceAccount -RunLevel Highest
Register-ScheduledTask -TaskName MarketSimWorker -Action $action -Trigger @($boot, $everyMinute) -Settings $settings -Principal $principal -Description 'Market-sim quote/event worker; restarted within a minute if it stops.' -Force | Out-Null
Start-ScheduledTask -TaskName MarketSimWorker

# 6. Watchdog: every minute, restart a service left Stopped and clear an orphaned mysqld (see watchdog.ps1).
$wdAction = New-ScheduledTaskAction -Execute 'powershell.exe' -Argument "-NoProfile -NonInteractive -ExecutionPolicy Bypass -File `"$(Join-Path $PSScriptRoot 'watchdog.ps1')`"" -WorkingDirectory $projectRoot
$wdSettings = New-ScheduledTaskSettingsSet -MultipleInstances IgnoreNew -ExecutionTimeLimit (New-TimeSpan -Minutes 5) -StartWhenAvailable -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries
Register-ScheduledTask -TaskName MarketSimWatchdog -Action $wdAction -Trigger @($boot, $everyMinute) -Settings $wdSettings -Principal $principal -Description 'Market-sim: restart stopped services, clear orphaned MySQL.' -Force | Out-Null

# 7. Daily backup at 04:00 (keeps 14; set MARKET_BACKUP_COPY_TO machine-wide for an off-disk copy).
$bkAction = New-ScheduledTaskAction -Execute 'powershell.exe' -Argument "-NoProfile -NonInteractive -ExecutionPolicy Bypass -File `"$(Join-Path $PSScriptRoot 'backup.ps1')`"" -WorkingDirectory $projectRoot
$bkSettings = New-ScheduledTaskSettingsSet -MultipleInstances IgnoreNew -ExecutionTimeLimit (New-TimeSpan -Minutes 30) -StartWhenAvailable -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries
Register-ScheduledTask -TaskName MarketSimBackup -Action $bkAction -Trigger (New-ScheduledTaskTrigger -Daily -At '04:00') -Settings $bkSettings -Principal $principal -Description 'Market-sim: daily mysqldump to work/db-backups.' -Force | Out-Null

Start-Sleep 5
$status = Invoke-WebRequest -Uri 'http://127.0.0.1:8080/' -UseBasicParsing -TimeoutSec 15
Write-Output "Installed. MySQL=$((Get-Service MarketSimMySQL).Status) Apache=$((Get-Service MarketSimApache).Status) Worker task=$((Get-ScheduledTask MarketSimWorker).State) HTTP=$($status.StatusCode)"
