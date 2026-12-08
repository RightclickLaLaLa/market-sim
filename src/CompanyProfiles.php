<?php
declare(strict_types=1);
namespace MarketSim;

use PDO;

/**
 * Per-company size and character (2026-12-04, following the per-stock liquidity and volatility in Tim's project).
 * - shares_outstanding: fictional issued shares. Market cap = shares x price. It weights the TIDE index and sets how
 *   deep the market maker quotes, so a big company needs much more money to move than a small one.
 * - volatility_pct: scales the stock's sentiment and trend noise (100 = average).
 * config/market.php is the source of truth: ensureColumns() runs with the schema migrations (DDL), sync() copies the
 * values inside MarketCatalog::sync on every setup.
 */
final class CompanyProfiles {
    /** Symbol of the market-cap weighted index shown next to the stocks. */
    public const INDEX_SYMBOL='TIDE';
    public const INDEX_NAME='潮汐指數';
    /** The index is 1000 when every stock is at its initial price. */
    public const INDEX_BASE=1000;
    /** Market maker depth = average depth x sqrt(market cap / average market cap), kept within these bounds (percent). */
    public const DEPTH_MIN_PCT=40;
    public const DEPTH_MAX_PCT=250;

    public static function ensureColumns(PDO $db): void {
        $has=fn(string $c)=>(bool)$db->query("SHOW COLUMNS FROM companies LIKE '$c'")->fetch();
        if(!$has('shares_outstanding'))$db->exec("ALTER TABLE companies ADD COLUMN shares_outstanding BIGINT UNSIGNED NULL COMMENT 'fictional issued shares; market cap = shares x price'");
        if(!$has('volatility_pct'))$db->exec("ALTER TABLE companies ADD COLUMN volatility_pct SMALLINT UNSIGNED NULL COMMENT 'noise multiplier in percent, 100 = average'");
    }
    public static function sync(PDO $db,array $market): void {
        $update=$db->prepare('UPDATE companies SET shares_outstanding=?,volatility_pct=? WHERE symbol=?');
        // config/market.php gives the shares as first issued; a reverse split since then divides them (CorporateActions).
        $ratios=CorporateActions::cumulativeRatios($db);
        foreach($market['companies'] as $symbol=>$c)$update->execute([intdiv((int)($c['shares']??100000000),$ratios[$symbol]??1),(int)($c['volatility_pct']??100),$symbol]);
    }

    /** @return array<string,array{shares:int,volatility_pct:int,initial_price_cents:int}> */
    public static function all(PDO $db): array {
        $out=[];
        foreach($db->query('SELECT symbol, shares_outstanding, volatility_pct, initial_price_cents FROM companies ORDER BY symbol')->fetchAll(PDO::FETCH_ASSOC) as $c)
            $out[$c['symbol']]=['shares'=>(int)($c['shares_outstanding']??100000000)?:100000000,'volatility_pct'=>(int)($c['volatility_pct']??100)?:100,'initial_price_cents'=>(int)$c['initial_price_cents']];
        return $out;
    }

    /** Market maker depth per symbol in percent of the default, from current market caps. */
    public static function depthPct(array $profiles,array $prices): array {
        $caps=[];foreach($prices as $s=>$p)$caps[$s]=($profiles[$s]['shares']??100000000)*max(1,(int)$p);
        $avg=$caps?array_sum($caps)/count($caps):1;$out=[];
        foreach($caps as $s=>$cap)$out[$s]=(int)max(self::DEPTH_MIN_PCT,min(self::DEPTH_MAX_PCT,round(100*sqrt($cap/$avg))));
        return $out;
    }

    /** Index value in hundredths (same scale as price cents) for the given prices. */
    public static function indexCents(array $profiles,array $prices): int {
        $value=0;$base=0;
        foreach($profiles as $s=>$p){if(!isset($prices[$s]))continue;$value+=$p['shares']*(int)$prices[$s];$base+=$p['shares']*$p['initial_price_cents'];}
        return $base>0?(int)round(self::INDEX_BASE*100*$value/$base):0;
    }

    /** Index weight of each company in basis points at the given prices. */
    public static function weightsBps(array $profiles,array $prices): array {
        $caps=[];foreach($profiles as $s=>$p)if(isset($prices[$s]))$caps[$s]=$p['shares']*(int)$prices[$s];
        $total=array_sum($caps)?:1;return array_map(fn($c)=>(int)round($c*10000/$total),$caps);
    }

    public static function volatilityLabel(int $pct): string {return $pct>=125?'高':($pct<=85?'低':'中');}
}
