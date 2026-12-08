<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/game-bootstrap.php';
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$once=in_array('--once',$argv,true);$db=gameDb();$game=gameService($db);$equity=new MarketSim\EquityHistory($db);
// After a failed tick the connection is discarded and a new one opened for the next tick (2026-12-06). A connection
// lost in the middle of a transaction ("MySQL server has gone away") leaves PDO believing the transaction is still
// open, so reusing it failed every following tick until the failure limit restarted the process (about 15 s).
// If MySQL stays unreachable, exit non-zero after a run of failures so the MarketSimWorker task restarts us.
$failures=0;$maxFailures=15;
do{
    // Ticks run on market time (MarketClock), which an administrator can speed up.
    try{
        if($game===null){$db=gameDb();$game=gameService($db);$equity=new MarketSim\EquityHistory($db);}
        $game->tick(marketNow($db));if((new MarketSim\Rounds($db))->settle(utcNow()))MarketSim\GameService::publicChanged($db);$equity->sample(marketNow($db),utcNow());$failures=0;
    }
    catch(Throwable $e){
        fwrite(STDERR,gmdate('c').' '.$e."\n");if($once)exit(1);
        $game=null;
        if(++$failures>=$maxFailures){fwrite(STDERR,gmdate('c')." exiting after $failures consecutive failures; supervisor will restart\n");exit(1);}
    }
    if(!$once)sleep(1);
}while(!$once);
