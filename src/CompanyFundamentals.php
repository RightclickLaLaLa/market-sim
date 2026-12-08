<?php
declare(strict_types=1);
namespace MarketSim;

use PDO;

/**
 * What each fictional company does and how it earns (2026-12-08, database/fundamentals.sql). config/market.php holds a few
 * numbers per company ('about'); the quarterly statements are worked out from them, the same on every machine:
 * the last four quarters' revenue is the starting market cap / price-to-sales, earlier quarters shrink by the yearly growth.
 */
final class CompanyFundamentals {
    /** Newest reported quarter and how many quarters are kept. */
    public const LATEST=[2026,3];
    public const QUARTERS=12;

    public static function migrate(PDO $db): void {
        foreach(preg_split('/^--;;\s*$/m',file_get_contents(dirname(__DIR__).'/database/fundamentals.sql')) as $sql)$db->exec($sql);
    }
    /** Replaces the rows of every company in config. Idempotent. */
    public static function sync(PDO $db,array $market): void {
        $detail=$db->prepare('REPLACE INTO company_details(symbol,tagline,founded_year,city,employees) VALUES(?,?,?,?,?)');
        $product=$db->prepare('INSERT INTO company_products(symbol,name,revenue_pct) VALUES(?,?,?)');
        $quarter=$db->prepare('REPLACE INTO company_financials(symbol,fiscal_year,fiscal_quarter,revenue_cents,gross_profit_cents,operating_income_cents,net_income_cents,assets_cents,liabilities_cents,cash_cents,operating_cash_flow_cents) VALUES(?,?,?,?,?,?,?,?,?,?,?)');
        $dividend=$db->prepare('REPLACE INTO company_dividends(symbol,fiscal_year,total_cents) VALUES(?,?,?)');
        $own=!$db->inTransaction();if($own)$db->beginTransaction();
        try{
            foreach($market['companies'] as $symbol=>$c){
                if(!isset($c['about']))continue;$a=$c['about'];
                $detail->execute([$symbol,$a['tagline'],$a['founded'],$a['city'],$a['employees']]);
                $db->prepare('DELETE FROM company_products WHERE symbol=?')->execute([$symbol]);
                foreach($a['products'] as $name=>$pct)$product->execute([$symbol,$name,$pct]);
                $years=[];
                foreach(self::quarters($symbol,$c) as $q){$quarter->execute([$symbol,...array_values($q)]);$years[$q['year']][]=$q['net_income'];}
                foreach($years as $year=>$net)if(count($net)===4)$dividend->execute([$symbol,$year,max(0,intdiv(array_sum($net)*$a['payout_pct'],100))]);
            }
            if($own)$db->commit();
        }catch(\Throwable $e){if($own&&$db->inTransaction())$db->rollBack();throw $e;}
    }
    /** The quarterly statements of one company, oldest first. */
    public static function quarters(string $symbol,array $company): array {
        $a=$company['about'];$year=$company['shares']*$company['initial_price_cents']/$a['price_to_sales'];$out=[];
        // -1..1, fixed per company, quarter and line, so the numbers look reported but never change between runs.
        $wiggle=fn(int $n,string $line)=>crc32("$symbol/$n/$line")/0xffffffff*2-1;
        $season=[.94,.98,1.02,1.06];
        for($back=self::QUARTERS-1;$back>=0;$back--){
            $index=self::LATEST[0]*4+self::LATEST[1]-1-$back;$y=intdiv($index,4);$q=$index%4+1;
            // 1.5 quarters: the middle of the last four quarters is where the yearly total applies.
            $revenue=$year/4*(1+$a['growth_pct']/100)**((1.5-$back)/4)*$season[$q-1]*(1+.03*$wiggle($index,'revenue'));
            $margin=$a['margin_pct']/100+.015*$wiggle($index,'margin')-($a['margin_pct']<0?.02*$back/4:0);
            $net=$revenue*$margin;$assets=$year*$a['assets_to_sales']*(1+$a['growth_pct']/300)**(-$back/4);
            $out[]=['year'=>$y,'quarter'=>$q,'revenue'=>(int)round($revenue),'gross'=>isset($a['gross_pct'])?(int)round($revenue*($a['gross_pct']/100+.01*$wiggle($index,'gross'))):null,
                'operating'=>(int)round($net>0?$net*1.24:$net*.96),'net_income'=>(int)round($net),'assets'=>(int)round($assets),'liabilities'=>0,
                'cash'=>(int)round($assets*(.11+.02*$wiggle($index,'cash'))),'cash_flow'=>(int)round($net+$revenue*(.05+.03*$wiggle($index,'flow')))];
        }
        // What the owners have grows by the profit that is not paid out, so it is worked out backwards from the newest quarter.
        $equity=(int)round($out[array_key_last($out)]['assets']*(1-$a['debt_pct']/100));
        for($i=count($out)-1;$i>=0;$i--){$out[$i]['liabilities']=$out[$i]['assets']-$equity;$net=$out[$i]['net_income'];$equity-=$net>0?intdiv($net*(100-$a['payout_pct']),100):$net;}
        return $out;
    }
    /** Everything the company page shows; cents and whole numbers. */
    public static function read(PDO $db,string $symbol): ?array {
        $all=function(string $sql) use($db,$symbol): array {$q=$db->prepare($sql);$q->execute([$symbol]);return $q->fetchAll(PDO::FETCH_ASSOC);};
        $d=$all('SELECT d.tagline,d.founded_year,d.city,d.employees,c.shares_outstanding FROM company_details d JOIN companies c ON c.symbol=d.symbol WHERE d.symbol=?')[0]??null;
        if(!$d)return null;$shares=max(1,(int)$d['shares_outstanding']);
        $quarters=array_map(function(array $r): array {
            $out=['label'=>$r['fiscal_year'].' Q'.$r['fiscal_quarter'],'revenue_yoy_pct'=>$r['revenue_yoy_pct']===null?null:(float)$r['revenue_yoy_pct']];
            foreach(['revenue','gross_profit','operating_income','net_income','assets','liabilities','equity','cash','operating_cash_flow','revenue_4q','net_income_4q'] as $k)$out[$k.'_cents']=$r[$k.'_cents']===null?null:(int)$r[$k.'_cents'];
            return $out;
        },$all('SELECT * FROM v_company_financials WHERE symbol=? ORDER BY fiscal_year DESC,fiscal_quarter DESC LIMIT 5'));
        return ['tagline'=>$d['tagline'],'founded_year'=>(int)$d['founded_year'],'city'=>$d['city'],'employees'=>(int)$d['employees'],
            'products'=>array_map(fn($r)=>['name'=>$r['name'],'revenue_pct'=>(int)$r['revenue_pct']],$all('SELECT name,revenue_pct FROM company_products WHERE symbol=? ORDER BY revenue_pct DESC')),
            'quarters'=>$quarters,'eps_4q_cents'=>$quarters?round($quarters[0]['net_income_4q_cents']/$shares,2):null,
            'dividends'=>array_map(fn($r)=>['year'=>(int)$r['fiscal_year'],'per_share_cents'=>round($r['total_cents']/$shares,2)],$all('SELECT fiscal_year,total_cents FROM company_dividends WHERE symbol=? ORDER BY fiscal_year DESC'))];
    }
}
