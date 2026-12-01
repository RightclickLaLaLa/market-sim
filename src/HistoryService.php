<?php
declare(strict_types=1);
namespace MarketSim;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/** Read-only quote OHLC. SQL scans only the indexed requested market time range. */
final class HistoryService {
    private const INTERVALS=[5,30,60,300,900,3600,86400];
    public function __construct(private PDO $db) {}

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
        if(!$this->rows('SELECT symbol FROM companies WHERE symbol=?',[$symbol]))throw new GameError('股票代碼不存在。','unknown_symbol',404);
        // Two index endpoint probes avoid scanning all historical prices for bounds.
        $bounds=[];
        foreach(['ASC','DESC'] as $direction){
            $r=$this->rows("SELECT b.slot_at FROM market_batches b JOIN prices p ON p.batch_id=b.id AND p.symbol=? WHERE b.competition_id=1 ORDER BY b.slot_at $direction LIMIT 1",[$symbol]);
            $bounds[]=$r?$this->date($r[0]['slot_at']):null;
        }
        [$first,$last]=$bounds;
        if($all){$from=$first;$to=$last;}
        $seconds=$interval==='auto'?$this->automatic($from,$to):(int)$interval;
        if($from&&$to&&$this->bucketCount($from,$to,$seconds)>1200){
            throw new HistoryIntervalError($this->automatic($from,$to));
        }
        $response=['symbol'=>$symbol,'available'=>['from'=>$this->iso($first),'to'=>$this->iso($last)],'requested'=>['from'=>$this->iso($from),'to'=>$this->iso($to)],'interval_seconds'=>$seconds,'points'=>[],'gaps'=>[],'gap_count'=>0,'gaps_truncated'=>false,'has_partial_bar'=>false,'server_time'=>$this->iso($now)];
        if(!$from||!$to||!$first||$from>$last||$to<$first)return $response;
        // LAG is evaluated on raw timestamps BEFORE grouping: gaps inside a candle survive.
        // No generated calendar/bucket series and no raw quote rows returned to PHP.
        $raw="SELECT b.slot_at,p.price_cents,FLOOR((TIMESTAMPDIFF(SECOND,'1970-01-01',b.slot_at)+28800)/$seconds)*$seconds-28800 AS bucket,LAG(b.slot_at) OVER(ORDER BY b.slot_at) AS prev_at FROM market_batches b JOIN prices p ON p.batch_id=b.id AND p.symbol=? WHERE b.competition_id=1 AND b.slot_at>=? AND b.slot_at<=?";
        $args=[$symbol,$this->sql($from),$this->sql($to)];
        $bars=$this->rows("WITH raw AS ($raw), bars AS (SELECT bucket,MIN(slot_at) first_at,MAX(slot_at) last_at,MIN(price_cents) low_cents,MAX(price_cents) high_cents,COUNT(*) n,MAX(CASE WHEN TIMESTAMPDIFF(SECOND,prev_at,slot_at)>5 THEN 1 ELSE 0 END) gap_before FROM raw GROUP BY bucket) SELECT bars.*,op.price_cents open_cents,cl.price_cents close_cents FROM bars JOIN market_batches ob ON ob.competition_id=1 AND ob.slot_at=bars.first_at JOIN prices op ON op.batch_id=ob.id AND op.symbol=? JOIN market_batches cb ON cb.competition_id=1 AND cb.slot_at=bars.last_at JOIN prices cl ON cl.batch_id=cb.id AND cl.symbol=? ORDER BY bucket LIMIT 1201",[...$args,$symbol,$symbol]);
        foreach($bars as $bar){
            $bucket=(int)$bar['bucket'];$firstAt=$this->date($bar['first_at']);$lastAt=$this->date($bar['last_at']);
            $incomplete=$from->getTimestamp()>$bucket||$to->getTimestamp()<$bucket+$seconds-5||$now->getTimestamp()<$bucket+$seconds||$firstAt->getTimestamp()>$bucket||$lastAt->getTimestamp()<$bucket+$seconds-5||(int)$bar['n']<intdiv($seconds,5);
            $response['points'][]=['at'=>$this->iso(new DateTimeImmutable('@'.$bucket)),'open_cents'=>(int)$bar['open_cents'],'high_cents'=>(int)$bar['high_cents'],'low_cents'=>(int)$bar['low_cents'],'close_cents'=>(int)$bar['close_cents'],'count'=>(int)$bar['n'],'first_at'=>$this->iso($firstAt),'last_at'=>$this->iso($lastAt),'gap_before'=>(bool)$bar['gap_before'],'incomplete'=>$incomplete];
            $response['has_partial_bar']=$response['has_partial_bar']||$incomplete;
        }
        $gaps=$this->rows("WITH raw AS ($raw) SELECT prev_at,slot_at,COUNT(*) OVER() gap_count FROM raw WHERE TIMESTAMPDIFF(SECOND,prev_at,slot_at)>5 ORDER BY slot_at LIMIT 1200",$args);
        $response['gap_count']=$gaps?(int)$gaps[0]['gap_count']:0;
        $response['gaps_truncated']=$response['gap_count']>1200;
        foreach($gaps as $gap)$response['gaps'][]=['from'=>$this->iso($this->date($gap['prev_at'])),'to'=>$this->iso($this->date($gap['slot_at']))];
        return $response;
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
