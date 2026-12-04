<?php
declare(strict_types=1);
// Fills the quote history while the server was off (gaps longer than --min-gap seconds between batches; the
// first hours of the game ticked every 30 s, so up to the last 30 s step only gaps longer than 30 s count)
// with simulated prices, so charts have no blank stretches. Each gap gets a path that starts at the last real
// quote, ends at the first real quote after the gap, and in between moves like price model v4 at medium volatility:
// fading sentiment (shared market factor plus per-stock noise), the multi-hour trend wave, news-like bumps on one stock, its sector or the
// whole market, a slow random fundamental drift, stale last-trade ticks, the 2.5%-per-tick cap and the daily +-10% band.
// Only prices/market_batches (and, via triggers, price_bars_1m) are written. No trades, orders, cash or events.
// Every filled gap is recorded in history_backfills so simulated history can be told apart from real ticks.
// --redo first deletes every earlier fill listed in history_backfills (real quotes are never touched) and draws it again,
// e.g. after the price model changed.
// Usage: php bin/backfill-gaps.php [--apply] [--redo] [--min-gap=10] [--seed=20261204]   (without --apply: dry run)
require dirname(__DIR__).'/src/game-bootstrap.php';
use MarketSim\MarketRules;
use MarketSim\PriceModel;
use Random\Randomizer;
use Random\Engine\Mt19937;
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$opt=getopt('',['apply','redo','min-gap:','seed:']);
$apply=isset($opt['apply']);$redo=isset($opt['redo']);$minGap=max(5,(int)($opt['min-gap']??10));$seed=(int)($opt['seed']??20261204);
$step=MarketRules::TICK_SECONDS;
ini_set('memory_limit','2G');
$db=gameDb();
if($apply)$db->exec("CREATE TABLE IF NOT EXISTS history_backfills (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, competition_id INT UNSIGNED NOT NULL,
 gap_from DATETIME NOT NULL COMMENT 'last real quote before the gap', gap_to DATETIME NOT NULL COMMENT 'first real quote after the gap',
 slots INT UNSIGNED NOT NULL, seed BIGINT NOT NULL, created_at DATETIME NOT NULL,
 UNIQUE(competition_id,gap_from), FOREIGN KEY(competition_id) REFERENCES competitions(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='simulated quote history written for server downtime'");

if($redo){
    $old=$db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='history_backfills'")->fetchColumn()
        ?$db->query('SELECT id,gap_from,gap_to FROM history_backfills WHERE competition_id=1 ORDER BY gap_from')->fetchAll(PDO::FETCH_ASSOC):[];
    $count=0;foreach($old as $b)$count+=(int)$db->query("SELECT COUNT(*) FROM market_batches WHERE competition_id=1 AND slot_at>'{$b['gap_from']}' AND slot_at<'{$b['gap_to']}'")->fetchColumn();
    printf("redo: %d earlier fills, %d simulated slots %s
",count($old),$count,$apply?'deleted':'would be deleted');
    if($apply)foreach($old as $b){
        // Strictly inside the recorded gap, so the real quotes at both ends stay; 10-minute chunks keep transactions short.
        for($t=new DateTimeImmutable($b['gap_from'],new DateTimeZone('UTC'));$t<new DateTimeImmutable($b['gap_to'],new DateTimeZone('UTC'));$t=$t->modify('+10 minutes')){
            $lo=$t->format('Y-m-d H:i:s');$hi=min($t->modify('+10 minutes')->format('Y-m-d H:i:s'),$b['gap_to']);
            $db->beginTransaction();
            try{
                // First chunk starts after the real quote at gap_from; later chunks include their start slot.
                $range="competition_id=1 AND slot_at".($lo===$b['gap_from']?'>':'>=')."'$lo' AND slot_at<'$hi'";
                $db->exec("DELETE p FROM prices p JOIN market_batches b ON b.id=p.batch_id WHERE b.$range");
                $db->exec("DELETE FROM market_batches WHERE $range");
                $db->commit();
            }catch(Throwable $e){$db->rollBack();throw $e;}
        }
        $db->prepare('DELETE FROM history_backfills WHERE id=?')->execute([$b['id']]);
    }
}
$sectors=[];foreach($db->query('SELECT symbol,sector FROM companies ORDER BY symbol') as $c)$sectors[$c['sector']][]=$c['symbol'];
$symbols=array_merge(...array_values($sectors));sort($symbols);
$gaps=$db->query("SELECT prev_id,id,prev_slot,slot_at,TIMESTAMPDIFF(SECOND,prev_slot,slot_at) gap FROM (
  SELECT id,slot_at,LAG(slot_at) OVER w prev_slot,LAG(id) OVER w prev_id FROM market_batches WHERE competition_id=1 WINDOW w AS (ORDER BY slot_at)) x
  WHERE TIMESTAMPDIFF(SECOND,prev_slot,slot_at)>$minGap
    AND (TIMESTAMPDIFF(SECOND,prev_slot,slot_at)>30 OR slot_at>(SELECT COALESCE(MAX(slot_at),'1970-01-01') FROM (SELECT slot_at,LAG(slot_at) OVER (ORDER BY slot_at) p FROM market_batches WHERE competition_id=1) f WHERE TIMESTAMPDIFF(SECOND,p,slot_at)=30))
  ORDER BY slot_at")->fetchAll(PDO::FETCH_ASSOC);
$quote=$db->prepare('SELECT symbol,price_cents FROM prices WHERE batch_id=?');
$utc=new DateTimeZone('UTC');
$totalSlots=0;
foreach($gaps as $gap){
    $from=new DateTimeImmutable($gap['prev_slot'],$utc);$to=new DateTimeImmutable($gap['slot_at'],$utc);
    $n=intdiv((int)$gap['gap'],$step)-1;if($n<1)continue;$N=$n+1;$totalSlots+=$n;
    $quote->execute([$gap['prev_id']]);$p0=array_map('intval',array_column($quote->fetchAll(PDO::FETCH_ASSOC),'price_cents','symbol'));
    $quote->execute([$gap['id']]);$p1=array_map('intval',array_column($quote->fetchAll(PDO::FETCH_ASSOC),'price_cents','symbol'));
    printf("%s -> %s UTC  %.1f h  %d slots\n",$gap['prev_slot'],$gap['slot_at'],$gap['gap']/3600,$n);
    if(!$apply)continue;
    $gapSeed=$seed^$from->getTimestamp();$r=new Randomizer(new Mt19937($gapSeed));
    $path=simulate($r,$symbols,$sectors,$p0,$p1,$N,$from,$step);
    $db->beginTransaction();
    try{
        $db->prepare('INSERT INTO history_backfills(competition_id,gap_from,gap_to,slots,seed,created_at) VALUES(1,?,?,?,?,UTC_TIMESTAMP())')->execute([$gap['prev_slot'],$gap['slot_at'],$n,$gapSeed]);
        $db->commit();
    }catch(Throwable $e){$db->rollBack();throw $e;}
    // Chunks of 10 minutes, each its own transaction, so the live worker is never blocked for long.
    $prev=$p0;
    for($k0=1;$k0<=$n;$k0+=120){
        $k1=min($n,$k0+119);$slots=[];for($k=$k0;$k<=$k1;$k++)$slots[$k]=$from->modify('+'.($k*$step).' seconds')->format('Y-m-d H:i:s');
        $db->beginTransaction();
        try{
            $db->exec('INSERT INTO market_batches(competition_id,slot_at) VALUES'.implode(',',array_map(fn($s)=>"(1,'$s')",$slots)));
            $ids=$db->query("SELECT slot_at,id FROM market_batches WHERE competition_id=1 AND slot_at BETWEEN '{$slots[$k0]}' AND '{$slots[$k1]}'")->fetchAll(PDO::FETCH_KEY_PAIR);
            $rows=[];
            for($k=$k0;$k<=$k1;$k++)foreach($symbols as $s){
                $p=$path[$s][$k];$rows[]=sprintf("(%d,'%s',%d,%d,0,0,%d)",$ids[$slots[$k]],$s,$p,(int)round(($p-$prev[$s])*10000/$prev[$s]),$path[$s][$k]);$prev[$s]=$p;
            }
            $db->exec('INSERT INTO prices(batch_id,symbol,price_cents,change_bps,noise_bps,event_bps,fair_cents) VALUES'.implode(',',$rows));
            $db->commit();
        }catch(Throwable $e){$db->rollBack();throw $e;}
    }
    // The first real quote after the gap now follows a simulated one: keep its change consistent.
    $fix=$db->prepare('UPDATE prices SET change_bps=? WHERE batch_id=? AND symbol=?');
    foreach($symbols as $s)$fix->execute([(int)round(($p1[$s]-$prev[$s])*10000/$prev[$s]),$gap['id'],$s]);
}
printf("%s: %d gaps, %d slots, %d quotes\n",$apply?'filled':'dry run',count($gaps),$totalSlots,$totalSlots*count($symbols));

/**
 * One gap, all symbols. log price = straight line from p0 to p1 + Brownian bridge (fundamental drift)
 * + bridged sentiment (OU process of PriceModel v4 with news bumps) + bridged multi-hour trend, clamped to the daily band; 40% of ticks
 * repeat the previous price like a stale last trade. Index 0 is the real start, index N the real end.
 * @return array<string,array<int,int>> price per symbol per slot 1..N-1
 */
function simulate(Randomizer $r,array $symbols,array $sectors,array $p0,array $p1,int $N,DateTimeImmutable $from,int $step): array {
    $phi=PriceModel::persistence();$phiT=PriceModel::trendPersistence();$dailySd=0.03;$y=array_fill_keys($symbols,0.0);$ys=[];$walkSd=$dailySd/sqrt(86400/$step);
    $x=array_fill_keys($symbols,0.0);$w=array_fill_keys($symbols,0.0);$xs=[];$ws=[];
    $news=[];$nextNews=intdiv(MarketRules::nextEventGap($r),$step);
    for($k=1;$k<=$N;$k++){
        if($k>=$nextNews){
            $scope=weighted($r,['company'=>50,'sector'=>35,'market'=>15]);
            $targets=match($scope){'market'=>$symbols,'sector'=>$sectors[array_keys($sectors)[$r->getInt(0,count($sectors)-1)]],default=>[$symbols[$r->getInt(0,count($symbols)-1)]]};
            [$lo,$hi]=match(weighted($r,['low'=>55,'medium'=>35,'high'=>10])){'low'=>[10,25],'medium'=>[26,60],'high'=>[61,100]};
            $news[]=['until'=>$k+$r->getInt(3,8),'targets'=>$targets,'bps'=>$r->getInt($lo,$hi)*($r->getInt(0,1)?1:-1)];
            $nextNews=$k+intdiv(MarketRules::nextEventGap($r),$step);
        }
        $news=array_values(array_filter($news,fn($e)=>$e['until']>=$k));
        $shock=PriceModel::shocks($r,$symbols);$trendShock=PriceModel::trendShocks($r,$symbols);
        foreach($symbols as $s){
            $impulse=0;foreach($news as $e)if(in_array($s,$e['targets'],true))$impulse+=$e['bps'];
            $x[$s]=$phi*$x[$s]+$impulse*PriceModel::NEWS_SCALE_PCT/100+$shock[$s];
            $w[$s]+=PriceModel::gaussian($r)*$walkSd;
            $y[$s]=$phiT*$y[$s]+$trendShock[$s];
            $xs[$s][$k]=$x[$s]+$y[$s];$ws[$s][$k]=$w[$s];
        }
    }
    $out=[];
    foreach($symbols as $s){
        $lp0=log($p0[$s]);$lp1=log($p1[$s]);$price=$p0[$s];$ref=$p0[$s];$date=MarketRules::tradeDate($from);
        for($k=1;$k<$N;$k++){
            $t=$k/$N;
            $at=$from->modify('+'.($k*$step).' seconds');$d=MarketRules::tradeDate($at);if($d!==$date){$date=$d;$ref=$price;}
            [$low,$high]=MarketRules::band($ref);
            $target=(int)round(exp($lp0+($lp1-$lp0)*$t+($ws[$s][$k]-$t*$ws[$s][$N])+($xs[$s][$k]-$t*$xs[$s][$N])/10000));
            // Same limits as a live tick: at most RETURN_LIMIT_BPS per 5 s and inside the day's band.
            $target=max(MarketRules::priceAfter($price,-MarketRules::RETURN_LIMIT_BPS),min(MarketRules::priceAfter($price,MarketRules::RETURN_LIMIT_BPS),$target));
            $target=max($low,min($high,max(100,$target)));
            if($k===1||$r->getInt(1,100)>40)$price=$target;
            $out[$s][$k]=$price;
        }
    }
    return $out;
}
function weighted(Randomizer $r,array $weights): string {
    $roll=$r->getInt(1,array_sum($weights));foreach($weights as $k=>$v){if(($roll-=$v)<=0)return $k;}return array_key_last($weights);
}
