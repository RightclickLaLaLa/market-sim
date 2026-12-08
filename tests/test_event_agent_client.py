"""Offline market-event SDK contract. All HTTP writes are mocked."""
import io
import json
import unittest
from unittest.mock import patch
from urllib.error import HTTPError, URLError

import test_agent_client as base
from test_agent_client import Response, sdk


class EventClientTests(unittest.TestCase):
    setUp = base.ClientTests.setUp
    client = base.ClientTests.client
    event_id = 'd9d490df-b786-43b2-8d0c-93309ad7258e'

    def event(self):
        return dict(scope='company', target_id='RCAI', sentiment='neutral', strength='none',
                    title='Market event test', reason='Controlled simulation test',
                    duration_seconds=15, idempotency_key='event_stable_01')

    def row(self, **changes):
        return dict(self.event(), event_id=self.event_id, status='active', **changes)

    def test_event_preview_publish_and_cancel_guards(self):
        payload = self.event()
        preview = dict(preview_only=True, valid=True, normalized_event=payload, impact_range_bps=[0, 0])
        c, t = self.client(Response({'ok': True, 'preview': preview}),
                           Response({'ok': True, 'intervention': self.row()}),
                           Response({'ok': True, 'intervention': dict(self.row(), status='cancelled')}))
        for action in (lambda: c.publish_market_event(payload),
                       lambda: c.cancel_market_event(self.event_id, 'Stop event now')):
            with self.assertRaises(sdk.AgentError) as caught:
                action()
            self.assertEqual(caught.exception.code, 'execute_required')
        self.assertEqual(t.requests, [])
        c.preview_market_event(payload)
        c.publish_market_event(payload, execute=True)
        c.cancel_market_event(self.event_id, 'Stop event now', execute=True)
        bodies = [json.loads(r.data) for r in t.requests]
        self.assertEqual(bodies[0], dict(payload, action='preview_market_event'))
        self.assertEqual(bodies[1], dict(payload, action='publish_market_event'))
        self.assertEqual(bodies[2], dict(action='cancel_market_event', event_id=self.event_id, reason='Stop event now'))
        self.assertNotIn('action', payload)

    def test_event_invalid_inputs_never_send(self):
        c, t = self.client()
        for changes in ({'scope': 'portfolio'}, {'target_id': 'bad target'}, {'scope': 'market'},
                        {'sentiment': 'neutral', 'strength': 'low'}, {'sentiment': 'positive', 'strength': 'none'},
                        {'title': 'short'}, {'reason': 'no'}, {'duration_seconds': 16},
                        {'duration_seconds': True}, {'duration_seconds': 125}, {'idempotency_key': ''},
                        {'impact_bps': 999}, {'price': 100}, {'effects': []}):
            with self.subTest(changes=changes), self.assertRaises(sdk.AgentError):
                c.preview_market_event(dict(self.event(), **changes))
        for event_id, reason in (('not-uuid', 'Stop event now'), (self.event_id, 'no')):
            with self.assertRaises(sdk.AgentError):
                c.cancel_market_event(event_id, reason, execute=True)
        self.assertEqual(t.requests, [])

    def test_event_list_filter_and_response_validation(self):
        c, t = self.client(Response({'interventions': [self.row()]}))
        c.market_interventions(idempotency_key='event_stable_01')
        self.assertIn('resource=market_interventions&idempotency_key=event_stable_01', t.requests[0].full_url)
        self.assertEqual(t.requests[0].get_method(), 'GET')
        for row in ({'event_id': 1, 'status': 'active'}, {'event_id': self.event_id, 'status': 'filled'}, {}):
            c, _ = self.client(Response({'interventions': [row]}))
            with self.assertRaises(sdk.AgentError) as caught:
                c.market_interventions()
            self.assertEqual(caught.exception.code, 'invalid_response')

    def test_event_unknown_never_replays_and_recovery_is_event_specific(self):
        for response in (URLError('secret'), Response({}, 503), Response({'ok': True}),
                         Response({'ok': False}), Response({'error': 'bad'}),
                         Response({'ok': True, 'intervention': {'event_id': 'bad', 'status': 'active'}}),
                         Response({'ok': True, 'intervention': dict(self.row(), idempotency_key='different_key')})):
            c, t = self.client(response)
            with self.assertRaises(sdk.AgentError) as caught:
                c.publish_market_event(self.event(), execute=True)
            self.assertEqual(caught.exception.code, 'outcome_unknown')
            self.assertIn('market_interventions', caught.exception.recovery)
            self.assertNotIn('instruction', caught.exception.recovery)
            self.assertEqual(len(t.requests), 1)
        for state in (dict(self.row(), status='active'), dict(self.row(), event_id='be98ce61-b357-4f29-9cc8-049665f89b21')):
            c, _ = self.client(Response({'ok': True, 'intervention': state}))
            with self.assertRaises(sdk.AgentError):
                c.cancel_market_event(self.event_id, 'Stop event now', execute=True)
        c, _ = self.client(Response({'ok': True, 'intervention': dict(self.row(), status='expired')}))
        self.assertEqual(c.cancel_market_event(self.event_id, 'Stop event now', execute=True)['intervention']['status'], 'expired')

    def test_event_preview_validates_semantics_and_doctor_supports_old_and_event_bootstrap(self):
        for preview in ({}, {'preview_only': False, 'valid': True}, {'preview_only': True, 'valid': True}):
            c, _ = self.client(Response({'ok': True, 'preview': preview}))
            with self.assertRaises(sdk.AgentError):
                c.preview_market_event(self.event())
        body = {'permissions': {'read': False, 'trade': False, 'funding': False, 'market_events': True},
                'readiness': {'ready_for_new_orders': False, 'reasons': [], 'ready_for_market_events': True, 'event_reasons': []},
                'membership': None}
        c, _ = self.client(Response(body))
        report = c.doctor()
        self.assertTrue(report['permissions']['market_events'])
        self.assertEqual(report['doctor_summary'], {'key_kind': 'market_events', 'can_trade_now': False, 'can_publish_events_now': True, 'blocking_reasons': [], 'next_step': 'preview_market_event, then publish only after explicit authorization'})
        blocked = dict(body, readiness=dict(body['readiness'], ready_for_market_events=False, event_reasons=['event_cooldown']))
        c, _ = self.client(Response(blocked))
        self.assertEqual(c.doctor()['doctor_summary']['blocking_reasons'], ['event_cooldown'])
        trade = {'permissions': {'read': True, 'trade': True, 'funding': False}, 'readiness': {'ready_for_new_orders': False, 'reasons': ['not_joined']}}
        c, _ = self.client(Response(trade))
        self.assertEqual(c.doctor()['doctor_summary'], {'key_kind': 'trade', 'can_trade_now': False, 'can_publish_events_now': False, 'blocking_reasons': ['not_joined'], 'next_step': 'resolve blocking_reasons, then run doctor again'})
        for field, value in (('permissions', {'market_events': 'yes'}),
                             ('readiness', {'ready_for_market_events': 'yes'}),
                             ('readiness', {'event_reasons': [1]})):
            broken = dict(body, **{field: dict(body[field], **value)})
            c, _ = self.client(Response(broken))
            with self.assertRaises(sdk.AgentError):
                c.doctor()

    def test_event_cli_exact_flags_and_execute_guard(self):
        flags = ['--scope', 'company', '--target-id', 'RCAI', '--sentiment', 'neutral', '--strength', 'none',
                 '--title', 'Market event test', '--reason', 'Controlled simulation test',
                 '--duration-seconds', '15', '--idempotency-key', 'event_stable_01']
        with patch.object(sdk.MarketClient, 'preview_market_event', return_value={}) as preview, patch('sys.stdout', new_callable=io.StringIO):
            self.assertEqual(sdk.main(['event-preview'] + flags), 0)
        preview.assert_called_once_with(self.event())
        for argv in (['event-publish'] + flags, ['event-cancel', '--event-id', self.event_id, '--reason', 'Stop event now']):
            with patch('sys.stderr', new_callable=io.StringIO) as err:
                self.assertEqual(sdk.main(argv), 2)
            self.assertEqual(json.loads(err.getvalue())['code'], 'execute_required')
        with patch.object(sdk.MarketClient, 'market_interventions', return_value={}) as listing, patch('sys.stdout', new_callable=io.StringIO):
            self.assertEqual(sdk.main(['market-interventions', '--idempotency-key', 'event_stable_01']), 0)
        listing.assert_called_once_with(idempotency_key='event_stable_01')

    def test_event_rate_limit_redirect_and_malformed_body_are_not_replayed(self):
        for status, headers, expected in ((429, {'Retry-After': '30'}, 'rate_limited'),
                                         (302, {'Location': 'https://evil.invalid'}, 'redirect_rejected')):
            c, t = self.client(HTTPError('url', status, 'test-secret', headers, io.BytesIO(b'{}')))
            with self.assertRaises(sdk.AgentError) as caught:
                c.publish_market_event(self.event(), execute=True)
            self.assertEqual(caught.exception.code, expected)
            if status == 429:
                self.assertEqual(caught.exception.retry_after, 30)
            self.assertEqual(len(t.requests), 1)
            self.assertNotIn('test-secret', str(caught.exception))
        broken = Response({})
        broken.seek(0)
        broken.write(b'NO')
        broken.seek(0)
        c, t = self.client(broken)
        with self.assertRaises(sdk.AgentError) as caught:
            c.cancel_market_event(self.event_id, 'Stop event now', execute=True)
        self.assertEqual(caught.exception.code, 'outcome_unknown')
        self.assertIn('event_id', caught.exception.recovery)
        self.assertEqual(len(t.requests), 1)


if __name__ == '__main__':
    unittest.main()
