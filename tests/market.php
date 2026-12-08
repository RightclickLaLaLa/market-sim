<?php
declare(strict_types=1);
require_once __DIR__.'/common.php';
$db=testDb();$game=gameService($db);
$latest=new DateTimeImmutable($db->value('SELECT MAX(slot_at) FROM market_batches'),new DateTimeZone('UTC'));
$start=$latest->modify('+120 seconds');
$market=marketConfig();
$provider=new MarketSim\TemplateEventProvider($market,new Random\Randomizer(new Random\Engine\Mt19937(5)));
$event=$provider->generate($start,'market','positive');$event['trigger']='scheduled';
$db->exec('DELETE FROM event_impacts');$db->exec('DELETE FROM game_events');
$q=$db->prepare("UPDATE competitions SET status='active',starts_at=?,ends_at=?,next_tick_at=?,next_event_at=? WHERE id=1");
$sql=fn(DateTimeImmutable $d)=>$d->format('Y-m-d H:i:s');
$q->execute([$sql($start->modify('-1 hour')),$sql($start->modify('+1 hour')),$sql($start->modify('-30 seconds')),$sql($start->modify('+30 minutes'))]);
$q=$db->prepare('INSERT INTO game_events(id,competition_id,payload,active_at,expires_at,created_at) VALUES(?,1,?,?,?,UTC_TIMESTAMP())');$q->execute([$event['id'],json_encode($event,JSON_UNESCAPED_UNICODE),$sql($start),$sql(new DateTimeImmutable($event['expires_at']))]);
$q=$db->prepare('INSERT INTO event_impacts VALUES(?,?,?)');foreach($event['affected_symbols'] as $symbol)$q->execute([$event['id'],$symbol,$event['impact_bps']]);
$check=function(int $expected)use($db):void{
    $rows=$db->rows('SELECT * FROM prices WHERE batch_id=(SELECT id FROM market_batches ORDER BY slot_at DESC LIMIT 1)');
    if(count($rows)!==10)throw new RuntimeException('Incomplete price batch');
    $profiles=MarketSim\CompanyProfiles::all($db);$etf=MarketSim\CompanyProfiles::ETF_SYMBOL;
    $nav=MarketSim\CompanyProfiles::navCents($profiles,array_column($rows,'price_cents','symbol'));
    foreach($rows as $r){if($r['symbol']===$etf){if($r['event_bps']!=0||abs($r['price_cents']/$nav-1)>0.005)throw new RuntimeException("ETF {$r['price_cents']} is away from NAV $nav");continue;}
        if((int)$r['event_bps']!==$expected||$r['price_cents']<100)throw new RuntimeException('Wrong event effect or invalid price');}
};
$game->tick($start->modify('-30 seconds'));$check(0);
$game->tick($start);$check($event['impact_bps']);
$game->tick(new DateTimeImmutable($event['expires_at']));$check(0);
$total=$db->value('SELECT COUNT(*) FROM market_batches');
$game->tick(new DateTimeImmutable($event['expires_at']));
if($db->value('SELECT COUNT(*) FROM market_batches')!==$total)throw new RuntimeException('Duplicate price batch');
echo "PASS: inactive/active/expired event effects across nine companies, ETF on its NAV, complete batches, deduplicated ticks\n";
