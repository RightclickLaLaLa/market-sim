# 各腳本共用的路徑與小工具（用 . 載入）
$ErrorActionPreference = 'Stop'
$projectRoot = Split-Path -Parent $PSScriptRoot
$workRoot = [IO.Path]::GetFullPath((Join-Path $projectRoot '../../work'))
$runtimeRoot = Join-Path $workRoot 'runtime'
$storage = Join-Path $projectRoot 'storage'
$phpRoot = Join-Path $runtimeRoot 'php'
$php = Join-Path $phpRoot 'php.exe'
$mysqlRoot = Join-Path $runtimeRoot 'mysql/mysql-8.4.13-winx64'
$mysqld = [IO.Path]::GetFullPath((Join-Path $mysqlRoot 'bin/mysqld.exe'))

function Write-File([string]$path, [string]$text) { [IO.File]::WriteAllText($path, $text, [Text.UTF8Encoding]::new($false)) }
function Read-Json([string]$path) { Get-Content -LiteralPath $path -Raw | ConvertFrom-Json }

# 記錄檔超過 1 MB 就換新檔
function Write-Log([string]$m) {
    if ((Test-Path -LiteralPath $log) -and (Get-Item -LiteralPath $log).Length -gt 1MB) { Move-Item -LiteralPath $log -Destination "$log.1" -Force }
    Add-Content -LiteralPath $log -Value ("{0:u} {1}" -f (Get-Date).ToUniversalTime(), $m) -Encoding UTF8
}

# 用 root 帳號執行 MySQL 工具：密碼寫進暫存設定檔，用完就刪
function Use-RootConfig([scriptblock]$work) {
    $root = Read-Json (Join-Path $runtimeRoot 'mysql-root.json')
    $cfg = Join-Path $runtimeRoot "mysql-client-$PID.ini"
    Write-File $cfg "[client]`nuser=root`npassword=$($root.password)`nhost=127.0.0.1`nport=$($root.port)`nprotocol=TCP`n"
    try { & $work $cfg } finally { Remove-Item -LiteralPath $cfg -ErrorAction SilentlyContinue }
}

function Stop-Worker { Get-CimInstance Win32_Process -Filter "Name='php.exe'" | Where-Object { $_.CommandLine -like '*market-worker.php*' } | ForEach-Object { Stop-Process -Id $_.ProcessId -Force } }

# 確認記錄裡的程序還是當初啟動的那一個（編號可能已被別的程式使用）
function Get-Recorded($record, [string]$path) {
    Get-Process -Id $record.id -ErrorAction SilentlyContinue | Where-Object { $_.Path -eq $path -and $_.StartTime.ToUniversalTime().ToString('o') -eq $record.startedAt }
}
function New-Record($process) { @{ id = $process.Id; startedAt = $process.StartTime.ToUniversalTime().ToString('o') } }

function Assert-Admin {
    $me = [Security.Principal.WindowsPrincipal][Security.Principal.WindowsIdentity]::GetCurrent()
    if (-not $me.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) { throw 'Run this script as Administrator.' }
}

# 註冊 Windows 排程工作（以 SYSTEM 身分執行，不重複執行）
function Register-Task([string]$name, [string]$exe, [string]$arguments, $trigger, [TimeSpan]$limit, [hashtable]$extra = @{}) {
    $action = New-ScheduledTaskAction -Execute $exe -Argument $arguments -WorkingDirectory $projectRoot
    $settings = New-ScheduledTaskSettingsSet -MultipleInstances IgnoreNew -ExecutionTimeLimit $limit -StartWhenAvailable -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries @extra
    $principal = New-ScheduledTaskPrincipal -UserId 'SYSTEM' -LogonType ServiceAccount -RunLevel Highest
    Register-ScheduledTask -TaskName $name -Action $action -Trigger $trigger -Settings $settings -Principal $principal -Force | Out-Null
}
function Register-Script([string]$name, [string]$script, $trigger, [int]$minutes) {
    Register-Task $name 'powershell.exe' "-NoProfile -NonInteractive -ExecutionPolicy Bypass -File `"$(Join-Path $PSScriptRoot $script)`"" $trigger (New-TimeSpan -Minutes $minutes)
}
function New-Every([int]$minutes) { New-ScheduledTaskTrigger -Once -At (Get-Date).Date -RepetitionInterval (New-TimeSpan -Minutes $minutes) }
