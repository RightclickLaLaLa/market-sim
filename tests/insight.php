<?php
declare(strict_types=1);
// The company page: statements worked out from config, who holds a stock, and who bought and sold in the last hour.
$config=require getenv('MARKET_DB_CONFIG');
if($config['database']!=='market_sim_test')throw new RuntimeException('Only market_sim_test is permitted.');
require __DIR__.'/game.php';
require_once __DIR__.'/book-fixture.php';
use MarketSim\{CompanyFundamentals,GameError,MarketInsight};
$market=require dirname(__DIR__).'/config/market.php';
CompanyFundamentals::migrate($db);CompanyFundamentals::sync($db,$market);$count=fn(string $t)=>(int)$db->query("SELECT COUNT(*) FROM $t")->fetchColumn();
$before=[$count('company_financials'),$count('company_products'),$count('company_dividends')];CompanyFundamentals::sync($db,$market);
ok($before===[$count('company_financials'),$count('company_products'),$count('company_dividends')],'running the setup twice changes nothing');
foreach($market['companies'] as $symbol=>$c){
    $r=CompanyFundamentals::read($db,$symbol);ok($r['tagline']!==''&&array_sum(array_column($r['products'],'revenue_pct'))===100,"$symbol: products add up to 100%");
    ok(count($r['quarters'])===5&&$r['quarters'][0]['label']==='2026 Q3'&&$r['quarters'][4]['label']==='2025 Q3',"$symbol: the last five quarters, newest first");
    $q=$r['quarters'];$year=array_sum(array_column(array_slice($q,0,4),'revenue_cents'));ok($q[0]['revenue_4q_cents']===$year,"$symbol: four quarters add up");
    ok(abs($q[0]['revenue_yoy_pct']-($q[0]['revenue_cents']/$q[4]['revenue_cents']-1)*100)<.06,"$symbol: yearly growth compares with the same quarter a year before");
    for($i=0;$i<4;$i++){$kept=$q[$i]['net_income_cents']>0?$q[$i]['net_income_cents']*(100-$c['about']['payout_pct'])/100:$q[$i]['net_income_cents'];ok(abs($q[$i]['equity_cents']-$q[$i+1]['equity_cents']-$kept)<=1,"$symbol: equity grows by the profit that is kept");}
    foreach($q as $x)ok($x['assets_cents']-$x['liabilities_cents']===$x['equity_cents']&&($x['gross_profit_cents']===null||$x['gross_profit_cents']<$x['revenue_cents']),"$symbol: the statement is consistent");
    ok(($r['eps_4q_cents']>0)===($c['about']['margin_pct']>0),"$symbol: profit or loss as configured");if($r['eps_4q_cents']<0)ok($r['dividends'][0]['per_share_cents']==0,"$symbol: no dividend from a loss");
}
$db->exec("UPDATE competitions SET status='active',ends_at=NULL,last_tick_at='2026-11-17 00:00:00',next_tick_at='2026-11-18 00:00:00',next_event_at='2026-11-18 00:00:00' WHERE id=1");
$now=new DateTimeImmutable('2026-11-17T00:00:00Z');$c=$game->snapshot(null,$now)['companies'][1];$symbol=$c['symbol'];$P=$c['reference_cents'];$T=MarketSim\MarketRules::tick($P);
bookAt($db,$symbol,$P-$T,$P,$now,500);$players=[];foreach(['insight_a'=>30,'insight_b'=>50] as $name=>$quantity){$players[$name]=$game->register($name,$name,'test-password',$now)['id'];$game->order($players[$name],['symbol'=>$symbol,'side'=>'buy','quantity'=>$quantity,'order_type'=>'market','time_in_force'=>'IOC','idempotency_key'=>'insight-'.$name],$now);}
$game->order($players['insight_b'],['symbol'=>$symbol,'side'=>'sell','quantity'=>5,'order_type'=>'market','time_in_force'=>'IOC','idempotency_key'=>'insight-sell-1'],$now);
$r=(new MarketInsight($db))->read($symbol,$now);
$top=array_values(array_filter($r['holders']['top'],fn($x)=>str_starts_with($x['name'],'insight_')));ok(array_column($top,'name')===['insight_b','insight_a']&&array_column($top,'quantity')===[45,30]&&$top[0]['place']<$top[1]['place'],'holders by shares held');
ok(!array_filter($r['holders']['top'],fn($x)=>in_array($x['name'],array_column($market['bots']??[],'name'),true)),'market bots are not holders');
$last=$r['activity'][0];ok([$last['name'],$last['side'],$last['quantity'],$last['amount_cents']]===['insight_b','sell',5,5*($P-$T)],'the newest trade comes first');
$flow=array_column($r['flow'],null,'kind');ok($flow['player']['bought_cents']>=80*$P&&$flow['player']['sold_cents']>=5*($P-$T)&&$flow['market_maker']['sold_cents']>=80*$P,'both sides of a trade are counted');
$game->order($players['insight_a'],['symbol'=>$symbol,'side'=>'buy','quantity'=>40,'order_type'=>'market','time_in_force'=>'IOC','idempotency_key'=>'insight-more-1'],$now);$insight=new MarketInsight($db);$insight->changed($symbol);$again=array_values(array_filter($insight->read($symbol,$now)['holders']['top'],fn($x)=>str_starts_with($x['name'],'insight_')));ok($again[0]['name']==='insight_a'&&$again[0]['quantity']===70,'a new order is visible at once');
ok($r['record']===null||$r['record']['high_cents']>=$r['record']['low_cents'],'record high and low');
$index=(new MarketInsight($db))->read('TIDE',$now);ok([$index['activity'][0]['name'],$index['activity'][0]['side']]===['insight_a','buy']&&!isset($index['company']),'the index shows what everyone did');
try{(new MarketInsight($db))->read('NONE',$now);ok(false,'unknown stock');}catch(GameError $e){ok($e->tag==='unknown_symbol','unknown stock');}
ok(!preg_match('/"(cash|username|password|email)/',str_replace('"cash_cents"','',json_encode($r))),'no account data');
echo "PASS: company page\n";
