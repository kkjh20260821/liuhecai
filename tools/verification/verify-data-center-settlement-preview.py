"""Check daily dashboard read models; never submit wagers, settlement or cleanup."""
import datetime
import hashlib
import http.cookiejar
import json
import os
import pathlib
import sys
import urllib.parse
import urllib.request

root=pathlib.Path(__file__).resolve().parents[2]
reports=root/'docs/verification'
state_path=root/'backend/runtime/preview-final-20261125.json'
baseline_path=reports/'data-center-settlement-preview-baseline-20261128.json'

def snapshot():
    state=json.loads(state_path.read_text(encoding='utf-8-sig'))
    business={k:v for k,v in state.items() if k not in {'gateSessions','sessions','devices','clientDevices','authAttempts','identity'}}
    parts=[state,*state.get('accountBusiness',{}).values()]
    active=sum(t.get('status') in {'PENDING','PROCESSING','PREVIEW'} for part in parts for t in part.get('quickTasks',{}).values())
    return {'businessDigest':hashlib.sha256(json.dumps(business,sort_keys=True,separators=(',',':'),ensure_ascii=False).encode()).hexdigest(),'nonAuthKeys':len(business),'activeQuickTasks':active,'counts':{k:len(state.get(k,[])) for k in ['orders','salespersons','feedback']}}

if '--capture-baseline' in sys.argv:
    baseline=snapshot()
    assert baseline['activeQuickTasks']==0
    baseline_path.write_text(json.dumps(baseline,indent=2)+'\n',encoding='utf-8')
    print(json.dumps(baseline));sys.exit(0)

baseline=json.loads(baseline_path.read_text(encoding='utf-8'))
assert snapshot()['businessDigest']==baseline['businessDigest']
opener=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))

def call(path,body=None):
    request=urllib.request.Request('http://127.0.0.1:8896'+path,data=None if body is None else json.dumps(body).encode(),headers={'Content-Type':'application/json','Accept':'application/json'})
    with opener.open(request,timeout=15) as response:
        value=json.load(response)
        assert response.status==200 and value['code']=='0',path
        return value['data']

logged_in=False
checks=[]
try:
    call('/api/auth/access',{'accessCode':os.getenv('DEMO_ACCESS_CODE','local-demo-gate')})
    call('/api/auth/login',{'username':os.getenv('DEMO_LOGIN','demo@example.test'),'password':os.getenv('DEMO_PASSWORD','ChangeMe_12345')})
    logged_in=True
    for market in ['MACAU','HONGKONG']:
        query=urllib.parse.urlencode({'lotteryCode':market,'playCode':'TEMA','allSalespeople':'true'})
        out=call('/api/data-center/snapshot?'+query)
        result=out['settlement']
        assert result['basis']=='LOCAL_PERSISTED_REFERENCE_RECEIPTS' and result['sourceFormulaProven'] is False
        assert result['status']=='PENDING' and all(v is None for v in result['money'].values())
        assert out['riskAvailable'] is False and all(row['profitLoss'] is None and row['projectedProfitLoss'] is None for row in out['rows'])
        groups=call('/api/data-center/summary?'+query)
        assert len(groups)==8 and all(group['playerWinlose'] is None and group['grossAmount'] is None and group['netAmount'] is None for group in groups)
        details=call('/api/data-center/play-details?'+query)
        assert details['settlement']==result and details['scope']['settlementVerified'] is False
        numbers=call('/api/data-center/tema-numbers?'+query)
        assert len(numbers)==49 and all(row['remainingPayout'] is None for row in numbers)
        checks.append({'market':market,'status':result['status'],'sourceFormulaProven':False,'forecastUnavailable':True,'rowCount':result['rowCount']})
finally:
    if logged_in:call('/api/auth/logout',{})

after=snapshot()
assert after['businessDigest']==baseline['businessDigest']
report={'observedAt':datetime.datetime.now(datetime.timezone.utc).isoformat(),'scope':'Local authentication and GET snapshot/summary/details/numbers only; no wager, settlement, cleanup or analytics submission','businessDigestPreserved':True,'markets':checks,'loggedOut':True,**after}
(reports/'data-center-settlement-preview-20261128.json').write_text(json.dumps(report,indent=2)+'\n',encoding='utf-8')
print(json.dumps(report))
