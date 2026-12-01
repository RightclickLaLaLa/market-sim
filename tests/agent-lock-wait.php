<?php
declare(strict_types=1);
$config=require getenv('MARKET_DB_CONFIG');if($config['database']!=='market_sim_test')throw new RuntimeException('Only market_sim_test is permitted.');
if(($argv[1]??'')==='child'){
    require dirname(__DIR__).'/src/game-bootstrap.php';
    $db=gameDb();$engine=new MarketSim\TradingEngine($db,require dirname(__DIR__).'/config/market.php');
    echo "READY\n";flush();
    try{$engine->order((int)$argv[2],['symbol'=>$argv[3],'side'=>'buy','quantity'=>1,'idempotency_key'=>$argv[4]],new DateTimeImmutable('2026-11-17T00:00:00Z'));echo "accepted\n";}
    catch(MarketSim\GameError $e){echo $e->tag."\n";}
    exit;
}
require __DIR__.'/agent-onboarding.php';
foreach(['competition_closed','stale_market'] as $reason){
    $db->exec("UPDATE competitions SET status='active',ends_at=".($reason==='competition_closed'?"'2026-11-17 00:00:01'":"NULL").",last_tick_at=".($reason==='stale_market'?"'2026-11-16 23:59:41'":"'2026-11-17 00:00:00'")." WHERE id=1");
    $before=state();$db->beginTransaction();$db->query('SELECT id FROM competitions WHERE id=1 FOR UPDATE');
    $child=proc_open([PHP_BINARY,__FILE__,'child',(string)$user['id'],$symbol,'lock-wait-'.$reason],[['pipe','r'],['pipe','w'],['pipe','w']],$pipes,dirname(__DIR__));
    try{
        ok(trim(fgets($pipes[1]))==='READY','child ready');usleep(2250000);$db->commit();$out=trim(stream_get_contents($pipes[1]));$err=stream_get_contents($pipes[2]);
        foreach($pipes as $pipe)fclose($pipe);$exit=proc_close($child);$child=null;
        ok($exit===0&&$err===''&&$out===$reason,'blocked new order revalidates '.$reason);ok(state()===$before,'blocked failure performs zero writes');
    }finally{if($db->inTransaction())$db->rollBack();if(is_resource($child)){proc_terminate($child);proc_close($child);}}
}
$db->exec("UPDATE competitions SET status='active',ends_at=NULL,last_tick_at='2026-11-17 00:00:00' WHERE id=1");$i=array_replace($input,['idempotency_key'=>'lock-replay-current','order_type'=>'limit','limit_price_cents'=>100]);$old=$engine->order($user['id'],$i,$now);$db->exec("UPDATE competitions SET ends_at='2026-11-16 23:59:59' WHERE id=1");ok($engine->order($user['id'],$i,$now)['instruction_id']===$old['instruction_id'],'existing current replay bypasses expired deadline');
echo "PASS: $checks lock-wait assertions including onboarding baseline\n";
