"""Real, separate MySQL connections race reservations, shorts, duplicate delivery and cancel-versus-match on the order book."""
import concurrent.futures
import json
import os
from pathlib import Path
import subprocess
import sys

root = Path(__file__).resolve().parents[1]
php = str(Path(sys.argv[1]).resolve())
env = dict(os.environ, MARKET_DB_CONFIG=str(root / 'storage/db.test.php'))
prefix = """require $argv[1]; require dirname($argv[1]).'/../tests/book-fixture.php'; $cfg=require getenv('MARKET_DB_CONFIG');
if(!str_ends_with($cfg['database'],'_test'))exit(1); $db=gameDb();$g=gameService($db);
"""


def fee(amount):
    return (amount * 399 + 999_999) // 1_000_000


def run(code, payload=None):
    result = subprocess.run(
        [php, '-r', prefix + code, str(root / 'src/game-bootstrap.php')],
        input=json.dumps(payload), text=True, capture_output=True, env=env, check=True)
    return json.loads(result.stdout)


def fresh_user(depth=100000):
    """New player; the house maker quotes bid=ask=reference (moved down onto the tick grid) on one symbol, deep enough for every test."""
    return run(f"$depth={int(depth)};"+"""$db->exec("UPDATE competitions SET status='active',starts_at=UTC_TIMESTAMP()-INTERVAL 1 HOUR,
    ends_at=NULL,last_tick_at=UTC_TIMESTAMP(),next_tick_at=UTC_TIMESTAMP()+INTERVAL 5 SECOND WHERE id=1");
    MarketSim\\MarketBots::ensure($db);
    $name='orders_race_'.bin2hex(random_bytes(6));$u=$g->register($name,$name,'race-password-123');
    $c=$g->snapshot($u['id'],utcNow())['companies'][0];$p=MarketSim\\MarketRules::floorTick($c['reference_cents']);bookAt($db,$c['symbol'],$p,$p,utcNow(),$depth);
    echo json_encode(['uid'=>$u['id'],'ref'=>$p,'quote'=>$c['price_cents'],'low'=>$c['limit_down_cents'],'high'=>$c['limit_up_cents'],'symbol'=>$c['symbol'],'tick'=>MarketSim\\MarketRules::tick($p)]);""")


def request(user, order):
    return run("""$data=json_decode(stream_get_contents(STDIN),true);
    try{$r=isset($data['cancel'])?$g->cancelOrder($data['uid'],$data['cancel'],utcNow()):$g->order($data['uid'],$data['order'],utcNow());
    echo json_encode(['ok'=>true,'result'=>$r]);}
    catch(MarketSim\\GameError $e){echo json_encode(['ok'=>false,'code'=>$e->tag]);}""",
               {'uid': user['uid'], **order})


def simultaneous(user, actions):
    with concurrent.futures.ThreadPoolExecutor(max_workers=len(actions)) as pool:
        return list(pool.map(lambda action: request(user, action), actions))


def state(user):
    return run(f"echo json_encode($g->snapshot({user['uid']},utcNow()));")


# Two resting buys that each need 60% of the cash: exactly one reserves, the other is refused.
user = fresh_user()
limit = user['low']
qty = 6_000_000 // limit
reserve = qty * limit + fee(qty * limit)
base = dict(symbol=user['symbol'], side='buy', quantity=qty, order_type='limit', limit_price_cents=limit)
results = simultaneous(user, [{'order': dict(base, idempotency_key=f'reserved-buy-{i:04}')} for i in range(2)])
assert sum(row['ok'] for row in results) == 1, results
assert any(row.get('code') == 'insufficient_cash' for row in results), results
instruction = next(row['result']['instruction_id'] for row in results if row['ok'])
snapshot = state(user)
assert snapshot['portfolio']['reserved_cash_cents'] == reserve, snapshot['portfolio']
assert snapshot['portfolio']['available_cash_cents'] == 10_000_000 - reserve
assert snapshot['portfolio']['equity_cents'] == 10_000_000
results = simultaneous(user, [{'cancel': instruction}] * 4)
assert all(row['ok'] for row in results), results
assert state(user)['portfolio']['available_cash_cents'] == 10_000_000

# Two shorts that each need 60% of the cash as collateral: one fills; two full covers: one fills.
user = fresh_user()
p = user['ref']
qty = max(1, 6_000_000 // p)
base = dict(symbol=user['symbol'], side='short', quantity=qty)
results = simultaneous(user, [{'order': dict(base, idempotency_key=f'concurrent-short-{i:04}')} for i in range(2)])
assert sum(row['ok'] for row in results) == 1, results
assert any(row.get('code') == 'insufficient_cash' for row in results), results
snapshot = state(user)
assert snapshot['portfolio']['short_collateral_cents'] == 2 * qty * p
assert snapshot['portfolio']['equity_cents'] == 10_000_000 - fee(qty * p) + qty * (p - user['quote'])
cover = dict(base, side='cover')
results = simultaneous(user, [{'order': dict(cover, idempotency_key=f'concurrent-cover-{i:04}')} for i in range(2)])
assert sum(row['ok'] for row in results) == 1, results
assert state(user)['portfolio']['short_collateral_cents'] == 0
assert state(user)['portfolio']['available_cash_cents'] == 10_000_000 - 2 * fee(qty * p)

duplicate = dict(base, quantity=1, idempotency_key='duplicate-short-0001')
results = simultaneous(user, [{'order': duplicate}] * 4)
assert all(row['ok'] for row in results), results
assert len({row['result']['id'] for row in results}) == 1, results
assert state(user)['portfolio']['short_positions'][0]['quantity'] == 1

# A crossing requote and the owner's cancel compete for the same market lock on separate connections.
user = fresh_user()
# Prices sit on the TWSE tick grid; the reference is on it, so whole ticks below it are too.
tick = user['tick']
limit = user['ref'] - tick
run("""$d=json_decode(stream_get_contents(STDIN),true);bookAt($db,$d['symbol'],$d['bid'],null,utcNow());echo 1;""",
    {'symbol': user['symbol'], 'bid': limit - 2 * tick})
pending = request(user, {'order': dict(symbol=user['symbol'], side='buy', quantity=1, order_type='limit',
                                       limit_price_cents=limit, idempotency_key='match-cancel-race')})
assert pending['ok'] and pending['result']['status'] == 'pending', pending
instruction = pending['result']['instruction_id']


def cross():
    return run("""$d=json_decode(stream_get_contents(STDIN),true);bookAt($db,$d['symbol'],$d['bid'],$d['ask'],utcNow());echo json_encode(['ok'=>true]);""",
               {'symbol': user['symbol'], 'bid': limit - 2 * tick, 'ask': limit - tick})


with concurrent.futures.ThreadPoolExecutor(max_workers=2) as pool:
    matching = pool.submit(cross)
    cancelling = pool.submit(request, user, {'cancel': instruction})
    assert matching.result()['ok'] and cancelling.result()['ok']
snapshot = state(user)
status = next(item['status'] for item in snapshot['instructions'] if item['id'] == instruction)
assert status in ['filled', 'cancelled'], snapshot
assert snapshot['portfolio']['reserved_cash_cents'] == 0
assert len(snapshot['orders']) == (1 if status == 'filled' else 0)
# A fill happens at the resting bid (the maker price), never at the better incoming ask.
assert snapshot['portfolio']['cash_cents'] == 10_000_000 - ((limit + fee(limit)) if status == 'filled' else 0)
assert run("echo json_encode(auditClean($db));"), 'integrity audit'
# Market ROD (only the remainder reserved at limit-up): simultaneous orders that each need 60% of the cash, and
# simultaneous "max" orders, on a shallow book. Exactly one is accepted; the reservation stays inside the cash.
for label, share in (('sixty', 0.6), ('max', 1.0)):
    user = fresh_user(depth=20)
    p, hi = user['ref'], user['high']
    depth = run(f"echo (int)$db->query(\"SELECT COALESCE(SUM(quantity-filled_quantity),0) FROM trade_instructions WHERE symbol='{user['symbol']}' AND status='pending' AND side IN ('sell','short')\")->fetchColumn();")

    def rod_need(q):
        filled = min(q, depth)
        rest = q - filled
        return filled * p + fee(filled * p) + rest * hi + fee(rest * hi)
    q = 1
    while rod_need(q + 1) <= 10_000_000 * share:
        q += 1
    assert depth > 0 and q > depth and rod_need(q) > 5_000_000, (depth, q)
    base = dict(symbol=user['symbol'], side='buy', quantity=q, time_in_force='ROD')
    results = simultaneous(user, [{'order': dict(base, idempotency_key=f'rod-{label}-{i:04}')} for i in range(4)])
    assert sum(row['ok'] for row in results) == 1, results
    assert all(row['ok'] or row.get('code') == 'insufficient_cash' for row in results), results
    snapshot = state(user)
    rest = q - depth
    assert snapshot['portfolio']['reserved_cash_cents'] == rest * hi + fee(rest * hi), snapshot['portfolio']
    assert snapshot['portfolio']['cash_cents'] == 10_000_000 - depth * p - fee(depth * p), snapshot['portfolio']
    assert snapshot['portfolio']['available_cash_cents'] >= 0, snapshot['portfolio']
    assert run("echo json_encode(auditClean($db));"), 'integrity audit'
    # Withdraw the resting remainder; it has priority over limit asks and would take the next round's book.
    resting = next(row['result']['instruction_id'] for row in results if row['ok'])
    assert request(user, {'cancel': resting})['ok']
    assert state(user)['portfolio']['reserved_cash_cents'] == 0
print(f'PASS: concurrent reservations, repeated cancel, short funding, cover, duplicate delivery, cancel-versus-match ({status}), market ROD 60% and max races')
