"""Current loopback preview/trace readback; auth metadata only, no tasks/orders."""
import datetime
import hashlib
import http.cookiejar
import json
import os
import pathlib
import re
import urllib.request

root = pathlib.Path(__file__).resolve().parents[2]
state_path = root / 'backend/runtime/preview-final-20261125.json'
base = 'http://127.0.0.1:8896'
baseline = json.loads((root / 'docs/verification/compound-preview-baseline-20261127.json').read_text(encoding='utf-8'))
opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
def call(path, body=None):
    req = urllib.request.Request(base + path, data=None if body is None else json.dumps(body).encode(), headers={'Content-Type':'application/json','Accept':'application/json'})
    with opener.open(req, timeout=15) as response:
        result = json.load(response)
        assert response.status == 200 and result['code'] == '0', path
        return result['data']

logged_in = False
try:
    call('/api/auth/access', {'accessCode':os.getenv('DEMO_ACCESS_CODE','local-demo-gate')})
    call('/api/auth/login', {'username':os.getenv('DEMO_LOGIN','demo@example.test'),'password':os.getenv('DEMO_PASSWORD','ChangeMe_12345')})
    logged_in = True
    raw = '三中三 复式01 01 02 03 04各10'
    preview = call('/api/bets/quick/preview', {'rawText':raw})
    trace = call('/api/bets/quick/trace', {'rawText':raw})
    assert preview['betCount'] == 4 and preview['totalAmount'] == 40
    assert trace['saveable'] and trace['parseResult']['status'] == 'CONFIRMED'
    assert len(trace['parseResult']['clauses'][0]['selectors']) == 5
    assert trace['parseResult']['warnings'][0]['type'] == 'COMPOUND_POOL_DUPLICATE_REMOVED'
    expected_engine = re.search(r"public const VERSION='([^']+)'", (root / 'backend/app/support/ParserRuleRuntime.php').read_text(encoding='utf-8')).group(1)
    assert trace['parserIdentity']['engineVersion'] == expected_engine
    late = call('/api/bets/quick/trace', {'rawText':'三中三01 02 03 04各10 复式05 06 07 08各20'})
    assert not late['saveable'] and not late['executable'] and late['executableTotal'] == 0
    assert late['parseResult']['status'] == 'UNSUPPORTED' and len(late['parseResult']['clauses']) == 2
finally:
    if logged_in:
        call('/api/auth/logout', {})

state = json.loads(state_path.read_text(encoding='utf-8-sig'))
auth = {'gateSessions','sessions','devices','clientDevices','authAttempts','identity'}
business = {k:v for k,v in state.items() if k not in auth}
digest = hashlib.sha256(json.dumps(business,sort_keys=True,separators=(',',':'),ensure_ascii=False).encode()).hexdigest()
assert digest == baseline['businessDigest'], 'Existing business state changed'
evidence = {'observedAt':datetime.datetime.now(datetime.timezone.utc).isoformat(),'scope':'Local auth, preview/trace and logout only; no tasks/orders or source calls',
    'engineVersion':trace['parserIdentity']['engineVersion'],'declaredPool':{'betCount':4,'totalAmount':40,'status':'CONFIRMED','originalSelectorCount':5},
    'lateMarker':{'executable':False,'total':0,'status':'UNSUPPORTED','diagnosticClauses':2},'businessDigestPreserved':True,'nonAuthKeys':len(business),'counts':baseline['counts'],'loggedOut':True}
(root/'docs/verification/compound-preview-20261127.json').write_text(json.dumps(evidence,ensure_ascii=False,indent=2)+'\n',encoding='utf-8')
print(json.dumps(evidence,ensure_ascii=False))
