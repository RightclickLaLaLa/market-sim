<?php
declare(strict_types=1);
namespace MarketSim;
use PDO;
use DateTimeImmutable;
use DateTimeZone;
/** All writes acquire competition, membership, positions, then instructions; competition serializes workers and clients. */
final class TradingEngine {
    public function __construct(private PDO $db,private array $market) {}
    public function order(int $userId,array $input,DateTimeImmutable $now): array {
        $clockStarted=hrtime(true);
        extract($this->normalize($userId,$input));
        return $this->tx(function()use($userId,$symbol,$side,$qty,$type,$limit,$key,$hash,$now,$clockStarted){
            $comp=$this->one('SELECT * FROM competitions WHERE id=1 FOR UPDATE');
            $m=$this->one('SELECT * FROM memberships WHERE competition_id=1 AND user_id=? FOR UPDATE',[$userId]);
            if(!$m)throw new GameError('請先加入競賽。','not_joined',409);$mid=(int)$m['id'];
            $existing=$this->one('SELECT * FROM trade_instructions WHERE membership_id=? AND idempotency_key=?',[$mid,$key]);
            if($existing){if($existing['request_hash']!==$hash)throw new GameError('識別碼已用於不同內容。','key_conflict',409);return $this->view($existing);}
            $old=$this->one('SELECT * FROM orders WHERE membership_id=? AND idempotency_key=?',[$mid,$key]);
            if($old){if($old['request_hash']!==$hash)throw new GameError('識別碼已用於不同內容。','key_conflict',409);
                $this->run("INSERT INTO trade_instructions(membership_id,symbol,side,order_type,quantity,status,idempotency_key,request_hash,created_at,completed_at,order_id) VALUES(?,?,?,'market',?,'filled',?,?,?,?,?)",[$mid,$symbol,$side,$qty,$key,$hash,$old['created_at'],$old['created_at'],$old['id']]);return $this->view($this->one('SELECT * FROM trade_instructions WHERE id=?',[$this->db->lastInsertId()]));}
            // Preserve the caller's clock while accounting for time spent waiting for locks.
            // Existing-key replay deliberately returns before new-order readiness checks.
            $now=$this->elapsedNow($now,$clockStarted);
            extract($this->feasibility($comp,$mid,compact('symbol','side','qty','type','limit'),$now));
            $this->run('INSERT INTO trade_instructions(membership_id,symbol,side,order_type,quantity,limit_price_cents,reserved_cash_cents,idempotency_key,request_hash,created_at) VALUES(?,?,?,?,?,?,?,?,?,?)',[$mid,$symbol,$side,$type,$qty,$limit,$reserve,$key,$hash,$this->stamp($now)]);
            $id=(int)$this->db->lastInsertId();$i=$this->one('SELECT * FROM trade_instructions WHERE id=?',[$id]);
            if($this->triggered($i,$price))$this->fill($i,$batch,$price,$now);
            return $this->view($this->one('SELECT * FROM trade_instructions WHERE id=?',[$id]));
        });
    }
    private function normalize(int $userId,array $input): array {
        $user=(new Users($this->db))->get($userId);
        if(!$user||$user['is_demo']||$user['username']===null)throw new GameError('請使用已註冊的個人帳號。','registration_required',403);
        $symbol=$input['symbol']??null;$side=$input['side']??null;$qty=$input['quantity']??null;$type=$input['order_type']??'market';$limit=$input['limit_price_cents']??null;$key=$input['idempotency_key']??null;
        if(!is_string($symbol)||!isset($this->market['companies'][$symbol]))throw new GameError('請選擇有效的股票。','invalid_symbol');
        if(!in_array($side,['buy','sell','short','cover'],true))throw new GameError('請選擇有效的交易方向。','invalid_side');
        if(!is_int($qty)||$qty<1||$qty>1000000)throw new GameError('股數必須是 1–1,000,000 的整數。','invalid_quantity');
        if(!in_array($type,['market','limit'],true))throw new GameError('委託種類不正確。','invalid_order_type');
        if($type==='limit'&&(!is_int($limit)||$limit<100||$limit>2147483647))throw new GameError('限價必須是至少 100 分的整數。','invalid_limit_price');
        if($type==='market')$limit=null;
        if(!is_string($key)||!preg_match('/^[A-Za-z0-9_-]{8,64}$/D',$key))throw new GameError('訂單識別碼不正確。','invalid_key');
        $hash=hash('sha256',json_encode($type==='market'?[$symbol,$side,$qty]:[$symbol,$side,$qty,$type,$limit],JSON_THROW_ON_ERROR));
        return compact('symbol','side','qty','type','limit','key','hash');
    }
    private function feasibility(?array $comp,int $mid,array $request,DateTimeImmutable $now): array {
        extract($request);
            if(!$comp||$comp['status']!=='active'||MarketWindow::hasEnded($comp,$now))throw new GameError('這場競賽已結束。','competition_closed',409);
            if($now<new DateTimeImmutable($comp['starts_at'],new DateTimeZone('UTC')))throw new GameError('競賽尚未開始。','competition_not_started',409);
            if($now->getTimestamp()-(new DateTimeImmutable($comp['last_tick_at'],new DateTimeZone('UTC')))->getTimestamp()>MarketRules::STALE_QUOTE_SECONDS)throw new GameError('行情暫時未更新。','stale_market',409);
            $batch=(int)$this->one('SELECT id FROM market_batches WHERE competition_id=1 ORDER BY slot_at DESC LIMIT 1')['id'];
            $price=(int)$this->one('SELECT price_cents FROM prices WHERE batch_id=? AND symbol=?',[$batch,$symbol])['price_cents'];
            $r=$this->resources($mid,$symbol);$reserve=in_array($side,['buy','short'],true)?($type==='limit'?$limit:$price)*$qty:0;
            if($reserve>$r['available_cash_cents'])throw new GameError('可用資金不足。','insufficient_cash',409);
            if($side==='sell'&&$qty>$r['available_quantity'])throw new GameError('可賣股數不足。','insufficient_shares',409);
            if($side==='cover'&&$qty>$r['cover_quantity'])throw new GameError('可買回股數不足。','insufficient_short_shares',409);
            $short=$this->one('SELECT * FROM short_positions WHERE membership_id=? AND symbol=?',[$mid,$symbol]);
            if(in_array($side,['short','cover'],true)&&$short&&$short['risk_error'])throw new GameError('Short requires administrator review.','short_risk_error',409);
            $trigger=$this->triggered(['order_type'=>$type,'side'=>$side,'limit_price_cents'=>$limit],$price);$amount=$price*$qty;
            if($trigger&&in_array($side,['buy','short'],true)&&$amount>$r['available_cash_cents'])throw new GameError('Insufficient available cash.','insufficient_cash',409);
            if($trigger&&$side==='short'){$n=(int)($short['quantity']??0)+$qty;$locked=(int)($short['proceeds_cents']??0)+(int)($short['collateral_cents']??0)+2*$amount;if($locked*100<$n*$price*130)throw new GameError('Insufficient maintenance margin.','insufficient_margin',409);}
            if($trigger&&$side==='cover'){$owned=(int)$short['quantity'];$proceeds=$qty===$owned?(int)$short['proceeds_cents']:intdiv((int)$short['proceeds_cents']*$qty,$owned);$collateral=$qty===$owned?(int)$short['collateral_cents']:intdiv((int)$short['collateral_cents']*$qty,$owned);if($proceeds+$collateral<$amount)throw new GameError('Cover exceeds locked funds.','cover_exceeds_locked_funds',409);}
            return compact('batch','price','reserve','trigger','amount');
    }
    /** Consistent read snapshot, without writes or rollback simulation. */
    public function preview(int $userId,array $input,DateTimeImmutable $now): array {
        $clockStarted=hrtime(true);
        $n=$this->normalize($userId,$input);
        return $this->tx(function()use($userId,$n,$now,$clockStarted){
            extract($n);$comp=$this->one('SELECT * FROM competitions WHERE id=1');$m=$this->one('SELECT * FROM memberships WHERE competition_id=1 AND user_id=?',[$userId]);
            if(!$m)throw new GameError('Join the competition first.','not_joined',409);
            $existing=$this->one('SELECT * FROM trade_instructions WHERE membership_id=? AND idempotency_key=?',[$m['id'],$key]);$old=$existing?null:$this->one('SELECT * FROM orders WHERE membership_id=? AND idempotency_key=?',[$m['id'],$key]);
            $result=['preview_only'=>true,'valid'=>true,'normalized_order'=>['symbol'=>$symbol,'side'=>$side,'quantity'=>$qty,'order_type'=>$type,'limit_price_cents'=>$limit,'idempotency_key'=>$key],'quote'=>null,'amount_basis'=>'existing_instruction','required_cash_cents'=>0,'reserved_shares'=>0,'estimated_amount_cents'=>null,'warnings'=>['Preview does not reserve funds or lock quotes; submission revalidates.']];
            if($existing||$old){$row=$existing??$old;if($row['request_hash']!==$hash)throw new GameError('Key already used with different content.','key_conflict',409);$i=$existing?$this->view($existing):$this->legacyView($old);return array_replace($result,['expected_status'=>$i['status'],'existing_instruction'=>$i,'estimated_amount_cents'=>$i['amount_cents']??null]);}
            $now=$this->elapsedNow($now,$clockStarted);
            $f=$this->feasibility($comp,(int)$m['id'],$n,$now);$b=$this->one('SELECT slot_at FROM market_batches WHERE id=?',[$f['batch']]);
            return array_replace($result,['quote'=>['batch_id'=>$f['batch'],'price_cents'=>$f['price'],'at'=>(new DateTimeImmutable($b['slot_at'],new DateTimeZone('UTC')))->format(DATE_ATOM)],'expected_status'=>$f['trigger']?'filled':'pending','required_cash_cents'=>$f['reserve'],'reserved_shares'=>in_array($side,['sell','cover'],true)?$qty:0,'estimated_amount_cents'=>($f['trigger']?$f['price']:$limit)*$qty,'amount_basis'=>$f['trigger']?'current_quote':'limit_price']);
        });
    }
    public function lookup(int $userId,array $query): array {
        $hasId=array_key_exists('instruction_id',$query);$hasKey=array_key_exists('idempotency_key',$query);
        if($hasId===$hasKey)throw new GameError('Specify one instruction ID or idempotency key.','invalid_instruction_query');
        if($hasId&&!(is_int($query['instruction_id'])&&$query['instruction_id']>0)&&!(is_string($query['instruction_id'])&&preg_match('/^[1-9][0-9]{0,17}$/D',$query['instruction_id'])))throw new GameError('Invalid instruction ID.','invalid_instruction_query');
        if($hasKey&&(!is_string($query['idempotency_key'])||!preg_match('/^[A-Za-z0-9_-]{8,64}$/D',$query['idempotency_key'])))throw new GameError('Invalid key.','invalid_key');
        $m=$this->one('SELECT id FROM memberships WHERE competition_id=1 AND user_id=?',[$userId]);
        if($m){$field=$hasId?'id':'idempotency_key';$value=$query[$hasId?'instruction_id':'idempotency_key'];$i=$this->one('SELECT * FROM trade_instructions WHERE membership_id=? AND '.$field.'=?',[$m['id'],$value]);if($i)return $this->view($i);if($hasKey){$o=$this->one('SELECT * FROM orders WHERE membership_id=? AND idempotency_key=?',[$m['id'],$value]);if($o)return $this->legacyView($o);}}
        throw new GameError('Instruction not found.','instruction_not_found',404);
    }
    private function legacyView(array $o): array {
        return ['id'=>null,'instruction_id'=>null,'legacy'=>true,'order_id'=>(int)$o['id'],'symbol'=>$o['symbol'],'side'=>$o['side'],'quantity'=>(int)$o['quantity'],'order_type'=>'market','limit_price_cents'=>null,'status'=>'filled','reason'=>null,'price_cents'=>(int)$o['price_cents'],'amount_cents'=>(int)$o['amount_cents'],'source'=>$o['source'],'created_at'=>(new DateTimeImmutable($o['created_at'],new DateTimeZone('UTC')))->format(DATE_ATOM),'completed_at'=>(new DateTimeImmutable($o['created_at'],new DateTimeZone('UTC')))->format(DATE_ATOM)];
    }
    public function cancel(int $userId,int $id,DateTimeImmutable $now): array {
        return $this->tx(function()use($userId,$id,$now){
            $this->one('SELECT id FROM competitions WHERE id=1 FOR UPDATE');
            $m=$this->one('SELECT id FROM memberships WHERE competition_id=1 AND user_id=? FOR UPDATE',[$userId]);
            $i=$m?$this->one('SELECT * FROM trade_instructions WHERE id=? AND membership_id=? FOR UPDATE',[$id,$m['id']]):null;
            if(!$i)throw new GameError('找不到此委託。','instruction_not_found',404);
            if($i['status']==='pending')$this->cancelInstruction($id,'user_cancelled',$now);
            return $this->view($this->one('SELECT * FROM trade_instructions WHERE id=?',[$id]));
        });
    }
    public function resources(int $mid,string $symbol): array {
        $m=$this->one('SELECT cash_cents FROM memberships WHERE id=?',[$mid]);
        $reserved=(int)$this->one("SELECT COALESCE(SUM(reserved_cash_cents),0) n FROM trade_instructions WHERE membership_id=? AND status='pending'",[$mid])['n'];
        $p=$this->one('SELECT quantity FROM positions WHERE membership_id=? AND symbol=?',[$mid,$symbol]);
        $s=$this->one('SELECT quantity FROM short_positions WHERE membership_id=? AND symbol=?',[$mid,$symbol]);
        $pending=$this->all("SELECT side,SUM(quantity) n FROM trade_instructions WHERE membership_id=? AND symbol=? AND status='pending' GROUP BY side",[$mid,$symbol]);$q=array_column($pending,'n','side');
        return ['reserved_cash_cents'=>$reserved,'available_cash_cents'=>(int)$m['cash_cents']-$reserved,'available_quantity'=>(int)($p['quantity']??0)-(int)($q['sell']??0),'cover_quantity'=>(int)($s['quantity']??0)-(int)($q['cover']??0)];
    }
    public function instructions(int $mid): array {
        // GTC instructions remain actionable regardless of the size of completed history.
        $rows=array_merge(
            $this->all("SELECT * FROM trade_instructions WHERE membership_id=? AND status='pending'",[$mid]),
            $this->all("SELECT * FROM trade_instructions WHERE membership_id=? AND status<>'pending' ORDER BY id DESC LIMIT 100",[$mid])
        );
        usort($rows,static fn($a,$b)=>(int)$b['id']<=>(int)$a['id']);
        return array_map(fn($i)=>$this->view($i),$rows);
    }
    public function shortPositions(int $mid,int $batch): array {
        $rows=$this->all('SELECT s.*,c.name,s.quantity*p.price_cents AS liability_cents FROM short_positions s JOIN companies c ON c.symbol=s.symbol JOIN prices p ON p.symbol=s.symbol AND p.batch_id=? WHERE s.membership_id=? AND s.quantity>0 ORDER BY s.symbol',[$batch,$mid]);
        foreach($rows as &$r){foreach(['membership_id','quantity','proceeds_cents','collateral_cents','liability_cents'] as $k)$r[$k]=(int)$r[$k];$r['locked_cents']=$r['collateral_cents']+$r['proceeds_cents'];$r['unrealized_cents']=$r['proceeds_cents']-$r['liability_cents'];$r['maintenance_pct']=round(100*$r['locked_cents']/max(1,$r['liability_cents']),2);}unset($r);return $rows;
    }
    /** Called inside the quote transaction while holding the market lock. Risk is always processed before matching. */
    public function processBatch(int $batch,DateTimeImmutable $now): void {
        $shorts=$this->all('SELECT s.*,p.price_cents FROM short_positions s JOIN memberships m ON m.id=s.membership_id JOIN prices p ON p.symbol=s.symbol AND p.batch_id=? WHERE m.competition_id=1 AND s.quantity>0 AND s.risk_error IS NULL ORDER BY s.membership_id,s.symbol',[$batch]);
        foreach($shorts as $s){$liability=(int)$s['quantity']*(int)$s['price_cents'];$locked=(int)$s['collateral_cents']+(int)$s['proceeds_cents'];if($locked*100>=$liability*130)continue;
            $this->one('SELECT id FROM memberships WHERE id=? FOR UPDATE',[$s['membership_id']]);
            $this->run("UPDATE trade_instructions SET status='cancelled',reserved_cash_cents=0,completed_at=?,reason='maintenance_cover' WHERE membership_id=? AND symbol=? AND status='pending' AND side IN ('short','cover')",[$this->stamp($now),$s['membership_id'],$s['symbol']]);
            if($liability>$locked){$this->run("UPDATE short_positions SET risk_error='cover_exceeds_locked_funds' WHERE membership_id=? AND symbol=?",[$s['membership_id'],$s['symbol']]);error_log('Trading risk: cover exceeds locked funds; membership '.(int)$s['membership_id'].' symbol '.$s['symbol']);continue;}
            $key='!forced-'.$batch.'-'.$s['membership_id'].'-'.$s['symbol'];
            $this->run("INSERT INTO trade_instructions(membership_id,symbol,side,order_type,quantity,idempotency_key,request_hash,created_at,reason) VALUES(?,?,'cover','market',?,?,?,?,'maintenance_cover')",[$s['membership_id'],$s['symbol'],$s['quantity'],$key,hash('sha256',$key),$this->stamp($now)]);
            $i=$this->one('SELECT * FROM trade_instructions WHERE id=?',[$this->db->lastInsertId()]);$this->fill($i,$batch,(int)$s['price_cents'],$now,'forced_cover');
        }
        foreach($this->all("SELECT i.*,p.price_cents FROM trade_instructions i JOIN memberships m ON m.id=i.membership_id JOIN prices p ON p.symbol=i.symbol AND p.batch_id=? WHERE m.competition_id=1 AND i.status='pending' AND NOT (i.side IN ('short','cover') AND EXISTS (SELECT 1 FROM short_positions flagged WHERE flagged.membership_id=i.membership_id AND flagged.symbol=i.symbol AND flagged.risk_error IS NOT NULL)) ORDER BY i.created_at,i.id",[$batch]) as $i){
            if(!$this->triggered($i,(int)$i['price_cents']))continue;
            $this->one('SELECT id FROM memberships WHERE id=? FOR UPDATE',[$i['membership_id']]);
            $this->db->exec('SAVEPOINT instruction_fill');
            try{$this->fill($i,$batch,(int)$i['price_cents'],$now);$this->db->exec('RELEASE SAVEPOINT instruction_fill');}
            catch(GameError $e){$this->db->exec('ROLLBACK TO SAVEPOINT instruction_fill');$this->cancelInstruction((int)$i['id'],$e->tag,$now);}
        }
    }
    private function fill(array $i,int $batch,int $price,DateTimeImmutable $now,string $source='user'): void {
        $mid=(int)$i['membership_id'];$symbol=$i['symbol'];$side=$i['side'];$qty=(int)$i['quantity'];$amount=$qty*$price;
        $m=$this->one('SELECT * FROM memberships WHERE id=? FOR UPDATE',[$mid]);$p=$this->one('SELECT * FROM positions WHERE membership_id=? AND symbol=? FOR UPDATE',[$mid,$symbol]);$s=$this->one('SELECT * FROM short_positions WHERE membership_id=? AND symbol=? FOR UPDATE',[$mid,$symbol]);
        $current=$this->one('SELECT * FROM trade_instructions WHERE id=? FOR UPDATE',[$i['id']]);if($current['status']!=='pending')return;
        $resources=$this->resources($mid,$symbol);$available=$resources['available_cash_cents']+(int)$i['reserved_cash_cents'];$cash=(int)$m['cash_cents'];$delta=0;
        if(in_array($side,['buy','short'],true)&&$amount>$available)throw new GameError('成交時保證金或資金不足。','insufficient_cash',409);
        if($side==='buy'||$side==='sell'){
            $owned=(int)($p['quantity']??0);$cost=(int)($p['cost_basis_cents']??0);
            if($side==='sell'&&$qty>$resources['available_quantity']+$qty)throw new GameError('可賣股數不足。','insufficient_shares',409);
            $next=$owned+($side==='buy'?$qty:-$qty);if($next<0)throw new GameError('可賣股數不足。','insufficient_shares',409);
            $nextCost=$side==='buy'?$cost+$amount:($next===0?0:$cost-intdiv($cost*$qty+intdiv($owned,2),$owned));$delta=$side==='buy'?-$amount:$amount;
            $this->run('INSERT INTO positions(membership_id,symbol,quantity,cost_basis_cents) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE quantity=?,cost_basis_cents=?',[$mid,$symbol,$next,$nextCost,$next,$nextCost]);
        }elseif($side==='short'){
            if($s&&$s['risk_error'])throw new GameError('空單需管理員處理。','short_risk_error',409);
            $n=(int)($s['quantity']??0)+$qty;$proceeds=(int)($s['proceeds_cents']??0)+$amount;$collateral=(int)($s['collateral_cents']??0)+$amount;
            if(($proceeds+$collateral)*100<$n*$price*130)throw new GameError('維持率不足。','insufficient_margin',409);
            $delta=-$amount;$this->run('INSERT INTO short_positions(membership_id,symbol,quantity,proceeds_cents,collateral_cents) VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE quantity=?,proceeds_cents=?,collateral_cents=?,risk_error=NULL',[$mid,$symbol,$n,$proceeds,$collateral,$n,$proceeds,$collateral]);
        }else{
            $owned=(int)($s['quantity']??0);if($qty>$owned)throw new GameError('可買回股數不足。','insufficient_short_shares',409);
            $proceeds=$qty===$owned?(int)$s['proceeds_cents']:intdiv((int)$s['proceeds_cents']*$qty,$owned);$collateral=$qty===$owned?(int)$s['collateral_cents']:intdiv((int)$s['collateral_cents']*$qty,$owned);$delta=$proceeds+$collateral-$amount;
            if($delta<0)throw new GameError('買回金額超出鎖定款項，需管理員處理。','cover_exceeds_locked_funds',409);
            $this->run('UPDATE short_positions SET quantity=quantity-?,proceeds_cents=proceeds_cents-?,collateral_cents=collateral_cents-?,risk_error=NULL WHERE membership_id=? AND symbol=?',[$qty,$proceeds,$collateral,$mid,$symbol]);
        }
        $balance=$cash+$delta;$this->run('UPDATE memberships SET cash_cents=? WHERE id=?',[$balance,$mid]);
        $this->run('INSERT INTO orders(membership_id,symbol,side,quantity,batch_id,price_cents,amount_cents,idempotency_key,request_hash,created_at,source) VALUES(?,?,?,?,?,?,?,?,?,?,?)',[$mid,$symbol,$side,$qty,$batch,$price,$amount,$i['idempotency_key'],$i['request_hash'],$this->stamp($now),$source]);$oid=(int)$this->db->lastInsertId();
        $this->run('INSERT INTO cash_ledger(membership_id,order_id,delta_cents,balance_after_cents) VALUES(?,?,?,?)',[$mid,$oid,$delta,$balance]);
        $this->run("UPDATE trade_instructions SET status='filled',reserved_cash_cents=0,completed_at=?,order_id=? WHERE id=?",[$this->stamp($now),$oid,$i['id']]);
    }
    private function triggered(array $i,int $price): bool {return $i['order_type']==='market'||(in_array($i['side'],['buy','cover'],true)?$price<=(int)$i['limit_price_cents']:$price>=(int)$i['limit_price_cents']);}
    private function cancelInstruction(int $id,string $reason,DateTimeImmutable $now): void {$this->run("UPDATE trade_instructions SET status='cancelled',reserved_cash_cents=0,completed_at=?,reason=? WHERE id=? AND status='pending'",[$this->stamp($now),$reason,$id]);}
    private function view(array $i): array {
        $r=[];foreach(['id','quantity'] as $k)$r[$k]=(int)$i[$k];$r['instruction_id']=$r['id'];foreach(['symbol','side','order_type','status','reason'] as $k)$r[$k]=$i[$k];$r['company_name']=$this->market['companies'][$i['symbol']]['name'];$r['limit_price_cents']=$i['limit_price_cents']===null?null:(int)$i['limit_price_cents'];$r['order_id']=$i['order_id']===null?null:(int)$i['order_id'];foreach(['created_at','completed_at'] as $k)$r[$k]=$i[$k]===null?null:(new DateTimeImmutable($i[$k],new DateTimeZone('UTC')))->format(DATE_ATOM);
        if($i['order_id']){$o=$this->one('SELECT * FROM orders WHERE id=?',[$i['order_id']]);foreach(['price_cents','amount_cents'] as $k)$r[$k]=(int)$o[$k];$r['source']=$o['source'];}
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
