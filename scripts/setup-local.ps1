# 第一次執行會下載 PHP 與 MySQL、建立資料庫與帳號；之後執行只更新設定與資料表，不動資料。
param([ValidateRange(1024,65535)][int]$DatabasePort = 3307)
. (Join-Path $PSScriptRoot 'common.ps1')
$sessions = Join-Path $runtimeRoot 'sessions'; $tmp = Join-Path $runtimeRoot 'tmp'; $dataRoot = Join-Path $runtimeRoot 'mysql-data'
New-Item -ItemType Directory -Force -Path $runtimeRoot, $sessions, $tmp, $storage | Out-Null
$slash = { param($p) $p.Replace('\', '/') }

function Install-Zip([string]$check, [string]$url, [string]$name, [string]$target) {
    if (Test-Path -LiteralPath $check) { return }
    $archive = Join-Path $runtimeRoot $name
    if (-not (Test-Path -LiteralPath $archive)) { Invoke-WebRequest -Uri $url -OutFile $archive }
    Expand-Archive -LiteralPath $archive -DestinationPath $target -Force
}
Install-Zip $php 'https://downloads.php.net/~windows/releases/archives/php-8.4.27-1-nts-Win32-vs17-x64.zip' 'php.zip' $phpRoot
Install-Zip $mysqld 'https://cdn.mysql.com/Downloads/MySQL-8.4/mysql-8.4.13-winx64.zip' 'mysql.zip' (Join-Path $runtimeRoot 'mysql')

Write-File (Join-Path $phpRoot 'php.ini') @"
extension_dir="$(& $slash $phpRoot)/ext"
extension=php_pdo_mysql.dll
date.timezone=UTC
display_errors=Off
log_errors=On
error_log="$(& $slash $runtimeRoot)/php-error.log"
session.save_path="$(& $slash $sessions)"
sys_temp_dir="$(& $slash $tmp)"
upload_tmp_dir="$(& $slash $tmp)"
cgi.fix_pathinfo=1
expose_php=Off
zend_extension=opcache
opcache.enable=1
opcache.enable_cli=0
opcache.memory_consumption=64
opcache.max_accelerated_files=4000
opcache.validate_timestamps=1
opcache.revalidate_freq=2
realpath_cache_size=4096K
realpath_cache_ttl=600
"@
# log_bin_trust_function_creators：讓網站帳號可以建立觸發器；記憶體與連線數以全班同時使用為準
$iniPath = Join-Path $runtimeRoot 'mysql-local.ini'
Write-File $iniPath @"
[mysqld]
basedir="$(& $slash $mysqlRoot)"
datadir="$(& $slash $dataRoot)"
port=$DatabasePort
bind-address=127.0.0.1
mysqlx=0
log_bin_trust_function_creators=1
innodb_buffer_pool_size=1G
max_connections=300
log-error="$(& $slash $runtimeRoot)/mysql-server.log"
"@

$fresh = -not (Test-Path -LiteralPath (Join-Path $dataRoot 'mysql'))
if ($fresh) {
    New-Item -ItemType Directory -Force -Path $dataRoot | Out-Null
    & $mysqld --initialize-insecure "--basedir=$mysqlRoot" "--datadir=$dataRoot" 2> (Join-Path $runtimeRoot 'mysql-initialize.log')
    if ($LASTEXITCODE -ne 0) { throw 'MySQL initialization failed. See work/runtime/mysql-initialize.log.' }
}
if (-not (Get-Process mysqld -ErrorAction SilentlyContinue | Where-Object { $_.Path -eq $mysqld })) {
    if (Get-Service MarketSimMySQL -ErrorAction SilentlyContinue) { Start-Service MarketSimMySQL }
    else {
        $process = Start-Process -FilePath $mysqld -ArgumentList "--defaults-file=`"$iniPath`"" -WindowStyle Hidden -RedirectStandardOutput (Join-Path $runtimeRoot 'mysql-daemon.out') -RedirectStandardError (Join-Path $runtimeRoot 'mysql-daemon.err') -PassThru
        Write-File (Join-Path $storage 'database-runtime.json') ((New-Record $process) + @{ path = $mysqld } | ConvertTo-Json)
    }
}
for ($attempt = 0; ; $attempt++) {
    try { $tcp = [Net.Sockets.TcpClient]::new('127.0.0.1', $DatabasePort); $tcp.Dispose(); break }
    catch { if ($attempt -ge 40) { throw 'MySQL did not become ready. See work/runtime/mysql-server.log.' }; Start-Sleep -Milliseconds 300 }
}
if ($fresh) { # 建立兩個資料庫（正式、測試）與隨機密碼的帳號
    function New-Secret { $bytes = New-Object byte[] 24; $rng = [Security.Cryptography.RandomNumberGenerator]::Create(); $rng.GetBytes($bytes); $rng.Dispose(); -join ($bytes | ForEach-Object { $_.ToString('x2') }) }
    $appSecret = New-Secret; $rootSecret = New-Secret
    $sqlPath = Join-Path $runtimeRoot 'mysql-bootstrap.sql'
    Write-File $sqlPath @"
CREATE DATABASE market_sim CHARACTER SET utf8mb4;
CREATE DATABASE market_sim_test CHARACTER SET utf8mb4;
CREATE USER 'market_app'@'127.0.0.1' IDENTIFIED BY '$appSecret';
GRANT ALL ON market_sim.* TO 'market_app'@'127.0.0.1';
GRANT ALL ON market_sim_test.* TO 'market_app'@'127.0.0.1';
ALTER USER 'root'@'localhost' IDENTIFIED BY '$rootSecret';
"@
    $init = Start-Process -FilePath (Join-Path $mysqlRoot 'bin/mysql.exe') -ArgumentList "--protocol=TCP --host=127.0.0.1 --port=$DatabasePort --user=root" -WindowStyle Hidden -RedirectStandardInput $sqlPath -RedirectStandardError (Join-Path $runtimeRoot 'mysql-bootstrap.err') -Wait -PassThru
    Remove-Item -LiteralPath $sqlPath
    if ($init.ExitCode -ne 0) { throw 'MySQL account bootstrap failed. See work/runtime/mysql-bootstrap.err.' }
    Write-File (Join-Path $runtimeRoot 'mysql-root.json') (@{ password = $rootSecret; port = $DatabasePort } | ConvertTo-Json)
    foreach ($pair in @(@('market_sim', 'db.local.php'), @('market_sim_test', 'db.test.php'))) {
        Write-File (Join-Path $storage $pair[1]) "<?php return ['host'=>'127.0.0.1','port'=>$DatabasePort,'database'=>'$($pair[0])','user'=>'market_app','password'=>'$appSecret'];`n"
    }
}
if (-not (Test-Path -LiteralPath (Join-Path $storage 'db.local.php'))) { throw 'MySQL data exists but storage/db.local.php is missing. Restore it before continuing.' }
& $php (Join-Path $projectRoot 'bin/setup.php')
if ($LASTEXITCODE -ne 0) { throw 'Application schema setup failed.' }
Write-Output "MySQL ready on 127.0.0.1:$DatabasePort."
