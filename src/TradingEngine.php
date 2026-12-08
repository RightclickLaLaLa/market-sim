<?php
declare(strict_types=1);
namespace MarketSim;
use PDO;
use DateTimeImmutable;
use DateTimeZone;
/**
 * Continuous limit order book. Every write runs inside a transaction that first locks the competition row,
 * so the worker, players, agents and bots are serialized; within it rows are locked membership -> instruction.
 * Incoming orders trade against resting limit orders by price, then time (id); the fill price is the resting price.
 * Time in force follows TWSE continuous trading (2026-12-04): ROD rests until filled or the end of the Taipei trading
 * day, IOC fills what it can and cancels the rest, FOK fills completely or not at all. A market ROD remainder rests
 * as a market order: it has priority over every limit order, trades at the best limit price on its own side of the
 * book (else the incoming limit price or the last price), and reserves cash at today's limit-up price.
 * Buy and cover are bids; sell and short are asks. Nobody trades with their own orders.
 */
final class TradingEngine {
    public function __construct(private PDO $db,private array $market) {}
    /**
     * Per-instance memo of the last price and today's band of each symbol. An engine lives for one request or one
     * worker tick, inside the market lock, and every fill it makes goes through settle(), which keeps the memo
     * current; the worker asks for these a few hundred times per tick (2026-12-05).
     */
    private array $lastPrices=[];
    private array $bands=[];

    /** @param string $channel 'web' (site) or 'api' (agent key); recorded for the trading fact table. */
    public function order(int $userId,array $input,DateTimeImmutable $now,string $channel='web'): array {
        $clockStarted=hrtime(true);
        extract($this->normalize($userId,$input));
        return $this->tx(function()use($userId,$symbol,$side,$qty,$type,$limit,$tif,$lev,$key,$hash,$now,$clockStarted,$channel){
            $comp=$this->one('SELECT * FROM competitions WHERE id=1 FOR UPDATE');
            $m=$this->one('SELECT * FROM memberships WHERE competition_id=1 AND user_id=? FOR UPDATE',[$userId]);
            if(!$m)throw new GameError('先加入競賽。','not_joined',409);$mid=(int)$m['id'];
            $existing=$this->one('SELECT * FROM trade_instructions WHERE membership_id=? AND idempotency_key=?',[$mid,$key]);
            if($existing){if($existing['request_hash']!==$hash)throw new GameError('這個識別碼已經用在別的委託。','key_conflict',409);return $this->view($existing);}
            $old=$this->one('SELECT * FROM orders WHERE membership_id=? AND idempotency_key=? AND instruction_id IS NULL',[$mid,$key]);
            if($old){if($old['request_hash']!==$hash)throw new GameError('這個識別碼已經用在別的委託。','key_conflict',409);
                $this->run("INSERT INTO trade_instructions(membership_id,symbol,side,order_type,quantity,filled_quantity,status,idempotency_key,request_hash,created_at,completed_at,order_id) VALUES(?,?,?,'market',?,?,'filled',?,?,?,?,?)",[$mid,$symbol,$side,$qty,$qty,$key,$hash,$old['created_at'],$old['created_at'],$old['id']]);
                $id=(int)$this->db->lastInsertId();$this->run('UPDATE orders SET instruction_id=? WHERE id=?',[$id,$old['id']]);
                return $this->view($this->one('SELECT * FROM trade_instructions WHERE id=?',[$id]));}
            // Preserve the caller's clock while accounting for time spent waiting for locks.
            $now=$this->elapsedNow($now,$clockStarted);
            $this->checkCompetition($comp,$now);
            $f=$this->feasibility($mid,compact('symbol','side','qty','type','limit','tif')+['leverage'=>$lev],$now);
            $id=$this->insertInstruction($mid,$symbol,$side,$type,$qty,$limit,$f['reserve'],$key,$hash,$now,null,$tif,$f['protect'],$channel,$lev);
            $this->match($id,$f['batch'],$now);
            return $this->view($this->one('SELECT * FROM trade_instructions WHERE id=?',[$id]));
        });
    }
    private function normalize(int $userId,array $input): array {
        $user=(new Users($this->db))->get($userId);
        if(!$user||$user['is_demo']||$user['username']===null)throw new GameError('要用註冊過的帳號。','registration_required',403);
        $symbol=$input['symbol']??null;$side=$input['side']??null;$qty=$input['quantity']??null;$type=$input['order_type']??'market';$limit=$input['limit_price_cents']??null;$key=$input['idempotency_key']??null;$tifIn=$input['time_in_force']??null;$levIn=$input['leverage']??1;
        if(!is_string($symbol)||!isset($this->market['companies'][$symbol]))throw new GameError('沒有這檔股票。','invalid_symbol');
        if(!in_array($side,['buy','sell','short','cover'],true))throw new GameError('交易方向不對。','invalid_side');
        if(!is_int($qty)||$qty<1||$qty>1000000)throw new GameError('股數要是 1–1,000,000 的整數。','invalid_quantity');
        if(!in_array($type,['market','limit'],true))throw new GameError('委託種類不正確。','invalid_order_type');
        if($type==='limit'&&(!is_int($limit)||$limit<100||$limit>2147483647))throw new GameError('限價最少 1 元（100 分），要是整數分。','invalid_limit_price');
        if($type==='limit'&&!MarketRules::onTick($limit))throw new GameError(sprintf('限價 %s 元不符合升降單位：這個價位每檔 %s 元，可改為 %s 或 %s 元。',number_format($limit/100,2),number_format(MarketRules::tick($limit)/100,2),number_format(MarketRules::floorTick($limit)/100,2),number_format(MarketRules::ceilTick($limit)/100,2)),'invalid_tick_size');
        if($type==='market')$limit=null;
        if($tifIn!==null&&!in_array($tifIn,['ROD','IOC','FOK'],true))throw new GameError('有效期別只能是 ROD、IOC 或 FOK。','invalid_time_in_force');
        if(!is_int($levIn)||!in_array($levIn,Leverage::LEVELS,true))throw new GameError('槓桿倍數要是 '.implode('、',Leverage::LEVELS).' 倍。','invalid_leverage');
        $lev=in_array($side,['buy','short'],true)?$levIn:1;
        $tif=$tifIn??self::defaultTif($type);
        if(!is_string($key)||!preg_match('/^[A-Za-z0-9_-]{8,64}$/D',$key))throw new GameError('訂單識別碼不正確。','invalid_key');
        // The default time in force keeps the hash of orders sent before time_in_force existed.
        $terms=$type==='market'?[$symbol,$side,$qty]:[$symbol,$side,$qty,$type,$limit];if($tif!==self::defaultTif($type))$terms[]=$tif;if($lev>1)$terms[]='x'.$lev;
        $hash=hash('sha256',json_encode($terms,JSON_THROW_ON_ERROR));
        return compact('symbol','side','qty','type','limit','tif','lev','key','hash');
    }
    /** Before time in force existed limit orders rested (ROD) and market orders cancelled their remainder (IOC). */
    public static function defaultTif(string $type): string {return $type==='limit'?'ROD':'IOC';}
    private static function tifOf(array $i): string {return $i['time_in_force']??self::defaultTif($i['order_type']);}
    private function checkCompetition(?array $comp,DateTimeImmutable $now): void {
        if(!$comp||$comp['status']!=='active'||MarketWindow::hasEnded($comp,$now))throw new GameError('這場競賽已結束。','competition_closed',409);
        if($now<new DateTimeImmutable($comp['starts_at'],new DateTimeZone('UTC')))throw new GameError('競賽還沒開始。','competition_not_started',409);
        if($now->getTimestamp()-(new DateTimeImmutable($comp['last_tick_at'],new DateTimeZone('UTC')))->getTimestamp()>MarketClock::seconds($comp,MarketRules::STALE_QUOTE_SECONDS))throw new GameError('行情暫停更新中。','stale_market',409);
    }
    /** Validates an order against the book and the member's free resources; returns the cash it must reserve while resting. */
    private function feasibility(int $mid,array $request,DateTimeImmutable $now): array {
        extract($request);
        $batch=$this->latestBatch();
        ['low'=>$lo,'high'=>$hi,'ref'=>$ref]=$this->band($symbol,$now);
        if($type==='limit'&&($limit<$lo||$limit>$hi))throw new GameError(sprintf('限價要在今天的漲跌停 %s–%s 元之間。',number_format($lo/100,2),number_format($hi/100,2)),'price_limit',409);
        $r=$this->resources($mid,$symbol);$bid=in_array($side,['buy','cover'],true);
        if($side==='sell'&&$qty>$r['available_quantity'])throw new GameError('可賣股數不足。','insufficient_shares',409);
        if($side==='cover'&&$qty>$r['cover_quantity'])throw new GameError('可買回股數不足。','insufficient_short_shares',409);
        $tif??=self::defaultTif($type);
        $walk=$this->walk($symbol,$bid,$qty,$limit,$mid,$lo,$hi);
        if($tif==='FOK'&&$walk['quantity']<$qty)throw new GameError('現在不能馬上全部成交，FOK 委託整筆取消。','fok_not_filled',409);
        if($type==='market'&&$tif!=='ROD'&&$walk['quantity']===0)throw new GameError('現在沒有可以成交的對手掛單。','no_liquidity',409);
        $reserve=0;
        // A resting market ROD may fill anywhere up to the limit, so its remainder is reserved at the limit-up price.
        // The part the visible book fills at once is reserved at the book's prices (2026-12-06; before, every share was
        // reserved at limit-up, so "max" bought about 9% fewer shares than the cash could pay for).
        $protect=$type==='market'&&$tif==='ROD'?$hi:null;
        $lev=max(1,(int)($leverage??1));
        if($side==='buy'||$side==='short'){
            $basis=$limit??$protect;
            if($limit!==null)$reserve=Leverage::margin($limit*$qty,$lev)+MarketRules::fee($limit*$qty);
            elseif($protect!==null){$rest=$qty-$walk['quantity'];$reserve=Leverage::margin($walk['amount'],$lev)+$walk['fee']+Leverage::margin($rest*$protect,$lev)+MarketRules::fee($rest*$protect);}
            $need=$basis!==null?$reserve:Leverage::margin($walk['amount'],$lev)+$walk['fee'];
            if($need>$r['available_cash_cents'])throw new GameError('可用資金不足（含手續費）。','insufficient_cash',409);
        }
        if($side==='short'||$side==='cover'){
            $short=$this->one('SELECT * FROM short_positions WHERE membership_id=? AND symbol=?',[$mid,$symbol]);
            if($short&&$short['risk_error'])throw new GameError('這筆空單要找管理員處理。','short_risk_error',409);
            if($side==='cover'&&$walk['quantity']>0){$owned=(int)$short['quantity'];$q=$walk['quantity'];$locked=$q===$owned?(int)$short['proceeds_cents']+(int)$short['collateral_cents']:intdiv(((int)$short['proceeds_cents']+(int)$short['collateral_cents'])*$q,$owned);
                if($locked<$walk['amount'])throw new GameError('買回金額超過鎖定款，要找管理員處理。','cover_exceeds_locked_funds',409);}
        }
        return ['batch'=>$batch,'reserve'=>$reserve,'protect'=>$protect,'tif'=>$tif,'walk'=>$walk,'low'=>$lo,'high'=>$hi,'ref'=>$ref];
    }
    /** Resting orders an incoming order would meet, in matching order (read-only estimate; matching re-checks). */
    private function walk(string $symbol,bool $bid,int $qty,?int $limit,int $mid,int $lo,int $hi): array {
        $rows=$this->all('SELECT limit_price_cents p,quantity-filled_quantity q FROM trade_instructions WHERE symbol=? AND status=\'pending\' AND order_type=\'limit\' AND side IN '.($bid?"('sell','short')":"('buy','cover')").' AND membership_id<>? AND limit_price_cents BETWEEN ? AND ?'.($limit===null?'':($bid?' AND limit_price_cents<=?':' AND limit_price_cents>=?')).' ORDER BY limit_price_cents '.($bid?'ASC':'DESC').',id LIMIT '.MarketRules::MAX_FILLS_PER_ORDER,array_merge([$symbol,$mid,$lo,$hi],$limit===null?[]:[$limit]));
        $market=$this->one('SELECT COALESCE(SUM(quantity-filled_quantity),0) q FROM trade_instructions WHERE symbol=? AND status=\'pending\' AND order_type=\'market\' AND side IN '.($bid?"('sell','short')":"('buy','cover')").' AND membership_id<>?',[$symbol,$mid]);
        if((int)$market['q']>0)array_unshift($rows,['p'=>$this->marketMakerPrice($symbol,$bid,$limit,$lo,$hi),'q'=>(int)$market['q']]);
        $left=$qty;$amount=0;$fee=0;$best=null;
        foreach($rows as $row){if($left===0)break;$take=min($left,(int)$row['q']);$best??=(int)$row['p'];$amount+=$take*(int)$row['p'];$fee+=MarketRules::fee($take*(int)$row['p']);$left-=$take;}
        return ['quantity'=>$qty-$left,'amount'=>$amount,'fee'=>$fee,'best_price_cents'=>$best];
    }
    private function insertInstruction(int $mid,string $symbol,string $side,string $type,int $qty,?int $limit,int $reserve,string $key,string $hash,DateTimeImmutable $now,?string $reason=null,?string $tif=null,?int $protect=null,?string $channel=null,int $leverage=1): int {
        $tif??=self::defaultTif($type);
        $this->run('INSERT INTO trade_instructions(membership_id,symbol,side,order_type,quantity,limit_price_cents,reserved_cash_cents,idempotency_key,request_hash,created_at,reason,time_in_force,protect_price_cents,channel,leverage) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',[$mid,$symbol,$side,$type,$qty,$limit,$reserve,$key,$hash,$this->stamp($now),$reason,$tif,$protect,$channel,$leverage]);
        return (int)$this->db->lastInsertId();
    }
    /** Trades an instruction against the opposite side of the book until it is filled, the book runs out, or limits stop it. */
    public function match(int $id,int $batch,DateTimeImmutable $now): void {
        $i=$this->one('SELECT * FROM trade_instructions WHERE id=? FOR UPDATE',[$id]);
        $bid=in_array($i['side'],['buy','cover'],true);['low'=>$lo,'high'=>$hi]=$this->band($i['symbol'],$now);
        for($n=0;$n<MarketRules::MAX_FILLS_PER_ORDER;$n++){
            if($i['status']!=='pending'||(int)$i['quantity']===(int)$i['filled_quantity'])break;
            $limit=$i['limit_price_cents']===null?null:(int)$i['limit_price_cents'];
            // Resting market orders (market ROD remainders) have priority over every limit order, oldest first.
            $maker=$this->one('SELECT * FROM trade_instructions WHERE symbol=? AND status=\'pending\' AND order_type=\'market\' AND side IN '.($bid?"('sell','short')":"('buy','cover')").' AND membership_id<>? AND id<>? ORDER BY id LIMIT 1 FOR UPDATE',[$i['symbol'],$i['membership_id'],$i['id']]);
            $price=$maker?$this->marketMakerPrice($i['symbol'],$bid,$limit,$lo,$hi):null;
            if(!$maker){
            $maker=$this->one('SELECT * FROM trade_instructions WHERE symbol=? AND status=\'pending\' AND order_type=\'limit\' AND side IN '.($bid?"('sell','short')":"('buy','cover')").' AND membership_id<>? AND limit_price_cents BETWEEN ? AND ?'.($limit===null?'':($bid?' AND limit_price_cents<=?':' AND limit_price_cents>=?')).' ORDER BY limit_price_cents '.($bid?'ASC':'DESC').',id LIMIT 1 FOR UPDATE',array_merge([$i['symbol'],$i['membership_id'],$lo,$hi],$limit===null?[]:[$limit]));
            if(!$maker)break;$price=(int)$maker['limit_price_cents'];}
            $qty=min((int)$i['quantity']-(int)$i['filled_quantity'],(int)$maker['quantity']-(int)$maker['filled_quantity']);
            $this->db->exec('SAVEPOINT book_fill');
            try{$this->settle($bid?$i:$maker,$bid?$maker:$i,$qty,$price,$bid?'buy':'sell',$batch,$now);$this->db->exec('RELEASE SAVEPOINT book_fill');}
            catch(FillRejected $e){
                $this->db->exec('ROLLBACK TO SAVEPOINT book_fill');
                $this->cancelInstruction($e->instructionId,$e->error->tag,$now);
                if($e->instructionId===(int)$i['id'])return;
            }
            $i=$this->one('SELECT * FROM trade_instructions WHERE id=?',[$id]);
        }
        // A resting market ROD keeps remainder x limit-up reserved (the reservation_formula audit). If the immediate fills
        // cost a few cents more than the walk estimated and the cash is not free, the remainder is cancelled instead.
        if($i['status']==='pending'&&$i['limit_price_cents']===null&&$i['protect_price_cents']!==null&&in_array($i['side'],['buy','short'],true)){
            $left=(int)$i['quantity']-(int)$i['filled_quantity'];$lev=max(1,(int)($i['leverage']??1));$want=Leverage::margin($left*(int)$i['protect_price_cents'],$lev)+MarketRules::fee($left*(int)$i['protect_price_cents']);
            if((int)$i['reserved_cash_cents']!==$want){
                $this->db->exec('SAVEPOINT rest_reserve');
                try{$this->run('UPDATE trade_instructions SET reserved_cash_cents=? WHERE id=?',[$want,$id]);$this->db->exec('RELEASE SAVEPOINT rest_reserve');}
                catch(\PDOException $e){$this->db->exec('ROLLBACK TO SAVEPOINT rest_reserve');$this->cancelInstruction($id,'insufficient_cash',$now);return;}
            }
        }
        // IOC (and the rare FOK that lost liquidity to a rejected fill) cancel what is left; ROD keeps resting.
        if($i['status']==='pending'&&self::tifOf($i)!=='ROD')$this->cancelInstruction($id,(int)$i['filled_quantity']>0?'partial_no_liquidity':'no_liquidity',$now);
    }
    /**
     * Fill price against a resting market order, standing in for TWSE's conversion reference price: the best limit
     * price on the resting order's own side, bounded by the incoming limit; without one, the incoming limit or the
     * last price. Always inside today's band. $bid is true when the incoming order buys.
     */
    private function marketMakerPrice(string $symbol,bool $bid,?int $limit,int $lo,int $hi): int {
        $best=$this->one('SELECT '.($bid?'MIN':'MAX').'(limit_price_cents) p FROM trade_instructions WHERE symbol=? AND status=\'pending\' AND order_type=\'limit\' AND side IN '.($bid?"('sell','short')":"('buy','cover')").' AND limit_price_cents BETWEEN ? AND ?',[$symbol,$lo,$hi])['p'];
        $p=$best!==null?(int)$best:($limit??$this->lastPrice($symbol));
        if($limit!==null)$p=$bid?min($p,$limit):max($p,$limit);
        // The last price may predate the tick rules; round toward the incoming order's side so its limit still holds.
        return max($lo,min($hi,$bid?MarketRules::floorTick($p):MarketRules::ceilTick($p)));
    }
    /** ROD orders are valid for one Taipei trading day: at the first tick of a new day earlier pending orders lapse. */
    public function expireDay(DateTimeImmutable $now): int {
        $start=(new DateTimeImmutable(MarketRules::tradeDate($now).' 00:00:00',new DateTimeZone('Asia/Taipei')))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $q=$this->db->prepare("UPDATE trade_instructions SET status='cancelled',reserved_cash_cents=0,completed_at=?,reason='expired_end_of_day' WHERE status='pending' AND created_at<?");
        $q->execute([$this->stamp($now),$start]);return $q->rowCount();
    }
    private function settle(array $buy,array $sell,int $qty,int $price,string $taker,int $batch,DateTimeImmutable $now): void {
        $amount=$qty*$price;$buyFee=MarketRules::fee($amount);$sellFee=MarketRules::fee($amount);
        $this->run('INSERT INTO trade_fills(competition_id,symbol,trade_date,batch_id,price_cents,quantity,buy_instruction_id,sell_instruction_id,buyer_membership_id,seller_membership_id,taker_side,buyer_fee_cents,seller_fee_cents,created_at) VALUES(1,?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [$buy['symbol'],MarketRules::tradeDate($now),$batch,$price,$qty,$buy['id'],$sell['id'],$buy['membership_id'],$sell['membership_id'],$taker,$buyFee,$sellFee,$now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.v')]);
        $fill=(int)$this->db->lastInsertId();
        $this->applyParty($buy,$qty,$price,$buyFee,$fill,$batch,$now,$taker==='buy');
        $this->applyParty($sell,$qty,$price,$sellFee,$fill,$batch,$now,$taker==='sell');
        $this->lastPrices[$buy['symbol']]=$price;
    }
    /** Moves cash, shares and short collateral for one side of a fill. The instruction is updated before cash so reservations never exceed cash. */
    private function applyParty(array $i,int $qty,int $price,int $fee,int $fill,int $batch,DateTimeImmutable $now,bool $taker=false): void {
        try{
            $mid=(int)$i['membership_id'];$symbol=$i['symbol'];$side=$i['side'];$amount=$qty*$price;
            $m=$this->one('SELECT * FROM memberships WHERE id=? FOR UPDATE',[$mid]);
            $cur=$this->one('SELECT * FROM trade_instructions WHERE id=? FOR UPDATE',[$i['id']]);
            if($cur['status']!=='pending'||(int)$cur['quantity']-(int)$cur['filled_quantity']<$qty)throw new GameError('委託已經不在委託簿上。','instruction_not_pending',409);
            $filled=(int)$cur['filled_quantity']+$qty;$left=(int)$cur['quantity']-$filled;
            $basis=$cur['limit_price_cents']??$cur['protect_price_cents'];$lev=max(1,(int)($cur['leverage']??1));
            $reserved=($side==='buy'||$side==='short')&&$basis!==null&&$left>0?Leverage::margin($left*(int)$basis,$lev)+MarketRules::fee($left*(int)$basis):0;
            // An incoming market ROD reserved its immediate part at book prices, below limit-up: spend from what it
            // reserved instead of re-reserving the rest at limit-up. match() restores the exact formula afterwards.
            if($taker&&$cur['limit_price_cents']===null&&$cur['protect_price_cents']!==null&&$reserved>0)$reserved=max(0,min($reserved,(int)$cur['reserved_cash_cents']-Leverage::margin($amount,$lev)-$fee));
            $otherReserved=(int)$this->one("SELECT COALESCE(SUM(reserved_cash_cents),0) n FROM trade_instructions WHERE membership_id=? AND status='pending' AND id<>?",[$mid,$cur['id']])['n'];
            $cash=(int)$m['cash_cents'];$free=$cash-$otherReserved-$reserved;
            if($side==='buy'||$side==='sell'){
                $p=$this->one('SELECT * FROM positions WHERE membership_id=? AND symbol=? FOR UPDATE',[$mid,$symbol]);
                $owned=(int)($p['quantity']??0);$cost=(int)($p['cost_basis_cents']??0);$ownedLoan=(int)($p['loan_cents']??0);
                if($side==='buy'){$margin=Leverage::margin($amount,$lev);$loan=$amount-$margin;if($margin+$fee>$free)throw new GameError('成交時資金不足（含手續費）。','insufficient_cash',409);$next=$owned+$qty;$nextCost=$cost+$amount+$fee;$nextLoan=$ownedLoan+$loan;$delta=-$margin-$fee;}
                else{if($qty>$owned)throw new GameError('可賣股數不足。','insufficient_shares',409);$next=$owned-$qty;$nextCost=$next===0?0:$cost-intdiv($cost*$qty+intdiv($owned,2),$owned);$repay=$next===0?$ownedLoan:intdiv($ownedLoan*$qty+intdiv($owned,2),$owned);$nextLoan=$ownedLoan-$repay;$delta=$amount-$repay-$fee;
                    if($cash+$delta<$otherReserved+$reserved){if($cur['reason']==='maintenance_cover')$delta=-max(0,$cash-$otherReserved-$reserved);else throw new GameError('現金不足以補齊槓桿虧損與手續費。','insufficient_cash',409);}}
                $this->run('INSERT INTO positions(membership_id,symbol,quantity,cost_basis_cents,loan_cents) VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE quantity=?,cost_basis_cents=?,loan_cents=?',[$mid,$symbol,$next,$nextCost,$nextLoan,$next,$nextCost,$nextLoan]);
            }else{
                $s=$this->one('SELECT * FROM short_positions WHERE membership_id=? AND symbol=? FOR UPDATE',[$mid,$symbol]);
                if($s&&$s['risk_error'])throw new GameError('這筆空單要找管理員處理。','short_risk_error',409);
                if($side==='short'){
                    $margin=Leverage::margin($amount,$lev);
                    if($margin+$fee>$free)throw new GameError('成交時保證金不足（含手續費）。','insufficient_cash',409);
                    $n=(int)($s['quantity']??0)+$qty;$proceeds=(int)($s['proceeds_cents']??0)+$amount;$collateral=(int)($s['collateral_cents']??0)+$margin;$sLev=max($lev,(int)($s['leverage']??1));
                    if($sLev<=1){if(($proceeds+$collateral)*100<$n*$price*130)throw new GameError('維持率不足。','insufficient_margin',409);}
                    elseif(($proceeds+$collateral)-$n*$price<intdiv($collateral*30,100))throw new GameError('維持率不足。','insufficient_margin',409);
                    $delta=-$margin-$fee;
                    $this->run('INSERT INTO short_positions(membership_id,symbol,quantity,proceeds_cents,collateral_cents,leverage) VALUES(?,?,?,?,?,?) ON DUPLICATE KEY UPDATE quantity=?,proceeds_cents=?,collateral_cents=?,leverage=?,risk_error=NULL',[$mid,$symbol,$n,$proceeds,$collateral,$sLev,$n,$proceeds,$collateral,$sLev]);
                }else{
                    $owned=(int)($s['quantity']??0);if($qty>$owned)throw new GameError('可買回股數不足。','insufficient_short_shares',409);
                    $proceeds=$qty===$owned?(int)$s['proceeds_cents']:intdiv((int)$s['proceeds_cents']*$qty,$owned);$collateral=$qty===$owned?(int)$s['collateral_cents']:intdiv((int)$s['collateral_cents']*$qty,$owned);
                    if($proceeds+$collateral<$amount)throw new GameError('買回金額超過鎖定款，要找管理員處理。','cover_exceeds_locked_funds',409);
                    $delta=$proceeds+$collateral-$amount-$fee;
                    if($cash+$delta<$otherReserved+$reserved)throw new GameError('現金不足以支付手續費。','insufficient_cash',409);
                    $this->run('UPDATE short_positions SET quantity=quantity-?,proceeds_cents=proceeds_cents-?,collateral_cents=collateral_cents-?,leverage=IF(quantity-?=0,1,leverage),risk_error=NULL WHERE membership_id=? AND symbol=?',[$qty,$proceeds,$collateral,$qty,$mid,$symbol]);
                }
            }
            $this->run("UPDATE trade_instructions SET filled_quantity=?,reserved_cash_cents=?,status=?,completed_at=? WHERE id=?",[$filled,$reserved,$left===0?'filled':'pending',$left===0?$this->stamp($now):null,$cur['id']]);
            $balance=$cash+$delta;$this->run('UPDATE memberships SET cash_cents=? WHERE id=?',[$balance,$mid]);
            // House bots keep only the trade_fills row (it carries both sides' price, quantity and fee); their cash
            // is audited from the tape. Players also get an execution row and a ledger row for their statements.
            if($this->isBot($mid))return;
            $source=$cur['reason']==='maintenance_cover'?'forced_cover':'user';
            $this->run('INSERT INTO orders(membership_id,symbol,side,quantity,batch_id,price_cents,amount_cents,fee_cents,idempotency_key,request_hash,created_at,source,instruction_id,fill_id) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)',[$mid,$symbol,$side,$qty,$batch,$price,$amount,$fee,$cur['idempotency_key'],$cur['request_hash'],$this->stamp($now),$source,$cur['id'],$fill]);
            $oid=(int)$this->db->lastInsertId();
            $this->run('INSERT INTO cash_ledger(membership_id,order_id,delta_cents,balance_after_cents) VALUES(?,?,?,?)',[$mid,$oid,$delta,$balance]);
            $this->run('UPDATE trade_instructions SET order_id=? WHERE id=?',[$oid,$cur['id']]);
        }catch(GameError $e){throw new FillRejected((int)$i['id'],$e);}
    }
    private array $botCache=[];
    private function isBot(int $mid): bool {
        return $this->botCache[$mid]??=(bool)$this->one("SELECT 1 x FROM memberships m JOIN users u ON u.id=m.user_id WHERE m.id=? AND u.role='bot'",[$mid]);
    }
    /** Consistent read snapshot, without writes or rollback simulation. */
    public function preview(int $userId,array $input,DateTimeImmutable $now): array {
        $clockStarted=hrtime(true);
        $n=$this->normalize($userId,$input);
        return $this->tx(function()use($userId,$n,$now,$clockStarted){
            extract($n);$comp=$this->one('SELECT * FROM competitions WHERE id=1');$m=$this->one('SELECT * FROM memberships WHERE competition_id=1 AND user_id=?',[$userId]);
            if(!$m)throw new GameError('Join the competition first.','not_joined',409);
            $existing=$this->one('SELECT * FROM trade_instructions WHERE membership_id=? AND idempotency_key=?',[$m['id'],$key]);$old=$existing?null:$this->one('SELECT * FROM orders WHERE membership_id=? AND idempotency_key=? AND instruction_id IS NULL',[$m['id'],$key]);
            $result=['preview_only'=>true,'valid'=>true,'normalized_order'=>['symbol'=>$symbol,'side'=>$side,'quantity'=>$qty,'order_type'=>$type,'limit_price_cents'=>$limit,'time_in_force'=>$tif,'idempotency_key'=>$key],'quote'=>null,'amount_basis'=>'existing_instruction','required_cash_cents'=>0,'reserved_shares'=>0,'immediate_quantity'=>0,'estimated_amount_cents'=>null,'estimated_fee_cents'=>0,'warnings'=>['Preview does not reserve funds or lock the order book; submission revalidates.']];
            if($existing||$old){$row=$existing??$old;if($row['request_hash']!==$hash)throw new GameError('Key already used with different content.','key_conflict',409);$i=$existing?$this->view($existing):$this->legacyView($old);return array_replace($result,['expected_status'=>$i['status'],'existing_instruction'=>$i,'estimated_amount_cents'=>$i['amount_cents']??null]);}
            $now=$this->elapsedNow($now,$clockStarted);
            $this->checkCompetition($comp,$now);
            $f=$this->feasibility((int)$m['id'],compact('symbol','side','qty','type','limit','tif')+['leverage'=>$lev],$now);$b=$this->one('SELECT slot_at FROM market_batches WHERE id=?',[$f['batch']]);$w=$f['walk'];
            $rest=$qty-$w['quantity'];
            $status=$rest===0?'filled':($tif==='ROD'?($w['quantity']>0?'partially_filled_then_resting':'pending'):'partially_filled');
            $book=$this->book($symbol);
            return array_replace($result,[
                'quote'=>['batch_id'=>$f['batch'],'price_cents'=>$this->lastPrice($symbol),'at'=>(new DateTimeImmutable($b['slot_at'],new DateTimeZone('UTC')))->format(DATE_ATOM),'best_bid_cents'=>$book['bids'][0]['price_cents']??null,'best_ask_cents'=>$book['asks'][0]['price_cents']??null,'limit_down_cents'=>$f['low'],'limit_up_cents'=>$f['high'],'reference_cents'=>$f['ref']],
                'expected_status'=>$status,'immediate_quantity'=>$w['quantity'],'average_price_cents'=>$w['quantity']?intdiv($w['amount']+intdiv($w['quantity'],2),$w['quantity']):null,
                'required_cash_cents'=>in_array($side,['buy','short'],true)?($type==='limit'||$f['protect']!==null?$f['reserve']:Leverage::margin($w['amount'],$lev)+$w['fee']):0,'reserved_shares'=>in_array($side,['sell','cover'],true)?$qty:0,
                'estimated_amount_cents'=>$w['amount']+($type==='limit'?$rest*$limit:0),'estimated_fee_cents'=>$w['fee']+($type==='limit'&&$rest>0?MarketRules::fee($rest*$limit):0),
                'amount_basis'=>$type==='limit'&&$rest>0?($w['quantity']?'order_book_then_limit_price':'limit_price'):($f['protect']!==null&&$rest>0?'order_book_then_limit_up':'order_book')]);
        });
    }
    public function lookup(int $userId,array $query): array {
        $hasId=array_key_exists('instruction_id',$query);$hasKey=array_key_exists('idempotency_key',$query);
        if($hasId===$hasKey)throw new GameError('Specify one instruction ID or idempotency key.','invalid_instruction_query');
        if($hasId&&!(is_int($query['instruction_id'])&&$query['instruction_id']>0)&&!(is_string($query['instruction_id'])&&preg_match('/^[1-9][0-9]{0,17}$/D',$query['instruction_id'])))throw new GameError('Invalid instruction ID.','invalid_instruction_query');
        if($hasKey&&(!is_string($query['idempotency_key'])||!preg_match('/^[A-Za-z0-9_-]{8,64}$/D',$query['idempotency_key'])))throw new GameError('Invalid key.','invalid_key');
        $m=$this->one('SELECT id FROM memberships WHERE competition_id=1 AND user_id=?',[$userId]);
        if($m){$field=$hasId?'id':'idempotency_key';$value=$query[$hasId?'instruction_id':'idempotency_key'];$i=$this->one('SELECT * FROM trade_instructions WHERE membership_id=? AND '.$field.'=?',[$m['id'],$value]);if($i)return $this->view($i);if($hasKey){$o=$this->one('SELECT * FROM orders WHERE membership_id=? AND idempotency_key=? AND instruction_id IS NULL',[$m['id'],$value]);if($o)return $this->legacyView($o);}}
        throw new GameError('Instruction not found.','instruction_not_found',404);
    }
    private function legacyView(array $o): array {
        return ['id'=>null,'instruction_id'=>null,'legacy'=>true,'order_id'=>(int)$o['id'],'symbol'=>$o['symbol'],'side'=>$o['side'],'quantity'=>(int)$o['quantity'],'filled_quantity'=>(int)$o['quantity'],'order_type'=>'market','limit_price_cents'=>null,'status'=>'filled','reason'=>null,'price_cents'=>(int)$o['price_cents'],'amount_cents'=>(int)$o['amount_cents'],'fee_cents'=>(int)($o['fee_cents']??0),'source'=>$o['source'],'created_at'=>(new DateTimeImmutable($o['created_at'],new DateTimeZone('UTC')))->format(DATE_ATOM),'completed_at'=>(new DateTimeImmutable($o['created_at'],new DateTimeZone('UTC')))->format(DATE_ATOM)];
    }
    public function cancel(int $userId,int $id,DateTimeImmutable $now): array {
        return $this->tx(function()use($userId,$id,$now){
            $this->one('SELECT id FROM competitions WHERE id=1 FOR UPDATE');
            $m=$this->one('SELECT id FROM memberships WHERE competition_id=1 AND user_id=? FOR UPDATE',[$userId]);
            $i=$m?$this->one('SELECT * FROM trade_instructions WHERE id=? AND membership_id=? FOR UPDATE',[$id,$m['id']]):null;
            if(!$i)throw new GameError('找不到這筆委託。','instruction_not_found',404);
            if($i['status']==='pending')$this->cancelInstruction($id,'user_cancelled',$now);
            return $this->view($this->one('SELECT * FROM trade_instructions WHERE id=?',[$id]));
        });
    }
    public function resources(int $mid,string $symbol): array {
        $m=$this->one('SELECT cash_cents FROM memberships WHERE id=?',[$mid]);
        $reserved=(int)$this->one("SELECT COALESCE(SUM(reserved_cash_cents),0) n FROM trade_instructions WHERE membership_id=? AND status='pending'",[$mid])['n'];
        $p=$this->one('SELECT quantity FROM positions WHERE membership_id=? AND symbol=?',[$mid,$symbol]);
        $s=$this->one('SELECT quantity FROM short_positions WHERE membership_id=? AND symbol=?',[$mid,$symbol]);
        $pending=$this->all("SELECT side,SUM(quantity-filled_quantity) n FROM trade_instructions WHERE membership_id=? AND symbol=? AND status='pending' GROUP BY side",[$mid,$symbol]);$q=array_column($pending,'n','side');
        return ['reserved_cash_cents'=>$reserved,'available_cash_cents'=>(int)$m['cash_cents']-$reserved,'available_quantity'=>(int)($p['quantity']??0)-(int)($q['sell']??0),'cover_quantity'=>(int)($s['quantity']??0)-(int)($q['cover']??0)];
    }
    /** resources() for every symbol at once (the snapshot lists all companies): four queries instead of four per symbol. */
    public function allResources(int $mid): array {
        $m=$this->one('SELECT cash_cents FROM memberships WHERE id=?',[$mid]);
        $reserved=(int)$this->one("SELECT COALESCE(SUM(reserved_cash_cents),0) n FROM trade_instructions WHERE membership_id=? AND status='pending'",[$mid])['n'];
        $long=array_column($this->all('SELECT symbol,quantity FROM positions WHERE membership_id=?',[$mid]),'quantity','symbol');
        $short=array_column($this->all('SELECT symbol,quantity FROM short_positions WHERE membership_id=?',[$mid]),'quantity','symbol');
        $pending=[];foreach($this->all("SELECT symbol,side,SUM(quantity-filled_quantity) n FROM trade_instructions WHERE membership_id=? AND status='pending' AND side IN ('sell','cover') GROUP BY symbol,side",[$mid]) as $r)$pending[$r['symbol']][$r['side']]=(int)$r['n'];
        $symbols=[];foreach(array_unique([...array_keys($long),...array_keys($short),...array_keys($pending)]) as $s)
            $symbols[$s]=['available_quantity'=>(int)($long[$s]??0)-($pending[$s]['sell']??0),'cover_quantity'=>(int)($short[$s]??0)-($pending[$s]['cover']??0)];
        return ['reserved_cash_cents'=>$reserved,'available_cash_cents'=>(int)$m['cash_cents']-$reserved,'symbols'=>$symbols];
    }
    public function instructions(int $mid): array {
        // Pending (ROD) instructions remain actionable regardless of the size of completed history.
        $rows=array_merge(
            $this->all("SELECT * FROM trade_instructions WHERE membership_id=? AND status='pending'",[$mid]),
            $this->all("SELECT * FROM trade_instructions WHERE membership_id=? AND status<>'pending' ORDER BY id DESC LIMIT 100",[$mid])
        );
        usort($rows,static fn($a,$b)=>(int)$b['id']<=>(int)$a['id']);
        // Fill totals of every listed instruction in one query instead of one per instruction (2026-12-05).
        $filled=array_values(array_map(static fn($i)=>(int)$i['id'],array_filter($rows,static fn($i)=>(int)$i['filled_quantity']>0)));$totals=[];
        if($filled)foreach($this->all('SELECT instruction_id,SUM(quantity) q,SUM(amount_cents) a,SUM(fee_cents) f,MAX(source) s,COUNT(*) n FROM orders WHERE instruction_id IN ('.implode(',',array_fill(0,count($filled),'?')).') GROUP BY instruction_id',$filled) as $t)$totals[(int)$t['instruction_id']]=$t;
        return array_map(fn($i)=>$this->view($i,$totals[(int)$i['id']]??null),$rows);
    }
    public function shortPositions(int $mid,int $batch): array {
        $rows=$this->all('SELECT s.*,c.name,s.quantity*p.price_cents AS liability_cents FROM short_positions s JOIN companies c ON c.symbol=s.symbol JOIN prices p ON p.symbol=s.symbol AND p.batch_id=? WHERE s.membership_id=? AND s.quantity>0 ORDER BY s.symbol',[$batch,$mid]);
        foreach($rows as &$r){foreach(['membership_id','quantity','proceeds_cents','collateral_cents','liability_cents'] as $k)$r[$k]=(int)$r[$k];$r['locked_cents']=$r['collateral_cents']+$r['proceeds_cents'];$r['unrealized_cents']=$r['proceeds_cents']-$r['liability_cents'];$r['maintenance_pct']=round(100*$r['locked_cents']/max(1,$r['liability_cents']),2);$r['leverage']=$r['collateral_cents']>0?round($r['proceeds_cents']/$r['collateral_cents'],1):1;}unset($r);return $rows;
    }
    /** Called by the worker while holding the market lock: shorts and leveraged longs below maintenance are closed. */
    public function marginCalls(int $batch,DateTimeImmutable $now): void {
        $shorts=$this->all('SELECT s.* FROM short_positions s JOIN memberships m ON m.id=s.membership_id WHERE m.competition_id=1 AND s.quantity>0 AND s.risk_error IS NULL ORDER BY s.membership_id,s.symbol');
        foreach($shorts as $s){$price=$this->lastPrice($s['symbol']);$liability=(int)$s['quantity']*$price;$col=(int)$s['collateral_cents'];$proc=(int)$s['proceeds_cents'];$locked=$col+$proc;$sLev=(int)($s['leverage']??1);
            if($sLev<=1?$locked*100>=$liability*130:$locked-$liability>=intdiv($col*25,100))continue;
            $this->one('SELECT id FROM memberships WHERE id=? FOR UPDATE',[$s['membership_id']]);
            $this->run("UPDATE trade_instructions SET status='cancelled',reserved_cash_cents=0,completed_at=?,reason='maintenance_cover' WHERE membership_id=? AND symbol=? AND status='pending' AND side IN ('short','cover')",[$this->stamp($now),$s['membership_id'],$s['symbol']]);
            if($liability>$locked){$this->run("UPDATE short_positions SET risk_error='cover_exceeds_locked_funds' WHERE membership_id=? AND symbol=?",[$s['membership_id'],$s['symbol']]);error_log('Trading risk: cover exceeds locked funds; membership '.(int)$s['membership_id'].' symbol '.$s['symbol']);continue;}
            // '!' cannot appear in public idempotency keys, so a player can never pre-claim this key.
            $key='!forced-'.$batch.'-'.$s['membership_id'].'-'.$s['symbol'];
            $id=$this->insertInstruction((int)$s['membership_id'],$s['symbol'],'cover','market',(int)$s['quantity'],null,0,$key,hash('sha256',$key),$now,'maintenance_cover');
            $this->match($id,$batch,$now);
        }
        $longs=$this->all('SELECT p.* FROM positions p JOIN memberships m ON m.id=p.membership_id WHERE m.competition_id=1 AND p.quantity>0 AND p.loan_cents>0 ORDER BY p.membership_id,p.symbol');
        foreach($longs as $p){$price=$this->lastPrice($p['symbol']);$val=(int)$p['quantity']*$price;$loan=(int)$p['loan_cents'];$margin=max(1,(int)$p['cost_basis_cents']-$loan);
            if($val-$loan>=max(intdiv($loan*5,100),intdiv($margin*25,100)))continue;
            $this->one('SELECT id FROM memberships WHERE id=? FOR UPDATE',[$p['membership_id']]);
            $this->run("UPDATE trade_instructions SET status='cancelled',reserved_cash_cents=0,completed_at=?,reason='maintenance_cover' WHERE membership_id=? AND symbol=? AND status='pending' AND side IN ('buy','sell')",[$this->stamp($now),$p['membership_id'],$p['symbol']]);
            $key='!forced-long-'.$batch.'-'.$p['membership_id'].'-'.$p['symbol'];
            $id=$this->insertInstruction((int)$p['membership_id'],$p['symbol'],'sell','market',(int)$p['quantity'],null,0,$key,hash('sha256',$key),$now,'maintenance_cover');
            $this->match($id,$batch,$now);
        }
    }
    /**
     * Order entry for the house bots (called inside the worker transaction). Rejected orders are dropped instead
     * of being stored, so a bot that runs out of cash or shares does not fill the table with cancelled rows.
     */
    public function botOrder(int $mid,string $symbol,string $side,int $qty,?int $limit,int $batch,DateTimeImmutable $now): ?int {
        if($qty<1)return null;$type=$limit===null?'market':'limit';
        try{$f=$this->feasibility($mid,compact('symbol','side','qty','type','limit'),$now);}catch(GameError){return null;}
        $key='bot-'.bin2hex(random_bytes(8));
        $id=$this->insertInstruction($mid,$symbol,$side,$type,$qty,$limit,$f['reserve'],$key,hash('sha256',$key),$now);
        $this->match($id,$batch,$now);return $id;
    }
    /**
     * Market-maker requote: rewrites one member's untouched resting quotes in place (row ids keep time priority),
     * cancels extra rows, inserts missing ones, then lets every quote trade against anything it now crosses.
     * $levels: ['buy'=>[[price,qty],...best first], 'sell'=>[...]].
     */
    public function requote(int $mid,string $symbol,array $levels,int $batch,DateTimeImmutable $now): void {
        foreach(['buy'=>'DESC','sell'=>'ASC'] as $side=>$order){
            $rows=$this->all("SELECT * FROM trade_instructions WHERE membership_id=? AND symbol=? AND side=? AND status='pending' AND order_type='limit' ORDER BY limit_price_cents $order,id",[$mid,$symbol,$side]);
            // A partly filled quote keeps the price its fills were made at: retire it and quote afresh.
            foreach($rows as $k=>$row)if((int)$row['filled_quantity']>0){$this->cancelInstruction((int)$row['id'],'requote',$now);unset($rows[$k]);}
            $rows=array_values($rows);
            $want=$levels[$side]??[];$touched=[];
            // Shrink before grow, so the reservation guard never counts the old and the new ladder at once.
            $plan=[];for($k=0;$k<max(count($want),count($rows));$k++)$plan[]=[$rows[$k]??null,$want[$k]??null];
            usort($plan,fn($a,$b)=>$this->ladderDelta($a,$side)<=>$this->ladderDelta($b,$side));
            // Consecutive in-place rewrites go out as one UPDATE ... ORDER BY in plan order (2026-12-05): the guard
            // trigger checks each row in that order and sees the rows before it, exactly as with one UPDATE per row.
            // A cancel or insert flushes the pending rewrites first, so the shrink-before-grow order is kept.
            $pending=[];
            foreach($plan as [$row,$level]){
                if(!$level){$this->rewriteQuotes($pending);$this->cancelInstruction((int)$row['id'],'requote',$now);continue;}
                [$price,$qty]=$level;$reserve=$side==='buy'?$qty*$price+MarketRules::fee($qty*$price):0;
                if($row){
                    if((int)$row['limit_price_cents']===$price&&(int)$row['quantity']===$qty)continue;
                    $pending[(int)$row['id']]=[$price,$qty,$reserve];$touched[$row['id']]=$price;
                }else{$this->rewriteQuotes($pending);$key='mm-'.bin2hex(random_bytes(8));$touched[$this->insertInstruction($mid,$symbol,$side,'limit',$qty,$price,$reserve,$key,hash('sha256',$key),$now)]=$price;}
            }
            $this->rewriteQuotes($pending);
            // Only quotes that now cross someone else's resting order need the matcher.
            $opp=$this->one('SELECT '.($side==='buy'?'MIN':'MAX').'(limit_price_cents) p FROM trade_instructions WHERE symbol=? AND status="pending" AND order_type="limit" AND side IN '.($side==='buy'?"('sell','short')":"('buy','cover')").' AND membership_id<>?',[$symbol,$mid])['p'];
            $waiting=(bool)$this->one('SELECT 1 x FROM trade_instructions WHERE symbol=? AND status="pending" AND order_type="market" AND side IN '.($side==='buy'?"('sell','short')":"('buy','cover')").' AND membership_id<>? LIMIT 1',[$symbol,$mid]);
            foreach($touched as $id=>$price)if($waiting||($opp!==null&&($side==='buy'?$price>=(int)$opp:$price<=(int)$opp)))$this->match((int)$id,$batch,$now);
        }
    }
    /** @param array<int,array{int,int,int}> $rows id => [price, quantity, reserve], in the order to apply; emptied. */
    private function rewriteQuotes(array &$rows): void {
        if(!$rows)return;
        $case=fn(int $k)=>'CASE id '.str_repeat('WHEN ? THEN ? ',count($rows)).'END';$args=[];
        foreach([0,1,2] as $k)foreach($rows as $id=>$v)array_push($args,$id,$v[$k]);
        $ids=array_keys($rows);$in=implode(',',array_fill(0,count($ids),'?'));
        $this->run("UPDATE trade_instructions SET limit_price_cents={$case(0)},quantity={$case(1)},reserved_cash_cents={$case(2)} WHERE id IN ($in) ORDER BY FIELD(id,$in)",[...$args,...$ids,...$ids]);
        $rows=[];
    }
    /** Cash (bids) or shares (asks) a ladder step adds to what is reserved (negative = releases); orders requote updates. */
    private function ladderDelta(array $step,string $side): int {
        [$row,$level]=$step;
        if($side==='buy')return ($level?$level[0]*$level[1]:0)-($row?(int)$row['reserved_cash_cents']:0);
        return ($level?$level[1]:0)-($row?(int)$row['quantity']-(int)$row['filled_quantity']:0);
    }
    /** Price of the latest fill, or the latest published quote when the symbol has not traded yet. */
    public function lastPrice(string $symbol): int {
        return $this->lastPrices[$symbol]??=$this->storedLastPrice($symbol);
    }
    private function storedLastPrice(string $symbol): int {
        // Fills before a corporate action are in the old unit (CorporateActions keeps the tape as traded): only later
        // fills count, otherwise the latest (rescaled) quote. Without this the first ticks after a reverse split
        // published the old price and pulled the maker's quotes down to the limit (2026-12-06).
        $f=$this->one('SELECT price_cents FROM trade_fills WHERE competition_id=1 AND symbol=? AND id>COALESCE((SELECT MAX(last_fill_id) FROM corporate_actions WHERE symbol=?),0) ORDER BY id DESC LIMIT 1',[$symbol,$symbol]);
        if($f)return (int)$f['price_cents'];
        return (int)$this->one('SELECT p.price_cents FROM prices p JOIN market_batches b ON b.id=p.batch_id WHERE b.competition_id=1 AND p.symbol=? ORDER BY b.slot_at DESC LIMIT 1',[$symbol])['price_cents'];
    }
    /** Today's (Taipei date) reference price and limit band; the first call of a trading day fixes the reference at the last price. */
    public function band(string $symbol,DateTimeImmutable $now): array {
        $date=MarketRules::tradeDate($now);
        return $this->bands["$symbol|$date"]??=$this->storedBand($symbol,$date);
    }
    private function storedBand(string $symbol,string $date): array {
        $ref=$this->one('SELECT ref_cents FROM daily_reference WHERE competition_id=1 AND symbol=? AND trade_date=?',[$symbol,$date]);
        if(!$ref){$this->run('INSERT IGNORE INTO daily_reference(competition_id,symbol,trade_date,ref_cents) VALUES(1,?,?,?)',[$symbol,$date,$this->lastPrice($symbol)]);$ref=$this->one('SELECT ref_cents FROM daily_reference WHERE competition_id=1 AND symbol=? AND trade_date=?',[$symbol,$date]);}
        $r=(int)$ref['ref_cents'];[$lo,$hi]=MarketRules::band($r);
        return ['ref'=>$r,'low'=>$lo,'high'=>$hi,'date'=>$date];
    }
    /** Aggregated price levels (best first) of every symbol, or of one symbol. */
    public function books(int $depth=5,?string $symbol=null): array {
        $rows=$this->all("SELECT symbol,IF(side IN ('buy','cover'),'bids','asks') book,limit_price_cents p,SUM(quantity-filled_quantity) q,COUNT(*) n FROM trade_instructions WHERE status='pending' AND order_type='limit'".($symbol?' AND symbol=?':'')." GROUP BY symbol,book,p",$symbol?[$symbol]:[]);
        $out=[];foreach($rows as $r)$out[$r['symbol']][$r['book']][]=['price_cents'=>(int)$r['p'],'quantity'=>(int)$r['q'],'orders'=>(int)$r['n']];
        foreach($out as &$b){$b+=['bids'=>[],'asks'=>[]];usort($b['bids'],fn($x,$y)=>$y['price_cents']<=>$x['price_cents']);usort($b['asks'],fn($x,$y)=>$x['price_cents']<=>$y['price_cents']);$b['bids']=array_slice($b['bids'],0,$depth);$b['asks']=array_slice($b['asks'],0,$depth);}unset($b);
        return $out;
    }
    public function book(string $symbol,int $depth=5): array {return $this->books($depth,$symbol)[$symbol]??['bids'=>[],'asks'=>[]];}
    private function latestBatch(): int {return (int)$this->one('SELECT id FROM market_batches WHERE competition_id=1 ORDER BY slot_at DESC LIMIT 1')['id'];}
    private function cancelInstruction(int $id,string $reason,DateTimeImmutable $now): void {$this->run("UPDATE trade_instructions SET status='cancelled',reserved_cash_cents=0,completed_at=?,reason=? WHERE id=? AND status='pending'",[$this->stamp($now),$reason,$id]);}
    /** @param ?array $totals the instruction's fill totals when the caller fetched them in bulk */
    private function view(array $i,?array $totals=null): array {
        $r=[];foreach(['id','quantity','filled_quantity'] as $k)$r[$k]=(int)$i[$k];$r['instruction_id']=$r['id'];foreach(['symbol','side','order_type','status','reason'] as $k)$r[$k]=$i[$k];$r['company_name']=$this->market['companies'][$i['symbol']]['name']??$i['symbol'];$r['limit_price_cents']=$i['limit_price_cents']===null?null:(int)$i['limit_price_cents'];$r['order_id']=$i['order_id']===null?null:(int)$i['order_id'];foreach(['created_at','completed_at'] as $k)$r[$k]=$i[$k]===null?null:(new DateTimeImmutable($i[$k],new DateTimeZone('UTC')))->format(DATE_ATOM);
        $r['reserved_cash_cents']=(int)$i['reserved_cash_cents'];$r['time_in_force']=self::tifOf($i);$r['leverage']=max(1,(int)($i['leverage']??1));
        if((int)$i['filled_quantity']>0){
            $o=$totals??$this->one('SELECT SUM(quantity) q,SUM(amount_cents) a,SUM(fee_cents) f,MAX(source) s,COUNT(*) n FROM orders WHERE instruction_id=?',[$i['id']]);
            if((int)$o['n']===0&&$i['order_id']){$o=$this->one('SELECT quantity q,amount_cents a,fee_cents f,source s,1 n FROM orders WHERE id=?',[$i['order_id']]);}
            $q=max(1,(int)$o['q']);$r['amount_cents']=(int)$o['a'];$r['price_cents']=intdiv((int)$o['a']+intdiv($q,2),$q);$r['fee_cents']=(int)$o['f'];$r['fills']=(int)$o['n'];$r['source']=$o['s'];
        }
        return $r;
    }
    private function elapsedNow(DateTimeImmutable $now,int $started): DateTimeImmutable {
        return $now->modify('+'.intdiv(max(0,hrtime(true)-$started),1000).' microseconds');
    }
    private function tx(callable $fn): mixed {$this->db->beginTransaction();try{$r=$fn();$this->db->commit();return $r;}catch(\Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}}
    private function stamp(DateTimeImmutable $now): string {return $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');}
    private function all(string $sql,array $args=[]): array {$q=$this->db->prepare($sql);$q->execute($args);return $q->fetchAll(PDO::FETCH_ASSOC);}
    private function one(string $sql,array $args=[]): ?array {return $this->all($sql,$args)[0]??null;}
    private function run(string $sql,array $args=[]): void {$q=$this->db->prepare($sql);$q->execute($args);}
}
