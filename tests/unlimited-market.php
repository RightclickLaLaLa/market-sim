<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/game-bootstrap.php';
$db=gameDb();if(!str_ends_with((string)$db->query('SELECT DATABASE()')->fetchColumn(),'_test'))throw new RuntimeException('Isolated test database only.');
$db->exec("UPDATE competitions SET status='active',starts_at='2026-01-01 00:00:00',ends_at=NULL,next_tick_at='2099-01-01 00:00:00',next_event_at='2099-01-01 00:00:00' WHERE id=1");
$now=new DateTimeImmutable('2099-01-01T00:00:00Z');$game=gameService($db);$game->tick($now);
$u=$game->register('無期限測試','unlimited_'.bin2hex(random_bytes(6)),'test-password',$now);
$s=$game->snapshot($u['id'],$now);
if($s['competition']['ends_at']!==null||!$s['competition']['is_open_ended']||$s['competition']['status']!=='active'||$s['portfolio']['cash_cents']!==10000000)throw new RuntimeException('Unlimited signup or snapshot failed');
$order=$game->order($u['id'],['symbol'=>'NOVA','side'=>'buy','quantity'=>1,'idempotency_key'=>'unlimited-buy-01'],$now);
if($order['quantity']!==1)throw new RuntimeException('Unlimited trading failed');
$db->prepare("UPDATE users SET role='admin' WHERE id=?")->execute([$u['id']]);
$grant=(new MarketSim\AdminFunding($db))->grant($u['id'],$u['username'],100,'無限期發放測試','unlimited-grant-01',$now);
if($grant['amount_cents']!==100||$game->snapshot($u['id'],$now)['competition']['status']!=='active')throw new RuntimeException('Unlimited funding failed');
echo "PASS: year2099 unlimited ticks/signup100k/trading/adminfunding and null-expiry API data\n";
