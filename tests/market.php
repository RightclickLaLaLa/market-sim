<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/game-bootstrap.php';
$config=require getenv('MARKET_DB_CONFIG');
if(!str_ends_with($config['database'],'_test'))throw new RuntimeException('Use isolated test database.');
$db=gameDb();$game=gameService($db);
$latest=new DateTimeImmutable($db->query('SELECT MAX(slot_at) FROM market_batches')->fetchColumn(),new DateTimeZone('UTC'));
$start=$latest->modify('+120 seconds');
$market=require dirname(__DIR__).'/config/market.php';
$provider=new MarketSim\TemplateEventProvider($market,new Random\Randomizer(new Random\Engine\Mt19937(5)));
$event=$provider->generate($start,'market','positive');$event['trigger']='scheduled';
$db->exec('DELETE FROM market_interventions');$db->exec('DELETE FROM event_impacts');$db->exec('DELETE FROM game_events');
$q=$db->prepare("UPDATE competitions SET status='active',starts_at=?,ends_at=?,next_tick_at=?,next_event_at=? WHERE id=1");
$sql=fn(DateTimeImmutable $d)=>$d->format('Y-m-d H:i:s');
$q->execute([$sql($start->modify('-1 hour')),$sql($start->modify('+1 hour')),$sql($start->modify('-30 seconds')),$sql($start->modify('+30 minutes'))]);
$q=$db->prepare('INSERT INTO game_events(id,competition_id,payload,active_at,expires_at,generation_slot) VALUES(?,1,?,?,?,?)');$q->execute([$event['id'],json_encode($event,JSON_UNESCAPED_UNICODE),$sql($start),$sql(new DateTimeImmutable($event['expires_at'])),$sql($start)]);
$q=$db->prepare('INSERT INTO event_impacts VALUES(?,?,?)');foreach($event['affected_symbols'] as $symbol)$q->execute([$event['id'],$symbol,$event['impact_bps']]);
$check=function(int $expected)use($db):void{
    $rows=$db->query('SELECT * FROM prices WHERE batch_id=(SELECT id FROM market_batches ORDER BY slot_at DESC LIMIT 1)')->fetchAll(PDO::FETCH_ASSOC);
    if(count($rows)!==10)throw new RuntimeException('Incomplete price batch');
    foreach($rows as $r){if((int)$r['event_bps']!==$expected||$r['price_cents']<100)throw new RuntimeException('Wrong event effect or invalid price');}
};
$game->tick($start->modify('-30 seconds'));$check(0);
$game->tick($start);$check($event['impact_bps']);
$game->tick(new DateTimeImmutable($event['expires_at']));$check(0);
$total=$db->query('SELECT COUNT(*) FROM market_batches')->fetchColumn();
$game->tick(new DateTimeImmutable($event['expires_at']));
if($db->query('SELECT COUNT(*) FROM market_batches')->fetchColumn()!==$total)throw new RuntimeException('Duplicate price batch');
echo "PASS: inactive/active/expired event effects across ten companies, complete batches, deduplicated ticks\n";
