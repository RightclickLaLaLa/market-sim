# 備份正式資料庫到 work/db-backups（每天 04:00，也可手動執行）。備份時網站照常運作。
# -Keep 保留幾份；-Prefix 檔名開頭；-CopyTo 另外複製到隨身碟或雲端資料夾。還原用 restore.ps1。
param([ValidateRange(1,365)][int]$Keep = 14, [string]$CopyTo = $env:MARKET_BACKUP_COPY_TO, [ValidatePattern('^[a-z]+$')][string]$Prefix = 'daily')
. (Join-Path $PSScriptRoot 'common.ps1')
$backupDir = Join-Path $workRoot 'db-backups'
New-Item -ItemType Directory -Force -Path $backupDir | Out-Null
$sql = Join-Path $backupDir "$Prefix-$((Get-Date).ToString('yyyyMMdd-HHmmss')).sql"
$gz = "$sql.gz"
try {
    Use-RootConfig { param($cfg)
        $options = "--defaults-extra-file=`"$cfg`" --single-transaction --quick --routines --events --triggers --hex-blob --default-character-set=utf8mb4 --set-gtid-purged=OFF --databases market_sim"
        $p = Start-Process -FilePath (Join-Path $mysqlRoot 'bin/mysqldump.exe') -ArgumentList $options -RedirectStandardOutput $sql -RedirectStandardError "$sql.err" -NoNewWindow -Wait -PassThru
        if ($p.ExitCode -ne 0) { throw "mysqldump failed: $(Get-Content -LiteralPath "$sql.err" -Raw)" }
    }
    if ((Get-Content -LiteralPath $sql -Tail 1) -notmatch 'Dump completed') { throw 'mysqldump output is incomplete.' }
    $in = [IO.File]::OpenRead($sql); $zip = [IO.Compression.GZipStream]::new([IO.File]::Create($gz), [IO.Compression.CompressionLevel]::Optimal)
    try { $in.CopyTo($zip) } finally { $zip.Dispose(); $in.Dispose() }
} finally { Remove-Item -LiteralPath $sql, "$sql.err" -ErrorAction SilentlyContinue }
if ($CopyTo) { New-Item -ItemType Directory -Force -Path $CopyTo | Out-Null; Copy-Item -LiteralPath $gz -Destination $CopyTo -Force }
foreach ($dir in @($backupDir, $CopyTo) -ne '') { Get-ChildItem -LiteralPath $dir -Filter "$Prefix-*.sql.gz" | Sort-Object Name -Descending | Select-Object -Skip $Keep | Remove-Item -Force }
$log = Join-Path $backupDir 'backup.log'
$size = [math]::Round((Get-Item -LiteralPath $gz).Length / 1MB, 1)
Write-Log "OK $(Split-Path $gz -Leaf) $size MB"
Write-Output "Backup: $gz ($size MB)"
