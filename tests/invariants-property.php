<?php
declare(strict_types=1);
// Seeded property-based invariant test + fault-injection verification on market_sim_test.
// Exercises randomized 1x/2x/3x/5x longs, shorts, covers, sells, ticks, avatars, and manual rounds,
// asserting accounting invariants after EVERY step and proving the audit catches injected faults.
$config = require getenv('MARKET_DB_CONFIG');
if ($config['database'] !== 'market_sim_test') {
    throw new RuntimeException('Only market_sim_test is permitted.');
}
require __DIR__ . '/game.php';

use MarketSim\{Avatars, GameError, IntegrityAudit, Leverage, Rounds};
use Random\Engine\Mt19937;
use Random\Randomizer;

$lastSlot = $db->query('SELECT MAX(slot_at) FROM market_batches WHERE competition_id = 1')->fetchColumn();
$now = (new DateTimeImmutable($lastSlot . ' UTC'))->modify('+5 seconds');
$db->prepare("UPDATE competitions SET status='active', ends_at=NULL, lively_until=NULL, last_tick_at=?, next_tick_at=?, next_event_at='2026-11-18 00:00:00' WHERE id=1")
   ->execute([$lastSlot, $now->format('Y-m-d H:i:s')]);
$wall = utcNow();
$rng = new Randomizer(new Mt19937(20261208));

$game->tick($now);

$players = [];
for ($i = 1; $i <= 5; $i++) {
    $players[] = $game->quickStart("prop_{$i}_" . random_int(100, 999), $now)['id'];
}
$db->exec("UPDATE users SET role = 'admin' WHERE id = " . $players[0]);
$game->setRound($players[0], 0, $now, $wall);

$av = new Avatars($db);
$presets = array_keys(Avatars::PRESETS);
$symbols = array_column($game->snapshot(null, $now, true)['companies'], 'symbol');
$jpg = file_get_contents(dirname(__DIR__) . '/public/avatars/presets/classic.jpg');

$filledOps = 0;
$shortOps = 0;
$levOps = 0;

for ($step = 0; $step < 45; $step++) {
    if ($step % 9 === 0 && $step > 0) {
        $now = $now->modify('+5 seconds');
        $game->tick($now);
    }

    $uid = $players[$rng->getInt(0, count($players) - 1)];
    $sym = $symbols[$rng->getInt(0, count($symbols) - 1)];

    // Randomly switch avatars to verify preset/upload transitions never violate invariants.
    if ($step % 11 === 0) {
        $av->setPreset($uid, $presets[$rng->getInt(0, count($presets) - 1)]);
    } elseif ($step % 13 === 0) {
        $av->saveUpload($uid, $jpg, $wall);
    }

    $snap = $game->snapshot($uid, $now, true);
    $port = $snap['portfolio'];
    $co = array_values(array_filter($snap['companies'], fn($c) => $c['symbol'] === $sym))[0];
    $long = array_values(array_filter($port['positions'], fn($p) => $p['symbol'] === $sym))[0] ?? null;
    $short = array_values(array_filter($port['short_positions'], fn($s) => $s['symbol'] === $sym))[0] ?? null;

    $roll = $rng->getInt(1, 100);
    $side = $roll <= 38 ? 'buy' : ($roll <= 62 ? 'short' : ($roll <= 82 && $long ? 'sell' : ($short ? 'cover' : 'buy')));
    $lev = in_array($side, ['buy', 'short'], true) ? Leverage::LEVELS[$rng->getInt(0, 3)] : 1;

    if ($side === 'sell' && $long) {
        $qty = $rng->getInt(1, max(1, $long['quantity']));
    } elseif ($side === 'cover' && $short) {
        $qty = $rng->getInt(1, max(1, $short['quantity']));
    } else {
        $budget = $rng->getInt(200000, 1500000);
        $price = max(100, $side === 'buy' ? ($co['best_ask_cents'] ?: $co['price_cents']) : ($co['best_bid_cents'] ?: $co['price_cents']));
        $qty = max(1, min(500, intdiv($budget * $lev, $price)));
    }

    try {
        $res = $game->order($uid, [
            'symbol'          => $sym,
            'side'            => $side,
            'quantity'        => $qty,
            'order_type'      => 'market',
            'time_in_force'   => 'IOC',
            'leverage'        => $lev,
            'idempotency_key' => "prop-step-{$step}-{$uid}",
        ], $now);
        if (($res['filled_quantity'] ?? 0) > 0) {
            $filledOps++;
            if ($side === 'short') {
                $shortOps++;
            }
            if ($lev > 1) {
                $levOps++;
            }
        }
    } catch (GameError $e) {
        ok(in_array($e->tag, ['insufficient_cash', 'insufficient_shares', 'insufficient_short_shares', 'no_liquidity', 'insufficient_margin'], true), 'expected domain rejection: ' . $e->tag);
    }

    // Core accounting invariants must hold for this player after EVERY single step.
    $after = $game->snapshot($uid, $now, true)['portfolio'];
    $expectedEquity = $after['cash_cents'] + $after['holdings_value_cents'] - $after['margin_loan_cents']
                    + $after['short_collateral_cents'] - $after['short_liability_cents'];
    ok($after['equity_cents'] === $expectedEquity, "step $step: equity formula holds");
    ok($after['cash_cents'] >= 0 && $after['margin_loan_cents'] >= 0, "step $step: non-negative cash and loan");
    ok($after['reserved_cash_cents'] <= $after['cash_cents'], "step $step: reservations within cash");

    $viewEq = (int)$db->query("SELECT equity_cents FROM v_account_equity WHERE user_id = $uid")->fetchColumn();
    ok($viewEq === $after['equity_cents'], "step $step: v_account_equity matches snapshot");
}

// Guard against vacuous pass: ensure we actually executed diverse filled trades!
ok($filledOps >= 15 && $shortOps >= 3 && $levOps >= 8, "non-vacuous coverage: filled=$filledOps short=$shortOps lev=$levOps");

// End manual round and settle
$game->setRound($players[0], null, $now, $wall->modify('+1 minute'));
ok((new Rounds($db))->settle($wall->modify('+1 minute')), 'manual round settles cleanly');

// Every single IntegrityAudit check must report 0 violations.
$audit = IntegrityAudit::run($db);
ok(array_sum($audit) === 0, 'all ' . count($audit) . ' IntegrityAudit checks = 0: ' . json_encode($audit));

// Fault-injection proof: deliberately inject an orphan margin loan inside a rolled-back transaction
// and prove IntegrityAudit catches it immediately (non-vacuous audit test!).
$db->beginTransaction();
try {
    $mId = (int)$db->query('SELECT id FROM memberships WHERE user_id = ' . $players[0])->fetchColumn();
    $db->exec("INSERT INTO positions(membership_id, symbol, quantity, cost_basis_cents, loan_cents)
               VALUES ($mId, '{$symbols[0]}', 0, 0, 500)
               ON DUPLICATE KEY UPDATE quantity = 0, loan_cents = 500");
    $faultAudit = IntegrityAudit::run($db);
    ok(($faultAudit['no_orphan_margin_loan'] ?? 0) >= 1, 'fault injection: orphan margin loan caught by IntegrityAudit');
} finally {
    $db->rollBack();
}

echo "PASS: property-based invariants ($filledOps fills, $shortOps shorts, $levOps leveraged), fault injection & " . count($audit) . " DB audits\n";
