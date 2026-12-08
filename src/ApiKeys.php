<?php
declare(strict_types=1);
namespace MarketSim;
use PDO;
use DateTimeImmutable;
use DateTimeZone;

final class ApiKeys {
    public ?array $recognizedKey=null;
    public int $retryAfter=60;
    public function __construct(private PDO $db) {}
    public function create(int $userId,string $label,string $scope): array {
        $label=trim($label);
        if(!preg_match('/^.{1,60}$/usD',$label)||preg_match('/[\x00-\x1f\x7f]/u',$label))throw new GameError('金鑰名稱要 1–60 個字。','invalid_label');
        if(!in_array($scope,['read','trade','market_events'],true))throw new GameError('權限只能是 read、trade 或 market_events。','invalid_scope');
        $this->db->beginTransaction();
        try {
            $q=$this->db->prepare('SELECT id,role FROM users WHERE id=? AND is_demo=0 AND username IS NOT NULL FOR UPDATE');$q->execute([$userId]);$user=$q->fetch(PDO::FETCH_ASSOC);
            if(!$user)throw new GameError('先註冊一個帳號。','registered_user_required',403);
            if($scope==='market_events'&&$user['role']!=='admin')throw new GameError('這個權限只有管理員能用。','admin_required',403);
            $token='mkt_'.bin2hex(random_bytes(32));
            $q=$this->db->prepare('INSERT INTO api_keys(user_id,token_hash,label,scope) VALUES(?,?,?,?)');$q->execute([$userId,hash('sha256',$token),$label,$scope]);
            $id=(int)$this->db->lastInsertId();$key=$this->find($userId,$id);
            $this->db->commit();return ['token'=>$token,'key'=>$key];
        }catch(\Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
    }
    public function list(int $userId): array {
        $q=$this->db->prepare('SELECT id,label,scope,created_at,last_used_at,revoked_at FROM api_keys WHERE user_id=? ORDER BY id DESC');$q->execute([$userId]);
        return array_map(fn($row)=>$this->view($row),$q->fetchAll(PDO::FETCH_ASSOC));
    }
    public function revoke(int $userId,int $id): void {
        if(!$this->find($userId,$id))throw new GameError('找不到這把金鑰。','key_not_found',404);
        $q=$this->db->prepare('UPDATE api_keys SET revoked_at=COALESCE(revoked_at,UTC_TIMESTAMP()) WHERE id=? AND user_id=?');$q->execute([$id,$userId]);
    }
    public function authenticate(string $token,DateTimeImmutable $now): array {
        $this->recognizedKey=null;$this->retryAfter=60;
        if(!preg_match('/^mkt_[a-f0-9]{64}$/D',$token))throw new GameError('API 金鑰無效或已撤銷。','invalid_token',401);
        $this->db->beginTransaction();
        try {
            $q=$this->db->prepare('SELECT k.*,u.role AS owner_role FROM api_keys k JOIN users u ON u.id=k.user_id WHERE k.token_hash=? AND k.revoked_at IS NULL AND u.is_demo=0 AND u.username IS NOT NULL FOR UPDATE');
            $q->execute([hash('sha256',$token)]);$row=$q->fetch(PDO::FETCH_ASSOC);
            if(!$row)throw new GameError('API 金鑰無效或已撤銷。','invalid_token',401);
            $this->recognizedKey=$this->view($row)+['user_id'=>(int)$row['user_id']];
            if($row['scope']==='market_events'&&$row['owner_role']!=='admin')throw new GameError('這個權限只有管理員能用。','admin_required',403);
            $stamp=$now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            $elapsed=$row['rate_window_at']===null?60:$now->getTimestamp()-(new DateTimeImmutable($row['rate_window_at'],new DateTimeZone('UTC')))->getTimestamp();
            $count=$elapsed>=60?0:(int)$row['rate_count'];
            $window=$elapsed>=60?$stamp:$row['rate_window_at'];
            $q=$this->db->prepare('UPDATE api_keys SET last_used_at=?,rate_window_at=?,rate_count=? WHERE id=?');
            $q->execute([$stamp,$window,min(60,$count+1),$row['id']]);
            $this->db->commit();
            if($count>=60){$this->retryAfter=max(1,60-$elapsed);throw new GameError('呼叫太頻繁了，等一下再試。','rate_limited',429);}
            $this->recognizedKey['last_used_at']=$this->iso($stamp);return $this->recognizedKey;
        }catch(\Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
    }
    /** Whether a token names a live key, without touching its rate window (for transport-level checks). */
    public function isActive(string $token): bool {
        if(!preg_match('/^mkt_[a-f0-9]{64}$/D',$token))return false;
        $q=$this->db->prepare('SELECT 1 FROM api_keys k JOIN users u ON u.id=k.user_id WHERE k.token_hash=? AND k.revoked_at IS NULL AND u.is_demo=0 AND u.username IS NOT NULL');
        $q->execute([hash('sha256',$token)]);return (bool)$q->fetchColumn();
    }
    public function requireTrade(array $key): void {
        if(($key['scope']??null)!=='trade')throw new GameError('這把金鑰只能查看。','insufficient_scope',403);
    }
    public function requireMarketEvents(array $key): void {
        if(($key['scope']??null)!=='market_events')throw new GameError('這個操作要有市場事件權限。','insufficient_scope',403);
        $q=$this->db->prepare('SELECT u.role,k.revoked_at,k.scope FROM api_keys k JOIN users u ON u.id=k.user_id WHERE k.id=? AND k.user_id=? AND u.is_demo=0 AND u.username IS NOT NULL');$q->execute([$key['id'],$key['user_id']]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if(!$row||$row['revoked_at']!==null)throw new GameError('API 金鑰無效或已撤銷。','invalid_token',401);
        if($row['scope']!=='market_events')throw new GameError('這個操作要有市場事件權限。','insufficient_scope',403);
        if($row['role']!=='admin')throw new GameError('這個權限只有管理員能用。','admin_required',403);
    }
    private function find(int $userId,int $id): ?array {
        $q=$this->db->prepare('SELECT id,label,scope,created_at,last_used_at,revoked_at FROM api_keys WHERE user_id=? AND id=?');$q->execute([$userId,$id]);$row=$q->fetch(PDO::FETCH_ASSOC);return $row?$this->view($row):null;
    }
    private function view(array $row): array {
        $key=['id'=>(int)$row['id'],'label'=>$row['label'],'scope'=>$row['scope']];
        foreach(['created_at','last_used_at','revoked_at'] as $field)$key[$field]=$row[$field]===null?null:$this->iso($row[$field]);return $key;
    }
    private function iso(string $stamp): string {return (new DateTimeImmutable($stamp,new DateTimeZone('UTC')))->format(DATE_ATOM);}
}
