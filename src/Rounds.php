<?php
declare(strict_types=1);
namespace MarketSim;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Rounds (2026-12-08): an administrator starts a few minutes in which everyone begins at 0%, whatever they own, and the
 * best return on the starting total wins. The worker writes the final ranks. Rounds run on the wall clock, because people
 * watch the countdown; the market runs in show mode meanwhile.
 */
final class Rounds {
    /** 0 = open-ended (administrator ends manually); positive = fixed duration in minutes. */
    public const MINUTES=[0,3,5,10,15,20,30];
    /** Maximum duration of a manual-end round (safety cap). */
    public const MANUAL_MAX_HOURS=12;
    /** How long a finished round stays in the snapshot. */
    public const SHOWN_MINUTES=10;
    public function __construct(private PDO $db) {}
    public static function migrate(PDO $db): void {
        foreach(preg_split('/^--;;\s*$/m',file_get_contents(dirname(__DIR__).'/database/rounds.sql')) as $sql)$db->exec($sql);
        if(!$db->query("SHOW COLUMNS FROM game_rounds LIKE 'manual_end'")->fetch())
            $db->exec("ALTER TABLE game_rounds ADD COLUMN manual_end TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1: ends when admin clicks stop'");
    }
    /** Runs inside the caller's transaction, which holds the market lock. */
    public function start(int $userId,int $minutes,DateTimeImmutable $wall): void {
        if(!in_array($minutes,self::MINUTES,true))throw new GameError('一局時間須為手動結束或 '.implode('、',array_filter(self::MINUTES)).' 分鐘。','invalid_round',422);
        $open=$this->open();
        if($open&&$wall<$this->date($open['ends_at']))throw new GameError('這一局還沒結束。','round_running',409);
        if($open)$this->write($open,$wall);
        $manual=$minutes===0?1:0;
        $ends=$manual?$wall->modify('+'.self::MANUAL_MAX_HOURS.' hours'):$wall->modify("+$minutes minutes");
        $this->run('INSERT INTO game_rounds(started_by,starts_at,ends_at,manual_end,first_order_id) SELECT ?,?,?,?,COALESCE(MAX(id),0) FROM orders',[$userId,$this->sql($wall),$this->sql($ends),$manual]);
        $this->run('INSERT INTO round_entries(round_id,membership_id,start_equity_cents,start_grants_cents)
            SELECT ?,membership_id,equity_cents,grants_cents FROM v_account_equity WHERE competition_id=1 AND bot_kind IS NULL AND is_demo=0 AND username IS NOT NULL AND equity_cents>0',[(int)$this->db->lastInsertId()]);
    }
    /** A player who joins while a round runs starts with the cash they were given. */
    public function joined(int $membershipId,int $cashCents,DateTimeImmutable $wall): void {
        $open=$this->open();if($open&&$wall<$this->date($open['ends_at']))$this->run('INSERT IGNORE INTO round_entries(round_id,membership_id,start_equity_cents,start_grants_cents) VALUES(?,?,?,0)',[$open['id'],$membershipId,$cashCents]);
    }
    /** Ends the running round now; its ranks follow with the next settle(). */
    public function stop(DateTimeImmutable $wall): void {
        $open=$this->open();if(!$open||$wall>=$this->date($open['ends_at']))throw new GameError('現在沒有進行中的一局。','no_round',409);
        $this->run('UPDATE game_rounds SET ends_at=? WHERE id=?',[$this->sql(max($wall,$this->date($open['starts_at'])->modify('+1 second'))),$open['id']]);
    }
    /** Worker, every second: writes the ranks of a round whose time is up. True when there was one. */
    public function settle(DateTimeImmutable $wall): bool {
        if(!$this->due($wall))return false;
        $this->db->beginTransaction();
        try{
            $this->db->query('SELECT id FROM competitions WHERE id=1 FOR UPDATE')->fetchAll();$open=$this->due($wall);if($open)$this->write($open,$wall);
            $this->db->commit();return $open!==null;
        }catch(\Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
    }
    /**
     * The running or just finished round with its standings; null when there is none.
     * @param list<array> $ranking rows of GameService::rankings()
     */
    public function view(array $ranking,DateTimeImmutable $wall): ?array {
        $r=$this->rows('SELECT * FROM game_rounds WHERE ends_at>? ORDER BY id DESC LIMIT 1',[$this->sql($wall->modify('-'.self::SHOWN_MINUTES.' minutes'))])[0]??null;if(!$r)return null;
        $midnight=$wall->setTimezone(new DateTimeZone('Asia/Taipei'))->setTime(0,0);$people=array_column($ranking,null,'membership_id');$list=[];
        foreach($r['settled_at']!==null
            ?$this->rows('SELECT membership_id,start_equity_cents,profit_cents,final_rank place FROM round_entries WHERE round_id=? AND final_rank IS NOT NULL ORDER BY final_rank,membership_id',[$r['id']])
            :$this->standings($r) as $e){
            if(!$p=$people[$e['membership_id']]??null)continue;
            $list[]=['place'=>(int)$e['place'],'user_id'=>(int)$p['user_id'],'name'=>$p['name'],'avatar'=>$p['avatar']??null,'profit_cents'=>(int)$e['profit_cents'],'return_pct'=>round($e['profit_cents']*100/$e['start_equity_cents'],3)];
        }
        return ['id'=>(int)$r['id'],'number'=>(int)$this->rows('SELECT COUNT(*) n FROM game_rounds WHERE id<=? AND starts_at>=?',[$r['id'],$this->sql($midnight)])[0]['n']?:1,
            'starts_at'=>$this->date($r['starts_at'])->format(DATE_ATOM),'ends_at'=>$this->date($r['ends_at'])->format(DATE_ATOM),'manual'=>(bool)($r['manual_end']??0),'finished'=>$r['settled_at']!==null,'standings'=>$list];
    }
    /**
     * Live ranks. Someone takes part who has been on the site since the round began (their page reports every 45 seconds)
     * or has traded in it, and whose total has moved: standing still at 0% would beat everyone who tried and lost.
     */
    private function standings(array $round): array {
        return $this->rows("WITH now AS (
              SELECT e.membership_id,e.start_equity_cents,a.equity_cents-e.start_equity_cents-(a.grants_cents-e.start_grants_cents) profit_cents
              FROM round_entries e JOIN v_account_equity a ON a.membership_id=e.membership_id JOIN users u ON u.id=a.user_id
              WHERE e.round_id=? AND (u.last_seen_at>=? OR EXISTS(SELECT 1 FROM orders o WHERE o.membership_id=e.membership_id AND o.id>? AND o.source='user')))
            SELECT membership_id,start_equity_cents,profit_cents,RANK() OVER (ORDER BY profit_cents*1e0/start_equity_cents DESC) place FROM now WHERE profit_cents<>0 ORDER BY place,membership_id",
            [$round['id'],$this->sql($this->date($round['starts_at'])->modify('-60 seconds')),$round['first_order_id']]);
    }
    private function write(array $round,DateTimeImmutable $wall): void {
        foreach($this->standings($round) as $e)$this->run('UPDATE round_entries SET profit_cents=?,final_rank=? WHERE round_id=? AND membership_id=?',[$e['profit_cents'],$e['place'],$round['id'],$e['membership_id']]);
        $this->run('UPDATE game_rounds SET settled_at=? WHERE id=?',[$this->sql($wall),$round['id']]);
    }
    private function open(): ?array {return $this->rows('SELECT * FROM game_rounds WHERE settled_at IS NULL ORDER BY id DESC LIMIT 1')[0]??null;}
    private function due(DateTimeImmutable $wall): ?array {$r=$this->open();return $r&&$wall>=$this->date($r['ends_at'])?$r:null;}
    private function date(string $v): DateTimeImmutable {return new DateTimeImmutable($v,new DateTimeZone('UTC'));}
    private function sql(DateTimeImmutable $t): string {return $t->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');}
    private function run(string $sql,array $args): void {$this->db->prepare($sql)->execute($args);}
    private function rows(string $sql,array $args=[]): array {$q=$this->db->prepare($sql);$q->execute($args);return $q->fetchAll(PDO::FETCH_ASSOC);}
}
