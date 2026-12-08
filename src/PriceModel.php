<?php
declare(strict_types=1);
namespace MarketSim;

use Random\Randomizer;

/**
 * 股價模型：每 5 秒算一次每檔股票的「合理價」，機器人再依它交易，畫面上的價格是最後成交價。
 *
 *   合理價 = 基本面 ×（1 + 趨勢 + 情緒）
 *
 * 基本面（anchor）：新聞的 20% 會永久改變它，並慢慢靠向長期價值；長期價值每天成長 1%。
 * 情緒（transient）：新聞的另外 80% 是過度反應，3 分鐘消退一半，再加上每次的隨機波動。
 * 趨勢（trend）：比較慢的漲跌波段，1 小時消退一半。
 * 部分隨機波動是全市場共用的，所以股票會一起漲跌。
 */
final class PriceModel {
    public const NEWS_SCALE_PCT = 200;            // 新聞一次性衝擊倍率（低 0.2–0.5%、中 0.5–1.2%、高 1.2–2.0%）
    public const NEWS_PERMANENT_PCT = 25;
    public const TRANSIENT_HALF_LIFE_TICKS = 36;  // 情緒 3 分鐘消退一半
    public const TRANSIENT_SD_BPS = 65;           // 短期情緒波動（兼顧牛皮股與愛動股的層次）
    public const MARKET_VARIANCE_PCT = 25;        // 情緒波動中全市場共用的基準比例
    public const TREND_HALF_LIFE_TICKS = 120;     // 趨勢波段 10 分鐘消退一半
    public const TREND_SD_BPS = 140;              // 中期波段震幅（避免全市場動輒單邊急殺）
    public const TREND_MARKET_VARIANCE_PCT = 28;
    public const LONG_RUN_HALF_LIFE_MINUTES = 60; // 基本面錨點 60 分鐘拉回一半（短局也有感）
    public const GROWTH_BPS_PER_DAY = 0;          // 長期期望值中性，買多放空公平

    // 展示模式：基礎波動已經調強，展示模式只做溫和加碼（避免開局重複翻倍爆走）。
    public const LIVELY_MINUTES = 20;
    public const LIVELY_NEWS = 1.3;
    public const LIVELY_SHOCK = 1.25;
    public const LIVELY_TREND = 1.25;
    public const LIVELY_GROWTH_PCT = 0;

    public static function growth(): float { return (1 + self::GROWTH_BPS_PER_DAY / 10000) ** (MarketRules::TICK_SECONDS / 86400); }
    public static function livelyGrowth(): float { return (1 + self::LIVELY_GROWTH_PCT / 100) ** (MarketRules::TICK_SECONDS / 900); }

    /** 每次的情緒波動（每檔一個數字；$betas 可調整各股跟大盤的連動程度，100 為基準）。 */
    public static function shocks(Randomizer $random, array $symbols, array $betas = []): array {
        return self::draw($random, $symbols, self::TRANSIENT_SD_BPS, self::TRANSIENT_HALF_LIFE_TICKS, self::MARKET_VARIANCE_PCT, $betas);
    }
    /** 每次的趨勢波動。 */
    public static function trendShocks(Randomizer $random, array $symbols, array $betas = []): array {
        return self::draw($random, $symbols, self::TREND_SD_BPS, self::TREND_HALF_LIFE_TICKS, self::TREND_MARKET_VARIANCE_PCT, $betas);
    }

    /** 算出下一個狀態。$impact 是這一刻的新聞影響，$band 是今天的漲跌停。 */
    public static function step(array $state, int $impact, float $shock, float $longRun, array $band, float $trendShock = 0.0): array {
        $news = $impact * self::NEWS_SCALE_PCT / 100;
        $permanent = $news * self::NEWS_PERMANENT_PCT / 100;
        $anchor = max(100.0, (float)$state['anchor']);
        $longRun = max(100.0, $longRun * (1 + $permanent / 10000));
        $pull = log($longRun / $anchor) * (1 - self::keep(self::LONG_RUN_HALF_LIFE_MINUTES * 60 / MarketRules::TICK_SECONDS)) * 10000;
        $anchor = max(100.0, $anchor * (1 + ($permanent + $pull) / 10000));
        $transient = self::keep(self::TRANSIENT_HALF_LIFE_TICKS) * $state['transient'] + $news - $permanent + $shock;
        $trend = self::keep(self::TREND_HALF_LIFE_TICKS) * ($state['trend'] ?? 0) + $trendShock;

        $target = (int)round($anchor * (1 + ($trend + $transient) / 10000));
        $fair = max(MarketRules::priceAfter($state['fair'], -MarketRules::RETURN_LIMIT_BPS), min(MarketRules::priceAfter($state['fair'], MarketRules::RETURN_LIMIT_BPS), $target));
        $fair = max($band['low'], min($band['high'], $fair));
        if ($fair !== $target) $transient = ($fair / $anchor - 1) * 10000 - $trend; // 被限制住時，情緒要對得上實際價格
        return ['anchor' => $anchor, 'transient' => $transient, 'fair' => $fair, 'trend' => $trend, 'long_run' => $longRun];
    }

    /** 每一步保留多少，才會在 $halfLife 步後剩一半。 */
    private static function keep(float $halfLife): float { return 2 ** (-1 / $halfLife); }

    private static function draw(Randomizer $random, array $symbols, float $sd, float $halfLife, int $marketPct, array $betas = []): array {
        $sd *= sqrt(1 - self::keep($halfLife) ** 2);
        $normal = fn() => sqrt(-2 * log($random->getFloat(PHP_FLOAT_EPSILON, 1.0))) * cos(2 * M_PI * $random->getFloat(0.0, 1.0));
        $market = $normal() * $sd * sqrt($marketPct / 100);
        $baseIdio = $sd * sqrt(1 - $marketPct / 100);
        $out = [];
        foreach ($symbols as $symbol) {
            $beta = ($betas[$symbol] ?? 100) / 100;
            $out[$symbol] = $market * $beta + $normal() * $baseIdio;
        }
        return $out;
    }
}
