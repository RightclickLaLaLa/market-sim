<?php
declare(strict_types=1);

require __DIR__ . '/common.php';

use MarketSim\TemplateEventProvider;
use Random\Randomizer;
use Random\Engine\Mt19937;

function rejects(callable $operation, string $name): void {
    try { $operation(); } catch (InvalidArgumentException $e) { ok(true, $name); return; }
    ok(false, $name);
}
$market = marketConfig();
$make = fn(int $seed) => new TemplateEventProvider($market, new Randomizer(new Mt19937($seed)));
$a = $make(1234); $b = $make(1234);
$now = new DateTimeImmutable('2026-11-17T10:00:00+00:00');
for ($i = 0; $i < 50; $i++) {
    ok($a->generate($now) === $b->generate($now), 'seeded sequence reproducible');
}
$provider = $make(32);
$ids = [];
foreach (['market', 'sector', 'company'] as $scope) {
    foreach (['positive', 'negative', 'neutral'] as $sentiment) {
        for ($i = 0; $i < 80; $i++) {
            $event = $provider->generate($now, $scope, $sentiment);
            ok($event['scope'] === $scope && $event['sentiment'] === $sentiment, 'filter respected');
            ok(!isset($ids[$event['id']]), 'unique event ID'); $ids[$event['id']] = true;
            ok((bool)preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $event['id']), 'UUID v4 shape');
            ok($event['duration_ticks'] >= 3 && $event['duration_ticks'] <= 8, 'duration bounded');
            ok((new DateTimeImmutable($event['expires_at']))->getTimestamp() - $now->getTimestamp() === $event['duration_ticks'] * MarketSim\MarketRules::TICK_SECONDS, 'expiry matches duration');
            $bps = $event['impact_bps'];
            ok(abs($bps) <= 100, 'effect bounded');
            ok(match ($sentiment) { 'positive' => $bps > 0, 'negative' => $bps < 0, 'neutral' => $bps === 0 }, 'polarity consistent');
            ok($event['source'] === 'template' && $event['rule_version'] === 4, 'traceable source');
            $targets = $event['direct_symbols'];
            ok(count($targets) === match ($scope) { 'market' => 10, 'sector' => $event['target_id'] === 'finance' ? 1 : 2, 'company' => 1 }, 'direct target count');
            ok(count($event['affected_symbols'])===count($targets),'no rival spillover when rivals disabled');
            foreach ($targets as $symbol) {
                $company = $market['companies'][$symbol];
                ok($scope !== 'sector' || $company['sector'] === $event['target_id'], 'sector targets match');
                ok($scope !== 'company' || $symbol === $event['target_id'], 'company target matches');
            }
            ok(!str_contains($event['title'], '{'), 'no unresolved template');
        }
    }
}
rejects(fn() => $provider->generate($now, 'invalid'), 'invalid scope');
rejects(fn() => $provider->generate($now, null, 'invalid'), 'invalid sentiment');
echo "PASS: $checks checks (seeded generation, targets, effects)\n";
