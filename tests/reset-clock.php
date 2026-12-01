<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/game-bootstrap.php';
$config=require getenv('MARKET_DB_CONFIG');if(!str_ends_with($config['database'],'_test'))throw new RuntimeException('Isolated test DB only.');
gameDb()->exec("UPDATE competitions SET status='active',starts_at=UTC_TIMESTAMP()-INTERVAL 1 HOUR,ends_at=UTC_TIMESTAMP()+INTERVAL 1 HOUR,last_tick_at=UTC_TIMESTAMP(),next_tick_at=UTC_TIMESTAMP()+INTERVAL 30 SECOND,next_event_at=UTC_TIMESTAMP()+INTERVAL 120 SECOND WHERE id=1");
