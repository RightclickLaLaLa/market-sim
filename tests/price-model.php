<?php
declare(strict_types=1);
// Price model v4 and event rule v4 properties (no database).
require dirname(__DIR__).'/src/bootstrap.php';
use MarketSim\MarketRules;
use MarketSim\PriceModel;
use MarketSim\TemplateEventProvider;
use Random\Randomizer;
use Random\Engine\Mt19937;
$checks=0;
function pm(bool $ok,string $label): void {global $checks;if(!$ok)throw new RuntimeException('FAIL: '.$label);$checks++;}
$tick2=fn(array $s,float $trend)=>PriceModel::step($s,0,0.0,10000,['low'=>100,'high'=>PHP_INT_MAX],$trend);
$wide=['low'=>100,'high'=>PHP_INT_MAX];$tick=fn(array $s,int $i,float $e,int $l,array $b=['low'=>100,'high'=>PHP_INT_MAX])=>PriceModel::step($s,$i,$e,$l,$b);

// 1. Without news the transient settles around zero with the configured spread; the price stays in bounds.
$r=new Randomizer(new Mt19937(3));$s=['anchor'=>10000,'transient'=>0.0,'fair'=>10000];$xs=[];$maxMove=0;
for($i=0;$i<40000;$i++){$prev=$s['fair'];$s=$tick($s,0,PriceModel::shocks($r,['A'])['A'],10000);$xs[]=$s['transient'];$maxMove=max($maxMove,abs($s['fair']-$prev)*10000/$prev);}
$mean=array_sum($xs)/count($xs);$sd=sqrt(array_sum(array_map(fn($x)=>($x-$mean)**2,$xs))/count($xs));
pm(abs($sd-PriceModel::TRANSIENT_SD_BPS)<PriceModel::TRANSIENT_SD_BPS*0.25,"transient spread near target ($sd bps)");
pm(abs($mean)<PriceModel::TRANSIENT_SD_BPS*0.5,'transient centred on zero');
pm($maxMove<=MarketRules::RETURN_LIMIT_BPS+1,'per-tick move within the quote cap');
pm(abs($s['anchor']-10000)<0.01,'anchor does not wander without news');

// 2. A news impulse: part of it stays in the anchor, the overreaction fades.
$s=['anchor'=>10000,'transient'=>0.0,'fair'=>10000];$peak=0;
for($i=0;$i<5;$i++){$s=$tick($s,100,0.0,10000);$peak=max($peak,$s['fair']);}
$permanent=10000*(100*PriceModel::NEWS_SCALE_PCT/100*PriceModel::NEWS_PERMANENT_PCT/100*5)/10000;
pm(abs(($s['anchor']-10000)-$permanent)<=2,'permanent share moves the anchor');
pm($peak-10000>2*$permanent,'price overreacts beyond the permanent change');
for($i=0;$i<PriceModel::TRANSIENT_HALF_LIFE_TICKS*10;$i++)$s=$tick($s,0,0.0,10000);
pm(abs($s['fair']-$s['anchor'])<=2,'overreaction fades to the new anchor');
pm($s['fair']>10000+$permanent/2,'good news leaves the price higher');

// 3. The anchor drifts back to the long-run value with the configured half-life.
$s=['anchor'=>20000,'transient'=>0.0,'fair'=>20000];$days=PriceModel::LONG_RUN_HALF_LIFE_DAYS;
for($i=0;$i<$days*86400/MarketRules::TICK_SECONDS;$i++)$s=$tick($s,0,0.0,10000);
pm(abs($s['anchor']/10000-sqrt(2))<0.03,'log distance to the long-run value halves in one half-life');

// 4. The daily limit band always wins, and the stored transient matches what was published.
$s=['anchor'=>10000,'transient'=>0.0,'fair'=>10000];$band=MarketRules::band(10000);$b=['low'=>$band[0],'high'=>$band[1]];
for($i=0;$i<200;$i++)$s=$tick($s,180,50.0,10000,$b);
pm($s['fair']===$b['high'],'sustained good news stops at limit up');
pm(abs($s['anchor']*(1+$s['transient']/10000)-$s['fair'])<2,'transient consistent with the capped price');

// 4b. The multi-hour trend: stationary spread near TREND_SD_BPS, bounded, and it fades when shocks stop.
$r=new Randomizer(new Mt19937(4));$s=['anchor'=>10000,'transient'=>0.0,'trend'=>0.0,'fair'=>10000];$ts=[];
for($i=0;$i<200000;$i++){$s=$tick2($s,PriceModel::trendShocks($r,['A'])['A']);$ts[]=$s['trend'];}
$tsd=sqrt(array_sum(array_map(fn($x)=>$x*$x,$ts))/count($ts));
pm(abs($tsd-PriceModel::TREND_SD_BPS)<PriceModel::TREND_SD_BPS*0.3,"trend spread near target ($tsd bps)");
pm(abs($s['fair']/$s['anchor']-1-($s['trend']+$s['transient'])/10000)<0.001,'fair value includes the trend');
$s['trend']=500.0;for($i=0;$i<PriceModel::TREND_HALF_LIFE_TICKS;$i++)$s=$tick2($s,0.0);
pm(abs($s['trend']-250)<1,'trend halves in one half-life');

// 5. Event rules v4: weights, strength-matched headlines, no immediate repeats, random cadence.
$market=require dirname(__DIR__).'/config/market.php';$p=new TemplateEventProvider($market,new Randomizer(new Mt19937(9)));
$now=new DateTimeImmutable('2026-12-02T00:00:00Z');$n=6000;$count=['scope'=>[],'sentiment'=>[],'strength'=>[]];$recent=[];$repeats=0;
for($i=0;$i<$n;$i++){
    $e=$p->generate($now,null,null,$recent);
    foreach($count as $k=>$_)$count[$k][$e[$k]]=($count[$k][$e[$k]]??0)+1;
    pm($e['rule_version']===4&&!str_contains($e['title'],'{'),'v4 event with a resolved headline');
    pm($e['sentiment']==='neutral'?str_contains($e['template_id'],'.neutral.'):str_contains($e['template_id'],'.'.$e['strength'].'.'),'headline chosen for its strength');
    if(in_array($e['template_id'],$recent,true))$repeats++;
    pm(!in_array($e['template_id'],array_slice($recent,0,4),true),'no headline repeats within the last 4 events');
    $recent=array_slice(array_merge([$e['template_id']],$recent),0,12);
}
$share=fn(string $k,string $v)=>($count[$k][$v]??0)/$n;
pm(abs($share('scope','company')-0.5)<0.03&&abs($share('scope','market')-0.15)<0.03,'scope weights 15/35/50');
pm(abs($share('sentiment','neutral')-0.1)<0.02,'neutral news about 10%');
pm(abs(($count['strength']['high']??0)/($n-($count['sentiment']['neutral']??0))-0.1)<0.02,'high-strength news about 10%');
pm($repeats<$n*0.02,'headline repeats within 12 events are rare');
$gaps=[];$g=new Randomizer(new Mt19937(5));for($i=0;$i<5000;$i++)$gaps[]=MarketRules::nextEventGap($g);
pm(min($gaps)>=MarketRules::EVENT_MIN_SECONDS&&max($gaps)<=MarketRules::EVENT_MAX_SECONDS,'event gaps clamped');
pm(abs(array_sum($gaps)/count($gaps)-MarketRules::EVENT_SECONDS)<MarketRules::EVENT_SECONDS*0.15,'event gaps average near the mean');
// 6. Long-run value (2026-12-04): news moves it by the permanent share, so the pull never undoes news.
$s=['anchor'=>10000,'transient'=>0.0,'trend'=>0.0,'fair'=>10000];$lr=10000.0;
for($i=0;$i<5;$i++){$s=PriceModel::step($s,100,0.0,$lr,$wide);$lr=$s['long_run'];}
pm(abs($lr-$s['anchor'])<0.5&&$lr>10000+$permanent/2,'good news raises the long-run value with the anchor');
for($i=0;$i<PriceModel::LONG_RUN_HALF_LIFE_DAYS*86400/MarketRules::TICK_SECONDS;$i++){$s=PriceModel::step($s,0,0.0,$lr,$wide);$lr=$s['long_run'];}
pm($s['anchor']>10000+$permanent/2,'the pull keeps the news days later');
pm(PriceModel::step($s,0,0.0,$lr,$wide)['long_run']===$lr,'no news leaves the long-run value unchanged');
pm(abs(PriceModel::growth()**(86400/MarketRules::TICK_SECONDS)-(1+PriceModel::GROWTH_BPS_PER_DAY/10000))<1e-9,'growth per tick compounds to the daily rate');

// 7. TWSE tick sizes (升降單位) and a limit band on the tick grid.
foreach([[999,1],[1000,5],[4995,5],[5000,10],[9990,10],[10000,50],[49950,50],[50000,100],[99900,100],[100000,500]] as [$p,$t])pm(MarketRules::tick($p)===$t,"tick at $p is $t");
pm(MarketRules::floorTick(12524)===12500&&MarketRules::ceilTick(12501)===12550&&MarketRules::roundTick(12524)===12500&&MarketRules::roundTick(12525)===12550,'floor, ceil and round to the grid');
pm(MarketRules::ceilTick(4998)===5000&&MarketRules::tickUp(4995)===5000&&MarketRules::tickDown(5000)===4995&&MarketRules::tickDown(10000)===9990,'rounding across a tick boundary stays on the grid');
for($ref=100;$ref<=200000;$ref+=137){[$lo,$hi]=MarketRules::band($ref);
    if(!MarketRules::onTick($lo)||!MarketRules::onTick($hi)||$hi>$ref*1.1||($lo>100&&$lo<$ref*0.9)||MarketRules::tickUp($hi)<=$ref*1.1||($lo>100&&MarketRules::tickDown($lo)>=$ref*0.9)){pm(false,"band of $ref on the grid and as wide as allowed");}}
pm(true,'limit band on the tick grid for references 1.00 to 2000.00');
echo "PASS: $checks price model and event rule assertions\n";
