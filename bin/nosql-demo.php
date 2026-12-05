<?php
declare(strict_types=1);
// Course demo (chapter 07, NoSQL): the same questions asked of the relational schema in a document style (JSON in
// game_events.payload, JSON_TABLE) and a graph style (recursive CTE over who traded with whom), each printed with the
// MongoDB / Neo4j query that would answer it. Read-only: safe on the live database.
// Usage: php bin/nosql-demo.php
require dirname(__DIR__).'/src/game-bootstrap.php';
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$db=gameDb();$db->exec('SET SESSION TRANSACTION READ ONLY');
function timed(PDO $db,string $sql,array $args=[]): array {
    $best=INF;for($i=0;$i<3;$i++){$t=hrtime(true);$s=$db->prepare($sql);$s->execute($args);$rows=$s->fetchAll(PDO::FETCH_ASSOC);$best=min($best,(hrtime(true)-$t)/1e6);}
    return [$rows,round($best,1)];
}
function show(string $title,string $sql,array $rows,float $ms,string $nosql,int $limit=8): void {
    echo "\n== {$title}（{$ms} ms，".count($rows)." 列）\n".preg_replace('/^/m','   ',$sql)."\n";
    foreach(array_slice($rows,0,$limit) as $r)echo '   → ',implode(' | ',array_map(fn($v)=>$v===null?'NULL':(string)$v,$r)),"\n";
    if(count($rows)>$limit)echo '   …',"\n";
    echo "   NoSQL 對照：\n".preg_replace('/^/m','     ',$nosql)."\n";
}
echo 'database: ',$db->query('SELECT DATABASE()')->fetchColumn(),"\n";

// ---- 1. Document model: schema-on-read --------------------------------------------------------------------
$sql="SELECT JSON_LENGTH(JSON_KEYS(payload)) AS fields, JSON_CONTAINS_PATH(payload, 'one', '$.effects') AS has_effects,
       MIN(JSON_EXTRACT(payload, '$.rule_version')) AS from_version, MAX(JSON_EXTRACT(payload, '$.rule_version')) AS to_version, COUNT(*) AS docs
FROM game_events WHERE competition_id = 1 GROUP BY fields, has_effects ORDER BY docs DESC";
[$rows,$ms]=timed($db,$sql);
show('文件模型：同一個集合裡有兩種形狀的文件（schema-on-read）',$sql,$rows,$ms,
"db.events.aggregate([{ \$group: { _id: { \$size: { \$objectToArray: \"\$\$ROOT\" } }, docs: { \$sum: 1 } } }])\ndb.events.countDocuments({ effects: { \$exists: false } })");

$sql="SELECT jt.kind, COUNT(*) AS effects, ROUND(AVG(ABS(jt.impact_bps)), 1) AS avg_abs_bps
FROM game_events e,
     JSON_TABLE(e.payload, '$.effects[*]' COLUMNS (
       kind VARCHAR(16) PATH '$.kind', symbol VARCHAR(8) PATH '$.symbol', impact_bps INT PATH '$.impact_bps')) AS jt
WHERE e.competition_id = 1
GROUP BY jt.kind ORDER BY effects DESC";
[$rows,$ms]=timed($db,$sql);
show('JSON_TABLE：把文件裡的陣列攤平成列（對應 MongoDB $unwind）',$sql,$rows,$ms,
"db.events.aggregate([\n  { \$unwind: \"\$effects\" },\n  { \$group: { _id: \"\$effects.kind\", effects: { \$sum: 1 }, avg_abs_bps: { \$avg: { \$abs: \"\$effects.impact_bps\" } } } },\n  { \$sort: { effects: -1 } } ])");

$sql="SELECT i.symbol, COUNT(*) AS effects, ROUND(AVG(ABS(i.impact_bps)), 1) AS avg_abs_bps
FROM game_events e JOIN event_impacts i ON i.event_id = e.id
WHERE e.competition_id = 1 GROUP BY i.symbol ORDER BY effects DESC";
[$rows,$msRel]=timed($db,$sql);
$doc="SELECT s.symbol, COUNT(*) AS effects,
       ROUND(AVG(ABS(COALESCE(JSON_EXTRACT(e.payload, CONCAT('$.rival_impacts.', s.symbol)), JSON_EXTRACT(e.payload, '$.impact_bps')))), 1) AS avg_abs_bps
FROM game_events e, JSON_TABLE(e.payload, '$.affected_symbols[*]' COLUMNS (symbol VARCHAR(8) PATH '$')) AS s
WHERE e.competition_id = 1 GROUP BY s.symbol ORDER BY effects DESC";
[$rowsDoc,$msDoc]=timed($db,$doc);
show("同一個問題（每檔股票被新聞影響幾次）：正規化表 event_impacts {$msRel} ms vs. 解析 JSON {$msDoc} ms",$sql,$rows,$msRel,
"db.events.aggregate([{ \$unwind: \"\$affected_symbols\" }, { \$group: { _id: \"\$affected_symbols\", effects: { \$sum: 1 } } }])\n（文件資料庫要快，得替 affected_symbols 建多鍵索引；這裡選擇把要查詢的欄位正規化到 event_impacts）",5);
$same=array_column($rows,'effects','symbol')==array_column($rowsDoc,'effects','symbol');
echo '   兩種寫法的影響次數',$same?'完全一致':'不一致（舊版文件沒有 rival_impacts）',"\n";

// ---- 2. Graph model: who traded with whom ------------------------------------------------------------------
$edges="SELECT DISTINCT buyer_membership_id AS a, seller_membership_id AS b FROM trade_fills
  WHERE competition_id = 1 AND buyer_membership_id <> seller_membership_id";
$start=$db->query("SELECT m.id FROM memberships m JOIN users u ON u.id=m.user_id JOIN trade_fills f ON f.buyer_membership_id=m.id
  WHERE m.competition_id=1 AND u.role<>'bot' GROUP BY m.id ORDER BY COUNT(*) DESC LIMIT 1")->fetchColumn();
if($start===false){echo "\n（還沒有玩家成交，略過圖形查詢）\n";exit(0);}
foreach(['humans'=>["AND u.role <> 'bot'",4],'all'=>['',2]] as $label=>[$filter,$depth]){
    $sql="WITH RECURSIVE nodes AS (
  SELECT m.id FROM memberships m JOIN users u ON u.id = m.user_id WHERE m.competition_id = 1 $filter),
edge AS (
  SELECT a, b FROM ($edges) t WHERE a IN (SELECT id FROM nodes) AND b IN (SELECT id FROM nodes)
  UNION SELECT b, a FROM ($edges) t WHERE a IN (SELECT id FROM nodes) AND b IN (SELECT id FROM nodes)),
walk (id, hops, path) AS (
  SELECT ?, 0, CAST(? AS CHAR(2000))
  UNION ALL
  SELECT e.b, w.hops + 1, CONCAT(w.path, ',', e.b)
  FROM walk w JOIN edge e ON e.a = w.id
  WHERE w.hops < $depth AND NOT FIND_IN_SET(e.b, w.path))
SELECT w.hops, COUNT(DISTINCT w.id) AS traders, (SELECT COUNT(*) FROM walk) AS paths_generated
FROM walk w JOIN (SELECT id, MIN(hops) AS d FROM walk GROUP BY id) s ON s.id = w.id AND s.d = w.hops
GROUP BY w.hops ORDER BY w.hops";
    [$rows,$ms]=timed($db,$sql,[$start,(string)$start]);
    show($label==='humans'?'圖形查詢：只看玩家與 Agent，彼此相隔幾手成交（遞迴 CTE）':'同一個查詢把機器人也算進去',$sql,$rows,$ms,
"MATCH (me:Trader {id: \$start}), (other:Trader)\nWHERE other <> me".($label==='humans'?' AND NOT other:Bot':'')."\nMATCH p = shortestPath((me)-[:TRADED_WITH*..$depth]-(other))\nRETURN length(p) AS hops, count(other) AS traders ORDER BY hops");
}
echo "\n   註：遞迴 CTE 沒有「已拜訪集合」，只能靠路徑字串避免繞圈；機器人跟每個人都成交過，路徑數會暴增。\n   圖形資料庫用相鄰指標（index-free adjacency）與 BFS 的 visited 集合，最短路徑不必列舉所有路徑。\n";
