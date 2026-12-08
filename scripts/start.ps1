# 啟動網站。已安裝成 Windows 服務就啟動服務；否則啟動 PHP 內建伺服器與行情程式。
param([ValidateRange(1024,65535)][int]$Port = 8080)
. (Join-Path $PSScriptRoot 'common.ps1')
$url = "http://127.0.0.1:$Port"
& (Join-Path $PSScriptRoot 'setup-local.ps1')
if (Get-Service MarketSimApache -ErrorAction SilentlyContinue) {
    Start-Service MarketSimMySQL, MarketSimApache
    Enable-ScheduledTask -TaskName MarketSimWorker | Out-Null; Start-ScheduledTask -TaskName MarketSimWorker
    $null = Invoke-WebRequest -Uri "$url/" -UseBasicParsing -TimeoutSec 15
    Write-Output "Running (services): $url"
    return
}
$runtimeFile = Join-Path $storage 'runtime.json'
if (Test-Path -LiteralPath $runtimeFile) {
    $runtime = Read-Json $runtimeFile
    if ($runtime.processes | Where-Object { Get-Recorded $_ $runtime.php }) { throw 'Already running. Run scripts/stop.ps1 before restarting.' }
}
$listener = [Net.Sockets.TcpListener]::new([Net.IPAddress]::Loopback, $Port) # 連接埠被占用會在這裡出錯
try { $listener.Start() } finally { $listener.Stop() }
$env:MARKET_DB_CONFIG = Join-Path $storage 'db.local.php'
$phpPath = (Resolve-Path -LiteralPath $php).Path
$started = @()
try {
    foreach ($job in @(@('server', "-S 127.0.0.1:$Port -t `"$(Join-Path $projectRoot 'public')`""), @('worker', "`"$(Join-Path $projectRoot 'bin/market-worker.php')`""))) {
        $started += Start-Process -FilePath $phpPath -ArgumentList $job[1] -WorkingDirectory $projectRoot -WindowStyle Hidden -RedirectStandardOutput (Join-Path $storage "$($job[0]).out.log") -RedirectStandardError (Join-Path $storage "$($job[0]).err.log") -PassThru
    }
    Start-Sleep -Milliseconds 700
    if ($started | Where-Object HasExited) { throw 'Startup failed; inspect storage/*.err.log.' }
    $null = Invoke-WebRequest -Uri "$url/" -UseBasicParsing -TimeoutSec 5
    Write-File $runtimeFile (@{ url = $url; php = $phpPath; processes = @($started | ForEach-Object { New-Record $_ }) } | ConvertTo-Json -Depth 4)
    Write-Output "Running: $url (stop with scripts/stop.ps1)"
} catch {
    $started | Where-Object { -not $_.HasExited } | Stop-Process -ErrorAction SilentlyContinue
    throw
}
