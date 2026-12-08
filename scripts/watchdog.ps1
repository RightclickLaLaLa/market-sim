# 每分鐘執行：服務停掉就重新啟動；MySQL 服務停了但程式還占著資料檔時，先正常關閉它。不會動到資料。
. (Join-Path $PSScriptRoot 'common.ps1')
$log = Join-Path $storage 'watchdog.log'
try {
    if (Get-ScheduledTask -TaskName MarketSimWorker -ErrorAction SilentlyContinue | Where-Object State -eq 'Disabled') { return }  # stop.ps1 刻意停的
    $isStopped = { param($name) (Get-Service $name -ErrorAction SilentlyContinue).Status -eq 'Stopped' }
    if (& $isStopped MarketSimMySQL) {
        $orphans = Get-Process mysqld -ErrorAction SilentlyContinue | Where-Object { $_.Path -eq $mysqld }
        if ($orphans) {
            Write-Log "MySQL service stopped but mysqld $($orphans.Id -join ',') holds the data; graceful shutdown"
            Use-RootConfig { param($cfg) & (Join-Path $mysqlRoot 'bin/mysqladmin.exe') "--defaults-extra-file=$cfg" shutdown 2>$null }
            $orphans | Wait-Process -Timeout 45 -ErrorAction SilentlyContinue
        }
        Write-Log 'Starting MarketSimMySQL'
        Start-Service MarketSimMySQL
    }
    if (& $isStopped MarketSimApache) { Write-Log 'Starting MarketSimApache'; Start-Service MarketSimApache }
} catch { Write-Log "watchdog error: $($_.Exception.Message)" }
