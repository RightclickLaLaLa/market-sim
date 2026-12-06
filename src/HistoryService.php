<?php
declare(strict_types=1);
namespace MarketSim;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/** Read-only quote OHLC. Fine intervals scan the indexed raw range; whole-minute intervals read price_bars_1m. */
final class HistoryService {
    private const INTERVALS=[5,30,60,300,900,3600,86400];
    /** $useBars=false forces the raw-quote scan (used by tests to prove both paths agree). */
    public function __construct(private PDO $db,private bool $useBars=true) {}

    public function query(array $input,?DateTimeImmutable $now=null): array {
        $now??=\utcNow();
        foreach(['symbol','from','to','range','interval'] as $key)if(array_key_exists($key,$input)&&!is_string($input[$key]))$this->invalid();
        $symbol=$input['symbol']??'';
        if(!preg_match('/^[A-Z][A-Z0-9]{0,7}$/D',$symbol))$this->invalid();
        $interval=$input['interval']??'auto';
        if($interval!=='auto'&&!in_array($interval,array_map('strval',self::INTERVALS),true))$this->invalid();
        $all=($input['range']??null)==='all';
        if((isset($input['range'])&&!$all)||($all&&(isset($input['from'])||isset($input['to']))))$this->invalid();
        $from=$all?null:$this->parse($input['from']??'');
        $to=$all?null:$this->parse($input['to']??'');
        if(!$all&&$from>$to)$this->invalid();
        $isIndex=$symbol===CompanyProfiles::INDEX_SYMBOL;
        if(!$isIndex&&!$this->rows('SELECT symbol FROM companies WHERE symbol=?',[$symbol]))throw new GameError('股票代碼不存在。','unknown_symbol',404);
        // Two index endpoint probes avoid scanning all historical prices for bounds.
        $bounds=[];
        foreach(['ASC','DESC'] as $direction){
            $r=$isIndex?$this->rows("SELECT slot_at FROM market_batches WHERE competition_id=1 ORDER BY slot_at $direction LIMIT 1",[])
                :$this->rows("SELECT b.slot_at FROM market_batches b JOIN prices p ON p.batch_id=b.id AND p.symbol=? WHERE b.competition_id=1 ORDER BY b.slot_at $direction LIMIT 1",[$symbol]);
            $bounds[]=$r?$this->date($r[0]['slot_at']):null;
        }
        [$first,$last]=$bounds;
        if($all){$from=$first;$to=$last;}
        $seconds=$interval==='auto'?$this->automatic($from,$to):(int)$interval;
        if($from&&$to&&$this->bucketCount($from,$to,$seconds)>1200){
            throw new HistoryIntervalError($this->automatic($from,$to));
        }
        $response=['symbol'=>$symbol,'available'=>['from'=>$this->iso($first),'to'=>$this->iso($last)],'requested'=>['from'=>$this->iso($from),'to'=>$this->iso($to)],'interval_seconds'=>$seconds,'points'=>[],'gaps'=>[],'gap_count'=>0,'gaps_truncated'=>false,'has_partial_bar'=>false,'events'=>[],'server_time'=>$this->iso($now)];
        if(!$from||!$to||!$first||$from>$last||$to<$first)return $response;
        // Whole-minute intervals read the trigger-maintained 1-minute table; 5 s / 30 s scan raw quotes.
        [$bars,$gaps]=$isIndex?$this->indexBars($from,$to,$seconds):($this->useBars&&$seconds%60===0?$this->fromMinuteBars($symbol,$from,$to,$seconds):$this->fromRawQuotes($symbol,$from,$to,$seconds));
        $volume=$isIndex?[]:($this->useBars&&$seconds%60===0?$this->volumeFromMinutes($symbol,$from,$to,$seconds):$this->volume($symbol,$from,$to,$seconds));
        foreach($bars as $bar){
            $bucket=(int)$bar['bucket'];$firstAt=$this->date($bar['first_at']);$lastAt=$this->date($bar['last_at']);
            $incomplete=$from->getTimestamp()>$bucket||$to->getTimestamp()<$bucket+$seconds-5||$now->getTimestamp()<$bucket+$seconds||$firstAt->getTimestamp()>$bucket||$lastAt->getTimestamp()<$bucket+$seconds-5||(int)$bar['n']<intdiv($seconds,5);
            $response['points'][]=['at'=>$this->iso(new DateTimeImmutable('@'.$bucket)),'open_cents'=>(int)$bar['open_cents'],'high_cents'=>(int)$bar['high_cents'],'low_cents'=>(int)$bar['low_cents'],'close_cents'=>(int)$bar['close_cents'],'count'=>(int)$bar['n'],'first_at'=>$this->iso($firstAt),'last_at'=>$this->iso($lastAt),'gap_before'=>(bool)$bar['gap_before'],'incomplete'=>$incomplete,'volume'=>(int)($volume[$bucket]??0)];
            $response['has_partial_bar']=$response['has_partial_bar']||$incomplete;
        }
        $response['gap_count']=$gaps?(int)$gaps[0]['gap_count']:0;
        $response['gaps_truncated']=$response['gap_count']>1200;
        foreach($gaps as $gap)$response['gaps'][]=['from'=>$this->iso($this->date($gap['prev_at'])),'to'=>$this->iso($this->date($gap['slot_at']))];
        $response['events']=$this->events($symbol,$isIndex,$from,$to);
        return $response;
    }
    /** Shares traded per bucket (the public tape; bot and player fills alike). */
    private function volume(string $symbol,DateTimeImmutable $from,DateTimeImmutable $to,int $seconds): array {
        $q=$this->inCurrentShares($symbol,'quantity','created_at');
        $rows=$this->rows("SELECT FLOOR((TIMESTAMPDIFF(SECOND,'1970-01-01',created_at)+28800)/$seconds)*$seconds-28800 AS bucket,ROUND(SUM($q)) AS q FROM trade_fills
            WHERE competition_id=1 AND symbol=? AND created_at>=? AND created_at<=? GROUP BY bucket",[$symbol,$this->sql($from),$this->sql($to)]);
        return array_map('intval',array_column($rows,'q','bucket'));
    }
    /**
     * The tape keeps the shares it was traded in; a later reverse split (CorporateActions) merged them, so volume
     * before it is divided by the ratio to match the rescaled prices. SQL expression for one row.
     */
    private function inCurrentShares(string $symbol,string $quantity,string $at): string {
        $actions=CorporateActions::forSymbol($this->db,$symbol);
        if(!$actions)return $quantity;
        $case='CASE';$divisor=array_product(array_column($actions,'ratio'));
        foreach($actions as $a){$case.=" WHEN $at<".$this->db->quote($this->sql($a['effective_at']))." THEN $quantity/$divisor";$divisor=intdiv($divisor,$a['ratio']);}
        return "$case ELSE $quantity END";
    }
    /**
     * Same totals as volume(): whole minutes inside [from,to] come from fill_volume_1m, the at most two partial edge
     * minutes from the tape. Fill times have millisecond precision, so a minute counts as whole only when its last
     * millisecond is inside the range.
     */
    private function volumeFromMinutes(string $symbol,DateTimeImmutable $from,DateTimeImmutable $to,int $seconds): array {
        $us=fn(DateTimeImmutable $d)=>$d->getTimestamp()*1000000+(int)$d->format('u');
        $innerFrom=intdiv($us($from)+59999999,60000000)*60;$innerEnd=intdiv($us($to)+1000,60000000)*60;
        if($innerFrom>=$innerEnd)return $this->volume($symbol,$from,$to,$seconds);
        $at=fn(int $ts)=>gmdate('Y-m-d H:i:s',$ts);
        $tape="SELECT created_at t,quantity q FROM trade_fills WHERE competition_id=1 AND symbol=? AND created_at>=? AND created_at";
        $q=$this->inCurrentShares($symbol,'q','t');
        $rows=$this->rows("SELECT FLOOR((TIMESTAMPDIFF(SECOND,'1970-01-01',t)+28800)/$seconds)*$seconds-28800 AS bucket,ROUND(SUM($q)) AS q FROM (
            $tape<? UNION ALL SELECT bucket_at,volume FROM fill_volume_1m WHERE competition_id=1 AND symbol=? AND bucket_at>=? AND bucket_at<? UNION ALL $tape<=?) v GROUP BY bucket",
            [$symbol,$this->sql($from),$at($innerFrom),$symbol,$at($innerFrom),$at($innerEnd),$symbol,$at($innerEnd),$this->sql($to)]);
        return array_map('intval',array_column($rows,'q','bucket'));
    }
    /** News that moved this stock (or, for the index, market-wide news) inside the range, newest first, at most 200. */
    private function events(string $symbol,bool $isIndex,DateTimeImmutable $from,DateTimeImmutable $to): array {
        $rows=$isIndex
            ?$this->rows("SELECT e.active_at,e.payload,JSON_EXTRACT(e.payload,'$.impact_bps') AS impact_bps FROM game_events e WHERE e.competition_id=1 AND e.active_at>=? AND e.active_at<=?
                AND JSON_UNQUOTE(JSON_EXTRACT(e.payload,'$.scope'))='market' AND JSON_EXTRACT(e.payload,'$.cancelled_at') IS NULL ORDER BY e.active_at DESC LIMIT 200",[$this->sql($from),$this->sql($to)])
            :$this->rows("SELECT e.active_at,e.payload,i.impact_bps FROM game_events e JOIN event_impacts i ON i.event_id=e.id AND i.symbol=? WHERE e.competition_id=1 AND e.active_at>=? AND e.active_at<=?
                AND JSON_EXTRACT(e.payload,'$.cancelled_at') IS NULL ORDER BY e.active_at DESC LIMIT 200",[$symbol,$this->sql($from),$this->sql($to)]);
        return array_map(function(array $r): array {$p=json_decode($r['payload'],true)?:[];$bps=(int)$r['impact_bps'];
            return ['at'=>$this->iso($this->date($r['active_at'])),'title'=>(string)($p['title']??'市場消息'),'sentiment'=>$bps>0?'positive':($bps<0?'negative':'neutral'),'strength'=>(string)($p['strength']??''),'impact_bps'=>$bps];},$rows);
    }
    /**
     * TIDE index: market-cap weighted (shares_outstanding x price), 1000 at the initial prices. Whole-minute intervals
     * combine the 1-minute bars of all companies (minutes missing a company are skipped); finer intervals use raw quotes.
     * Within a minute the index only knows the closes, so its high/low are taken from minute closes.
     */
    private function indexBars(DateTimeImmutable $from,DateTimeImmutable $to,int $seconds): array {
        $base=(float)$this->rows('SELECT SUM(COALESCE(shares_outstanding,100000000)*initial_price_cents) b FROM companies',[])[0]['b'];
        $count=(int)$this->rows('SELECT COUNT(*) n FROM companies',[])[0]['n'];
        $bucket="FLOOR((TIMESTAMPDIFF(SECOND,'1970-01-01',t)+28800)/$seconds)*$seconds-28800";
        if($this->useBars&&$seconds%60===0){
            $series="SELECT b.bucket_at t,SUM(COALESCE(c.shares_outstanding,100000000)*b.open_cents) vo,SUM(COALESCE(c.shares_outstanding,100000000)*b.close_cents) vc,MIN(b.first_at) first_at,MAX(b.last_at) last_at,MIN(b.n) n
                FROM price_bars_1m b JOIN companies c ON c.symbol=b.symbol WHERE b.competition_id=1 AND b.bucket_at>=? AND b.bucket_at<=? GROUP BY b.bucket_at HAVING COUNT(*)=$count";
            $args=[gmdate('Y-m-d H:i:00',$from->getTimestamp()),$this->sql($to)];
        }else{
            $series="SELECT b.slot_at t,SUM(COALESCE(c.shares_outstanding,100000000)*p.price_cents) vo,SUM(COALESCE(c.shares_outstanding,100000000)*p.price_cents) vc,b.slot_at first_at,b.slot_at last_at,1 n
                FROM market_batches b JOIN prices p ON p.batch_id=b.id JOIN companies c ON c.symbol=p.symbol WHERE b.competition_id=1 AND b.slot_at>=? AND b.slot_at<=? GROUP BY b.slot_at,b.id HAVING COUNT(*)=$count";
            $args=[$this->sql($from),$this->sql($to)];
        }
        $rows=$this->rows("WITH s AS ($series), k AS (SELECT s.*,$bucket AS bucket FROM s)
            SELECT bucket,MIN(first_at) first_at,MAX(last_at) last_at,SUM(n) n,MIN(vc) lo,MAX(vc) hi,
                   SUBSTRING_INDEX(GROUP_CONCAT(vo ORDER BY t),',',1) o,SUBSTRING_INDEX(GROUP_CONCAT(vc ORDER BY t DESC),',',1) c FROM k GROUP BY bucket ORDER BY bucket",$args);
        $scale=fn($v)=>$base>0?(int)round(CompanyProfiles::INDEX_BASE*100*(float)$v/$base):0;
        $bars=array_map(fn($r)=>['bucket'=>$r['bucket'],'first_at'=>$r['first_at'],'last_at'=>$r['last_at'],'n'=>$r['n'],'open_cents'=>$scale($r['o']),'close_cents'=>$scale($r['c']),
            'high_cents'=>max($scale($r['hi']),$scale($r['o'])),'low_cents'=>min($scale($r['lo']),$scale($r['o'])),'gap_before'=>0],$rows);
        return [$bars,[]];
    }
    /** Reference path: every quote in range. LAG runs on raw timestamps BEFORE grouping, so gaps inside a candle survive. */
    private function fromRawQuotes(string $symbol,DateTimeImmutable $from,DateTimeImmutable $to,int $seconds): array {
        $raw="SELECT b.slot_at,p.price_cents,FLOOR((TIMESTAMPDIFF(SECOND,'1970-01-01',b.slot_at)+28800)/$seconds)*$seconds-28800 AS bucket,LAG(b.slot_at) OVER(ORDER BY b.slot_at) AS prev_at FROM market_batches b JOIN prices p ON p.batch_id=b.id AND p.symbol=? WHERE b.competition_id=1 AND b.slot_at>=? AND b.slot_at<=?";
        $args=[$symbol,$this->sql($from),$this->sql($to)];
        $bars=$this->rows("WITH raw AS ($raw), bars AS (SELECT bucket,MIN(slot_at) first_at,MAX(slot_at) last_at,MIN(price_cents) low_cents,MAX(price_cents) high_cents,COUNT(*) n,MAX(CASE WHEN TIMESTAMPDIFF(SECOND,prev_at,slot_at)>5 THEN 1 ELSE 0 END) gap_before FROM raw GROUP BY bucket) SELECT bars.*,op.price_cents open_cents,cl.price_cents close_cents FROM bars JOIN market_batches ob ON ob.competition_id=1 AND ob.slot_at=bars.first_at JOIN prices op ON op.batch_id=ob.id AND op.symbol=? JOIN market_batches cb ON cb.competition_id=1 AND cb.slot_at=bars.last_at JOIN prices cl ON cl.batch_id=cb.id AND cl.symbol=? ORDER BY bucket LIMIT 1201",[...$args,$symbol,$symbol]);
        $gaps=$this->rows("WITH raw AS ($raw) SELECT prev_at,slot_at,COUNT(*) OVER() gap_count FROM raw WHERE TIMESTAMPDIFF(SECOND,prev_at,slot_at)>5 ORDER BY slot_at LIMIT 1200",$args);
        return [$bars,$gaps];
    }
    /**
     * Same result from price_bars_1m: whole minutes inside [from,to] come from the summary table, the at most two
     * partial edge minutes are aggregated from raw quotes. Gaps between minutes use LAG over minute rows; exact
     * gap timestamps inside a minute are read from raw quotes only for minutes flagged gap_inside.
     */
    private function fromMinuteBars(string $symbol,DateTimeImmutable $from,DateTimeImmutable $to,int $seconds): array {
        $fromSec=$from->getTimestamp()+((int)$from->format('u')>0?1:0);$toSec=$to->getTimestamp();
        $innerFrom=intdiv($fromSec+59,60)*60;$innerEnd=intdiv($toSec+1,60)*60;
        $at=fn(int $ts)=>gmdate('Y-m-d H:i:s',$ts);
        $edge="SELECT bucket_at,MAX(CASE WHEN rn_first=1 THEN price_cents END) open_cents,MAX(price_cents) high_cents,MIN(price_cents) low_cents,MAX(CASE WHEN rn_last=1 THEN price_cents END) close_cents,COUNT(*) n,MIN(slot_at) first_at,MAX(slot_at) last_at,COALESCE(MAX(TIMESTAMPDIFF(SECOND,prev_at,slot_at)>5),0) gap_inside FROM (SELECT b.slot_at,p.price_cents,CAST(DATE_FORMAT(b.slot_at,'%Y-%m-%d %H:%i:00') AS DATETIME) bucket_at,LAG(b.slot_at) OVER w prev_at,ROW_NUMBER() OVER w rn_first,ROW_NUMBER() OVER (PARTITION BY DATE_FORMAT(b.slot_at,'%Y-%m-%d %H:%i') ORDER BY b.slot_at DESC) rn_last FROM market_batches b JOIN prices p ON p.batch_id=b.id AND p.symbol=? WHERE b.competition_id=1 AND b.slot_at>=? AND b.slot_at<=? WINDOW w AS (PARTITION BY DATE_FORMAT(b.slot_at,'%Y-%m-%d %H:%i') ORDER BY b.slot_at)) e GROUP BY bucket_at";
        // Units of one span each: raw edge minutes, stored minutes and, for hour-multiple intervals, stored whole hours
        // (2026-12-05; Taipei is UTC+8, so UTC hours are Taipei hours). Every unit falls inside one output bucket.
        $stored=fn(string $table,int $span)=>"SELECT bucket_at,open_cents,high_cents,low_cents,close_cents,n,first_at,last_at,gap_inside,$span span FROM $table WHERE competition_id=1 AND symbol=? AND bucket_at>=? AND bucket_at<?";
        $edge="SELECT e.*,60 span FROM ($edge) e";
        $hourFrom=intdiv($innerFrom+3599,3600)*3600;$hourEnd=intdiv($innerEnd,3600)*3600;
        if($innerFrom<$innerEnd&&$seconds%3600===0&&$hourFrom<$hourEnd){
            $minutes="$edge UNION ALL ".$stored('price_bars_1m',60)." UNION ALL ".$stored('price_bars_1h',3600)." UNION ALL ".$stored('price_bars_1m',60)." UNION ALL $edge";
            $args=[$symbol,$at($fromSec),$at($innerFrom-1),$symbol,$at($innerFrom),$at($hourFrom),$symbol,$at($hourFrom),$at($hourEnd),$symbol,$at($hourEnd),$at($innerEnd),$symbol,$at($innerEnd),$at($toSec)];
        }elseif($innerFrom<$innerEnd){
            $minutes="$edge UNION ALL ".$stored('price_bars_1m',60)." UNION ALL $edge";
            $args=[$symbol,$at($fromSec),$at($innerFrom-1),$symbol,$at($innerFrom),$at($innerEnd),$symbol,$at($innerEnd),$at($toSec)];
        }else{$minutes=$edge;$args=[$symbol,$at($fromSec),$at($toSec)];}
        $bucket="FLOOR((TIMESTAMPDIFF(SECOND,'1970-01-01',bucket_at)+28800)/$seconds)*$seconds-28800";
        $bars=$this->rows("WITH m AS ($minutes), ml AS (SELECT m.*,$bucket bucket,LAG(last_at) OVER(ORDER BY bucket_at) prev_last FROM m), mb AS (SELECT ml.*,FIRST_VALUE(open_cents) OVER(PARTITION BY bucket ORDER BY bucket_at) o,FIRST_VALUE(close_cents) OVER(PARTITION BY bucket ORDER BY bucket_at DESC) c FROM ml) SELECT bucket,MIN(first_at) first_at,MAX(last_at) last_at,MIN(low_cents) low_cents,MAX(high_cents) high_cents,SUM(n) n,MAX(gap_inside OR COALESCE(TIMESTAMPDIFF(SECOND,prev_last,first_at)>5,0)) gap_before,MIN(o) open_cents,MIN(c) close_cents FROM mb GROUP BY bucket ORDER BY bucket LIMIT 1201",$args);
        // Gaps between minutes come from LAG over minute rows; minutes flagged gap_inside are listed so their exact
        // timestamps can be read from raw quotes with one multi-range index scan (MySQL cannot range-scan a LATERAL probe).
        $edges=$this->rows("WITH m AS ($minutes), ml AS (SELECT bucket_at,first_at,gap_inside,span,LAG(last_at) OVER(ORDER BY bucket_at) prev_last FROM m) SELECT prev_last prev_at,first_at slot_at,TIMESTAMPDIFF(SECOND,prev_last,first_at)>5 is_gap,UNIX_TIMESTAMP(bucket_at) minute_ts,gap_inside,span FROM ml WHERE gap_inside OR TIMESTAMPDIFF(SECOND,prev_last,first_at)>5",$args);
        $gaps=[];$ranges=[60=>[],3600=>[]];
        foreach($edges as $e){
            if($e['is_gap'])$gaps[]=['prev_at'=>$e['prev_at'],'slot_at'=>$e['slot_at']];
            if(!$e['gap_inside'])continue;
            $span=(int)$e['span'];$r=&$ranges[$span];
            $lo=max($fromSec,(int)$e['minute_ts']);$hi=min($toSec,(int)$e['minute_ts']+$span-1);
            if($r&&$r[count($r)-1][1]+1>=$lo)$r[count($r)-1][1]=$hi;else $r[]=[$lo,$hi];
            unset($r);
        }
        // Gaps inside a unit: LAG over the raw quotes of that unit only (by minute, or by hour for hour bars).
        foreach([60=>'%Y-%m-%d %H:%i',3600=>'%Y-%m-%d %H'] as $span=>$unit){
            if(!$ranges[$span])continue;
            $where=implode(' OR ',array_fill(0,count($ranges[$span]),'b.slot_at BETWEEN ? AND ?'));$rangeArgs=[];
            foreach($ranges[$span] as [$lo,$hi])array_push($rangeArgs,$at($lo),$at($hi));
            $inside=$this->rows("SELECT prev_at,slot_at FROM (SELECT b.slot_at,LAG(b.slot_at) OVER(PARTITION BY DATE_FORMAT(b.slot_at,'$unit') ORDER BY b.slot_at) prev_at FROM market_batches b JOIN prices p ON p.batch_id=b.id AND p.symbol=? WHERE b.competition_id=1 AND ($where)) x WHERE TIMESTAMPDIFF(SECOND,prev_at,slot_at)>5",[$symbol,...$rangeArgs]);
            $gaps=[...$gaps,...$inside];
        }
        usort($gaps,fn($a,$b)=>strcmp($a['slot_at'],$b['slot_at']));
        $total=count($gaps);$gaps=array_slice($gaps,0,1200);
        foreach($gaps as &$gap)$gap['gap_count']=$total;unset($gap);
        return [$bars,$gaps];
    }
    private function automatic(?DateTimeImmutable $from,?DateTimeImmutable $to): int {
        if(!$from||!$to)return 5;
        foreach(self::INTERVALS as $seconds)if($this->bucketCount($from,$to,$seconds)<=1200)return $seconds;
        // Whole Taipei days; grow directly, never loop over each day of history.
        $seconds=max(86400,(int)ceil(($to->getTimestamp()-$from->getTimestamp()+1)/1199/86400)*86400);
        while($this->bucketCount($from,$to,$seconds)>1200)$seconds+=86400;
        return $seconds;
    }
    private function bucketCount(DateTimeImmutable $from,DateTimeImmutable $to,int $seconds): int {return (int)(floor(($to->getTimestamp()+28800)/$seconds)-floor(($from->getTimestamp()+28800)/$seconds)+1);}
    private function parse(string $input): DateTimeImmutable {
        if(!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/D',$input))$this->invalid();
        try{$date=new DateTimeImmutable($input);$errors=DateTimeImmutable::getLastErrors();}catch(\Exception){$this->invalid();}
        if($errors!==false&&($errors['warning_count']||$errors['error_count']))$this->invalid();
        if($date->format('Y')<'1000'||$date->format('Y')>'9998')$this->invalid();
        return $date->setTimezone(new DateTimeZone('UTC'));
    }
    private function invalid(): never {throw new GameError('歷史查詢參數格式不正確。','invalid_history',422);}
    private function rows(string $sql,array $args): array {$q=$this->db->prepare($sql);$q->execute($args);return $q->fetchAll(PDO::FETCH_ASSOC);}
    private function date(string $value): DateTimeImmutable {return new DateTimeImmutable($value,new DateTimeZone('UTC'));}
    private function sql(DateTimeImmutable $date): string {return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');}
    private function iso(?DateTimeImmutable $date): ?string {return $date?->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM);}
}
