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
        return $this->changingPublic(fn()=>$this->transaction(function() use($name,$username,$password,$now): array {
            $user=(new Users($this->db))->register($name,$username,$password);
            $comp=$this->one('SELECT * FROM competitions WHERE id=1');$now??=\utcNow();
            if($comp&&MarketWindow::isActive($comp,$now))$this->joinLocked($user['id'],$now);
            return $user;
        }));
    }
    public function login(string $username,string $password): array { return (new Users($this->db))->login($username,$password); }
    public function join(int $userId,DateTimeImmutable $now): void { $this->changingPublic(fn()=>$this->transaction(fn()=>$this->joinLocked($userId,$now))); }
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
            foreach($this->market['companies'] as $symbol=>$c) { $this->execute('INSERT INTO companies(symbol,name,sector_code,sector,initial_price_cents) VALUES(?,?,?,?,?)',[$symbol,$c['name'],$c['sector'],$this->market['sectors'][$c['sector']],$base[$symbol]]); }
            $rng=new Randomizer(new Mt19937(42)); $prices=$base; $latestBatch=0;
            for($i=29;$i>=0;$i--) {
                $at=$slot->modify('-'.($i*30).' seconds');
                $this->execute('INSERT INTO market_batches(competition_id,slot_at) VALUES(1,?)',[$this->sql($at)]); $latestBatch=(int)$this->db->lastInsertId();
                foreach($prices as $symbol=>$price) {
                    $noise=$rng->getInt(-22,22); $next=MarketRules::roundTick(max(100,intdiv($price*(10000+$noise)+5000,10000)));
                    $this->execute('INSERT INTO prices(batch_id,symbol,price_cents,change_bps,noise_bps) VALUES(?,?,?,?,?)',[$latestBatch,$symbol,$next,(int)round(($next-$price)*10000/$price),$noise]);
                    $prices[$symbol]=$next;
                }
            }
        });
    }

    public function order(int $userId,array $input,DateTimeImmutable $now,string $channel='web'): array {
        $result=$this->changingPublic(fn()=>(new TradingEngine($this->db,$this->market))->order($userId,$input,$now,$channel));
        if($result['status']==='filled')$result['id']=$result['order_id'];
        return $result;
    }
    public function cancelOrder(int $userId,int $instructionId,DateTimeImmutable $now): array {
        $this->requireRegistered($userId);
        return $this->changingPublic(fn()=>(new TradingEngine($this->db,$this->market))->cancel($userId,$instructionId,$now));
    }

    public function tick(DateTimeImmutable $now): void {
        // Most calls only beat the heart; the shared snapshot is cleared only when news or a quote batch was written.
        $changed=false;
        $this->transaction(function() use($now,&$changed): void {
            $comp=$this->one('SELECT * FROM competitions WHERE id=1 FOR UPDATE');
            if(!$comp) throw new \RuntimeException('Run bin/setup.php first.');
            $this->execute('UPDATE competitions SET worker_heartbeat_at=? WHERE id=1',[$this->sql($now)]);
            if($comp['status']==='closed') return;
            if(MarketWindow::hasEnded($comp,$now)) { $this->close(); $changed=true; return; }
            if($now < $this->date($comp['starts_at'])) return;
            if($now >= $this->date($comp['next_event_at'])) {
                $changed=true;
                // Headlines used in the last dozen events are skipped while an alternative exists.
                $recent=array_column($this->all("SELECT JSON_UNQUOTE(JSON_EXTRACT(payload,'$.template_id')) t FROM game_events WHERE competition_id=1 ORDER BY active_at DESC LIMIT 12"),'t');
                $event=$this->events instanceof TemplateEventProvider?$this->events->generate($now,null,null,array_filter($recent)):$this->events->generate($now); $event['trigger']='scheduled';
                $this->execute('INSERT INTO game_events(id,competition_id,payload,active_at,expires_at,generation_slot) VALUES(?,1,?,?,?,?)',[$event['id'],json_encode($event,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$this->sql($now),$this->sql(new DateTimeImmutable($event['expires_at'])),$this->sql($now)]);
                $effects=$event['effects']??array_map(static fn($symbol)=>['symbol'=>$symbol,'impact_bps'=>$event['impact_bps']],$event['affected_symbols']);
                foreach($effects as $effect) $this->execute('INSERT INTO event_impacts(event_id,symbol,impact_bps) VALUES(?,?,?)',[$event['id'],$effect['symbol'],$effect['impact_bps']]);
                $this->execute('UPDATE competitions SET next_event_at=? WHERE id=1',[$this->sql($now->modify('+'.MarketRules::nextEventGap($this->random).' seconds'))]);
            }
            if($now < $this->date($comp['next_tick_at'])) return;
            $slot=$this->slot($now);
            $latest=$this->one('SELECT id,slot_at FROM market_batches WHERE competition_id=1 ORDER BY slot_at DESC LIMIT 1');
            if($this->one('SELECT id FROM market_batches WHERE competition_id=1 AND slot_at=?',[$this->sql($slot)])) return;
            $previous=$this->all('SELECT * FROM prices WHERE batch_id=?',[$latest['id']]);
            $this->execute('INSERT INTO market_batches(competition_id,slot_at) VALUES(1,?)',[$this->sql($slot)]); $batch=(int)$this->db->lastInsertId(); $changed=true;
            $engine=new TradingEngine($this->db,$this->market);
            // 1. The hidden fair value follows PriceModel: news moves a fundamental anchor (partly) and a fading
            //    transient sentiment; it stays inside the limit band. 2. Short margin calls. 3. Bots trade on the
            //    book around the fair value. 4. The published quote is the last traded price.
            $fair=[];$parts=[];$state=[];
            $shocks=PriceModel::shocks($this->random,array_column($previous,'symbol'));$trendShocks=PriceModel::trendShocks($this->random,array_column($previous,'symbol'));
            $longRun=array_map('floatval',array_column($this->all('SELECT symbol,long_run_cents FROM companies'),'long_run_cents','symbol'));$storedLongRun=$longRun;
            // The long-run value grows once per Taipei trading day (several days at once after downtime).
            $days=(int)(new DateTimeImmutable(MarketRules::tradeDate(new DateTimeImmutable($latest['slot_at'],new \DateTimeZone('UTC')))))->diff(new DateTimeImmutable(MarketRules::tradeDate($slot)))->format('%r%a');
            if($days>0)foreach($longRun as $s=>$v)$longRun[$s]=$v*PriceModel::dailyDrift()**$days;
            // Per-company character: volatility_pct scales the stock's own sentiment and trend noise.
            $profiles=CompanyProfiles::all($this->db);
            foreach($shocks as $s=>$v){$k=($profiles[$s]['volatility_pct']??100)/100;$shocks[$s]=$v*$k;$trendShocks[$s]*=$k;}
            // Active event impact for every symbol in one query. Events last at most a few minutes, so the
            // active_at range is bounded to the last hour (index on competition_id, active_at) instead of all history.
            $impacts=array_column($this->all("SELECT i.symbol,SUM(i.impact_bps) AS bps FROM event_impacts i JOIN game_events e ON e.id=i.event_id WHERE e.competition_id=1 AND e.active_at<=? AND e.active_at>? AND e.expires_at>? AND JSON_EXTRACT(e.payload,'$.cancelled_at') IS NULL GROUP BY i.symbol",[$this->sql($slot),$this->sql($slot->modify('-1 hour')),$this->sql($slot)]),'bps','symbol');
            foreach($previous as $row) {
                $symbol=$row['symbol'];
                $impact=(int)($impacts[$symbol]??0);
                $impact=max(-MarketRules::EVENT_LIMIT_BPS,min(MarketRules::EVENT_LIMIT_BPS,$impact));
                $band=$engine->band($symbol,$slot); $old=(int)($row['fair_cents']??$row['price_cents']);
                $prev=['anchor'=>(float)($row['anchor_cents']??$old),'transient'=>(float)($row['transient_bps']??0),'trend'=>(float)($row['trend_bps']??0),'fair'=>$old];
                $state[$symbol]=PriceModel::step($prev,$impact,$shocks[$symbol],$longRun[$symbol]??(float)$old,$band,$trendShocks[$symbol]);
                if(abs($state[$symbol]['long_run']-($storedLongRun[$symbol]??0))>=0.00005)$this->execute('UPDATE companies SET long_run_cents=? WHERE symbol=?',[round($state[$symbol]['long_run'],4),$symbol]);
                $fair[$symbol]=$state[$symbol]['fair'];$parts[$symbol]=[(int)round($shocks[$symbol]),$impact];
            }
            $engine->expireDay($slot);
            $engine->marginCalls($batch,$slot);
            (new MarketBots($this->db,$engine,$this->random))->run($batch,$fair,$slot);
            // One multi-row insert for the batch's quotes (the 1-minute bar trigger still runs per row).
            $rows=[];
            foreach($previous as $row) {
                $symbol=$row['symbol']; $price=(int)$row['price_cents']; $next=$engine->lastPrice($symbol);
                array_push($rows,$batch,$symbol,$next,(int)round(($next-$price)*10000/$price),$parts[$symbol][0],$parts[$symbol][1],$fair[$symbol],round($state[$symbol]['anchor'],4),(int)round($state[$symbol]['transient']),round($state[$symbol]['trend'],4));
            }
            if($rows)$this->execute('INSERT INTO prices(batch_id,symbol,price_cents,change_bps,noise_bps,event_bps,fair_cents,anchor_cents,transient_bps,trend_bps) VALUES'.implode(',',array_fill(0,count($previous),'(?,?,?,?,?,?,?,?,?,?)')),$rows);
            $this->execute('UPDATE competitions SET last_tick_at=?,next_tick_at=? WHERE id=1',[$this->sql($slot),$this->sql($slot->modify('+'.MarketRules::TICK_SECONDS.' seconds'))]);
        });
        if($changed)self::publicChanged($this->db);
    }

    /**
     * Game state for one viewer. The public half (quotes, books, index, leaderboard, news, tape) is the same for every
     * viewer; with $cached it is shared through a short file cache, so a crowd polling every second costs one
     * computation per write instead of one per poll (2026-12-05). Writes clear it after commit (publicChanged), and
     * the TTL bounds the window in which a computation that raced a write can serve the older state. Only the
     * viewer's own account is read per request. Tests and CLI tools call it uncached.
     */
    public function snapshot(?int $userId,DateTimeImmutable $now,bool $lite=false,bool $cached=false): array {
        $batch=$this->one('SELECT id,slot_at FROM market_batches WHERE competition_id=1 ORDER BY slot_at DESC LIMIT 1');
        if(!$batch) throw new \RuntimeException('Run bin/setup.php first.');
        $version=['batch'=>(int)$batch['id'],'date'=>MarketRules::tradeDate($now)];
        $public=$cached
            ?ResultCache::remember(self::publicKey($this->db,$lite),self::PUBLIC_TTL,fn()=>$this->publicState($batch,$now,$lite),fn(array $v)=>$v['version']===$version)
            :$this->publicState($batch,$now,$lite);
        return $this->transaction(fn()=>$this->viewerState($public,$userId,$now,$lite));
    }
    public const PUBLIC_TTL=2;
    /** Call after a committed write that changes what every viewer sees (orders, cancels, ticks, news, funding). */
    public static function publicChanged(PDO $db): void {foreach([true,false] as $lite)ResultCache::forget(self::publicKey($db,$lite));}
    private static function publicKey(PDO $db,bool $lite): string {
        // The database name keeps test runs (same docroot, test schema) out of the live cache.
        static $names=new \WeakMap();$names[$db]??=strtolower((string)$db->query('SELECT DATABASE()')->fetchColumn());
        return 'snapshot-'.$names[$db].'-'.($lite?'lite':'full');
    }
    /** Everything in the snapshot that does not depend on the viewer, as of one quote batch. */
    private function publicState(array $batch,DateTimeImmutable $now,bool $lite): array {
        return $this->transaction(function() use($batch,$now,$lite): array {
            $bid=(int)$batch['id'];$engine=new TradingEngine($this->db,$this->market);
            $companies=$this->all('SELECT c.symbol,c.name,c.sector,p.price_cents,p.change_bps FROM companies c JOIN prices p ON p.symbol=c.symbol WHERE p.batch_id=? ORDER BY c.symbol',[$bid]);
            $catalogOrder=array_flip(array_keys($this->market['companies']));
            usort($companies,static fn($a,$b)=>(($catalogOrder[$a['symbol']]??PHP_INT_MAX)<=>($catalogOrder[$b['symbol']]??PHP_INT_MAX))?:strcmp($a['symbol'],$b['symbol']));
            $books=$engine->books(5);
            // Before the first trade or tick of a Taipei day the reference is not stored yet; it will be the last price.
            $refs=array_column($this->all('SELECT symbol,ref_cents FROM daily_reference WHERE competition_id=1 AND trade_date=?',[MarketRules::tradeDate($now)]),'ref_cents','symbol');
            foreach($companies as $company)$refs[$company['symbol']]??=$engine->lastPrice($company['symbol']);
            $profiles=CompanyProfiles::all($this->db);$last=array_column($companies,'price_cents','symbol');$weights=CompanyProfiles::weightsBps($profiles,$last);
            $sparks=[];
            if(!$lite)foreach($this->all('SELECT b.slot_at,p.symbol,p.price_cents FROM (SELECT id,slot_at FROM market_batches WHERE competition_id=1 ORDER BY slot_at DESC LIMIT 60) b JOIN prices p ON p.batch_id=b.id ORDER BY b.slot_at') as $h)
                $sparks[$h['symbol']][]=['at'=>$this->iso($h['slot_at']),'price_cents'=>(int)$h['price_cents']];
            foreach($companies as &$company) {
                $company['price_cents']=(int)$company['price_cents']; $company['change_bps']=(int)$company['change_bps'];
                $ref=(int)($refs[$company['symbol']]??$company['price_cents']);[$low,$high]=MarketRules::band($ref);$book=$books[$company['symbol']]??['bids'=>[],'asks'=>[]];
                $company['reference_cents']=$ref;$company['limit_down_cents']=$low;$company['limit_up_cents']=$high;$company['day_change_bps']=(int)round(($company['price_cents']-$ref)*10000/$ref);
                $company['best_bid_cents']=$book['bids'][0]['price_cents']??null;$company['best_ask_cents']=$book['asks'][0]['price_cents']??null;$company['book']=$book;
                $company['rival_symbol']=$this->market['rivals'][$company['symbol']]['symbol']??null;
                $p=$profiles[$company['symbol']]??['shares'=>0,'volatility_pct'=>100];
                $company['shares_outstanding']=$p['shares'];$company['market_cap_cents']=$p['shares']*$company['price_cents'];
                $company['volatility_pct']=$p['volatility_pct'];$company['volatility_label']=CompanyProfiles::volatilityLabel($p['volatility_pct']);
                $company['index_weight_bps']=$weights[$company['symbol']]??0;
                if(!$lite)$company['history']=$sparks[$company['symbol']]??[];
            } unset($company);
            $index=['symbol'=>CompanyProfiles::INDEX_SYMBOL,'name'=>CompanyProfiles::INDEX_NAME,'value_cents'=>CompanyProfiles::indexCents($profiles,$last),'reference_cents'=>CompanyProfiles::indexCents($profiles,$refs)];
            $index['day_change_bps']=$index['reference_cents']?(int)round(($index['value_cents']-$index['reference_cents'])*10000/$index['reference_cents']):0;
            $ranking=array_map(static fn($r)=>array_intersect_key($r,array_flip(['rank','user_id','name','is_demo','equity_cents','grants_cents','initial_cash_cents'])),$this->rankings($bid));
            // Event payloads stay JSON text in the cache: decoding them per request keeps {} objects as they were stored.
            $events=array_column($this->all('SELECT payload FROM game_events WHERE competition_id=1 ORDER BY active_at DESC,id DESC LIMIT '.($lite?20:100)),'payload');
            return ['version'=>['batch'=>$bid,'date'=>MarketRules::tradeDate($now)],'quote_batch_id'=>$bid,'last_quote_at'=>$this->iso($batch['slot_at']),'market_index'=>$index,'companies'=>$companies,'ranking'=>$ranking,'events'=>$events,'trades'=>$this->trades($lite?15:30)];
        });
    }
    /** The public state completed with the viewer's account (portfolio, orders, instructions, rank). */
    private function viewerState(array $public,?int $userId,DateTimeImmutable $now,bool $lite): array {
            $comp=$this->one('SELECT * FROM competitions WHERE id=1');
            if(!$comp) throw new \RuntimeException('Run bin/setup.php first.');
            $bid=$public['quote_batch_id']; $member=$userId?$this->one('SELECT id,cash_cents,initial_cash_cents FROM memberships WHERE competition_id=1 AND user_id=?',[$userId]):null;
            $user=$userId?(new Users($this->db))->get($userId):null;
            $positions=$member?$this->all('SELECT p.symbol,c.name,p.quantity,p.cost_basis_cents,p.quantity*v.price_cents AS market_value_cents,(p.quantity*v.price_cents-p.cost_basis_cents) AS unrealized_cents FROM positions p JOIN companies c ON c.symbol=p.symbol JOIN prices v ON v.symbol=p.symbol AND v.batch_id=? WHERE p.membership_id=? AND p.quantity>0 ORDER BY p.symbol',[$bid,$member['id']]):[];
            foreach($positions as &$position) foreach(['quantity','cost_basis_cents','market_value_cents','unrealized_cents'] as $key) $position[$key]=(int)$position[$key]; unset($position);
            $engine=new TradingEngine($this->db,$this->market);
            $shorts=$member?$engine->shortPositions((int)$member['id'],$bid):[];
            $instructions=$member?$engine->instructions((int)$member['id']):[];
            $owned=array_column($positions,'quantity','symbol');
            // One query each for the member's resources, not one per company (2026-12-05).
            $resources=$member?$engine->allResources((int)$member['id']):null;
            $companies=$public['companies'];
            foreach($companies as &$company) {
                $company['owned_quantity']=$owned[$company['symbol']]??0;
                $own=$resources['symbols'][$company['symbol']]??['available_quantity'=>0,'cover_quantity'=>0];
                $company['available_quantity']=$own['available_quantity'];$company['cover_quantity']=$own['cover_quantity'];
            } unset($company);
            $leaderboard=[]; $myRank=null;
            foreach($public['ranking'] as $row) {
                $me=$userId!==null && $row['user_id']===$userId; if($me)$myRank=$row['rank'];
                $basis=$row['initial_cash_cents']+$row['grants_cents'];
                $leaderboard[]=['rank'=>$row['rank'],'name'=>$row['name'],'is_me'=>$me,'is_demo'=>(bool)$row['is_demo'],'equity_cents'=>$row['equity_cents'],'grants_cents'=>$row['grants_cents'],'return_pct'=>round(($row['equity_cents']-$basis)*100/max(1,$basis),4)];
            }
            $portfolio=null;
            if($member) {
                $cash=(int)$member['cash_cents']; $holding=array_sum(array_column($positions,'market_value_cents')); $collateral=array_sum(array_column($shorts,'locked_cents'));$liability=array_sum(array_column($shorts,'liability_cents'));$equity=$cash+$holding+$collateral-$liability;
                $grants=(int)$this->one('SELECT COALESCE(SUM(amount_cents),0) AS total FROM admin_grants WHERE membership_id=?',[$member['id']])['total'];$initial=(int)$member['initial_cash_cents'];$basis=$initial+$grants;
                $portfolio=['cash_cents'=>$cash,'holdings_value_cents'=>$holding,'equity_cents'=>$equity,'initial_cash_cents'=>$initial,'grants_cents'=>$grants,'invested_cents'=>$basis,'profit_cents'=>$equity-$basis,'return_pct'=>round(($equity-$basis)*100/max(1,$basis),4),'rank'=>$myRank,'positions'=>$positions,'short_positions'=>$shorts,'short_collateral_cents'=>$collateral,'short_liability_cents'=>$liability,'available_cash_cents'=>$resources['available_cash_cents'],'reserved_cash_cents'=>$resources['reserved_cash_cents']];
                $member=['id'=>(int)$member['id'],'cash_cents'=>$cash];
            }
            $events=array_map(static fn($payload)=>json_decode($payload,true,512,JSON_THROW_ON_ERROR),$public['events']);
            $orders=$member?array_map(fn($o)=>$this->orderView($o),$this->all('SELECT o.* FROM orders o WHERE o.membership_id=? ORDER BY o.id DESC LIMIT 100',[$member['id']])):[];
            $competition=['id'=>1,'name'=>$comp['name'],'status'=>(MarketWindow::hasEnded($comp,$now)?'closed':$comp['status']),'is_open_ended'=>$comp['ends_at']===null,'initial_cash_cents'=>(int)$comp['initial_cash_cents'],'tick_seconds'=>MarketRules::TICK_SECONDS,'event_interval_seconds'=>MarketRules::EVENT_SECONDS];
            foreach(['starts_at','ends_at','last_tick_at','next_tick_at','next_event_at'] as $field)$competition[$field]=$comp[$field]===null?null:$this->iso($comp[$field]);
            $fundingHistory=$member?$this->all('SELECT g.id,g.amount_cents,g.reason,g.created_at,u.username AS actor_username FROM admin_grants g JOIN users u ON u.id=g.actor_user_id WHERE g.membership_id=? ORDER BY g.id DESC LIMIT 100',[$member['id']]):[];
            foreach($fundingHistory as &$grant){$grant['id']=(int)$grant['id'];$grant['amount_cents']=(int)$grant['amount_cents'];$grant['created_at']=$this->iso($grant['created_at']);}unset($grant);
            return ['quote_batch_id'=>$bid,'market_index'=>$public['market_index'],'last_quote_at'=>$public['last_quote_at'],'server_time'=>$now->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM),'worker_online'=>$comp['worker_heartbeat_at']!==null && abs($now->getTimestamp()-$this->date($comp['worker_heartbeat_at'])->getTimestamp())<=8,'user'=>$user,'competition'=>$competition,'membership'=>$member,'portfolio'=>$portfolio,'funding_history'=>$fundingHistory,'companies'=>$companies,'events'=>$events,'orders'=>$orders,'instructions'=>$instructions,'leaderboard'=>$leaderboard,'trades'=>$public['trades'],'fee_ppm'=>MarketRules::FEE_PPM,'daily_limit_bps'=>MarketRules::DAILY_LIMIT_BPS];
    }

    /** Latest fills on the public tape, with display names of both sides. */
    public function trades(int $limit=30,?string $symbol=null): array {
        $rows=$this->all('SELECT f.id,f.symbol,f.price_cents,f.quantity,f.taker_side,f.created_at,ub.name buyer,ub.role buyer_role,us.name seller,us.role seller_role FROM trade_fills f JOIN memberships mb ON mb.id=f.buyer_membership_id JOIN users ub ON ub.id=mb.user_id JOIN memberships ms ON ms.id=f.seller_membership_id JOIN users us ON us.id=ms.user_id WHERE f.competition_id=1'.($symbol?' AND f.symbol=?':'').' ORDER BY f.id DESC LIMIT '.max(1,min(200,$limit)),$symbol?[$symbol]:[]);
        return array_map(fn($r)=>['id'=>(int)$r['id'],'symbol'=>$r['symbol'],'price_cents'=>(int)$r['price_cents'],'quantity'=>(int)$r['quantity'],'taker_side'=>$r['taker_side'],'buyer'=>$r['buyer'],'buyer_is_bot'=>$r['buyer_role']==='bot','seller'=>$r['seller'],'seller_is_bot'=>$r['seller_role']==='bot','at'=>$this->iso(substr($r['created_at'],0,19))],$rows);
    }
    /** The player's executions as CSV rows (header first), oldest first, times in Taipei. */
    public function tradeStatement(int $userId): array {
        $labels=['buy'=>'買進','sell'=>'賣出','short'=>'放空','cover'=>'回補'];$sources=['user'=>'自行下單','forced_cover'=>'維持率不足強制回補','bot'=>'機器人'];
        $rows=[['成交時間（台北）','股票代號','公司','買賣','股數','成交價（元）','成交金額（元）','手續費（元）','現金變動（元）','委託編號','來源']];
        $q=$this->all('SELECT o.*,c.name,l.delta_cents FROM orders o JOIN memberships m ON m.id=o.membership_id JOIN companies c ON c.symbol=o.symbol LEFT JOIN cash_ledger l ON l.order_id=o.id WHERE m.competition_id=1 AND m.user_id=? ORDER BY o.id',[$userId]);
        $money=static fn($c)=>number_format($c/100,2,'.','');
        foreach($q as $o)$rows[]=[$this->date($o['created_at'])->setTimezone(new DateTimeZone('Asia/Taipei'))->format('Y-m-d H:i:s'),$o['symbol'],$o['name'],$labels[$o['side']]??$o['side'],(int)$o['quantity'],$money((int)$o['price_cents']),$money((int)$o['amount_cents']),$money((int)$o['fee_cents']),$o['delta_cents']===null?'':$money((int)$o['delta_cents']),$o['instruction_id']??'',$sources[$o['source']]??$o['source']];
        return $rows;
    }
    /** House bots with their current equity at the latest quote (public). */
    public function bots(): array {
        $bid=(int)$this->one('SELECT id FROM market_batches WHERE competition_id=1 ORDER BY slot_at DESC LIMIT 1')['id'];
        $rows=$this->all('SELECT b.kind,b.description,u.name,m.cash_cents,m.initial_cash_cents,COALESCE(SUM(p.quantity*v.price_cents),0) holdings FROM market_bots b JOIN users u ON u.id=b.user_id JOIN memberships m ON m.user_id=u.id AND m.competition_id=1 LEFT JOIN positions p ON p.membership_id=m.id LEFT JOIN prices v ON v.symbol=p.symbol AND v.batch_id=? GROUP BY b.kind,b.description,u.name,m.cash_cents,m.initial_cash_cents ORDER BY b.user_id',[$bid]);
        return array_map(fn($r)=>['kind'=>$r['kind'],'name'=>$r['name'],'description'=>$r['description'],'cash_cents'=>(int)$r['cash_cents'],'holdings_value_cents'=>(int)$r['holdings'],'equity_cents'=>(int)$r['cash_cents']+(int)$r['holdings']],$rows);
    }
    /**
     * Equity of every player at one quote batch, ranked. One set-based query (2026-12-05): holdings, open shorts
     * (locked collateral minus liability at the quote) and grants are each aggregated once per membership, instead
     * of one short-position query per player, which made a crowd polling the leaderboard quadratic.
     */
    private function rankings(int $bid): array {
        $rows=$this->all('SELECT m.id AS membership_id,m.user_id,u.name,u.is_demo,m.cash_cents,m.initial_cash_cents,COALESCE(g.total,0) AS grants_cents,COALESCE(h.value,0) AS holdings_value_cents,COALESCE(s.locked,0) AS short_locked_cents,COALESCE(s.liability,0) AS short_liability_cents
            FROM memberships m JOIN users u ON u.id=m.user_id
            LEFT JOIN (SELECT membership_id,SUM(amount_cents) total FROM admin_grants GROUP BY membership_id) g ON g.membership_id=m.id
            LEFT JOIN (SELECT p.membership_id,SUM(p.quantity*v.price_cents) value FROM positions p JOIN prices v ON v.symbol=p.symbol AND v.batch_id=? GROUP BY p.membership_id) h ON h.membership_id=m.id
            LEFT JOIN (SELECT s.membership_id,SUM(s.collateral_cents+s.proceeds_cents) locked,SUM(s.quantity*v.price_cents) liability FROM short_positions s JOIN prices v ON v.symbol=s.symbol AND v.batch_id=? WHERE s.quantity>0 GROUP BY s.membership_id) s ON s.membership_id=m.id
            WHERE m.competition_id=1 AND u.is_demo=0 AND u.username IS NOT NULL',[$bid,$bid]);
        foreach($rows as &$row){foreach(['membership_id','user_id','cash_cents','holdings_value_cents','initial_cash_cents','grants_cents','short_locked_cents','short_liability_cents'] as $field)$row[$field]=(int)$row[$field];$row['equity_cents']=$row['cash_cents']+$row['holdings_value_cents']+$row['short_locked_cents']-$row['short_liability_cents'];} unset($row);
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
        $result['source']=$order['source']??'user';$result['fee_cents']=(int)($order['fee_cents']??0);$result['symbol']=$order['symbol'];$result['side']=$order['side'];$result['company_name']=$this->market['companies'][$order['symbol']]['name'];$result['created_at']=$this->iso($order['created_at']);return $result;
    }
    /** Runs a committed write, then clears the shared public snapshot (also when the write failed part-way). */
    private function changingPublic(callable $write): mixed {
        try{return $write();}finally{if(!$this->db->inTransaction())self::publicChanged($this->db);}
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
