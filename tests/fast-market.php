<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/bootstrap.php';
if(!class_exists('MarketSim\\MarketRules')){fwrite(STDERR,"FAIL: fast market rules not implemented\n");exit(1);}
use MarketSim\MarketRules;
if(MarketRules::TICK_SECONDS!==5||MarketRules::EVENT_SECONDS!==240||MarketRules::RETURN_LIMIT_BPS!==250)throw new RuntimeException('Wrong fast market cadence/limit');
$market=require dirname(__DIR__).'/config/market.php';$provider=new MarketSim\TemplateEventProvider($market,new Random\Randomizer(new Random\Engine\Mt19937(71)));
$now=new DateTimeImmutable('2026-11-18T00:00:00Z');$maxImpact=0;
for($i=0;$i<1000;$i++){
 $e=$provider->generate($now,'company','positive');$maxImpact=max($maxImpact,$e['impact_bps']);
 if($e['tick_seconds']!==5||strtotime($e['expires_at'])-$now->getTimestamp()!==$e['duration_ticks']*5||$e['impact_bps']>100)throw new RuntimeException('Invalid fast event timing or effect');
}
if($maxImpact<80)throw new RuntimeException('Event strength not increased');
foreach([100,101,125,399,10000,15555] as $price){foreach(range(-1000,1000,31) as $bps){$next=MarketRules::priceAfter($price,$bps);if($next<100||abs($next-$price)*10000>$price*250)throw new RuntimeException('Price cap breached after cents rounding');}}
echo "PASS:5s prices/random ~4 min events/2.5% cap,1000 seeded faster and stronger events\n";
