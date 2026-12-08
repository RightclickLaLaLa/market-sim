# 一次性安裝（系統管理員），讓網站開機自動啟動、當掉自動恢復。可重複執行，不動資料。
#   MarketSimMySQL、MarketSimApache：Windows 服務
#   MarketSimWorker：行情程式，每分鐘檢查一次，停掉就重新啟動
#   MarketSimWatchdog：每分鐘檢查服務；MarketSimBackup：每天 04:00 備份
param([switch]$Uninstall)
. (Join-Path $PSScriptRoot 'common.ps1')
Assert-Admin
function Remove-ServiceIfPresent([string]$name) {
    if (Get-Service $name -ErrorAction SilentlyContinue) { Stop-Service $name -Force -ErrorAction SilentlyContinue; & sc.exe delete $name | Out-Null; Start-Sleep 2 }
}
# 當掉後 5、10、30 秒重試，開機自動啟動
function Start-WithRecovery([string]$name) {
    if ($LASTEXITCODE -ne 0) { throw "$name install failed." }
    & sc.exe failure $name reset= 86400 actions= restart/5000/restart/10000/restart/30000 | Out-Null
    & sc.exe failureflag $name 1 | Out-Null
    & sc.exe config $name start= auto | Out-Null
    Start-Service $name
}
if ($Uninstall) {
    foreach ($task in 'MarketSimBackup', 'MarketSimWatchdog', 'MarketSimWorker') { Unregister-ScheduledTask -TaskName $task -Confirm:$false -ErrorAction SilentlyContinue }
    Stop-Worker
    Remove-ServiceIfPresent MarketSimApache
    Remove-ServiceIfPresent MarketSimMySQL
    Write-Output 'Removed all tasks and services. Use scripts/start.ps1 to run manually.'
    return
}
$iniPath = Join-Path $runtimeRoot 'mysql-local.ini'
if (-not (Test-Path -LiteralPath $iniPath)) { throw 'mysql-local.ini missing; run scripts/setup-local.ps1 once first.' }
& (Join-Path $PSScriptRoot 'stop.ps1') -Database
Get-CimInstance Win32_Process -Filter "Name='php.exe'" | Where-Object { $_.CommandLine -like "*$projectRoot*" } | ForEach-Object { Stop-Process -Id $_.ProcessId -Force }

Remove-ServiceIfPresent MarketSimMySQL
& $mysqld --install MarketSimMySQL "--defaults-file=$iniPath"
Start-WithRecovery MarketSimMySQL
& (Join-Path $PSScriptRoot 'setup-local.ps1')

& (Join-Path $PSScriptRoot 'setup-apache.ps1')
Remove-ServiceIfPresent MarketSimApache
& (Join-Path $runtimeRoot 'apache/bin/httpd.exe') -k install -n MarketSimApache -f (Join-Path $runtimeRoot 'apache/conf/httpd.conf')
Start-WithRecovery MarketSimApache
& sc.exe config MarketSimApache depend= MarketSimMySQL | Out-Null

$always = @((New-ScheduledTaskTrigger -AtStartup), (New-Every 1))
$command = "`"$php`" `"$(Join-Path $projectRoot 'bin/market-worker.php')`" >> `"$storage\worker.out.log`" 2>> `"$storage\worker.err.log`""
Register-Task MarketSimWorker 'cmd.exe' "/c `"$command`"" $always ([TimeSpan]::Zero) @{ RestartCount = 999; RestartInterval = New-TimeSpan -Minutes 1 }
Start-ScheduledTask -TaskName MarketSimWorker
Register-Script MarketSimWatchdog 'watchdog.ps1' $always 5
Register-Script MarketSimBackup 'backup.ps1' (New-ScheduledTaskTrigger -Daily -At '04:00') 30

Start-Sleep 5
$status = Invoke-WebRequest -Uri 'http://127.0.0.1:8080/' -UseBasicParsing -TimeoutSec 15
Write-Output "Installed. MySQL=$((Get-Service MarketSimMySQL).Status) Apache=$((Get-Service MarketSimApache).Status) Worker=$((Get-ScheduledTask MarketSimWorker).State) HTTP=$($status.StatusCode)"
