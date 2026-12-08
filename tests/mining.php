<?php
declare(strict_types=1);
// Data mining reports: every report runs on the live schema and returns its SQL; association rules and k-means see
// a seeded group of players; the result cache computes once per TTL. Run after tests/game.php (isolated test DB).
require_once __DIR__.'/common.php';
use MarketSim\{MarketMining,ResultCache};
$db=testDb();
$game=gameService($db);$now=utcNow();$suffix=bin2hex(random_bytes(3));
// game.php leaves a closed competition; reopen it at the real clock (the reports look back from UTC_TIMESTAMP()).
$t=fn(string $d)=>$now->modify($d)->format('Y-m-d H:i:s');
$db->run("UPDATE competitions SET status='active',ends_at=NULL,last_tick_at=?,next_tick_at=?,next_event_at=? WHERE id=1",[$t('+0 sec'),$t('+1 day'),$t('+1 day')]);
$companies=$game->snapshot(null,$now)['companies'];[$a,$b,$c]=array_slice($companies,0,3);
foreach([$a,$b,$c] as $co)bookAt($db,$co['symbol'],MarketSim\MarketRules::tickDown($co['reference_cents']),$co['reference_cents'],$now);

// Six players: five buy A and B, one buys A and C; each sends three orders so k-means includes them.
for($p=0;$p<6;$p++){
    $name="mn{$p}_$suffix";$id=$game->register($name,$name,'test-mining-password-1',$now)['id'];
    foreach([$a,$p<5?$b:$c,$a] as $n=>$co){
        $r=$game->order($id,['symbol'=>$co['symbol'],'side'=>'buy','quantity'=>1,'order_type'=>'market','idempotency_key'=>"mn-$p-$n-$suffix"],$now);
        ok($r['status']==='filled',"player $p order $n fills");
    }
}
$m=new MarketMining($db);$out=[];
foreach(MarketMining::REPORTS as $name){$out[$name]=$r=$m->report($name);ok($r['report']===$name&&is_string($r['sql'])&&$r['sql']!==''&&is_float($r['query_ms']),"$name returns SQL and timing");}

// Association rules: A -> B is supported by the five players, and lift = confidence / P(B).
$rules=$out['basket_rules'];ok($rules['baskets']>=6&&$rules['rules']!==[],'basket rules found');
$ab=array_values(array_filter($rules['rules'],fn($x)=>$x['if']===$a['symbol']&&$x['then']===$b['symbol']));
ok($ab&&$ab[0]['count']>=5,'A -> B rule counts the five players');
foreach($rules['rules'] as $x){
    ok($x['count']>=$rules['min_support'],'rule meets the minimum support');
    ok(abs($x['lift']-$x['confidence']*$rules['baskets']/$rules['items'][$x['then']])<0.01,"lift of {$x['if']} -> {$x['then']}");
}

// k-means: every trader is in one of k clusters and the cluster sizes add up.
$k=$out['trader_clusters'];ok($k['k']===3,'k-means runs with k=3');
ok(array_sum(array_column($k['centroids'],'size'))===count($k['rows']),'cluster sizes add up to the traders');
ok(count(array_filter($k['rows'],fn($x)=>str_starts_with($x['name'],'mn')&&str_ends_with($x['name'],$suffix)))===6,'seeded players are clustered');
ok(!array_filter($k['rows'],fn($x)=>!in_array($x['cluster'],[0,1,2],true)),'cluster labels are 0..k-1');

// Shapes of the market-wide reports (the fresh test market may have little history).
$reg=$out['regression'];ok(array_keys($reg['fits'])===[1,5,30]&&is_int($reg['n'])&&count($reg['points'])<=$reg['n'],'regression fits for 1, 5 and 30 minutes');
foreach($reg['fits'] as $f)ok($f['r2']===null||($f['r2']>=0&&$f['r2']<=1),'R² within [0,1]');
$cc=$out['company_clusters'];
foreach($cc['symbols'] as $s)ok($cc['correlation'][$s][$s]===1.0,"self-correlation of $s");
ok(count(array_merge(...($cc['clusters']?:[[]])))===count($cc['symbols']),'every company is in one cluster');
foreach($out['anomalies']['rows'] as $r)ok(abs($r['z'])>=4,'anomaly z-score at least 4');
try{$m->report('nope');ok(false,'unknown report rejected');}catch(MarketSim\GameError $e){ok($e->tag==='invalid_report','unknown report rejected');}

// Cache: one computation per TTL, invalid keys refused.
$key='test-'.$suffix;$calls=0;$f=function()use(&$calls){$calls++;return ['n'=>$calls];};
$first=ResultCache::remember($key,60,$f);$second=ResultCache::remember($key,60,$f);
ok($first===['n'=>1]&&$second===['n'=>1]&&$calls===1,'cached result reused within the TTL');
touch(dirname(__DIR__)."/storage/cache/$key.json",time()-120);clearstatcache();
ok(ResultCache::remember($key,60,$f)===['n'=>2],'expired result recomputed');
try{ResultCache::remember('../x',60,$f);ok(false,'bad key refused');}catch(InvalidArgumentException){ok(true,'bad key refused');}
foreach(glob(dirname(__DIR__)."/storage/cache/$key.json*") as $file)unlink($file);
echo "PASS: $checks mining assertions\n";
