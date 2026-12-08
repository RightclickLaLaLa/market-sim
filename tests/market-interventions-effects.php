<?php
declare(strict_types=1);
require __DIR__.'/game.php';
$market=marketConfig();$s=new MarketSim\MarketInterventions($db,$market);
$now=(new DateTimeImmutable($db->value('SELECT slot_at FROM market_batches ORDER BY slot_at DESC LIMIT 1'),new DateTimeZone('UTC')))->modify('+5 seconds');
$db->run("UPDATE competitions SET status='active',starts_at=?,ends_at=NULL,next_tick_at=?,next_event_at=? WHERE id=1",[$now->modify('-1 hour')->format('Y-m-d H:i:s'),$now->format('Y-m-d H:i:s'),$now->modify('+1 day')->format('Y-m-d H:i:s')]);
$db->run('UPDATE game_events SET expires_at=?',[$now->modify('-1 second')->format('Y-m-d H:i:s')]);$game->tick($now);
$name='effect_'.bin2hex(random_bytes(5));$u=(new MarketSim\Users($db))->register($name,$name,'effect-password');$db->run("UPDATE users SET role='admin' WHERE id=?",[$u['id']]);$key=(new MarketSim\ApiKeys($db))->create($u['id'],'effects','market_events');
$input=['scope'=>'company','target_id'=>'RCAI','sentiment'=>'positive','strength'=>'high','title'=>'Controlled impact regression','reason'=>'isolated effect check','duration_seconds'=>120,'idempotency_key'=>'effect-cancel-race'];
$e=$s->publish($u['id'],$key['key']['id'],$input,$now);$active=new DateTimeImmutable($e['active_at']);
$financial=function()use($db){$out=[];foreach(['memberships','positions','short_positions','orders','trade_instructions','cash_ledger','admin_grants','prices'] as $t)$out[$t]=$db->rows('SELECT * FROM '.$t.' ORDER BY 1');return $out;};$before=$financial();
$s->cancel($u['id'],$key['key']['id'],$e['event_id'],'cancel before delayed quote',$active->modify('+2 seconds'));ok($financial()===$before,'event cancel never rewrites financial history');
$game->tick($active->modify('+3 seconds'));$batch=(int)$db->value('SELECT id FROM market_batches ORDER BY slot_at DESC LIMIT 1');ok((int)$db->value("SELECT event_bps FROM prices WHERE batch_id=$batch AND symbol='RCAI'")===0,'cancelled event excluded from delayed floored-slot batch');
$now=$active->modify('+3 seconds');$published=[];
foreach(['company','market','market'] as $i=>$scope){$db->run('UPDATE game_events SET created_at=? WHERE actor_user_id=?',[$now->modify('-31 seconds')->format('Y-m-d H:i:s'),$u['id']]);$published[]=$s->publish($u['id'],$key['key']['id'],array_replace($input,['scope'=>$scope,'target_id'=>$scope==='market'?'all':'RCAI','idempotency_key'=>'effect-active-'.$i]),$now);}
$db->run('UPDATE game_events SET created_at=? WHERE actor_user_id=?',[$now->modify('-31 seconds')->format('Y-m-d H:i:s'),$u['id']]);denied(fn()=>$s->publish($u['id'],$key['key']['id'],array_replace($input,['idempotency_key'=>'effect-quota-four']),$now),'actor_event_limit');
$previous=array_column($db->rows('SELECT symbol,price_cents,fair_cents FROM prices WHERE batch_id='.$batch),null,'symbol');$next=new DateTimeImmutable($published[0]['active_at']);$game->tick($next);$batch=(int)$db->value('SELECT id FROM market_batches ORDER BY slot_at DESC LIMIT 1');$prices=$db->rows('SELECT * FROM prices WHERE batch_id='.$batch);
foreach($prices as $p){$prevFair=(int)($previous[$p['symbol']]['fair_cents']??$previous[$p['symbol']]['price_cents']);ok(abs((int)$p['event_bps'])<=180,'combined event cap');ok((int)$p['fair_cents']<=MarketSim\MarketRules::priceAfter($prevFair,250)&&(int)$p['fair_cents']>=MarketSim\MarketRules::priceAfter($prevFair,-250),'fair value return cap');}ok((int)$db->value("SELECT event_bps FROM prices WHERE batch_id=$batch AND symbol='RCAI'")===180,'three high events clamp to 180bps');
$game->tick($next->modify('+125 seconds'));$batch=(int)$db->value('SELECT id FROM market_batches ORDER BY slot_at DESC LIMIT 1');ok((int)$db->value('SELECT SUM(ABS(event_bps)) FROM prices WHERE batch_id='.$batch)===0,'expired events stop affecting later batches');
$oldExpiry=$published[0]['expires_at'];$c=$s->cancel($u['id'],$key['key']['id'],$published[0]['event_id'],'terminate expired event audit',$next->modify('+130 seconds'));ok($c['expires_at']===$oldExpiry,'cancelling expired event preserves historical expiry');
echo "PASS: $checks assertions including event financial history, cancellation race, quotas and caps\n";
