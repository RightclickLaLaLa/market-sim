<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/game-bootstrap.php';
if(!class_exists('MarketSim\\AuthLimits')){fwrite(STDERR,"FAIL: persistent authentication limiter not implemented\n");exit(1);}
$db=gameDb();if(!str_ends_with((string)$db->query('SELECT DATABASE()')->fetchColumn(),'_test'))throw new RuntimeException('Isolated test database only.');
$username='rate_'.bin2hex(random_bytes(6));$source='fixture_'.bin2hex(random_bytes(6));$now=utcNow();$limiter=new MarketSim\AuthLimits($db);
try{
 for($i=0;$i<10;$i++)$limiter->attempt($username,$source,$now);
 $blocked=false;try{(new MarketSim\AuthLimits($db))->attempt($username,$source,$now);}catch(MarketSim\GameError $e){$blocked=$e->status===429;}
 if(!$blocked)throw new RuntimeException('Changing sessions must not reset account throttle');
 $limiter->clearUsername($username);$limiter->attempt($username,$source,$now);
 $limiter->attempt($username,$source,$now->modify('+601 seconds'));
 echo "PASS: persistent per-account/source authentication throttle, success reset and expiry\n";
}finally{$q=$db->prepare('DELETE FROM auth_limits WHERE key_hash IN (?,?)');$q->execute([hash('sha256','account:'.$username),hash('sha256','source:'.$source)]);}
