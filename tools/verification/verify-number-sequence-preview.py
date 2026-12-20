"""Daily preview readback with a separately captured business-state baseline."""
import datetime
import hashlib
import http.cookiejar
import json
import os
import pathlib
import re
import sys
import urllib.request

root = pathlib.Path(__file__).resolve().parents[2]
report_dir = root / 'docs/verification'
baseline_path = report_dir / 'number-sequence-preview-baseline-20261128.json'
state_path = root / 'backend/runtime/preview-final-20261125.json'

def business_snapshot():
    state = json.loads(state_path.read_text(encoding='utf-8-sig'))
    excluded = {'gateSessions','sessions','devices','clientDevices','authAttempts','identity'}
    business = {k:v for k,v in state.items() if k not in excluded}
    partitions = [state, *state.get('accountBusiness', {}).values()]
    active = sum(t.get('status') in {'PENDING','PROCESSING','PREVIEW'} for partition in partitions for t in partition.get('quickTasks', {}).values())
    digest = hashlib.sha256(json.dumps(business,sort_keys=True,separators=(',',':'),ensure_ascii=False).encode()).hexdigest()
    return {'activeTasks':active,'accountPartitions':len(partitions),'businessDigest':digest,'nonAuthKeys':len(business),'counts':{k:len(state.get(k, [])) for k in ['orders','salespersons','feedback']}}

if '--capture-baseline' in sys.argv:
    baseline = business_snapshot()
    assert baseline['activeTasks'] == 0, 'Wait for all account queues before replacing the parser runtime'
    baseline_path.write_text(json.dumps(baseline,ensure_ascii=False,indent=2)+'\n',encoding='utf-8')
    print(json.dumps(baseline))
    sys.exit(0)

baseline = json.loads(baseline_path.read_text(encoding='utf-8'))
assert business_snapshot()['businessDigest'] == baseline['businessDigest'], 'Business state already differs from deployment baseline'
opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))

def call(path, body=None):
    request = urllib.request.Request('http://127.0.0.1:8896'+path,data=None if body is None else json.dumps(body).encode(),headers={'Content-Type':'application/json','Accept':'application/json'})
    with opener.open(request,timeout=15) as response:
        result = json.load(response)
        assert response.status == 200 and result['code'] == '0', path
        return result['data']

logged_in = False
try:
    call('/api/auth/access',{'accessCode':os.getenv('DEMO_ACCESS_CODE','local-demo-gate')})
    call('/api/auth/login',{'username':os.getenv('DEMO_LOGIN','demo@example.test'),'password':os.getenv('DEMO_PASSWORD','ChangeMe_12345')})
    logged_in = True
    raw = '特码01至03 02包十点零一 合计十点零一'
    preview = call('/api/bets/quick/preview',{'rawText':raw})
    assert preview['selectionAmounts'] == [2.51,2.50,2.50,2.50] and preview['totalAmount'] == 10.01
    traced = call('/api/bets/quick/trace',{'rawText':raw})
    assert traced['saveable'] and traced['executableTotal'] == 10.01 and traced['parseResult']['clauses'][0]['amountScope'] == 'PACKAGE_TOTAL'
    assert traced['parseResult']['clauses'][0]['unitAmount'] == 10.01
    unsupported = call('/api/bets/quick/trace',{'rawText':'三中三01 02 03 04包十点零一'})
    assert not unsupported['saveable'] and not unsupported['executable'] and unsupported['parseResult']['status'] == 'UNSUPPORTED'
    mismatch = call('/api/bets/quick/trace',{'rawText':'特码01 02 03包十 合计三十'})
    assert not mismatch['saveable'] and mismatch['executableTotal'] == 10 and mismatch['parseResult']['status'] == 'AMBIGUOUS'
    financial = call('/api/bets/quick/trace',{'rawText':'特码01各壹佰贰拾叁'})
    assert financial['saveable'] and financial['executableTotal'] == 123 and [e['type'] for e in financial['parseResult']['normalizationEdits']] == ['FINANCIAL_NUMERAL']*5
    invalid = call('/api/bets/quick/trace',{'rawText':'特码5001各10'})
    assert not invalid['saveable'] and not invalid['executable']
    compact = call('/api/bets/quick/trace',{'rawText':'特码010203各10'})
    assert compact['saveable'] and compact['executableBetCount'] == 3 and compact['parseResult']['warnings'][0]['type'] == 'EXECUTABLE_REVIEW'
    tails = call('/api/bets/quick/preview',{'rawText':'平特尾012尾各10'})
    assert tails['selections'] == ['0尾','1尾','2尾'] and tails['totalAmount'] == 30
    current_version = re.search(r"public const VERSION='([^']+)'",(root/'backend/app/support/ParserRuleRuntime.php').read_text(encoding='utf-8')).group(1)
    assert preview['parserIdentity']['engineVersion'] == current_version
finally:
    if logged_in:
        call('/api/auth/logout',{})

after = business_snapshot()
assert after['businessDigest'] == baseline['businessDigest'], 'Business state changed during read-only verification'
evidence = {'observedAt':datetime.datetime.now(datetime.timezone.utc).isoformat(),'scope':'Local preview/trace/authentication only; no task or order writes','engineVersion':current_version,'packageAmounts':preview['selectionAmounts'],'total':10.01,'tracePackageScope':True,'unsupportedPoolBlocked':True,'mismatchBlocked':True,'financialNumeralEdits':5,'compactCount':3,'tailCount':3,'invalidCompactBlocked':True,'businessDigestPreserved':True,**after,'loggedOut':True}
(report_dir/'number-sequence-preview-20261128.json').write_text(json.dumps(evidence,ensure_ascii=False,indent=2)+'\n',encoding='utf-8')
print(json.dumps(evidence,ensure_ascii=True))
