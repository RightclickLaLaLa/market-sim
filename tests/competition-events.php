<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/bootstrap.php';
use MarketSim\TemplateEventProvider;
use Random\Randomizer;
use Random\Engine\Mt19937;
$market=require dirname(__DIR__).'/config/market.php';
$checks=0;
function competitionCheck(bool $condition,string $message): void {
    global $checks;
    if(!$condition)throw new RuntimeException('FAIL: '.$message);
    $checks++;
}
competitionCheck(count($market['companies'])===10,'ten fictional companies');
competitionCheck(count($market['sectors'])===5,'five sectors');
foreach($market['companies'] as $symbol=>$company){
    competitionCheck($company['initial_price_cents']>=100,'opening price '.$symbol);
    $rival=$market['rivals'][$symbol];
    competitionCheck($market['rivals'][$rival['symbol']]['symbol']===$symbol,'bidirectional rival '.$symbol);
    competitionCheck($rival['ratio_bps']===5000,'half strength rival '.$symbol);
    competitionCheck($market['companies'][$rival['symbol']]['sector']===$company['sector'],'same sector rival '.$symbol);
}
$now=new DateTimeImmutable('2026-11-18T00:00:00Z');
$provider=new TemplateEventProvider($market,new Randomizer(new Mt19937(913)));
$copy=new TemplateEventProvider($market,new Randomizer(new Mt19937(913)));
$seen=[];
foreach(['market','sector','company'] as $scope)foreach(['positive','negative','neutral'] as $sentiment)for($i=0;$i<100;$i++){
    $event=$provider->generate($now,$scope,$sentiment);
    competitionCheck($event===$copy->generate($now,$scope,$sentiment),'seeded reproducibility');
    competitionCheck($event['rule_version']===3,'fast competitive event rules version three');
    $direct=$event['direct_symbols'];$effects=$event['effects'];
    competitionCheck(count($direct)===match($scope){'market'=>10,'sector'=>2,'company'=>1},'direct scope count');
    competitionCheck(array_column($effects,'symbol')===$event['affected_symbols'],'complete affected union');
    $competitive=$scope==='company'&&$sentiment!=='neutral';
    competitionCheck(count($effects)===count($direct)+($competitive?1:0),'no inverse broad or neutral effect');
    foreach($effects as $effect){
        if($effect['kind']==='direct'){
            competitionCheck(in_array($effect['symbol'],$direct,true),'direct symbol trace');
            competitionCheck($effect['impact_bps']===$event['impact_bps'],'direct impact preserved');
        }else{
            $rival=$market['rivals'][$event['target_id']]['symbol'];
            competitionCheck($effect['kind']==='competitor'&&$effect['symbol']===$rival,'mapped competitor');
            competitionCheck($effect['impact_bps']===-(int)round($event['impact_bps']*0.5),'opposite half strength with symmetric rounding');
            competitionCheck($effect['impact_bps']*$event['impact_bps']<0,'opposite signed impact');
        }
    }
    if($scope==='company')$seen[$event['target_id']]=true;
}
competitionCheck(count($seen)===10,'all companies reachable');
echo "PASS $checks competition checks\n";
