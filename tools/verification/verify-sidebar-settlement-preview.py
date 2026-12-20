"""Check the daily sidebar GET model without recording, reviewing or settling any order."""
import collections
import datetime
import decimal
import hashlib
import http.cookiejar
import json
import os
import pathlib
import sys
import urllib.error
import urllib.request

root=pathlib.Path(__file__).resolve().parents[2]
reports=root/'docs/verification'
state_path=root/'backend/runtime/preview-final-20261125.json'
baseline_path=reports/'sidebar-settlement-preview-baseline-20261128.json'

def snapshot():
    state=json.loads(state_path.read_text(encoding='utf-8-sig'))
    business={k:v for k,v in state.items() if k not in {'gateSessions','sessions','devices','clientDevices','authAttempts','identity'}}
    buckets=[state,*state.get('accountBusiness',{}).values()]
    active=sum(t.get('status') in {'PENDING','PROCESSING','PREVIEW','QUEUED','RUNNING'} for b in buckets for t in b.get('quickTasks',{}).values())
    active+=sum(t.get('status') in {'QUEUED','RUNNING'} for t in state.get('settlementOperations',{}).values())
    return {'businessDigest':hashlib.sha256(json.dumps(business,sort_keys=True,separators=(',',':'),ensure_ascii=False).encode()).hexdigest(),'nonAuthKeys':len(business),'activeTasks':active,'counts':{k:len(state.get(k,[])) for k in ['orders','salespersons','feedback']}}

if '--capture-baseline' in sys.argv:
    baseline=snapshot();assert not baseline['activeTasks']
    baseline_path.write_text(json.dumps(baseline,indent=2)+'\n',encoding='utf-8');print(json.dumps(baseline));sys.exit(0)

baseline=json.loads(baseline_path.read_text(encoding='utf-8'));assert snapshot()['businessDigest']==baseline['businessDigest']
opener=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
def call(path,body=None):
    request=urllib.request.Request('http://127.0.0.1:8896'+path,data=None if body is None else json.dumps(body).encode(),headers={'Accept':'application/json','Content-Type':'application/json'})
    try:
        with opener.open(request,timeout=15) as response:return response.status,json.load(response),response.headers.get('Cache-Control')
    except urllib.error.HTTPError as error:return error.code,json.load(error),error.headers.get('Cache-Control')

checks=[];logged_in=False
try:
    assert call('/api/bets/settlements?lotteryCode=MACAU&issueNumber=2026801')[0]==401
    assert call('/api/auth/access',{'accessCode':os.getenv('DEMO_ACCESS_CODE','local-demo-gate')})[0]==200
    assert call('/api/auth/login',{'username':os.getenv('DEMO_LOGIN','demo@example.test'),'password':os.getenv('DEMO_PASSWORD','ChangeMe_12345')})[0]==200;logged_in=True
    state=json.loads(state_path.read_text(encoding='utf-8-sig'));owner=state.get('identity',{}).get('id','demo-account')
    for market in ['MACAU','HONGKONG']:
        status,context,_=call('/api/current-issue?lotteryCode='+market);assert status==200;issue=context['data']['current']
        status,result,cache=call('/api/bets/settlements?lotteryCode='+market+'&issueNumber='+issue);assert status==200 and result['code']=='0' and cache=='no-store';rows=result['data'];assert isinstance(rows,list) and rows
        ids=[row['salespersonId'] for row in rows];assert len(set(ids))==len(ids) and 'manager' in ids
        orders=[o for o in state['orders'] if o.get('ownerId','demo-account')==owner and o.get('status')!='DELETED' and o.get('lotteryCode','MACAU')==market and o.get('issueNumber')==issue]
        limit=rows[0]['scope']['orderViewLimit'];orders=list(reversed(orders))[:limit] if limit is not None else orders
        for row in rows:
            assert row['lotteryCode']==market and row['issueNumber']==issue and row['scope']['sourceFormulaProven'] is False
            group=[o for o in orders if str(o.get('salespersonId','manager'))==row['salespersonId']]
            assert row['orderCount']==len(group)
            pending=sum(o.get('status')!='SETTLED' for o in group);assert row['pendingOrderCount']==pending
            if pending:assert row['settlement'] is None and row['status']=='PENDING'
            elif not group:assert row['settlement']=='0.00' and row['status']=='EMPTY'
            elif row['settlement'] is not None:assert decimal.Decimal(row['settlement'])==sum((decimal.Decimal(o['settlementAmount']) for o in group),decimal.Decimal(0))
        checks.append({'lotteryCode':market,'rowCount':len(rows),'statuses':dict(collections.Counter(r['status'] for r in rows)),'noStore':cache=='no-store'})
finally:
    if logged_in:assert call('/api/auth/logout',{})[0]==200

after=snapshot();assert after['businessDigest']==baseline['businessDigest']
report={'observedAt':datetime.datetime.now(datetime.timezone.utc).isoformat(),'scope':'Local auth lifecycle and current-issue/sidebar GET only; no new wager, policy, review, settlement or undo','anonymousStatus':401,'checks':checks,'businessDigestPreserved':True,**after}
(reports/'sidebar-settlement-preview-20261128.json').write_text(json.dumps(report,indent=2)+'\n',encoding='utf-8');print(json.dumps(report))
