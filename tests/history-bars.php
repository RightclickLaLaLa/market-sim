<?php
declare(strict_types=1);
// Read-only: proves HistoryService returns identical JSON (bars, gaps and volume) from the summary tables
// (price_bars_1m, price_bars_1h, fill_volume_1m) and from raw quotes and fills, and that every stored summary
// equals a fresh recomputation. Usage: php tests/history-bars.php [cases=300] [seed]
require dirname(__DIR__).'/src/game-bootstrap.php';
$db=gameDb();$cases=(int)($argv[1]??300);mt_srand((int)($argv[2]??20261202));
$audit=MarketSim\HistoryBars::audit($db);
if($audit!==0){fwrite(STDERR,"price_bars_1m differs from prices in $audit rows\n");exit(1);}
foreach(['price_bars_1h'=>MarketSim\HistoryBars::auditHours($db),'fill_volume_1m'=>MarketSim\HistoryBars::auditVolume($db)] as $table=>$n)
    if($n!==0){fwrite(STDERR,"$table differs from a fresh recomputation in $n rows\n");exit(1);}
$symbols=$db->query('SELECT symbol FROM companies ORDER BY symbol')->fetchAll(PDO::FETCH_COLUMN);
$fast=new MarketSim\HistoryService($db);$slow=new MarketSim\HistoryService($db,false);
$now=utcNow();$compared=0;$skipped=0;$tFast=0.0;$tSlow=0.0;
$iso=fn(int $ts,int $micro=0)=>gmdate('Y-m-d\TH:i:s',$ts).($micro?sprintf('.%06d',$micro):'').'Z';
for($i=0;$i<$cases;$i++){
    $symbol=$symbols[mt_rand(0,count($symbols)-1)];
    $span=$db->prepare('SELECT MIN(b.slot_at),MAX(b.slot_at) FROM market_batches b JOIN prices p ON p.batch_id=b.id AND p.symbol=? WHERE b.competition_id=1');
    $span->execute([$symbol]);[$lo,$hi]=$span->fetch(PDO::FETCH_NUM);if(!$lo)continue;
    $lo=strtotime($lo.' UTC');$hi=strtotime($hi.' UTC');
    $interval=['auto','60','300','900','3600','86400'][mt_rand(0,5)];
    if($i%10===0)$input=['range'=>'all'];
    else{
        // Ragged bounds (odd seconds, microseconds, outside available data) exercise the partial-minute edges.
        $a=mt_rand($lo-600,$hi+60);$b=mt_rand($a,min($hi+600,$a+mt_rand(60,86400*3)));
        $input=['from'=>$iso($a,mt_rand(0,3)?0:mt_rand(1,999999)),'to'=>$iso($b,mt_rand(0,3)?0:mt_rand(1,999999))];
    }
    $input+=['symbol'=>$symbol,'interval'=>$interval];
    $run=function(MarketSim\HistoryService $h)use($input,$now){try{$s=hrtime(true);$r=$h->query($input,$now);return [$r,(hrtime(true)-$s)/1e6];}catch(Throwable $e){return [get_class($e).':'.$e->getMessage(),0.0];}};
    // One REPEATABLE READ snapshot per pair: the live worker may add quotes between the two calls.
    $db->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');[$a,$ta]=$run($fast);[$b,$tb]=$run($slow);$db->commit();
    if(is_string($a)||is_string($b)){if($a!==$b){fwrite(STDERR,"case $i error mismatch: ".json_encode($input)."\n".json_encode($a)."\n".json_encode($b)."\n");exit(1);}$skipped++;continue;}
    if($a!==$b){
        fwrite(STDERR,"case $i mismatch: ".json_encode($input)."\n");
        foreach($a as $k=>$v){
            if($v===$b[$k])continue;
            if(!is_array($v)){fwrite(STDERR," $k: ".json_encode($v).' vs '.json_encode($b[$k])."\n");continue;}
            foreach($v as $j=>$x)if(($b[$k][$j]??null)!==$x){fwrite(STDERR," {$k}[$j] bars: ".json_encode($x)."\n {$k}[$j] quotes: ".json_encode($b[$k][$j]??null)."\n");break;}
            if(count($v)!==count($b[$k]))fwrite(STDERR," $k count ".count($v).' vs '.count($b[$k])."\n");
        }
        exit(1);
    }
    $compared++;$tFast+=$ta;$tSlow+=$tb;
}
printf("history-bars: audit 0 diff; %d queries identical (%d rejected identically); total %.0f ms via bars vs %.0f ms via raw quotes\n",$compared,$skipped,$tFast,$tSlow);
