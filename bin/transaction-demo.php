<?php
declare(strict_types=1);
// Course demo (chapter 05, transaction management): two or three real MySQL connections follow a fixed timeline so
// lost updates, strict two-phase locking, MVCC reads, deadlock detection, lock ordering and isolation levels can be
// observed. Isolated test database only; uses its own scratch table txn_demo and drops it afterwards.
// Usage: php bin/transaction-demo.php            (with MARKET_DB_CONFIG pointing at the *_test database)
require dirname(__DIR__).'/src/game-bootstrap.php';
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}

// demo => [title, expectation, roles => [[at_ms, sql], ...]]. Each role is one connection; rows A=1, B=2 start at 1000.
const DEMOS=[
 'lost_update'=>['遺失更新（沒有鎖）','兩筆交易都先讀到 1000、各扣 100 後寫回：最後應為 800',
   ['T1'=>[[0,'BEGIN'],[0,'SELECT balance FROM txn_demo WHERE id=1'],[400,'UPDATE txn_demo SET balance=:read-100 WHERE id=1'],[400,'COMMIT']],
    'T2'=>[[100,'BEGIN'],[100,'SELECT balance FROM txn_demo WHERE id=1'],[600,'UPDATE txn_demo SET balance=:read-100 WHERE id=1'],[600,'COMMIT']]]],
 'locked_update'=>['同樣流程改用 SELECT … FOR UPDATE','T2 的讀取要等 T1 提交（嚴格兩階段鎖），讀到 900 再扣：最後 800',
   ['T1'=>[[0,'BEGIN'],[0,'SELECT balance FROM txn_demo WHERE id=1 FOR UPDATE'],[400,'UPDATE txn_demo SET balance=:read-100 WHERE id=1'],[400,'COMMIT']],
    'T2'=>[[100,'BEGIN'],[100,'SELECT balance FROM txn_demo WHERE id=1 FOR UPDATE'],[100,'UPDATE txn_demo SET balance=:read-100 WHERE id=1'],[100,'COMMIT']]]],
 'strict_2pl_mvcc'=>['嚴格兩階段鎖與 MVCC','T1 改成 500 後到 800 ms 才提交。T2 一般讀取不等待、讀到舊值 1000；加共享鎖的讀取要等到 T1 提交，讀到 500',
   ['T1'=>[[0,'BEGIN'],[0,'UPDATE txn_demo SET balance=500 WHERE id=1'],[800,'COMMIT']],
    'T2'=>[[200,'BEGIN'],[200,'SELECT balance FROM txn_demo WHERE id=1'],[300,'SELECT balance FROM txn_demo WHERE id=1 FOR SHARE'],[300,'COMMIT']]]],
 'deadlock'=>['死結：加鎖順序相反','T1 鎖 A 再要 B，T2 鎖 B 再要 A。InnoDB 偵測到循環等待，回滾其中一筆（錯誤 1213），另一筆繼續',
   ['T1'=>[[0,'BEGIN'],[0,'SELECT balance FROM txn_demo WHERE id=1 FOR UPDATE'],[300,'SELECT balance FROM txn_demo WHERE id=2 FOR UPDATE'],[300,'COMMIT']],
    'T2'=>[[100,'BEGIN'],[100,'SELECT balance FROM txn_demo WHERE id=2 FOR UPDATE'],[500,'SELECT balance FROM txn_demo WHERE id=1 FOR UPDATE'],[500,'COMMIT']]]],
 'ordered_locks'=>['本專案的做法：固定加鎖順序','兩筆交易都先鎖 A 再鎖 B（如同先鎖市場、再鎖會員）：T2 只是排隊等待，不會死結',
   ['T1'=>[[0,'BEGIN'],[0,'SELECT balance FROM txn_demo WHERE id=1 FOR UPDATE'],[300,'SELECT balance FROM txn_demo WHERE id=2 FOR UPDATE'],[600,'COMMIT']],
    'T2'=>[[100,'BEGIN'],[100,'SELECT balance FROM txn_demo WHERE id=1 FOR UPDATE'],[100,'SELECT balance FROM txn_demo WHERE id=2 FOR UPDATE'],[100,'COMMIT']]]],
 'dirty_read'=>['隔離等級：髒讀','T1 改成 1 但最後回滾。READ UNCOMMITTED 讀到未提交的 1；READ COMMITTED 讀到 1000',
   ['T1'=>[[0,'BEGIN'],[0,'UPDATE txn_demo SET balance=1 WHERE id=1'],[600,'ROLLBACK']],
    'RU'=>[[0,'SET SESSION TRANSACTION ISOLATION LEVEL READ UNCOMMITTED'],[200,'SELECT balance FROM txn_demo WHERE id=1']],
    'RC'=>[[0,'SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED'],[200,'SELECT balance FROM txn_demo WHERE id=1']]]],
 'non_repeatable'=>['隔離等級：不可重複讀','同一交易讀兩次，中間 T1 改成 700 並提交。READ COMMITTED 第二次讀到 700；REPEATABLE READ（InnoDB 預設）兩次都是 1000',
   ['T1'=>[[200,'UPDATE txn_demo SET balance=700 WHERE id=1']],
    'RC'=>[[0,'SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED'],[0,'BEGIN'],[0,'SELECT balance FROM txn_demo WHERE id=1'],[400,'SELECT balance FROM txn_demo WHERE id=1'],[400,'COMMIT']],
    'RR'=>[[0,'SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ'],[0,'BEGIN'],[0,'SELECT balance FROM txn_demo WHERE id=1'],[400,'SELECT balance FROM txn_demo WHERE id=1'],[400,'COMMIT']]]],
];

$db=gameDb();
if(!str_ends_with((string)$db->query('SELECT DATABASE()')->fetchColumn(),'_test'))exit("Isolated *_test database only.\n");

if(($argv[1]??'')==='--worker'){
    // Child: one connection, one role. Prints one JSON line per statement with start/end times relative to $start.
    [, , $demo, $role, $start]=$argv;$start=(float)$start;$db->exec('SET SESSION innodb_lock_wait_timeout=5');$read=null;
    foreach(DEMOS[$demo][2][$role] as [$at,$sql]){
        $wait=$start+$at/1000-microtime(true);if($wait>0)usleep((int)($wait*1e6));
        $sql=str_replace(':read',(string)$read,$sql);$t0=microtime(true);
        try{
            if(str_starts_with($sql,'SELECT')){$read=(int)$db->query($sql)->fetchColumn();$out=$read;}else{$db->exec($sql);$out=null;}
            $error=null;
        }catch(PDOException $e){$error=($e->errorInfo[1]??'').' '.preg_replace('/^SQLSTATE\[\w+\]: [^:]+: \d+ /','',$e->getMessage());$out=null;}
        echo json_encode(['role'=>$role,'sql'=>$sql,'start'=>round(($t0-$start)*1000),'end'=>round((microtime(true)-$start)*1000),'value'=>$out,'error'=>$error],JSON_UNESCAPED_UNICODE),"\n";
        if($error)break;// the server already rolled this transaction back
    }
    exit(0);
}

$db->exec('CREATE TABLE IF NOT EXISTS txn_demo (id INT PRIMARY KEY, balance INT NOT NULL) ENGINE=InnoDB');
$only=$argv[1]??null;
try{
    foreach(DEMOS as $name=>[$title,$expect,$roles]){
        if($only!==null&&$only!==$name)continue;
        $db->exec('DELETE FROM txn_demo');$db->exec('INSERT INTO txn_demo VALUES(1,1000),(2,1000)');
        $start=microtime(true)+0.5;$procs=[];
        foreach(array_keys($roles) as $role){
            $procs[$role]=proc_open([PHP_BINARY,__FILE__,'--worker',$name,$role,sprintf('%.6f',$start)],[1=>['pipe','w'],2=>['pipe','w']],$pipes);
            $procs[$role]=[$procs[$role],$pipes];
        }
        $events=[];
        foreach($procs as $role=>[$p,$pipes]){
            foreach(explode("\n",trim(stream_get_contents($pipes[1]))) as $line)if($line!=='')$events[]=json_decode($line,true);
            $err=trim(stream_get_contents($pipes[2]));if($err!=='')fwrite(STDERR,"$role: $err\n");proc_close($p);
        }
        usort($events,fn($a,$b)=>[$a['start'],$a['role']]<=>[$b['start'],$b['role']]);
        echo "\n== $title\n   預期：$expect\n";
        foreach($events as $e){
            $waited=$e['end']-$e['start'];
            printf("   %4d–%4d ms  %-3s %-62s %s%s\n",$e['start'],$e['end'],$e['role'],$e['sql'],
                $e['error']?'✗ '.$e['error']:($e['value']!==null?'→ '.$e['value']:'ok'),$waited>=50?"（等待 {$waited} ms）":'');
        }
        $final=$db->query('SELECT GROUP_CONCAT(CONCAT(CASE id WHEN 1 THEN \'A\' ELSE \'B\' END,\'=\',balance) ORDER BY id) FROM txn_demo')->fetchColumn();
        echo "   結果：$final\n";
    }
}finally{$db->exec('DROP TABLE IF EXISTS txn_demo');}
