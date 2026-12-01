<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/game-bootstrap.php';
$config=require getenv('MARKET_DB_CONFIG');
if(!str_ends_with($config['database'],'_test'))throw new RuntimeException('Isolated test database only.');
$id=gameDb()->query('SELECT id FROM users WHERE is_demo=1 LIMIT 1')->fetchColumn();
if(!$id){$u=(new MarketSim\Users(gameDb()))->register('舊體驗測試','old_demo_'.bin2hex(random_bytes(5)),bin2hex(random_bytes(16)),true);$id=$u['id'];}
session_id($argv[1]);session_start();$_SESSION['user_id']=(int)$id;$_SESSION['csrf']=bin2hex(random_bytes(32));session_write_close();
