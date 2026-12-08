#!/usr/bin/env python3
"""潮汐市場的命令列客戶端，只用 Python 標準函式庫。

先設定環境變數 MARKET_AGENT_TOKEN（API 金鑰，不要寫在指令裡）和 MARKET_BASE_URL（網站網址）。
真正會改變帳戶或市場的指令（order、cancel、event-publish、event-cancel）要加 --execute 才會送出。
看到 outcome_unknown 代表不知道有沒有送到：用同一個 idempotency key 查回原單，不要換新的重下。
"""
import argparse
import json
import os
import re
import sys
import time
from http.client import HTTPException
from urllib.error import HTTPError
from urllib.parse import unquote, urlencode, urlsplit
from urllib.request import HTTPRedirectHandler, ProxyHandler, Request, build_opener

DEFAULT_BASE_URL = 'https://rightclickhohoho.dpdns.org'
MAX_BODY = 2 * 1024 * 1024
WRITES = ('order', 'cancel_order', 'publish_market_event', 'cancel_market_event')


class AgentError(Exception):
    """code 給程式判斷，recovery 告訴使用者怎麼辦；不會包含金鑰或原始回應。"""
    def __init__(self, code, recovery, status=None, retry_after=None):
        super().__init__(code + ': ' + recovery)
        self.code, self.recovery, self.status, self.retry_after = code, recovery, status, retry_after

    def as_dict(self):
        fields = {'code': self.code, 'recovery': self.recovery, 'status': self.status, 'retry_after': self.retry_after}
        return {'ok': False, **{k: v for k, v in fields.items() if v is not None}}


class NoRedirect(HTTPRedirectHandler):
    """不跟著跳轉走，金鑰才不會被帶到別的網站。"""
    def redirect_request(self, *args):
        return None


class MarketClient:
    def __init__(self, base_url=None, *, timeout=10, read_retries=2, max_wait=30, opener=None, sleep=time.sleep):
        base = base_url or os.environ.get('MARKET_BASE_URL', DEFAULT_BASE_URL)
        url = urlsplit(base)
        local = url.scheme == 'http' and url.hostname in ('localhost', '127.0.0.1', '::1')
        if not (url.scheme == 'https' or local) or not url.hostname or '@' in url.netloc or url.path not in ('', '/') or url.query or url.fragment:
            raise AgentError('unsafe_origin', 'Use an HTTPS origin, or HTTP localhost for local testing; omit paths and credentials.')
        self.base_url, self.timeout, self.read_retries, self.max_wait, self.sleep = base.rstrip('/'), timeout, read_retries, max_wait, sleep
        self.opener = opener or build_opener(ProxyHandler({}), NoRedirect())
        self.api_path = '/agent-api.php'

    def _request(self, path, payload=None, public=False):
        """送出一次請求。讀取失敗會重試幾次；寫入絕不自動重送。"""
        token = os.environ.get('MARKET_AGENT_TOKEN', '')
        headers = {'Accept': 'application/json', 'User-Agent': 'MarketAgentPython/4.0.0'}
        if not public:
            if not re.fullmatch(r'[!-~]+', token):
                raise AgentError('token_required', 'Set MARKET_AGENT_TOKEN privately in the environment; create a key at /#api-keys.')
            headers['Authorization'] = 'Bearer ' + token
        data = None
        if payload is not None:
            headers['Content-Type'] = 'application/json'
            data = json.dumps(payload).encode()
        write = payload is not None and payload['action'] in WRITES
        tries = self.read_retries if payload is None else 0
        unknown = AgentError('outcome_unknown', 'Do not create a new key. Look up the same idempotency_key (or instruction_id / event_id) first; only then retry the same payload.')
        for attempt in range(tries + 1):
            again = attempt < tries
            try:
                try:
                    response = self.opener.open(Request(self.base_url + path, data=data, headers=headers), timeout=self.timeout)
                except HTTPError as error:
                    response = error
                with response:
                    status, raw, wait = response.status, response.read(MAX_BODY + 1), response.headers.get('Retry-After', '')
            except (OSError, HTTPException):
                if write:
                    raise unknown from None
                if again:
                    self.sleep(2 ** attempt)
                    continue
                raise AgentError('transport_error', 'Read request failed; check the origin and connection, then retry.') from None
            if 300 <= status < 400:
                raise AgentError('redirect_rejected', 'Redirects are disabled. Verify the configured origin.', status)
            if status == 429:
                delay = float(wait) if wait.isdigit() else 1.0
                if again and delay <= self.max_wait:
                    self.sleep(delay)
                    continue
                raise AgentError('rate_limited', 'Wait for Retry-After, then retry the same payload and key.', status, delay)
            if status >= 500 and write:
                raise unknown
            if status >= 500 and again:
                self.sleep(2 ** attempt)
                continue
            try:
                result = json.loads(raw.decode().replace(token, '[REDACTED]') if token else raw)
            except ValueError:
                result = None
            if not isinstance(result, dict) or len(raw) > MAX_BODY or write and status < 300 and result.get('ok') is not True:
                raise unknown if write else AgentError('invalid_response', 'Expected a JSON object; check origin and service health.', status)
            if status >= 400 or 'error' in result:
                code = result.get('code')
                raise AgentError(code if re.fullmatch(r'[a-z][a-z0-9_]{0,63}', str(code)) else 'http_error', 'Check key scope, input and bootstrap readiness. Follow the guide before retrying.', status)
            return result

    def get(self, resource, **query):
        return self._request(self.api_path + '?' + urlencode({'resource': resource, **{k: v for k, v in query.items() if v is not None}}))

    def post(self, action, payload, execute=True):
        if action in WRITES and execute is not True:
            raise AgentError('execute_required', action + ' changes the account or the market: add --execute (Python: execute=True). Preview first.')
        return self._request(self.api_path, {**payload, 'action': action})

    # ---- 查詢 ----
    def discovery(self):
        """公開的能力清單，不會送出金鑰。"""
        result = self._request('/agent-info.php', public=True)
        api = result.get('links', {}).get('api', self.api_path)
        if not re.fullmatch(r'/[\w./-]+', unquote(str(api))) or unquote(api).startswith('//'):
            raise AgentError('unsafe_link', 'Discovery links must be root-relative paths on the configured origin.')
        self.api_path = api
        return result

    def doctor(self):
        """檢查連線、這把金鑰能做什麼、現在能不能下單；只讀取，不會寫入。"""
        result = self.get('bootstrap')
        try:
            can, ready = result['permissions'], result['readiness']
            kind = 'market_events' if can.get('market_events') else 'trade' if can['trade'] else 'read'
            ok = {'market_events': ready.get('ready_for_market_events') is True, 'trade': ready['ready_for_new_orders'] is True, 'read': True}[kind]
            reasons = {'market_events': ready.get('event_reasons', []), 'trade': ready['reasons'], 'read': []}[kind]
        except (KeyError, TypeError, AttributeError):
            raise AgentError('invalid_response', 'Bootstrap must contain permissions and readiness.') from None
        step = {'market_events': 'event-preview, then event-publish only after explicit authorization', 'trade': 'preview, then order only after explicit authorization', 'read': 'read-only key: market, history and portfolio'}[kind]
        result['doctor_summary'] = {'key_kind': kind, 'can_trade_now': kind == 'trade' and ok, 'can_publish_events_now': kind == 'market_events' and ok,
                                    'blocking_reasons': reasons, 'next_step': step if ok else 'resolve blocking_reasons, then run doctor again'}
        return result

    def market(self):
        return self.get('market')

    def portfolio(self):
        return self.get('portfolio')

    def history(self, **query):
        return self.get('history', **query)

    def instruction(self, *, instruction_id=None, idempotency_key=None):
        return self.get('instruction', instruction_id=instruction_id, idempotency_key=idempotency_key)

    def market_interventions(self, *, idempotency_key=None):
        return self.get('market_interventions', idempotency_key=idempotency_key)

    # ---- 下單和市場事件 ----
    def preview(self, payload):
        return self.post('preview_order', payload)

    def order(self, payload, *, execute=False):
        return self.post('order', payload, execute)

    def cancel(self, instruction_id, *, execute=False):
        return self.post('cancel_order', {'instruction_id': instruction_id}, execute)

    def preview_market_event(self, payload):
        return self.post('preview_market_event', payload)

    def publish_market_event(self, payload, *, execute=False):
        return self.post('publish_market_event', payload, execute)

    def cancel_market_event(self, event_id, reason, *, execute=False):
        return self.post('cancel_market_event', {'event_id': event_id, 'reason': reason}, execute)


# 指令：說明、參數（結尾 ! 是必填，: 後面是可以選的值或 int）、要執行的函式
ORDER = 'symbol! side!:buy,sell,short,cover quantity!:int order-type:market,limit limit-price-cents:int time-in-force:ROD,IOC,FOK idempotency-key!'
EVENT = 'scope!:market,sector,company target-id! sentiment!:positive,negative,neutral strength!:low,medium,high,none title! reason! duration-seconds!:int idempotency-key!'
COMMANDS = {
    'discovery': ('Public capabilities; no token sent', '', lambda c, a, x: c.discovery()),
    'doctor': ('Read-only check of connection, permissions and readiness', '', lambda c, a, x: c.doctor()),
    'market': ('Quotes and order books', '', lambda c, a, x: c.market()),
    'portfolio': ('Cash, positions and total value', '', lambda c, a, x: c.portfolio()),
    'history': ('Price history', 'symbol interval from to range:all', lambda c, a, x: c.history(**a)),
    'instruction': ('Find one order by ID or key', 'instruction-id:int idempotency-key', lambda c, a, x: c.instruction(**a)),
    'preview': ('Check an order without submitting it', ORDER, lambda c, a, x: c.preview(a)),
    'order': ('Submit an order (needs --execute)', ORDER, lambda c, a, x: c.order(a, execute=x)),
    'cancel': ('Cancel an order (needs --execute)', 'instruction-id!:int', lambda c, a, x: c.cancel(**a, execute=x)),
    'market-interventions': ('Own market events', 'idempotency-key', lambda c, a, x: c.market_interventions(**a)),
    'event-preview': ('Check a market event without publishing it', EVENT, lambda c, a, x: c.preview_market_event(a)),
    'event-publish': ('Publish a market event (admin key, needs --execute)', EVENT, lambda c, a, x: c.publish_market_event(a, execute=x)),
    'event-cancel': ('End a market event (needs --execute)', 'event-id! reason!', lambda c, a, x: c.cancel_market_event(**a, execute=x)),
}


def main(argv=None):
    parser = argparse.ArgumentParser(description='Virtual market client. The key is read ONLY from MARKET_AGENT_TOKEN; MARKET_BASE_URL selects the site. Never put a key in command arguments.')
    commands = parser.add_subparsers(dest='command', required=True)
    for name, (text, options, _) in COMMANDS.items():
        sub = commands.add_parser(name, help=text, description=text)
        for option in options.split():
            flag, _, kind = option.partition(':')
            sub.add_argument('--' + flag.rstrip('!'), required=flag.endswith('!'), **({'type': int} if kind == 'int' else {'choices': kind.split(',')} if kind else {}))
        if 'needs --execute' in text:
            sub.add_argument('--execute', action='store_true', help='Really submit')
    args = {k: v for k, v in vars(parser.parse_args(argv)).items() if v is not None}
    run, execute = COMMANDS[args.pop('command')][2], args.pop('execute', False)
    try:
        print(json.dumps(run(MarketClient(), args, execute), indent=2))
        return 0
    except AgentError as error:
        print(json.dumps(error.as_dict()), file=sys.stderr)
        return 2


if __name__ == '__main__':
    sys.exit(main())
