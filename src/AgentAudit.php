<?php
declare(strict_types=1);
namespace MarketSim;
use PDO;
use DateTimeImmutable;
use DateTimeZone;
final class AgentAudit {
    public function __construct(private PDO $db) {}
    public function listOwn(int $userId,int $limit=50): array {
        $limit=max(1,min(50,$limit));$q=$this->db->prepare('SELECT a.id,a.api_key_id AS key_id,k.label AS key_label,a.resource,a.method,a.status_code,a.order_id,a.created_at FROM agent_audit a JOIN api_keys k ON k.id=a.api_key_id AND k.user_id=a.user_id WHERE a.user_id=? ORDER BY a.id DESC LIMIT '.$limit);$q->execute([$userId]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
        foreach($rows as &$r){foreach(['id','key_id','status_code'] as $f)$r[$f]=(int)$r[$f];$r['order_id']=$r['order_id']===null?null:(int)$r['order_id'];$r['created_at']=(new DateTimeImmutable($r['created_at'],new DateTimeZone('UTC')))->format(DATE_ATOM);}unset($r);return $rows;
    }
    public function record(array $key,string $resource,string $method,int $status,?int $orderId,DateTimeImmutable $now): void {
        // Defense in depth: persist canonical routes only, never headers, queries or bodies.
        if(!in_array($resource,['status','market','portfolio','orders','instructions','instruction','bootstrap','history','events','leaderboard','join','order','cancel_order','preview_order','market_interventions','preview_market_event','publish_market_event','cancel_market_event'],true))$resource='unknown';
        $q=$this->db->prepare('INSERT INTO agent_audit(api_key_id,user_id,resource,method,status_code,order_id,created_at) VALUES(?,?,?,?,?,?,?)');
        $q->execute([$key['id'],$key['user_id'],$resource,$method,$status,$orderId,$now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s')]);
    }
}
