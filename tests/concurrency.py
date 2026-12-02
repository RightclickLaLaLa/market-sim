"""Independent MySQL connections: overspend, oversell and duplicate delivery."""
import concurrent.futures
import json
import os
from pathlib import Path
import subprocess
import sys

root = Path(__file__).resolve().parents[1]
php = str(Path(sys.argv[1]).resolve())
env = dict(os.environ, MARKET_DB_CONFIG=str(root / 'storage/db.test.php'))
def run(code):
    return json.loads(subprocess.check_output([php, '-r', code, str(root / 'src/game-bootstrap.php')], env=env))
setup = '''require $argv[1]; $c=require getenv('MARKET_DB_CONFIG'); if(!str_ends_with($c['database'],'_test'))exit(1);
$db=gameDb();$db->exec("UPDATE competitions SET status='active',starts_at=UTC_TIMESTAMP()-INTERVAL 1 MINUTE,ends_at=UTC_TIMESTAMP()+INTERVAL 1 HOUR,last_tick_at=UTC_TIMESTAMP(),next_tick_at=UTC_TIMESTAMP()+INTERVAL 30 SECOND WHERE id=1");
require dirname($argv[1]).'/../tests/book-fixture.php';MarketSim\\MarketBots::ensure($db);
$g=gameService($db);$u=$g->register('並行測試','race_'.bin2hex(random_bytes(5)),'test-password');$g->join($u['id'],utcNow());$s=$g->snapshot($u['id'],utcNow());
$p=$s['companies'][0]['reference_cents'];bookAt($db,'NOVA',$p,$p,utcNow(),100000);echo json_encode(['uid'=>$u['id'],'price'=>$p]);'''
data = run(setup)
def place(order):
    p = subprocess.run([php, str(root / 'tests/process-order.php')], input=json.dumps({'user_id': data['uid'], 'order': order}), text=True, capture_output=True, env=env, check=True)
    return json.loads(p.stdout)
def simultaneous(orders):
    with concurrent.futures.ThreadPoolExecutor(max_workers=len(orders)) as pool:
        return list(pool.map(place, orders))
qty = int(10000000 * .6 // data['price'])
base = {'symbol': 'NOVA', 'side': 'buy', 'quantity': qty}
results = simultaneous([dict(base, idempotency_key=f'race-buy-{i:04}') for i in range(2)])
assert sum(r['ok'] for r in results) == 1, results
assert any(r.get('code') == 'insufficient_cash' for r in results), results
sell = dict(base, side='sell')
results = simultaneous([dict(sell, idempotency_key=f'race-sell-{i:04}') for i in range(2)])
assert sum(r['ok'] for r in results) == 1, results
assert any(r.get('code') == 'insufficient_shares' for r in results), results
duplicate = dict(base, quantity=1, idempotency_key='same-retry-0001')
results = simultaneous([duplicate] * 4)
assert all(r['ok'] for r in results), results
assert len({r['order']['id'] for r in results}) == 1, results
state = run(f"require $argv[1]; echo json_encode(gameService()->snapshot({data['uid']},utcNow()));")
assert len(state['orders']) == 3 and state['portfolio']['positions'][0]['quantity'] == 1
def fee(amount):
    return (amount * 399 + 999_999) // 1_000_000
# Bought qty and sold it back at the same quoted price, then bought one more: only fees and that share cost.
assert state['membership']['cash_cents'] == 10000000 - 2 * fee(qty * data['price']) - data['price'] - fee(data['price'])
print('PASS: separate MySQL connections prevent overspend/oversell and duplicate execution')
