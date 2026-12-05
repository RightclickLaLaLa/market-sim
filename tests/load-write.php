<?php
declare(strict_types=1);
// Write-load test against the isolated test DB: N player processes each poll the lite snapshot once a second (as
// game.js does, through the shared public snapshot) and send a small market order every 3 s, while one worker
// process ticks the market. Reports snapshot, order and tick latency.
//   php tests/load-write.php setup N            register players lt0..lt(N-1) (up to 500; the leaderboard ranks them all)
//   php tests/load-write.php run N SECONDS [--uncached]
// Every process holds one MySQL connection, and the test database shares its server with the live site: N is capped
// and the run refuses to start unless the server keeps ample free connections (a 150-process run once filled
// max_connections and the live site turned requests away, 2026-12-05).
require dirname(__DIR__).'/src/game-bootstrap.php';
const MAX_PLAYERS=40;
const SPARE_CONNECTIONS=60;
$db=gameDb();
if(!str_ends_with((string)$db->query('SELECT DATABASE()')->fetchColumn(),'_test'))exit("Isolated test DB only (set MARKET_DB_CONFIG).\n");
$mode=$argv[1]??'';
function pct(array $a,float $p): float {if(!$a)return 0;sort($a);return round($a[min(count($a)-1,(int)floor($p*count($a)))],1);}
if($mode==='setup'){
    $n=min(500,(int)($argv[2]??0));$g=gameService($db);$now=utcNow();$q=$db->prepare('SELECT 1 FROM users WHERE username=?');
    for($i=0;$i<$n;$i++){$q->execute(["lt$i"]);if(!$q->fetch())$g->register("lt$i","lt$i",'loadtest-password-1',$now);}
    echo 'players ',$db->query("SELECT COUNT(*) FROM users WHERE username LIKE 'lt%'")->fetchColumn(),"\n";exit;
}
if($mode==='player'){
    [, , $i,$until,$cached]=$argv;$until=(float)$until;$cached=$cached==='1';$g=gameService($db);
    $q=$db->prepare('SELECT id FROM users WHERE username=?');$q->execute(["lt$i"]);$uid=(int)$q->fetchColumn();
    $snap=[];$ord=[];$err=[];$nextOrder=microtime(true)+mt_rand(0,3000)/1000;$k=0;$s=null;
    while(microtime(true)<$until){
        $t=microtime(true);
        try{$s=$g->snapshot($uid,utcNow(),true,$cached);$snap[]=(microtime(true)-$t)*1000;}catch(Throwable $e){$err[]='snapshot '.substr($e->getMessage(),0,60);}
        if($s&&microtime(true)>=$nextOrder){
            $c=$s['companies'][mt_rand(0,count($s['companies'])-1)];$sell=$c['available_quantity']>0&&mt_rand(0,1);$o=microtime(true);
            try{$g->order($uid,['symbol'=>$c['symbol'],'side'=>$sell?'sell':'buy','quantity'=>mt_rand(1,3),'order_type'=>'market','idempotency_key'=>"lt-$i-".(++$k).'-'.bin2hex(random_bytes(3))],utcNow());}
            catch(MarketSim\GameError $e){$err[]='order '.$e->tag;}catch(Throwable $e){$err[]='order '.substr($e->getMessage(),0,60);}
            $ord[]=(microtime(true)-$o)*1000;$nextOrder=microtime(true)+3;
        }
        $rest=1-(microtime(true)-$t);if($rest>0)usleep((int)($rest*1e6));
    }
    echo json_encode(['snap'=>$snap,'ord'=>$ord,'err'=>$err]),"\n";exit;
}
if($mode==='worker'){
    $until=(float)$argv[2];$g=gameService($db);$ticks=[];$errs=0;$latest=fn()=>(int)$db->query('SELECT MAX(id) FROM market_batches')->fetchColumn();
    while(microtime(true)<$until){
        $before=$latest();$t=microtime(true);
        try{$g->tick(utcNow());}catch(Throwable $e){$errs++;fwrite(STDERR,$e->getMessage()."\n");}
        $ms=(microtime(true)-$t)*1000;if($latest()!==$before)$ticks[]=$ms;
        usleep(200000);
    }
    echo json_encode(['ticks'=>$ticks,'errs'=>$errs]),"\n";exit;
}
if($mode!=='run')exit("usage: php tests/load-write.php setup N | run N SECONDS [--uncached]\n");
$n=(int)($argv[2]??0);$secs=(int)($argv[3]??20);$cached=!in_array('--uncached',$argv,true);
if($n<1||$n>MAX_PLAYERS)exit('N must be 1..'.MAX_PLAYERS." (each player is a MySQL connection).\n");
$max=(int)$db->query("SHOW VARIABLES LIKE 'max_connections'")->fetch(PDO::FETCH_NUM)[1];$used=(int)$db->query("SHOW GLOBAL STATUS LIKE 'Threads_connected'")->fetch(PDO::FETCH_NUM)[1];
if($max-$used-($n+1)<SPARE_CONNECTIONS)exit("Refusing: $used of $max connections in use; $n players would leave fewer than ".SPARE_CONNECTIONS." for the live site.\n");
$players=(int)$db->query("SELECT COUNT(*) FROM users WHERE username REGEXP '^lt[0-9]+$'")->fetchColumn();
if($players<$n)exit("Only $players load-test players; run setup $n first.\n");
$db=null;
$until=microtime(true)+$secs+2;$procs=[];$pipes=[];$tmp=sys_get_temp_dir();
// Child stderr goes to files: a full stderr pipe would block a child and hang the run.
$spawn=function(string $k,array $args)use(&$procs,&$pipes,$tmp){$procs[$k]=proc_open([PHP_BINARY,__FILE__,...$args],[1=>['pipe','w'],2=>['file',"$tmp/load-write-$k.err",'w']],$p);$pipes[$k]=$p;};
$spawn('w',['worker',(string)$until]);
for($i=0;$i<$n;$i++)$spawn((string)$i,['player',(string)$i,(string)$until,$cached?'1':'0']);
$snap=[];$ord=[];$err=[];$w=null;
foreach($procs as $k=>$proc){
    $out=json_decode(trim((string)stream_get_contents($pipes[$k][1])),true);proc_close($proc);
    $e=trim((string)@file_get_contents("$tmp/load-write-$k.err"));@unlink("$tmp/load-write-$k.err");if($e!=='')$err[]="$k: ".substr($e,0,160);
    if(!$out)continue;if($k==='w'){$w=$out;continue;}
    array_push($snap,...$out['snap']);array_push($ord,...$out['ord']);array_push($err,...$out['err']);
}
$ticks=$w['ticks']??[];
printf("players %d, %d s, %s snapshot\nsnapshot n=%d p50=%.1f p95=%.1f max=%.1f ms (%.0f/s)\norder    n=%d p50=%.1f p95=%.1f max=%.1f ms\nticks    n=%d p50=%.1f p95=%.1f max=%.1f ms, worker errors %d\nerrors   %d %s\n",
    $n,$secs,$cached?'shared':'uncached',count($snap),pct($snap,.5),pct($snap,.95),$snap?max($snap):0,count($snap)/$secs,count($ord),pct($ord,.5),pct($ord,.95),$ord?max($ord):0,
    count($ticks),pct($ticks,.5),pct($ticks,.95),$ticks?max($ticks):0,$w['errs']??-1,count($err),json_encode(array_slice(array_count_values($err),0,5),JSON_UNESCAPED_UNICODE));
