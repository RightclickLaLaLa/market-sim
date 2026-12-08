<?php
declare(strict_types=1);
// Market clock (MarketClock): admin-set rate, continuous and monotonic market time, the database guard, and a sped-up
// market crossing a Taipei trading day (one batch per worker call, the price model stepping every 5 market seconds,
// news between batches still counted, daily reference and ROD expiry on market time, worker liveness, audit).
$config=require getenv('MARKET_DB_CONFIG');
if($config['database']!=='market_sim_test')throw new RuntimeException('Only market_sim_test is permitted.');
require __DIR__.'/game.php';
require_once __DIR__.'/book-fixture.php';
use MarketSim\{MarketClock,MarketRules,PriceModel};
$utc=new DateTimeZone('UTC');
$t=fn(string $s)=>new DateTimeImmutable($s,$utc);
$val=fn(string $sql)=>$db->query($sql)->fetchColumn();
$comp=fn()=>$db->query('SELECT * FROM competitions WHERE id=1')->fetch(PDO::FETCH_ASSOC);
$iso=fn(DateTimeImmutable $d)=>$d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
$db->exec("UPDATE competitions SET status='active',ends_at=NULL WHERE id=1");
$admin=$game->register('clock_admin','clock_admin','test-password',$now)['id'];$db->exec("UPDATE users SET role='admin' WHERE id=$admin");
$player=$game->register('clock_player','clock_player','test-password',$now)['id'];

// Default: market time is the wall clock.
$R0=$t('2026-11-17T15:40:00Z');
ok($iso(MarketClock::now($db,$R0))===$iso($R0)&&MarketClock::rate($comp())===1,'default clock is real time');
denied(fn()=>MarketClock::setRate($db,$player,60,'not allowed',$R0),'admin_required');
denied(fn()=>MarketClock::setRate($db,$admin,7,'odd rate',$R0),'invalid_clock_rate');
denied(fn()=>MarketClock::setRate($db,$admin,60,'x',$R0),'invalid_reason');
ok((int)$val("SELECT COUNT(*) FROM audit_log WHERE category='clock'")===0,'refused changes are not logged');

// Rate changes re-anchor at "now": continuous, never backwards.
$v=MarketClock::setRate($db,$admin,60,'class demo',$R0);
ok($v['rate']===60&&$iso(MarketClock::now($db,$R0))===$iso($R0),'switching to 60x keeps market time continuous');
ok($iso(MarketClock::now($db,$R0->modify('+10 seconds')))===$iso($R0->modify('+600 seconds')),'10 wall seconds at 60x are 10 market minutes');
ok($iso(MarketClock::now($db,$R0->modify('+250 milliseconds')))===$iso($R0->modify('+15 seconds')),'sub-second wall time scales too');
MarketClock::setRate($db,$admin,60,'same rate',$R0->modify('+5 seconds'));
ok((int)$val("SELECT COUNT(*) FROM audit_log WHERE category='clock'")===1,'setting the same rate changes nothing');
$back=MarketClock::setRate($db,$admin,1,'back to real speed',$R0->modify('+10 seconds'));
ok($back['rate']===1&&$iso(MarketClock::now($db,$R0->modify('+20 seconds')))===$iso($R0->modify('+610 seconds')),'slowing to 1x keeps the lead (market time never jumps back)');
$log=MarketClock::history($db);
ok(count($log)===2&&$log[0]['old_rate']===60&&$log[0]['new_rate']===1&&$log[1]['new_rate']===60&&$log[0]['actor']==='clock_admin','every change is logged with the admin');

// The database refuses to move market time backwards, whatever writes the row.
$sqlRejected=function(string $sql,string $tag)use($db){try{$db->exec($sql);}catch(PDOException $e){ok(str_contains($e->getMessage(),$tag),'database refuses: '.$tag);return;}throw new RuntimeException('Expected database rejection: '.$sql);};
$c=$comp();
$sqlRejected("UPDATE competitions SET clock_sim_at=clock_sim_at-INTERVAL 1 SECOND WHERE id=1",'clock_backwards');
$sqlRejected("UPDATE competitions SET clock_real_at=clock_real_at+INTERVAL 1 HOUR WHERE id=1",'clock_backwards');
$sqlRejected("UPDATE competitions SET clock_sim_at=NULL,clock_real_at=NULL WHERE id=1",'clock_backwards');
$sqlRejected("UPDATE competitions SET clock_rate=500 WHERE id=1",'competitions_clock_rate');
ok($comp()['clock_sim_at']===$c['clock_sim_at'],'the anchor is unchanged after refused writes');

// A sped-up market across the Taipei day boundary (2026-11-17 23:50 -> 2026-11-18 00:02 Taipei).
$Rs=$t('2026-11-17T15:50:00Z');
// Market time is 590 s ahead after the 60x episode above, so it reads 23:50 Taipei at wall time $Rr.
$Rr=$R0->modify('+10 seconds');
ok($iso(MarketClock::now($db,$Rr))===$iso($Rs),'fixture: market time at 23:50 Taipei');
// Quotes, a book and a resting ROD order on 2026-11-17 (Taipei).
$game->tick($Rs);
$sym=$game->snapshot(null,$Rs)['companies'][1]['symbol'];$P=(int)$val("SELECT price_cents FROM prices WHERE symbol='$sym' ORDER BY batch_id DESC LIMIT 1");
bookClear($db,$Rs);bookAt($db,$sym,MarketRules::floorTick($P)-5*MarketRules::tick($P),null,$Rs);
$rod=$game->order($player,['symbol'=>$sym,'side'=>'buy','quantity'=>3,'order_type'=>'limit','limit_price_cents'=>MarketRules::floorTick($P)-10*MarketRules::tick($P),'idempotency_key'=>'clock-rod-1'],$Rs);
ok($rod['status']==='pending'&&$val("SELECT created_at FROM trade_instructions WHERE id=".$rod['instruction_id'])==='2026-11-17 15:50:00','the order carries market time');
MarketClock::setRate($db,$admin,60,'cross the day',$Rr);
// A strong news item active only between two batches (market 15:50:20-15:50:40): with one model step per batch it
// would be missed; stepping every 5 market seconds counts it four times.
$other=array_values(array_filter(array_column($game->snapshot(null,$Rs)['companies'],'symbol'),fn($s)=>$s!==$sym&&$s!=='TIDE'))[0];
$db->exec("INSERT INTO game_events(id,competition_id,payload,active_at,expires_at,generation_slot) VALUES('00000000-0000-4000-8000-00000000c10c',1,'".json_encode(['id'=>'00000000-0000-4000-8000-00000000c10c','headline'=>'時鐘測試消息','summary'=>'只在兩批報價之間生效','sentiment'=>'positive','affected_symbols'=>[$other],'impact_bps'=>300,'effects'=>[['symbol'=>$other,'impact_bps'=>300]],'active_at'=>'2026-11-17T15:50:20+00:00','expires_at'=>'2026-11-17T15:50:40+00:00','trigger'=>'scheduled'],JSON_UNESCAPED_UNICODE)."','2026-11-17 15:50:20','2026-11-17 15:50:40','2026-11-17 15:50:20')");
$db->exec("INSERT INTO event_impacts(event_id,symbol,impact_bps) VALUES('00000000-0000-4000-8000-00000000c10c','$other',300)");
$anchor0=(float)$val("SELECT anchor_cents FROM prices WHERE symbol='$other' ORDER BY batch_id DESC LIMIT 1");$quiet=array_values(array_filter(array_column($game->snapshot(null,$Rs)['companies'],'symbol'),fn($s)=>$s!==$other&&$s!==$sym&&$s!=='TIDE'))[0];
$quiet0=(float)$val("SELECT anchor_cents FROM prices WHERE symbol='$quiet' ORDER BY batch_id DESC LIMIT 1");
// No scheduled news during the run, so only the test item moves anchors.
$db->exec("UPDATE competitions SET next_event_at='2026-11-18 12:00:00' WHERE id=1");
$batches0=(int)$val('SELECT COUNT(*) FROM market_batches');
// The worker: one call per wall second, each at the market time of that second.
for($i=1;$i<=15;$i++){$game->tick(MarketClock::at($comp(),$Rr->modify("+$i seconds")));}
ok((int)$val('SELECT COUNT(*) FROM market_batches')===$batches0+15,'one quote batch per worker call');
$slots=$db->query("SELECT slot_at FROM market_batches ORDER BY slot_at DESC LIMIT 3")->fetchAll(PDO::FETCH_COLUMN);
ok(strtotime($slots[0])-strtotime($slots[1])===60&&strtotime($slots[1])-strtotime($slots[2])===60,'batches are 60 market seconds apart at 60x');
ok($slots[0]==='2026-11-17 16:05:00','market time reached 00:05 Taipei after 15 wall seconds');
$news=min(300,MarketRules::EVENT_LIMIT_BPS)*PriceModel::NEWS_SCALE_PCT/100*PriceModel::NEWS_PERMANENT_PCT/100/10000;
$anchor1=(float)$val("SELECT p.anchor_cents FROM prices p JOIN market_batches b ON b.id=p.batch_id WHERE p.symbol='$other' AND b.slot_at='2026-11-17 15:51:00'");
$quiet1=(float)$val("SELECT p.anchor_cents FROM prices p JOIN market_batches b ON b.id=p.batch_id WHERE p.symbol='$quiet' AND b.slot_at='2026-11-17 15:51:00'");
$ratio=($anchor1/$anchor0)/($quiet1/$quiet0);
ok(abs($ratio/((1+$news)**4)-1)<0.0005&&$ratio>(1+$news)**3,sprintf('news between batches moved the anchor %.4f%% (4 steps expected %.4f%%)',($ratio-1)*100,((1+$news)**4-1)*100));
// Taipei day boundary on market time: new reference, ROD expired, liveness scaled.
ok((int)$val("SELECT COUNT(*) FROM daily_reference WHERE trade_date='2026-11-18'")>0,'daily reference of 2026-11-18 written at market midnight');
$m=$db->query('SELECT status,reason,reserved_cash_cents FROM trade_instructions WHERE id='.$rod['instruction_id'])->fetch(PDO::FETCH_ASSOC);
ok($m['status']==='cancelled'&&$m['reason']==='expired_end_of_day'&&(int)$m['reserved_cash_cents']===0,'ROD from the previous market day expired');
$band=(new MarketSim\TradingEngine($db,require dirname(__DIR__).'/config/market.php'))->band($sym,$t('2026-11-17T16:05:00Z'));
$ref=(int)$val("SELECT ref_cents FROM daily_reference WHERE symbol='$sym' AND trade_date='2026-11-18'");
ok($band['high']===MarketRules::band($ref)[1],'the new day band comes from the new reference');
$last=$t($slots[0]);
$s=$game->snapshot($player,$last->modify('+300 seconds'));
ok($s['worker_online']===true&&$s['clock']['rate']===60,'5 wall seconds since the last beat (300 market seconds) is still online at 60x');
ok($game->snapshot($player,$last->modify('+600 seconds'))['worker_online']===false,'10 wall seconds without a beat is offline');
// An order placed now is stamped with market time and trades under the new day's band.
$o=$game->order($player,['symbol'=>$sym,'side'=>'buy','quantity'=>1,'order_type'=>'limit','limit_price_cents'=>$band['low'],'idempotency_key'=>'clock-new-day'],$last->modify('+30 seconds'));
ok($val('SELECT created_at FROM trade_instructions WHERE id='.$o['instruction_id'])==='2026-11-17 16:05:30','new orders carry market time');
ok(auditClean($db),'audit clean after a sped-up day change');
// Back to 1x: one model step per batch again.
MarketClock::setRate($db,$admin,1,'demo over',$Rr->modify('+15 seconds'));
$next=MarketClock::at($comp(),$Rr->modify('+20 seconds'));
ok($iso($next)===$iso($t('2026-11-17T16:05:05Z')),'at 1x market time continues 5 seconds per 5 wall seconds');
$game->tick($next);ok((int)$val('SELECT COUNT(*) FROM market_batches')===$batches0+16,'ticks continue at 1x');
ok(auditClean($db),'audit clean at the end');
// Companies created after the long-run migration (as here) start their long-run value at the anchor, not at 0:
// otherwise the pull would drag every price toward the 1-dollar floor (seen as a steady fall at 60x).
$lr=$db->query("SELECT c.symbol,c.long_run_cents,p.anchor_cents FROM companies c JOIN prices p ON p.symbol=c.symbol AND p.batch_id=(SELECT id FROM market_batches ORDER BY slot_at DESC LIMIT 1)")->fetchAll(PDO::FETCH_ASSOC);
ok($lr&&!array_filter($lr,fn($r)=>$r['long_run_cents']===null||abs(log((float)$r['long_run_cents']/(float)$r['anchor_cents']))>0.05),'long-run values start at the anchor (no pull toward the floor)');
echo "PASS: $checks market clock assertions\n";
