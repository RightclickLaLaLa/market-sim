<?php
declare(strict_types=1);
// Offline comparison of the fair-value process: the model deployed on 2026-12-02 (v3 events every 30 s, uniform
// noise, 1%/tick pull to the day's reference) versus price model v4 (random news cadence, fundamental anchor plus
// fading sentiment; since 2026-12-04 news also moves the long-run value, and every company grows a little each tick).
// No database. Usage: php bin/price-model-sim.php [days=10] [seed=7] [models=deployed,v4]
require dirname(__DIR__).'/src/bootstrap.php';
use MarketSim\MarketRules;
use MarketSim\PriceModel;
use MarketSim\TemplateEventProvider;
use Random\Randomizer;
use Random\Engine\Mt19937;
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$days=(int)($argv[1]??10);$seed=(int)($argv[2]??7);
$market=require dirname(__DIR__).'/config/market.php';
$symbols=array_keys($market['companies']);$start=array_map(fn($c)=>$c['initial_price_cents'],$market['companies']);
$ticksPerDay=86400/MarketRules::TICK_SECONDS;

/** The v3 generator (before this change): 30 s cadence, uniform strength. */
function oldEvent(Randomizer $r,array $market): array {
    $pick=fn(array $a)=>$a[$r->getInt(0,count($a)-1)];
    $scope=$pick(['market','sector','sector','company','company']);$sent=$pick(['positive','positive','negative','negative','neutral']);
    $strength=$sent==='neutral'?'none':$pick(['low','medium','high']);
    [$lo,$hi]=match($strength){'none'=>[0,0],'low'=>[10,25],'medium'=>[26,60],'high'=>[61,100]};
    $bps=$r->getInt($lo,$hi)*($sent==='negative'?-1:1);
    return effects($scope,$bps,$r,$market)+['ticks'=>$r->getInt(3,8)];
}
function effects(string $scope,int $bps,Randomizer $r,array $market): array {
    $target=$scope==='sector'?array_keys($market['sectors'])[$r->getInt(0,4)]:($scope==='company'?array_keys($market['companies'])[$r->getInt(0,9)]:'all');
    $fx=[];foreach($market['companies'] as $s=>$c)if($scope==='market'||($scope==='sector'&&$c['sector']===$target)||$s===$target)$fx[$s]=$bps;
    if($scope==='company'&&$bps!==0)$fx[$market['rivals'][$target]['symbol']]=-(int)round($bps*0.5);
    return ['fx'=>$fx];
}
function run(string $model,int $days,int $seed,array $symbols,array $start,array $market,int $ticksPerDay): array {
    $r=new Randomizer(new Mt19937($seed));$provider=new TemplateEventProvider($market,new Randomizer(new Mt19937($seed+1)));
    $fair=$start;$state=[];foreach($symbols as $s)$state[$s]=['anchor'=>$start[$s],'transient'=>0.0,'fair'=>$start[$s]];
    $longRun=array_map('floatval',$start);$active=[];$hr=[];$nextEvent=0;$stats=[];$events=0;$titles=[];$recent=[];
    for($d=0;$d<$days;$d++){
        $ref=$fair;$hi=$fair;$lo=$fair;$touch=array_fill_keys($symbols,false);
        for($t=0;$t<$ticksPerDay;$t++){
            $tick=$d*$ticksPerDay+$t;
            if($tick>=$nextEvent){
                if($model==='deployed'){$e=oldEvent($r,$market);$nextEvent=$tick+6;}
                else{$ev=$provider->generate(new DateTimeImmutable('@'.($tick*5)),null,null,$recent);$recent=array_slice(array_merge([$ev['template_id']],$recent),0,12);$titles[$ev['title']]=true;
                    $e=['fx'=>array_column($ev['effects'],'impact_bps','symbol'),'ticks'=>$ev['duration_ticks']];$nextEvent=$tick+intdiv(MarketRules::nextEventGap($r),5);}
                $events++;$e['until']=$tick+$e['ticks'];$active[]=$e;
            }
            $active=array_values(array_filter($active,fn($e)=>$e['until']>$tick));
            $shocks=$model==='v4'?PriceModel::shocks($r,$symbols):[];$trendShocks=$model==='v4'?PriceModel::trendShocks($r,$symbols):[];$m=$r->getInt(-20,20);
            foreach($symbols as $s){
                $imp=0;foreach($active as $e)$imp+=$e['fx'][$s]??0;$imp=max(-180,min(180,$imp));
                [$bl,$bh]=MarketRules::band($ref[$s]);
                if($model==='deployed'){
                    $rev=intdiv(($ref[$s]-$fair[$s])*10000,$ref[$s]*100);
                    $fair[$s]=max($bl,min($bh,MarketRules::priceAfter($fair[$s],$imp+$m+$r->getInt(-60,60)+$rev)));
                }else{$longRun[$s]*=PriceModel::growth();$state[$s]['anchor']*=PriceModel::growth();$state[$s]=PriceModel::step($state[$s],$imp,$shocks[$s],$longRun[$s],['low'=>$bl,'high'=>$bh],$trendShocks[$s]);$fair[$s]=$state[$s]['fair'];$longRun[$s]=$state[$s]['long_run'];}
                $hk=$s.intdiv($tick,720);$hr[$hk]=[min($hr[$hk][0]??PHP_INT_MAX,$fair[$s]),max($hr[$hk][1]??0,$fair[$s])];$hi[$s]=max($hi[$s],$fair[$s]);$lo[$s]=min($lo[$s],$fair[$s]);if($fair[$s]<=$bl||$fair[$s]>=$bh)$touch[$s]=true;
            }
        }
        foreach($symbols as $s)$stats[]=['range'=>($hi[$s]-$lo[$s])/$ref[$s]*100,'ret'=>($fair[$s]/$ref[$s]-1)*100,'touch'=>$touch[$s]];
    }
    $rets=array_column($stats,'ret');$mean=array_sum($rets)/count($rets);
    $final=array_map(fn($s)=>$fair[$s]/$start[$s],$symbols);sort($final);
    return ['model'=>$model,'events_per_hour'=>round($events/($days*24),1),'distinct_titles'=>count($titles),'avg_hourly_range_pct'=>round(array_sum(array_map(fn($x)=>($x[1]-$x[0])*100/$x[0],$hr))/count($hr),1),'avg_daily_range_pct'=>round(array_sum(array_column($stats,'range'))/count($stats),1),
        'daily_return_sd_pct'=>round(sqrt(array_sum(array_map(fn($x)=>($x-$mean)**2,$rets))/count($rets)),2),
        'days_touching_limit_pct'=>round(100*count(array_filter($stats,fn($x)=>$x['touch']))/count($stats)),
        "price_vs_start_after_{$days}d"=>'min '.round($final[0],2).'x / median '.round($final[4],2).'x / max '.round($final[9],2).'x'];
}
foreach(explode(',',$argv[3]??'deployed,v4') as $model)echo json_encode(run($model,$days,$seed,$symbols,$start,$market,$ticksPerDay),JSON_UNESCAPED_UNICODE),"\n";
