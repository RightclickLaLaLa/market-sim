<?php
declare(strict_types=1);
namespace MarketSim;

use PDO;

/**
 * Changes ticker symbols (config/market.php 'renamed_symbols', old => new). The symbol is the key of companies and is
 * stored in every trade, quote and order, so all of it moves in one transaction under the market lock:
 * every table column that holds a symbol, then the symbols inside the news payloads (JSON).
 * The integrity audit runs before and after; any new violation undoes the whole rename. Running it again does nothing.
 */
final class SymbolRename {
    /** @param array<string,string> $renames @return array<string,int> rows changed per table column */
    public static function apply(PDO $db,array $renames): array {
        $known=$db->query('SELECT symbol FROM companies')->fetchAll(PDO::FETCH_COLUMN);
        $renames=array_filter($renames,fn($old)=>in_array($old,$known,true),ARRAY_FILTER_USE_KEY);
        if(!$renames)return [];
        foreach($renames as $new)if(!preg_match('/^[A-Z][A-Z0-9]{0,7}$/D',$new)||in_array($new,$known,true))throw new \RuntimeException("Cannot rename a stock to $new.");
        if(count(array_unique($renames))!==count($renames))throw new \RuntimeException('Two stocks cannot share a symbol.');
        $columns=$db->query("SELECT c.TABLE_NAME t,c.COLUMN_NAME c FROM information_schema.COLUMNS c JOIN information_schema.TABLES t ON t.TABLE_SCHEMA=c.TABLE_SCHEMA AND t.TABLE_NAME=c.TABLE_NAME
            WHERE c.TABLE_SCHEMA=DATABASE() AND t.TABLE_TYPE='BASE TABLE' AND c.COLUMN_NAME IN ('symbol','company_symbol','rival_symbol') ORDER BY 1,2")->fetchAll(PDO::FETCH_NUM);
        $case='CASE %s'.str_repeat(' WHEN ? THEN ?',count($renames)).' END';$in=implode(',',array_fill(0,count($renames),'?'));
        $pairs=[];foreach($renames as $old=>$new)array_push($pairs,$old,$new);
        $changed=[];
        $db->beginTransaction();
        try{
            $db->query('SELECT id FROM competitions ORDER BY id FOR UPDATE')->fetchAll();
            $before=array_filter(IntegrityAudit::run($db));
            // Parents and children change one table at a time, so the foreign keys are off until all are done. The quote
            // trigger skips rebuilding bars and the order guard skips its checks: only the name of the stock changes.
            $db->exec('SET FOREIGN_KEY_CHECKS=0,@market_rescale=1,@market_rename=1');
            try{
                foreach($columns as [$table,$column]){$q=$db->prepare("UPDATE `$table` SET `$column`=".sprintf($case,"`$column`")." WHERE `$column` IN ($in)");$q->execute([...$pairs,...array_keys($renames)]);$changed["$table.$column"]=$q->rowCount();}
                foreach($renames as $old=>$new){$q=$db->prepare('UPDATE game_events SET payload=REPLACE(CAST(payload AS CHAR),?,?) WHERE CAST(payload AS CHAR) LIKE ?');$q->execute(["\"$old\"","\"$new\"","%\"$old\"%"]);$changed['game_events.payload']=($changed['game_events.payload']??0)+$q->rowCount();}
            }finally{$db->exec('SET FOREIGN_KEY_CHECKS=1,@market_rescale=NULL,@market_rename=NULL');}
            $after=array_filter(IntegrityAudit::run($db));
            if($after!=$before)throw new \RuntimeException('Symbol rename undone, the audit changed: '.json_encode(['before'=>$before,'after'=>$after]));
            $db->commit();
        }catch(\Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
        GameService::publicChanged($db);
        return $changed;
    }
}
