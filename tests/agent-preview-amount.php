<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/game-bootstrap.php';
$db=gameDb();if($db->query('SELECT DATABASE()')->fetchColumn()!=='market_sim_test')throw new RuntimeException('Isolated test DB only.');
$game=gameService($db);$now=utcNow();$name='preview_amount_'.bin2hex(random_bytes(5));$user=$game->register($name,$name,'isolated-preview-password',$now);$mid=null;
try{
    $snapshot=$game->snapshot($user['id'],$now);$mid=$snapshot['membership']['id'];$companies=$snapshot['companies'];usort($companies,fn($a,$b)=>$b['price_cents']<=>$a['price_cents']);$symbol=$companies[0]['symbol'];
    $engine=new MarketSim\TradingEngine($db,require dirname(__DIR__).'/config/market.php');
    $pending=$engine->preview($user['id'],['symbol'=>$symbol,'side'=>'buy','quantity'=>2,'order_type'=>'limit','limit_price_cents'=>100,'idempotency_key'=>'pending-amount-check'],utcNow());
    if($pending['expected_status']!=='pending'||$pending['estimated_amount_cents']!==200||$pending['amount_basis']!=='limit_price')throw new RuntimeException('FAIL: pending limit estimated amount must use limit, separate from current quote');
    $market=$engine->preview($user['id'],['symbol'=>$symbol,'side'=>'buy','quantity'=>1,'order_type'=>'market','idempotency_key'=>'market-amount-check'],utcNow());
    if($market['estimated_amount_cents']!==$market['quote']['price_cents']||$market['amount_basis']!=='current_quote')throw new RuntimeException('FAIL: immediately-triggered preview must use current quote');
    echo "PASS: pending limit and immediate quote amount bases are explicit and consistent\n";
}finally{
    if($mid){$db->prepare('DELETE FROM cash_ledger WHERE membership_id=?')->execute([$mid]);$db->prepare('DELETE FROM memberships WHERE id=?')->execute([$mid]);}
    $db->prepare('DELETE FROM users WHERE id=?')->execute([$user['id']]);
}
