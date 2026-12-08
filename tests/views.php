<?php
declare(strict_types=1);
// Views (database/views.sql): each one returns the same rows as the query it names, MySQL merges the join-only views
// into the caller's query (so their indexes still apply), and the fill-party audit catches a tampered fill.
$config=require getenv('MARKET_DB_CONFIG');
if($config['database']!=='market_sim_test')throw new RuntimeException('Only market_sim_test is permitted.');
require __DIR__.'/game.php';
require_once __DIR__.'/book-fixture.php';
use MarketSim\{IntegrityAudit,MarketRules};
$db->exec("UPDATE competitions SET status='active',ends_at=NULL,last_tick_at='2026-11-17 00:00:00',next_tick_at='2026-11-18 00:00:00',next_event_at='2026-11-18 00:00:00' WHERE id=1");
$db->exec(file_get_contents(dirname(__DIR__).'/database/views.sql'));$db->exec(file_get_contents(dirname(__DIR__).'/database/views.sql'));
$now=new DateTimeImmutable('2026-11-17T00:00:00Z');
$val=fn(string $sql)=>$db->query($sql)->fetchColumn();
$c=$game->snapshot(null,$now)['companies'][1];$symbol=$c['symbol'];$P=$c['reference_cents'];$T=MarketRules::tick($P);
$alice=$game->register('vw_alice','vw_alice','test-password',$now)['id'];$bob=$game->register('vw_bob','vw_bob','test-password',$now)['id'];
bookAt($db,$symbol,$P-$T,$P,$now);
$game->order($alice,['symbol'=>$symbol,'side'=>'buy','quantity'=>5,'idempotency_key'=>'vw-order-1'],$now);
bookAt($db,$symbol,$P,$P+$T,$now);
$game->order($bob,['symbol'=>$symbol,'side'=>'short','quantity'=>3,'idempotency_key'=>'vw-order-2'],$now);
$game->order($alice,['symbol'=>$symbol,'side'=>'sell','quantity'=>2,'idempotency_key'=>'vw-order-3'],$now);

// v_latest_quotes: the newest slot, not the highest id (a backfilled older batch gets a higher id).
$latestSlot=$val('SELECT MAX(slot_at) FROM market_batches WHERE competition_id=1');
$db->beginTransaction();
$db->exec("INSERT INTO market_batches(competition_id,slot_at) VALUES(1,'2026-11-01 00:00:00')");$old=(int)$db->lastInsertId();
$db->exec("INSERT INTO prices(batch_id,symbol,price_cents,change_bps,noise_bps,event_bps) SELECT $old,symbol,price_cents,0,0,0 FROM v_latest_quotes");
ok($val('SELECT MIN(slot_at) FROM v_latest_quotes')===$latestSlot&&(int)$val('SELECT COUNT(*) FROM v_latest_quotes')===(int)$val('SELECT COUNT(*) FROM companies'),'v_latest_quotes: one row per company at the newest slot, not the newest id');
$db->rollBack();

// v_account_equity: players equal the leaderboard; bots equal cash + holdings at the latest quote.
$board=[];foreach($game->snapshot(null,$now)['leaderboard'] as $r)$board[$r['name']]=$r['equity_cents'];
$view=$db->query('SELECT name,equity_cents FROM v_account_equity WHERE competition_id=1 AND bot_kind IS NULL AND is_demo=0 AND username IS NOT NULL')->fetchAll(PDO::FETCH_KEY_PAIR);
ok($board&&array_map('intval',$view)==$board,'v_account_equity matches the leaderboard for every player');
ok((int)$val("SELECT short_liability_cents FROM v_account_equity e JOIN users u ON u.id=e.user_id WHERE u.username='vw_bob'")===3*(int)$val("SELECT price_cents FROM v_latest_quotes WHERE symbol='$symbol'"),'short liability valued at the latest quote');
$bots=$game->bots();
$direct=$db->query("SELECT u.bot_kind,m.cash_cents+COALESCE(SUM(p.quantity*q.price_cents),0) FROM users u JOIN memberships m ON m.user_id=u.id LEFT JOIN positions p ON p.membership_id=m.id LEFT JOIN v_latest_quotes q ON q.symbol=p.symbol WHERE u.bot_kind IS NOT NULL GROUP BY u.bot_kind,m.cash_cents")->fetchAll(PDO::FETCH_KEY_PAIR);
ok(count($bots)===5&&array_combine(array_column($bots,'kind'),array_column($bots,'equity_cents'))==array_map('intval',$direct),'bots() read through the view equal cash + holdings');

// v_public_tape: same rows as the original join, and merged (the plan reads trade_fills by index, no derived table).
$old=$db->query('SELECT f.id,ub.name,us.name FROM trade_fills f JOIN memberships mb ON mb.id=f.buyer_membership_id JOIN users ub ON ub.id=mb.user_id JOIN memberships ms ON ms.id=f.seller_membership_id JOIN users us ON us.id=ms.user_id WHERE f.competition_id=1 ORDER BY f.id DESC LIMIT 50')->fetchAll(PDO::FETCH_NUM);
$new=$db->query('SELECT id,buyer,seller FROM v_public_tape WHERE competition_id=1 ORDER BY id DESC LIMIT 50')->fetchAll(PDO::FETCH_NUM);
ok($old&&$old==$new,'v_public_tape returns the same fills and names as the base-table join');
$plan=implode("\n",$db->query("EXPLAIN FORMAT=TREE SELECT * FROM v_public_tape WHERE competition_id=1 AND symbol='$symbol' ORDER BY id DESC LIMIT 30")->fetchAll(PDO::FETCH_COLUMN));
ok(!str_contains($plan,'Materialize')&&str_contains($plan,' f '),'v_public_tape is merged into the query (no materialized derived table)');
$trades=$game->trades(5,$symbol);ok($trades&&is_bool($trades[0]['buyer_is_bot']),'trades() reads the view');

// v_player_statement: one row per execution of the player, with the cash change from the ledger.
ok((int)$val("SELECT COUNT(*) FROM v_player_statement WHERE user_id=$alice")===(int)$val('SELECT COUNT(*) FROM orders o JOIN memberships m ON m.id=o.membership_id WHERE m.user_id='.$alice),'v_player_statement has one row per execution');
ok((int)$val("SELECT SUM(cash_change_cents) FROM v_player_statement WHERE user_id=$alice")===(int)$val("SELECT SUM(delta_cents) FROM cash_ledger l JOIN memberships m ON m.id=l.membership_id WHERE m.user_id=$alice AND l.order_id IS NOT NULL"),'statement cash changes equal the ledger');
$csv=$game->tradeStatement($alice);ok(count($csv)===1+(int)$val("SELECT COUNT(*) FROM v_player_statement WHERE user_id=$alice")&&$csv[1][2]===$c['name'],'CSV statement is built from the view');

// Audit: a fill whose stored buyer is not the buy instruction's account is caught.
ok(array_filter(IntegrityAudit::run($db))===[],'audit clean');
$db->beginTransaction();
$fill=(int)$val('SELECT MAX(id) FROM trade_fills');$other=(int)$val("SELECT id FROM memberships WHERE id<>(SELECT buyer_membership_id FROM trade_fills WHERE id=$fill) LIMIT 1");
$db->exec("UPDATE trade_fills SET buyer_membership_id=$other WHERE id=$fill");
ok(IntegrityAudit::run($db)['fill_parties_match_instructions']===1,'fill_parties_match_instructions catches a fill credited to the wrong account');
$db->rollBack();
// Leaderboard ranks by return on starting cash + grants: a granted player with more equity but a lower return ranks lower.
$mid=fn(int $u)=>(int)$val("SELECT id FROM memberships WHERE user_id=$u");
$db->exec('INSERT INTO admin_grants(actor_user_id,membership_id,amount_cents,reason,idempotency_key,request_hash) VALUES('.$alice.','.$mid($bob).',10000000,"test","vw-grant",REPEAT("0",64))');
$db->exec('UPDATE memberships SET cash_cents=cash_cents+9000000 WHERE id='.$mid($bob));
$lb=$game->snapshot(null,$now)['leaderboard'];$pos=array_flip(array_column($lb,'name'));
$row=fn(string $n)=>$lb[$pos[$n]];
ok($row('vw_bob')['equity_cents']>$row('vw_alice')['equity_cents']&&$row('vw_bob')['return_pct']<$row('vw_alice')['return_pct']&&$row('vw_alice')['rank']<$row('vw_bob')['rank'],'leaderboard ranks by return, not by equity (a grant does not buy a better rank)');
$rets=array_column($lb,'return_pct');$sorted=$rets;rsort($sorted);ok($rets===$sorted,'leaderboard is in descending order of return');
ok(array_column($lb,'rank')===array_map(fn($i)=>array_search($rets[$i],$rets,true)+1,array_keys($rets)),'equal returns share a rank');
// The grant above skipped the cash ledger; undo it so later tests start from a clean audit.
$db->exec('UPDATE memberships SET cash_cents=cash_cents-9000000 WHERE id='.$mid($bob));$db->exec("DELETE FROM admin_grants WHERE idempotency_key='vw-grant'");
ok(array_filter(IntegrityAudit::run($db))===[],'audit clean after the leaderboard checks');
echo "PASS: $checks view, fill-party audit and leaderboard assertions\n";
