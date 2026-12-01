<?php
declare(strict_types=1);
namespace MarketSim;
final class GameError extends \RuntimeException {
    public function __construct(string $message, public string $tag, public int $status = 422) { parent::__construct($message); }
}
