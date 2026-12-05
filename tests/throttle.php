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
 // A classroom behind one address: every student registers once; the source limit stops only the next attempt.
 $class='class_'.bin2hex(random_bytes(6));$blocked=null;
 try{for($i=0;$i<MarketSim\AuthLimits::SOURCE_LIMIT;$i++)$limiter->attempt("student_{$class}_$i",$class,$now);}catch(MarketSim\GameError){$blocked=$i;}
 if($blocked!==null)throw new RuntimeException("Source limit blocked student $blocked of a ".MarketSim\AuthLimits::SOURCE_LIMIT.'-student class');
 try{$limiter->attempt("student_{$class}_x",$class,$now);throw new RuntimeException('Source limit not enforced');}catch(MarketSim\GameError $e){if($e->status!==429)throw $e;}
 $db->prepare('DELETE FROM auth_limits WHERE key_hash=?')->execute([hash('sha256','source:'.$class)]);
 for($i=0;$i<MarketSim\AuthLimits::SOURCE_LIMIT;$i++)$db->prepare('DELETE FROM auth_limits WHERE key_hash=?')->execute([hash('sha256','account:'.strtolower("student_{$class}_$i"))]);
 echo "PASS: persistent per-account/source authentication throttle, success reset and expiry\n";
}finally{$q=$db->prepare('DELETE FROM auth_limits WHERE key_hash IN (?,?)');$q->execute([hash('sha256','account:'.$username),hash('sha256','source:'.$source)]);}
