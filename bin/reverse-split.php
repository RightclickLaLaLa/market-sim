<?php
declare(strict_types=1);
// Reverse split, e.g.  php bin/reverse-split.php SUN=20 CHIP=5            (rehearsal: runs and rolls back)
//                      php bin/reverse-split.php SUN=20 CHIP=5 --apply    (commits each symbol in its own transaction)
// See src/CorporateActions.php. Prints each symbol's summary and the integrity audit afterwards.
require dirname(__DIR__).'/src/game-bootstrap.php';
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$apply=in_array('--apply',$argv,true);$plan=[];
foreach(array_slice($argv,1) as $arg){
    if($arg==='--apply')continue;
    if(!preg_match('/^([A-Z][A-Z0-9]{0,7})=(\d+)$/D',$arg,$m)){fwrite(STDERR,"usage: reverse-split.php SYMBOL=RATIO ... [--apply]\n");exit(2);}
    $plan[$m[1]]=(int)$m[2];
}
if(!$plan){fwrite(STDERR,"usage: reverse-split.php SYMBOL=RATIO ... [--apply]\n");exit(2);}
$db=gameDb();
foreach($plan as $symbol=>$ratio){
    $t=microtime(true);
    $s=MarketSim\CorporateActions::reverseSplit($db,$symbol,$ratio,marketNow($db),$apply);
    $s['seconds']=round(microtime(true)-$t,2);
    unset($s["entries"]);echo json_encode($s,JSON_UNESCAPED_UNICODE),"\n";
    if($s['value_check']){fwrite(STDERR,"value check failed for $symbol\n");exit(1);}
}
$bad=array_filter(MarketSim\IntegrityAudit::run($db));
echo $apply?'applied':'rehearsal (rolled back)',"; integrity audit: ",$bad?json_encode($bad):'clean',"\n";
exit($bad?1:0);
