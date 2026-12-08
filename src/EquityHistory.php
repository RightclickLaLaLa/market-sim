<?php
declare(strict_types=1);
namespace MarketSim;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Each player's total over time (2026-12-08), for the line in their account. The worker writes one point every STEP
 * seconds for players who are on the site and one an hour for everyone; after KEPT_DAYS only the hours remain.
 */
final class EquityHistory {
    public const STEP=15;
    public const KEPT_DAYS=2;
    public const POINTS=240;
    private ?int $last=null;
    public function __construct(private PDO $db) {}
    /** $now is market time, $wall the real time that users.last_seen_at is in. */
    public function sample(DateTimeImmutable $now,DateTimeImmutable $wall): void {
        $slot=intdiv($now->getTimestamp(),self::STEP)*self::STEP;if($slot===$this->last)return;
        $hour=$this->last===null?$slot%3600===0:intdiv($slot,3600)!==intdiv($this->last,3600);$this->last=$slot;
        $this->db->prepare('INSERT IGNORE INTO equity_points(membership_id,at,equity_cents)
            SELECT e.membership_id,?,e.equity_cents FROM v_account_equity e JOIN users u ON u.id=e.user_id WHERE e.bot_kind IS NULL AND e.is_demo=0 AND (?=1 OR u.last_seen_at>=?)')
            ->execute([gmdate('Y-m-d H:i:s',$slot),(int)$hour,$wall->setTimezone(new DateTimeZone('UTC'))->modify('-'.LoginLog::ONLINE_SECONDS.' seconds')->format('Y-m-d H:i:s')]);
        if($hour)$this->db->prepare('DELETE FROM equity_points WHERE at<? AND MINUTE(at)<>0')->execute([gmdate('Y-m-d H:i:s',$slot-self::KEPT_DAYS*86400)]);
    }
    /** The player's own line, oldest first: today since midnight in Taipei, or everything. At most POINTS, evenly picked. */
    public function read(int $userId,mixed $range,DateTimeImmutable $now): array {
        if(!in_array($range,['today','all'],true))throw new GameError('時間範圍不正確。','invalid_range',422);
        $from=$range==='all'?'2000-01-01 00:00:00':(new DateTimeImmutable(MarketRules::tradeDate($now),new DateTimeZone('Asia/Taipei')))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $q=$this->db->prepare('WITH p AS (SELECT e.at,e.equity_cents,ROW_NUMBER() OVER (ORDER BY e.at DESC) n,COUNT(*) OVER () total FROM equity_points e JOIN memberships m ON m.id=e.membership_id WHERE m.user_id=? AND m.competition_id=1 AND e.at>=?)
            SELECT at,equity_cents FROM p WHERE MOD(n-1,CEIL(total/'.self::POINTS.'))=0 ORDER BY at');
        $q->execute([$userId,$from]);
        return ['range'=>$range,'points'=>array_map(fn($r)=>[(new DateTimeImmutable($r['at'],new DateTimeZone('UTC')))->getTimestamp(),(int)$r['equity_cents']],$q->fetchAll(PDO::FETCH_ASSOC))];
    }
}
