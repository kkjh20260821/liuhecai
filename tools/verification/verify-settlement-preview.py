"""Local authenticated reference settlement readback; never records or settles an order."""
import datetime
import decimal
import hashlib
import http.cookiejar
import json
import os
import pathlib
import sys
import urllib.request

root = pathlib.Path(__file__).resolve().parents[2]
reports = root / 'docs/verification'
baseline_path = reports / 'settlement-preview-baseline-20261127.json'

def snapshot():
    state = json.loads((root/'backend/runtime/preview-final-20261125.json').read_text(encoding='utf-8-sig'))
    excluded = {'gateSessions','sessions','devices','clientDevices','authAttempts','identity'}
    business = {k:v for k,v in state.items() if k not in excluded}
    parts = [state,*state.get('accountBusiness',{}).values()]
    active = sum(t.get('status') in {'PENDING','PROCESSING','PREVIEW'} for p in parts for t in p.get('quickTasks',{}).values())
    digest = hashlib.sha256(json.dumps(business,sort_keys=True,separators=(',',':'),ensure_ascii=False).encode()).hexdigest()
    return {'activeTasks':active,'businessDigest':digest,'nonAuthKeys':len(business),'counts':{k:len(state.get(k,[])) for k in ['orders','salespersons','feedback']}}

if '--capture-baseline' in sys.argv:
    before = snapshot()
    assert before['activeTasks'] == 0, 'Wait for all account queues before backend replacement'
    baseline_path.write_text(json.dumps(before,ensure_ascii=False,indent=2)+'\n',encoding='utf-8')
    print(json.dumps(before))
    sys.exit(0)

baseline = json.loads(baseline_path.read_text(encoding='utf-8'))
assert snapshot()['businessDigest'] == baseline['businessDigest'], 'Business state differs before readback'
opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))

def call(path,body=None):
    request = urllib.request.Request('http://127.0.0.1:8896'+path,data=None if body is None else json.dumps(body).encode(),headers={'Content-Type':'application/json','Accept':'application/json'})
    with opener.open(request,timeout=15) as response:
        payload = json.load(response)
        assert response.status == 200 and payload['code'] == '0', path
        return payload['data']

logged_in = False
try:
    call('/api/auth/access',{'accessCode':os.getenv('DEMO_ACCESS_CODE','local-demo-gate')})
    call('/api/auth/login',{'username':os.getenv('DEMO_LOGIN','demo@example.test'),'password':os.getenv('DEMO_PASSWORD','ChangeMe_12345')})
    logged_in = True
    issue = call('/api/current-issue?lotteryCode=MACAU')['current']
    rows = call('/api/bets/tema?lotteryCode=MACAU&issueNumber='+issue)['items']
    context = None
    for row in rows[:3]:
        candidate = call('/api/bets/tema/'+row['id']+'/settlement-context')
        terms = candidate['terms']
        if terms.get('oddsA') is not None and terms.get('shareRate') is not None and isinstance(terms.get('rebateEnabled'),bool):
            context = candidate
            break
    assert context is not None, 'No existing visible order with complete original terms; no fixture will be created'
    path = '/api/bets/tema/'+context['orderId']
    original = call(path+'/items')
    result = call(path+'/settlement-preview',{'expectedRevision':context['orderRevision'],'modelVersion':context['modelVersion'],'drawMode':'MANUAL','numbers':[1,2,3,4,5,10,7],'oddsMode':'GROSS'})
    assert result['orderRevision'] == context['orderRevision'] and result['configSnapshotHash'] == context['configSnapshotHash']
    assert result['sourceSettlementProven'] is False and result['mode'] == 'REFERENCE_CALCULATION'
    assert result['betCount'] == len(context['itemIds']) and [i['itemId'] for i in result['items']] == context['itemIds']
    for key,value in result['money'].items():
        assert isinstance(result['totals'][key+'Cents'],str)
        assert decimal.Decimal(value)*100 == int(result['totals'][key+'Cents'])
    totals = {k:int(v) for k,v in result['totals'].items()}
    assert totals['playerNetCents']+totals['operatorNetCents'] == 0
    assert totals['allocatedShareCents']+totals['retainedCents'] == totals['operatorNetCents']
    assert call(path+'/items') == original, 'Preview changed original item snapshot'
finally:
    if logged_in:
        call('/api/auth/logout',{})

after = snapshot()
assert after['businessDigest'] == baseline['businessDigest'], 'Preview changed authoritative business state'
evidence = {'observedAt':datetime.datetime.now(datetime.timezone.utc).isoformat(),'scope':'Read-only local existing-order context and manual reference preview; authentication only persists session metadata',
    'modelVersion':result['modelVersion'],'betCount':result['betCount'],'money':result['money'],'centStringsVerified':True,'originalItemsUnchanged':True,'sourceSettlementProven':False,'businessDigestPreserved':True,**after,'loggedOut':True}
(reports/'settlement-preview-readback-20261127.json').write_text(json.dumps(evidence,ensure_ascii=False,indent=2)+'\n',encoding='utf-8')
print(json.dumps(evidence,ensure_ascii=True))
