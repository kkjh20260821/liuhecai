"""Deployed combination preview/trace only. Does not enqueue or mutate business data."""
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


def snapshot():
    s = json.loads((root / 'backend/runtime/preview-final-20261125.json').read_text(encoding='utf-8-sig'))
    business = {k: v for k, v in s.items() if k not in {'gateSessions', 'sessions', 'devices', 'clientDevices', 'authAttempts', 'identity'}}
    return {'businessDigest': hashlib.sha256(json.dumps(business, sort_keys=True, separators=(',', ':'), ensure_ascii=False).encode()).hexdigest(),
            'nonAuthKeys': len(business), 'counts': {k: len(s[k]) for k in ['orders', 'salespersons', 'feedback']}}


baseline = json.loads((reports / 'conditional-combination-preview-baseline-20261128.json').read_text(encoding='utf-8'))
assert snapshot() == baseline
opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))


def call(path, body):
    req = urllib.request.Request('http://127.0.0.1:8896' + path, data=json.dumps(body).encode(), headers={'Content-Type': 'application/json'})
    with opener.open(req, timeout=15) as response:
        value = json.load(response)
        assert response.status == 200 and value['code'] == '0'
        return value['data']


logged_in = False
try:
    call('/api/auth/access', {'accessCode': os.getenv('DEMO_ACCESS_CODE', 'local-demo-gate')})
    call('/api/auth/login', {'username': os.getenv('DEMO_LOGIN', 'demo@example.test'), 'password': os.getenv('DEMO_PASSWORD', 'ChangeMe_12345')})
    logged_in = True
    checks = []
    for raw, play, count, total in [('三全中01 02 03各10', 'SAN_ZHONG_SAN', 1, 10), ('二全中1尾2尾各10', 'ER_ZHONG_ER', 1, 10),
                                     ('二全中鼠牛各10', 'XIAO_LIAN_2', 1, 10), ('二中二复式鼠牛各10', 'ER_ZHONG_ER', 28, 280),
                                     ('二中二复式鼠牛包10', 'ER_ZHONG_ER', 28, 10), ('四全中鼠牛虎兔各10', 'XIAO_LIAN_4', 1, 10)]:
        data = call('/api/bets/quick/preview', {'rawText': raw})
        assert (data['playCode'], data['betCount'], data['totalAmount']) == (play, count, total)
        assert data['parserIdentity']['engineVersion'] == 'literal-mapped-runtime-20261128-v15'
        checks.append({'rawText': raw, 'playCode': play, 'betCount': count, 'totalAmount': total})
    trace = call('/api/bets/quick/trace', {'rawText': '二全中鼠牛各10'})
    assert trace['parseResult']['status'] == 'AMBIGUOUS' and not trace['saveable']
    assert trace['parseResult']['clauses'][0]['reviewReason'] == 'CONDITIONAL_PLAY_ALIAS'
    package = call('/api/bets/quick/preview', {'rawText': '二中二复式鼠牛包10'})
    assert package['selectionAmounts'] == [0.36] * 20 + [0.35] * 8
    for raw in ['三全中1尾2尾3尾各10', '四全中01 02 03 04各10', '二全中0尾1尾各10']:
        try:
            call('/api/bets/quick/preview', {'rawText': raw})
            raise AssertionError('invalid conditional combination accepted')
        except urllib.error.HTTPError as error:
            assert error.code in [400, 422]
finally:
    if logged_in:
        call('/api/auth/logout', {})

after = snapshot()
assert after == baseline
report = {'observedAt': datetime.datetime.now(datetime.timezone.utc).isoformat(), 'scope': 'Local auth, preview/trace only; no task/order/settlement/statistics writes',
          'checks': checks, 'conditionalReviewEnforced': True, 'packageRemainderVerified': True, 'invalidInputsBlocked': 3,
          'engineVersion': 'literal-mapped-runtime-20261128-v15', 'businessDigestPreserved': True, 'loggedOut': True, **after}
(reports / 'conditional-combination-preview-20261128.json').write_text(json.dumps(report, indent=2, ensure_ascii=False) + '\n', encoding='utf-8')
print(json.dumps(report, ensure_ascii=False))
