<?php
declare(strict_types=1);
namespace MarketSim;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * The public company page (2026-12-08): the company, today's prices, its record high and low, who holds it, and who bought
 * and sold in the last hour. Same names as the public tape and the leaderboard, no account data. For the index symbol it
 * returns what players just did in the whole market and which stocks most players hold.
 */
final class MarketInsight {
    public const TTL=3;
    public function __construct(private PDO $db) {}
    public function read(mixed $symbol,DateTimeImmutable $now): array {
        $known=$this->rows('SELECT symbol FROM companies');
        if(!is_string($symbol)||!in_array($symbol,[CompanyProfiles::INDEX_SYMBOL,...array_column($known,'symbol')],true))throw new GameError('找不到這檔股票。','unknown_symbol',422);
        $index=$symbol===CompanyProfiles::INDEX_SYMBOL;
        return ResultCache::remember($this->key($symbol),self::TTL,fn()=>['symbol'=>$symbol,'activity'=>$this->activity($index?null:$symbol)]+($index
            ?['popular'=>$this->popular()]
            :['company'=>CompanyFundamentals::read($this->db,$symbol),'day'=>$this->day($symbol,$now),'record'=>$this->record($symbol),'holders'=>$this->holders($symbol),'flow'=>$this->flow($symbol,$now)]));
    }
    /** After an order: the buyer sees the own place among the holders at once. */
    public function changed(string $symbol): void {foreach([$symbol,CompanyProfiles::INDEX_SYMBOL] as $s)ResultCache::forget($this->key($s));}
    private function key(string $symbol): string {return 'insight-'.ResultCache::dbName($this->db).'-'.strtolower($symbol);}
    /** Latest trades by people (and their AI agents), one row per order; bots have no statements in `orders`. */
    private function activity(?string $symbol): array {
        // The newest 200 executions are enough for ten orders: one order fills on a handful of price levels.
        $rows=$this->rows('SELECT MAX(o.id) id,u.name,u.avatar,o.symbol,c.name company,o.side,SUM(o.quantity) quantity,SUM(o.amount_cents) amount,MAX(o.created_at) at
            FROM (SELECT id,membership_id,symbol,side,quantity,amount_cents,created_at,instruction_id FROM orders WHERE source=\'user\''.($symbol?' AND symbol=?':'').' ORDER BY id DESC LIMIT 200) o
            JOIN memberships m ON m.id=o.membership_id JOIN users u ON u.id=m.user_id JOIN companies c ON c.symbol=o.symbol
            GROUP BY u.name,u.avatar,o.symbol,c.name,o.side,COALESCE(o.instruction_id,-o.id) ORDER BY id DESC LIMIT 10',$symbol?[$symbol]:[]);
        return array_map(fn($r)=>['id'=>(int)$r['id'],'name'=>$r['name'],'avatar'=>$r['avatar'],'symbol'=>$r['symbol'],'company'=>$r['company'],'side'=>$r['side'],'quantity'=>(int)$r['quantity'],'amount_cents'=>(int)$r['amount'],'at'=>$this->iso($r['at'])],$rows);
    }
    private function popular(): array {
        return array_map(fn($r)=>['symbol'=>$r['symbol'],'players'=>(int)$r['n']],$this->rows("SELECT p.symbol,COUNT(*) n FROM positions p JOIN memberships m ON m.id=p.membership_id JOIN users u ON u.id=m.user_id
            WHERE m.competition_id=1 AND p.quantity>0 AND u.role<>'bot' GROUP BY p.symbol ORDER BY n DESC,p.symbol"));
    }
    /** Open, high, low and shares traded since midnight in Taipei (a whole UTC hour, so the hour bars fit exactly). */
    private function day(string $symbol,DateTimeImmutable $now): ?array {
        $from=(new DateTimeImmutable(MarketRules::tradeDate($now),new DateTimeZone('Asia/Taipei')))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $r=$this->rows('SELECT MAX(high_cents) high,MIN(low_cents) low,(SELECT open_cents FROM price_bars_1h WHERE competition_id=1 AND symbol=? AND bucket_at>=? ORDER BY bucket_at LIMIT 1) open,
            (SELECT COALESCE(SUM(volume),0) FROM fill_volume_1m WHERE competition_id=1 AND symbol=? AND bucket_at>=?) volume FROM price_bars_1h WHERE competition_id=1 AND symbol=? AND bucket_at>=?',[$symbol,$from,$symbol,$from,$symbol,$from])[0];
        return $r['high']===null?null:['open_cents'=>(int)$r['open'],'high_cents'=>(int)$r['high'],'low_cents'=>(int)$r['low'],'volume'=>(int)$r['volume']];
    }
    private function record(string $symbol): ?array {
        $r=$this->rows('SELECT MAX(high_cents) high,MIN(low_cents) low FROM price_bars_1h WHERE competition_id=1 AND symbol=?',[$symbol])[0];
        return $r['high']===null?null:['high_cents'=>(int)$r['high'],'low_cents'=>(int)$r['low']];
    }
    /** Players by shares held, equal holdings share a rank, with what each made on it so far. */
    private function holders(string $symbol): array {
        $rows=$this->rows("SELECT RANK() OVER (ORDER BY p.quantity DESC) place,COUNT(*) OVER () total,u.name,u.avatar,p.quantity,p.quantity*q.price_cents value,p.cost_basis_cents cost
            FROM positions p JOIN memberships m ON m.id=p.membership_id JOIN users u ON u.id=m.user_id JOIN v_latest_quotes q ON q.symbol=p.symbol AND q.competition_id=m.competition_id
            WHERE p.symbol=? AND p.quantity>0 AND m.competition_id=1 AND u.role<>'bot' ORDER BY p.quantity DESC,u.id LIMIT 5",[$symbol]);
        return ['total'=>(int)($rows[0]['total']??0),'top'=>array_map(fn($r)=>['place'=>(int)$r['place'],'name'=>$r['name'],'avatar'=>$r['avatar'],'quantity'=>(int)$r['quantity'],'value_cents'=>(int)$r['value'],'return_pct'=>round(((int)$r['value']-(int)$r['cost'])*100/max(1,(int)$r['cost']),2)],$rows)];
    }
    /** Money bought and sold in the last hour by each kind of trader: people together, and every market bot. */
    private function flow(string $symbol,DateTimeImmutable $now): array {
        $from=$now->setTimezone(new DateTimeZone('UTC'))->modify('-1 hour')->format('Y-m-d H:i:s');
        $rows=$this->rows("WITH f AS (SELECT buyer_membership_id b,seller_membership_id s,price_cents*quantity amount FROM trade_fills WHERE competition_id=1 AND symbol=? AND created_at>=?),
            t AS (SELECT b id,SUM(amount) bought,0 sold FROM f GROUP BY b UNION ALL SELECT s,0,SUM(amount) FROM f GROUP BY s)
            SELECT COALESCE(k.kind,'player') kind,SUM(t.bought) bought,SUM(t.sold) sold FROM t JOIN memberships m ON m.id=t.id LEFT JOIN market_bots k ON k.user_id=m.user_id GROUP BY COALESCE(k.kind,'player')",[$symbol,$from]);
        return array_map(fn($r)=>['kind'=>$r['kind'],'bought_cents'=>(int)$r['bought'],'sold_cents'=>(int)$r['sold']],$rows);
    }
    private function iso(string $at): string {return (new DateTimeImmutable($at,new DateTimeZone('UTC')))->format(DATE_ATOM);}
    private function rows(string $sql,array $params=[]): array {$q=$this->db->prepare($sql);$q->execute($params);return $q->fetchAll(PDO::FETCH_ASSOC);}
}
