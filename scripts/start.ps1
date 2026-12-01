param(
    [string]$PhpPath,
    [ValidateRange(1024,65535)][int]$Port = 8080
)
$ErrorActionPreference = 'Stop'
$projectRoot = Split-Path -Parent $PSScriptRoot
# Installed mode (scripts/install-services.ps1): Windows services + worker task do the work.
if (Get-Service MarketSimApache -ErrorAction SilentlyContinue) {
    & (Join-Path $PSScriptRoot 'setup-local.ps1')
    Start-Service MarketSimMySQL, MarketSimApache
    Enable-ScheduledTask -TaskName MarketSimWorker | Out-Null; Start-ScheduledTask -TaskName MarketSimWorker
    $null = Invoke-WebRequest -Uri "http://127.0.0.1:$Port/" -UseBasicParsing -TimeoutSec 15
    Write-Output "Running (services): http://127.0.0.1:$Port - Apache, MySQL and worker restart automatically."
    return
}
& (Join-Path $PSScriptRoot 'setup-local.ps1')
if (-not $PhpPath) {
    $phpCommand = Get-Command php -ErrorAction SilentlyContinue
    if ($phpCommand) { $PhpPath = $phpCommand.Source }
    else { $PhpPath = Join-Path $projectRoot '../../work/runtime/php/php.exe' }
}
if (-not (Test-Path -LiteralPath $PhpPath -PathType Leaf)) { throw 'PHP not found. Pass -PhpPath with the full path to php.exe (PHP 8.2+).' }
$PhpPath = (Resolve-Path -LiteralPath $PhpPath).Path
$storage = Join-Path $projectRoot 'storage'
New-Item -ItemType Directory -Force -Path $storage | Out-Null
$runtimeFile = Join-Path $storage 'runtime.json'
if (Test-Path -LiteralPath $runtimeFile) {
    $runtime = Get-Content -LiteralPath $runtimeFile -Raw | ConvertFrom-Json
    foreach ($record in $runtime.processes) {
        $existingProcess = Get-Process -Id $record.id -ErrorAction SilentlyContinue
        if ($existingProcess -and $existingProcess.StartTime.ToUniversalTime().ToString('o') -eq $record.startedAt -and $existingProcess.Path -eq $runtime.php) {
            throw 'This project already has a running process. Run scripts/stop.ps1 before restarting.'
        }
    }
}
$listener = [System.Net.Sockets.TcpListener]::new([System.Net.IPAddress]::Loopback, $Port)
try { $listener.Start() } finally { $listener.Stop() }
$oldDBConfig = $env:MARKET_DB_CONFIG
$serverProcess = $null
$workerProcess = $null
try {
    $env:MARKET_DB_CONFIG = Join-Path $storage 'db.local.php'
    $publicRoot = Join-Path $projectRoot 'public'
    $serverProcess = Start-Process -FilePath $PhpPath -ArgumentList @('-S', "127.0.0.1:$Port", '-t', ('"{0}"' -f $publicRoot)) -WorkingDirectory $projectRoot -WindowStyle Hidden -RedirectStandardOutput (Join-Path $storage 'server.out.log') -RedirectStandardError (Join-Path $storage 'server.err.log') -PassThru
    $workerProcess = Start-Process -FilePath $PhpPath -ArgumentList ('"{0}"' -f (Join-Path $projectRoot 'bin/market-worker.php')) -WorkingDirectory $projectRoot -WindowStyle Hidden -RedirectStandardOutput (Join-Path $storage 'worker.out.log') -RedirectStandardError (Join-Path $storage 'worker.err.log') -PassThru
    Start-Sleep -Milliseconds 700
    $serverProcess.Refresh(); $workerProcess.Refresh()
    if ($serverProcess.HasExited -or $workerProcess.HasExited) { throw 'Startup failed; inspect storage/*.err.log.' }
    $url = "http://127.0.0.1:$Port"
    $null = Invoke-WebRequest -Uri "$url/" -UseBasicParsing -TimeoutSec 5
    $records = @($serverProcess, $workerProcess) | ForEach-Object { @{id=$_.Id; startedAt=$_.StartTime.ToUniversalTime().ToString('o')} }
    $runtime = @{url=$url; php=$PhpPath; processes=@($records)}
    [System.IO.File]::WriteAllText($runtimeFile, ($runtime | ConvertTo-Json -Depth 4), [System.Text.UTF8Encoding]::new($false))
    Write-Output "Running: $url"
    Write-Output 'MySQL-backed competition: prices every 5s, events every 30s. Stop with scripts/stop.ps1.'
} catch {
    foreach ($startedProcess in @($serverProcess, $workerProcess)) {
        if ($startedProcess -and -not $startedProcess.HasExited) { Stop-Process -Id $startedProcess.Id -ErrorAction SilentlyContinue }
    }
    throw
} finally {
    $env:MARKET_DB_CONFIG = $oldDBConfig
}
