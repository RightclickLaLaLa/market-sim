"""Real, separate MySQL connections exercise reservations and short balances."""
import concurrent.futures
import json
import os
from pathlib import Path
import subprocess
import sys

root = Path(__file__).resolve().parents[1]
php = str(Path(sys.argv[1]).resolve())
env = dict(os.environ, MARKET_DB_CONFIG=str(root / 'storage/db.test.php'))
prefix = """require $argv[1]; $cfg=require getenv('MARKET_DB_CONFIG');
if(!str_ends_with($cfg['database'],'_test'))exit(1); $db=gameDb();$g=gameService($db);
"""


def run(code, payload=None):
    result = subprocess.run(
        [php, '-r', prefix + code, str(root / 'src/game-bootstrap.php')],
        input=json.dumps(payload), text=True, capture_output=True, env=env, check=True)
    return json.loads(result.stdout)


def fresh_user():
    return run("""$db->exec("UPDATE competitions SET status='active',starts_at=UTC_TIMESTAMP()-INTERVAL 1 HOUR,
    ends_at=NULL,last_tick_at=UTC_TIMESTAMP(),next_tick_at=UTC_TIMESTAMP()+INTERVAL 5 SECOND WHERE id=1");
    $name='orders_race_'.bin2hex(random_bytes(6));$u=$g->register($name,$name,'race-password-123');
    $s=$g->snapshot($u['id'],utcNow());
    echo json_encode(['uid'=>$u['id'],'price'=>$s['companies'][0]['price_cents'],'symbol'=>$s['companies'][0]['symbol']]);""")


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


user = fresh_user()
limit = max(100, user['price'] // 2)
qty = 6_000_000 // limit
base = dict(symbol=user['symbol'], side='buy', quantity=qty,
            order_type='limit', limit_price_cents=limit)
results = simultaneous(user, [{'order': dict(base, idempotency_key=f'reserved-buy-{i:04}')} for i in range(2)])
assert sum(row['ok'] for row in results) == 1, results
assert any(row.get('code') == 'insufficient_cash' for row in results), results
instruction = next(row['result']['instruction_id'] for row in results if row['ok'])
snapshot = state(user)
assert snapshot['portfolio']['reserved_cash_cents'] == qty * limit, snapshot['portfolio']
assert snapshot['portfolio']['available_cash_cents'] == 10_000_000 - qty * limit
assert snapshot['portfolio']['equity_cents'] == 10_000_000
results = simultaneous(user, [{'cancel': instruction}] * 4)
assert all(row['ok'] for row in results), results
assert state(user)['portfolio']['available_cash_cents'] == 10_000_000

user = fresh_user()
qty = max(1, 6_000_000 // user['price'])
base = dict(symbol=user['symbol'], side='short', quantity=qty)
results = simultaneous(user, [{'order': dict(base, idempotency_key=f'concurrent-short-{i:04}')} for i in range(2)])
assert sum(row['ok'] for row in results) == 1, results
assert any(row.get('code') == 'insufficient_cash' for row in results), results
snapshot = state(user)
assert snapshot['portfolio']['short_collateral_cents'] == 2 * qty * user['price']
assert snapshot['portfolio']['equity_cents'] == 10_000_000
cover = dict(base, side='cover')
results = simultaneous(user, [{'order': dict(cover, idempotency_key=f'concurrent-cover-{i:04}')} for i in range(2)])
assert sum(row['ok'] for row in results) == 1, results
assert state(user)['portfolio']['short_collateral_cents'] == 0
assert state(user)['portfolio']['available_cash_cents'] == 10_000_000

duplicate = dict(base, quantity=1, idempotency_key='duplicate-short-0001')
results = simultaneous(user, [{'order': duplicate}] * 4)
assert all(row['ok'] for row in results), results
assert len({row['result']['id'] for row in results}) == 1, results
assert state(user)['portfolio']['short_positions'][0]['quantity'] == 1

# Cancel and worker matching compete for the same market lock on separate connections.
user = fresh_user()
limit = max(100, user['price'] // 2)
pending = request(user, {'order': dict(symbol=user['symbol'], side='buy', quantity=1,
                  order_type='limit', limit_price_cents=limit, idempotency_key='match-cancel-race')})
assert pending['ok'] and pending['result']['status'] == 'pending', pending
instruction = pending['result']['instruction_id']
batch = run("""$data=json_decode(stream_get_contents(STDIN),true);
$db->beginTransaction();$db->query('SELECT id FROM competitions WHERE id=1 FOR UPDATE');
$previous=$db->query('SELECT id,slot_at FROM market_batches WHERE competition_id=1 ORDER BY slot_at DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
$at=(new DateTimeImmutable($previous['slot_at'],new DateTimeZone('UTC')))->modify('+5 seconds')->format('Y-m-d H:i:s');
$db->prepare('INSERT INTO market_batches(competition_id,slot_at) VALUES(1,?)')->execute([$at]);$bid=(int)$db->lastInsertId();
$db->prepare('INSERT INTO prices(batch_id,symbol,price_cents,change_bps,noise_bps,event_bps) SELECT ?,symbol,IF(symbol=?, ?,price_cents),0,0,0 FROM prices WHERE batch_id=?')->execute([$bid,$data['symbol'],$data['price'],$previous['id']]);
$db->commit();echo json_encode($bid);""", {'symbol': user['symbol'], 'price': limit})


def match():
    return run("""$bid=json_decode(stream_get_contents(STDIN),true);
    $db->beginTransaction();$db->query('SELECT id FROM competitions WHERE id=1 FOR UPDATE');
    (new MarketSim\\TradingEngine($db,require dirname($argv[1]).'/../config/market.php'))->processBatch($bid,utcNow());
    $db->commit();echo json_encode(['ok'=>true]);""", batch)


with concurrent.futures.ThreadPoolExecutor(max_workers=2) as pool:
    matching = pool.submit(match)
    cancelling = pool.submit(request, user, {'cancel': instruction})
    assert matching.result()['ok'] and cancelling.result()['ok']
snapshot = state(user)
status = next(item['status'] for item in snapshot['instructions'] if item['id'] == instruction)
assert status in ['filled', 'cancelled'], snapshot
assert snapshot['portfolio']['reserved_cash_cents'] == 0
assert len(snapshot['orders']) == (1 if status == 'filled' else 0)
assert snapshot['portfolio']['cash_cents'] == 10_000_000 - (limit if status == 'filled' else 0)
print('PASS: concurrent reservations, repeated cancel, short funding, cover, duplicate delivery, cancel-versus-match')
