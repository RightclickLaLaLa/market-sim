<?php
declare(strict_types=1);
namespace MarketSim;
final class HistoryIntervalError extends \RuntimeException {
    public string $tag='interval_too_fine';
    public int $status=422;
    public function __construct(public int $suggestedInterval){parent::__construct('間隔太密了，縮短時間範圍，或把間隔加大。');}
}
