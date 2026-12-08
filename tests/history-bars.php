<?php
declare(strict_types=1);
// 分 K（觸發器維護）必須和原始報價、成交重新計算的結果一樣；走勢圖的每一根也要對得上原始報價。
require dirname(__DIR__).'/src/game-bootstrap.php';
$db=gameDb();$audit=MarketSim\Derived::audit($db);
if(array_filter($audit))throw new RuntimeException('derived tables differ: '.json_encode($audit));
$checked=0;$now=utcNow();
foreach(array_column($db->rows('SELECT symbol FROM companies'),'symbol') as $symbol)foreach([60,300,3600,86400] as $interval){
    try{$bars=(new MarketSim\HistoryService($db))->query(['symbol'=>$symbol,'range'=>'all','interval'=>(string)$interval],$now)['points'];}catch(MarketSim\HistoryIntervalError){continue;}
    $raw=[];
    foreach($db->rows('SELECT b.slot_at,p.price_cents FROM prices p JOIN market_batches b ON b.id=p.batch_id WHERE p.symbol=? AND b.competition_id=1 ORDER BY b.slot_at',[$symbol]) as $r){
        $t=strtotime($r['slot_at'].' UTC');$k=intdiv($t+28800,$interval)*$interval-28800;$v=$r['price_cents'];
        $raw[$k]=isset($raw[$k])?[$raw[$k][0],max($raw[$k][1],$v),min($raw[$k][2],$v),$v]:[$v,$v,$v,$v];
    }
    $got=array_map(fn($p)=>[$p['open_cents'],$p['high_cents'],$p['low_cents'],$p['close_cents']],$bars);
    if($got!==array_values($raw))throw new RuntimeException("$symbol $interval: bars differ from raw quotes");
    $checked+=count($got);
}
echo "PASS: derived tables clean, $checked bars equal raw quotes\n";
