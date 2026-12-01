<?php
declare(strict_types=1);
namespace MarketSim;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Random\Randomizer;
use Random\Engine\Mt19937;

final class GameService {
    public function __construct(private PDO $db, private array $market, private EventProvider $events, private Randomizer $random = new Randomizer()) {}
    public function register(string $name,string $username,string $password,?DateTimeImmutable $now=null): array {
        return $this->transaction(function() use($name,$username,$password,$now): array {
            $user=(new Users($this->db))->register($name,$username,$password);
            $comp=$this->one('SELECT * FROM competitions WHERE id=1');$now??=\utcNow();
            if($comp&&MarketWindow::isActive($comp,$now))$this->joinLocked($user['id'],$now);
            return $user;
        });
    }
    public function login(string $username,string $password): array { return (new Users($this->db))->login($username,$password); }
    public function join(int $userId,DateTimeImmutable $now): void { $this->transaction(fn()=>$this->joinLocked($userId,$now)); }
    private function joinLocked(int $userId,DateTimeImmutable $now): void {
        $this->requireRegistered($userId);
        $comp=$this->one('SELECT * FROM competitions WHERE id=1 FOR UPDATE');
        $member=$this->one('SELECT * FROM memberships WHERE competition_id=1 AND user_id=?',[$userId]);
        if ($member) return;
        $this->requireActive($comp,$now);
        $this->execute('INSERT INTO memberships(competition_id,user_id,cash_cents,initial_cash_cents) VALUES(1,?,?,?)',[$userId,$comp['initial_cash_cents'],$comp['initial_cash_cents']]);
        $mid=(int)$this->db->lastInsertId();
        $this->execute("INSERT INTO cash_ledger(membership_id,delta_cents,balance_after_cents,entry_type) VALUES(?,?,?,'initial')",[$mid,$comp['initial_cash_cents'],$comp['initial_cash_cents']]);
    }

    public function seed(DateTimeImmutable $now): void {
        if ($this->one('SELECT id FROM competitions WHERE id=1')) return;
        $this->transaction(function() use($now): void {
            $slot=$this->slot($now); $stamp=$this->sql($slot);
            $this->execute('INSERT INTO competitions(id,name,starts_at,ends_at,status,initial_cash_cents,last_tick_at,next_tick_at,next_event_at) VALUES(1,?,?,?,\'active\',10000000,?,?,?)',[
                '常駐模擬市場',$this->sql($slot->modify('-15 minutes')),null,$stamp,$this->sql($slot->modify('+'.MarketRules::TICK_SECONDS.' seconds')),$stamp,
            ]);
            $base=array_column($this->market['companies'],'initial_price_cents');
            $base=array_combine(array_keys($this->market['companies']),$base);
            foreach($this->market['companies'] as $symbol=>$c) { $this->execute('INSERT INTO companies VALUES(?,?,?,?,?)',[$symbol,$c['name'],$c['sector'],$this->market['sectors'][$c['sector']],$base[$symbol]]); }
            $rng=new Randomizer(new Mt19937(42)); $prices=$base; $latestBatch=0;
            for($i=29;$i>=0;$i--) {
                $at=$slot->modify('-'.($i*30).' seconds');
                $this->execute('INSERT INTO market_batches(competition_id,slot_at) VALUES(1,?)',[$this->sql($at)]); $latestBatch=(int)$this->db->lastInsertId();
                foreach($prices as $symbol=>$price) {
                    $noise=$rng->getInt(-22,22); $next=max(100,intdiv($price*(10000+$noise)+5000,10000));
                    $this->execute('INSERT INTO prices(batch_id,symbol,price_cents,change_bps,noise_bps) VALUES(?,?,?,?,?)',[$latestBatch,$symbol,$next,(int)round(($next-$price)*10000/$price),$noise]);
                    $prices[$symbol]=$next;
                }
            }
        });
    }

    public function order(int $userId,array $input,DateTimeImmutable $now): array {
        $result=(new TradingEngine($this->db,$this->market))->order($userId,$input,$now);
        if($result['status']==='filled')$result['id']=$result['order_id'];
        return $result;
    }
    public function cancelOrder(int $userId,int $instructionId,DateTimeImmutable $now): array {
        $this->requireRegistered($userId);
        return (new TradingEngine($this->db,$this->market))->cancel($userId,$instructionId,$now);
    }

    public function tick(DateTimeImmutable $now): void {
        $this->transaction(function() use($now): void {
            $comp=$this->one('SELECT * FROM competitions WHERE id=1 FOR UPDATE');
            if(!$comp) throw new \RuntimeException('Run bin/setup.php first.');
            $this->execute('UPDATE competitions SET worker_heartbeat_at=? WHERE id=1',[$this->sql($now)]);
            if($comp['status']==='closed') return;
            if(MarketWindow::hasEnded($comp,$now)) { $this->close(); return; }
            if($now < $this->date($comp['starts_at'])) return;
            if($now >= $this->date($comp['next_event_at'])) {
                $event=$this->events->generate($now); $event['trigger']='scheduled';
                $this->execute('INSERT INTO game_events(id,competition_id,payload,active_at,expires_at,generation_slot) VALUES(?,1,?,?,?,?)',[$event['id'],json_encode($event,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$this->sql($now),$this->sql(new DateTimeImmutable($event['expires_at'])),$this->sql($now)]);
                $effects=$event['effects']??array_map(static fn($symbol)=>['symbol'=>$symbol,'impact_bps'=>$event['impact_bps']],$event['affected_symbols']);
                foreach($effects as $effect) $this->execute('INSERT INTO event_impacts(event_id,symbol,impact_bps) VALUES(?,?,?)',[$event['id'],$effect['symbol'],$effect['impact_bps']]);
                $this->execute('UPDATE competitions SET next_event_at=? WHERE id=1',[$this->sql($now->modify('+'.MarketRules::EVENT_SECONDS.' seconds'))]);
            }
            if($now < $this->date($comp['next_tick_at'])) return;
            $slot=$this->slot($now);
            $latest=$this->one('SELECT id FROM market_batches WHERE competition_id=1 ORDER BY slot_at DESC LIMIT 1');
            if($this->one('SELECT id FROM market_batches WHERE competition_id=1 AND slot_at=?',[$this->sql($slot)])) return;
            $previous=$this->all('SELECT * FROM prices WHERE batch_id=?',[$latest['id']]);
            $this->execute('INSERT INTO market_batches(competition_id,slot_at) VALUES(1,?)',[$this->sql($slot)]); $batch=(int)$this->db->lastInsertId();
            $marketNoise=$this->random->getInt(-MarketRules::MARKET_NOISE_BPS,MarketRules::MARKET_NOISE_BPS);
            foreach($previous as $row) {
                $impact=(int)$this->one("SELECT COALESCE(SUM(i.impact_bps),0) AS bps FROM event_impacts i JOIN game_events e ON e.id=i.event_id WHERE e.competition_id=1 AND i.symbol=? AND e.active_at<=? AND e.expires_at>? AND JSON_EXTRACT(e.payload,'$.cancelled_at') IS NULL",[$row['symbol'],$this->sql($slot),$this->sql($slot)])['bps'];
                $impact=max(-MarketRules::EVENT_LIMIT_BPS,min(MarketRules::EVENT_LIMIT_BPS,$impact)); $noise=$marketNoise+$this->random->getInt(-MarketRules::COMPANY_NOISE_BPS,MarketRules::COMPANY_NOISE_BPS); $bps=max(-MarketRules::RETURN_LIMIT_BPS,min(MarketRules::RETURN_LIMIT_BPS,$impact+$noise));
                $price=(int)$row['price_cents']; $next=MarketRules::priceAfter($price,$bps);
                $this->execute('INSERT INTO prices VALUES(?,?,?,?,?,?)',[$batch,$row['symbol'],$next,(int)round(($next-$price)*10000/$price),$noise,$impact]);
            }
            (new TradingEngine($this->db,$this->market))->processBatch($batch,$slot);
            $this->execute('UPDATE competitions SET last_tick_at=?,next_tick_at=? WHERE id=1',[$this->sql($slot),$this->sql($slot->modify('+'.MarketRules::TICK_SECONDS.' seconds'))]);
        });
    }

    public function snapshot(?int $userId,DateTimeImmutable $now,bool $lite=false): array {
        return $this->transaction(function() use($userId,$now,$lite): array {
            $comp=$this->one('SELECT * FROM competitions WHERE id=1');
            if(!$comp) throw new \RuntimeException('Run bin/setup.php first.');
            $batch=$this->one('SELECT id,slot_at FROM market_batches WHERE competition_id=1 ORDER BY slot_at DESC LIMIT 1');
            $bid=(int)$batch['id']; $member=$userId?$this->one('SELECT id,cash_cents,initial_cash_cents FROM memberships WHERE competition_id=1 AND user_id=?',[$userId]):null;
            $user=$userId?(new Users($this->db))->get($userId):null;
            $positions=$member?$this->all('SELECT p.symbol,c.name,p.quantity,p.cost_basis_cents,p.quantity*v.price_cents AS market_value_cents,(p.quantity*v.price_cents-p.cost_basis_cents) AS unrealized_cents FROM positions p JOIN companies c ON c.symbol=p.symbol JOIN prices v ON v.symbol=p.symbol AND v.batch_id=? WHERE p.membership_id=? AND p.quantity>0 ORDER BY p.symbol',[$bid,$member['id']]):[];
            foreach($positions as &$position) foreach(['quantity','cost_basis_cents','market_value_cents','unrealized_cents'] as $key) $position[$key]=(int)$position[$key]; unset($position);
            $engine=new TradingEngine($this->db,$this->market);
            $shorts=$member?$engine->shortPositions((int)$member['id'],$bid):[];
            $instructions=$member?$engine->instructions((int)$member['id']):[];
            $owned=array_column($positions,'quantity','symbol');
            $companies=$this->all('SELECT c.symbol,c.name,c.sector,p.price_cents,p.change_bps FROM companies c JOIN prices p ON p.symbol=c.symbol WHERE p.batch_id=? ORDER BY c.symbol',[$bid]);
            $catalogOrder=array_flip(array_keys($this->market['companies']));
            usort($companies,static fn($a,$b)=>(($catalogOrder[$a['symbol']]??PHP_INT_MAX)<=>($catalogOrder[$b['symbol']]??PHP_INT_MAX))?:strcmp($a['symbol'],$b['symbol']));
            foreach($companies as &$company) {
                $company['price_cents']=(int)$company['price_cents']; $company['change_bps']=(int)$company['change_bps']; $company['owned_quantity']=$owned[$company['symbol']]??0;
                $resources=$member?$engine->resources((int)$member['id'],$company['symbol']):['available_quantity'=>0,'cover_quantity'=>0];
                $company['available_quantity']=$resources['available_quantity'];$company['cover_quantity']=$resources['cover_quantity'];
                $company['rival_symbol']=$this->market['rivals'][$company['symbol']]['symbol']??null;
                if(!$lite){
                    $history=$this->all('SELECT b.slot_at,p.price_cents FROM prices p JOIN market_batches b ON b.id=p.batch_id WHERE b.competition_id=1 AND p.symbol=? ORDER BY b.slot_at DESC LIMIT 60',[$company['symbol']]);
                    $company['history']=array_map(fn($h)=>['at'=>$this->iso($h['slot_at']),'price_cents'=>(int)$h['price_cents']],array_reverse($history));
                }
            } unset($company);
            $ranking=$this->rankings($bid); $leaderboard=[]; $myRank=null;
            foreach($ranking as $row) {
                $me=$userId!==null && $row['user_id']===$userId; if($me)$myRank=$row['rank'];
                $basis=$row['initial_cash_cents']+$row['grants_cents'];
                $leaderboard[]=['rank'=>$row['rank'],'name'=>$row['name'],'is_me'=>$me,'is_demo'=>(bool)$row['is_demo'],'equity_cents'=>$row['equity_cents'],'grants_cents'=>$row['grants_cents'],'return_pct'=>round(($row['equity_cents']-$basis)*100/max(1,$basis),4)];
            }
            $portfolio=null;
            if($member) {
                $cash=(int)$member['cash_cents']; $holding=array_sum(array_column($positions,'market_value_cents')); $collateral=array_sum(array_column($shorts,'locked_cents'));$liability=array_sum(array_column($shorts,'liability_cents'));$equity=$cash+$holding+$collateral-$liability;
                $grants=(int)$this->one('SELECT COALESCE(SUM(amount_cents),0) AS total FROM admin_grants WHERE membership_id=?',[$member['id']])['total'];$initial=(int)$member['initial_cash_cents'];$basis=$initial+$grants;
                $portfolio=['cash_cents'=>$cash,'holdings_value_cents'=>$holding,'equity_cents'=>$equity,'initial_cash_cents'=>$initial,'grants_cents'=>$grants,'invested_cents'=>$basis,'profit_cents'=>$equity-$basis,'return_pct'=>round(($equity-$basis)*100/max(1,$basis),4),'rank'=>$myRank,'positions'=>$positions,'short_positions'=>$shorts,'short_collateral_cents'=>$collateral,'short_liability_cents'=>$liability,'available_cash_cents'=>$engine->resources((int)$member['id'],'')['available_cash_cents'],'reserved_cash_cents'=>$engine->resources((int)$member['id'],'')['reserved_cash_cents']];
                $member=['id'=>(int)$member['id'],'cash_cents'=>$cash];
            }
            $eventLimit=$lite?20:100;
            $events=array_map(static fn($r)=>json_decode($r['payload'],true,512,JSON_THROW_ON_ERROR),$this->all('SELECT payload FROM game_events WHERE competition_id=1 ORDER BY active_at DESC,id DESC LIMIT '.$eventLimit));
            $orders=$member?array_map(fn($o)=>$this->orderView($o),$this->all('SELECT o.* FROM orders o WHERE o.membership_id=? ORDER BY o.id DESC LIMIT 100',[$member['id']])):[];
            $competition=['id'=>1,'name'=>$comp['name'],'status'=>(MarketWindow::hasEnded($comp,$now)?'closed':$comp['status']),'is_open_ended'=>$comp['ends_at']===null,'initial_cash_cents'=>(int)$comp['initial_cash_cents'],'tick_seconds'=>MarketRules::TICK_SECONDS,'event_interval_seconds'=>MarketRules::EVENT_SECONDS];
            foreach(['starts_at','ends_at','last_tick_at','next_tick_at','next_event_at'] as $field)$competition[$field]=$comp[$field]===null?null:$this->iso($comp[$field]);
            $fundingHistory=$member?$this->all('SELECT g.id,g.amount_cents,g.reason,g.created_at,u.username AS actor_username FROM admin_grants g JOIN users u ON u.id=g.actor_user_id WHERE g.membership_id=? ORDER BY g.id DESC LIMIT 100',[$member['id']]):[];
            foreach($fundingHistory as &$grant){$grant['id']=(int)$grant['id'];$grant['amount_cents']=(int)$grant['amount_cents'];$grant['created_at']=$this->iso($grant['created_at']);}unset($grant);
            return ['quote_batch_id'=>$bid,'last_quote_at'=>$this->iso($batch['slot_at']),'server_time'=>$now->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM),'worker_online'=>$comp['worker_heartbeat_at']!==null && abs($now->getTimestamp()-$this->date($comp['worker_heartbeat_at'])->getTimestamp())<=8,'user'=>$user,'competition'=>$competition,'membership'=>$member,'portfolio'=>$portfolio,'funding_history'=>$fundingHistory,'companies'=>$companies,'events'=>$events,'orders'=>$orders,'instructions'=>$instructions,'leaderboard'=>$leaderboard];
        });
    }

    private function rankings(int $bid): array {
        $rows=$this->all('SELECT m.id AS membership_id,m.user_id,u.name,u.is_demo,m.cash_cents,m.initial_cash_cents,COALESCE((SELECT SUM(g.amount_cents) FROM admin_grants g WHERE g.membership_id=m.id),0) AS grants_cents,COALESCE(SUM(p.quantity*v.price_cents),0) AS holdings_value_cents FROM memberships m JOIN users u ON u.id=m.user_id LEFT JOIN positions p ON p.membership_id=m.id LEFT JOIN prices v ON v.symbol=p.symbol AND v.batch_id=? WHERE m.competition_id=1 AND u.is_demo=0 AND u.username IS NOT NULL GROUP BY m.id,m.user_id,u.name,u.is_demo,m.cash_cents,m.initial_cash_cents',[$bid]);
        foreach($rows as &$row){foreach(['membership_id','user_id','cash_cents','holdings_value_cents','initial_cash_cents','grants_cents'] as $field)$row[$field]=(int)$row[$field];$shorts=(new TradingEngine($this->db,$this->market))->shortPositions($row['membership_id'],$bid);$row['equity_cents']=$row['cash_cents']+$row['holdings_value_cents']+array_sum(array_column($shorts,'locked_cents'))-array_sum(array_column($shorts,'liability_cents'));} unset($row);
        usort($rows,static fn($a,$b)=>($b['equity_cents']<=>$a['equity_cents'])?:($a['user_id']<=>$b['user_id']));
        $prev=null;$rank=0;foreach($rows as $i=>&$row){if($row['equity_cents']!==$prev)$rank=$i+1;$row['rank']=$rank;$prev=$row['equity_cents'];}unset($row);return $rows;
    }
    private function close(): void {
        $bid=(int)$this->one('SELECT id FROM market_batches WHERE competition_id=1 ORDER BY slot_at DESC LIMIT 1')['id'];
        foreach($this->rankings($bid) as $r)$this->execute('INSERT INTO final_results VALUES(?,?,?,?,?,?)',[$r['membership_id'],$bid,$r['cash_cents'],$r['holdings_value_cents'],$r['equity_cents'],$r['rank']]);
        $this->execute("UPDATE competitions SET status='closed' WHERE id=1");
    }
    private function requireActive(?array $comp,DateTimeImmutable $now): void {
        if(!$comp || $comp['status']!=='active' || MarketWindow::hasEnded($comp,$now))throw new GameError('這場競賽已結束，無法再加入或交易。','competition_closed',409);
        if($now < $this->date($comp['starts_at']))throw new GameError('競賽尚未開始，請稍後再試。','competition_not_started',409);
    }
    private function requireRegistered(int $userId): void {
        $user=(new Users($this->db))->get($userId);
        if(!$user||$user['is_demo']||$user['username']===null)throw new GameError('請使用已註冊的個人帳號。','registration_required',403);
    }
    private function orderView(array $order): array {
        $result=[];foreach(['id','quantity','price_cents','amount_cents'] as $k)$result[$k]=(int)$order[$k];
        $result['source']=$order['source']??'user';$result['symbol']=$order['symbol'];$result['side']=$order['side'];$result['company_name']=$this->market['companies'][$order['symbol']]['name'];$result['created_at']=$this->iso($order['created_at']);return $result;
    }
    private function transaction(callable $operation): mixed {
        $this->db->beginTransaction();
        try{$result=$operation();$this->db->commit();return $result;}
        catch(\Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
    }
    private function all(string $sql,array $args=[]): array {$q=$this->db->prepare($sql);$q->execute($args);return $q->fetchAll(PDO::FETCH_ASSOC);}
    private function one(string $sql,array $args=[]): ?array {$q=$this->db->prepare($sql);$q->execute($args);$r=$q->fetch(PDO::FETCH_ASSOC);return $r?:null;}
    private function execute(string $sql,array $args=[]): void {$q=$this->db->prepare($sql);$q->execute($args);}
    private function date(string $value): DateTimeImmutable {return new DateTimeImmutable($value,new DateTimeZone('UTC'));}
    private function sql(DateTimeImmutable $time): string {return $time->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');}
    private function iso(string $value): string {return $this->date($value)->format(DATE_ATOM);}
    private function slot(DateTimeImmutable $time): DateTimeImmutable {return (new DateTimeImmutable('@'.(intdiv($time->getTimestamp(),MarketRules::TICK_SECONDS)*MarketRules::TICK_SECONDS)))->setTimezone(new DateTimeZone('UTC'));}
}
