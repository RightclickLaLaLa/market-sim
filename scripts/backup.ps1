# Daily backup of the production database (run by the MarketSimBackup scheduled task, or by hand).
# mysqldump --single-transaction takes a consistent InnoDB snapshot without blocking the site.
# Output: work/db-backups/daily-YYYYMMDD-HHMMSS.sql.gz, newest -Keep files retained.
# -Prefix names the file (auto-deploy uses 'predeploy' so its backups never rotate out the daily ones).
# -CopyTo copies each new backup to a second location (USB drive, NAS or synced cloud folder).
# Restore:  scripts/restore.ps1 -BackupFile <file> [-Database market_sim_restore]
param([ValidateRange(1,365)][int]$Keep = 14, [string]$CopyTo = $env:MARKET_BACKUP_COPY_TO, [ValidatePattern('^[a-z]+$')][string]$Prefix = 'daily')
$ErrorActionPreference = 'Stop'
$projectRoot = Split-Path -Parent $PSScriptRoot
$runtimeRoot = [IO.Path]::GetFullPath((Join-Path $projectRoot '../../work/runtime'))
$backupDir = [IO.Path]::GetFullPath((Join-Path $projectRoot '../../work/db-backups'))
$bin = Join-Path $runtimeRoot 'mysql/mysql-8.4.13-winx64/bin'
New-Item -ItemType Directory -Force -Path $backupDir | Out-Null
$root = Get-Content -LiteralPath (Join-Path $runtimeRoot 'mysql-root.json') -Raw | ConvertFrom-Json
$cfg = Join-Path $runtimeRoot "mysql-backup-$PID.ini"
[IO.File]::WriteAllText($cfg, "[client]`nuser=root`npassword=$($root.password)`nhost=127.0.0.1`nport=$($root.port)`nprotocol=TCP`n", [Text.UTF8Encoding]::new($false))
$stamp = (Get-Date).ToString('yyyyMMdd-HHmmss')
$sql = Join-Path $backupDir "$Prefix-$stamp.sql"
$gz = "$sql.gz"
try {
    $p = Start-Process -FilePath (Join-Path $bin 'mysqldump.exe') -ArgumentList @("--defaults-extra-file=`"$cfg`"", '--single-transaction', '--quick', '--routines', '--events', '--triggers', '--hex-blob', '--default-character-set=utf8mb4', '--set-gtid-purged=OFF', '--databases', 'market_sim') -RedirectStandardOutput $sql -RedirectStandardError "$sql.err" -NoNewWindow -Wait -PassThru
    if ($p.ExitCode -ne 0) { throw "mysqldump failed: $(Get-Content -LiteralPath "$sql.err" -Raw)" }
    if ((Get-Content -LiteralPath $sql -Tail 1) -notmatch 'Dump completed') { throw 'mysqldump output is incomplete.' }
    $in = [IO.File]::OpenRead($sql); $out = [IO.File]::Create($gz)
    try { $zip = [IO.Compression.GZipStream]::new($out, [IO.Compression.CompressionLevel]::Optimal); $in.CopyTo($zip); $zip.Dispose() } finally { $in.Dispose(); $out.Dispose() }
} finally {
    Remove-Item -LiteralPath $cfg, $sql, "$sql.err" -ErrorAction SilentlyContinue
}
$size = [math]::Round((Get-Item -LiteralPath $gz).Length / 1MB, 1)
if ($CopyTo) { New-Item -ItemType Directory -Force -Path $CopyTo | Out-Null; Copy-Item -LiteralPath $gz -Destination $CopyTo -Force }
Get-ChildItem -LiteralPath $backupDir -Filter "$Prefix-*.sql.gz" | Sort-Object Name -Descending | Select-Object -Skip $Keep | Remove-Item -Force
if ($CopyTo) { Get-ChildItem -LiteralPath $CopyTo -Filter "$Prefix-*.sql.gz" | Sort-Object Name -Descending | Select-Object -Skip $Keep | Remove-Item -Force }
Add-Content -LiteralPath (Join-Path $backupDir 'backup.log') -Value ("{0:u} OK {1} {2} MB{3}" -f (Get-Date).ToUniversalTime(), (Split-Path $gz -Leaf), $size, $(if ($CopyTo) { " copied to $CopyTo" } else { '' })) -Encoding UTF8
Write-Output "Backup: $gz ($size MB)"
