<?php
declare(strict_types=1);
require_once __DIR__.'/common.php';
gameDb()->exec("UPDATE competitions SET status='active',starts_at=UTC_TIMESTAMP()-INTERVAL 1 HOUR,ends_at=UTC_TIMESTAMP()+INTERVAL 1 HOUR,last_tick_at=UTC_TIMESTAMP(),next_tick_at=UTC_TIMESTAMP()+INTERVAL 30 SECOND,next_event_at=UTC_TIMESTAMP()+INTERVAL 120 SECOND WHERE id=1");
