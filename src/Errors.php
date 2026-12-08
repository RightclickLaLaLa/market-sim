<?php
declare(strict_types=1);
namespace MarketSim;

/** Domain error translated to an HTTP JSON response. */
final class GameError extends \RuntimeException {
    public function __construct(string $message, public string $tag, public int $status = 422) {
        parent::__construct($message);
    }
}

/** Signals the matcher which resting instruction to cancel when one side cannot settle. */
final class FillRejected extends \RuntimeException {
    public function __construct(public int $instructionId, public GameError $error) {
        parent::__construct($error->getMessage());
    }
}

/** Raised when a history query exceeds 1200 buckets, suggesting a coarser interval. */
final class HistoryIntervalError extends \RuntimeException {
    public string $tag = 'interval_too_fine';
    public int $status = 422;
    public function __construct(public int $suggestedInterval) {
        parent::__construct('資料間隔過密，請縮短範圍或加大間隔。');
    }
}

interface EventProvider {
    public function generate(\DateTimeImmutable $now, ?string $scope = null, ?string $sentiment = null): array;
}
