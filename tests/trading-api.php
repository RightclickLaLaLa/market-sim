<?php
declare(strict_types=1);
require_once __DIR__.'/common.php';
$db=testDb();
$ids=[];try{
    $game=gameService($db);$now=utcNow();$suffix=bin2hex(random_bytes(6));
    foreach(['a','b'] as $label){$name='api_trade_'.$label.'_'.$suffix;$ids[]=$game->register($name,$name,'test-api-password-123',$now)['id'];}
    $keys=new MarketSim\ApiKeys($db);$read=$keys->create($ids[0],'read','read')['token'];$trade=$keys->create($ids[0],'trade','trade')['token'];$other=$keys->create($ids[1],'other','trade')['token'];
    $snapshot=$game->snapshot($ids[0],$now);$company=$snapshot['companies'][0];
    $P=$company['reference_cents'];bookAt($db,$company['symbol'],$P,$P,$now);
    $request=agentApi();
    [$status,$result]=$request('GET',$read,null,'?resource=instructions');
    ok($status===200&&$result['instructions']===[],'read instructions resource');
    $input=['action'=>'order','symbol'=>$company['symbol'],'side'=>'buy','quantity'=>2,'order_type'=>'limit','limit_price_cents'=>$company['limit_down_cents'],'idempotency_key'=>'api-limit-'.$suffix];
    [$status,$result]=$request('POST',$trade,$input);
    ok($status===200&&$result['order']['status']==='pending','limit request returns pending');$instruction=$result['order']['instruction_id'];
    [$status,$retry]=$request('POST',$trade,$input);
    ok($status===200&&$retry['order']['instruction_id']===$instruction,'pending idempotent retry');
    [$status,$result]=$request('POST',$trade,array_replace($input,['quantity'=>3]));
    ok($status===409&&$result['code']==='key_conflict','pending key conflict');
    [$status,$result]=$request('GET',$read,null,'?resource=instructions');
    ok($status===200&&count($result['instructions'])===1&&$result['instructions'][0]['id']===$instruction,'instruction list');
    [$status,$result]=$request('POST',$read,['action'=>'cancel_order','instruction_id'=>$instruction]);
    ok($status===403&&$result['code']==='insufficient_scope','read cannot cancel');
    [$status,$result]=$request('POST',$other,['action'=>'cancel_order','instruction_id'=>$instruction]);
    ok($status===404,'cannot cancel another owner');
    foreach([1,2] as $attempt){[$status,$result]=$request('POST',$trade,['action'=>'cancel_order','instruction_id'=>$instruction]);ok($status===200&&$result['instruction']['status']==='cancelled','safe repeated cancellation '.$attempt);}
    foreach(['short','cover'] as $side){
        [$status,$result]=$request('POST',$trade,['action'=>'order','symbol'=>$company['symbol'],'side'=>$side,'quantity'=>1,'order_type'=>'market','idempotency_key'=>'api-'.$side.'-'.$suffix]);
        ok($status===200&&$result['order']['status']==='filled'&&is_int($result['order']['id']),'agent '.$side.' execution');
    }
    [$status,$result]=$request('GET',$read,null,'?resource=portfolio');
    ok($status===200&&$result['portfolio']['equity_cents']===10000000-2*MarketSim\MarketRules::fee($P)&&$result['portfolio']['available_cash_cents']===10000000-2*MarketSim\MarketRules::fee($P),'API short and cover at one price cost only the two fees');
    ok((int)$db->value("SELECT COUNT(*) FROM audit_log WHERE category='agent' AND JSON_UNQUOTE(JSON_EXTRACT(meta,'$.resource'))='order' AND JSON_EXTRACT(meta,'$.status_code')=200 AND order_id IS NULL")>0,'pending instructions audited without execution foreign key');
    echo "PASS: $checks trading API assertions\n";
}finally{foreach($ids as $id)foreach(['audit_log','api_keys'] as $t)$db->run("DELETE FROM $t WHERE user_id=?",[$id]);}
