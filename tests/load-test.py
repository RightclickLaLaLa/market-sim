"""Read-only load test: N simulated visitors, each polling like an open browser tab.

Usage: python tests/load-test.py [base_url] [users] [seconds]
Each user requests /game-api.php?view=lite once per second (what game.js does) plus
an occasional history chart. Reports throughput, latency percentiles and errors.
"""
import sys, time, threading, urllib.request, statistics

base = sys.argv[1] if len(sys.argv) > 1 else 'http://127.0.0.1:8080'
users = int(sys.argv[2]) if len(sys.argv) > 2 else 50
seconds = float(sys.argv[3]) if len(sys.argv) > 3 else 20
lat, errors, lock = [], [], threading.Lock()
by_kind = {'lite': [], 'history': []}
stop = time.monotonic() + seconds
opener = urllib.request.build_opener(urllib.request.ProxyHandler({}))


def visitor(i):
    n = 0
    while time.monotonic() < stop:
        path = '/game-api.php?resource=history&symbol=NOVA&range=all' if n % 15 == 7 else '/game-api.php?view=lite'
        t = time.monotonic()
        try:
            with opener.open(base + path, timeout=30) as r:
                r.read()
                ok = r.status == 200
        except Exception as e:  # noqa: BLE001 - count every failure
            ok, e_msg = False, type(e).__name__
        d = time.monotonic() - t
        with lock:
            (lat.append(d) if ok else errors.append(d))
            if ok:
                by_kind['history' if 'history' in path else 'lite'].append(d)
        n += 1
        time.sleep(max(0.0, 1.0 - d))  # poll once per second like the page


threads = [threading.Thread(target=visitor, args=(i,)) for i in range(users)]
start = time.monotonic()
for t in threads:
    t.start()
    time.sleep(0.02)  # stagger like real visitors
for t in threads:
    t.join()
elapsed = time.monotonic() - start
lat.sort()
def pct(p, xs=None):
    xs = sorted(xs) if xs is not None else lat
    return xs[min(len(xs) - 1, int(len(xs) * p))] * 1000 if xs else float('nan')
print(f'{base} users={users} {elapsed:.0f}s requests={len(lat)} errors={len(errors)} '
      f'rps={len(lat) / elapsed:.1f} p50={pct(.5):.0f}ms p95={pct(.95):.0f}ms p99={pct(.99):.0f}ms max={pct(1):.0f}ms')
for kind, xs in by_kind.items():
    print(f'  {kind:8} n={len(xs):5} p50={pct(.5, xs):.0f}ms p95={pct(.95, xs):.0f}ms p99={pct(.99, xs):.0f}ms')
