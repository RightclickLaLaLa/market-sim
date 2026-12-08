# 把備份還原到另一個資料庫（預設 market_sim_restore，用來檢查）。要蓋掉正式資料庫須加 -Database market_sim -Force，並先執行 stop.ps1。
param([Parameter(Mandatory)][string]$BackupFile, [ValidatePattern('^[A-Za-z0-9_]{1,64}$')][string]$Database = 'market_sim_restore', [switch]$Force)
. (Join-Path $PSScriptRoot 'common.ps1')
$live = $Database -eq 'market_sim'
if ($live -and -not $Force) { throw 'Restoring over the live database needs -Force. Run scripts/stop.ps1 first.' }
$mysql = Join-Path $mysqlRoot 'bin/mysql.exe'
$sql = Join-Path $runtimeRoot "restore-$PID.sql"
try {
    $utf8 = [Text.UTF8Encoding]::new($false)
    $in = [IO.File]::OpenRead((Resolve-Path -LiteralPath $BackupFile).Path)
    $reader = [IO.StreamReader]::new([IO.Compression.GZipStream]::new($in, [IO.Compression.CompressionMode]::Decompress), $utf8)
    $writer = [IO.StreamWriter]::new($sql, $false, $utf8)
    try {
        while ($null -ne ($line = $reader.ReadLine())) {
            if ($line -match '^CREATE DATABASE .*`market_sim`') { $line = "CREATE DATABASE IF NOT EXISTS ``$Database`` DEFAULT CHARACTER SET utf8mb4;" }
            elseif ($line -match '^USE `market_sim`;') { $line = "USE ``$Database``;" }
            # 觸發器原本屬於 market_app，這個帳號不能用檢查用的資料庫，所以拿掉
            if (-not $live) { $line = $line -replace '/\*!50017 DEFINER=`[^`]+`@`[^`]+`\*/\s*', '' -replace 'DEFINER=`[^`]+`@`[^`]+`\s*', '' }
            $writer.WriteLine($line)
        }
    } finally { $writer.Dispose(); $reader.Dispose() }
    Use-RootConfig { param($cfg)
        if (-not $live) { & $mysql "--defaults-extra-file=$cfg" -e "DROP DATABASE IF EXISTS ``$Database``" }
        $p = Start-Process -FilePath $mysql -ArgumentList "--defaults-extra-file=`"$cfg`" --default-character-set=utf8mb4" -RedirectStandardInput $sql -RedirectStandardError "$sql.err" -NoNewWindow -Wait -PassThru
        if ($p.ExitCode -ne 0) { throw "Restore failed: $(Get-Content -LiteralPath "$sql.err" -Raw)" }
    }
    Write-Output "Restored $BackupFile into $Database"
} finally { Remove-Item -LiteralPath $sql, "$sql.err" -ErrorAction SilentlyContinue }
