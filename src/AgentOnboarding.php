<?php
declare(strict_types=1);
namespace MarketSim;
use PDO;
use DateTimeImmutable;
use DateTimeZone;
final class AgentOnboarding {
    public static function bootstrap(PDO $db,array $key,DateTimeImmutable $now): array {
        $db->beginTransaction();
        try {
            $q=$db->query('SELECT * FROM competitions WHERE id=1');$c=$q->fetch(PDO::FETCH_ASSOC);
            $b=$db->query('SELECT id,slot_at FROM market_batches WHERE competition_id=1 ORDER BY slot_at DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
            $eventScope=($key['scope']??null)==='market_events';
            $m=false;if(!$eventScope){$q=$db->prepare('SELECT id,cash_cents FROM memberships WHERE competition_id=1 AND user_id=?');$q->execute([$key['user_id']]);$m=$q->fetch(PDO::FETCH_ASSOC);}
            $u=(new Users($db))->get((int)$key['user_id']);
            $online=$c&&$c['worker_heartbeat_at']!==null&&abs($now->getTimestamp()-(new DateTimeImmutable($c['worker_heartbeat_at'],new DateTimeZone('UTC')))->getTimestamp())<=8*MarketClock::rate($c);
            $age=$b?max(0,$now->getTimestamp()-(new DateTimeImmutable($b['slot_at'],new DateTimeZone('UTC')))->getTimestamp()):null;
            $status=$c?(MarketWindow::hasEnded($c,$now)?'closed':$c['status']):'unavailable';$reasons=[];$trade=($key['scope']??null)==='trade';
            if(!$trade)$reasons[]='insufficient_scope';if(!$m)$reasons[]='not_joined';
            if($status!=='active')$reasons[]='competition_closed';elseif($now<new DateTimeImmutable($c['starts_at'],new DateTimeZone('UTC')))$reasons[]='competition_not_started';
            if(!$online)$reasons[]='worker_offline';if($age===null||$age>MarketClock::seconds($c,MarketRules::STALE_QUOTE_SECONDS))$reasons[]='stale_market';
            $eventReasons=$eventScope?(new MarketInterventions($db,require dirname(__DIR__).'/config/market.php'))->readiness((int)$key['user_id'],(int)$key['id'],$now):['insufficient_scope'];
            $result=['api_version'=>AgentDiscovery::VERSION,'user'=>$u?array_intersect_key($u,array_flip(['id','name'])):null,'key'=>array_intersect_key($key,array_flip(['id','label','scope'])),'permissions'=>['read'=>true,'trade'=>$trade,'market_events'=>$eventScope,'funding'=>false],'readiness'=>['ready_for_new_orders'=>$reasons===[],'reasons'=>$reasons,'ready_for_market_events'=>$eventReasons===[],'event_reasons'=>$eventReasons],'market'=>['status'=>$status,'worker_online'=>(bool)$online,'quote_age_seconds'=>$age,'quote_batch_id'=>$b?(int)$b['id']:null,'last_quote_at'=>$b?(new DateTimeImmutable($b['slot_at'],new DateTimeZone('UTC')))->format(DATE_ATOM):null],'membership'=>$m?['id'=>(int)$m['id'],'cash_cents'=>(int)$m['cash_cents']]:null,'links'=>AgentDiscovery::links(),'rules'=>AgentDiscovery::rules(),'server_time'=>$now->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM)];
            $result+=array_intersect_key(AgentDiscovery::manifest(),array_flip(['resources','actions','limits']));
            $db->commit();return $result;
        }catch(\Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
    }
}
