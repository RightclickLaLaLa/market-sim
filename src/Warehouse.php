<?php
declare(strict_types=1);
namespace MarketSim;
use PDO;
/**
 * Star schema over the trading tape (database/warehouse.sql) and the OLAP reports read from it.
 * fact_trading_daily is derived data: triggers keep it in step with trade_fills, rebuild() recomputes it and
 * audit() compares it row by row with a fresh aggregation of the tape.
 */
final class Warehouse {
    private const TYPE="CASE WHEN u.role='bot' THEN 'bot' WHEN i.channel='api' THEN 'agent' ELSE 'player' END";
    private const COLUMNS='competition_id,trade_date,symbol,side,trader_type,fills,quantity,turnover_cents,fee_cents';
    public const TRADER_TYPES=['player'=>'玩家','agent'=>'Agent','bot'=>'機器人'];
    public const REPORTS=['company','date','cube'];

    private static function aggregate(): string {
        $side=fn(string $side,string $instruction,string $fee)=>"SELECT f.competition_id,f.trade_date,f.symbol,'$side' side,".self::TYPE." trader_type,f.quantity,f.price_cents*f.quantity turnover,f.$fee fee
            FROM trade_fills f JOIN trade_instructions i ON i.id=f.$instruction JOIN memberships m ON m.id=i.membership_id JOIN users u ON u.id=m.user_id";
        return 'SELECT competition_id,trade_date,symbol,side,trader_type,COUNT(*) fills,SUM(quantity) quantity,SUM(turnover) turnover_cents,SUM(fee) fee_cents FROM ('
            .$side('buy','buy_instruction_id','buyer_fee_cents').' UNION ALL '.$side('sell','sell_instruction_id','seller_fee_cents')
            .') x GROUP BY competition_id,trade_date,symbol,side,trader_type';
    }

    /** Idempotent: channel column, dimension rows, procedures and triggers; rebuilds the fact table when out of step. */
    public static function migrate(PDO $db,bool $forceRebuild=false): void {
        if(!$db->query("SHOW COLUMNS FROM trade_instructions LIKE 'channel'")->fetch())
            $db->exec("ALTER TABLE trade_instructions ADD COLUMN channel ENUM('web','api') NULL COMMENT 'web: site, api: agent key, NULL: bot or before 2026-12-05'");
        foreach(preg_split('/^--;;\s*$/m',file_get_contents(dirname(__DIR__).'/database/warehouse.sql')) as $statement)
            if(trim(preg_replace('/^--.*$/m','',$statement))!=='')$db->exec($statement);
        // Two calendar years ahead of the data, plus any trade date outside that range.
        $db->exec("INSERT IGNORE INTO dim_date(date_key,year,quarter,month_key,week_start,day_of_week,is_weekend)
            WITH RECURSIVE d(x) AS (SELECT DATE('2026-01-01') UNION ALL SELECT x+INTERVAL 1 DAY FROM d WHERE x<'2027-12-31')
            SELECT x,YEAR(x),QUARTER(x),DATE_FORMAT(x,'%Y-%m'),x-INTERVAL WEEKDAY(x) DAY,WEEKDAY(x)+1,WEEKDAY(x)>=5 FROM d
            UNION SELECT x,YEAR(x),QUARTER(x),DATE_FORMAT(x,'%Y-%m'),x-INTERVAL WEEKDAY(x) DAY,WEEKDAY(x)+1,WEEKDAY(x)>=5 FROM (SELECT DISTINCT trade_date x FROM trade_fills) t");
        // Orders sent before the channel column existed: the agent audit log links API calls to the orders they filled.
        $relabelled=$db->exec("UPDATE trade_instructions i JOIN orders o ON o.instruction_id=i.id JOIN agent_audit a ON a.order_id=o.id SET i.channel='api' WHERE i.channel IS NULL");
        $total=fn(string $sql)=>(string)$db->query($sql)->fetchColumn();
        if($forceRebuild||$relabelled>0||$total("SELECT CONCAT(COUNT(*)*2,'/',COALESCE(SUM(quantity),0)*2) FROM trade_fills")!==$total("SELECT CONCAT(COALESCE(SUM(fills),0),'/',COALESCE(SUM(quantity),0)) FROM fact_trading_daily"))self::rebuild($db);
    }
    /** Recomputes the fact table while holding the market lock (no fill can be inserted half-way). */
    public static function rebuild(PDO $db): int {
        $db->beginTransaction();
        try{
            $db->query('SELECT id FROM competitions ORDER BY id FOR UPDATE')->fetchAll();
            $db->exec('DELETE FROM fact_trading_daily');
            $n=(int)$db->exec('INSERT INTO fact_trading_daily('.self::COLUMNS.') '.self::aggregate());
            $db->commit();return $n;
        }catch(\Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
    }
    /** Fact rows that differ from a fresh aggregation of the tape (0 = consistent). */
    public static function audit(PDO $db): int {
        $c=self::COLUMNS;
        return (int)$db->query('WITH fresh AS ('.self::aggregate()."), saved AS (SELECT $c FROM fact_trading_daily),
            diff AS ((SELECT $c FROM fresh EXCEPT SELECT $c FROM saved) UNION ALL (SELECT $c FROM saved EXCEPT SELECT $c FROM fresh))
            SELECT COUNT(*) FROM diff")->fetchColumn();
    }

    public function __construct(private PDO $db) {}

    /**
     * OLAP report. company: ROLLUP(sector, company); date: ROLLUP(month, week, day); cube: CUBE(sector, trader type),
     * written as ROLLUP plus the missing grouping set because MySQL has no CUBE. Filters slice by date range and,
     * for the two ROLLUP reports, by buyer type. Market turnover counts the buy side only, so each fill counts once.
     */
    public function report(array $input): array {
        $report=$input['report']??'company';if(!is_string($report)||!in_array($report,self::REPORTS,true))throw new GameError('分析報表不存在。','invalid_report',422);
        $range=$this->db->query('SELECT MIN(trade_date),MAX(trade_date) FROM fact_trading_daily WHERE competition_id=1')->fetch(PDO::FETCH_NUM);
        $from=$this->day($input['from']??null)??$range[0]??gmdate('Y-m-d');$to=$this->day($input['to']??null)??$range[1]??gmdate('Y-m-d');
        $trader=$input['trader']??'';if(!is_string($trader)||($trader!==''&&!isset(self::TRADER_TYPES[$trader])))throw new GameError('交易者類型不正確。','invalid_trader',422);
        $where='f.competition_id=1 AND f.trade_date BETWEEN ? AND ?';$args=[$from,$to];
        $buyer=$report!=='cube'&&$trader!=='';if($buyer){$where.=' AND f.trader_type=?';$args[]=$trader;}
        $measures='SUM(f.turnover_cents) AS turnover_cents, SUM(f.quantity) AS quantity, SUM(f.fills) AS fills';
        $sql=match($report){
            'company'=>"SELECT c.sector, f.symbol, IF(GROUPING(f.symbol), NULL, MAX(c.name)) AS name, GROUPING(c.sector) AS g1, GROUPING(f.symbol) AS g2, $measures
FROM fact_trading_daily f JOIN companies c ON c.symbol = f.symbol
WHERE $where AND f.side = 'buy'
GROUP BY c.sector, f.symbol WITH ROLLUP",
            'date'=>"SELECT d.month_key, d.week_start, d.date_key, GROUPING(d.month_key) AS g1, GROUPING(d.week_start) AS g2, GROUPING(d.date_key) AS g3, $measures
FROM fact_trading_daily f JOIN dim_date d ON d.date_key = f.trade_date
WHERE $where AND f.side = 'buy'
GROUP BY d.month_key, d.week_start, d.date_key WITH ROLLUP",
            'cube'=>"-- MySQL 沒有 CUBE：CUBE(產業, 交易者) = ROLLUP(產業, 交易者) ∪ GROUP BY 交易者
SELECT c.sector, f.trader_type, GROUPING(c.sector) AS g1, GROUPING(f.trader_type) AS g2,
       SUM(IF(f.side = 'buy', f.turnover_cents, 0)) AS buy_cents, SUM(IF(f.side = 'sell', f.turnover_cents, 0)) AS sell_cents
FROM fact_trading_daily f JOIN companies c ON c.symbol = f.symbol
WHERE $where
GROUP BY c.sector, f.trader_type WITH ROLLUP
UNION ALL
SELECT NULL, f.trader_type, 1, 0,
       SUM(IF(f.side = 'buy', f.turnover_cents, 0)), SUM(IF(f.side = 'sell', f.turnover_cents, 0))
FROM fact_trading_daily f
WHERE $where
GROUP BY f.trader_type",
        };
        if($report==='cube')$args=[...$args,...$args];
        $started=hrtime(true);$q=$this->db->prepare($sql);$q->execute($args);$rows=$q->fetchAll(PDO::FETCH_ASSOC);$ms=(hrtime(true)-$started)/1e6;
        foreach($rows as &$row)foreach($row as $k=>$v)if($v!==null&&preg_match('/^(g\d|turnover_cents|quantity|fills|buy_cents|sell_cents)$/',$k))$row[$k]=(int)$v;unset($row);
        return ['report'=>$report,'from'=>$from,'to'=>$to,'available'=>['from'=>$range[0],'to'=>$range[1]],'trader'=>$buyer?$trader:null,
            'trader_types'=>self::TRADER_TYPES,'rows'=>$rows,'sql'=>$sql,'params'=>$args,'query_ms'=>round($ms,2)];
    }
    private function day(mixed $value): ?string {
        if($value===null||$value==='')return null;
        if(!is_string($value)||!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$value)||!checkdate((int)substr($value,5,2),(int)substr($value,8,2),(int)substr($value,0,4)))throw new GameError('日期格式應為 YYYY-MM-DD。','invalid_date',422);
        return $value;
    }
}
