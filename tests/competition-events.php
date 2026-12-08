<?php
declare(strict_types=1);
require_once __DIR__.'/common.php';
use MarketSim\TemplateEventProvider;
use Random\Randomizer;
use Random\Engine\Mt19937;
$market=marketConfig();
ok(count($market['companies'])===10,'ten fictional companies');
ok(count($market['sectors'])===5,'five sectors');
ok($market['rivals']===[],'rival mechanism disabled');
foreach($market['companies'] as $symbol=>$company){
    ok($company['initial_price_cents']>=100,'opening price '.$symbol);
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
    ok(count($direct)===match($scope){'market'=>10,'sector'=>$event['target_id']==='finance'?1:2,'company'=>1},'direct scope count');
    ok(array_column($effects,'symbol')===$event['affected_symbols'],'complete affected union');
    ok(count($effects)===count($direct),'direct effects only (no rival spillover)');
    foreach($effects as $effect){
        ok($effect['kind']==='direct','direct kind only');
        ok(in_array($effect['symbol'],$direct,true),'direct symbol trace');
        ok($effect['impact_bps']===$event['impact_bps'],'direct impact preserved');
    }
    if($scope==='company')$seen[$event['target_id']]=true;
}
ok(count($seen)===9&&!isset($seen[MarketSim\CompanyProfiles::ETF_SYMBOL]),'nine companies reachable, the ETF has no news of its own');
echo "PASS $checks competition checks\n";
