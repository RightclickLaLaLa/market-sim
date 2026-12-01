"""Integration test: PHP server, CSRF, API validation, concurrent writes, headless worker."""
import concurrent.futures
import http.cookiejar
import json
import os
from pathlib import Path
import re
import socket
import subprocess
import sys
import tempfile
import time
import urllib.error
import urllib.request

root = Path(__file__).resolve().parents[1]
assert (root / 'public/api.php').exists(), 'FAIL: HTTP event API is not implemented'
php = str(Path(sys.argv[1]).resolve())
with tempfile.TemporaryDirectory(prefix='market-http-') as temp:
    env = dict(os.environ, MARKET_STATE_PATH=str(Path(temp) / 'events.json'), EVENT_INTERVAL_SECONDS='10', MARKET_DB_CONFIG=str(root / 'storage/db.test.php'))
    with socket.socket() as sock:
        sock.bind(('127.0.0.1', 0))
        port = sock.getsockname()[1]
    base = f'http://127.0.0.1:{port}'
    server = subprocess.Popen([php, '-S', f'127.0.0.1:{port}', '-t', str(root / 'public')], env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    worker = None
    try:
        client = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        for attempt in range(50):
            try:
                html = client.open(base, timeout=1).read().decode()
                break
            except (OSError, urllib.error.URLError):
                time.sleep(.1)
        else:
            raise AssertionError('PHP server did not start')
        token = re.search(r'name="csrf-token" content="([a-f0-9]+)"', html).group(1)
        registration=urllib.request.Request(base+'/game-api.php',data=json.dumps({'action':'register','name':'legacy_'+os.urandom(6).hex(),'password':'test-password'}).encode(),headers={'Content-Type':'application/json','X-CSRF-Token':token})
        assert client.open(registration,timeout=5).status==200
        def request(data=None, token_value=token, method=None, content_type='application/json', suffix=''):
            headers = {'Content-Type': content_type, 'X-CSRF-Token': token_value}
            payload = None if data is None else (data if isinstance(data, bytes) else json.dumps(data).encode())
            req = urllib.request.Request(base + '/api.php' + suffix, data=payload, headers=headers, method=method)
            try:
                response = client.open(req, timeout=5)
            except urllib.error.HTTPError as error:
                response = error
            return response.status, json.loads(response.read()), response.headers
        assert request()[1]['total_generated'] == 0
        assert request({}, token_value='wrong')[0] == 403
        assert request({}, content_type='text/plain')[0] == 415
        assert request(b'{broken')[0] == 400
        assert request([])[0] == 422
        assert request({'scope': ['market']})[0] == 422
        assert request({'scope': 'bad'})[0] == 422
        assert request({'sentiment': 2})[0] == 422
        assert request({'extra': 1})[0] == 422
        assert request(method='DELETE')[0] == 405
        assert request(b'x' * 4097)[0] == 413
        status, result, _ = request({'scope': 'company', 'sentiment': 'negative'})
        assert status == 201 and result['event']['impact_bps'] < 0
        assert request()[1]['total_generated'] == 1
        assert request()[1]['worker_online'] is False
        status, exported, headers = request(suffix='?download=1')
        assert status == 200 and exported['total_generated'] == 1
        assert 'attachment' in headers['Content-Disposition']
        # Concurrent independent PHP processes share the same locked file.
        code = 'require $argv[1]; eventStore()->generateNow(utcNow());'
        def add(_):
            subprocess.run([php, '-r', code, str(root / 'src/bootstrap.php')], env=env, check=True, capture_output=True)
        with concurrent.futures.ThreadPoolExecutor(max_workers=6) as pool:
            list(pool.map(add, range(24)))
        assert request()[1]['total_generated'] == 25, 'concurrent updates lost'
        worker = subprocess.Popen([php, str(root / 'bin/worker.php')], env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        # No browser or HTTP requests while the scheduler produces two events.
        time.sleep(12)
        state = json.loads((Path(temp) / 'events.json').read_text(encoding='utf-8'))
        assert state['total_generated'] >= 27, 'worker depends on browser'
        assert request()[1]['worker_online'] is True
        worker.terminate(); worker.wait(timeout=5); worker = None
        time.sleep(.2)
        print('PASS: HTTP/CSRF/input/export, 24 concurrent writes, automatic events without browser')
    finally:
        if worker is not None:
            worker.terminate(); worker.wait(timeout=5)
        server.terminate(); server.wait(timeout=5)
