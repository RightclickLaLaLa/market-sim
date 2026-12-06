<?php
declare(strict_types=1);
// The worker reconnects after its MySQL connection is killed: the heartbeat resumes within a few seconds instead of
// stalling until the 15-failure limit restarts the process. Runs bin/market-worker.php against the test database.
require dirname(__DIR__).'/src/game-bootstrap.php';
$config=require getenv('MARKET_DB_CONFIG');
if($config['database']!=='market_sim_test')throw new RuntimeException('Only market_sim_test is permitted.');
$db=gameDb();$checks=0;
function ok(bool $condition,string $label):void{global $checks;if(!$condition)throw new RuntimeException('FAIL: '.$label);$checks++;}
$heartbeat=fn()=>(string)$db->query('SELECT COALESCE(worker_heartbeat_at,"") FROM competitions WHERE id=1')->fetchColumn();
$workerConnections=fn()=>array_map('intval',$db->query("SELECT id FROM information_schema.processlist WHERE user='".$config['user']."' AND db='market_sim_test' AND id<>CONNECTION_ID()")->fetchAll(PDO::FETCH_COLUMN));
$waitFor=function(callable $condition,float $seconds):bool{$end=microtime(true)+$seconds;while(microtime(true)<$end){if($condition())return true;usleep(200000);}return false;};

$err=tempnam(sys_get_temp_dir(),'worker');
$proc=proc_open([PHP_BINARY,dirname(__DIR__).'/bin/market-worker.php'],[0=>['pipe','r'],1=>['file','nul','w'],2=>['file',$err,'w']],$pipes,null,['MARKET_DB_CONFIG'=>getenv('MARKET_DB_CONFIG')]+getenv());
try{
    $start=$heartbeat();
    ok($waitFor(fn()=>$heartbeat()!==$start&&count($workerConnections())===1,10),'worker is running and has one connection');
    [$old]=$workerConnections();
    $db->exec("KILL $old");$killedAt=microtime(true);$beat=$heartbeat();
    ok($waitFor(fn()=>$heartbeat()!==$beat,8),'heartbeat resumes after the connection is killed');
    $recovery=microtime(true)-$killedAt;
    ok($recovery<5,'recovered in '.round($recovery,1).' s (the old worker needed 15 failures)');
    ok(($c=$workerConnections())&&$c[0]!==$old,'the worker uses a new connection');
    ok(proc_get_status($proc)['running'],'the worker process kept running');
}finally{
    proc_terminate($proc);proc_close($proc);
    $log=(string)file_get_contents($err);@unlink($err);
}
ok(substr_count($log,'PDOException')<=2,'at most a couple of failed ticks were logged');
echo "PASS: $checks worker reconnect assertions (recovered in ".round($recovery,1)." s)\n";
