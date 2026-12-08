<?php
declare(strict_types=1);
// Star schema: the trigger-maintained fact table equals a fresh aggregation of the tape, trades sent with an API key
// are labelled agent, and the ROLLUP / CUBE reports add up to the tape. Run after tests/game.php (isolated test DB).
require_once __DIR__.'/common.php';
use MarketSim\{Derived,Warehouse};
$db=testDb();
function thrown(callable $f): ?string {try{$f();return null;}catch(MarketSim\GameError $e){return $e->tag;}}
$game=gameService($db);$now=utcNow();$suffix=bin2hex(random_bytes(4));
// game.php leaves a closed competition; reopen it at the real clock (the reports look back from UTC_TIMESTAMP()).
$t=fn(string $d)=>$now->modify($d)->format('Y-m-d H:i:s');
$db->run("UPDATE competitions SET status='active',ends_at=NULL,last_tick_at=?,next_tick_at=?,next_event_at=? WHERE id=1",[$t('+0 sec'),$t('+1 day'),$t('+1 day')]);
$ids=[];foreach(['web','api'] as $label){$name="wh_{$label}_$suffix";$ids[$label]=$game->register($name,$name,'test-warehouse-password-1',$now)['id'];}
$company=$game->snapshot($ids['web'],$now)['companies'][0];$symbol=$company['symbol'];$P=$company['reference_cents'];
bookAt($db,$symbol,MarketSim\MarketRules::tickDown($P),$P,$now);
$order=fn(string $who,int $qty)=>$game->order($ids[$who],['symbol'=>$symbol,'side'=>'buy','quantity'=>$qty,'order_type'=>'market','idempotency_key'=>"wh-$who-$suffix"],$now,$who==='api'?'api':'web');
ok($order('web',3)['status']==='filled','web market buy fills');
ok($order('api',5)['status']==='filled','agent market buy fills');

// 1. The trigger labels each side and the fact table matches the tape row by row.
$channel=$db->value("SELECT i.channel FROM trade_instructions i JOIN memberships m ON m.id=i.membership_id WHERE m.user_id={$ids['api']}");
ok($channel==='api','API order stored with channel api');
$agentBuy=(int)$db->value("SELECT COALESCE(SUM(quantity),0) FROM fact_trading_daily WHERE symbol='$symbol' AND side='buy' AND trader_type='agent'");
ok($agentBuy===5,'agent buy quantity in the fact table');
ok((int)$db->value("SELECT COALESCE(SUM(quantity),0) FROM fact_trading_daily WHERE symbol='$symbol' AND side='buy' AND trader_type='player'")>=3,'web buy counted as player');
ok(Derived::audit($db)['fact_trading_daily']===0,'fact table equals a fresh aggregation');

// 2. Reports add up to the tape.
$w=new Warehouse($db);$tape=$db->row('SELECT COUNT(*) n,SUM(quantity) q,SUM(price_cents*quantity) t FROM trade_fills WHERE competition_id=1');
$total=fn(array $r,string $flag)=>array_values(array_filter($r['rows'],fn($x)=>$x[$flag]===1))[0];
$company=$w->report(['report'=>'company']);$g=$total($company,'g1');
ok($g['turnover_cents']===(int)$tape['t']&&$g['quantity']===(int)$tape['q']&&$g['fills']===(int)$tape['n'],'ROLLUP grand total equals the tape');
$sectors=array_filter($company['rows'],fn($x)=>$x['g1']===0&&$x['g2']===1);$details=array_filter($company['rows'],fn($x)=>$x['g2']===0);
ok(array_sum(array_column($sectors,'turnover_cents'))===$g['turnover_cents']&&array_sum(array_column($details,'turnover_cents'))===$g['turnover_cents'],'sector subtotals and companies add up to the total');
$date=$w->report(['report'=>'date']);ok($total($date,'g1')['turnover_cents']===(int)$tape['t'],'date ROLLUP total equals the tape');
$cube=$w->report(['report'=>'cube']);
$all=array_values(array_filter($cube['rows'],fn($x)=>$x['g1']===1&&$x['g2']===1));
ok(count($all)===1&&$all[0]['buy_cents']===$all[0]['sell_cents']&&$all[0]['buy_cents']===(int)$tape['t'],'CUBE grand total: buys equal sells equal the tape');
$byType=array_filter($cube['rows'],fn($x)=>$x['g1']===1&&$x['g2']===0);
ok(count($byType)>=2&&array_sum(array_map(fn($x)=>$x['buy_cents']-$x['sell_cents'],$byType))===0,'CUBE grouping set (trader) nets to zero');
$agent=array_values(array_filter($byType,fn($x)=>$x['trader_type']==='agent'));ok($agent&&$agent[0]['buy_cents']===5*$P,'agent buys appear in the trader grouping set');
$sliced=$w->report(['report'=>'company','trader'=>'agent']);ok($total($sliced,'g1')['quantity']===5,'dice by buyer type');
$empty=$w->report(['report'=>'company','from'=>'2020-01-01','to'=>'2020-01-02']);ok($empty['rows']===[],'slice outside the data is empty');
ok(str_contains($cube['sql'],'WITH ROLLUP')&&str_contains($cube['sql'],'UNION ALL'),'report returns its SQL');
foreach([['report'=>'nope'],['report'=>'company','from'=>'2026-02-30'],['report'=>'company','trader'=>'whale'],['report'=>['x']]] as $bad)ok(thrown(fn()=>$w->report($bad))!==null,'rejects '.json_encode($bad));

// 3. Tampering is caught, rebuild repairs it, migrate is idempotent.
$db->exec("UPDATE fact_trading_daily SET quantity=quantity+1 WHERE symbol='$symbol' AND side='buy' AND trader_type='agent'");
ok(Derived::audit($db)['fact_trading_daily']===2,'audit catches a tampered row (missing and extra)');
Derived::rebuild($db);ok(Derived::audit($db)['fact_trading_daily']===0,'migrate sees the totals differ and rebuilds');
$before=$db->value('SELECT COUNT(*) FROM fact_trading_daily');Derived::rebuild($db);
ok($db->value('SELECT COUNT(*) FROM fact_trading_daily')===$before&&Derived::audit($db)['fact_trading_daily']===0,'second migrate changes nothing');
echo "PASS: $checks warehouse assertions\n";
