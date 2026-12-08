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

    public static function migrate(PDO $db): void {
        $has=fn(string $c)=>(bool)$db->query("SHOW COLUMNS FROM competitions LIKE '$c'")->fetch();
        if(!$has('clock_rate'))$db->exec("ALTER TABLE competitions ADD COLUMN clock_rate SMALLINT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'market seconds per wall-clock second',
            ADD COLUMN clock_real_at DATETIME(3) NULL COMMENT 'wall-clock time of the last rate change (UTC)',
            ADD COLUMN clock_sim_at DATETIME(3) NULL COMMENT 'market time at that moment (UTC)',
            ADD CONSTRAINT competitions_clock_rate CHECK (clock_rate BETWEEN 1 AND 120),
            ADD CONSTRAINT competitions_clock_anchor CHECK ((clock_real_at IS NULL)=(clock_sim_at IS NULL))");
        if(!$has('lively_until'))$db->exec("ALTER TABLE competitions ADD COLUMN lively_until DATETIME NULL COMMENT 'show mode until this market time (UTC)'");
        $db->exec("CREATE TABLE IF NOT EXISTS market_clock_changes (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, competition_id INT UNSIGNED NOT NULL, actor_user_id BIGINT UNSIGNED NOT NULL,
 old_rate SMALLINT UNSIGNED NOT NULL, new_rate SMALLINT UNSIGNED NOT NULL, reason VARCHAR(200) NOT NULL,
 real_at DATETIME(3) NOT NULL COMMENT 'wall-clock time of the change', sim_at DATETIME(3) NOT NULL COMMENT 'market time of the change',
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 KEY(competition_id,real_at), FOREIGN KEY(competition_id) REFERENCES competitions(id), FOREIGN KEY(actor_user_id) REFERENCES users(id),
 CHECK(new_rate BETWEEN 1 AND 120), CHECK(old_rate BETWEEN 1 AND 120)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        // Market time must never run backwards: a new anchor may not be earlier than the market time the old anchor
        // had reached at the new wall-clock instant (1 ms of rounding allowed).
        $db->exec('DROP TRIGGER IF EXISTS competitions_clock_guard_bu');
        $db->exec("CREATE TRIGGER competitions_clock_guard_bu BEFORE UPDATE ON competitions FOR EACH ROW
BEGIN
 DECLARE reached DATETIME(3);
 IF NOT (NEW.clock_sim_at<=>OLD.clock_sim_at) OR NOT (NEW.clock_real_at<=>OLD.clock_real_at) THEN
  IF NEW.clock_sim_at IS NULL THEN
   SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='clock_backwards: the market clock anchor cannot be removed';
  END IF;
  -- Market time the old clock had reached at the new anchor's wall-clock instant.
  SET reached=IF(OLD.clock_sim_at IS NULL,NEW.clock_real_at,
      TIMESTAMPADD(MICROSECOND,TIMESTAMPDIFF(MICROSECOND,OLD.clock_real_at,NEW.clock_real_at)*OLD.clock_rate,OLD.clock_sim_at));
  IF NEW.clock_real_at<COALESCE(OLD.clock_real_at,NEW.clock_real_at) OR NEW.clock_sim_at<TIMESTAMPADD(MICROSECOND,-1000,reached) THEN
   SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='clock_backwards: market time cannot run backwards';
  END IF;
 END IF;
END");
    }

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
        if(!in_array($rate,self::RATES,true))throw new GameError('倍率要是 '.implode('、',self::RATES).' 其中之一。','invalid_clock_rate');
        $reason=trim($reason);
        if(!preg_match('/^.{2,200}$/usD',$reason)||preg_match('/[\x00-\x1f\x7f]/u',$reason))throw new GameError('原因要寫 2 到 200 個字。','invalid_reason');
        $db->beginTransaction();
        try{
            $comp=$db->query('SELECT * FROM competitions WHERE id=1 FOR UPDATE')->fetch(PDO::FETCH_ASSOC);
            $q=$db->prepare("SELECT id FROM users WHERE id=? AND role='admin' AND is_demo=0 AND username IS NOT NULL");$q->execute([$actor]);
            if(!$q->fetch())throw new GameError('只有管理員可以使用此功能。','admin_required',403);
            if(!$comp)throw new GameError('市場還沒建立。','competition_missing',409);
            $old=self::rate($comp);$sim=self::at($comp,$real);
            if($rate!==$old){
                $stamp=fn(DateTimeImmutable $t)=>$t->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
                $db->prepare('UPDATE competitions SET clock_rate=?,clock_real_at=?,clock_sim_at=? WHERE id=1')->execute([$rate,$stamp($real),$stamp($sim)]);
                $db->prepare('INSERT INTO market_clock_changes(competition_id,actor_user_id,old_rate,new_rate,reason,real_at,sim_at) VALUES(1,?,?,?,?,?,?)')->execute([$actor,$old,$rate,$reason,$stamp($real),$stamp($sim)]);
                $comp=$db->query('SELECT * FROM competitions WHERE id=1')->fetch(PDO::FETCH_ASSOC);
            }
            $db->commit();
        }catch(\Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
        GameService::publicChanged($db);
        return self::view($comp,$real);
    }

    /** Recent changes, newest first. */
    public static function history(PDO $db,int $limit=20): array {
        return array_map(fn($r)=>['old_rate'=>(int)$r['old_rate'],'new_rate'=>(int)$r['new_rate'],'reason'=>$r['reason'],'actor'=>$r['actor'],'wall_time'=>str_replace(' ','T',$r['real_at']).'Z','market_time'=>str_replace(' ','T',$r['sim_at']).'Z'],
            $db->query('SELECT c.*,u.name actor FROM market_clock_changes c JOIN users u ON u.id=c.actor_user_id WHERE c.competition_id=1 ORDER BY c.id DESC LIMIT '.max(1,min(100,$limit)))->fetchAll(PDO::FETCH_ASSOC));
    }

    private static function micros(DateTimeImmutable $t): int {return $t->getTimestamp()*1000000+(int)$t->format('u');}
    private static function fromMicros(int $us): DateTimeImmutable {
        $s=intdiv($us,1000000);$f=$us-$s*1000000;if($f<0){$s--;$f+=1000000;}
        return (new DateTimeImmutable('@'.$s))->modify('+'.$f.' microseconds')->setTimezone(new DateTimeZone('UTC'));
    }
}
