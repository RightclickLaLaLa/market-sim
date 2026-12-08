<?php
declare(strict_types=1);
namespace MarketSim;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/** Who signed in, when and how (2026-12-08), for administrators. No address and no full browser string is stored. */
final class LoginLog {
    public const KINDS=['quick','register','login'];
    /** A player counts as online when their page polled in the last ONLINE_SECONDS; game-api.php writes at most every SEEN_SECONDS. */
    public const ONLINE_SECONDS=120;
    public const SEEN_SECONDS=45;
    public function __construct(private PDO $db){}
    public static function migrate(PDO $db): void {
        if(!$db->query("SHOW COLUMNS FROM users LIKE 'last_seen_at'")->fetch())$db->exec("ALTER TABLE users ADD COLUMN last_seen_at DATETIME NULL COMMENT 'last page poll while signed in (UTC)'");
        $db->exec("CREATE TABLE IF NOT EXISTS login_log (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id BIGINT UNSIGNED NOT NULL,
 kind ENUM('quick','register','login') NOT NULL COMMENT 'quick: name only, no password', device VARCHAR(20) NOT NULL,
 created_at DATETIME NOT NULL COMMENT 'wall-clock time (UTC)',
 KEY(created_at), KEY(user_id,created_at), FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }
    public function record(int $userId,string $kind,string $userAgent,DateTimeImmutable $now): void {
        $this->db->prepare('INSERT INTO login_log(user_id,kind,device,created_at) VALUES(?,?,?,?)')->execute([$userId,$kind,self::device($userAgent),$this->stamp($now)]);
        $this->seen($userId,$now);
    }
    public function seen(int $userId,DateTimeImmutable $now): void {$this->db->prepare('UPDATE users SET last_seen_at=? WHERE id=?')->execute([$this->stamp($now),$userId]);}
    /** @return array{online:int,today:int,logins:list<array>} the latest 100 sign-ins */
    public function admin(int $userId,DateTimeImmutable $now): array {
        if(((new Users($this->db))->get($userId)['role']??'')!=='admin')throw new GameError('只有管理員可以使用此功能。','admin_required',403);
        $today=$now->setTimezone(new DateTimeZone('Asia/Taipei'))->setTime(0,0);
        $count=function(string $sql,DateTimeImmutable $at): int {$q=$this->db->prepare($sql);$q->execute([$this->stamp($at)]);return (int)$q->fetchColumn();};
        $rows=$this->db->query('SELECT l.kind,l.device,l.created_at,u.name,u.last_seen_at FROM login_log l JOIN users u ON u.id=l.user_id ORDER BY l.id DESC LIMIT 100')->fetchAll(PDO::FETCH_ASSOC);
        $iso=fn(?string $t)=>$t===null?null:(new DateTimeImmutable($t,new DateTimeZone('UTC')))->format(DATE_ATOM);
        return ['online'=>$count('SELECT COUNT(*) FROM users WHERE last_seen_at>=?',$now->modify('-'.self::ONLINE_SECONDS.' seconds')),
            'today'=>$count('SELECT COUNT(DISTINCT user_id) FROM login_log WHERE created_at>=?',$today),
            'logins'=>array_map(fn($r)=>['name'=>$r['name'],'kind'=>$r['kind'],'device'=>$r['device'],'at'=>$iso($r['created_at']),'last_seen_at'=>$iso($r['last_seen_at'])],$rows)];
    }
    /** Names (and avatars) of the players on the site now, in the order they joined (public: same as leaderboard). */
    public function present(DateTimeImmutable $now): array {
        $q=$this->db->prepare('SELECT u.name,u.avatar FROM users u JOIN memberships m ON m.user_id=u.id AND m.competition_id=1 WHERE u.last_seen_at>=? AND u.is_demo=0 AND u.username IS NOT NULL ORDER BY u.id');
        $q->execute([$this->stamp($now->modify('-'.self::ONLINE_SECONDS.' seconds'))]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);$avatars=[];
        foreach($rows as $r)if($r['avatar']!==null)$avatars[$r['name']]=$r['avatar'];
        return ['players'=>array_column($rows,'name'),'avatars'=>$avatars];
    }
    public static function device(string $userAgent): string {
        return match(true){str_contains($userAgent,'iPhone')=>'iPhone',str_contains($userAgent,'iPad')=>'iPad',str_contains($userAgent,'Android')=>'Android',(bool)preg_match('/Windows|Macintosh|X11|CrOS/',$userAgent)=>'電腦',default=>'其他'};
    }
    private function stamp(DateTimeImmutable $t): string {return $t->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');}
}
