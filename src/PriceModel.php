<?php
declare(strict_types=1);
namespace MarketSim;
use Random\Randomizer;
/**
 * Hidden fair value of one stock, updated every tick (price model v4).
 *
 *   fair = anchor x (1 + (trend + transient) / 10000)
 *
 * - anchor: the company's fundamental value. Only news moves it (a permanent share of each event's impact),
 *   plus a slow pull toward the company's long-run value.
 * - long run: moves with the same permanent share of news (so good or bad news is never undone by the pull) and
 *   grows GROWTH_BPS_PER_DAY a day, a little every tick, together with the anchor (see growth). Before 2026-12-04 it was a
 *   fixed number, which slowly erased every piece of news.
 * - transient: short-lived sentiment in basis points. It mean-reverts (half-life 3 minutes), takes the rest of
 *   each news impact (an overreaction that fades) and a small Gaussian shock every tick, part of it shared by the
 *   whole market. This gives visible intraday movement without the drift of the old random walk.
 * - trend: a slower sentiment wave in basis points (half-life TREND_HALF_LIFE_TICKS), so a day has a few
 *   multi-hour rises and falls instead of only minute-scale noise. It also mean-reverts, so it cannot drift away.
 * The result stays inside the day's limit band and moves at most RETURN_LIMIT_BPS per tick.
 */
final class PriceModel {
    /** Share of an event's per-tick impact that reaches the price at all (event_bps itself is unchanged). */
    public const NEWS_SCALE_PCT=30;
    /** Share of a news impact that changes the fundamental value; the rest is transient overreaction. */
    public const NEWS_PERMANENT_PCT=20;
    /** Transient sentiment half-life and its long-run standard deviation. */
    public const TRANSIENT_HALF_LIFE_TICKS=36;
    public const TRANSIENT_SD_BPS=20;
    /** Share of the transient shock variance that is common to all stocks (market factor). */
    public const MARKET_VARIANCE_PCT=30;
    /** Multi-hour trend: half-life, long-run standard deviation and market-factor share of its variance. */
    public const TREND_HALF_LIFE_TICKS=720;
    public const TREND_SD_BPS=50;
    public const TREND_MARKET_VARIANCE_PCT=40;
    /** Half-life of the pull from the fundamental value back to the long-run value. */
    public const LONG_RUN_HALF_LIFE_DAYS=5;
    /**
     * Expected growth of every company per market day (2026-12-08; before, 8% a year, invisible next to a daily spread
     * of about 1%). In simulation a week ends higher in 39 of 40 runs (about +6.6% on average); a single day can still fall.
     */
    public const GROWTH_BPS_PER_DAY=100;
    /** Factor applied to the anchor and the long-run value every tick. */
    public static function growth(): float {return (1+self::GROWTH_BPS_PER_DAY/10000)**(MarketRules::TICK_SECONDS/86400);}

    /**
     * Show mode (2026-12-08): for a class demo of 15 minutes, in which a stock normally moves about 1% from low to high.
     * An administrator turns it on for LIVELY_MINUTES (GameService::setLively). News comes every 20-45 seconds and moves
     * prices LIVELY_NEWS times as much, sentiment and trend shocks are larger, and the market grows LIVELY_GROWTH_PCT in
     * 15 minutes. Simulated over 15 minutes: range about 7%, index +4% on average, 7% of the stocks end lower.
     */
    public const LIVELY_MINUTES=20;
    public const LIVELY_NEWS=3;
    public const LIVELY_SHOCK=4;
    public const LIVELY_TREND=2;
    public const LIVELY_GROWTH_PCT=4;
    public static function livelyGrowth(): float {return (1+self::LIVELY_GROWTH_PCT/100)**(MarketRules::TICK_SECONDS/900);}

    public static function persistence(): float {return 2**(-1/self::TRANSIENT_HALF_LIFE_TICKS);}
    /** Per-tick shock size that gives TRANSIENT_SD_BPS in the stationary state. */
    public static function shockSd(): float {$p=self::persistence();return self::TRANSIENT_SD_BPS*sqrt(1-$p*$p);}
    public static function gaussian(Randomizer $random): float {
        $u=$random->getFloat(PHP_FLOAT_EPSILON,1.0);$v=$random->getFloat(0.0,1.0);
        return sqrt(-2*log($u))*cos(2*M_PI*$v);
    }
    public static function trendPersistence(): float {return 2**(-1/self::TREND_HALF_LIFE_TICKS);}
    /** Shocks for one tick: a market draw shared by every symbol and one idiosyncratic draw per symbol (in bps). */
    public static function shocks(Randomizer $random,array $symbols): array {
        return self::factorShocks($random,$symbols,self::shockSd(),self::MARKET_VARIANCE_PCT);
    }
    /** Trend shocks for one tick, sized so the trend's stationary spread is TREND_SD_BPS. */
    public static function trendShocks(Randomizer $random,array $symbols): array {
        $p=self::trendPersistence();return self::factorShocks($random,$symbols,self::TREND_SD_BPS*sqrt(1-$p*$p),self::TREND_MARKET_VARIANCE_PCT);
    }
    private static function factorShocks(Randomizer $random,array $symbols,float $sd,int $marketPct): array {
        $market=self::gaussian($random)*$sd*sqrt($marketPct/100);$idio=$sd*sqrt(1-$marketPct/100);
        $out=[];foreach($symbols as $s)$out[$s]=$market+self::gaussian($random)*$idio;return $out;
    }
    /**
     * @param array{anchor:float,transient:float,fair:int,trend?:float} $state previous tick
     * @param int $impactBps active news impact this tick (already capped)
     * @param float $shockBps transient shock this tick
     * @param array{low:int,high:int} $band today's limit band
     * @param float $trendShockBps trend shock this tick
     * @return array{anchor:float,transient:float,fair:int,trend:float,long_run:float} long_run: after this tick's news
     */
    public static function step(array $state,int $impactBps,float $shockBps,float $longRun,array $band,float $trendShockBps=0.0): array {
        $anchor=max(100.0,(float)$state['anchor']);$news=$impactBps*self::NEWS_SCALE_PCT/100;
        $longRun=max(100.0,$longRun*(1+$news*self::NEWS_PERMANENT_PCT/100/10000));
        $pull=log($longRun/$anchor)*(1-2**(-1/(self::LONG_RUN_HALF_LIFE_DAYS*86400/MarketRules::TICK_SECONDS)))*10000;
        // The anchor keeps sub-cent precision: the long-run pull is far below a cent per tick.
        $anchor=max(100.0,$anchor*(1+($news*self::NEWS_PERMANENT_PCT/100+$pull)/10000));
        $transient=self::persistence()*(float)$state['transient']+$news*(100-self::NEWS_PERMANENT_PCT)/100+$shockBps;
        $trend=self::trendPersistence()*(float)($state['trend']??0)+$trendShockBps;
        $target=(int)round($anchor*(1+($trend+$transient)/10000));
        $previous=(int)$state['fair'];
        $fair=max(MarketRules::priceAfter($previous,-MarketRules::RETURN_LIMIT_BPS),min(MarketRules::priceAfter($previous,MarketRules::RETURN_LIMIT_BPS),$target));
        $fair=max($band['low'],min($band['high'],$fair));
        // Keep the stored transient consistent with what was published when a cap bound the move.
        if($fair!==$target)$transient=($fair/$anchor-1)*10000-$trend;
        return ['anchor'=>$anchor,'transient'=>$transient,'fair'=>$fair,'trend'=>$trend,'long_run'=>$longRun];
    }
}
