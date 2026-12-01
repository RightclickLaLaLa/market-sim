<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$options = getopt('', ['seed:', 'scope:', 'sentiment:', 'count:']);
try {
    $count = filter_var($options['count'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
    if ($count === false) { throw new InvalidArgumentException('--count must be 1..100'); }
    $seed = isset($options['seed']) ? filter_var($options['seed'], FILTER_VALIDATE_INT) : null;
    if ($seed === false) { throw new InvalidArgumentException('--seed must be an integer'); }
    $random = $seed === null ? new Random\Randomizer() : new Random\Randomizer(new Random\Engine\Mt19937($seed));
    $provider = new MarketSim\TemplateEventProvider(require dirname(__DIR__) . '/config/market.php', $random);
    $events = []; $now = utcNow();
    for ($i = 0; $i < $count; $i++) { $events[] = $provider->generate($now, $options['scope'] ?? null, $options['sentiment'] ?? null); }
    echo json_encode($events, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
} catch (Throwable $error) { fwrite(STDERR, $error->getMessage() . "\n"); exit(1); }
