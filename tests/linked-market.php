<?php
declare(strict_types=1);
require_once __DIR__.'/common.php';
$db=testDb();
$market=marketConfig();$last=new DateTimeImmutable($db->value('SELECT MAX(slot_at) FROM market_batches'),new DateTimeZone('UTC'));
$real=utcNow();$start=($last>$real?$last:$real)->modify('+1 hour');$start=new DateTimeImmutable('@'.(intdiv($start->getTimestamp(),30)*30));
$stamp=fn(DateTimeImmutable $d)=>$d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
$event=(new MarketSim\TemplateEventProvider($market))->generate($start,'company','positive');
$provider=new class($event) implements MarketSim\EventProvider {
 public function __construct(private array $fixture){}
 public function generate(DateTimeImmutable $now,?string $scope=null,?string $sentiment=null):array{return $this->fixture;}
};
$db->exec('DELETE FROM event_impacts');$db->exec('DELETE FROM game_events');
$db->run("UPDATE competitions SET status='active',starts_at=?,ends_at=?,next_event_at=?,next_tick_at=? WHERE id=1",[$stamp($start->modify('-1 hour')),$stamp($start->modify('+1 hour')),$stamp($start),$stamp($start)]);
$game=new MarketSim\GameService($db,$market,$provider);$game->tick($start);
$q=$db->prepare('SELECT symbol,impact_bps FROM event_impacts WHERE event_id=?');$q->execute([$event['id']]);$actual=$q->fetchAll(PDO::FETCH_KEY_PAIR);
if(count($actual)!==1)throw new RuntimeException('Company news must only affect target company (rivals disabled)');
foreach($event['effects'] as $effect)if((int)($actual[$effect['symbol']]??999)!==$effect['impact_bps'])throw new RuntimeException('Wrong signed per-company effect');
$rows=$db->query('SELECT symbol,event_bps FROM prices WHERE batch_id=(SELECT id FROM market_batches WHERE competition_id=1 ORDER BY slot_at DESC LIMIT 1)')->fetchAll(PDO::FETCH_KEY_PAIR);
if(count($rows)!==10)throw new RuntimeException('Incomplete ten-company batch');
foreach($rows as $symbol=>$impact)if((int)$impact!==(int)($actual[$symbol]??0))throw new RuntimeException('Pricing did not apply exact company effect');
// Next tick must NOT re-apply the same news (one-shot impulse, anti-front-running).
$game->tick($start->modify('+5 seconds'));
$rows2=$db->query('SELECT symbol,event_bps FROM prices WHERE batch_id=(SELECT id FROM market_batches WHERE competition_id=1 ORDER BY slot_at DESC LIMIT 1)')->fetchAll(PDO::FETCH_KEY_PAIR);
if(array_sum(array_map('abs',$rows2))!==0)throw new RuntimeException('News must apply once on activation, not repeat on subsequent ticks');
// News published between two quotes stays hidden until the quote that prices it, and the price moves in that same quote.
$late=['id'=>MarketSim\NewsImpact::uuid(random_bytes(16)),'active_at'=>$start->modify('+7 seconds')->format(DATE_ATOM),'effects'=>[['symbol'=>array_key_first($actual),'impact_bps'=>300]]]+$event;
$late['expires_at']=$start->modify('+60 seconds')->format(DATE_ATOM);
MarketSim\NewsImpact::save($db,$late,$start->modify('+7 seconds'));
$seen=fn()=>in_array($late['id'],array_column($game->snapshot(null,$start->modify('+8 seconds'))['events'],'id'),true);
$price=fn()=>(int)$db->value('SELECT p.price_cents FROM prices p JOIN market_batches b ON b.id=p.batch_id WHERE p.symbol=? ORDER BY b.slot_at DESC LIMIT 1',[array_key_first($actual)]);
$before=$price();
// Start from a calm book where price and value agree, so only the news can move it.
bookClear($db,$start->modify('+8 seconds'));
$db->run('UPDATE prices p JOIN market_batches b ON b.id=p.batch_id SET p.fair_cents=p.price_cents,p.anchor_cents=p.price_cents,p.transient_bps=0,p.trend_bps=0 WHERE p.symbol=? AND b.slot_at=?',[array_key_first($actual),$stamp($start->modify('+5 seconds'))]);
$db->run('UPDATE companies SET long_run_cents=? WHERE symbol=?',[$before,array_key_first($actual)]);
if($seen())throw new RuntimeException('News must not be readable before the price reacts');
$game->tick($start->modify('+10 seconds'));
if(!$seen())throw new RuntimeException('News must appear with the quote that prices it');
// The market maker's inventory skew may keep the price up to 1.8% off the value.
$fair=(int)$db->value('SELECT p.fair_cents FROM prices p JOIN market_batches b ON b.id=p.batch_id WHERE p.symbol=? ORDER BY b.slot_at DESC LIMIT 1',[array_key_first($actual)]);
$top=(int)$db->value('SELECT MAX(price_cents) FROM trade_fills WHERE symbol=? AND created_at>=?',[array_key_first($actual),$stamp($start->modify('+10 seconds'))]);
if($top<=$before||$top<$fair*0.975)throw new RuntimeException("Price must react in the same quote: $before -> {$price()}, top trade $top, value $fair");
echo "PASS: one-shot company news without rival spillover in 10-company batch; hidden until priced\n";
