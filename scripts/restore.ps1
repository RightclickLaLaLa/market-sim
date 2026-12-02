# Restore a backup made by backup.ps1 into a database (default: a separate market_sim_restore for checking).
# Restoring over the live market_sim requires -Database market_sim -Force and stops the site first.
param([Parameter(Mandatory)][string]$BackupFile, [string]$Database = 'market_sim_restore', [switch]$Force)
$ErrorActionPreference = 'Stop'
if ($Database -notmatch '^[A-Za-z0-9_]{1,64}$') { throw 'Invalid database name.' }
if ($Database -eq 'market_sim' -and -not $Force) { throw 'Restoring over the live database needs -Force. Run scripts/stop.ps1 first.' }
$projectRoot = Split-Path -Parent $PSScriptRoot
$runtimeRoot = [IO.Path]::GetFullPath((Join-Path $projectRoot '../../work/runtime'))
$bin = Join-Path $runtimeRoot 'mysql/mysql-8.4.13-winx64/bin'
$root = Get-Content -LiteralPath (Join-Path $runtimeRoot 'mysql-root.json') -Raw | ConvertFrom-Json
$cfg = Join-Path $runtimeRoot "mysql-restore-$PID.ini"
[IO.File]::WriteAllText($cfg, "[client]`nuser=root`npassword=$($root.password)`nhost=127.0.0.1`nport=$($root.port)`nprotocol=TCP`ndefault-character-set=utf8mb4`n", [Text.UTF8Encoding]::new($false))
$sql = Join-Path $runtimeRoot "restore-$PID.sql"
try {
    # Decompress and point the dump (written with --databases market_sim) at the target database.
    $in = [IO.File]::OpenRead((Resolve-Path -LiteralPath $BackupFile).Path)
    $reader = [IO.StreamReader]::new([IO.Compression.GZipStream]::new($in, [IO.Compression.CompressionMode]::Decompress), [Text.UTF8Encoding]::new($false))
    $writer = [IO.StreamWriter]::new($sql, $false, [Text.UTF8Encoding]::new($false))
    try {
        while ($null -ne ($line = $reader.ReadLine())) {
            if ($line -match '^CREATE DATABASE .*`market_sim`') { $line = "CREATE DATABASE IF NOT EXISTS ``$Database`` DEFAULT CHARACTER SET utf8mb4;" }
            elseif ($line -match '^USE `market_sim`;') { $line = "USE ``$Database``;" }
            # Triggers and procedures carry DEFINER=`market_app`@...; that account has no rights on a scratch copy, so
            # outside the live database they are recreated under the restoring account instead.
            if ($Database -ne 'market_sim') { $line = $line -replace '/\*!50017 DEFINER=`[^`]+`@`[^`]+`\*/\s*', '' -replace 'DEFINER=`[^`]+`@`[^`]+`\s*', '' }
            $writer.WriteLine($line)
        }
    } finally { $writer.Dispose(); $reader.Dispose() }
    if ($Database -ne 'market_sim') { & (Join-Path $bin 'mysql.exe') "--defaults-extra-file=$cfg" -e "DROP DATABASE IF EXISTS ``$Database``" }
    $p = Start-Process -FilePath (Join-Path $bin 'mysql.exe') -ArgumentList "--defaults-extra-file=`"$cfg`"" -RedirectStandardInput $sql -RedirectStandardError "$sql.err" -NoNewWindow -Wait -PassThru
    if ($p.ExitCode -ne 0) { throw "Restore failed: $(Get-Content -LiteralPath "$sql.err" -Raw)" }
    Write-Output "Restored $BackupFile into $Database"
} finally { Remove-Item -LiteralPath $cfg, $sql, "$sql.err" -ErrorAction SilentlyContinue }
