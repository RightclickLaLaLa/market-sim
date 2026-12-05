<?php
declare(strict_types=1);
namespace MarketSim;
use PDO;
/**
 * Data mining over the live market (course chapter 08). Every method returns aggregates plus the SQL it ran, so the
 * analysis page can show both. Prediction: regression of the realised price move on the news impact. Description:
 * anomaly detection on 1-minute returns, clustering of companies (return correlation) and of traders (k-means on
 * trading style), and association rules on the stocks players buy together. Names shown are the public display
 * names already listed on the leaderboard.
 */
final class MarketMining {
    public const REPORTS=['regression','anomalies','company_clusters','trader_clusters','basket_rules'];
    public function __construct(private PDO $db) {}

    public function report(string $name): array {
        if(!in_array($name,self::REPORTS,true))throw new GameError('分析報表不存在。','invalid_report',422);
        $started=hrtime(true);$out=match($name){
            'regression'=>$this->regression(),'anomalies'=>$this->anomalies(),'company_clusters'=>$this->companyClusters(),
            'trader_clusters'=>$this->traderClusters(),'basket_rules'=>$this->basketRules()};
        return ['report'=>$name]+$out+['query_ms'=>round((hrtime(true)-$started)/1e6,1),'generated_at'=>gmdate(DATE_ATOM)];
    }

    /** y = realised move (bps) of the affected stock from the minute before the news to h minutes after; x = impact_bps. */
    private function regression(): array {
        $sql="WITH ev AS (
  SELECT i.symbol, i.impact_bps AS x, CAST(DATE_FORMAT(e.active_at, '%Y-%m-%d %H:%i:00') AS DATETIME) AS m
  FROM game_events e JOIN event_impacts i ON i.event_id = e.id
  WHERE e.competition_id = 1 AND e.active_at >= UTC_TIMESTAMP() - INTERVAL 3 DAY AND e.active_at < UTC_TIMESTAMP() - INTERVAL 31 MINUTE
    AND JSON_EXTRACT(e.payload, '$.cancelled_at') IS NULL)
SELECT ev.symbol, ev.x,
       (a1.close_cents - b.close_cents) * 10000 / b.close_cents AS y1,
       (a5.close_cents - b.close_cents) * 10000 / b.close_cents AS y5,
       (a30.close_cents - b.close_cents) * 10000 / b.close_cents AS y30
FROM ev
JOIN price_bars_1m b   ON b.competition_id = 1   AND b.symbol = ev.symbol   AND b.bucket_at = ev.m - INTERVAL 1 MINUTE
JOIN price_bars_1m a1  ON a1.competition_id = 1  AND a1.symbol = ev.symbol  AND a1.bucket_at = ev.m + INTERVAL 1 MINUTE
JOIN price_bars_1m a5  ON a5.competition_id = 1  AND a5.symbol = ev.symbol  AND a5.bucket_at = ev.m + INTERVAL 5 MINUTE
JOIN price_bars_1m a30 ON a30.competition_id = 1 AND a30.symbol = ev.symbol AND a30.bucket_at = ev.m + INTERVAL 30 MINUTE";
        $rows=$this->db->query($sql)->fetchAll(PDO::FETCH_ASSOC);$fits=[];
        foreach(['1'=>'y1','5'=>'y5','30'=>'y30'] as $h=>$k)$fits[$h]=self::ols(array_map(fn($r)=>(float)$r['x'],$rows),array_map(fn($r)=>(float)$r[$k],$rows));
        // A deterministic sample of points for the scatter plot.
        $step=max(1,intdiv(count($rows),400));$points=[];for($i=0;$i<count($rows);$i+=$step)$points[]=[(int)$rows[$i]['x'],round((float)$rows[$i]['y5'],1)];
        return ['n'=>count($rows),'fits'=>$fits,'points'=>$points,'sql'=>$sql];
    }
    private static function ols(array $x,array $y): array {
        $n=count($x);if($n<3)return ['n'=>$n,'slope'=>null,'intercept'=>null,'r2'=>null];
        $mx=array_sum($x)/$n;$my=array_sum($y)/$n;$sxy=0.0;$sxx=0.0;$syy=0.0;
        for($i=0;$i<$n;$i++){$dx=$x[$i]-$mx;$dy=$y[$i]-$my;$sxy+=$dx*$dy;$sxx+=$dx*$dx;$syy+=$dy*$dy;}
        $b=$sxx>0?$sxy/$sxx:0.0;return ['n'=>$n,'slope'=>round($b,3),'intercept'=>round($my-$b*$mx,2),'r2'=>$sxx>0&&$syy>0?round($sxy*$sxy/($sxx*$syy),3):0.0];
    }

    /** 1-minute returns over the last 24 h whose z-score within the stock is at least 4, with the news and order flow of that minute. */
    private function anomalies(): array {
        $sql="WITH r AS (
  SELECT symbol, bucket_at, close_cents,
         (close_cents - LAG(close_cents) OVER w) * 10000 / LAG(close_cents) OVER w AS ret,
         TIMESTAMPDIFF(SECOND, LAG(bucket_at) OVER w, bucket_at) AS gap
  FROM price_bars_1m WHERE competition_id = 1 AND bucket_at >= UTC_TIMESTAMP() - INTERVAL 1 DAY
  WINDOW w AS (PARTITION BY symbol ORDER BY bucket_at)),
s AS (SELECT r.*, AVG(ret) OVER (PARTITION BY symbol) AS mu, STDDEV_POP(ret) OVER (PARTITION BY symbol) AS sd FROM r WHERE gap = 60)
SELECT symbol, bucket_at, close_cents, ROUND(ret, 1) AS ret_bps, ROUND((ret - mu) / sd, 1) AS z, ROUND(sd, 1) AS sd_bps
FROM s WHERE sd > 0 AND ABS(ret - mu) >= 4 * sd ORDER BY ABS((ret - mu) / sd) DESC LIMIT 15";
        $rows=$this->db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        $news=$this->db->prepare("SELECT JSON_UNQUOTE(JSON_EXTRACT(e.payload,'$.title')) title,i.impact_bps FROM game_events e JOIN event_impacts i ON i.event_id=e.id AND i.symbol=?
            WHERE e.competition_id=1 AND e.active_at BETWEEN ? - INTERVAL 2 MINUTE AND ? + INTERVAL 1 MINUTE ORDER BY ABS(i.impact_bps) DESC LIMIT 1");
        $flow=$this->db->prepare("SELECT CASE WHEN u.role='bot' THEN 'bot' WHEN i.channel='api' THEN 'agent' ELSE 'player' END t,SUM(f.quantity) q FROM trade_fills f
            JOIN trade_instructions i ON i.id=IF(f.taker_side='buy',f.buy_instruction_id,f.sell_instruction_id) JOIN memberships m ON m.id=i.membership_id JOIN users u ON u.id=m.user_id
            WHERE f.competition_id=1 AND f.symbol=? AND f.created_at>=? AND f.created_at<? + INTERVAL 1 MINUTE GROUP BY t");
        foreach($rows as &$r){
            $news->execute([$r['symbol'],$r['bucket_at'],$r['bucket_at']]);$r['news']=$news->fetch(PDO::FETCH_ASSOC)?:null;
            $flow->execute([$r['symbol'],$r['bucket_at'],$r['bucket_at']]);$r['takers']=array_map('intval',array_column($flow->fetchAll(PDO::FETCH_ASSOC),'q','t'));
            foreach(['close_cents'=>'intval','ret_bps'=>'floatval','z'=>'floatval','sd_bps'=>'floatval'] as $k=>$f)$r[$k]=$f($r[$k]);
            $r['at']=gmdate(DATE_ATOM,strtotime($r['bucket_at'].' UTC'));unset($r['bucket_at']);
            if($r['news'])$r['news']['impact_bps']=(int)$r['news']['impact_bps'];
        }unset($r);
        return ['rows'=>$rows,'sql'=>$sql];
    }

    /** Pearson correlation of hourly returns (last 3 days), then average-linkage hierarchical clustering into as many clusters as sectors. */
    private function companyClusters(): array {
        $sql="SELECT b.symbol, b.bucket_at, b.close_cents, c.sector
FROM price_bars_1h b JOIN companies c ON c.symbol = b.symbol
WHERE b.competition_id = 1 AND b.bucket_at >= UTC_TIMESTAMP() - INTERVAL 3 DAY
ORDER BY b.symbol, b.bucket_at";
        $series=[];$sector=[];foreach($this->db->query($sql) as $r){$series[$r['symbol']][$r['bucket_at']]=(int)$r['close_cents'];$sector[$r['symbol']]=$r['sector'];}
        $symbols=array_keys($series);sort($symbols);$ret=[];
        foreach($symbols as $s){$prev=null;foreach($series[$s] as $t=>$c){if($prev!==null)$ret[$s][$t]=($c-$prev)/$prev;$prev=$c;}}
        $corr=[];foreach($symbols as $a)foreach($symbols as $b)$corr[$a][$b]=$a===$b?1.0:round(self::pearson($ret[$a]??[],$ret[$b]??[]),3);
        $k=max(1,count(array_unique($sector)));$clusters=array_map(fn($s)=>[$s],$symbols);$merges=[];
        while(count($clusters)>$k){
            $best=null;foreach($clusters as $i=>$ca)foreach($clusters as $j=>$cb){if($j<=$i)continue;
                $sum=0.0;foreach($ca as $a)foreach($cb as $b)$sum+=$corr[$a][$b];$avg=$sum/(count($ca)*count($cb));
                if($best===null||$avg>$best[2])$best=[$i,$j,$avg];}
            [$i,$j,$avg]=$best;$merges[]=['left'=>$clusters[$i],'right'=>$clusters[$j],'similarity'=>round($avg,3)];
            $clusters[$i]=[...$clusters[$i],...$clusters[$j]];unset($clusters[$j]);$clusters=array_values($clusters);
        }
        // Purity: share of companies whose cluster's majority sector is their own sector.
        $hit=0;foreach($clusters as $c){$counts=array_count_values(array_map(fn($s)=>$sector[$s],$c));$hit+=max($counts);}
        $hours=$symbols?max(array_map(fn($s)=>count($ret[$s]??[]),$symbols)):0;
        return ['symbols'=>$symbols,'sectors'=>$sector,'correlation'=>$corr,'clusters'=>$clusters,'merges'=>$merges,'purity'=>$symbols?round($hit/count($symbols),3):null,'hours'=>$hours,'sql'=>$sql];
    }
    private static function pearson(array $a,array $b): float {
        $keys=array_keys(array_intersect_key($a,$b));$n=count($keys);if($n<3)return 0.0;
        $x=array_map(fn($k)=>$a[$k],$keys);$y=array_map(fn($k)=>$b[$k],$keys);$mx=array_sum($x)/$n;$my=array_sum($y)/$n;$sxy=$sxx=$syy=0.0;
        for($i=0;$i<$n;$i++){$dx=$x[$i]-$mx;$dy=$y[$i]-$my;$sxy+=$dx*$dy;$sxx+=$dx*$dx;$syy+=$dy*$dy;}
        return $sxx>0&&$syy>0?$sxy/sqrt($sxx*$syy):0.0;
    }

    /** k-means (k=3, standardised features, deterministic farthest-point seeding) over each trader's last 24 h of orders. */
    private function traderClusters(): array {
        $sql="SELECT m.id, u.name, CASE WHEN u.role = 'bot' THEN 'bot' WHEN MAX(i.channel = 'api') THEN 'agent' ELSE 'player' END AS trader_type,
       COUNT(*) AS orders, AVG(i.quantity) AS avg_qty, AVG(i.order_type = 'market') AS market_share,
       AVG(i.status = 'cancelled') AS cancel_share, AVG(i.side IN ('buy', 'cover')) AS buy_share,
       AVG(i.side IN ('short', 'cover')) AS short_share, COUNT(DISTINCT i.symbol) AS symbols
FROM trade_instructions i JOIN memberships m ON m.id = i.membership_id JOIN users u ON u.id = m.user_id
WHERE m.competition_id = 1 AND i.created_at >= UTC_TIMESTAMP() - INTERVAL 1 DAY
GROUP BY m.id, u.name, u.role HAVING COUNT(*) >= 3";
        $rows=$this->db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        $features=['orders'=>'每小時下單','avg_qty'=>'平均股數','market_share'=>'市價單比例','cancel_share'=>'撤單／未成交比例','buy_share'=>'買進比例','short_share'=>'放空相關比例','symbols'=>'交易檔數'];
        foreach($rows as &$r){$r['id']=(int)$r['id'];$r['orders']=round((int)$r['orders']/24,2);foreach(array_keys($features) as $f)if($f!=='orders')$r[$f]=round((float)$r[$f],3);}unset($r);
        $minimum=6;if(count($rows)<$minimum)return ['rows'=>$rows,'features'=>$features,'k'=>0,'minimum'=>$minimum,'centroids'=>[],'sql'=>$sql];
        // Standardise (orders and quantity on a log scale: bots place thousands of orders, players a handful).
        $vec=array_map(fn($r)=>[log1p($r['orders']),log1p($r['avg_qty']),$r['market_share'],$r['cancel_share'],$r['buy_share'],$r['short_share'],(float)$r['symbols']],$rows);
        $d=count($vec[0]);$mu=[];$sd=[];for($j=0;$j<$d;$j++){$col=array_column($vec,$j);$mu[$j]=array_sum($col)/count($col);$sd[$j]=sqrt(array_sum(array_map(fn($v)=>($v-$mu[$j])**2,$col))/count($col))?:1.0;}
        $z=array_map(fn($v)=>array_map(fn($x,$j)=>($x-$mu[$j])/$sd[$j],$v,array_keys($v)),$vec);
        $k=3;$dist=fn($a,$b)=>array_sum(array_map(fn($x,$y)=>($x-$y)**2,$a,$b));
        $centres=[$z[0]];while(count($centres)<$k){$far=0;$fd=-1;foreach($z as $i=>$p){$m=min(array_map(fn($c)=>$dist($p,$c),$centres));if($m>$fd){$fd=$m;$far=$i;}}$centres[]=$z[$far];}
        for($iter=0;$iter<50;$iter++){
            $assign=array_map(fn($p)=>array_keys($ds=array_map(fn($c)=>$dist($p,$c),$centres),min($ds))[0],$z);
            $next=[];for($c=0;$c<$k;$c++){$members=array_keys($assign,$c);$next[$c]=$members?array_map(fn($j)=>array_sum(array_map(fn($i)=>$z[$i][$j],$members))/count($members),range(0,$d-1)):$centres[$c];}
            if($next===$centres)break;$centres=$next;
        }
        foreach($rows as $i=>&$r)$r['cluster']=$assign[$i];unset($r);
        // Describe each cluster by its mean raw features.
        $profiles=[];for($c=0;$c<$k;$c++){$members=array_values(array_filter($rows,fn($r)=>$r['cluster']===$c));if(!$members)continue;
            $p=['cluster'=>$c,'size'=>count($members),'types'=>array_count_values(array_column($members,'trader_type'))];foreach(array_keys($features) as $f)$p[$f]=round(array_sum(array_column($members,$f))/count($members),3);$profiles[]=$p;}
        return ['rows'=>$rows,'features'=>$features,'k'=>$k,'minimum'=>$minimum,'centroids'=>$profiles,'iterations'=>$iter+1,'sql'=>$sql];
    }

    /** Pairs {A} -> {B} over baskets = the set of stocks each player or agent bought (bots excluded). */
    private function basketRules(): array {
        $sql="SELECT o.membership_id AS basket, GROUP_CONCAT(DISTINCT o.symbol ORDER BY o.symbol) AS items
FROM orders o JOIN memberships m ON m.id = o.membership_id JOIN users u ON u.id = m.user_id
WHERE m.competition_id = 1 AND u.role <> 'bot' AND o.side = 'buy'
GROUP BY o.membership_id";
        $baskets=array_map(fn($r)=>explode(',',$r['items']),$this->db->query($sql)->fetchAll(PDO::FETCH_ASSOC));$n=count($baskets);$minimum=5;
        if($n<$minimum)return ['baskets'=>$n,'minimum'=>$minimum,'rules'=>[],'items'=>[],'sql'=>$sql];
        $single=[];$pair=[];
        foreach($baskets as $b){foreach($b as $x)$single[$x]=($single[$x]??0)+1;foreach($b as $x)foreach($b as $y)if($x!==$y)$pair[$x][$y]=($pair[$x][$y]??0)+1;}
        $minSupport=max(2,(int)ceil($n*0.1));$rules=[];
        foreach($pair as $a=>$bs)foreach($bs as $b=>$both){if($both<$minSupport)continue;$conf=$both/$single[$a];$lift=$conf/($single[$b]/$n);
            $rules[]=['if'=>$a,'then'=>$b,'support'=>round($both/$n,3),'confidence'=>round($conf,3),'lift'=>round($lift,2),'count'=>$both];}
        usort($rules,fn($x,$y)=>[$y['lift'],$y['confidence']]<=>[$x['lift'],$x['confidence']]);
        arsort($single);return ['baskets'=>$n,'minimum'=>$minimum,'min_support'=>$minSupport,'items'=>$single,'rules'=>array_slice($rules,0,15),'sql'=>$sql];
    }
}
