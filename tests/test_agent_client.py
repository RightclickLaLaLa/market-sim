"""Python 客戶端的測試：用假的網站，不碰資料庫。重點是金鑰不外洩、寫入不重送、要 --execute 才會下單。"""
import contextlib
import importlib.util
import io
import json
import os
import threading
import unittest
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path

spec = importlib.util.spec_from_file_location('market_agent', Path(__file__).resolve().parents[1] / 'public/downloads/market_agent.py')
sdk = importlib.util.module_from_spec(spec)
spec.loader.exec_module(sdk)
ORDER = dict(symbol='RCAI', side='buy', quantity=1, order_type='limit', limit_price_cents=100, idempotency_key='stable_key_01')
EVENT = dict(scope='company', target_id='RCAI', sentiment='positive', strength='low', title='Test event title', reason='test only', duration_seconds=15, idempotency_key='stable_event_1')


class Site(BaseHTTPRequestHandler):
    answers, seen = [], []  # answers：[狀態碼, 內容, 標頭]；None 是直接斷線

    def do_GET(self):
        body = self.rfile.read(int(self.headers.get('Content-Length') or 0))
        Site.seen.append((self.command, self.path, self.headers.get('Authorization'), json.loads(body) if body else None))
        answer = Site.answers.pop(0)
        if answer is None:
            self.connection.close()
            return
        status, data, headers = (*answer, {})[:3]
        self.send_response(status)
        for name, value in headers.items():
            self.send_header(name, value)
        self.end_headers()
        self.wfile.write(data if isinstance(data, bytes) else json.dumps(data).encode())

    do_POST = do_GET

    def log_message(self, *args):
        pass


class ClientTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.server = ThreadingHTTPServer(('127.0.0.1', 0), Site)
        cls.server.handle_error = lambda *args: None
        threading.Thread(target=cls.server.serve_forever, daemon=True).start()
        os.environ.update(MARKET_AGENT_TOKEN='test-secret', MARKET_BASE_URL=f'http://127.0.0.1:{cls.server.server_port}')

    def client(self, *answers):
        Site.answers, Site.seen, self.waits = list(answers), [], []
        return sdk.MarketClient(sleep=self.waits.append)

    def fails(self, code, run):
        with self.assertRaises(sdk.AgentError) as caught:
            run()
        self.assertEqual(caught.exception.code, code)
        self.assertNotIn('test-secret', str(caught.exception.as_dict()))
        return caught.exception

    def test_discovery_sends_no_key_and_rejects_foreign_links(self):
        self.client((200, {'links': {'api': '/agent-api.php'}})).discovery()
        self.assertEqual(Site.seen, [('GET', '/agent-info.php', None, None)])
        for api in ('//evil.invalid/x', 'https://evil.invalid', '/%2fevil.invalid', '/%5cevil.invalid'):
            self.fails('unsafe_link', self.client((200, {'links': {'api': api}})).discovery)
        for origin in ('http://example.com', 'https://user:pass@example.com', 'https://example.com/path', 'http://127.0.0.2'):
            self.fails('unsafe_origin', lambda: sdk.MarketClient(origin))

    def test_doctor_explains_each_kind_of_key(self):
        can, ready = dict(read=True, trade=True, funding=False), dict(ready_for_new_orders=False, reasons=['stale_market'])
        summary = self.client((200, dict(permissions=can, readiness=ready))).doctor()['doctor_summary']
        self.assertEqual((summary['key_kind'], summary['can_trade_now'], summary['blocking_reasons']), ('trade', False, ['stale_market']))
        ready.update(ready_for_market_events=True, event_reasons=[])
        summary = self.client((200, dict(permissions=dict(can, trade=False, market_events=True), readiness=ready))).doctor()['doctor_summary']
        self.assertEqual((summary['key_kind'], summary['can_publish_events_now'], summary['blocking_reasons']), ('market_events', True, []))
        self.assertEqual(Site.seen[0][:3], ('GET', '/agent-api.php?resource=bootstrap', 'Bearer test-secret'))
        self.fails('invalid_response', self.client((200, {})).doctor)

    def test_writes_need_execute_and_keep_the_payload(self):
        c = self.client((200, {'ok': True, 'preview': {}}), (200, {'ok': True, 'order': {'status': 'pending'}}))
        for run in (lambda: c.order(ORDER), lambda: c.cancel(1), lambda: c.publish_market_event(EVENT), lambda: c.cancel_market_event('id', 'reason')):
            self.fails('execute_required', run)
        self.assertEqual(Site.seen, [])
        c.preview(ORDER)
        self.assertEqual(c.order(ORDER, execute=True)['order']['status'], 'pending')
        self.assertEqual([s[3] for s in Site.seen], [dict(ORDER, action='preview_order'), dict(ORDER, action='order')])

    def test_an_uncertain_write_is_never_sent_twice(self):
        for answer in (None, (503, {}), (200, b'not json'), (200, {}), (200, {'ok': False})):
            for write in (lambda c: c.order(ORDER, execute=True), lambda c: c.cancel(4, execute=True), lambda c: c.publish_market_event(EVENT, execute=True)):
                c = self.client(answer)
                self.assertIn('same', self.fails('outcome_unknown', lambda: write(c)).recovery)
                self.assertEqual(len(Site.seen), 1)

    def test_reads_retry_and_respect_retry_after(self):
        limited = lambda seconds: (429, {'code': 'rate_limited'}, {'Retry-After': str(seconds)})
        self.client(limited(2), (503, {}), (200, {'companies': []})).market()
        self.assertEqual(self.waits, [2.0, 2])
        c = self.client(limited(120))
        self.assertEqual(self.fails('rate_limited', c.market).retry_after, 120)
        c = self.client(limited(1))
        self.fails('rate_limited', lambda: c.order(ORDER, execute=True))
        self.assertEqual(len(Site.seen), 1)

    def test_the_key_stays_private(self):
        self.fails('redirect_rejected', self.client((302, {}, {'Location': '/elsewhere'})).portfolio)
        self.assertEqual(len(Site.seen), 1)
        c = self.client((403, {'code': 'trade_required', 'error': 'test-secret'}))
        self.fails('trade_required', lambda: c.preview(ORDER))
        self.assertNotIn('test-secret', json.dumps(self.client((200, {'name': 'has test-secret'})).portfolio()))

    def test_command_line(self):
        def run(*argv):
            with contextlib.redirect_stdout(io.StringIO()) as out, contextlib.redirect_stderr(io.StringIO()) as err:
                code = sdk.main(argv)
            return code, json.loads(out.getvalue() or err.getvalue())
        self.client((200, {'points': []}), (200, {'ok': True, 'order': {}}), (200, {'interventions': []}))
        self.assertEqual(run('history', '--symbol', 'RCAI', '--range', 'all')[0], 0)
        self.assertEqual(run('cancel', '--instruction-id', '1')[1]['code'], 'execute_required')
        flags = [x for k, v in ORDER.items() for x in ('--' + k.replace('_', '-'), str(v))]
        self.assertEqual(run('order', *flags, '--execute')[0], 0)
        run('market-interventions', '--idempotency-key', 'stable_event_1')
        self.assertEqual([s[1] for s in Site.seen], ['/agent-api.php?resource=history&symbol=RCAI&range=all', '/agent-api.php', '/agent-api.php?resource=market_interventions&idempotency_key=stable_event_1'])
        self.assertEqual(Site.seen[1][3], dict(ORDER, action='order'))


if __name__ == '__main__':
    unittest.main()
