<?php
declare(strict_types=1);
namespace MarketSim;
final class HistoryIntervalError extends \RuntimeException {
    public string $tag='interval_too_fine';
    public int $status=422;
    public function __construct(public int $suggestedInterval){parent::__construct('資料間隔過密，請縮短範圍或加大間隔。');}
}
