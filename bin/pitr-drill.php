<?php
declare(strict_types=1);
// Point-in-time recovery drill (course chapter 05, log-based recovery). Isolated *_test database only.
//   1. trade for a while, take a full backup (mysqldump --single-transaction, an MVCC snapshot)
//   2. keep trading, record a CHECKSUM TABLE of every table ("the truth"), then drop three tables by mistake
//   3. restore the backup and REDO every committed change from the binary log up to just before the mistake
//   4. every table, including the trigger-maintained summaries, must match the truth again
// The application account has no BINLOG_ADMIN/REPLICATION_APPLIER privilege, so the drill decodes the row events
// (mysqlbinlog --verbose) and re-applies them as ordinary INSERT/UPDATE/DELETE, one binlog transaction at a time.
// Summary tables are skipped: their triggers rebuild them while the base rows are replayed.
// Usage: php bin/pitr-drill.php [ticks=40]
require dirname(__DIR__).'/src/game-bootstrap.php';
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
const DERIVED=['price_bars_1m','price_bars_1h','fill_volume_1m','fact_trading_daily','dim_date'];

$config=require(getenv('MARKET_DB_CONFIG')?:dirname(__DIR__).'/storage/db.local.php');
$db=gameDb();$schema=(string)$db->query('SELECT DATABASE()')->fetchColumn();
if(!str_ends_with($schema,'_test'))exit("Isolated *_test database only.\n");
$root=dirname(__DIR__,3).'/work/runtime';$bin=glob($root.'/mysql/mysql-*/bin')[0]??exit("MySQL client tools not found under $root\n");
$dataDir=rtrim(str_replace('\\','/',(string)$db->query('SELECT @@datadir')->fetchColumn()),'/');
$base=str_replace('\\','/',(string)$db->query('SELECT @@log_bin_basename')->fetchColumn());
$ticks=(int)($argv[1]??40);$taipei=new DateTimeZone('Asia/Taipei');$clock=fn()=>(new DateTimeImmutable('now',$taipei))->format('Y-m-d H:i:s');
$step=fn(string $s)=>printf("[%s] %s\n",date('H:i:s'),$s);
putenv('MYSQL_PWD='.$config['password']);
$client=fn(string $exe)=>[$bin.'/'.$exe,'-h',$config['host'],'-P',(string)$config['port'],'-u',$config['user']];
$run=function(array $cmd,?string $in=null,?string $out=null){
    $spec=[0=>$in?['file',$in,'r']:['pipe','r'],1=>$out?['file',$out,'w']:['pipe','w'],2=>['pipe','w']];
    $p=proc_open($cmd,$spec,$pipes);if(!$in)fclose($pipes[0]);$stdout=$out?'':stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);$code=proc_close($p);
    if($code!==0)throw new RuntimeException(basename($cmd[0])." failed ($code): $err");return $stdout;
};
$tables=fn()=>$db->query("SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_type='BASE TABLE' ORDER BY table_name")->fetchAll(PDO::FETCH_COLUMN);
$checksum=function()use($db,$tables){$out=[];foreach($db->query('CHECKSUM TABLE '.implode(',',array_map(fn($t)=>"`$t`",$tables()))) as $r)$out[substr($r['Table'],strpos($r['Table'],'.')+1)]=$r['Checksum'];return $out;};
$game=gameService($db);$now=new DateTimeImmutable('now',new DateTimeZone('UTC'));
$db->exec("UPDATE competitions SET status='active',ends_at=NULL,last_tick_at=UTC_TIMESTAMP(),next_tick_at=UTC_TIMESTAMP(),next_event_at=UTC_TIMESTAMP() WHERE id=1");
$trade=function(int $from,int $n)use($game,$now){for($k=$from;$k<$from+$n;$k++)$game->tick($now->modify('+'.($k*5).' seconds'));};

$step("phase 1: $ticks ticks");$trade(0,$ticks);
sleep(1);$backup=dirname(__DIR__).'/storage/pitr-backup.sql';
$step('full backup (mysqldump --single-transaction)');
$run([...$client('mysqldump.exe'),'--single-transaction','--routines','--triggers','--no-tablespaces','--skip-dump-date',$schema],null,$backup);
sleep(1);$t0=$clock();sleep(1);// binlog times have one-second resolution: nothing happens in the second of $t0
$step("phase 2 after the backup (binlog from $t0): $ticks ticks and two player orders");$trade($ticks,$ticks);
$user=(int)$db->query("SELECT u.id FROM users u JOIN memberships m ON m.user_id=u.id WHERE u.role<>'bot' ORDER BY u.id LIMIT 1")->fetchColumn();
if($user){$snap=$game->snapshot($user,$now->modify('+'.(2*$ticks*5).' seconds'));$sym=$snap['companies'][0]['symbol'];
    foreach(['web','api'] as $ch){try{$game->order($user,['symbol'=>$sym,'side'=>'buy','quantity'=>1,'order_type'=>'market','idempotency_key'=>'pitr-'.$ch.'-'.bin2hex(random_bytes(4))],$now->modify('+'.(2*$ticks*5).' seconds'),$ch);}catch(Throwable $e){echo "  ($ch order skipped: {$e->getMessage()})\n";}}}
$truth=$checksum();$fills=(int)$db->query('SELECT COUNT(*) FROM trade_fills')->fetchColumn();
sleep(1);$disaster=$clock();sleep(1);
$step("$disaster: by mistake DROP TABLE orders, cash_ledger, trade_fills ($fills fills)");
$db->exec('SET FOREIGN_KEY_CHECKS=0');$db->exec('DROP TABLE orders,cash_ledger,trade_fills');$db->exec('SET FOREIGN_KEY_CHECKS=1');

$started=microtime(true);
$step('restore the backup');$run([...$client('mysql.exe'),'--default-character-set=utf8mb4',$schema],$backup);$restored=microtime(true);
$lost=count(array_filter($checksum(),fn($v,$t)=>$truth[$t]!==$v,ARRAY_FILTER_USE_BOTH));
echo "  backup alone: $lost of ".count($truth)." tables still differ from before the mistake (phase 2 is missing)\n";$restored=microtime(true);
$files=array_values(array_filter(array_map(fn($l)=>$dataDir.'/'.basename(str_replace('\\','/',trim($l))),file($base.'.index',FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES)),fn($f)=>filemtime($f)>=time()-3600));
$step('redo from the binary log '.implode(', ',array_map('basename',$files))." between $t0 and $disaster");
$decoded=dirname(__DIR__).'/storage/pitr-binlog.txt';
$run([$bin.'/mysqlbinlog.exe','--database='.$schema,'--base64-output=DECODE-ROWS','--verbose','--start-datetime='.$t0,'--stop-datetime='.$disaster,...$files],null,$decoded);
$stats=replay($db,$schema,$decoded);$done=microtime(true);
printf("  applied %d transactions, %d row changes (skipped %d summary-table rows rebuilt by triggers)\n",$stats['tx'],$stats['rows'],$stats['skipped']);

$after=$checksum();$diff=array_keys(array_filter($truth,fn($v,$t)=>($after[$t]??null)!==$v,ARRAY_FILTER_USE_BOTH));
$audits=array_filter(MarketSim\IntegrityAudit::run($db))+array_filter(['price_bars_1m'=>MarketSim\HistoryBars::audit($db),'price_bars_1h'=>MarketSim\HistoryBars::auditHours($db),'fill_volume_1m'=>MarketSim\HistoryBars::auditVolume($db),'fact_trading_daily'=>MarketSim\Warehouse::audit($db)]);
printf("\nRTO: restore %.1f s + redo %.1f s = %.1f s | RPO: %s\n",$restored-$started,$done-$restored,$done-$started,$diff?'DATA DIFFERS':'0 (every committed transaction before the mistake recovered)');
echo 'tables identical to before the mistake: ',count($truth)-count($diff),'/',count($truth),$diff?' — differ: '.implode(', ',$diff):'',"\n";
echo 'audits: ',$audits?json_encode($audits):'all 0',"\n";
@unlink($backup);@unlink($decoded);
exit($diff||$audits?1:0);

/** Re-applies decoded row events. Each binlog transaction (BEGIN … COMMIT) becomes one database transaction. */
function replay(PDO $db,string $schema,string $file): array {
    $cols=[];$pk=[];
    foreach($db->query("SELECT table_name t,column_name c FROM information_schema.columns WHERE table_schema=DATABASE() ORDER BY table_name,ordinal_position") as $r)$cols[$r['t']][]=$r['c'];
    foreach($db->query("SELECT table_name t,column_name c FROM information_schema.key_column_usage WHERE table_schema=DATABASE() AND constraint_name='PRIMARY' ORDER BY table_name,ordinal_position") as $r)$pk[$r['t']][]=$r['c'];
    $stats=['tx'=>0,'rows'=>0,'skipped'=>0];$event=null;$image=null;$rowsAtBegin=0;
    $flush=function()use(&$event,&$stats,$db,$cols,$pk){
        if(!$event)return;[$kind,$table,$images]=$event;$event=null;
        if(in_array($table,DERIVED,true)){$stats['skipped']++;return;}
        $name=fn(int $i)=>'`'.$cols[$table][$i-1].'`';
        $where=fn(array $row)=>implode(' AND ',array_map(fn($c)=>"`$c`<=>".$row[array_search($c,$cols[$table],true)+1],$pk[$table]));
        $sql=match($kind){
            'INSERT'=>"INSERT INTO `$table`(".implode(',',array_map($name,array_keys($images['SET']))).') VALUES('.implode(',',$images['SET']).')',
            'UPDATE'=>"UPDATE `$table` SET ".implode(',',array_map(fn($i,$v)=>$name($i).'='.$v,array_keys($images['SET']),$images['SET'])).' WHERE '.$where($images['WHERE']),
            'DELETE'=>"DELETE FROM `$table` WHERE ".$where($images['WHERE']),
        };
        if($db->exec($sql)!==1)throw new RuntimeException("redo changed no row: $sql");$stats['rows']++;
    };
    $h=fopen($file,'r');
    while(($line=fgets($h))!==false){
        $line=rtrim($line,"\r\n");
        if(preg_match('/^### (INSERT INTO|UPDATE|DELETE FROM) `([^`]+)`\.`([^`]+)`$/',$line,$m)){
            $flush();if($m[2]!==$schema)throw new RuntimeException("event for another schema: {$m[2]}");
            $event=[explode(' ',$m[1])[0],$m[3],[]];$image=$m[1]==='UPDATE'?null:($m[1]==='DELETE FROM'?'WHERE':'SET');continue;
        }
        if($event&&($line==='### SET'||$line==='### WHERE')){$image=substr($line,4);continue;}
        if($event&&preg_match('/^###   @(\d+)=(.*)$/',$line,$m)){$event[2][$image][(int)$m[1]]=literal($db,$m[2]);continue;}
        if(str_starts_with($line,'###'))throw new RuntimeException("unexpected binlog line: $line");
        $flush();
        if($line==='BEGIN'){$db->beginTransaction();$rowsAtBegin=$stats['rows'];}
        elseif(str_starts_with($line,'COMMIT')&&$db->inTransaction()){$db->commit();if($stats['rows']>$rowsAtBegin)$stats['tx']++;}
    }
    $flush();if($db->inTransaction())$db->commit();fclose($h);return $stats;
}
/** One value as printed by mysqlbinlog -v: NULL, a number (with "(unsigned)" form) or a quoted string with \x escapes. */
function literal(PDO $db,string $raw): string {
    if(str_starts_with($raw,'NULL'))return 'NULL';
    if($raw[0]!=="'"){preg_match('/^-?[0-9.eE+-]+/',$raw,$m);return $m[0];}
    $out='';$n=strlen($raw);
    for($i=1;$i<$n;$i++){
        $c=$raw[$i];
        if($c==='\\'){$next=$raw[++$i];if($next==='x'){$out.=chr(hexdec(substr($raw,$i+1,2)));$i+=2;}else $out.=match($next){'n'=>"\n",'r'=>"\r",'t'=>"\t",'0'=>"\0",default=>$next};continue;}
        if($c==="'")break;
        $out.=$c;
    }
    return $db->quote($out);
}
