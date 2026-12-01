# Run every minute by the MarketSimWatchdog scheduled task (installed by install-services.ps1).
# Windows already restarts a crashed service; this covers what it cannot:
#  - a service left Stopped after its automatic restarts failed
#  - an orphaned mysqld (service monitor gone, server still holding the data files) that blocks restarts
# Never touches data; MySQL is only ever stopped with a graceful mysqladmin shutdown.
$ErrorActionPreference = 'Stop'
$projectRoot = Split-Path -Parent $PSScriptRoot
$runtimeRoot = [IO.Path]::GetFullPath((Join-Path $projectRoot '../../work/runtime'))
$log = Join-Path $projectRoot 'storage/watchdog.log'
function Write-Log([string]$m) { Add-Content -LiteralPath $log -Value ("{0:u} {1}" -f (Get-Date).ToUniversalTime(), $m) -Encoding UTF8 }
# Keep the log small.
if ((Test-Path -LiteralPath $log) -and (Get-Item -LiteralPath $log).Length -gt 1MB) { Move-Item -LiteralPath $log -Destination "$log.1" -Force }

try {
    if (Get-ScheduledTask -TaskName MarketSimWorker -ErrorAction SilentlyContinue | Where-Object State -eq 'Disabled') { return }  # stopped on purpose by stop.ps1

    $mysql = Get-Service MarketSimMySQL -ErrorAction SilentlyContinue
    if ($mysql -and $mysql.Status -eq 'Stopped') {
        $servicePid = (Get-CimInstance Win32_Service -Filter "Name='MarketSimMySQL'").ProcessId
        $mysqldPath = Join-Path $runtimeRoot 'mysql/mysql-8.4.13-winx64/bin/mysqld.exe'
        $orphans = Get-Process mysqld -ErrorAction SilentlyContinue | Where-Object { $_.Path -eq $mysqldPath -and $_.Id -ne $servicePid }
        if ($orphans) {
            Write-Log "MySQL service stopped but orphan mysqld $($orphans.Id -join ',') holds the data; graceful shutdown"
            $root = Get-Content -LiteralPath (Join-Path $runtimeRoot 'mysql-root.json') -Raw | ConvertFrom-Json
            $cfg = Join-Path $runtimeRoot 'mysql-watchdog.ini'
            [IO.File]::WriteAllText($cfg, "[client]`nuser=root`npassword=$($root.password)`nhost=127.0.0.1`nport=$($root.port)`nprotocol=TCP`n", [Text.UTF8Encoding]::new($false))
            try { & (Join-Path (Split-Path $mysqldPath) 'mysqladmin.exe') "--defaults-extra-file=$cfg" shutdown 2>$null } finally { Remove-Item -LiteralPath $cfg -ErrorAction SilentlyContinue }
            $deadline = (Get-Date).AddSeconds(45)
            while ((Get-Process -Id $orphans.Id -ErrorAction SilentlyContinue) -and (Get-Date) -lt $deadline) { Start-Sleep 1 }
        }
        Write-Log 'Starting MarketSimMySQL'
        Start-Service MarketSimMySQL
    }
    $apache = Get-Service MarketSimApache -ErrorAction SilentlyContinue
    if ($apache -and $apache.Status -eq 'Stopped') { Write-Log 'Starting MarketSimApache'; Start-Service MarketSimApache }
} catch {
    Write-Log "watchdog error: $($_.Exception.Message)"
}
