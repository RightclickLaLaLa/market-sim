<?php
declare(strict_types=1);

$root = dirname(__DIR__);
if (!is_file($root . '/src/TemplateEventProvider.php')) {
    fwrite(STDERR, "FAIL: event generator is not implemented\n");
    exit(1);
}
require $root . '/src/bootstrap.php';

use MarketSim\TemplateEventProvider;
use Random\Randomizer;
use Random\Engine\Mt19937;

$checks = 0;
function check(bool $condition, string $name): void {
    global $checks;
    if (!$condition) { throw new RuntimeException('FAIL: ' . $name); }
    $checks++;
}
function rejects(callable $operation, string $name): void {
    try { $operation(); } catch (InvalidArgumentException $e) { check(true, $name); return; }
    check(false, $name);
}
$market = require $root . '/config/market.php';
$make = fn(int $seed) => new TemplateEventProvider($market, new Randomizer(new Mt19937($seed)));
$a = $make(1234); $b = $make(1234);
$now = new DateTimeImmutable('2026-11-17T10:00:00+00:00');
for ($i = 0; $i < 50; $i++) {
    check($a->generate($now) === $b->generate($now), 'seeded sequence reproducible');
}
$provider = $make(32);
$ids = [];
foreach (['market', 'sector', 'company'] as $scope) {
    foreach (['positive', 'negative', 'neutral'] as $sentiment) {
        for ($i = 0; $i < 80; $i++) {
            $event = $provider->generate($now, $scope, $sentiment);
            check($event['scope'] === $scope && $event['sentiment'] === $sentiment, 'filter respected');
            check(!isset($ids[$event['id']]), 'unique event ID'); $ids[$event['id']] = true;
            check((bool)preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $event['id']), 'UUID v4 shape');
            check($event['duration_ticks'] >= 3 && $event['duration_ticks'] <= 8, 'duration bounded');
            check((new DateTimeImmutable($event['expires_at']))->getTimestamp() - $now->getTimestamp() === $event['duration_ticks'] * MarketSim\MarketRules::TICK_SECONDS, 'expiry matches duration');
            $bps = $event['impact_bps'];
            check(abs($bps) <= 100, 'effect bounded');
            check(match ($sentiment) { 'positive' => $bps > 0, 'negative' => $bps < 0, 'neutral' => $bps === 0 }, 'polarity consistent');
            check($event['source'] === 'template' && $event['rule_version'] === 4, 'traceable source');
            $targets = $event['direct_symbols'];
            check(count($targets) === match ($scope) { 'market' => 10, 'sector' => 2, 'company' => 1 }, 'direct target count');
            check(count($event['affected_symbols'])===count($targets)+($scope==='company'&&$sentiment!=='neutral'?1:0),'competitor included once');
            foreach ($targets as $symbol) {
                $company = $market['companies'][$symbol];
                check($scope !== 'sector' || $company['sector'] === $event['target_id'], 'sector targets match');
                check($scope !== 'company' || $symbol === $event['target_id'], 'company target matches');
            }
            check(!str_contains($event['title'], '{'), 'no unresolved template');
        }
    }
}
rejects(fn() => $provider->generate($now, 'invalid'), 'invalid scope');
rejects(fn() => $provider->generate($now, null, 'invalid'), 'invalid sentiment');
echo "PASS: $checks checks (seeded generation, targets, effects)\n";
