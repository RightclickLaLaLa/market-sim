param([switch]$Database)
$ErrorActionPreference = 'Stop'
# Installed mode: stop Apache and the worker; -Database also stops MySQL. They start again at next boot
# (or via scripts/start.ps1). The worker task is disabled so its every-minute trigger does not revive it.
if (Get-Service MarketSimApache -ErrorAction SilentlyContinue) {
    Disable-ScheduledTask -TaskName MarketSimWorker | Out-Null
    Get-CimInstance Win32_Process -Filter "Name='php.exe'" | Where-Object { $_.CommandLine -like '*market-worker.php*' } | ForEach-Object { Stop-Process -Id $_.ProcessId -Force; Write-Output "Stopped worker $($_.ProcessId)." }
    Stop-Service MarketSimApache; Write-Output 'Stopped MarketSimApache.'
    if ($Database) { Stop-Service MarketSimMySQL; Write-Output 'Stopped MarketSimMySQL gracefully.' }
    return
}
$projectRoot=Split-Path -Parent $PSScriptRoot
$runtimeFile = Join-Path (Split-Path -Parent $PSScriptRoot) 'storage/runtime.json'
if (Test-Path -LiteralPath $runtimeFile) {
$runtime = Get-Content -LiteralPath $runtimeFile -Raw | ConvertFrom-Json
foreach ($record in $runtime.processes) {
    $runningProcess = Get-Process -Id $record.id -ErrorAction SilentlyContinue
    if ($runningProcess -and $runningProcess.Path -eq $runtime.php -and $runningProcess.StartTime.ToUniversalTime().ToString('o') -eq $record.startedAt) {
        Stop-Process -Id $runningProcess.Id
        Write-Output "Stopped project PHP process $($record.id)."
    }
}
Remove-Item -LiteralPath $runtimeFile
} else { Write-Output 'No recorded project PHP processes.' }
if($Database){
    $dbRuntime=Join-Path $projectRoot 'storage/database-runtime.json'
    if(Test-Path -LiteralPath $dbRuntime){
        $record=Get-Content -LiteralPath $dbRuntime -Raw | ConvertFrom-Json
        $dbProcess=Get-Process -Id $record.id -ErrorAction SilentlyContinue
        if($dbProcess -and $dbProcess.Path -eq $record.path -and $dbProcess.StartTime.ToUniversalTime().ToString('o') -eq $record.startedAt){
            $runtimeRoot=[IO.Path]::GetFullPath((Join-Path $projectRoot '../../work/runtime'))
            $rootCredentials=Get-Content -LiteralPath (Join-Path $runtimeRoot 'mysql-root.json') -Raw | ConvertFrom-Json
            $clientConfig=Join-Path $runtimeRoot 'mysql-shutdown.ini'
            $text="[client]`nuser=root`npassword=$($rootCredentials.password)`nhost=127.0.0.1`nport=$($rootCredentials.port)`nprotocol=TCP`n"
            [IO.File]::WriteAllText($clientConfig,$text,[Text.UTF8Encoding]::new($false))
            try{
                $mysqladmin=Join-Path (Split-Path -Parent $record.path) 'mysqladmin.exe'
                & $mysqladmin "--defaults-extra-file=$clientConfig" shutdown
                if($LASTEXITCODE -ne 0){throw 'Graceful MySQL shutdown failed.'}
                $dbProcess.WaitForExit(10000) | Out-Null
                Write-Output 'Stopped this project MySQL gracefully.'
            }finally{Remove-Item -LiteralPath $clientConfig}
        }
        Remove-Item -LiteralPath $dbRuntime
    }
}
