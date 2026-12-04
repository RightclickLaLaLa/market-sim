#!/usr/bin/env python3
"""Market simulation client (Python standard library only).

Set MARKET_AGENT_TOKEN privately in the environment. MARKET_BASE_URL optionally
selects a staging origin. Doctor performs only GET requests. Preserve one caller
chosen idempotency_key and the exact order fields through preview and submission.
After outcome_unknown, look up that key before any deliberate same-payload retry.
HTTP success is not a fill: inspect order.status (pending/filled/cancelled).
"""
import argparse
from datetime import datetime, timezone
from email.utils import parsedate_to_datetime
from http.client import HTTPException
import json
import os
import re
import socket
import sys
import time
from uuid import UUID
from urllib.error import HTTPError, URLError
from urllib.parse import urlencode, urlsplit, unquote
from urllib.request import HTTPRedirectHandler, ProxyHandler, Request, build_opener

DEFAULT_BASE_URL = 'https://rightclickhohoho.dpdns.org'
MAX_BODY = 2 * 1024 * 1024


def tick_size_cents(price_cents):
    """TWSE tick size (升降單位) in cents for a price in cents."""
    for below, tick in ((1000, 1), (5000, 5), (10000, 10), (50000, 50), (100000, 100)):
        if price_cents < below:
            return tick
    return 500

class AgentError(Exception):
    """Safe error information; raw HTTP bodies and credentials are never included."""
    def __init__(self, code, recovery, status=None, retry_after=None):
        self.code = code
        self.recovery = recovery
        self.status = status
        self.retry_after = retry_after
        super().__init__(code + ': ' + recovery)

    def as_dict(self):
        result = {'ok': False, 'code': self.code, 'recovery': self.recovery}
        if self.status is not None:
            result['status'] = self.status
        if self.retry_after is not None:
            result['retry_after'] = self.retry_after
        return result


class _NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


def _positive(value, name, maximum=2147483647):
    if type(value) is not int or not 1 <= value <= maximum:
        raise AgentError('invalid_' + name, name + ' must be a positive integer in range.')


def _key(value):
    if not isinstance(value, str) or not re.fullmatch(r'[A-Za-z0-9_-]{8,64}', value):
        raise AgentError('invalid_key', 'Supply and preserve an 8-64 character idempotency_key using letters, digits, _ or -.')


class MarketClient:
    def __init__(self, base_url=None, *, timeout=10, read_retries=2, max_retry_after=30, opener=None, sleep=time.sleep):
        base = base_url or os.environ.get('MARKET_BASE_URL', DEFAULT_BASE_URL)
        try:
            parsed = urlsplit(base)
            valid = (parsed.scheme == 'https' or parsed.scheme == 'http' and parsed.hostname in ('localhost', '127.0.0.1', '::1'))
            valid = valid and bool(parsed.hostname) and parsed.username is None and parsed.password is None and parsed.path in ('', '/') and not parsed.query and not parsed.fragment
            parsed.port
        except ValueError:
            valid = False
        if not valid:
            raise AgentError('unsafe_origin', 'Use an HTTPS origin, or HTTP localhost/127.0.0.1/[::1] for local testing; omit paths and credentials.')
        if not 0 < timeout <= 60 or not 0 <= read_retries <= 3 or not 0 <= max_retry_after <= 60:
            raise AgentError('invalid_transport_options', 'Use timeout <=60 seconds, 0-3 read retries and retry wait <=60 seconds.')
        self.base_url = base.rstrip('/')
        self.timeout, self.read_retries, self.max_retry_after = timeout, read_retries, max_retry_after
        # Avoid environment proxy forwarding for private loopback fixture credentials.
        self.opener = opener or build_opener(ProxyHandler({}), _NoRedirect())
        self.sleep = sleep
        self.api_path = '/agent-api.php'

    def _path(self, path):
        if not isinstance(path, str) or not path.startswith('/') or path.startswith('//') or '\\' in path or any(ord(c) < 32 for c in path):
            raise AgentError('unsafe_link', 'Discovery links must be root-relative paths on the configured origin.')
        decoded = unquote(path)
        if decoded.startswith('//') or '\\' in decoded or any(ord(c) < 32 for c in decoded) or urlsplit(path).fragment:
            raise AgentError('unsafe_link', 'Reject ambiguous discovery links; use the configured origin.')
        return self.base_url + path

    def _safe(self, value):
        token = os.environ.get('MARKET_AGENT_TOKEN', '')
        if isinstance(value, str):
            return value.replace(token, '[REDACTED]') if token else value
        if isinstance(value, list):
            return [self._safe(item) for item in value]
        if isinstance(value, dict):
            return {self._safe(k): self._safe(v) for k, v in value.items()}
        return value

    def _wait(self, header):
        try:
            delay = float(header)
        except (ValueError, TypeError):
            try:
                delay = (parsedate_to_datetime(header) - datetime.now(timezone.utc)).total_seconds()
            except (ValueError, TypeError, OverflowError):
                return 1.0
        return max(0.0, delay)

    def _unknown(self, event=False):
        if event:
            return AgentError('outcome_unknown', 'Do not create a new key. GET market_interventions with the same idempotency_key (cancel: find the same event_id UUID); inspect its status before any deliberate same-payload retry.')
        return AgentError('outcome_unknown', 'Do not create a new key. Look up instruction by the same idempotency_key (cancel: instruction_id); only deliberately retry the same payload after checking the result.')

    def _request(self, path, *, payload=None, public=False):
        url = self._path(path)
        headers = {'Accept': 'application/json', 'User-Agent': 'MarketAgentPython/3.0.0'}
        if not public:
            token = os.environ.get('MARKET_AGENT_TOKEN', '')
            if not token or any(ord(c) < 33 or ord(c) > 126 for c in token):
                raise AgentError('token_required', 'Set MARKET_AGENT_TOKEN privately in the environment; create a read or trade key at /#api-keys.')
            headers['Authorization'] = 'Bearer ' + token
        data = None if payload is None else json.dumps(payload, separators=(',', ':'), ensure_ascii=True).encode()
        if data is not None:
            headers['Content-Type'] = 'application/json'
        request = Request(url, data=data, headers=headers, method='GET' if data is None else 'POST')
        event_write = payload is not None and payload.get('action') in ('publish_market_event', 'cancel_market_event')
        write = event_write or payload is not None and payload.get('action') in ('order', 'cancel_order')
        attempts = self.read_retries + 1 if payload is None else 1
        for attempt in range(attempts):
            status, response_headers = 200, {}
            try:
                try:
                    response = self.opener.open(request, timeout=self.timeout)
                except HTTPError as error:
                    response = error
                with response:
                    status = getattr(response, 'status', None) or getattr(response, 'code', 200)
                    response_headers = response.headers
                    raw = response.read(MAX_BODY + 1)
                if 300 <= status < 400:
                    raise AgentError('redirect_rejected', 'Redirects are disabled. Verify the configured origin and discovery links.', status)
                if status >= 500 and write:
                    raise self._unknown(event_write)
                if status == 429:
                    delay = self._wait(response_headers.get('Retry-After'))
                    if payload is None and attempt + 1 < attempts and delay <= self.max_retry_after:
                        self.sleep(delay)
                        continue
                    raise AgentError('rate_limited', 'Wait for Retry-After before a deliberate retry; preserve the same payload and key or event UUID.', status, delay)
                if status >= 500 and attempt + 1 < attempts:
                    self.sleep(min(2 ** attempt, self.max_retry_after))
                    continue
                if len(raw) > MAX_BODY:
                    raise self._unknown(event_write) if write else AgentError('response_too_large', 'Response exceeds the client size limit; narrow the query.')
                try:
                    result = json.loads(raw)
                    if not isinstance(result, dict):
                        raise ValueError()
                except (ValueError, UnicodeError):
                    raise self._unknown(event_write) if write else AgentError('invalid_response', 'Expected a JSON object; check origin and service health.', status)
                if status >= 400 or result.get('ok') is False or 'error' in result:
                    if event_write and 200 <= status < 300:
                        raise self._unknown(True)
                    code = result.get('code', 'http_error')
                    if not isinstance(code, str) or not re.fullmatch(r'[a-z][a-z0-9_]{0,63}', code) or code == os.environ.get('MARKET_AGENT_TOKEN'):
                        code = 'http_error'
                    raise AgentError(code, 'Check key scope, input and bootstrap readiness. Follow the guide before retrying.', status)
                return self._safe(result)
            except (URLError, OSError, HTTPException, socket.timeout, TimeoutError):
                if write:
                    raise self._unknown(event_write) from None
                if attempt + 1 < attempts:
                    self.sleep(min(2 ** attempt, self.max_retry_after))
                    continue
                raise AgentError('transport_error', 'Read request failed; check the origin and connection, then retry.') from None

    def discovery(self):
        result = self._request('/agent-info.php', public=True)
        links = result.get('links', {})
        if not isinstance(links, dict):
            raise AgentError('invalid_discovery', 'Expected a links object in discovery.')
        for path in links.values():
            # Human keys link may contain a fragment; it is never requested with credentials.
            if isinstance(path, str) and path == '/#api-keys':
                continue
            self._path(path)
        api = links.get('api', '/agent-api.php')
        if urlsplit(api).query:
            raise AgentError('unsafe_link', 'API link must be a root-relative path without a query.')
        self.api_path = api
        return result

    def _get(self, resource, **query):
        return self._request(self.api_path + '?' + urlencode(dict(resource=resource, **query)))

    def doctor(self):
        """GET bootstrap only; report permissions separately from market readiness."""
        result = self._get('bootstrap')
        permissions, readiness = result.get('permissions'), result.get('readiness')
        if (not isinstance(permissions, dict) or not isinstance(readiness, dict)
                or any(type(permissions.get(key)) is not bool for key in ('read', 'trade', 'funding'))
                or type(readiness.get('ready_for_new_orders')) is not bool
                or not isinstance(readiness.get('reasons'), list)
                or not all(isinstance(reason, str) for reason in readiness['reasons'])
                or 'market_events' in permissions and type(permissions['market_events']) is not bool
                or 'ready_for_market_events' in readiness and type(readiness['ready_for_market_events']) is not bool
                or 'event_reasons' in readiness and (not isinstance(readiness['event_reasons'], list)
                    or not all(isinstance(reason, str) for reason in readiness['event_reasons']))):
            raise AgentError('invalid_response', 'Bootstrap must contain boolean read/trade/funding permissions and readiness with boolean ready_for_new_orders and a reasons list.')
        result['doctor_summary'] = self._doctor_summary(permissions, readiness)
        return result

    @staticmethod
    def _doctor_summary(permissions, readiness):
        """Local verdict for this key's own purpose; trade readiness is irrelevant to event keys and vice versa."""
        events = permissions.get('market_events') is True
        kind = 'market_events' if events else 'trade' if permissions['trade'] else 'read'
        can_trade = permissions['trade'] and readiness['ready_for_new_orders']
        can_publish = events and readiness.get('ready_for_market_events') is True
        blocking = list(readiness.get('event_reasons', [])) if events else list(readiness['reasons']) if kind == 'trade' else []
        ready = can_publish if events else can_trade if kind == 'trade' else True
        step = ('preview_market_event, then publish only after explicit authorization' if events else
                'preview, then order only after explicit authorization' if kind == 'trade' else
                'read-only key: market, history, events, leaderboard and portfolio')
        return {'key_kind': kind, 'can_trade_now': bool(can_trade), 'can_publish_events_now': bool(can_publish),
                'blocking_reasons': blocking, 'next_step': step if ready else 'resolve blocking_reasons, then run doctor again'}

    def market(self):
        return self._get('market')

    def portfolio(self):
        return self._get('portfolio')

    @staticmethod
    def _uuid(value):
        try:
            return isinstance(value, str) and str(UUID(value)) == value.lower()
        except (ValueError, AttributeError):
            return False

    @staticmethod
    def _event_payload(payload):
        fields = {'scope', 'target_id', 'sentiment', 'strength', 'title', 'reason', 'duration_seconds', 'idempotency_key'}
        if not isinstance(payload, dict) or set(payload) != fields:
            raise AgentError('invalid_event', 'Provide exactly the documented event fields; impacts and prices are server controlled.')
        scope, target = payload['scope'], payload['target_id']
        if scope not in ('market', 'sector', 'company') or not isinstance(target, str) or not re.fullmatch(r'[A-Za-z0-9_-]{1,32}', target) or scope == 'market' and target != 'all':
            raise AgentError('invalid_event_target', 'Choose market/all, or a sector code or company symbol from bootstrap.')
        sentiment, strength = payload['sentiment'], payload['strength']
        if sentiment not in ('positive', 'negative', 'neutral') or (strength != 'none' if sentiment == 'neutral' else strength not in ('low', 'medium', 'high')):
            raise AgentError('invalid_event_strength', 'Neutral requires none; positive/negative require low, medium or high.')
        for field, minimum, maximum in (('title', 6, 140), ('reason', 5, 300)):
            value = payload[field]
            if not isinstance(value, str) or not minimum <= len(value.strip()) <= maximum:
                raise AgentError('invalid_event_' + field, field + ' must contain ' + str(minimum) + '-' + str(maximum) + ' characters.')
        duration = payload['duration_seconds']
        if type(duration) is not int or not 15 <= duration <= 120 or duration % 5:
            raise AgentError('invalid_event_duration', 'duration_seconds must be a multiple of 5 from 15 through 120.')
        _key(payload['idempotency_key'])

    def _event_row(self, row):
        return isinstance(row, dict) and self._uuid(row.get('event_id')) and row.get('status') in ('scheduled', 'active', 'expired', 'cancelled')

    def market_interventions(self, *, idempotency_key=None):
        query = {}
        if idempotency_key is not None:
            _key(idempotency_key)
            query['idempotency_key'] = idempotency_key
        result = self._get('market_interventions', **query)
        rows = result.get('interventions')
        if not isinstance(rows, list) or not all(self._event_row(row) for row in rows):
            raise AgentError('invalid_response', 'Expected interventions with UUID event_id and a documented event status.')
        return result

    def preview_market_event(self, payload):
        self._event_payload(payload)
        result = self._request(self.api_path, payload=dict(payload, action='preview_market_event'))
        preview = result.get('preview')
        if (result.get('ok') is not True or not isinstance(preview, dict)
                or preview.get('preview_only') is not True or preview.get('valid') is not True
                or not isinstance(preview.get('normalized_event'), dict) or 'impact_range_bps' not in preview):
            raise AgentError('invalid_response', 'Expected a valid preview_only event preview with normalized_event and impact_range_bps.')
        return result

    def publish_market_event(self, payload, *, execute=False):
        if execute is not True:
            raise AgentError('execute_required', 'Publishing an event requires --execute (Python: execute=True). Preview first.')
        self._event_payload(payload)
        result = self._request(self.api_path, payload=dict(payload, action='publish_market_event'))
        row = result.get('intervention')
        if (result.get('ok') is not True or not self._event_row(row)
                or row.get('idempotency_key') != payload['idempotency_key']):
            raise self._unknown(True)
        return result

    def cancel_market_event(self, event_id, reason, *, execute=False):
        if execute is not True:
            raise AgentError('execute_required', 'Cancelling an event requires --execute (Python: execute=True).')
        if not self._uuid(event_id) or not isinstance(reason, str) or not 5 <= len(reason.strip()) <= 300:
            raise AgentError('invalid_event_cancel', 'Supply an event_id UUID and a reason of 5-300 characters.')
        result = self._request(self.api_path, payload=dict(action='cancel_market_event', event_id=event_id, reason=reason))
        row = result.get('intervention')
        if (result.get('ok') is not True or not self._event_row(row)
                or row['event_id'].lower() != event_id.lower() or row['status'] not in ('expired', 'cancelled')):
            raise self._unknown(True)
        return result

    def history(self, **query):
        if 'resource' in query:
            raise AgentError('invalid_query', 'history cannot override the resource.')
        return self._get('history', **query)

    def instruction(self, *, instruction_id=None, idempotency_key=None):
        if (instruction_id is None) == (idempotency_key is None):
            raise AgentError('invalid_lookup', 'Supply exactly one instruction_id or idempotency_key.')
        if instruction_id is not None:
            _positive(instruction_id, 'instruction_id')
            return self._get('instruction', instruction_id=instruction_id)
        _key(idempotency_key)
        return self._get('instruction', idempotency_key=idempotency_key)

    def _order(self, payload, action):
        allowed = {'symbol', 'side', 'quantity', 'order_type', 'limit_price_cents', 'time_in_force', 'idempotency_key'}
        if not isinstance(payload, dict) or set(payload) - allowed:
            raise AgentError('invalid_order', 'Provide only documented order fields.')
        if not isinstance(payload.get('symbol'), str) or not re.fullmatch(r'[A-Za-z0-9_-]{1,32}', payload['symbol']):
            raise AgentError('invalid_symbol', 'Supply a symbol from the market response.')
        if payload.get('side') not in ('buy', 'sell', 'short', 'cover'):
            raise AgentError('invalid_side', 'Choose buy, sell, short or cover.')
        _positive(payload.get('quantity'), 'quantity', 1000000)
        _key(payload.get('idempotency_key'))
        kind = payload.get('order_type', 'market')
        if kind not in ('market', 'limit'):
            raise AgentError('invalid_order_type', 'Choose market or limit.')
        price = payload.get('limit_price_cents')
        if kind == 'limit':
            _positive(price, 'limit_price_cents')
            if price < 100:
                raise AgentError('invalid_limit_price', 'Limit price must be at least 100 integer cents.')
            tick = tick_size_cents(price)
            if price % tick:
                raise AgentError('invalid_tick_size', f'Limit price must be a multiple of {tick} cents at this price (TWSE tick size).')
        elif price is not None:
            raise AgentError('invalid_limit_price', 'Omit limit_price_cents for a market order.')
        if payload.get('time_in_force', 'ROD' if kind == 'limit' else 'IOC') not in ('ROD', 'IOC', 'FOK'):
            raise AgentError('invalid_time_in_force', 'Choose ROD, IOC or FOK.')
        return self._request(self.api_path, payload=dict(payload, action=action))

    def preview(self, payload):
        return self._order(payload, 'preview_order')

    def order(self, payload, *, execute=False):
        if execute is not True:
            raise AgentError('execute_required', 'Submitting an order requires --execute (Python: execute=True). Preview first.')
        result = self._order(payload, 'order')
        self._validate_write(result, 'order')
        return result

    def _validate_write(self, result, field, instruction_id=None):
        state = result.get(field)
        if result.get('ok') is not True or not isinstance(state, dict):
            raise self._unknown()
        status = state.get('status')
        ident = state.get('instruction_id', state.get('id'))
        valid_id = type(ident) is int and ident > 0
        order_id = state.get('order_id')
        valid_fill = type(order_id) is int and order_id > 0
        if status not in ('pending', 'filled', 'cancelled'):
            raise self._unknown()
        if not valid_id and not (status == 'filled' and state.get('legacy') is True and valid_fill):
            raise self._unknown()
        if status == 'filled' and not valid_fill:
            raise self._unknown()
        if instruction_id is not None and (ident != instruction_id or status == 'pending'):
            raise self._unknown()

    def cancel(self, instruction_id, *, execute=False):
        if execute is not True:
            raise AgentError('execute_required', 'Cancelling an instruction requires --execute (Python: execute=True).')
        _positive(instruction_id, 'instruction_id')
        result = self._request(self.api_path, payload={'action': 'cancel_order', 'instruction_id': instruction_id})
        self._validate_write(result, 'instruction', instruction_id)
        return result


class _Parser(argparse.ArgumentParser):
    def error(self, message):
        raise AgentError('invalid_arguments', 'Run market_agent.py --help or COMMAND --help for supported arguments.')


def main(argv=None):
    parser = _Parser(description='Virtual market client. Token ONLY from MARKET_AGENT_TOKEN; optional MARKET_BASE_URL selects an HTTPS or local test origin. Never paste a token into command arguments.')
    commands = parser.add_subparsers(dest='command', required=True)
    for command in ('discovery', 'doctor', 'market', 'portfolio'):
        commands.add_parser(command, help={'discovery': 'Public discovery; no token sent', 'doctor': 'Read-only GET bootstrap, permissions and readiness', 'market': 'Read market', 'portfolio': 'Read portfolio'}[command])
    history = commands.add_parser('history', help='Read price history; see service guide for intervals')
    for name in ('symbol', 'interval', 'from', 'to'):
        history.add_argument('--' + name)
    history.add_argument('--range', choices=('all',), help='All available history; omit --from and --to')
    lookup = commands.add_parser('instruction', help='Recover pending/filled/cancelled or legacy result without writing')
    group = lookup.add_mutually_exclusive_group(required=True)
    group.add_argument('--instruction-id', type=int)
    group.add_argument('--idempotency-key')
    for command in ('preview', 'order'):
        sub = commands.add_parser(command, help='Zero-write trade-key validation' if command == 'preview' else 'Submit only with --execute; preserve exact payload/key')
        sub.add_argument('--symbol', required=True)
        sub.add_argument('--side', choices=('buy', 'sell', 'short', 'cover'), required=True)
        sub.add_argument('--quantity', type=int, required=True)
        sub.add_argument('--order-type', choices=('market', 'limit'), default='market')
        sub.add_argument('--limit-price-cents', type=int)
        sub.add_argument('--idempotency-key', required=True, help='Caller chosen stable 8-64 character key; save with payload before sending')
        if command == 'order':
            sub.add_argument('--execute', action='store_true')
    cancel = commands.add_parser('cancel', help='Cancel by instruction ID, only with --execute')
    cancel.add_argument('--instruction-id', type=int, required=True)
    cancel.add_argument('--execute', action='store_true')
    events = commands.add_parser('market-interventions', help='GET event lifecycle records; recover a stable key before retrying')
    events.add_argument('--idempotency-key')
    for command in ('event-preview', 'event-publish'):
        sub = commands.add_parser(command, help='Validate event without publishing' if command == 'event-preview' else 'Publish with --execute; market_events admin key required')
        sub.add_argument('--scope', choices=('market', 'sector', 'company'), required=True)
        sub.add_argument('--target-id', required=True)
        sub.add_argument('--sentiment', choices=('positive', 'negative', 'neutral'), required=True)
        sub.add_argument('--strength', choices=('low', 'medium', 'high', 'none'), required=True)
        sub.add_argument('--title', required=True)
        sub.add_argument('--reason', required=True)
        sub.add_argument('--duration-seconds', type=int, required=True)
        sub.add_argument('--idempotency-key', required=True)
        if command == 'event-publish':
            sub.add_argument('--execute', action='store_true')
    event_cancel = commands.add_parser('event-cancel', help='Cancel event by UUID with --execute')
    event_cancel.add_argument('--event-id', required=True)
    event_cancel.add_argument('--reason', required=True)
    event_cancel.add_argument('--execute', action='store_true')
    try:
        args = vars(parser.parse_args(argv))
        command = args.pop('command')
        client = MarketClient()
        if command in ('event-preview', 'event-publish'):
            execute = args.pop('execute', False)
            result = client.preview_market_event(args) if command == 'event-preview' else client.publish_market_event(args, execute=execute)
        elif command == 'event-cancel':
            result = client.cancel_market_event(**args)
        elif command in ('preview', 'order'):
            execute = args.pop('execute', False)
            if args.get('limit_price_cents') is None:
                args.pop('limit_price_cents')
            result = client.preview(args) if command == 'preview' else client.order(args, execute=execute)
        else:
            result = getattr(client, command.replace('-', '_'))(**{k: v for k, v in args.items() if v is not None})
        print(json.dumps(result, ensure_ascii=True, indent=2))
        return 0
    except AgentError as error:
        print(json.dumps(error.as_dict(), ensure_ascii=True), file=sys.stderr)
        return 2
    except KeyboardInterrupt:
        print(json.dumps({'ok': False, 'code': 'interrupted', 'recovery': 'If interrupted during a write, look up the same key or instruction ID before retrying.'}), file=sys.stderr)
        return 130


if __name__ == '__main__':
    sys.exit(main())
