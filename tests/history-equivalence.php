<?php
declare(strict_types=1);
// 走勢圖兩條路必須逐欄位相同：K 線路徑（原始報價頭尾 + 分 K + 時 K）對照直接掃原始報價。
// 先在報價上製造缺口（刪除）、改價、補回舊報價，確認觸發器重算後彙總表仍等於整批重算，再跑隨機查詢比對。
// 需要已經有幾天報價的 _test 資料庫，例如：php bin/reset-market.php --confirm=market_sim_test --history-days=30
require_once __DIR__.'/common.php';
use MarketSim\{Derived, HistoryIntervalError, HistoryService};

$db=testDb();
$symbols=array_column($db->rows('SELECT symbol FROM companies ORDER BY symbol'),'symbol');
[$first,$last]=array_map('strtotime',array_values($db->row("SELECT MIN(slot_at) a,MAX(slot_at) b FROM market_batches WHERE competition_id=1")));
ok($last-$first>=2*86400,'need at least two days of quotes');
$rand=new Random\Randomizer(new Random\Engine\Mt19937((int)(getenv('SEED')?:20261208)));
$slot=fn(int $ts)=>$db->row('SELECT id,slot_at FROM market_batches WHERE competition_id=1 AND slot_at>=? ORDER BY slot_at LIMIT 1',[gmdate('Y-m-d H:i:s',$ts)]);
$quotes=fn(string $symbol,int $from,int $to)=>$db->rows('SELECT p.batch_id,p.symbol,p.price_cents,p.change_bps FROM prices p JOIN market_batches b ON b.id=p.batch_id WHERE b.competition_id=1 AND p.symbol=? AND b.slot_at BETWEEN ? AND ?',[$symbol,gmdate('Y-m-d H:i:s',$from),gmdate('Y-m-d H:i:s',$to)]);
$delete=fn(array $rows)=>array_map(fn($r)=>$db->run('DELETE FROM prices WHERE batch_id=? AND symbol=?',[$r['batch_id'],$r['symbol']]),$rows);

// 1. 製造缺口與改動，每一種都走觸發器
$mutations=0;
for($i=0;$i<40;$i++){
    $symbol=$symbols[$rand->getInt(0,count($symbols)-1)];
    $at=$rand->getInt($first+3600,$last-7200);
    switch($i%5){
        case 0: $delete($quotes($symbol,$at,$at+$rand->getInt(6,40)));break;                 // 一分鐘裡的小缺口
        case 1: $delete($quotes($symbol,$at,$at+$rand->getInt(300,5400)));break;             // 跨分鐘、跨小時的大缺口
        case 2: foreach($quotes($symbol,$at,$at+20) as $r)$db->run('UPDATE prices SET price_cents=price_cents+? WHERE batch_id=? AND symbol=?',[$rand->getInt(1,50)*100,$r['batch_id'],$r['symbol']]);break;
        case 3: $gone=$quotes($symbol,$at,$at+120);$delete($gone);                           // 刪掉再倒著補回（順序亂掉的補資料）
                foreach(array_reverse(array_slice($gone,0,intdiv(count($gone),2))) as $r)$db->run('INSERT INTO prices(batch_id,symbol,price_cents,change_bps) VALUES(?,?,?,?)',[$r['batch_id'],$r['symbol'],$r['price_cents'],$r['change_bps']]);break;
        case 4: if($r=$slot($at))$db->run('DELETE FROM prices WHERE batch_id=?',[$r['id']]);break; // 整批報價消失：指數也跟著少一點
    }
    $mutations++;
}
$audit=Derived::audit($db);
ok(!array_filter($audit),'summary tables equal a full recompute after deletes, updates and out-of-order inserts: '.json_encode($audit));

// 2. 隨機查詢：K 線路徑與原始報價路徑逐欄位相同
$now=utcNow();$compared=0;$gaps=0;$hours=0;
$iso=fn(int $ts,int $us)=>gmdate('Y-m-d\TH:i:s',$ts).($us?sprintf('.%06d',$us):'').'Z';
for($i=0;$i<300;$i++){
    $symbol=$symbols[$i%count($symbols)];
    $interval=[60,300,900,3600,86400][$rand->getInt(0,4)];
    if($i%25===0)$input=['symbol'=>$symbol,'range'=>'all','interval'=>(string)$interval];
    else{
        $span=$rand->getInt(60,min($last-$first,$interval*1100));
        $from=$rand->getInt($first-600,$last-$span);
        $input=['symbol'=>$symbol,'from'=>$iso($from,$rand->getInt(0,3)?$rand->getInt(0,999999):0),'to'=>$iso($from+$span,$rand->getInt(0,3)?$rand->getInt(0,999999):0),'interval'=>(string)$interval];
    }
    try{$bars=(new HistoryService($db))->query($input,$now);}catch(HistoryIntervalError){continue;}
    $raw=(new HistoryService($db,false))->query($input,$now);
    ok($bars===$raw,'bars path equals raw quotes for '.json_encode($input));
    $compared++;$gaps+=$bars['gap_count'];$hours+=$interval%3600===0?1:0;
}
ok($compared>=200,'enough comparisons');
echo "PASS: $mutations trigger mutations recomputed exactly; $compared random queries ($hours hour-aligned, $gaps gaps) identical to raw quotes\n";
