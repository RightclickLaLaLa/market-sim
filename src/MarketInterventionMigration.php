<?php
declare(strict_types=1);
namespace MarketSim;
use PDO;
final class MarketInterventionMigration {
 public static function migrate(PDO $db):void {
  $scope=$db->query("SHOW COLUMNS FROM api_keys LIKE 'scope'")->fetch(PDO::FETCH_ASSOC);
  if(!str_contains($scope['Type'],"'market_events'"))$db->exec("ALTER TABLE api_keys MODIFY scope ENUM('read','trade','market_events') NOT NULL");
  if(!$db->query("SHOW COLUMNS FROM game_events LIKE 'generation_kind'")->fetch())$db->exec("ALTER TABLE game_events ADD generation_kind VARCHAR(64) NOT NULL DEFAULT 'scheduled'");
  $indexes=[];foreach($db->query('SHOW INDEX FROM game_events')->fetchAll(PDO::FETCH_ASSOC) as $r)if((int)$r['Non_unique']===0)$indexes[$r['Key_name']][(int)$r['Seq_in_index']]=$r['Column_name'];
  $new=false;foreach($indexes as $cols){ksort($cols);if(array_values($cols)===['competition_id','generation_kind','generation_slot'])$new=true;}
  if(!$new)$db->exec('ALTER TABLE game_events ADD UNIQUE KEY event_generation_source_slot(competition_id,generation_kind,generation_slot)');
  foreach($indexes as $name=>$cols){ksort($cols);if(array_values($cols)===['competition_id','generation_slot'])$db->exec('ALTER TABLE game_events DROP INDEX `'.str_replace('`','``',$name).'`');}
  $db->exec(file_get_contents(dirname(__DIR__).'/database/market-interventions.sql'));
  $indexes=[];foreach($db->query('SHOW INDEX FROM market_interventions')->fetchAll(PDO::FETCH_ASSOC) as $r)$indexes[$r['Key_name']][(int)$r['Seq_in_index']]=$r['Column_name'];
  if(!isset($indexes['actor_idempotency']))$db->exec('ALTER TABLE market_interventions ADD UNIQUE KEY actor_idempotency(actor_user_id,idempotency_key)');
  foreach($indexes as $name=>$cols){ksort($cols);if(array_values($cols)===['api_key_id','idempotency_key']){$db->exec('ALTER TABLE market_interventions ADD INDEX intervention_api_key(api_key_id)');$db->exec('ALTER TABLE market_interventions DROP INDEX `'.str_replace('`','``',$name).'`');}}
 }
}
