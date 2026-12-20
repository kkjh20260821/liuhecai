"""Current local declaration computation readback; never enqueue or save an order."""
import datetime
import hashlib
import http.cookiejar
import json
import os
import pathlib
import re
import urllib.request

root = pathlib.Path(__file__).resolve().parents[2]
base = 'http://127.0.0.1:8896'
baseline = json.loads((root / 'docs/verification/declared-total-preview-baseline-20261127.json').read_text(encoding='utf-8'))
opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
def call(path, body=None):
    request = urllib.request.Request(base + path, data=None if body is None else json.dumps(body).encode(), headers={'Content-Type':'application/json','Accept':'application/json'})
    with opener.open(request, timeout=15) as response:
        payload = json.load(response)
        assert response.status == 200 and payload['code'] == '0', path
        return payload['data']

logged_in = False
try:
    call('/api/auth/access', {'accessCode':os.getenv('DEMO_ACCESS_CODE','local-demo-gate')})
    call('/api/auth/login', {'username':os.getenv('DEMO_LOGIN','demo@example.test'),'password':os.getenv('DEMO_PASSWORD','ChangeMe_12345')})
    logged_in = True
    match = call('/api/bets/quick/trace', {'rawText':'特码01各0.1 02各0.2 合计0.30'})
    assert match['saveable'] and match['parseResult']['status'] == 'CONFIRMED' and match['executableTotal'] == 0.3
    assert match['parseResult']['clauses'][-1]['declaredTotal']['checks'][0]['matched']
    mismatch = call('/api/bets/quick/trace', {'rawText':'特码01各0.1 02各0.2 合计0.31'})
    assert not mismatch['saveable'] and mismatch['parseResult']['status'] == 'AMBIGUOUS' and mismatch['executableTotal'] == 0.3
    assert mismatch['parseResult']['clauses'][-1]['declaredTotalMatched'] is False
    preview = call('/api/bets/quick/preview', {'rawText':'特码01各0.1 02各0.2 合计0.31'})
    assert preview['betCount'] == 2 and preview['totalAmount'] == 0.3
    assert match['parserIdentity']['engineVersion'] == re.search(r"public const VERSION='([^']+)'", (root/'backend/app/support/ParserRuleRuntime.php').read_text(encoding='utf-8')).group(1)
finally:
    if logged_in:
        call('/api/auth/logout', {})

state = json.loads((root / 'backend/runtime/preview-final-20261125.json').read_text(encoding='utf-8-sig'))
excluded = {'gateSessions','sessions','devices','clientDevices','authAttempts','identity'}
business = {k:v for k,v in state.items() if k not in excluded}
digest = hashlib.sha256(json.dumps(business,sort_keys=True,separators=(',',':'),ensure_ascii=False).encode()).hexdigest()
assert digest == baseline['businessDigest'], 'Existing business state changed'
evidence = {'observedAt':datetime.datetime.now(datetime.timezone.utc).isoformat(),'scope':'Local authentication, preview/trace and logout; no source, tasks or order writes','engineVersion':match['parserIdentity']['engineVersion'],
    'matched':{'status':'CONFIRMED','saveable':True,'total':0.3},'mismatch':{'status':'AMBIGUOUS','saveable':False,'total':0.3},'previewPreservesComputedAmount':True,
    'businessDigestPreserved':True,'nonAuthKeys':len(business),'counts':baseline['counts'],'loggedOut':True}
(root / 'docs/verification/declared-total-preview-20261127.json').write_text(json.dumps(evidence,ensure_ascii=False,indent=2)+'\n',encoding='utf-8')
print(json.dumps(evidence,ensure_ascii=False))
