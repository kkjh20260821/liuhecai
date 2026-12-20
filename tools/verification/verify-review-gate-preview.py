"""Read-only deployment check; worker writes are tested in isolated JSON, SQL and HTTP fixtures."""
import datetime
import hashlib
import http.cookiejar
import json
import os
import pathlib
import urllib.request

root = pathlib.Path(__file__).resolve().parents[2]
reports = root / 'docs/verification'


def snapshot():
    state = json.loads((root / 'backend/runtime/preview-final-20261125.json').read_text(encoding='utf-8-sig'))
    business = {k: v for k, v in state.items() if k not in {'gateSessions', 'sessions', 'devices', 'clientDevices', 'authAttempts', 'identity'}}
    return {'businessDigest': hashlib.sha256(json.dumps(business, sort_keys=True, separators=(',', ':'), ensure_ascii=False).encode()).hexdigest(),
            'nonAuthKeys': len(business), 'counts': {k: len(state[k]) for k in ['orders', 'salespersons', 'feedback']}}


baseline = json.loads((reports / 'review-gate-preview-baseline-20261128.json').read_text(encoding='utf-8'))
assert snapshot() == baseline
opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))


def call(path, data):
    request = urllib.request.Request('http://127.0.0.1:8896' + path, data=json.dumps(data).encode(), headers={'Content-Type': 'application/json'})
    with opener.open(request, timeout=15) as response:
        value = json.load(response)
        assert response.status == 200 and value['code'] == '0'
        return value['data']


logged_in = False
try:
    call('/api/auth/access', {'accessCode': os.getenv('DEMO_ACCESS_CODE', 'local-demo-gate')})
    call('/api/auth/login', {'username': os.getenv('DEMO_LOGIN', 'demo@example.test'), 'password': os.getenv('DEMO_PASSWORD', 'ChangeMe_12345')})
    logged_in = True
    observations = []
    for raw, count, amount, confirmed in [('三中三01 02 03 04各10', 4, 40, False), ('二肖连鼠牛虎各10', 3, 30, False),
                                         ('三中三复式01 02 03 04各10', 4, 40, True), ('三中三01拖02 03 04各10', 3, 30, True),
                                         ('三中三01 02 03各10 02 03 04各20', 2, 30, True)]:
        quote = call('/api/bets/quick/preview', {'rawText': raw})
        trace = call('/api/bets/quick/trace', {'rawText': raw})
        assert (quote['betCount'], quote['totalAmount']) == (count, amount)
        assert quote['parserIdentity']['engineVersion'] == 'literal-mapped-runtime-20261128-v16'
        assert (trace['executableBetCount'], trace['executableTotal'], trace['saveable']) == (count, amount, confirmed)
        assert trace['parseResult']['status'] == ('CONFIRMED' if confirmed else 'AMBIGUOUS')
        observations.append({'rawText': raw, 'betCount': count, 'totalAmount': amount, 'saveable': confirmed})
finally:
    if logged_in:
        call('/api/auth/logout', {})

after = snapshot()
assert after == baseline
report = {'observedAt': datetime.datetime.now(datetime.timezone.utc).isoformat(), 'scope': 'Local authentication, preview and trace only; no order/task/statistics/settlement writes',
          'engineVersion': 'literal-mapped-runtime-20261128-v16', 'observations': observations, 'businessDigestPreserved': True, 'loggedOut': True, **after}
(reports / 'review-gate-preview-20261128.json').write_text(json.dumps(report, indent=2, ensure_ascii=False) + '\n', encoding='utf-8')
print(json.dumps(report, ensure_ascii=False))
