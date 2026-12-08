param([ValidateRange(1024,65535)][int]$DatabasePort=3307)
$ErrorActionPreference='Stop'
$projectRoot=Split-Path -Parent $PSScriptRoot
$runtimeRoot=[IO.Path]::GetFullPath((Join-Path $projectRoot '../../work/runtime'))
$phpRoot=Join-Path $runtimeRoot 'php'
$mysqlRoot=Join-Path $runtimeRoot 'mysql/mysql-8.4.13-winx64'
if(-not(Test-Path -LiteralPath (Join-Path $phpRoot 'php.exe'))){
    New-Item -ItemType Directory -Force -Path $runtimeRoot | Out-Null
    $phpArchive=Join-Path $runtimeRoot 'php.zip'
    if(-not(Test-Path -LiteralPath $phpArchive)){Invoke-WebRequest -Uri 'https://downloads.php.net/~windows/releases/archives/php-8.4.27-1-nts-Win32-vs17-x64.zip' -OutFile $phpArchive}
    Expand-Archive -LiteralPath $phpArchive -DestinationPath $phpRoot -Force
}
if(-not(Test-Path -LiteralPath (Join-Path $mysqlRoot 'bin/mysqld.exe'))){
    $archive=Join-Path $runtimeRoot 'mysql.zip'
    if(-not(Test-Path -LiteralPath $archive)){Invoke-WebRequest -Uri 'https://cdn.mysql.com/Downloads/MySQL-8.4/mysql-8.4.13-winx64.zip' -OutFile $archive}
    Expand-Archive -LiteralPath $archive -DestinationPath (Join-Path $runtimeRoot 'mysql') -Force
}
# Shared by the CLI worker and the Apache php-cgi pool. Sessions/temp live in work/runtime so the
# Apache service (LocalSystem) and manual runs use the same folders; opcache caches compiled PHP.
$sessionDir=Join-Path $runtimeRoot 'sessions';$tmpDir=Join-Path $runtimeRoot 'tmp';New-Item -ItemType Directory -Force -Path $sessionDir,$tmpDir | Out-Null
$phpIni="extension_dir=`"$($phpRoot.Replace('\','/'))/ext`"`nextension=php_pdo_mysql.dll`ndate.timezone=UTC`ndisplay_errors=Off`nlog_errors=On`nerror_log=`"$($runtimeRoot.Replace('\','/'))/php-error.log`"`nsession.save_path=`"$($sessionDir.Replace('\','/'))`"`nsys_temp_dir=`"$($tmpDir.Replace('\','/'))`"`nupload_tmp_dir=`"$($tmpDir.Replace('\','/'))`"`ncgi.fix_pathinfo=1`nexpose_php=Off`nzend_extension=opcache`nopcache.enable=1`nopcache.enable_cli=0`nopcache.memory_consumption=64`nopcache.max_accelerated_files=4000`nopcache.validate_timestamps=1`nopcache.revalidate_freq=2`nrealpath_cache_size=4096K`nrealpath_cache_ttl=600`n"
[IO.File]::WriteAllText((Join-Path $phpRoot 'php.ini'),$phpIni,[Text.UTF8Encoding]::new($false))
$dataRoot=Join-Path $runtimeRoot 'mysql-data'
$storage=Join-Path $projectRoot 'storage'
New-Item -ItemType Directory -Force -Path $storage | Out-Null
$dbConfig=Join-Path $storage 'db.local.php'
$fresh=-not(Test-Path -LiteralPath (Join-Path $dataRoot 'mysql'))
$mysqld=Join-Path $mysqlRoot 'bin/mysqld.exe'
if($fresh){
    New-Item -ItemType Directory -Force -Path $dataRoot | Out-Null
    & $mysqld --initialize-insecure "--basedir=$mysqlRoot" "--datadir=$dataRoot" 2> (Join-Path $runtimeRoot 'mysql-initialize.log')
    if($LASTEXITCODE -ne 0){throw 'MySQL initialization failed. See work/runtime/mysql-initialize.log.'}
}
$iniPath=Join-Path $runtimeRoot 'mysql-local.ini'
$ini="[mysqld]`nbasedir=`"$($mysqlRoot.Replace('\','/'))`"`ndatadir=`"$($dataRoot.Replace('\','/'))`"`nport=$DatabasePort`nbind-address=127.0.0.1`nmysqlx=0`n# price_bars_1m triggers are created by the app account; binary log stays on for point-in-time recovery`nlog_bin_trust_function_creators=1`n# Sized for a class-wide demo (2026-12-05): the whole live schema (~0.6 GB) stays in memory, and the default 151`n# connections were once exhausted by a load test while the site was serving`ninnodb_buffer_pool_size=1G`nmax_connections=300`nlog-error=`"$($runtimeRoot.Replace('\','/'))/mysql-server.log`"`n"
[IO.File]::WriteAllText($iniPath,$ini,[Text.UTF8Encoding]::new($false))
$running=Get-Process mysqld -ErrorAction SilentlyContinue | Where-Object {$_.Path -eq $mysqld}
$service=Get-Service MarketSimMySQL -ErrorAction SilentlyContinue
if(-not $running -and $service){Start-Service MarketSimMySQL;$running=$true}
if(-not $running){
    $probe=[Net.Sockets.TcpListener]::new([Net.IPAddress]::Loopback,$DatabasePort)
    try{$probe.Start()}finally{$probe.Stop()}
    $running=Start-Process -FilePath $mysqld -ArgumentList ('--defaults-file="{0}"' -f $iniPath) -WindowStyle Hidden -RedirectStandardOutput (Join-Path $runtimeRoot 'mysql-daemon.out') -RedirectStandardError (Join-Path $runtimeRoot 'mysql-daemon.err') -PassThru
    $record=@{id=$running.Id;startedAt=$running.StartTime.ToUniversalTime().ToString('o');path=$mysqld}
    [IO.File]::WriteAllText((Join-Path $storage 'database-runtime.json'),($record|ConvertTo-Json),[Text.UTF8Encoding]::new($false))
}
$ready=$false
for($attempt=0;$attempt -lt 40;$attempt++){
    try{$tcp=[Net.Sockets.TcpClient]::new();$tcp.Connect('127.0.0.1',$DatabasePort);$tcp.Dispose();$ready=$true;break}catch{Start-Sleep -Milliseconds 300}
}
if(-not $ready){throw 'MySQL did not become ready. See work/runtime/mysql-server.log.'}
if($fresh){
    function New-LocalSecret { $bytes=New-Object byte[] 24;$rng=[Security.Cryptography.RandomNumberGenerator]::Create();$rng.GetBytes($bytes);$rng.Dispose();return (-join ($bytes|ForEach-Object {$_.ToString('x2')})) }
    $appSecret=New-LocalSecret;$rootSecret=New-LocalSecret
    $sql="CREATE DATABASE IF NOT EXISTS market_sim CHARACTER SET utf8mb4;`nCREATE DATABASE IF NOT EXISTS market_sim_test CHARACTER SET utf8mb4;`nCREATE USER 'market_app'@'127.0.0.1' IDENTIFIED BY '$appSecret';`nGRANT ALL ON market_sim.* TO 'market_app'@'127.0.0.1';`nGRANT ALL ON market_sim_test.* TO 'market_app'@'127.0.0.1';`nALTER USER 'root'@'localhost' IDENTIFIED BY '$rootSecret';`n"
    $sqlPath=Join-Path $runtimeRoot 'mysql-bootstrap.sql'
    [IO.File]::WriteAllText($sqlPath,$sql,[Text.UTF8Encoding]::new($false))
    $mysql=Join-Path $mysqlRoot 'bin/mysql.exe'
    $initProcess=Start-Process -FilePath $mysql -ArgumentList @('--protocol=TCP','--host=127.0.0.1',"--port=$DatabasePort",'--user=root') -WindowStyle Hidden -RedirectStandardInput $sqlPath -RedirectStandardOutput (Join-Path $runtimeRoot 'mysql-bootstrap.out') -RedirectStandardError (Join-Path $runtimeRoot 'mysql-bootstrap.err') -Wait -PassThru
    if($initProcess.ExitCode -ne 0){throw 'MySQL account bootstrap failed. See work/runtime/mysql-bootstrap.err.'}
    Remove-Item -LiteralPath $sqlPath
    [IO.File]::WriteAllText((Join-Path $runtimeRoot 'mysql-root.json'),(@{password=$rootSecret;port=$DatabasePort}|ConvertTo-Json),[Text.UTF8Encoding]::new($false))
    foreach($dbName in @('market_sim','market_sim_test')){
        $config="<?php return ['host'=>'127.0.0.1','port'=>$DatabasePort,'database'=>'$dbName','user'=>'market_app','password'=>'$appSecret'];`n"
        $filename=if($dbName -eq 'market_sim'){'db.local.php'}else{'db.test.php'}
        [IO.File]::WriteAllText((Join-Path $storage $filename),$config,[Text.UTF8Encoding]::new($false))
    }
}
if(-not(Test-Path -LiteralPath $dbConfig)){throw 'Existing MySQL data found but project database configuration is missing. Restore storage/db.local.php before continuing.'}
& (Join-Path $phpRoot 'php.exe') (Join-Path $projectRoot 'bin/setup.php')
if($LASTEXITCODE -ne 0){throw 'Application schema setup failed.'}
Write-Output "MySQL ready on 127.0.0.1:$DatabasePort. Credentials saved outside public/."
