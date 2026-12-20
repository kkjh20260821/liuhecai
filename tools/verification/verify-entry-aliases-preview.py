"""Local auth + read-only preview/trace, business digest preservation."""
import argparse
import datetime
import hashlib
import http.cookiejar
import json
import os
from pathlib import Path
import urllib.error
import urllib.request

root = Path(__file__).resolve().parents[2]
parser = argparse.ArgumentParser()
parser.add_argument('--capture-baseline', action='store_true')
args = parser.parse_args()
reports = root / 'docs/verification'


def snapshot():
    state = json.loads((root / 'backend/runtime/preview-final-20261125.json').read_text(encoding='utf-8-sig'))
    business = {key: value for key, value in state.items() if key not in {
        'gateSessions', 'sessions', 'devices', 'clientDevices', 'authAttempts', 'identity',
    }}
    digest = hashlib.sha256(json.dumps(business, sort_keys=True, separators=(',', ':'), ensure_ascii=False).encode()).hexdigest()
    assert digest == '6e38f1af6d8ff4ecf924ada9691e154bd579efd2bf6f99aa6f1de6067efda552'
    # Inspect every account partition and queue recursively without exposing identity/data.
    active = []
    def walk(value, key='root'):
        if isinstance(value, dict):
            if value.get('status') in ['PENDING', 'PROCESSING', 'PREVIEW', 'QUEUED', 'RUNNING'] and (
                    'taskId' in value or 'jobId' in value or 'operationType' in value):
                active.append(key)
            for name, item in value.items():
                walk(item, key + '/' + name)
        elif isinstance(value, list):
            for index, item in enumerate(value):
                walk(item, key + '/' + str(index))
    walk(business)
    assert not active, 'Active task remains; deployment cannot restart now'
    return {'businessDigest': digest, 'nonAuthKeys': len(business),
            'counts': {key: len(state[key]) for key in ['orders', 'salespersons', 'feedback']}, 'activeTasks': 0}


baseline = snapshot()
baseline_path = reports / 'entry-aliases-preview-baseline-20261128.json'
if args.capture_baseline:
    assert not baseline_path.exists(), 'Preserve existing baseline'
    baseline_path.write_text(json.dumps(baseline, indent=2) + '\n', encoding='utf-8')
    print(json.dumps(baseline))
    raise SystemExit(0)
assert baseline == json.loads(baseline_path.read_text(encoding='utf-8'))
opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))


def call(path, body):
    request = urllib.request.Request('http://127.0.0.1:8896' + path, data=json.dumps(body).encode(),
                                     headers={'Content-Type': 'application/json', 'Accept': 'application/json'})
    with opener.open(request, timeout=15) as response:
        result = json.load(response)
        assert response.status == 200 and str(result['code']) == '0', path
        return result['data']


logged_in = False
checks = []
try:
    call('/api/auth/access', {'accessCode': os.getenv('DEMO_ACCESS_CODE', 'local-demo-gate')})
    call('/api/auth/login', {'username': os.getenv('DEMO_LOGIN', 'demo@example.test'), 'password': os.getenv('DEMO_PASSWORD', 'ChangeMe_12345')})
    logged_in = True
    for raw, count, total in [('特吗01各10是02各20', 2, 30), ('三中三 复是01 02 03 04各10', 4, 40), ('复\n三中三01 02 03 04各10', 4, 40), ('三中三 复始01 02 03 04各10', 4, 40)]:
        preview = call('/api/bets/quick/preview', {'rawText': raw})
        trace = call('/api/bets/quick/trace', {'rawText': raw})
        assert preview['betCount'] == count and preview['totalAmount'] == total
        assert trace['saveable'] and trace['executableTotal'] == total
        assert trace['parserIdentity']['engineVersion'] == 'literal-mapped-runtime-20261128-v17'
        checks.append({'rawText': raw, 'betCount': count, 'total': total, 'normalizedText': trace['normalizedText']})
    for raw in ['三中三复始01 02 03 04各10', '特码01各10\n特吗02各20', '三中三01 02 03 04各10 复05 06 07 08各20']:
        trace = call('/api/bets/quick/trace', {'rawText': raw})
        assert not trace['saveable']
        try:
            call('/api/bets/quick/preview', {'rawText': raw})
            raise AssertionError('Unverified partial spelling unexpectedly accepted')
        except urllib.error.HTTPError as error:
            assert error.code in [400, 409, 422]
        checks.append({'rawText': raw, 'saveable': False})
finally:
    if logged_in:
        call('/api/auth/logout', {})
after = snapshot()
assert after == baseline
report = {'observedAt': datetime.datetime.now(datetime.timezone.utc).isoformat(),
          'scope': 'Local auth, read-only trace/preview; no task, order, settlement or statistics writes',
          'checks': checks, 'engineVersion': 'literal-mapped-runtime-20261128-v17',
          'traceVersion': 'local-trace-20261128-v20', 'businessDigestPreserved': True, 'loggedOut': True, **after}
(reports / 'entry-aliases-preview-20261128.json').write_text(json.dumps(report, indent=2, ensure_ascii=False) + '\n', encoding='utf-8')
print(json.dumps(report, ensure_ascii=False))
