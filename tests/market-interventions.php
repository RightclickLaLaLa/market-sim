<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/game-bootstrap.php';
$db=gameDb();if(!str_ends_with((string)$db->query('SELECT DATABASE()')->fetchColumn(),'_test'))throw new RuntimeException('Isolated test database required');
if(!class_exists('MarketSim\\MarketInterventionMigration')){fwrite(STDERR,"FAIL: additive event intervention migration is missing\n");exit(1);}
$before=$db->query('SELECT id,payload,active_at,expires_at,generation_slot FROM game_events ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
MarketSim\MarketInterventionMigration::migrate($db);MarketSim\MarketInterventionMigration::migrate($db);
if($before!==$db->query('SELECT id,payload,active_at,expires_at,generation_slot FROM game_events ORDER BY id')->fetchAll(PDO::FETCH_ASSOC))throw new RuntimeException('Migration changed existing events');
if(!class_exists('MarketSim\\MarketInterventions')){fwrite(STDERR,"FAIL: market intervention service is missing\n");exit(1);}
$checks=0;function eventCheck(bool $v,string $m):void{global $checks;if(!$v)throw new RuntimeException($m);$checks++;}
function eventDeny(callable $f,string $tag):void{try{$f();}catch(MarketSim\GameError $e){eventCheck($e->tag===$tag,"Expected $tag got {$e->tag}");return;}throw new RuntimeException("Expected $tag");}
$ids=[];$eventIds=[];$original=$db->query('SELECT * FROM competitions WHERE id=1')->fetch(PDO::FETCH_ASSOC);
try{
 $q=$db->prepare('INSERT INTO users(name,username,password_hash,role) VALUES(?,?,?,?)');
 foreach(['admin','admin','player'] as $i=>$role){$q->execute(['Event tester','ev_'.bin2hex(random_bytes(6)),'unused',$role]);$ids[]=(int)$db->lastInsertId();}
 $keys=new MarketSim\ApiKeys($db);eventDeny(fn()=>$keys->create($ids[2],'bad','market_events'),'admin_required');
 $a=$keys->create($ids[0],'event a','market_events');$b=$keys->create($ids[0],'event b','market_events');$other=$keys->create($ids[1],'other','market_events');
 $now=new DateTimeImmutable($db->query('SELECT slot_at FROM market_batches ORDER BY slot_at DESC LIMIT 1')->fetchColumn(),new DateTimeZone('UTC'));$stamp=$now->format('Y-m-d H:i:s');
 $db->prepare("UPDATE competitions SET status='active',starts_at=?,ends_at=NULL,last_tick_at=?,worker_heartbeat_at=? WHERE id=1")->execute([$now->modify('-1 hour')->format('Y-m-d H:i:s'),$stamp,$stamp]);
 $s=new MarketSim\MarketInterventions($db,require dirname(__DIR__).'/config/market.php');
 $input=['scope'=>'company','target_id'=>'RCAI','sentiment'=>'positive','strength'=>'high','title'=>'Event test announcement','reason'=>'isolated test reason','duration_seconds'=>120,'idempotency_key'=>'event-test-'.bin2hex(random_bytes(6))];
 $count=(int)$db->query('SELECT COUNT(*) FROM game_events')->fetchColumn();$p=$s->preview($ids[0],$a['key']['id'],$input,$now);
 eventCheck($p['preview_only']&&$p['impact_range_bps']===[61,100],'preview range');eventCheck((int)$db->query('SELECT COUNT(*) FROM game_events')->fetchColumn()===$count,'preview zero writes');
 foreach([['effects'=>[]],['price_cents'=>100],['impact_bps'=>1],['duration_seconds'=>16],['target_id'=>'UNKNOWN']] as $bad)eventDeny(fn()=>$s->preview($ids[0],$a['key']['id'],array_replace($input,$bad),$now),'invalid_event');
 $e=$s->publish($ids[0],$a['key']['id'],$input,$now);$eventIds[]=$e['event_id'];eventCheck($e['status']==='scheduled'&&$e['active_at']===$now->modify('+5 seconds')->format(DATE_ATOM),'strict next slot');
 eventCheck($e['impact_bps']>=61&&$e['impact_bps']<=100&&$e['event']['rival_impacts']['YZAI']===-(int)round($e['impact_bps']*.5),'server impact and rival');
 eventCheck($s->publish($ids[0],$a['key']['id'],$input,$now)['event_id']===$e['event_id'],'idempotent replay');
 eventCheck($s->publish($ids[0],$b['key']['id'],$input,$now)['event_id']===$e['event_id'],'rotated key idempotent replay');
 eventDeny(fn()=>$s->publish($ids[0],$a['key']['id'],array_replace($input,['title'=>'Different announcement']),$now),'key_conflict');
 eventDeny(fn()=>$s->publish($ids[0],$b['key']['id'],array_replace($input,['idempotency_key'=>'another-event-key']),$now),'event_cooldown');
 eventCheck(count($s->listOwn($ids[0],$input['idempotency_key'],$now))===1,'actor recovery lookup');
 // Reuse an existing scheduled event at this slot (left by earlier suites) instead of colliding with it.
 $q=$db->prepare("SELECT id FROM game_events WHERE competition_id=1 AND generation_kind='scheduled' AND generation_slot=?");$q->execute([$stamp]);$naturalId=$q->fetchColumn();
 if($naturalId===false){$naturalId='00000000-0000-4000-8000-'.bin2hex(random_bytes(6));$eventIds[]=$naturalId;
 $db->prepare('INSERT INTO game_events(id,competition_id,payload,active_at,expires_at,generation_slot) VALUES(?,1,?,?,?,?)')->execute([$naturalId,'{}',$stamp,$now->modify('+15 seconds')->format('Y-m-d H:i:s'),$stamp]);}
 eventCheck($db->query("SELECT generation_kind FROM game_events WHERE id='$naturalId'")->fetchColumn()==='scheduled','scheduled event coexists same generation slot');
 eventDeny(fn()=>$s->preview($ids[0],$a['key']['id'],array_replace($input,['sentiment'=>'neutral']),$now),'invalid_event');
 eventDeny(fn()=>$s->cancel($ids[1],$other['key']['id'],$e['event_id'],'wrong owner reason',$now),'event_not_found');
 $c=$s->cancel($ids[1],null,$e['event_id'],'Human override reason',$now,true);eventCheck($c['status']==='cancelled','admin override');
 eventCheck($c['expires_at']===$c['active_at']&&$c['event']['expires_at']===$c['event']['active_at'],'cancel before activation keeps expires_at >= active_at');
 eventCheck($s->cancel($ids[0],$a['key']['id'],$e['event_id'],'ignored repeat reason',$now)['cancel_reason']==='Human override reason','cancel first writer preserved');
 eventCheck((int)$db->query("SELECT COUNT(*) FROM event_impacts WHERE event_id='{$e['event_id']}'")->fetchColumn()===2,'cancellation preserves impact history');
 eventCheck(!str_contains(json_encode($c['event']),'isolated test reason')&&!isset($c['event']['key_label']),'public event excludes private audit');
 foreach([['scope'=>'market','target_id'=>'all','sentiment'=>'neutral','strength'=>'none'],['scope'=>'sector','target_id'=>'tech','sentiment'=>'negative','strength'=>'medium']] as $i=>$change){$p=$s->preview($ids[1],$other['key']['id'],array_replace($input,$change,['idempotency_key'=>'range-preview-'.$i]),$now);eventCheck($p['impact_range_bps']===($i===0?[0,0]:[-60,-26]),'signed neutral/sector ranges');eventCheck(count($p['direct_symbols'])===($i===0?10:2),'market/sector targets');}
 foreach([[0,$a,3],[1,$other,2]] as [$owner,$key,$count])for($j=0;$j<$count;$j++){$db->prepare('UPDATE market_interventions SET created_at=? WHERE actor_user_id=?')->execute([$now->modify('-31 seconds')->format('Y-m-d H:i:s'),$ids[$owner]]);$r=$s->publish($ids[$owner],$key['key']['id'],array_replace($input,['idempotency_key'=>'quota-'.$owner.'-'.$j]),$now);$eventIds[]=$r['event_id'];eventCheck($r['status']==='scheduled','future event counts toward quota');}
 $db->prepare('UPDATE market_interventions SET created_at=? WHERE actor_user_id IN (?,?)')->execute([$now->modify('-31 seconds')->format('Y-m-d H:i:s'),$ids[0],$ids[1]]);
 eventDeny(fn()=>$s->publish($ids[0],$a['key']['id'],array_replace($input,['idempotency_key'=>'quota-actor-over']),$now),'actor_event_limit');
 eventDeny(fn()=>$s->publish($ids[1],$other['key']['id'],array_replace($input,['idempotency_key'=>'quota-global-over']),$now),'market_event_limit');
 $listed=array_column($s->listAdmin($ids[1],$now),'status','event_id');eventCheck(count(array_filter($listed,fn($v)=>$v==='scheduled'))===5,'admin listing shows every outstanding event');
 $late=$now->modify('+600 seconds');$x=$s->cancel($ids[1],$other['key']['id'],$r['event_id'],'Too late to stop',$late);
 eventCheck($x['status']==='expired'&&$x['cancelled_at']===null&&$x['cancel_reason']===null,'cancelling an expired event is a no-op');
 eventCheck($db->query("SELECT cancelled_at FROM market_interventions WHERE event_id='{$r['event_id']}'")->fetchColumn()===null,'expired event audit untouched');
 $db->prepare("UPDATE users SET role='player' WHERE id=?")->execute([$ids[0]]);eventDeny(fn()=>$keys->authenticate($a['token'],$now),'admin_required');eventDeny(fn()=>$s->publish($ids[0],$a['key']['id'],$input,$now),'admin_required');
 $db->prepare("UPDATE users SET role='admin' WHERE id=?")->execute([$ids[0]]);$keys->revoke($ids[0],$a['key']['id']);eventDeny(fn()=>$s->publish($ids[0],$a['key']['id'],$input,$now),'invalid_token');
 // One-tap news from the website: admins only, its own key, one event per idempotency key, Chinese cooldown message.
 $in=implode(',',array_fill(0,count($eventIds),'?'));$db->prepare("UPDATE game_events SET expires_at=? WHERE id IN ($in)")->execute([$now->modify('-1 second')->format('Y-m-d H:i:s'),...$eventIds]);
 $db->prepare('UPDATE market_interventions SET created_at=? WHERE actor_user_id IN (?,?)')->execute([$now->modify('-31 seconds')->format('Y-m-d H:i:s'),$ids[0],$ids[1]]);
 eventDeny(fn()=>$s->publishFromSite($ids[2],'RCAI','positive','site-test-0001',$now),'admin_required');
 foreach([['NOPE','positive'],['RCAI','neutral'],['all','up']] as [$t,$d])eventDeny(fn()=>$s->publishFromSite($ids[0],$t,$d,'site-test-0001',$now),'invalid_event');
 $one=$s->publishFromSite($ids[0],'RCAI','negative','site-test-0001',$now);$eventIds[]=$one['event_id'];
 eventCheck(str_contains($one['event']['title'],'右鍵AI')&&!str_contains($one['event']['title'],'{')&&$one['impact_bps']<=-61&&$one['event']['rival_impacts']['YZAI']>0&&$one['event']['duration_seconds']===60,'site news: headline, strength, rival, duration');
 eventCheck($s->publishFromSite($ids[0],'RCAI','negative','site-test-0001',$now)['event_id']===$one['event_id'],'site retry is the same event');
 try{$s->publishFromSite($ids[0],'all','positive','site-test-0002',$now);eventCheck(false,'site cooldown');}catch(MarketSim\GameError $e){eventCheck($e->tag==='event_cooldown'&&str_contains($e->getMessage(),'30 秒'),'site cooldown');}
 $two=$s->publishFromSite($ids[1],'all','positive','site-test-0003',$now);$eventIds[]=$two['event_id'];eventCheck($two['event']['scope']==='market'&&count($two['event']['affected_symbols'])===10,'site market news');
 eventCheck((int)$db->query("SELECT COUNT(*) FROM api_keys WHERE user_id={$ids[0]} AND label=".$db->quote(MarketSim\MarketInterventions::SITE_KEY_LABEL))->fetchColumn()===1,'one site key per admin');
 echo "PASS: $checks market intervention assertions\n";
}finally{
 foreach($eventIds as $id){$db->prepare('DELETE FROM market_interventions WHERE event_id=?')->execute([$id]);$db->prepare('DELETE FROM event_impacts WHERE event_id=?')->execute([$id]);$db->prepare('DELETE FROM game_events WHERE id=?')->execute([$id]);}
 foreach($ids as $id){$db->prepare('DELETE FROM agent_audit WHERE user_id=?')->execute([$id]);$db->prepare('DELETE FROM api_keys WHERE user_id=?')->execute([$id]);$db->prepare('DELETE FROM users WHERE id=?')->execute([$id]);}
 if($original){$fields=['status','starts_at','ends_at','last_tick_at','worker_heartbeat_at'];$db->prepare('UPDATE competitions SET '.implode(',',array_map(fn($f)=>"$f=?",$fields)).' WHERE id=1')->execute(array_map(fn($f)=>$original[$f],$fields));}
}
