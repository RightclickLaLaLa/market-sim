<?php
declare(strict_types=1);
// Generates docs/er-diagram.md (Mermaid erDiagram) from the live schema in information_schema.
// Usage: php bin/er-diagram.php   (read-only; uses storage/db.local.php)
require dirname(__DIR__).'/src/game-bootstrap.php';
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$db=gameDb();$schema=(string)$db->query('SELECT DATABASE()')->fetchColumn();
$q=fn(string $sql)=>($s=$db->prepare($sql))&&$s->execute([$schema])?$s->fetchAll(PDO::FETCH_ASSOC):[];
$tables=array_column($q("SELECT table_name t FROM information_schema.tables WHERE table_schema=? AND table_type='BASE TABLE' ORDER BY table_name"),'t');
$cols=[];foreach($q("SELECT table_name t,column_name c,data_type d,column_key k,is_nullable n FROM information_schema.columns WHERE table_schema=? ORDER BY table_name,ordinal_position") as $r)$cols[$r['t']][]=$r;
$fks=$q("SELECT k.table_name t,k.column_name c,k.referenced_table_name rt,k.referenced_column_name rc,k.constraint_name n FROM information_schema.key_column_usage k WHERE k.table_schema=? AND k.referenced_table_name IS NOT NULL ORDER BY k.table_name,k.constraint_name,k.ordinal_position");
$fkCols=[];foreach($fks as $f)$fkCols[$f['t']][$f['c']]=true;
// Unique single/multi-column keys decide 1:1 vs 1:N cardinality on the child side.
$uniq=[];foreach($q("SELECT table_name t,index_name i,GROUP_CONCAT(column_name ORDER BY seq_in_index) cs FROM information_schema.statistics WHERE table_schema=? AND non_unique=0 GROUP BY table_name,index_name") as $r)$uniq[$r['t']][]=$r['cs'];
// --json=<file>: also dump tables, columns, foreign keys and unique keys for docs/er/render-er.cjs (report figures).
foreach($argv as $arg)if(str_starts_with($arg,'--json=')){
    file_put_contents(substr($arg,7),json_encode(['tables'=>$tables,
        'columns'=>$q("SELECT c.table_name t,c.column_name c,c.column_type ty,c.column_key k,c.is_nullable n FROM information_schema.columns c JOIN information_schema.tables x ON x.table_schema=c.table_schema AND x.table_name=c.table_name AND x.table_type='BASE TABLE' WHERE c.table_schema=? ORDER BY c.table_name,c.ordinal_position"),
        'fks'=>$q("SELECT table_name t,constraint_name n,GROUP_CONCAT(column_name ORDER BY ordinal_position) c,referenced_table_name rt,GROUP_CONCAT(referenced_column_name ORDER BY ordinal_position) rc FROM information_schema.key_column_usage WHERE table_schema=? AND referenced_table_name IS NOT NULL GROUP BY table_name,constraint_name,referenced_table_name ORDER BY 1,2"),
        'uniques'=>array_map(fn($r)=>['t'=>$r['t'],'i'=>$r['i'],'cs'=>$r['cs']],$q("SELECT table_name t,index_name i,GROUP_CONCAT(column_name ORDER BY seq_in_index) cs FROM information_schema.statistics WHERE table_schema=? AND non_unique=0 GROUP BY table_name,index_name"))],
        JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
}
$out="# ER 圖（由 bin/er-diagram.php 依實際資料庫產生）\n\n資料庫 `$schema`：".count($tables).' 張表、'.count(array_unique(array_column($fks,'n'))).' 個外鍵。PK＝主鍵、FK＝外鍵、UK＝唯一鍵。'."\n\n```mermaid\nerDiagram\n";
// Composite foreign keys (e.g. trade_fills -> daily_reference) are labelled with all their columns.
$fkColumns=[];foreach($fks as $f)$fkColumns[$f['t'].'|'.$f['n']][]=$f['c'];
$seen=[];foreach($fks as $f){
    $key=$f['t'].'|'.$f['n'];if(isset($seen[$key]))continue;$seen[$key]=true;$f['c']=implode(',',$fkColumns[$key]);
    $one=in_array($f['c'],$uniq[$f['t']]??[],true);$nullable=false;foreach($cols[$f['t']] as $c)if($c['c']===$f['c'])$nullable=$c['n']==='YES';
    $out.='    '.$f['rt'].' '.($nullable?'|o':'||').'--'.($one?'o|':'o{').' '.$f['t'].' : "'.$f['c']."\"\n";
}
foreach($tables as $t){
    $out.="    $t {\n";
    foreach($cols[$t] as $c){$tags=[];if($c['k']==='PRI')$tags[]='PK';if(isset($fkCols[$t][$c['c']]))$tags[]='FK';if($c['k']==='UNI')$tags[]='UK';$out.='        '.preg_replace('/[^a-z0-9_]/i','_',$c['d']).' '.$c['c'].($tags?' '.implode(',',$tags):'')."\n";}
    $out.="    }\n";
}
$out.="```\n";
file_put_contents(dirname(__DIR__).'/docs/er-diagram.md',$out);
echo 'Wrote docs/er-diagram.md: ',count($tables),' tables, ',count($seen)," relationships\n";
