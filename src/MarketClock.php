<?php
declare(strict_types=1);
namespace MarketSim;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Market clock (2026-12-06). The market runs on its own time, which advances `rate` times as fast as the wall clock:
 * market time = clock_sim_at + (wall time - clock_real_at) x clock_rate. At 60x a Taipei trading day passes in 24
 * minutes, so daily limits reset, ROD orders lapse and daily candles form while people watch.
 *
 * Everything the market decides uses market time: quote slots, news timing and expiry, the Taipei trading date (daily
 * reference, limit band, ROD expiry), order / fill timestamps, history ranges, competition start and end. Wall time is
 * kept for things about people and machines: login throttling, API key rate windows and the agent audit log.
 *
 * An administrator changes the rate. The change re-anchors the clock at "now" in one transaction under the market
 * lock, so market time is continuous and never runs backwards (a trigger refuses any update that would move the
 * anchor back). Consequence: after running fast, market time stays ahead of the wall clock; slowing down to 1x keeps
 * the lead. Every change is logged in market_clock_changes.
 */
final class MarketClock {
    /** Selectable rates; 1 is real time. */
    public const RATES=[1,2,5,10,30,60,120];

    public static function migrate(PDO $db): void { Schema::migrate($db); }

    /** Market time for a competitions row at a wall-clock instant. */
    public static function at(array $comp,DateTimeImmutable $real): DateTimeImmutable {
        $real=$real->setTimezone(new DateTimeZone('UTC'));
        if(($comp['clock_sim_at']??null)===null)return $real;
        $utc=new DateTimeZone('UTC');
        $anchorReal=new DateTimeImmutable($comp['clock_real_at'],$utc);$anchorSim=new DateTimeImmutable($comp['clock_sim_at'],$utc);
        $elapsedUs=self::micros($real)-self::micros($anchorReal);
        return self::fromMicros(self::micros($anchorSim)+$elapsedUs*max(1,(int)$comp['clock_rate']));
    }

    /** Current market time (one primary-key read). */
    public static function now(PDO $db,?DateTimeImmutable $real=null): DateTimeImmutable {
        $comp=$db->query('SELECT clock_rate,clock_real_at,clock_sim_at FROM competitions WHERE id=1')->fetch(PDO::FETCH_ASSOC);
        return $comp?self::at($comp,$real??\utcNow()):($real??\utcNow());
    }

    public static function rate(array $comp): int {return max(1,(int)($comp['clock_rate']??1));}
    /** Market seconds that pass in $wallSeconds of wall time: for rules about machines and people (stale quotes,
        worker liveness, cooldowns) that are meant in real seconds. */
    public static function seconds(array $comp,int $wallSeconds): int {return $wallSeconds*self::rate($comp);}

    /** Public description for snapshots and agents. */
    public static function view(array $comp,DateTimeImmutable $real): array {
        return ['rate'=>self::rate($comp),'market_time'=>self::at($comp,$real)->format('Y-m-d\TH:i:s.vP'),'wall_time'=>$real->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.vP'),
            'ahead_seconds'=>intdiv(self::micros(self::at($comp,$real))-self::micros($real),1000000)];
    }

    /** Changes the rate; market time continues from where it is. Admin only. */
    public static function setRate(PDO $db,int $actor,int $rate,string $reason,DateTimeImmutable $real): array {
        if(!in_array($rate,self::RATES,true))throw new GameError('倍率須為 '.implode('、',self::RATES).' 其中之一。','invalid_clock_rate');
        $reason=trim($reason);
        if(!preg_match('/^.{2,200}$/usD',$reason)||preg_match('/[\x00-\x1f\x7f]/u',$reason))throw new GameError('原因須為 2 至 200 字元。','invalid_reason');
        $db->beginTransaction();
        try{
            $comp=$db->query('SELECT * FROM competitions WHERE id=1 FOR UPDATE')->fetch(PDO::FETCH_ASSOC);
            $q=$db->prepare("SELECT id FROM users WHERE id=? AND role='admin' AND is_demo=0 AND username IS NOT NULL");$q->execute([$actor]);
            if(!$q->fetch())throw new GameError('只有管理員可以使用此功能。','admin_required',403);
            if(!$comp)throw new GameError('市場尚未建立。','competition_missing',409);
            $old=self::rate($comp);$sim=self::at($comp,$real);
            if($rate!==$old){
                $stamp=fn(DateTimeImmutable $t)=>$t->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
                $db->prepare('UPDATE competitions SET clock_rate=?,clock_real_at=?,clock_sim_at=? WHERE id=1')->execute([$rate,$stamp($real),$stamp($sim)]);
                $meta=json_encode(['old_rate'=>$old,'new_rate'=>$rate,'reason'=>$reason,'real_at'=>$stamp($real),'sim_at'=>$stamp($sim)],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
                $db->prepare("INSERT INTO audit_log(category,user_id,meta,created_at) VALUES('clock',?,?,?)")->execute([$actor,$meta,$stamp($real)]);
                $comp=$db->query('SELECT * FROM competitions WHERE id=1')->fetch(PDO::FETCH_ASSOC);
            }
            $db->commit();
        }catch(\Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
        GameService::publicChanged($db);
        return self::view($comp,$real);
    }

    /** Recent changes, newest first. */
    public static function history(PDO $db,int $limit=20): array {
        return array_map(function(array $r): array {
            $m=json_decode($r['meta'],true)?:[];
            return ['old_rate'=>(int)($m['old_rate']??1),'new_rate'=>(int)($m['new_rate']??1),'reason'=>(string)($m['reason']??''),'actor'=>$r['actor'],'wall_time'=>str_replace(' ','T',(string)($m['real_at']??$r['created_at'])).'Z','market_time'=>str_replace(' ','T',(string)($m['sim_at']??$r['created_at'])).'Z'];
        },$db->query("SELECT a.meta,a.created_at,u.name actor FROM audit_log a JOIN users u ON u.id=a.user_id WHERE a.category='clock' ORDER BY a.id DESC LIMIT ".max(1,min(100,$limit)))->fetchAll(PDO::FETCH_ASSOC));
    }

    private static function micros(DateTimeImmutable $t): int {return $t->getTimestamp()*1000000+(int)$t->format('u');}
    private static function fromMicros(int $us): DateTimeImmutable {
        $s=intdiv($us,1000000);$f=$us-$s*1000000;if($f<0){$s--;$f+=1000000;}
        return (new DateTimeImmutable('@'.$s))->modify('+'.$f.' microseconds')->setTimezone(new DateTimeZone('UTC'));
    }
}
