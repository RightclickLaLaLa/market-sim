<?php
declare(strict_types=1);
/* 測試共用工具：檢查、測試資料庫、開市、測試網站、指定掛單價格。 */
require_once dirname(__DIR__).'/src/game-bootstrap.php';
$checks=0;

/** 檢查一件事，不成立就停下來。 */
function ok(bool $true,string $label): void {global $checks;if(!$true)throw new RuntimeException('FAIL: '.$label);$checks++;}
/** 這個動作必須被拒絕，而且錯誤代號要對。 */
function denied(callable $call,string $tag,?int $status=null): void {
    try{$call();}catch(MarketSim\GameError|MarketSim\HistoryIntervalError $e){ok($e->tag===$tag&&($status===null||$e->status===$status),"expected $tag, got {$e->tag}");return;}
    throw new RuntimeException('Expected '.$tag);
}
/** 只准連到名稱是 _test 結尾的資料庫，避免弄到正式資料。 */
function testDb(): MarketSim\Db {
    $db=gameDb();if(!str_ends_with((string)$db->value('SELECT DATABASE()'),'_test'))throw new RuntimeException('Isolated _test database only.');
    return $db;
}
function marketConfig(): array {return require dirname(__DIR__).'/config/market.php';}
/** 開市，時間停在 2026-11-17 00:00（UTC），一天內不會有新報價，價格才固定。 */
function openMarket(PDO $db): void {
    $db->exec("UPDATE competitions SET status='active',ends_at=NULL,lively_until=NULL,last_tick_at='2026-11-17 00:00:00',next_tick_at='2026-11-18 00:00:00',next_event_at='2026-11-18 00:00:00' WHERE id=1");
}
/** 開一個連測試資料庫的網站，回傳網址；測試結束自動關掉。 */
function webServer(?string $router=null): string {
    if($file=getenv('MARKET_DB_CONFIG'))putenv('MARKET_DB_CONFIG='.realpath($file));
    $port=random_int(19000,29000);$root=dirname(__DIR__);
    $server=proc_open([PHP_BINARY,'-S','127.0.0.1:'.$port,'-t',$root.'/public',...($router?[$router]:[])],[['pipe','r'],['file','NUL','a'],['file','NUL','a']],$pipes,$root);
    register_shutdown_function(function()use($server){proc_terminate($server);proc_close($server);});
    for($i=0;$i<40;$i++){if($s=@fsockopen('127.0.0.1',$port,$a,$b,.1)){fclose($s);break;}usleep(100000);}
    return "http://127.0.0.1:$port";
}
/** 送一個請求，不跟隨轉址；回傳 [狀態碼, JSON 內容, 標頭, 原始文字, cookie]。 */
function http(string $method,string $url,array|string|null $body=null,array $headers=[]): array {
    if(is_array($body)){$body=json_encode($body);$headers+=['Content-Type'=>'application/json'];}
    $lines=array_map(fn($k,$v)=>"$k: $v",array_keys($headers),$headers);
    $raw=file_get_contents($url,false,stream_context_create(['http'=>['method'=>$method,'header'=>implode("\r\n",$lines),'content'=>$body??'','ignore_errors'=>true,'follow_location'=>0,'timeout'=>10]]));
    $out=[];$cookies=[];
    foreach($http_response_header as $line){
        if(preg_match('/^Set-Cookie:\s*([^=]+)=([^;]*)/i',$line,$c))$cookies[$c[1]]=$c[2];
        if(str_contains($line,':')){[$k,$v]=explode(':',$line,2);$out[strtolower($k)]=trim($v);}
    }
    return [(int)explode(' ',$http_response_header[0])[1],json_decode($raw,true),$out,$raw,$cookies];
}
/** 開測試網站，回傳呼叫 Agent API 的函式：$api(方法, 金鑰, 內容, 網址參數)。 */
function agentApi(string $path='/agent-api.php'): callable {
    $site=webServer();
    return fn(string $method,?string $token=null,array|string|null $body=null,string $query='')=>http($method,$site.$path.$query,$body,['Content-Type'=>'application/json']+($token?['Authorization'=>"Bearer $token"]:[]));
}
/** 刪掉測試帳號和它留下的金鑰、紀錄、市場事件。 */
function deleteUsers(PDO $db,array $ids): void {
    foreach($ids as $id)foreach(['event_impacts WHERE event_id IN (SELECT id FROM game_events WHERE actor_user_id=?)','game_events WHERE actor_user_id=?','audit_log WHERE user_id=?','api_keys WHERE user_id=?','users WHERE id=?'] as $rows)$db->run("DELETE FROM $rows",[$id]);
}
/** 把造市商在一檔股票的掛單換成指定的買價和賣價。價格要符合台股升降單位。 */
function bookAt(PDO $db,string $symbol,?int $bid,?int $ask,DateTimeImmutable $now,int $qty=1000): void {
    $mm=marketMaker($db);
    // 造市商掛在別檔的買單會卡住現金，先取消。
    $db->run("UPDATE trade_instructions SET status='cancelled',reserved_cash_cents=0,completed_at=UTC_TIMESTAMP(),reason='requote' WHERE membership_id=? AND symbol<>? AND side='buy' AND status='pending'",[$mm,$symbol]);
    $askQty=min($qty,(int)$db->value('SELECT quantity FROM positions WHERE membership_id=? AND symbol=?',[$mm,$symbol])); // 只能賣手上有的
    bookLevels($db,$symbol,$bid===null?[]:[$bid=>$qty],$ask===null||$askQty<1?[]:[$ask=>$askQty],$now);
}
/** 同上，但可以一次掛很多檔價位（價格 => 數量）。 */
function bookLevels(PDO $db,string $symbol,array $bids,array $asks,DateTimeImmutable $now): void {
    $pairs=fn(array $levels)=>array_map(null,array_keys($levels),array_values($levels));
    $db->tx(function()use($db,$symbol,$bids,$asks,$now,$pairs){
        $db->lockMarket();$batch=(int)$db->value('SELECT id FROM market_batches WHERE competition_id=1 ORDER BY slot_at DESC LIMIT 1');
        (new MarketSim\TradingEngine($db,marketConfig()))->requote(marketMaker($db),$symbol,['buy'=>$pairs($bids),'sell'=>$pairs($asks)],$batch,$now);
    });
}
function marketMaker(PDO $db): int {return (int)$db->value("SELECT m.id FROM users u JOIN memberships m ON m.user_id=u.id AND m.competition_id=1 WHERE u.bot_kind='market_maker'");}
/** 清掉所有機器人的掛單，只留玩家的。 */
function bookClear(PDO $db,DateTimeImmutable $now): void {
    $db->run("UPDATE trade_instructions i JOIN memberships m ON m.id=i.membership_id JOIN users u ON u.id=m.user_id SET i.status='cancelled',i.reserved_cash_cents=0,i.reason='test_clear',i.completed_at=? WHERE u.role='bot' AND i.status='pending'",[$now->format('Y-m-d H:i:s')]);
}
/** 帳目稽核全部是 0 才算乾淨。 */
function auditClean(PDO $db): bool {
    $bad=array_filter(MarketSim\IntegrityAudit::run($db));
    if($bad)fwrite(STDERR,'integrity audit: '.json_encode($bad)."\n");
    return $bad===[];
}
