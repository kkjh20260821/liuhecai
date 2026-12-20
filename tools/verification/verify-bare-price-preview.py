"""Read-only deployed price/trace verification; no orders or background jobs submitted."""
import datetime
import hashlib
import http.cookiejar
import json
import os
import pathlib
import urllib.error
import urllib.request

root = pathlib.Path(__file__).resolve().parents[2]
reports = root / 'docs/verification'
state_path = root / 'backend/runtime/preview-final-20261125.json'


def snapshot():
    state = json.loads(state_path.read_text(encoding='utf-8-sig'))
    business = {k: v for k, v in state.items() if k not in {'gateSessions', 'sessions', 'devices', 'clientDevices', 'authAttempts', 'identity'}}
    return {'businessDigest': hashlib.sha256(json.dumps(business, sort_keys=True, separators=(',', ':'), ensure_ascii=False).encode()).hexdigest(),
            'nonAuthKeys': len(business), 'counts': {k: len(state[k]) for k in ['orders', 'salespersons', 'feedback']}}


baseline = json.loads((reports / 'bare-price-preview-baseline-20261128.json').read_text(encoding='utf-8'))
assert snapshot() == baseline
opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))


def call(path, body):
    request = urllib.request.Request('http://127.0.0.1:8896' + path, data=json.dumps(body).encode(), headers={'Content-Type': 'application/json', 'Accept': 'application/json'})
    with opener.open(request, timeout=15) as response:
        value = json.load(response)
        assert response.status == 200 and value['code'] == '0', path
        return value['data']


logged_in = False
try:
    call('/api/auth/access', {'accessCode': os.getenv('DEMO_ACCESS_CODE', 'local-demo-gate')})
    call('/api/auth/login', {'username': os.getenv('DEMO_LOGIN', 'demo@example.test'), 'password': os.getenv('DEMO_PASSWORD', 'ChangeMe_12345')})
    logged_in = True
    checks = []
    for raw, count, total in [('特码红波10', 17, 10), ('特码红波10蓝波20', 33, 30), ('特码01 02 10', 2, 10), ('特码红波各10', 17, 170), ('平码01 02 10', 2, 20)]:
        preview = call('/api/bets/quick/preview', {'rawText': raw})
        assert preview['betCount'] == count and preview['totalAmount'] == total
        assert preview['parserIdentity']['engineVersion'] == 'literal-mapped-runtime-20261128-v13'
        checks.append({'rawText': raw, 'betCount': count, 'totalAmount': total})
    for raw, total in [('特码红波01各10', 1), ('特码红波10.01', 10)]:
        trace = call('/api/bets/quick/trace', {'rawText': raw})
        assert trace['parseResult']['status'] == 'AMBIGUOUS' and not trace['saveable'] and trace['executableTotal'] == total
        try:
            call('/api/bets/quick/preview', {'rawText': raw})
            raise AssertionError('partial input unexpectedly accepted')
        except urllib.error.HTTPError as error:
            assert error.code in [400, 422]
        checks.append({'rawText': raw, 'confirmedPartialAmount': total, 'saveable': False})
finally:
    if logged_in:
        call('/api/auth/logout', {})

after = snapshot()
assert after == baseline
report = {'observedAt': datetime.datetime.now(datetime.timezone.utc).isoformat(), 'scope': 'Local auth, preview and trace only; no task/order/settlement/statistics writes',
          'checks': checks, 'engineVersion': 'literal-mapped-runtime-20261128-v13', 'businessDigestPreserved': True, 'loggedOut': True, **after}
(reports / 'bare-price-preview-20261128.json').write_text(json.dumps(report, indent=2, ensure_ascii=False) + '\n', encoding='utf-8')
print(json.dumps(report, ensure_ascii=False))
