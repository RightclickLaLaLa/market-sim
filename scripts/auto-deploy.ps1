# 每 5 分鐘執行一次（install-auto-deploy.ps1 安裝）。GitHub 的 main 有新版本時：
#   1. 檢查改過的 PHP 語法，有錯就不部署  2. 備份資料庫，並在目前版本加上標籤 predeploy/<時間>
#   3. 更新程式、執行 bin/setup.php、重新啟動  4. 檢查網站，有問題就退回原本的版本
# 失敗過的版本不再重試；本機有未存檔或未上傳的修改就不動作。
# 記錄：work/auto-deploy/auto-deploy.log。暫停：建立 work/auto-deploy/PAUSE。
param([switch]$DryRun)
. (Join-Path $PSScriptRoot 'common.ps1')
$stateDir = Join-Path $workRoot 'auto-deploy'
New-Item -ItemType Directory -Force -Path $stateDir | Out-Null
$log = Join-Path $stateDir 'auto-deploy.log'
$failedFile = Join-Path $stateDir 'failed-commits.txt'
$git = 'C:\Program Files\Git\cmd\git.exe'
$gitArgs = @('-c', "safe.directory=$($projectRoot -replace '\\','/')", '-C', $projectRoot) # 排程以 SYSTEM 執行，資料夾不是它的

function Invoke-Native([string]$what, [scriptblock]$work) { $ErrorActionPreference = 'Continue'; $out = & $work 2>&1; if ($LASTEXITCODE -ne 0) { throw "${what}: $out" }; return $out }
function Invoke-Git { $a = $args; Invoke-Native "git $a" { & $git @gitArgs @a } }
function Test-Ancestor([string]$old, [string]$new) { & $git @gitArgs merge-base --is-ancestor $old $new; return $LASTEXITCODE -eq 0 }
function Invoke-Setup { Invoke-Native 'setup.php' { & $php (Join-Path $projectRoot 'bin/setup.php') } | Out-Null }
function Restart-Market {
    Stop-ScheduledTask -TaskName MarketSimWorker -ErrorAction SilentlyContinue
    Start-Sleep 2
    Stop-Worker
    Start-ScheduledTask -TaskName MarketSimWorker
    Restart-Service MarketSimApache -Force
    Start-Sleep 5
}
# 首頁要正常，MCP 沒有金鑰時要回 401；有問題就回傳原因
function Test-Site {
    foreach ($check in @(@('', 200, @{}), @('mcp.php', 401, @{ Method = 'Post'; ContentType = 'application/json'; Body = '{"jsonrpc":"2.0","id":1,"method":"ping"}' }))) {
        $options = $check[2]
        try { $code = (Invoke-WebRequest -Uri "http://127.0.0.1:8080/$($check[0])" -UseBasicParsing -TimeoutSec 20 @options).StatusCode }
        catch { $code = if ($_.Exception.Response) { [int]$_.Exception.Response.StatusCode } else { $_.Exception.Message } }
        if ($code -ne $check[1]) { return "/$($check[0]) answered $code" }
    }
}

$mutex = [Threading.Mutex]::new($false, 'Global\MarketSimAutoDeploy')
if (-not $mutex.WaitOne(0)) { return }
try {
    if (Test-Path -LiteralPath (Join-Path $stateDir 'PAUSE')) { return }
    Invoke-Git fetch --quiet origin main | Out-Null
    $head = "$(Invoke-Git rev-parse HEAD)".Trim()
    $remote = "$(Invoke-Git rev-parse origin/main)".Trim()
    if ($head -eq $remote) { return }
    $branch = "$(Invoke-Git rev-parse --abbrev-ref HEAD)".Trim()
    if ($branch -ne 'main') { Write-Log "SKIP checkout is on '$branch', not main"; return }
    if (Test-Ancestor $remote $head) { return }
    $range = "$($head.Substring(0,7))..$($remote.Substring(0,7))"
    if (-not (Test-Ancestor $head $remote)) { Write-Log "SKIP local main has commits GitHub lacks ($range); merge by hand"; return }
    if ((Test-Path -LiteralPath $failedFile) -and (Get-Content -LiteralPath $failedFile) -contains $remote) { return }
    $dirty = Invoke-Git status --porcelain --untracked-files=no
    if ($dirty) { Write-Log "SKIP checkout has uncommitted changes: $($dirty -join '; ')"; return }
    Write-Log "NEW $range $((Invoke-Git log --format='%h %an: %s' "$head..$remote") -join ' | ')"

    $changed = @(Invoke-Git diff --name-only --diff-filter=AMR $head $remote | Where-Object { $_ -like '*.php' })
    $tmp = Join-Path $stateDir 'lint.php'
    foreach ($f in $changed) {
        # 用 cmd 寫檔，PowerShell 才不會改變檔案編碼
        & cmd.exe /c "`"$git`" $($gitArgs[0]) $($gitArgs[1]) -C `"$projectRoot`" show `"${remote}:$f`" > `"$tmp`""
        if ($LASTEXITCODE -ne 0) { throw "git show ${remote}:$f failed" }
        try { Invoke-Native "syntax error in $f" { & $php -d display_errors=stdout -l $tmp } | Out-Null }
        catch { Add-Content -LiteralPath $failedFile -Value $remote; Write-Log "FAIL $range $($_.Exception.Message)"; return }
    }
    Remove-Item -LiteralPath $tmp -ErrorAction SilentlyContinue
    if ($DryRun) { Write-Log "DRYRUN $range would deploy ($($changed.Count) PHP files checked)"; return }

    $tag = "predeploy/$((Get-Date).ToString('yyyyMMdd-HHmmss'))"
    $backup = & (Join-Path $PSScriptRoot 'backup.ps1') -Prefix predeploy -Keep 20
    $gz = Get-ChildItem -LiteralPath (Join-Path $workRoot 'db-backups') -Filter 'predeploy-*.sql.gz' | Sort-Object Name -Descending | Select-Object -First 1
    if (-not $gz -or $gz.LastWriteTime -lt (Get-Date).AddMinutes(-10) -or $gz.Length -lt 1MB) { throw "backup missing or too small after: $backup" }
    Invoke-Git tag $tag $head | Out-Null
    Write-Log "BACKUP $backup, code tag $tag"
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
        Write-Log "ROLLBACK ${range}: $reason; site after rollback: $(if ($after) { "PROBLEM $after" } else { 'OK' }). Database backup $($gz.Name) was not restored."
    }
} catch { Write-Log "ERROR $($_.Exception.Message)" }
finally { $mutex.ReleaseMutex(); $mutex.Dispose() }
