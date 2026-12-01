<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/game-bootstrap.php';
$db=gameDb();
if(!str_ends_with((string)$db->query('SELECT DATABASE()')->fetchColumn(),'_test'))throw new RuntimeException('Isolated test DB only.');
$ids=[];$server=null;$pipes=[];$checks=0;
function verifyTradingApi(bool $ok,string $label):void {global $checks;if(!$ok)throw new RuntimeException('FAIL: '.$label);$checks++;}
try{
    $game=gameService($db);$now=utcNow();$suffix=bin2hex(random_bytes(6));
    foreach(['a','b'] as $label){$name='api_trade_'.$label.'_'.$suffix;$ids[]=$game->register($name,$name,'test-api-password-123',$now)['id'];}
    $keys=new MarketSim\ApiKeys($db);$read=$keys->create($ids[0],'read','read')['token'];$trade=$keys->create($ids[0],'trade','trade')['token'];$other=$keys->create($ids[1],'other','trade')['token'];
    $snapshot=$game->snapshot($ids[0],$now);$company=$snapshot['companies'][0];
    $port=random_int(24000,28000);
    $server=proc_open([PHP_BINARY,'-S','127.0.0.1:'.$port,'-t',dirname(__DIR__).'/public'],[['pipe','r'],['pipe','w'],['pipe','w']],$pipes);
    for($i=0;$i<40;$i++){$socket=@fsockopen('127.0.0.1',$port,$errno,$errstr,.1);if($socket){fclose($socket);break;}usleep(100000);}
    $request=static function(string $method,string $token,?array $data=null,string $query='')use($port):array{
        $opts=['method'=>$method,'header'=>"Content-Type: application/json\r\nAuthorization: Bearer ".$token."\r\n",'ignore_errors'=>true,'timeout'=>5];
        if($data!==null)$opts['content']=json_encode($data,JSON_THROW_ON_ERROR);
        $raw=file_get_contents('http://127.0.0.1:'.$port.'/agent-api.php'.$query,false,stream_context_create(['http'=>$opts]));
        preg_match('/^HTTP\/\S+ (\d+)/',$http_response_header[0],$matches);
        return [(int)$matches[1],json_decode($raw,true,512,JSON_THROW_ON_ERROR)];
    };
    [$status,$result]=$request('GET',$read,null,'?resource=instructions');
    verifyTradingApi($status===200&&$result['instructions']===[],'read instructions resource');
    $input=['action'=>'order','symbol'=>$company['symbol'],'side'=>'buy','quantity'=>2,'order_type'=>'limit','limit_price_cents'=>max(100,intdiv($company['price_cents'],2)),'idempotency_key'=>'api-limit-'.$suffix];
    [$status,$result]=$request('POST',$trade,$input);
    verifyTradingApi($status===200&&$result['order']['status']==='pending','limit request returns pending');$instruction=$result['order']['instruction_id'];
    [$status,$retry]=$request('POST',$trade,$input);
    verifyTradingApi($status===200&&$retry['order']['instruction_id']===$instruction,'pending idempotent retry');
    [$status,$result]=$request('POST',$trade,array_replace($input,['quantity'=>3]));
    verifyTradingApi($status===409&&$result['code']==='key_conflict','pending key conflict');
    [$status,$result]=$request('GET',$read,null,'?resource=instructions');
    verifyTradingApi($status===200&&count($result['instructions'])===1&&$result['instructions'][0]['id']===$instruction,'instruction list');
    [$status,$result]=$request('POST',$read,['action'=>'cancel_order','instruction_id'=>$instruction]);
    verifyTradingApi($status===403&&$result['code']==='insufficient_scope','read cannot cancel');
    [$status,$result]=$request('POST',$other,['action'=>'cancel_order','instruction_id'=>$instruction]);
    verifyTradingApi($status===404,'cannot cancel another owner');
    foreach([1,2] as $attempt){[$status,$result]=$request('POST',$trade,['action'=>'cancel_order','instruction_id'=>$instruction]);verifyTradingApi($status===200&&$result['instruction']['status']==='cancelled','safe repeated cancellation '.$attempt);}
    foreach(['short','cover'] as $side){
        [$status,$result]=$request('POST',$trade,['action'=>'order','symbol'=>$company['symbol'],'side'=>$side,'quantity'=>1,'order_type'=>'market','idempotency_key'=>'api-'.$side.'-'.$suffix]);
        verifyTradingApi($status===200&&$result['order']['status']==='filled'&&is_int($result['order']['id']),'agent '.$side.' execution');
    }
    [$status,$result]=$request('GET',$read,null,'?resource=portfolio');
    verifyTradingApi($status===200&&$result['portfolio']['equity_cents']===10000000&&$result['portfolio']['available_cash_cents']===10000000,'API short and cover preserve equity at same quote');
    verifyTradingApi((int)$db->query("SELECT COUNT(*) FROM agent_audit WHERE resource='order' AND status_code=200 AND order_id IS NULL")->fetchColumn()>0,'pending instructions audited without execution foreign key');
    echo "PASS: $checks trading API assertions\n";
}finally{
    if(is_resource($server)){proc_terminate($server);foreach($pipes as $pipe)fclose($pipe);proc_close($server);}
    foreach($ids as $id){
        $db->prepare('DELETE FROM agent_audit WHERE user_id=?')->execute([$id]);$db->prepare('DELETE FROM api_keys WHERE user_id=?')->execute([$id]);
        $q=$db->prepare('SELECT id FROM memberships WHERE user_id=?');$q->execute([$id]);
        foreach($q->fetchAll(PDO::FETCH_COLUMN) as $mid){
            foreach(['cash_ledger','trade_instructions','short_positions','positions','orders','final_results'] as $table)$db->prepare('DELETE FROM '.$table.' WHERE membership_id=?')->execute([$mid]);
        }
        $db->prepare('DELETE FROM memberships WHERE user_id=?')->execute([$id]);$db->prepare('DELETE FROM users WHERE id=?')->execute([$id]);
    }
}
