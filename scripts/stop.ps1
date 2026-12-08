# 停止網站與行情程式；加 -Database 也停止 MySQL。重新啟動用 start.ps1。
param([switch]$Database)
. (Join-Path $PSScriptRoot 'common.ps1')
if (Get-Service MarketSimApache -ErrorAction SilentlyContinue) { # 已安裝成 Windows 服務
    Disable-ScheduledTask -TaskName MarketSimWorker | Out-Null # 不然一分鐘後又會自動啟動
    Stop-Worker
    Stop-Service MarketSimApache
    if ($Database) { Stop-Service MarketSimMySQL }
    Write-Output 'Stopped services.'
    return
}
$runtimeFile = Join-Path $storage 'runtime.json'
if (Test-Path -LiteralPath $runtimeFile) {
    $runtime = Read-Json $runtimeFile
    foreach ($record in $runtime.processes) { Get-Recorded $record $runtime.php | Stop-Process }
    Remove-Item -LiteralPath $runtimeFile
    Write-Output 'Stopped website and worker.'
}
$dbFile = Join-Path $storage 'database-runtime.json'
if ($Database -and (Test-Path -LiteralPath $dbFile)) {
    $record = Read-Json $dbFile
    $process = Get-Recorded $record $record.path
    if ($process) {
        Use-RootConfig { param($cfg) & (Join-Path $mysqlRoot 'bin/mysqladmin.exe') "--defaults-extra-file=$cfg" shutdown; if ($LASTEXITCODE -ne 0) { throw 'Graceful MySQL shutdown failed.' } }
        $process.WaitForExit(10000) | Out-Null
        Write-Output 'Stopped MySQL.'
    }
    Remove-Item -LiteralPath $dbFile
}
