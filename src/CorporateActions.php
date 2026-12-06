<?php
declare(strict_types=1);
namespace MarketSim;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Corporate actions (2026-12-06): a reverse split merges every `ratio` shares of one stock into one share at `ratio`
 * times the price, so a stock that fell to a few dollars trades on a sensible tick again (one tick of NT$0.05 on a
 * NT$14 stock is 0.36% per step; after a 1-for-5 merge one NT$0.10 tick on NT$70 is 0.14%).
 *
 * Nobody's equity changes. In one transaction under the market lock:
 *  - every resting order in the stock is cancelled (its reservation is released), as exchanges do at a split;
 *  - holdings and short positions are divided by the ratio; the fraction left over (fewer than `ratio` old shares)
 *    is settled in cash at the last price against the house market maker ("cash in lieu"), shorts release the same
 *    share of their locked funds; the maker's own leftover (< ratio old shares) is retired and recorded;
 *  - prices, chart bars, daily references, the fair-value state and the company's initial / long-run value are
 *    multiplied by the ratio and its fictional share count divided by it, so charts, day change, the TIDE index
 *    and market caps stay continuous.
 * The public tape (trade_fills) and players' statements (orders) are never rewritten: they keep the units they were
 * made in. corporate_actions marks where the units change (last fill / statement / quote id before the action) and
 * corporate_action_entries keeps every account's before/after, so IntegrityAudit can still reconcile all of it.
 */
final class CorporateActions {
    public static function migrate(PDO $db): void {
        $db->exec("CREATE TABLE IF NOT EXISTS corporate_actions (
 id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, competition_id INT UNSIGNED NOT NULL, symbol VARCHAR(8) NOT NULL,
 kind ENUM('reverse_split') NOT NULL, ratio INT UNSIGNED NOT NULL COMMENT 'old shares merged into one new share',
 price_before_cents INT NOT NULL, price_after_cents INT NOT NULL,
 effective_at DATETIME(3) NOT NULL,
 last_fill_id BIGINT UNSIGNED NOT NULL COMMENT 'trade_fills up to this id are in pre-action units',
 last_order_id BIGINT UNSIGNED NOT NULL COMMENT 'statement rows (orders) up to this id are in pre-action units',
 last_batch_id BIGINT UNSIGNED NOT NULL COMMENT 'quotes up to this batch were rescaled by the action',
 cancelled_orders INT UNSIGNED NOT NULL, cash_in_lieu_cents BIGINT NOT NULL COMMENT 'paid by the market maker for fractions',
 retired_shares INT UNSIGNED NOT NULL COMMENT 'pre-action shares of the market maker left over after rounding',
 INDEX(symbol,id),
 FOREIGN KEY(competition_id) REFERENCES competitions(id), FOREIGN KEY(symbol) REFERENCES companies(symbol),
 CHECK(ratio>=2), CHECK(price_after_cents=price_before_cents*ratio)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $db->exec("CREATE TABLE IF NOT EXISTS corporate_action_entries (
 action_id INT UNSIGNED NOT NULL, membership_id BIGINT UNSIGNED NOT NULL,
 long_before BIGINT NOT NULL, long_after BIGINT NOT NULL, short_before BIGINT NOT NULL, short_after BIGINT NOT NULL,
 cost_before_cents BIGINT NOT NULL, cost_after_cents BIGINT NOT NULL,
 cash_cents BIGINT NOT NULL COMMENT 'cash in lieu received (+) or paid (-)',
 PRIMARY KEY(action_id,membership_id), INDEX(membership_id),
 FOREIGN KEY(action_id) REFERENCES corporate_actions(id), FOREIGN KEY(membership_id) REFERENCES memberships(id),
 CHECK(long_after>=0 AND short_after>=0 AND long_after<=long_before AND short_after<=short_before)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $type=$db->query("SHOW COLUMNS FROM cash_ledger LIKE 'entry_type'")->fetch(PDO::FETCH_ASSOC)['Type']??'';
        if($type!==''&&!str_contains($type,"'corporate_action'"))$db->exec("ALTER TABLE cash_ledger MODIFY entry_type ENUM('initial','trade','admin_grant','corporate_action') NOT NULL DEFAULT 'trade'");
        if(!$db->query("SHOW COLUMNS FROM cash_ledger LIKE 'corporate_action_id'")->fetch())
            $db->exec('ALTER TABLE cash_ledger ADD COLUMN corporate_action_id INT UNSIGNED NULL, ADD CONSTRAINT fk_ledger_action FOREIGN KEY(corporate_action_id) REFERENCES corporate_actions(id)');
    }

    /** @return array<string,int> product of all ratios per symbol (shares in config/market.php are pre-action units). */
    public static function cumulativeRatios(PDO $db): array {
        if(!$db->query("SHOW TABLES LIKE 'corporate_actions'")->fetch())return [];
        $out=[];foreach($db->query('SELECT symbol,ratio FROM corporate_actions ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $a)$out[$a['symbol']]=($out[$a['symbol']]??1)*(int)$a['ratio'];
        return $out;
    }

    /** Actions of one symbol, oldest first: [['effective_at'=>DateTimeImmutable,'ratio'=>int], ...]. */
    public static function forSymbol(PDO $db,string $symbol): array {
        if(!$db->query("SHOW TABLES LIKE 'corporate_actions'")->fetch())return [];
        $q=$db->prepare('SELECT effective_at,ratio FROM corporate_actions WHERE symbol=? ORDER BY id');$q->execute([$symbol]);
        return array_map(fn($a)=>['effective_at'=>new DateTimeImmutable($a['effective_at'],new DateTimeZone('UTC')),'ratio'=>(int)$a['ratio']],$q->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Merges every $ratio shares of $symbol into one. $apply=false runs everything and rolls back (a rehearsal on the
     * live data). Returns a summary with per-account changes.
     */
    public static function reverseSplit(PDO $db,string $symbol,int $ratio,DateTimeImmutable $now,bool $apply): array {
        if($ratio<2||$ratio>1000)throw new \InvalidArgumentException('ratio must be 2..1000');
        $db->beginTransaction();
        try{
            $db->query('SELECT id FROM competitions WHERE id=1 FOR UPDATE')->fetchAll();
            $one=function(string $sql,array $args=[])use($db){$q=$db->prepare($sql);$q->execute($args);return $q->fetch(PDO::FETCH_ASSOC);};
            $run=function(string $sql,array $args=[])use($db):int{$q=$db->prepare($sql);$q->execute($args);return $q->rowCount();};
            if(!$one('SELECT symbol FROM companies WHERE symbol=?',[$symbol]))throw new \InvalidArgumentException("unknown symbol $symbol");
            $batch=(int)$one('SELECT id FROM market_batches WHERE competition_id=1 ORDER BY slot_at DESC LIMIT 1')['id'];
            $price=(int)$one('SELECT price_cents FROM prices WHERE batch_id=? AND symbol=?',[$batch,$symbol])['price_cents'];
            $mm=(int)($one("SELECT m.id FROM market_bots b JOIN memberships m ON m.user_id=b.user_id AND m.competition_id=1 WHERE b.kind='market_maker'")['id']??0);
            if(!$mm)throw new \RuntimeException('market maker account missing');
            $stamp=$now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');

            // 1. Resting orders in the old units are cancelled; their reservations are released.
            $cancelled=$run("UPDATE trade_instructions SET status='cancelled',reserved_cash_cents=0,completed_at=?,reason='corporate_action' WHERE symbol=? AND status='pending'",[$stamp,$symbol]);
            $lastFill=(int)$one('SELECT COALESCE(MAX(id),0) n FROM trade_fills')['n'];$lastOrder=(int)$one('SELECT COALESCE(MAX(id),0) n FROM orders')['n'];
            // The unit boundary in time (chart volume): just after the last quote and the last fill, which are stamped
            // with market time and may differ slightly from the wall clock.
            $effective=$one("SELECT DATE_FORMAT(GREATEST((SELECT slot_at FROM market_batches WHERE id=?),COALESCE((SELECT created_at FROM trade_fills WHERE id=?),'1970-01-01'))+INTERVAL 1000 MICROSECOND,'%Y-%m-%d %H:%i:%s.%f') t",[$batch,$lastFill])['t'];

            // 2. New holdings. Fractions go to (longs) or come from (shorts) the market maker at the last price.
            $accounts=[];
            foreach($db->query("SELECT membership_id,quantity,cost_basis_cents FROM positions WHERE symbol=".$db->quote($symbol))->fetchAll(PDO::FETCH_ASSOC) as $p)
                $accounts[(int)$p['membership_id']]=['long'=>(int)$p['quantity'],'cost'=>(int)$p['cost_basis_cents'],'short'=>0,'proceeds'=>0,'collateral'=>0];
            foreach($db->query("SELECT membership_id,quantity,proceeds_cents,collateral_cents FROM short_positions WHERE symbol=".$db->quote($symbol))->fetchAll(PDO::FETCH_ASSOC) as $s){
                $a=&$accounts[(int)$s['membership_id']];$a??=['long'=>0,'cost'=>0];
                $a['short']=(int)$s['quantity'];$a['proceeds']=(int)$s['proceeds_cents'];$a['collateral']=(int)$s['collateral_cents'];unset($a);
            }
            $accounts[$mm]??=['long'=>0,'cost'=>0,'short'=>0,'proceeds'=>0,'collateral'=>0];
            $makerShares=0;$makerCash=0;$inLieu=0;$changes=[];
            foreach($accounts as $mid=>$a){
                if($mid===$mm)continue;
                $c=['long_after'=>intdiv($a['long'],$ratio),'short_after'=>intdiv($a['short'],$ratio),'cash'=>0];
                $longFraction=$a['long']%$ratio;$shortFraction=$a['short']%$ratio;
                $c['cost_after']=$a['long']?intdiv($a['cost']*$c['long_after']*$ratio+intdiv($a['long'],2),$a['long']):0;
                // Fraction of a long: the maker buys it. Fraction of a short: covered from the maker, with the same
                // share of the locked proceeds and collateral released (as TradingEngine does for a partial cover).
                $c['cash']+=$longFraction*$price;$makerShares+=$longFraction;$makerCash-=$longFraction*$price;$inLieu+=$longFraction*$price;
                $c['proceeds_after']=$a['proceeds'];$c['collateral_after']=$a['collateral'];
                if($shortFraction){
                    $relP=$shortFraction===$a['short']?$a['proceeds']:intdiv($a['proceeds']*$shortFraction,$a['short']);
                    $relC=$shortFraction===$a['short']?$a['collateral']:intdiv($a['collateral']*$shortFraction,$a['short']);
                    $c['cash']+=$relP+$relC-$shortFraction*$price;$c['proceeds_after']-=$relP;$c['collateral_after']-=$relC;
                    $makerShares-=$shortFraction;$makerCash+=$shortFraction*$price;$inLieu+=$shortFraction*$price;
                }
                $changes[$mid]=$c+['before'=>$a];
            }
            $m=$accounts[$mm];$makerOld=$m['long']+$makerShares;
            if($makerOld<0)throw new \RuntimeException('market maker cannot deliver the short fractions');
            $retired=$makerOld%$ratio;$makerNew=intdiv($makerOld,$ratio);
            $makerCostOld=$m['cost']+max(0,$makerShares)*$price;
            $changes[$mm]=['long_after'=>$makerNew,'short_after'=>0,'cash'=>$makerCash,'cost_after'=>$makerOld?intdiv($makerCostOld*$makerNew*$ratio+intdiv($makerOld,2),$makerOld):0,
                'proceeds_after'=>0,'collateral_after'=>0,'before'=>$m];

            $run('INSERT INTO corporate_actions(competition_id,symbol,kind,ratio,price_before_cents,price_after_cents,effective_at,last_fill_id,last_order_id,last_batch_id,cancelled_orders,cash_in_lieu_cents,retired_shares) VALUES(1,?,?,?,?,?,?,?,?,?,?,?,?)',
                [$symbol,'reverse_split',$ratio,$price,$price*$ratio,$effective,$lastFill,$lastOrder,$batch,$cancelled,$inLieu,$retired]);
            $action=(int)$db->lastInsertId();
            $bot=array_fill_keys(array_map('intval',$db->query("SELECT m.id FROM memberships m JOIN users u ON u.id=m.user_id WHERE u.role='bot'")->fetchAll(PDO::FETCH_COLUMN)),true);
            foreach($changes as $mid=>$c){
                $b=$c['before'];
                $run('UPDATE positions SET quantity=?,cost_basis_cents=? WHERE membership_id=? AND symbol=?',[$c['long_after'],$c['cost_after'],$mid,$symbol]);
                if($b['short']>0)$run('UPDATE short_positions SET quantity=?,proceeds_cents=?,collateral_cents=? WHERE membership_id=? AND symbol=?',[$c['short_after'],$c['proceeds_after'],$c['collateral_after'],$mid,$symbol]);
                if($c['cash']!==0){
                    $run('UPDATE memberships SET cash_cents=cash_cents+? WHERE id=?',[$c['cash'],$mid]);
                    // Players' cash must equal their ledger (IntegrityAudit); bots' cash is audited from the tape and these entries.
                    if(!isset($bot[$mid]))$run("INSERT INTO cash_ledger(membership_id,delta_cents,balance_after_cents,entry_type,corporate_action_id) SELECT id,?,cash_cents,'corporate_action',? FROM memberships WHERE id=?",[$c['cash'],$action,$mid]);
                }
                $run('INSERT INTO corporate_action_entries(action_id,membership_id,long_before,long_after,short_before,short_after,cost_before_cents,cost_after_cents,cash_cents) VALUES(?,?,?,?,?,?,?,?,?)',
                    [$action,$mid,$b['long'],$c['long_after'],$b['short'],$c['short_after'],$b['cost'],$c['cost_after'],$c['cash']]);
            }

            // 3. Everything priced in the stock moves to the new unit. The minute-bar trigger is told to skip the
            //    quote rewrite (@market_rescale); the bars are rescaled directly, which gives the same result.
            $db->exec('SET @market_rescale=1');
            try{
                $quotes=$run('UPDATE prices SET price_cents=price_cents*?,fair_cents=fair_cents*?,anchor_cents=anchor_cents*? WHERE symbol=? AND batch_id<=?',[$ratio,$ratio,$ratio,$symbol,$batch]);
            }finally{$db->exec('SET @market_rescale=NULL');}
            foreach(['price_bars_1m','price_bars_1h'] as $t)$run("UPDATE $t SET open_cents=open_cents*?,high_cents=high_cents*?,low_cents=low_cents*?,close_cents=close_cents*? WHERE symbol=?",[$ratio,$ratio,$ratio,$ratio,$symbol]);
            $run('UPDATE daily_reference SET ref_cents=ref_cents*? WHERE symbol=?',[$ratio,$symbol]);
            $run('UPDATE companies SET initial_price_cents=initial_price_cents*?,long_run_cents=long_run_cents*?,shares_outstanding=shares_outstanding DIV ? WHERE symbol=?',[$ratio,$ratio,$ratio,$symbol]);

            $summary=['action_id'=>$action,'symbol'=>$symbol,'ratio'=>$ratio,'price_before_cents'=>$price,'price_after_cents'=>$price*$ratio,'cancelled_orders'=>$cancelled,
                'accounts'=>count($changes),'cash_in_lieu_cents'=>$inLieu,'retired_shares'=>$retired,'quotes_rescaled'=>$quotes,
                'value_check'=>self::valueCheck($changes,$price,$ratio,$mm),'applied'=>$apply,
                'entries'=>array_map(fn($c)=>[$c['before']['long'],$c['long_after'],$c['before']['short'],$c['short_after'],$c['cash']],$changes)];
            // A rehearsal audits the changed state before rolling it back.
            if(!$apply)$summary['audit']=array_filter(IntegrityAudit::run($db));
            $apply?$db->commit():$db->rollBack();
            if($apply)GameService::publicChanged($db);
            return $summary;
        }catch(\Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
    }

    /** Market value + cash of every account before and after; only the maker's retired fraction may differ. */
    private static function valueCheck(array $changes,int $price,int $ratio,int $mm): array {
        $diff=[];
        foreach($changes as $mid=>$c){$b=$c['before'];
            $before=$b['long']*$price-$b['short']*$price+$b['proceeds']+$b['collateral'];
            $after=$c['long_after']*$price*$ratio-$c['short_after']*$price*$ratio+$c['proceeds_after']+$c['collateral_after']+$c['cash'];
            if($before!==$after&&$mid!==$mm)$diff[$mid]=$after-$before;}
        return $diff;
    }
}
