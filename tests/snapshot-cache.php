<?php
declare(strict_types=1);
// Shared public snapshot and the set-based leaderboard: the cached snapshot equals the uncached one for every viewer,
// a cached value is reused until a write clears it or a new quote batch replaces it, and every player's
// leaderboard equity (shorts included) equals their own portfolio equity. Run after tests/game.php (test DB).
require dirname(__DIR__).'/src/game-bootstrap.php';
require_once __DIR__.'/book-fixture.php';
use MarketSim\{GameService,MarketRules};
$db=gameDb();
if(!str_ends_with((string)$db->query('SELECT DATABASE()')->fetchColumn(),'_test'))throw new RuntimeException('Isolated test DB only.');
$checks=0;
function sc(bool $ok,string $label): void {global $checks;if(!$ok)throw new RuntimeException('FAIL: '.$label);$checks++;}
function sorted(mixed $v): mixed {if(!is_array($v))return $v;if(!array_is_list($v))ksort($v);return array_map('sorted',$v);}
$game=gameService($db);$now=utcNow();$suffix=bin2hex(random_bytes(3));
$t=fn(string $d)=>$now->modify($d)->format('Y-m-d H:i:s');
$db->prepare("UPDATE competitions SET status='active',ends_at=NULL,last_tick_at=?,next_tick_at=?,next_event_at=? WHERE id=1")->execute([$t('+0 sec'),$t('+1 day'),$t('+1 day')]);
GameService::publicChanged($db);
$companies=$game->snapshot(null,$now)['companies'];[$a,$b]=array_slice($companies,0,2);
foreach([$a,$b] as $co)bookAt($db,$co['symbol'],MarketRules::tickDown($co['reference_cents']),$co['reference_cents'],$now);

// Three players: a buyer, a short seller (collateral and liability enter the leaderboard), one who only watches.
$ids=[];foreach(['buy','short','idle'] as $role){$name="sc{$role}_$suffix";$ids[$role]=$game->register($name,$name,'test-cache-password-1',$now)['id'];}
$r=$game->order($ids['buy'],['symbol'=>$a['symbol'],'side'=>'buy','quantity'=>3,'order_type'=>'market','idempotency_key'=>"sc-b-$suffix"],$now);sc($r['status']==='filled','buyer fills');
$r=$game->order($ids['short'],['symbol'=>$b['symbol'],'side'=>'short','quantity'=>2,'order_type'=>'market','idempotency_key'=>"sc-s-$suffix"],$now);sc($r['status']==='filled','short fills');
// A resting limit order, so the viewer's instructions include a pending one next to the filled ones.
$game->order($ids['buy'],['symbol'=>$a['symbol'],'side'=>'buy','quantity'=>1,'order_type'=>'limit','limit_price_cents'=>MarketRules::tickDown(MarketRules::tickDown($a['reference_cents'])),'idempotency_key'=>"sc-l-$suffix"],$now);

// 1. Cached equals uncached for every kind of viewer, lite and full.
foreach([null,...array_values($ids)] as $viewer)foreach([true,false] as $lite){
    $plain=$game->snapshot($viewer,$now,$lite);$cached=$game->snapshot($viewer,$now,$lite,true);
    sc(sorted($plain)==sorted($cached),'cached snapshot equals uncached ('.($viewer??'anonymous').($lite?', lite':', full').')');
}
// 2. Leaderboard equity equals each player's own portfolio equity (one set-based query vs. the per-player sums).
foreach($ids as $role=>$id){
    $s=$game->snapshot($id,$now,true);$mine=array_values(array_filter($s['leaderboard'],fn($r)=>$r['is_me']));
    sc(count($mine)===1&&$mine[0]['equity_cents']===$s['portfolio']['equity_cents']&&$mine[0]['rank']===$s['portfolio']['rank'],"leaderboard equity of the $role player");
}
$short=$game->snapshot($ids['short'],$now,true)['portfolio'];sc($short['short_liability_cents']>0&&$short['short_collateral_cents']>0,'short position counted');

// 3. A value is reused until a write clears it: a change made behind the service's back stays invisible...
$game->snapshot(null,$now,true,true);
$db->prepare('UPDATE users SET name=? WHERE id=?')->execute(["renamed_$suffix",$ids['idle']]);
$names=fn(bool $cached)=>array_column($game->snapshot(null,$now,true,$cached)['leaderboard'],'name');
sc(!in_array("renamed_$suffix",$names(true),true)&&in_array("renamed_$suffix",$names(false),true),'cached value is reused within the TTL');
// ...until a write through the service (an order) clears it.
$game->order($ids['idle'],['symbol'=>$a['symbol'],'side'=>'buy','quantity'=>1,'order_type'=>'market','idempotency_key'=>"sc-i-$suffix"],$now);
sc(in_array("renamed_$suffix",$names(true),true),'an order clears the shared snapshot');
$tape=$game->snapshot(null,$now,true,true)['trades'];sc($tape&&$tape[0]['symbol']===$a['symbol'],'the new fill is on the cached tape');
// A cancel clears it too: the cancelled order leaves the cached book.
$pending=array_values(array_filter($game->snapshot($ids['buy'],$now,true)['instructions'],fn($i)=>$i['status']==='pending'));
sc(count($pending)===1,'one resting order');
$level=fn()=>array_sum(array_column(array_filter($game->snapshot(null,$now,true,true)['companies'][0]['book']['bids'],fn($l)=>$l['price_cents']===$pending[0]['limit_price_cents']),'quantity'));
$before=$level();$game->cancelOrder($ids['buy'],$pending[0]['id'],$now);sc($level()===$before-1,'a cancel clears the shared snapshot');
// 4. A newer quote batch makes the stored value stale even without a clear.
$game->snapshot(null,$now,true,true);
$db->prepare('UPDATE users SET name=? WHERE id=?')->execute(["batch_$suffix",$ids['idle']]);
$old=$game->snapshot(null,$now,true)['quote_batch_id'];
$db->prepare('INSERT INTO market_batches(competition_id,slot_at) VALUES(1,?)')->execute([$now->modify('+1 hour')->format('Y-m-d H:i:s')]);$nb=(int)$db->lastInsertId();
$db->prepare('INSERT INTO prices(batch_id,symbol,price_cents,change_bps,noise_bps) SELECT ?,symbol,price_cents,0,0 FROM prices WHERE batch_id=?')->execute([$nb,$old]);
$s=$game->snapshot(null,$now,true,true);sc($s['quote_batch_id']===$nb&&in_array("batch_$suffix",array_column($s['leaderboard'],'name'),true),'a new quote batch replaces the stored value');
$db->prepare('DELETE FROM prices WHERE batch_id=?')->execute([$nb]);$db->prepare('DELETE FROM market_batches WHERE id=?')->execute([$nb]);
// 5. The key names the database, so a test run in the live docroot never serves test data to the site.
GameService::publicChanged($db);$game->snapshot(null,$now,true,true);
sc(is_file(dirname(__DIR__).'/storage/cache/snapshot-'.strtolower((string)$db->query('SELECT DATABASE()')->fetchColumn()).'-lite.json'),'cache file is named after the database');
GameService::publicChanged($db);
echo "PASS: $checks snapshot cache assertions\n";
