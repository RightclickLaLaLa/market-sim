<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/game-bootstrap.php';
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$once=in_array('--once',$argv,true);$game=gameService();
// After a run of consecutive failures (e.g. MySQL restarted and this connection is dead), exit non-zero
// so the MarketSimWorker scheduled task starts a fresh process with a new connection.
$failures=0;$maxFailures=15;
do{
    try{$game->tick(utcNow());$failures=0;}
    catch(Throwable $e){
        fwrite(STDERR,gmdate('c').' '.$e."\n");if($once)exit(1);
        if(++$failures>=$maxFailures){fwrite(STDERR,gmdate('c')." exiting after $failures consecutive failures; supervisor will restart\n");exit(1);}
    }
    if(!$once)sleep(1);
}while(!$once);
