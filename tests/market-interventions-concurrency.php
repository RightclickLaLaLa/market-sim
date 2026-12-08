<?php
declare(strict_types=1);
require_once __DIR__.'/common.php';
$db=testDb();
if(($argv[1]??'')==='child'){
 $s=new MarketSim\MarketInterventions($db,marketConfig());$input=json_decode($argv[4],true,512,JSON_THROW_ON_ERROR);echo "READY\n";flush();
 try{echo json_encode(['ok'=>true,'event'=>$s->publish((int)$argv[2],(int)$argv[3],$input,new DateTimeImmutable($argv[5]))]);}catch(MarketSim\GameError $e){echo json_encode(['ok'=>false,'code'=>$e->tag]);}exit;
}
$original=$db->row('SELECT * FROM competitions WHERE id=1');$uid=null;$children=[];
try{
 MarketSim\Schema::migrate($db);$name='race_'.bin2hex(random_bytes(6));$db->run("INSERT INTO users(name,username,password_hash,role) VALUES(?,?,'unused','admin')",[$name,$name]);$uid=(int)$db->lastInsertId();$keys=new MarketSim\ApiKeys($db);$a=$keys->create($uid,'first','market_events');$b=$keys->create($uid,'second','market_events');
 $now=new DateTimeImmutable($db->value('SELECT slot_at FROM market_batches ORDER BY slot_at DESC LIMIT 1'),new DateTimeZone('UTC'));$stamp=$now->format('Y-m-d H:i:s');$db->run("UPDATE competitions SET status='active',starts_at=?,ends_at=NULL,last_tick_at=?,worker_heartbeat_at=? WHERE id=1",[$now->modify('-1 hour')->format('Y-m-d H:i:s'),$stamp,$stamp]);
 $base=['scope'=>'company','target_id'=>'RCAI','sentiment'=>'positive','strength'=>'low','title'=>'Parallel event test','reason'=>'isolated concurrency test','duration_seconds'=>120,'idempotency_key'=>'parallel-same-request'];
 $spawn=function($key,$input)use($uid,$now,&$children){$p=proc_open([PHP_BINARY,__FILE__,'child',(string)$uid,(string)$key['key']['id'],json_encode($input),$now->format(DATE_ATOM)],[['pipe','r'],['pipe','w'],['pipe','w']],$pipes,dirname(__DIR__));$children[]=[$p,$pipes];if(trim(fgets($pipes[1]))!=='READY')throw new RuntimeException('Child startup failed');};
 $collect=function()use(&$children){$results=[];foreach($children as [$p,$pipes]){$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);foreach($pipes as $pipe)fclose($pipe);$exit=proc_close($p);if($exit!==0||$err!=='')throw new RuntimeException($err);$results[]=json_decode($out,true,512,JSON_THROW_ON_ERROR);}$children=[];return $results;};
 $db->beginTransaction();$db->query('SELECT id FROM competitions WHERE id=1 FOR UPDATE');$spawn($a,$base);$spawn($b,$base);$db->commit();$r=$collect();if(!$r[0]['ok']||!$r[1]['ok']||$r[0]['event']['event_id']!==$r[1]['event']['event_id'])throw new RuntimeException('Concurrent rotated-key replay duplicated');
 // Re-check a close deadline after a real lock wait, keeping the injected clock.
 $db->run('UPDATE game_events SET created_at=? WHERE actor_user_id=?',[$now->modify('-31 seconds')->format('Y-m-d H:i:s'),$uid]);$db->run('UPDATE competitions SET ends_at=? WHERE id=1',[$now->modify('+1 second')->format('Y-m-d H:i:s')]);
 $db->beginTransaction();$db->query('SELECT id FROM competitions WHERE id=1 FOR UPDATE');$spawn($a,array_replace($base,['idempotency_key'=>'parallel-after-close']));usleep(2200000);$db->commit();$r=$collect();if(($r[0]['code']??null)!=='competition_closed')throw new RuntimeException('Publication failed to revalidate after lock wait');
 echo "PASS: concurrent rotated-key replay and deadline lock wait\n";
}finally{
 if($db->inTransaction())$db->rollBack();foreach($children as [$p,$pipes]){proc_terminate($p);foreach($pipes as $pipe)fclose($pipe);proc_close($p);}
 if($uid)deleteUsers($db,[$uid]);
 if($original){$f=['status','starts_at','ends_at','last_tick_at','worker_heartbeat_at'];$db->run('UPDATE competitions SET '.implode(',',array_map(fn($x)=>"$x=?",$f)).' WHERE id=1',array_map(fn($x)=>$original[$x],$f));}
}
