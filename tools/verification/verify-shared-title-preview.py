"""Local login, preview/trace computation and logout. Never creates a task/order."""
import datetime
import hashlib
import http.cookiejar
import json
import os
import pathlib
import re
import urllib.error
import urllib.request

root = pathlib.Path(__file__).resolve().parents[2]
state_path = root / 'backend/runtime/preview-final-20261125.json'
base = 'http://127.0.0.1:8896'
baseline = json.loads((root / 'docs/verification/shared-title-preview-baseline-20261127.json').read_text(encoding='utf-8'))
jar = http.cookiejar.CookieJar()
opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar))

def call(path, body=None):
    request = urllib.request.Request(base + path, data=None if body is None else json.dumps(body).encode(),
        headers={'Content-Type': 'application/json', 'Accept': 'application/json'})
    with opener.open(request, timeout=15) as response:
        payload = json.load(response)
        assert response.status == 200 and payload['code'] == '0', path
        return payload['data']

logged_in = False
try:
    call('/api/auth/access', {'accessCode': os.getenv('DEMO_ACCESS_CODE', 'local-demo-gate')})
    call('/api/auth/login', {'username': os.getenv('DEMO_LOGIN', 'demo@example.test'), 'password': os.getenv('DEMO_PASSWORD', 'ChangeMe_12345')})
    logged_in = True
    raw = '澳门\n特码 01各10\n香港\n三中三\n02 03 04各20'
    preview = call('/api/bets/quick/preview', {'rawText': raw, 'fallbackLotteryCode': 'MACAU', 'autoRegionDetect': True})
    assert preview['betCount'] == 2 and preview['totalAmount'] == 30
    assert set(preview['bookingIssues']) == {'MACAU', 'HONG_KONG'}
    trace = call('/api/bets/quick/trace', {'rawText': raw})
    assert trace['saveable'] and trace['parseResult']['status'] == 'CONFIRMED'
    assert [(c['region'], c['play'], c['totalAmount']) for c in trace['parseResult']['clauses']] == [('MACAU', 'TE_MA', 10), ('HONG_KONG', 'SAN_ZHONG_SAN', 20)]
    current_engine = re.search(r"public const VERSION='([^']+)'", (root / 'backend/app/support/ParserRuleRuntime.php').read_text(encoding='utf-8')).group(1)
    assert trace['parserIdentity']['engineVersion'] == current_engine
finally:
    if logged_in:
        call('/api/auth/logout', {})

after = json.loads(state_path.read_text(encoding='utf-8-sig'))
auth_keys = {'gateSessions', 'sessions', 'devices', 'clientDevices', 'authAttempts', 'identity'}
business = {k: v for k, v in after.items() if k not in auth_keys}
digest = hashlib.sha256(json.dumps(business, sort_keys=True, separators=(',', ':'), ensure_ascii=False).encode()).hexdigest()
assert digest == baseline['businessDigest'], 'Existing business state changed'
evidence = {'observedAt': datetime.datetime.now(datetime.timezone.utc).isoformat(), 'base': base,
    'scope': 'Local auth plus read-only preview/trace and logout; no source calls, tasks or orders',
    'engineVersion': trace['parserIdentity']['engineVersion'], 'preview': {'betCount': 2, 'totalAmount': 30, 'markets': sorted(preview['bookingIssues'])},
    'trace': {'status': 'CONFIRMED', 'clauses': len(trace['parseResult']['clauses']), 'saveable': True},
    'businessDigestPreserved': True, 'nonAuthKeys': len(business), 'counts': baseline['counts'], 'loggedOut': True}
(root / 'docs/verification/shared-title-preview-20261127.json').write_text(json.dumps(evidence, ensure_ascii=False, indent=2) + '\n', encoding='utf-8')
print(json.dumps(evidence, ensure_ascii=False))
