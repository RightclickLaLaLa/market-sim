<?php
declare(strict_types=1);
namespace MarketSim;

interface EventProvider {
    public function generate(\DateTimeImmutable $now, ?string $scope = null, ?string $sentiment = null): array;
}
