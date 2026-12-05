<?php
declare(strict_types=1);
namespace MarketSim;
use PDO;
use DateTimeImmutable;
use DateTimeZone;
final class AuthLimits {
    public int $retryAfter=600;
    /** Attempts per account and per source address in a 10-minute window. A whole class registering from one campus
     *  address (NAT) must fit in the source limit (raised from 50, 2026-12-05); the account limit stops guessing. */
    public const ACCOUNT_LIMIT=10;
    public const SOURCE_LIMIT=300;
    public function __construct(private PDO $db){}
    public function attempt(string $username,string $source,DateTimeImmutable $now): void {
        $stamp=$now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $limits=[hash('sha256','account:'.strtolower(trim($username)))=>self::ACCOUNT_LIMIT,hash('sha256','source:'.$source)=>self::SOURCE_LIMIT];ksort($limits);
        $this->db->beginTransaction();
        try{
            $counts=[];
            foreach($limits as $hash=>$limit){
                $q=$this->db->prepare('INSERT INTO auth_limits VALUES(?,?,0,?) ON DUPLICATE KEY UPDATE key_hash=key_hash');$q->execute([$hash,$stamp,$stamp]);
                $q=$this->db->prepare('SELECT * FROM auth_limits WHERE key_hash=? FOR UPDATE');$q->execute([$hash]);$row=$q->fetch(PDO::FETCH_ASSOC);
                $elapsed=$now->getTimestamp()-(new DateTimeImmutable($row['window_started_at'],new DateTimeZone('UTC')))->getTimestamp();
                $count=$elapsed>=600?0:(int)$row['attempt_count'];
                if($count>=$limit){$this->retryAfter=max(1,600-$elapsed);throw new GameError('登入或註冊嘗試過於頻繁，請稍後再試。','auth_rate_limited',429);}
                $counts[$hash]=[$count+1,$elapsed>=600?$stamp:$row['window_started_at']];
            }
            foreach($counts as $hash=>[$count,$window]){$q=$this->db->prepare('UPDATE auth_limits SET attempt_count=?,window_started_at=?,last_attempt_at=? WHERE key_hash=?');$q->execute([$count,$window,$stamp,$hash]);}
            $this->db->commit();
        }catch(\Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
    }
    public function clearUsername(string $username): void {
        $q=$this->db->prepare('DELETE FROM auth_limits WHERE key_hash=?');$q->execute([hash('sha256','account:'.strtolower(trim($username)))]);
    }
}
