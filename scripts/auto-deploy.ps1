# Run every 5 minutes by the MarketSimAutoDeploy scheduled task (scripts/install-auto-deploy.ps1).
# When GitHub's main has new commits that fast-forward this checkout:
#   1. back up the production database (predeploy-*.sql.gz, last 20 kept apart from the daily ones)
#      and tag the running commit as predeploy/<time>; no backup, no deploy
#   2. php -l every changed PHP file; a syntax error skips that commit
#   3. fast-forward, run bin/setup.php, restart the worker and Apache
#   4. health check (home page 200, MCP endpoint 401); on failure roll the code back to the tag
# A commit that failed is remembered and not retried; the next newer commit is tried.
# Never resets local work: a dirty checkout, or local commits GitHub lacks, stop the run.
# Changes to the Apache config (scripts/setup-apache.ps1) are not applied here.
# Log: work/auto-deploy/auto-deploy.log. Pause: create work/auto-deploy/PAUSE.
param([switch]$DryRun)
$ErrorActionPreference = 'Stop'
$projectRoot = Split-Path -Parent $PSScriptRoot
$workRoot = [IO.Path]::GetFullPath((Join-Path $projectRoot '../../work'))
$stateDir = Join-Path $workRoot 'auto-deploy'
$php = Join-Path $workRoot 'runtime/php/php.exe'
$git = 'C:\Program Files\Git\cmd\git.exe'
$log = Join-Path $stateDir 'auto-deploy.log'
$failedFile = Join-Path $stateDir 'failed-commits.txt'
New-Item -ItemType Directory -Force -Path $stateDir | Out-Null
function Write-Log([string]$m) { Add-Content -LiteralPath $log -Value ("{0:u} {1}" -f (Get-Date).ToUniversalTime(), $m) -Encoding UTF8 }
if ((Test-Path -LiteralPath $log) -and (Get-Item -LiteralPath $log).Length -gt 1MB) { Move-Item -LiteralPath $log -Destination "$log.1" -Force }
# The task runs as SYSTEM, which does not own the checkout.
function Invoke-Git { $ErrorActionPreference = 'Continue'; $out = & $git -c "safe.directory=$($projectRoot -replace '\\','/')" -C $projectRoot @args 2>&1; if ($LASTEXITCODE -ne 0) { throw "git $($args -join ' '): $out" }; return $out }
function Test-Site {
    try {
        $page = Invoke-WebRequest -Uri 'http://127.0.0.1:8080/' -UseBasicParsing -TimeoutSec 20
        if ($page.StatusCode -ne 200) { return "home page $($page.StatusCode)" }
    } catch { return "home page: $($_.Exception.Message)" }
    try {
        Invoke-WebRequest -Uri 'http://127.0.0.1:8080/mcp.php' -Method Post -ContentType 'application/json' -Body '{"jsonrpc":"2.0","id":1,"method":"ping"}' -UseBasicParsing -TimeoutSec 20 | Out-Null
        return 'mcp.php answered without asking for authorization'
    } catch {
        $code = [int]$_.Exception.Response.StatusCode
        if ($code -ne 401) { return "mcp.php $code" }
    }
    return $null
}
function Restart-Market {
    Stop-ScheduledTask -TaskName MarketSimWorker -ErrorAction SilentlyContinue
    Start-Sleep 2
    Get-CimInstance Win32_Process -Filter "Name='php.exe'" | Where-Object { $_.CommandLine -like "*$projectRoot\bin\market-worker.php*" } | ForEach-Object { Stop-Process -Id $_.ProcessId -Force }
    Start-ScheduledTask -TaskName MarketSimWorker
    Restart-Service MarketSimApache -Force
    Start-Sleep 5
}
function Invoke-Setup { $ErrorActionPreference = 'Continue'; $out = & $php (Join-Path $projectRoot 'bin/setup.php') 2>&1; if ($LASTEXITCODE -ne 0) { throw "setup.php failed: $out" } }

$mutex = [Threading.Mutex]::new($false, 'Global\MarketSimAutoDeploy')
if (-not $mutex.WaitOne(0)) { return }
try {
    if (Test-Path -LiteralPath (Join-Path $stateDir 'PAUSE')) { return }
    Invoke-Git fetch --quiet origin main | Out-Null
    $head = (Invoke-Git rev-parse HEAD).Trim()
    $remote = (Invoke-Git rev-parse origin/main).Trim()
    if ($head -eq $remote) { return }
    $branch = (Invoke-Git rev-parse --abbrev-ref HEAD).Trim()
    if ($branch -ne 'main') { Write-Log "SKIP checkout is on '$branch', not main"; return }
    & $git -c "safe.directory=$($projectRoot -replace '\\','/')" -C $projectRoot merge-base --is-ancestor $remote $head
    if ($LASTEXITCODE -eq 0) { return }  # local main already contains GitHub's; nothing new
    & $git -c "safe.directory=$($projectRoot -replace '\\','/')" -C $projectRoot merge-base --is-ancestor $head $remote
    if ($LASTEXITCODE -ne 0) { Write-Log "SKIP local main has commits GitHub lacks (diverged at $($head.Substring(0,7)) vs $($remote.Substring(0,7))); merge by hand"; return }
    $failed = if (Test-Path -LiteralPath $failedFile) { @(Get-Content -LiteralPath $failedFile) } else { @() }
    if ($failed -contains $remote) { return }
    $dirty = Invoke-Git status --porcelain --untracked-files=no
    if ($dirty) { Write-Log "SKIP checkout has uncommitted changes: $($dirty -join '; ')"; return }

    $range = "$($head.Substring(0,7))..$($remote.Substring(0,7))"
    $commits = (Invoke-Git log --format='%h %an: %s' "$head..$remote") -join ' | '
    Write-Log "NEW $range $commits"

    # Syntax check every changed PHP file from the incoming commit, before touching anything.
    $changed = @(Invoke-Git diff --name-only --diff-filter=AMR $head $remote | Where-Object { $_ -like '*.php' })
    $tmp = Join-Path $stateDir 'lint.php'
    foreach ($f in $changed) {
        # Through cmd so the bytes reach the file unchanged (no PowerShell re-encoding or BOM).
        & cmd.exe /c "`"$git`" -c safe.directory=$($projectRoot -replace '\\','/') -C `"$projectRoot`" show `"${remote}:$f`" > `"$tmp`""
        if ($LASTEXITCODE -ne 0) { throw "git show ${remote}:$f failed" }
        $ErrorActionPreference = 'Continue'; $out = & $php -d display_errors=stdout -l $tmp 2>&1; $lint = $LASTEXITCODE; $ErrorActionPreference = 'Stop'
        if ($lint -ne 0) { Add-Content -LiteralPath $failedFile -Value $remote; Write-Log "FAIL $range syntax error in ${f}: $out"; return }
    }
    Remove-Item -LiteralPath $tmp -ErrorAction SilentlyContinue
    if ($DryRun) { Write-Log "DRYRUN $range would deploy ($($changed.Count) PHP files checked)"; return }

    # Backup first: database dump and a tag on the running code. No backup, no deploy.
    $stamp = (Get-Date).ToString('yyyyMMdd-HHmmss')
    $backup = & (Join-Path $PSScriptRoot 'backup.ps1') -Prefix predeploy -Keep 20
    $gz = Get-ChildItem -LiteralPath (Join-Path $workRoot 'db-backups') -Filter "predeploy-*.sql.gz" | Sort-Object Name -Descending | Select-Object -First 1
    if (-not $gz -or $gz.LastWriteTime -lt (Get-Date).AddMinutes(-10) -or $gz.Length -lt 1MB) { throw "backup missing or too small after: $backup" }
    Invoke-Git tag "predeploy/$stamp" $head | Out-Null
    Write-Log "BACKUP $($gz.Name) $([math]::Round($gz.Length/1MB,1)) MB, code tag predeploy/$stamp"

    try {
        Invoke-Git merge --ff-only --quiet $remote | Out-Null
        Invoke-Setup
        Restart-Market
        $problem = Test-Site
        if ($problem) { throw "health check: $problem" }
        Write-Log "DEPLOYED $range"
    } catch {
        $reason = $_.Exception.Message
        Add-Content -LiteralPath $failedFile -Value $remote
        Invoke-Git reset --hard --quiet $head | Out-Null
        try { Invoke-Setup } catch { Write-Log "WARN setup.php after rollback: $($_.Exception.Message)" }
        Restart-Market
        $after = Test-Site
        Write-Log ("ROLLBACK $range to $($head.Substring(0,7)): $reason; site after rollback: " + $(if ($after) { "PROBLEM $after" } else { 'OK' }) + ". Database backup $($gz.Name) was not restored (it would drop trades made since).")
    }
} catch {
    Write-Log "ERROR $($_.Exception.Message)"
} finally {
    $mutex.ReleaseMutex(); $mutex.Dispose()
}
