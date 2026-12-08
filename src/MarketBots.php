<?php
declare(strict_types=1);
namespace MarketSim;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Random\Randomizer;
/**
 * House accounts that keep the order book alive. They are ordinary members with cash and shares and trade
 * through the same TradingEngine as players (fees, limits and guards included); they never appear on the leaderboard.
 *  - market_maker: quotes an 8-level ladder around a centre that is pulled toward the hidden fair value each tick
 *    and leaned against its inventory, so it does not run out of cash or shares.
 *  - noise: small random market orders, so the last price follows the ladder even when nobody plays.
 *  - momentum / value: chase a 6-quote trend / trade back toward fair value when 2% away.
 *  - panic: dumps part of its holding for a while after sharply negative news, then slowly rebuys.
 * Directional bots stop buying a stock once they hold twice their starting stake in it.
 */
final class MarketBots {
    public const BOTS=[
        'market_maker'=>['name'=>'造市商','cash'=>2000000000,'stock_value'=>300000000,'description'=>'在合理價上下掛 8 檔買賣單，提供流動性'],
        'noise'=>['name'=>'散戶','cash'=>500000000,'stock_value'=>50000000,'description'=>'隨機小額市價單，讓價格持續成交'],
        'momentum'=>['name'=>'動能派','cash'=>100000000,'stock_value'=>10000000,'description'=>'最近 6 次報價多半在漲就追買，多半在跌就追賣'],
        'value'=>['name'=>'價值派','cash'=>100000000,'stock_value'=>10000000,'description'=>'價格偏離合理價 2% 以上就反向交易'],
        'panic'=>['name'=>'恐慌賣壓','cash'=>100000000,'stock_value'=>20000000,'description'=>'重大利空後連續拋售持股 20 秒'],
    ];
    /**
     * Ladder offsets from the centre in parts per million (0.05% ... 10%), rounded outward to the TWSE tick grid.
     * The first level (2026-12-04) is the touch: bid and ask one tick apart around the centre, like a liquid TWSE
     * stock, instead of a 0.3% spread; the size at each old offset is unchanged.
     */
    public const LADDER_PPM=[500,1500,4000,8000,15000,25000,40000,60000,80000,100000];
    /** Offset whose quote size is the bots' order unit (the old first level), so bot trading keeps its scale. */
    private const UNIT_PPM=1500;
    /**
     * Players going all-in with initial cash needed to sweep an average company to the +-10% daily limit (2026-12-08).
     * At NT$100,000 starting cash, 5 players = NT$500,000 across 10% -> NT$50,000 resting notional per 1% of price.
     */
    public const PLAYERS_TO_LIMIT=4;
    public const NOTIONAL_PER_PCT_CENTS=4000000;
    /** Gentle bot order scale so bots provide background motion without drowning out real players. */
    public const BOT_NOTIONAL_PER_PCT_CENTS=2000000;
    /** Share of the gap between last trade and fair value the maker's centre closes each tick. */
    public const CENTRE_PULL_PCT=30;
    public const NOISE_CHANCE_PCT=60;
    /** The maker leans its quotes against its inventory: up to this many bps when holding twice (or none of) its target. */
    public const INVENTORY_SKEW_BPS=40;
    /** Directional bots stop adding to a stock above this multiple of their starting stake in it. */
    public const MAX_STAKE_MULTIPLE=2;
    /**
     * Directional bots also stop buying when their free cash falls below this share of their starting cash
     * (2026-12-06). The stake cap alone let the value bot spend 97% of its cash on stocks that kept falling, after
     * which it could only sell and the market lost its two-sided fair-value trader. Selling still refills the cash.
     */
    public const BUY_CASH_FLOOR_PCT=25;

    /** Depth of the symbol being processed, percent of perPct (see CompanyProfiles::depthPct). */
    private int $depth=100;
    /** Resting notional per 1% of price, scaled from competitions.initial_cash_cents. */
    private int $perPct=self::NOTIONAL_PER_PCT_CENTS;
    /** Recent quotes per symbol, newest first (see trend()). */
    private ?array $recent=null;
    public function __construct(private PDO $db,private TradingEngine $engine,private Randomizer $random=new Randomizer()) {}

    /** Creates missing bot accounts and seeds their starting shares for any symbol they do not hold yet. */
    public static function ensure(PDO $db): void {
        $db->beginTransaction();
        try{
            $db->query('SELECT id FROM competitions WHERE id=1 FOR UPDATE')->fetchAll();
            foreach(self::BOTS as $kind=>$bot){
                $q=$db->prepare('SELECT b.user_id,m.id mid FROM market_bots b LEFT JOIN memberships m ON m.user_id=b.user_id AND m.competition_id=1 WHERE b.kind=?');$q->execute([$kind]);$row=$q->fetch(PDO::FETCH_ASSOC);
                if(!$row){
                    $db->prepare("INSERT INTO users(name,username,email,password_hash,role) VALUES(?,NULL,NULL,'!bot-no-login','bot')")->execute([$bot['name']]);$uid=(int)$db->lastInsertId();
                    $db->prepare('INSERT INTO market_bots(user_id,kind,description) VALUES(?,?,?)')->execute([$uid,$kind,$bot['description']]);
                    $row=['user_id'=>$uid,'mid'=>null];
                }
                if(!$row['mid']){
                    $db->prepare('INSERT INTO memberships(competition_id,user_id,cash_cents,initial_cash_cents) VALUES(1,?,?,?)')->execute([$row['user_id'],$bot['cash'],$bot['cash']]);$mid=(int)$db->lastInsertId();
                    $db->prepare("INSERT INTO cash_ledger(membership_id,delta_cents,balance_after_cents,entry_type) VALUES(?,?,?,'initial')")->execute([$mid,$bot['cash'],$bot['cash']]);
                }else $mid=(int)$row['mid'];
                // Starting inventory is issued once per symbol (positions row absent), valued at the current quote.
                $db->prepare('INSERT INTO positions(membership_id,symbol,quantity,cost_basis_cents)
                    SELECT ?,p.symbol,CEIL(?/p.price_cents),CEIL(?/p.price_cents)*p.price_cents FROM prices p
                    WHERE p.batch_id=(SELECT id FROM market_batches WHERE competition_id=1 ORDER BY slot_at DESC LIMIT 1)
                      AND NOT EXISTS (SELECT 1 FROM positions x WHERE x.membership_id=? AND x.symbol=p.symbol)')->execute([$mid,$bot['stock_value'],$bot['stock_value'],$mid]);
            }
            $db->commit();
        }catch(\Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
    }

    /** One tick of bot activity; runs inside the worker transaction after fair values were updated. */
    public function run(int $batch,array $fair,DateTimeImmutable $now,?int $initialCashCents=null): void {
        $bots=[];foreach($this->db->query("SELECT b.kind,m.id FROM market_bots b JOIN memberships m ON m.user_id=b.user_id AND m.competition_id=1")->fetchAll(PDO::FETCH_ASSOC) as $b)$bots[$b['kind']]=(int)$b['id'];
        if(!isset($bots['market_maker']))return;
        $initialCashCents??=(int)($this->db->query('SELECT initial_cash_cents FROM competitions WHERE id=1')->fetchColumn()?:10000000);
        $this->perPct=max(100000,intdiv($initialCashCents*self::PLAYERS_TO_LIMIT,10));
        $panicNews=$this->panicNews($now);
        // Bigger companies get deeper quotes (sqrt of market cap), so they take more money to move.
        $depth=CompanyProfiles::depthPct(CompanyProfiles::all($this->db),$fair);
        foreach($fair as $symbol=>$value){
            $this->depth=$depth[$symbol]??100;
            $band=$this->engine->band($symbol,$now);$last=$this->engine->lastPrice($symbol);
            $centre=$last+intdiv(($value-$last)*self::CENTRE_PULL_PCT,100);
            $centre=(int)round($centre*(1-$this->inventorySkewBps($bots['market_maker'],$symbol,$centre)/10000));
            $centre=max($band['low'],min($band['high'],$centre));
            $this->engine->requote($bots['market_maker'],$symbol,$this->ladder($bots['market_maker'],$symbol,$centre,$band),$batch,$now);
            $unit=$this->unit($centre);
            if(isset($bots['noise'])&&$this->random->getInt(1,100)<=self::NOISE_CHANCE_PCT)
                $this->engine->botOrder($bots['noise'],$symbol,$this->random->getInt(0,1)?'buy':'sell',$this->random->getInt(1,max(1,intdiv($unit,3))),null,$batch,$now);
            if(isset($bots['momentum'])){
                $trend=$this->trend($symbol,$last);
                if($trend!==0&&($trend<0||$this->roomToBuy($bots['momentum'],'momentum',$symbol,$last)))$this->engine->botOrder($bots['momentum'],$symbol,$trend>0?'buy':'sell',max(1,intdiv($unit,3)),null,$batch,$now);
            }
            if(isset($bots['value'])){
                $last=$this->engine->lastPrice($symbol);
                if($last*1000<$value*980&&$this->roomToBuy($bots['value'],'value',$symbol,$last))$this->engine->botOrder($bots['value'],$symbol,'buy',max(1,intdiv($unit,2)),null,$batch,$now);
                elseif($last*1000>$value*1020||($last>=$value&&$this->refillingCash($bots['value'],'value',$symbol,$last)))$this->engine->botOrder($bots['value'],$symbol,'sell',max(1,intdiv($unit,2)),null,$batch,$now);
            }
            if(isset($bots['panic']))$this->panic($bots['panic'],$symbol,$panicNews[$symbol]??false,$unit,$batch,$now);
        }
    }
    /** Bid and ask levels around the centre, strictly ordered, inside the limit band, sized by cash and inventory. */
    private function ladder(int $mid,string $symbol,int $centre,array $band): array {
        $q=$this->db->prepare("SELECT m.cash_cents-COALESCE((SELECT SUM(reserved_cash_cents) FROM trade_instructions WHERE membership_id=m.id AND status='pending' AND NOT (symbol=? AND side='buy')),0) cash,
            COALESCE((SELECT quantity FROM positions WHERE membership_id=m.id AND symbol=?),0) shares,m.cash_cents total,(SELECT COUNT(*) FROM companies) n FROM memberships m WHERE m.id=?");
        $q->execute([$symbol,$symbol,$mid]);['cash'=>$cash,'shares'=>$shares,'total'=>$total,'n'=>$n]=$q->fetch(PDO::FETCH_ASSOC);$shares=(int)$shares;
        // Each stock's bids may use at most an equal share of the maker's cash, so stocks quoted later still get bids.
        $cash=min((int)$cash,intdiv((int)$total,max(1,(int)$n)));
        $bids=[];$asks=[];$prevBid=$centre;$prevAsk=$centre;$prevPpm=0;
        foreach(self::LADDER_PPM as $ppm){
            $qty=max(1,intdiv($this->perPct*$this->depth*($ppm-$prevPpm),100*10000*$centre));$prevPpm=$ppm;
            // The touch is exactly one tick wide around the centre (bid at or just below it), like a liquid TWSE stock;
            // deeper levels sit at the ppm offsets, always at least one tick beyond the previous level.
            if($ppm===self::LADDER_PPM[0]){$bid=MarketRules::floorTick($centre);$ask=MarketRules::tickUp($bid);}
            else{$bid=min(MarketRules::tickDown($prevBid),MarketRules::floorTick(intdiv($centre*(1000000-$ppm),1000000)));$ask=max(MarketRules::tickUp($prevAsk),MarketRules::ceilTick(intdiv($centre*(1000000+$ppm)+999999,1000000)));}
            if($bid>=$band['low']){$prevBid=$bid;$cost=$bid*$qty;$cost+=MarketRules::fee($cost);$take=$cost<=$cash?$qty:intdiv($cash,max(1,$bid+1));if($take>0){$bids[]=[$bid,$take];$cash-=$bid*$take+MarketRules::fee($bid*$take);}}
            if($ask<=$band['high']){$prevAsk=$ask;$take=min($qty,$shares);if($take>0){$asks[]=[$ask,$take];$shares-=$take;}}
        }
        return ['buy'=>$bids,'sell'=>$asks];
    }
    private function stakeValue(int $mid,string $symbol,int $price): int {
        $q=$this->db->prepare('SELECT COALESCE((SELECT quantity FROM positions WHERE membership_id=? AND symbol=?),0)');$q->execute([$mid,$symbol]);
        return (int)$q->fetchColumn()*$price;
    }
    private function roomToBuy(int $mid,string $kind,string $symbol,int $price): bool {
        if($this->stakeValue($mid,$symbol,$price)>=self::BOTS[$kind]['stock_value']*self::MAX_STAKE_MULTIPLE)return false;
        return $this->aboveCashFloor($mid,$kind);
    }
    /**
     * Below the cash floor and holding more of this stock than the starting stake: the value bot then sells at or
     * above fair value, not only 2% above (2026-12-06). Prices sit near fair most of the time, so without this it
     * stayed fully invested and idle for hours with no way back above the floor.
     */
    private function refillingCash(int $mid,string $kind,string $symbol,int $price): bool {
        return !$this->aboveCashFloor($mid,$kind)&&$this->stakeValue($mid,$symbol,$price)>self::BOTS[$kind]['stock_value'];
    }
    private function aboveCashFloor(int $mid,string $kind): bool {
        $q=$this->db->prepare("SELECT m.cash_cents-COALESCE((SELECT SUM(reserved_cash_cents) FROM trade_instructions WHERE membership_id=m.id AND status='pending'),0) FROM memberships m WHERE m.id=?");
        $q->execute([$mid]);
        return (int)$q->fetchColumn()*100>=self::BOTS[$kind]['cash']*self::BUY_CASH_FLOOR_PCT;
    }
    /** Positive when the maker holds more than its starting stake (quote lower to sell), negative when it holds less. */
    private function inventorySkewBps(int $mid,string $symbol,int $centre): int {
        $target=self::BOTS['market_maker']['stock_value'];$held=$this->stakeValue($mid,$symbol,$centre);
        return (int)round(max(-1.0,min(1.0,($held-$target)/$target))*self::INVENTORY_SKEW_BPS);
    }
    /** Typical bot order size for a stock at this price (the size of the 0.15% ladder step). */
    private function unit(int $centre): int {return max(1,intdiv(self::BOT_NOTIONAL_PER_PCT_CENTS*$this->depth*self::UNIT_PPM,100*10000*$centre));}
    /** +1 when at least 4 of the last 5 steps rose and the 6 quotes gained 0.6%, -1 for the mirror image, else 0. */
    private function trend(string $symbol,int $last): int {
        // The last five published quotes of every symbol, read once per tick through the (competition_id, slot_at)
        // index instead of sorting each symbol's whole history (2026-12-05). The tick's own batch has no prices yet,
        // so six batches cover five quotes.
        if($this->recent===null){$this->recent=[];
            foreach($this->db->query('SELECT p.symbol,p.price_cents FROM (SELECT id,slot_at FROM market_batches WHERE competition_id=1 ORDER BY slot_at DESC LIMIT 6) b JOIN prices p ON p.batch_id=b.id ORDER BY b.slot_at DESC')->fetchAll(PDO::FETCH_ASSOC) as $r)
                if(count($this->recent[$r['symbol']]??[])<5)$this->recent[$r['symbol']][]=(int)$r['price_cents'];}
        $p=array_reverse($this->recent[$symbol]??[]);$p[]=$last;if(count($p)<6)return 0;
        $up=$down=0;for($k=1;$k<6;$k++){$up+=$p[$k]>$p[$k-1]?1:0;$down+=$p[$k]<$p[$k-1]?1:0;}
        if($up>=4&&$p[5]*1000>=$p[0]*1006)return 1;if($down>=4&&$p[5]*1000<=$p[0]*994)return -1;return 0;
    }
    /** Symbols hit in the last 10 s by news whose combined impact is -60 bps or worse. */
    private function panicNews(DateTimeImmutable $now): array {
        $t=$now->setTimezone(new DateTimeZone('UTC'));
        $q=$this->db->prepare("SELECT i.symbol FROM event_impacts i JOIN game_events e ON e.id=i.event_id WHERE e.competition_id=1 AND e.active_at>? AND e.active_at<=? AND JSON_EXTRACT(e.payload,'$.cancelled_at') IS NULL GROUP BY i.symbol HAVING SUM(i.impact_bps)<=-60");
        $q->execute([$t->modify('-10 seconds')->format('Y-m-d H:i:s'),$t->format('Y-m-d H:i:s')]);
        return array_fill_keys($q->fetchAll(PDO::FETCH_COLUMN),true);
    }
    private function panic(int $mid,string $symbol,bool $news,int $unit,int $batch,DateTimeImmutable $now): void {
        $stamp=$now->setTimezone(new DateTimeZone('UTC'));
        if($news)$this->db->prepare('INSERT INTO bot_state(membership_id,symbol,panic_until) VALUES(?,?,?) ON DUPLICATE KEY UPDATE panic_until=GREATEST(panic_until,?)')->execute([$mid,$symbol,$u=$stamp->modify('+20 seconds')->format('Y-m-d H:i:s'),$u]);
        $q=$this->db->prepare('SELECT (SELECT panic_until FROM bot_state WHERE membership_id=? AND symbol=?) until,COALESCE((SELECT quantity FROM positions WHERE membership_id=? AND symbol=?),0) held');$q->execute([$mid,$symbol,$mid,$symbol]);$s=$q->fetch(PDO::FETCH_ASSOC);
        $held=(int)$s['held'];
        if($s['until']!==null&&$s['until']>=$stamp->format('Y-m-d H:i:s')){if($held>0)$this->engine->botOrder($mid,$symbol,'sell',max(1,intdiv($held,10)),null,$batch,$now);}
        // Calm again: rebuild the stake toward its starting size so there is something to sell next time.
        elseif($this->random->getInt(1,100)<=20&&$this->stakeValue($mid,$symbol,$this->engine->lastPrice($symbol))<self::BOTS['panic']['stock_value'])$this->engine->botOrder($mid,$symbol,'buy',max(1,intdiv($unit,2)),null,$batch,$now);
    }
}
