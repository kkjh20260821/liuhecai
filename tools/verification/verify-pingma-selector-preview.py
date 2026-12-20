"""Read-only deployed alias/tail preview verification; preserves all daily business state."""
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


baseline = json.loads((reports / 'pingma-selector-preview-baseline-20261128.json').read_text(encoding='utf-8'))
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
    for raw, play, count, total in [('平码鼠各10', 'PING_TE_XIAO', 1, 10), ('平码鼠牛各肖10', 'PING_TE_XIAO', 2, 20),
                                     ('平码0尾各10', 'PING_MA', 4, 40), ('平码1尾01各10', 'PING_MA', 6, 60),
                                     ('平码012尾各10', 'PING_MA', 14, 140), ('平码1尾2尾10', 'PING_MA', 10, 10)]:
        preview = call('/api/bets/quick/preview', {'rawText': raw})
        assert (preview['playCode'], preview['betCount'], preview['totalAmount']) == (play, count, total)
        assert preview['parserIdentity']['engineVersion'] == 'literal-mapped-runtime-20261128-v14'
        checks.append({'rawText': raw, 'playCode': play, 'betCount': count, 'totalAmount': total})
    alias = call('/api/bets/quick/trace', {'rawText': '平码鼠各10 07各20'})
    assert [c['play'] for c in alias['parseResult']['clauses']] == ['PING_MA_XIAO', 'TE_MA'] and alias['saveable'] and alias['executableTotal'] == 30
    for raw in ['平码鼠07各10', '平码鼠1尾各10', '平码1尾2尾各尾10']:
        trace = call('/api/bets/quick/trace', {'rawText': raw})
        assert not trace['saveable'] and not trace['executable']
        try:
            call('/api/bets/quick/preview', {'rawText': raw})
            raise AssertionError('invalid mixed input unexpectedly accepted')
        except urllib.error.HTTPError as error:
            assert error.code in [400, 422]
    unknown = call('/api/bets/quick/trace', {'rawText': '平码生肖鼠各10'})
    assert not unknown['saveable'] and unknown['executableTotal'] == 10 and unknown['parseResult']['status'] == 'AMBIGUOUS'
finally:
    if logged_in:
        call('/api/auth/logout', {})

after = snapshot()
assert after == baseline
report = {'observedAt': datetime.datetime.now(datetime.timezone.utc).isoformat(), 'scope': 'Local auth, preview and trace only; no task/order/settlement/statistics writes',
          'checks': checks, 'numericFallbackPlay': alias['parseResult']['clauses'][1]['play'], 'invalidMixedInputsBlocked': 3,
          'unknownWordRemainsPending': True, 'engineVersion': 'literal-mapped-runtime-20261128-v14', 'businessDigestPreserved': True, 'loggedOut': True, **after}
(reports / 'pingma-selector-preview-20261128.json').write_text(json.dumps(report, indent=2, ensure_ascii=False) + '\n', encoding='utf-8')
print(json.dumps(report, ensure_ascii=False))
