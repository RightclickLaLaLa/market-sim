<?php
declare(strict_types=1);
require_once __DIR__.'/common.php';
$db=testDb();
$before=$db->rows('SELECT id,payload,active_at,expires_at FROM game_events ORDER BY id');
MarketSim\Schema::migrate($db);MarketSim\Schema::migrate($db);
if($before!==$db->rows('SELECT id,payload,active_at,expires_at FROM game_events ORDER BY id'))throw new RuntimeException('Migration changed existing events');
$ids=[];$eventIds=[];$original=$db->row('SELECT * FROM competitions WHERE id=1');
try{
 $q=$db->prepare('INSERT INTO users(name,username,password_hash,role) VALUES(?,?,?,?)');
 foreach(['admin','admin','player'] as $i=>$role){$q->execute(['Event tester','ev_'.bin2hex(random_bytes(6)),'unused',$role]);$ids[]=(int)$db->lastInsertId();}
 $keys=new MarketSim\ApiKeys($db);denied(fn()=>$keys->create($ids[2],'bad','market_events'),'admin_required');
 $a=$keys->create($ids[0],'event a','market_events');$b=$keys->create($ids[0],'event b','market_events');$other=$keys->create($ids[1],'other','market_events');
 $now=new DateTimeImmutable($db->value('SELECT slot_at FROM market_batches ORDER BY slot_at DESC LIMIT 1'),new DateTimeZone('UTC'));$stamp=$now->format('Y-m-d H:i:s');
 $db->run("UPDATE competitions SET status='active',starts_at=?,ends_at=NULL,last_tick_at=?,worker_heartbeat_at=? WHERE id=1",[$now->modify('-1 hour')->format('Y-m-d H:i:s'),$stamp,$stamp]);
 $s=new MarketSim\MarketInterventions($db,marketConfig());
 $input=['scope'=>'company','target_id'=>'RCAI','sentiment'=>'positive','strength'=>'high','title'=>'Event test announcement','reason'=>'isolated test reason','duration_seconds'=>120,'idempotency_key'=>'event-test-'.bin2hex(random_bytes(6))];
 $count=(int)$db->value('SELECT COUNT(*) FROM game_events');$p=$s->preview($ids[0],$a['key']['id'],$input,$now);
 ok($p['preview_only']&&$p['impact_range_bps']===[61,100],'preview range');ok((int)$db->value('SELECT COUNT(*) FROM game_events')===$count,'preview zero writes');
 foreach([['effects'=>[]],['price_cents'=>100],['impact_bps'=>1],['duration_seconds'=>16],['target_id'=>'UNKNOWN']] as $bad)denied(fn()=>$s->preview($ids[0],$a['key']['id'],array_replace($input,$bad),$now),'invalid_event');
 $e=$s->publish($ids[0],$a['key']['id'],$input,$now);$eventIds[]=$e['event_id'];ok($e['status']==='scheduled'&&$e['active_at']===$now->modify('+5 seconds')->format(DATE_ATOM),'strict next slot');
 ok($e['impact_bps']>=61&&$e['impact_bps']<=100&&$e['event']['rival_impacts']['YZAI']===-(int)round($e['impact_bps']*.5),'server impact and rival');
 ok($s->publish($ids[0],$a['key']['id'],$input,$now)['event_id']===$e['event_id'],'idempotent replay');
 ok($s->publish($ids[0],$b['key']['id'],$input,$now)['event_id']===$e['event_id'],'rotated key idempotent replay');
 denied(fn()=>$s->publish($ids[0],$a['key']['id'],array_replace($input,['title'=>'Different announcement']),$now),'key_conflict');
 denied(fn()=>$s->publish($ids[0],$b['key']['id'],array_replace($input,['idempotency_key'=>'another-event-key']),$now),'event_cooldown');
 ok(count($s->listOwn($ids[0],$input['idempotency_key'],$now))===1,'actor recovery lookup');
 denied(fn()=>$s->preview($ids[0],$a['key']['id'],array_replace($input,['sentiment'=>'neutral']),$now),'invalid_event');
 denied(fn()=>$s->cancel($ids[1],$other['key']['id'],$e['event_id'],'wrong owner reason',$now),'event_not_found');
 $c=$s->cancel($ids[1],null,$e['event_id'],'Human override reason',$now,true);ok($c['status']==='cancelled','admin override');
 ok($c['expires_at']===$c['active_at']&&$c['event']['expires_at']===$c['event']['active_at'],'cancel before activation keeps expires_at >= active_at');
 ok($s->cancel($ids[0],$a['key']['id'],$e['event_id'],'ignored repeat reason',$now)['cancel_reason']==='Human override reason','cancel first writer preserved');
 ok((int)$db->value("SELECT COUNT(*) FROM event_impacts WHERE event_id='{$e['event_id']}'")===2,'cancellation preserves impact history');
 ok(!str_contains(json_encode($c['event']),'isolated test reason')&&!isset($c['event']['key_label']),'public event excludes private audit');
 foreach([['scope'=>'market','target_id'=>'all','sentiment'=>'neutral','strength'=>'none'],['scope'=>'sector','target_id'=>'tech','sentiment'=>'negative','strength'=>'medium']] as $i=>$change){$p=$s->preview($ids[1],$other['key']['id'],array_replace($input,$change,['idempotency_key'=>'range-preview-'.$i]),$now);ok($p['impact_range_bps']===($i===0?[0,0]:[-60,-26]),'signed neutral/sector ranges');ok(count($p['direct_symbols'])===($i===0?10:2),'market/sector targets');}
 foreach([[0,$a,3],[1,$other,2]] as [$owner,$key,$count])for($j=0;$j<$count;$j++){$db->run('UPDATE game_events SET created_at=? WHERE actor_user_id=?',[$now->modify('-31 seconds')->format('Y-m-d H:i:s'),$ids[$owner]]);$r=$s->publish($ids[$owner],$key['key']['id'],array_replace($input,['idempotency_key'=>'quota-'.$owner.'-'.$j]),$now);$eventIds[]=$r['event_id'];ok($r['status']==='scheduled','future event counts toward quota');}
 $db->run('UPDATE game_events SET created_at=? WHERE actor_user_id IN (?,?)',[$now->modify('-31 seconds')->format('Y-m-d H:i:s'),$ids[0],$ids[1]]);
 denied(fn()=>$s->publish($ids[0],$a['key']['id'],array_replace($input,['idempotency_key'=>'quota-actor-over']),$now),'actor_event_limit');
 denied(fn()=>$s->publish($ids[1],$other['key']['id'],array_replace($input,['idempotency_key'=>'quota-global-over']),$now),'market_event_limit');
 $listed=array_column($s->listAdmin($ids[1],$now),'status','event_id');ok(count(array_filter($listed,fn($v)=>$v==='scheduled'))===5,'admin listing shows every outstanding event');
 $late=$now->modify('+600 seconds');$x=$s->cancel($ids[1],$other['key']['id'],$r['event_id'],'Too late to stop',$late);
 ok($x['status']==='expired'&&$x['cancelled_at']===null&&$x['cancel_reason']===null,'cancelling an expired event is a no-op');
 ok($db->value("SELECT cancelled_at FROM game_events WHERE id='{$r['event_id']}'")===null,'expired event audit untouched');
 $db->run("UPDATE users SET role='player' WHERE id=?",[$ids[0]]);denied(fn()=>$keys->authenticate($a['token'],$now),'admin_required');denied(fn()=>$s->publish($ids[0],$a['key']['id'],$input,$now),'admin_required');
 $db->run("UPDATE users SET role='admin' WHERE id=?",[$ids[0]]);$keys->revoke($ids[0],$a['key']['id']);denied(fn()=>$s->publish($ids[0],$a['key']['id'],$input,$now),'invalid_token');
 // One-tap news from the website: admins only, its own key, one event per idempotency key, Chinese cooldown message.
 $in=implode(',',array_fill(0,count($eventIds),'?'));$db->run("UPDATE game_events SET expires_at=? WHERE id IN ($in)",[$now->modify('-1 second')->format('Y-m-d H:i:s'),...$eventIds]);
 $db->run('UPDATE game_events SET created_at=? WHERE actor_user_id IN (?,?)',[$now->modify('-31 seconds')->format('Y-m-d H:i:s'),$ids[0],$ids[1]]);
 denied(fn()=>$s->publishFromSite($ids[2],'RCAI','positive','site-test-0001',$now),'admin_required');
 foreach([['NOPE','positive'],['RCAI','neutral'],['all','up']] as [$t,$d])denied(fn()=>$s->publishFromSite($ids[0],$t,$d,'site-test-0001',$now),'invalid_event');
 $one=$s->publishFromSite($ids[0],'RCAI','negative','site-test-0001',$now);$eventIds[]=$one['event_id'];
 ok(str_contains($one['event']['title'],'右鍵AI')&&!str_contains($one['event']['title'],'{')&&$one['impact_bps']<=-61&&$one['event']['rival_impacts']['YZAI']>0&&$one['event']['duration_seconds']===60,'site news: headline, strength, rival, duration');
 ok($s->publishFromSite($ids[0],'RCAI','negative','site-test-0001',$now)['event_id']===$one['event_id'],'site retry is the same event');
 try{$s->publishFromSite($ids[0],'all','positive','site-test-0002',$now);ok(false,'site cooldown');}catch(MarketSim\GameError $e){ok($e->tag==='event_cooldown'&&str_contains($e->getMessage(),'30 秒'),'site cooldown');}
 $two=$s->publishFromSite($ids[1],'all','positive','site-test-0003',$now);$eventIds[]=$two['event_id'];ok($two['event']['scope']==='market'&&count($two['event']['affected_symbols'])===10,'site market news');
 ok((int)$db->value("SELECT COUNT(*) FROM api_keys WHERE user_id={$ids[0]} AND label=".$db->quote(MarketSim\MarketInterventions::SITE_KEY_LABEL))===1,'one site key per admin');
 echo "PASS: $checks market intervention assertions\n";
}finally{
 foreach($eventIds as $id){$db->run('DELETE FROM event_impacts WHERE event_id=?',[$id]);$db->run('DELETE FROM game_events WHERE id=?',[$id]);}
 deleteUsers($db,$ids);
 if($original){$fields=['status','starts_at','ends_at','last_tick_at','worker_heartbeat_at'];$db->run('UPDATE competitions SET '.implode(',',array_map(fn($f)=>"$f=?",$fields)).' WHERE id=1',array_map(fn($f)=>$original[$f],$fields));}
}
