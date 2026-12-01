"""Offline SDK contract and transport tests. No database or production traffic."""
import importlib.util
import io
import json
import os
from pathlib import Path
import subprocess
import sys
import threading
from http.client import IncompleteRead
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
import unittest
from unittest.mock import patch
from urllib.error import HTTPError, URLError

CLIENT = Path(__file__).resolve().parents[1] / 'public/downloads/market_agent.py'
spec = importlib.util.spec_from_file_location('market_agent', CLIENT)
sdk = importlib.util.module_from_spec(spec)
if CLIENT.exists():
    spec.loader.exec_module(sdk)


class Response(io.BytesIO):
    def __init__(self, data, status=200, headers=None):
        super().__init__(json.dumps(data).encode())
        self.status = status
        self.headers = headers or {}


class Transport:
    def __init__(self, *responses):
        self.responses = list(responses)
        self.requests = []

    def open(self, request, timeout):
        self.requests.append(request)
        result = self.responses.pop(0)
        if isinstance(result, Exception):
            raise result
        return result


class ClientTests(unittest.TestCase):
    def setUp(self):
        self.env = patch.dict(os.environ, {'MARKET_AGENT_TOKEN': 'test-secret', 'MARKET_BASE_URL': 'http://127.0.0.1:8098'}, clear=True)
        self.env.start()
        self.addCleanup(self.env.stop)

    def client(self, *responses):
        transport = Transport(*responses)
        return sdk.MarketClient(opener=transport, sleep=lambda _: None), transport

    def payload(self):
        return dict(symbol='NOVA', side='buy', quantity=1, order_type='limit', limit_price_cents=100, idempotency_key='stable_key_01')

    def test_client_exists(self):
        self.assertTrue(hasattr(sdk, 'MarketClient'), 'standalone SDK must expose MarketClient')

    def test_public_discovery_no_token_and_preserves_local_origin(self):
        c, t = self.client(Response({'links': {'api': '/agent-api.php', 'guide': '/agent-guide.md'}}), Response({'permissions': {'read': True, 'trade': False, 'funding': False}, 'readiness': {'ready_for_new_orders': False, 'reasons': ['insufficient_scope']}}))
        c.discovery()
        report = c.doctor()
        self.assertIsNone(t.requests[0].get_header('Authorization'))
        self.assertEqual(t.requests[1].full_url, 'http://127.0.0.1:8098/agent-api.php?resource=bootstrap')
        self.assertFalse(report['permissions']['trade'])
        self.assertTrue(all(r.get_method() == 'GET' for r in t.requests))

    def test_policy_rejects_foreign_manifest_and_nonloopback_http(self):
        for origin in ('http://example.com', 'https://user:pass@example.com', 'https://example.com/path', 'http://127.0.0.2'):
            with self.assertRaises(sdk.AgentError):
                sdk.MarketClient(base_url=origin)
        c, t = self.client(Response({'links': {'api': '//evil.invalid/agent-api.php'}}))
        with self.assertRaises(sdk.AgentError):
            c.discovery()
        self.assertEqual(len(t.requests), 1)

    def test_unknown_order_outcome_is_not_retried(self):
        for failure in (URLError('test-secret'), HTTPError('url', 503, 'test-secret', {}, io.BytesIO(b'{}'))):
            c, t = self.client(failure)
            with self.assertRaises(sdk.AgentError) as caught:
                c.order(self.payload(), execute=True)
            self.assertEqual(caught.exception.code, 'outcome_unknown')
            self.assertIn('same', caught.exception.recovery)
            self.assertNotIn('test-secret', str(caught.exception))
            self.assertEqual(len(t.requests), 1)

    def test_execute_guard_preview_and_stable_payload(self):
        c, t = self.client(Response({'ok': True, 'preview': {'preview_only': True, 'valid': True}}), Response({'ok': True, 'order': {'status': 'pending', 'instruction_id': 4, 'order_id': None}}))
        with self.assertRaises(sdk.AgentError):
            c.order(self.payload())
        with self.assertRaises(sdk.AgentError):
            c.cancel(1)
        original = self.payload()
        c.preview(original)
        result = c.order(original, execute=True)
        bodies = [json.loads(r.data) for r in t.requests]
        self.assertEqual(bodies[0], dict(original, action='preview_order'))
        self.assertEqual(bodies[1], dict(original, action='order'))
        self.assertEqual(result['order']['status'], 'pending')
        self.assertNotIn('action', original)

    def test_lookup_current_and_legacy_no_write(self):
        c, t = self.client(Response({'instruction': {'status': 'filled', 'legacy': True}}), Response({'instruction': {'status': 'cancelled'}}))
        self.assertTrue(c.instruction(idempotency_key='stable_key_01')['instruction']['legacy'])
        c.instruction(instruction_id=42)
        self.assertIn('idempotency_key=stable_key_01', t.requests[0].full_url)
        self.assertIn('instruction_id=42', t.requests[1].full_url)

    def test_rate_limit_bounded_reads_but_no_write_replay(self):
        e = lambda: HTTPError('url', 429, 'limited', {'Retry-After': '2'}, io.BytesIO(b'{"code":"rate_limited"}'))
        c, t = self.client(e(), Response({'companies': []}))
        sleeps = []
        c.sleep = sleeps.append
        c.market()
        self.assertEqual(sleeps, [2.0])
        c, t = self.client(e())
        with self.assertRaises(sdk.AgentError) as caught:
            c.order(self.payload(), execute=True)
        self.assertEqual(caught.exception.code, 'rate_limited')
        self.assertEqual(len(t.requests), 1)

    def test_redirects_and_server_errors_do_not_expose_token(self):
        c, t = self.client(HTTPError('url', 302, 'redirect', {'Location': 'https://evil.invalid'}, io.BytesIO(b'')))
        with self.assertRaises(sdk.AgentError) as caught:
            c.portfolio()
        self.assertEqual(caught.exception.code, 'redirect_rejected')
        self.assertEqual(len(t.requests), 1)
        c, t = self.client(HTTPError('url', 403, 'denied', {}, io.BytesIO(b'{"code":"trade_required","error":"test-secret"}')))
        with self.assertRaises(sdk.AgentError) as caught:
            c.preview(self.payload())
        self.assertEqual(caught.exception.code, 'trade_required')
        self.assertNotIn('test-secret', str(caught.exception))

    def test_input_and_missing_token_validation(self):
        c, t = self.client()
        for changes in ({'quantity': True}, {'limit_price_cents': 1.2}, {'idempotency_key': ''}, {'side': 'hold'}):
            with self.assertRaises(sdk.AgentError):
                c.preview(dict(self.payload(), **changes))
        os.environ.pop('MARKET_AGENT_TOKEN')
        c = sdk.MarketClient(opener=t)
        with self.assertRaises(sdk.AgentError) as caught:
            c.doctor()
        self.assertEqual(caught.exception.code, 'token_required')
        self.assertEqual(t.requests, [])

    def test_cli_help_and_guard_are_actionable(self):
        result = subprocess.run([sys.executable, str(CLIENT), '--help'], capture_output=True, text=True)
        self.assertEqual(result.returncode, 0)
        self.assertIn('MARKET_AGENT_TOKEN', result.stdout)
        result = subprocess.run([sys.executable, str(CLIENT), 'cancel', '--instruction-id', '1'], capture_output=True, text=True)
        self.assertEqual(result.returncode, 2)
        self.assertEqual(json.loads(result.stderr)['code'], 'execute_required')

    def test_incomplete_write_response_remains_unknown(self):
        class Broken(Response):
            def read(self, *args):
                raise IncompleteRead(b'{')
        c, t = self.client(Broken({}))
        with self.assertRaises(sdk.AgentError) as caught:
            c.order(self.payload(), execute=True)
        self.assertEqual(caught.exception.code, 'outcome_unknown')

    def test_real_local_http_redirect_has_no_followup_and_discovery_no_auth(self):
        seen = []
        class Handler(BaseHTTPRequestHandler):
            def do_GET(self):
                seen.append((self.path, self.headers.get('Authorization')))
                if self.path == '/agent-info.php':
                    self.send_response(200)
                    self.end_headers()
                    self.wfile.write(b'{"links":{"api":"/agent-api.php","keys":"/#api-keys"}}')
                else:
                    self.send_response(302)
                    self.send_header('Location', '/redirect-target')
                    self.end_headers()
            def log_message(self, *args):
                pass
        server = ThreadingHTTPServer(('127.0.0.1', 0), Handler)
        thread = threading.Thread(target=server.serve_forever, daemon=True)
        thread.start()
        try:
            c = sdk.MarketClient(base_url='http://127.0.0.1:' + str(server.server_port))
            c.discovery()
            with self.assertRaises(sdk.AgentError) as caught:
                c.doctor()
            self.assertEqual(caught.exception.code, 'redirect_rejected')
            self.assertEqual(seen, [('/agent-info.php', None), ('/agent-api.php?resource=bootstrap', 'Bearer test-secret')])
        finally:
            server.shutdown()
            server.server_close()
            thread.join()

    def test_retry_after_over_bound_and_invalid_json_never_retry_writes(self):
        error = HTTPError('url', 429, 'limited', {'Retry-After': '120'}, io.BytesIO(b'{}'))
        c, t = self.client(error)
        with self.assertRaises(sdk.AgentError) as caught:
            c.market()
        self.assertEqual(caught.exception.retry_after, 120)
        self.assertEqual(len(t.requests), 1)
        response = Response({})
        response.seek(0)
        response.write(b'NO')
        response.seek(0)
        c, t = self.client(response)
        with self.assertRaises(sdk.AgentError) as caught:
            c.order(self.payload(), execute=True)
        self.assertEqual(caught.exception.code, 'outcome_unknown')

    def test_success_response_redacts_token_and_encoded_manifest_ssrf(self):
        c, _ = self.client(Response({'name': 'contains test-secret', 'status': 'filled'}))
        self.assertNotIn('test-secret', json.dumps(c.portfolio()))
        for path in ('/%2fevil.invalid', '/%5cevil.invalid', 'https://evil.invalid', '/x\r\nAuthorization: injected'):
            c, _ = self.client(Response({'links': {'api': path}}))
            with self.assertRaises(sdk.AgentError):
                c.discovery()

    def test_history_cli_accepts_documented_range_all(self):
        with patch.object(sdk.MarketClient, 'history', return_value={'points': []}) as history, patch('sys.stdout', new_callable=io.StringIO):
            self.assertEqual(sdk.main(['history', '--symbol', 'NOVA', '--range', 'all']), 0)
        history.assert_called_once_with(symbol='NOVA', range='all')

    def test_write_success_requires_known_semantic_state_and_identity(self):
        malformed = ({}, {'ok': True}, {'ok': True, 'order': {}},
                     {'ok': True, 'order': {'status': 'surprise', 'instruction_id': 4}},
                     {'ok': True, 'order': {'status': 'pending'}},
                     {'ok': True, 'order': {'status': 'filled', 'instruction_id': 4, 'order_id': None}})
        for body in malformed:
            with self.subTest(body=body):
                c, t = self.client(Response(body))
                with self.assertRaises(sdk.AgentError) as caught:
                    c.order(self.payload(), execute=True)
                self.assertEqual(caught.exception.code, 'outcome_unknown')
                self.assertEqual(len(t.requests), 1)
        for body in ({}, {'ok': True}, {'ok': True, 'instruction': {'status': 'pending', 'instruction_id': 4}},
                     {'ok': True, 'instruction': {'status': 'cancelled', 'instruction_id': 5}}):
            with self.subTest(cancel_body=body):
                c, t = self.client(Response(body))
                with self.assertRaises(sdk.AgentError) as caught:
                    c.cancel(4, execute=True)
                self.assertEqual(caught.exception.code, 'outcome_unknown')
                self.assertEqual(len(t.requests), 1)

    def test_valid_pending_filled_cancelled_replays_and_legacy_order(self):
        for state in ({'status': 'pending', 'instruction_id': 4, 'order_id': None},
                      {'status': 'filled', 'instruction_id': 4, 'order_id': 8},
                      {'status': 'cancelled', 'instruction_id': 4, 'order_id': None},
                      {'status': 'filled', 'instruction_id': None, 'order_id': 8, 'legacy': True}):
            c, _ = self.client(Response({'ok': True, 'order': state}))
            self.assertEqual(c.order(self.payload(), execute=True)['order'], state)
        for _ in range(2):
            state = {'status': 'cancelled', 'instruction_id': 4, 'order_id': None}
            c, _ = self.client(Response({'ok': True, 'instruction': state}))
            self.assertEqual(c.cancel(4, execute=True)['instruction'], state)
        state = {'status': 'filled', 'instruction_id': 4, 'order_id': 8}
        c, _ = self.client(Response({'ok': True, 'instruction': state}))
        self.assertEqual(c.cancel(4, execute=True)['instruction'], state)

    def test_doctor_rejects_malformed_bootstrap_without_writing(self):
        for body in ({}, {'permissions': {'read': True}, 'readiness': {}},
                     {'permissions': {'read': True, 'trade': 'yes', 'funding': False}, 'readiness': {'ready_for_new_orders': False, 'reasons': []}}):
            c, t = self.client(Response(body))
            with self.assertRaises(sdk.AgentError) as caught:
                c.doctor()
            self.assertEqual(caught.exception.code, 'invalid_response')
            self.assertEqual(len(t.requests), 1)
            self.assertEqual(t.requests[0].get_method(), 'GET')


if __name__ == '__main__':
    unittest.main()
