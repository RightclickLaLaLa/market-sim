<?php
declare(strict_types=1);
// Starts the market over: drops every table, view and routine of the configured database, rebuilds it with
// bin/setup.php (companies, competition, market bots) and draws --history-days of simulated quote history before
// the new start with bin/backfill-gaps.php, so the charts are not empty. Every account, key, trade, order, event and
// quote is gone afterwards; the simulated stretch is listed in history_backfills.
// New user ids continue above the old ones, so a leftover session cookie can never point at someone else's new account
// (scripts/reset-market.ps1 also clears the session files).
// Stop the worker first. Usage:
//   php bin/reset-market.php --confirm=<database name> [--history-days=30] [--seed=20261208]
require dirname(__DIR__).'/src/game-bootstrap.php';
use MarketSim\MarketRules;
use Random\Randomizer;
use Random\Engine\Mt19937;
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$opt=getopt('',['confirm:','history-days:','seed:']);
$db=gameDb();$schema=(string)$db->query('SELECT DATABASE()')->fetchColumn();
if(($opt['confirm']??'')!==$schema){fwrite(STDERR,"This deletes everything in database '$schema'. Pass --confirm=$schema to go ahead.\n");exit(2);}
$days=max(0,min(60,(int)($opt['history-days']??30)));$seed=(int)($opt['seed']??20261208);
$php=PHP_BINARY;$bin=__DIR__;
$run=function(array $args) use($php): void {
    $cmd=escapeshellarg($php);foreach($args as $a)$cmd.=' '.escapeshellarg($a);
    passthru($cmd,$code);if($code!==0)throw new RuntimeException("failed ($code): $cmd");
};
$started=microtime(true);

$q=fn(string $sql)=>$db->query($sql)->fetchAll(PDO::FETCH_COLUMN);
$exists=(bool)$q("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='users'")[0];
$nextUser=$exists?(int)$q('SELECT COALESCE(MAX(id),0)+1 FROM users')[0]:1;

echo "1/4 dropping everything in $schema\n";
$db->exec('SET FOREIGN_KEY_CHECKS=0');
foreach($q("SELECT table_name FROM information_schema.views WHERE table_schema=DATABASE()") as $v)$db->exec("DROP VIEW IF EXISTS `$v`");
foreach($q("SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE() AND table_type='BASE TABLE'") as $t)$db->exec("DROP TABLE IF EXISTS `$t`");
foreach($db->query("SELECT routine_type,routine_name FROM information_schema.routines WHERE routine_schema=DATABASE()")->fetchAll(PDO::FETCH_NUM) as [$type,$name])$db->exec("DROP $type IF EXISTS `$name`");
foreach($q("SELECT event_name FROM information_schema.events WHERE event_schema=DATABASE()") as $e)$db->exec("DROP EVENT IF EXISTS `$e`");
$db->exec('SET FOREIGN_KEY_CHECKS=1');
$left=(int)$q("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()")[0];
if($left)throw new RuntimeException("$left tables or views are still there");

echo "2/4 rebuilding with bin/setup.php\n";
$run([$bin.'/setup.php']);
// Bots were just created with small ids; people start above every id the old database used.
$db->exec('ALTER TABLE users AUTO_INCREMENT='.max($nextUser,(int)$q('SELECT MAX(id)+1 FROM users')[0]));

if($days>0){
    echo "3/4 anchor quote $days days before the first quote\n";
    $first=$db->query('SELECT id,slot_at FROM market_batches WHERE competition_id=1 ORDER BY slot_at LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    $at=(new DateTimeImmutable($first['slot_at'],new DateTimeZone('UTC')))->modify("-$days days");
    $start=$db->prepare('SELECT symbol,price_cents FROM prices WHERE batch_id=?');$start->execute([$first['id']]);
    // A month ago each stock stood 20% below to 25% above where the market starts now; the history walks from there.
    $r=new Randomizer(new Mt19937($seed));
    $db->beginTransaction();
    $db->prepare('INSERT INTO market_batches(competition_id,slot_at) VALUES(1,?)')->execute([$at->format('Y-m-d H:i:s')]);$bid=(int)$db->lastInsertId();
    $ins=$db->prepare('INSERT INTO prices(batch_id,symbol,price_cents,change_bps,noise_bps,fair_cents) VALUES(?,?,?,0,0,?)');
    foreach($start->fetchAll(PDO::FETCH_KEY_PAIR) as $s=>$p){$v=MarketRules::roundTick(max(100,(int)round($p*$r->getInt(80,125)/100)));$ins->execute([$bid,$s,$v,$v]);}
    $db->commit();
    echo "4/4 simulated history\n";
    // Per-quote bar triggers would cost minutes per day of history; build the bars once afterwards instead.
    // HistoryBars::migrate puts every bar trigger back and rebuilds the bars, since their totals no longer match.
    $db->exec('DROP TRIGGER IF EXISTS prices_bar_ai');
    try{$run([$bin.'/backfill-gaps.php','--apply','--seed='.$seed]);}
    finally{echo "    rebuilding minute and hour bars\n";MarketSim\HistoryBars::migrate($db);}
    if(MarketSim\HistoryBars::audit($db)!==0)throw new RuntimeException('minute or hour bars do not match the quotes');
}
printf("Done in %.0f s: %d batches, %d quotes, %d users (bots).\n",microtime(true)-$started,
    $q('SELECT COUNT(*) FROM market_batches')[0],$q('SELECT COUNT(*) FROM prices')[0],$q('SELECT COUNT(*) FROM users')[0]);
