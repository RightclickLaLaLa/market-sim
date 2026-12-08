<?php
declare(strict_types=1);
require_once __DIR__.'/common.php';
use MarketSim\TemplateEventProvider;
use Random\Randomizer;
use Random\Engine\Mt19937;
$market=marketConfig();
ok(count($market['companies'])===10,'ten fictional companies');
ok(count($market['sectors'])===5,'five sectors');
foreach($market['companies'] as $symbol=>$company){
    ok($company['initial_price_cents']>=100,'opening price '.$symbol);
    $rival=$market['rivals'][$symbol];
    ok($market['rivals'][$rival['symbol']]['symbol']===$symbol,'bidirectional rival '.$symbol);
    ok($rival['ratio_bps']===5000,'half strength rival '.$symbol);
    ok($market['companies'][$rival['symbol']]['sector']===$company['sector'],'same sector rival '.$symbol);
}
$now=new DateTimeImmutable('2026-11-18T00:00:00Z');
$provider=new TemplateEventProvider($market,new Randomizer(new Mt19937(913)));
$copy=new TemplateEventProvider($market,new Randomizer(new Mt19937(913)));
$seen=[];
foreach(['market','sector','company'] as $scope)foreach(['positive','negative','neutral'] as $sentiment)for($i=0;$i<100;$i++){
    $event=$provider->generate($now,$scope,$sentiment);
    ok($event===$copy->generate($now,$scope,$sentiment),'seeded reproducibility');
    ok($event['rule_version']===4,'event rules version four');
    $direct=$event['direct_symbols'];$effects=$event['effects'];
    ok(count($direct)===match($scope){'market'=>10,'sector'=>2,'company'=>1},'direct scope count');
    ok(array_column($effects,'symbol')===$event['affected_symbols'],'complete affected union');
    $competitive=$scope==='company'&&$sentiment!=='neutral';
    ok(count($effects)===count($direct)+($competitive?1:0),'no inverse broad or neutral effect');
    foreach($effects as $effect){
        if($effect['kind']==='direct'){
            ok(in_array($effect['symbol'],$direct,true),'direct symbol trace');
            ok($effect['impact_bps']===$event['impact_bps'],'direct impact preserved');
        }else{
            $rival=$market['rivals'][$event['target_id']]['symbol'];
            ok($effect['kind']==='competitor'&&$effect['symbol']===$rival,'mapped competitor');
            ok($effect['impact_bps']===-(int)round($event['impact_bps']*0.5),'opposite half strength with symmetric rounding');
            ok($effect['impact_bps']*$event['impact_bps']<0,'opposite signed impact');
        }
    }
    if($scope==='company')$seen[$event['target_id']]=true;
}
ok(count($seen)===10,'all companies reachable');
echo "PASS $checks competition checks\n";
