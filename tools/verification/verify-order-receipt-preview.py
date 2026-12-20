"""Read daily order/performance projections without submitting financial or export jobs."""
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
baseline_path=reports/'order-receipt-preview-baseline-20261128.json'

def snapshot():
    state=json.loads(state_path.read_text(encoding='utf-8-sig'))
    business={k:v for k,v in state.items() if k not in {'gateSessions','sessions','devices','clientDevices','authAttempts','identity'}}
    return {'businessDigest':hashlib.sha256(json.dumps(business,sort_keys=True,separators=(',',':'),ensure_ascii=False).encode()).hexdigest(),'nonAuthKeys':len(business),'counts':{k:len(state.get(k,[])) for k in ['orders','salespersons','feedback']}}

if '--capture-baseline' in sys.argv:
    value=snapshot();baseline_path.write_text(json.dumps(value,indent=2)+'\n',encoding='utf-8');print(json.dumps(value));sys.exit(0)
baseline=json.loads(baseline_path.read_text(encoding='utf-8'))
assert snapshot()==baseline
opener=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))

def call(path,body=None):
    request=urllib.request.Request('http://127.0.0.1:8896'+path,data=None if body is None else json.dumps(body).encode(),headers={'Content-Type':'application/json','Accept':'application/json'})
    with opener.open(request,timeout=15) as response:
        value=json.load(response);assert response.status==200 and value['code']=='0',path;return value['data']

logged_in=False;markets=[]
try:
    call('/api/auth/access',{'accessCode':os.getenv('DEMO_ACCESS_CODE','local-demo-gate')})
    call('/api/auth/login',{'username':os.getenv('DEMO_LOGIN','demo@example.test'),'password':os.getenv('DEMO_PASSWORD','ChangeMe_12345')});logged_in=True
    for market in ['MACAU','HONGKONG']:
        listing=call('/api/bets/tema?'+urllib.parse.urlencode({'lotteryCode':market,'pageSize':200,'allSalespeople':'true'}))
        assert not listing['hasMore'] and all(row['status']=='RECORDED' and row['win'] is None and row['settlement'] is None for row in listing['items'])
        if listing['items']:
            assert listing['summary']['win'] is None and listing['summary']['settlement'] is None
            items=call('/api/bets/tema/'+listing['items'][0]['id']+'/items');assert all(item['winAmount'] is None and item['resultStatus']=='PENDING' for item in items)
        markets.append({'market':market,'visibleOrders':len(listing['items']),'pendingPreserved':True})
    today=datetime.datetime.now(datetime.timezone(datetime.timedelta(hours=8))).date().isoformat()
    performance=call('/api/bets/tema/salesperson-report?date='+today)
    assert performance['date']==today and performance['scope']['sourceScopeKnown'] is False
finally:
    if logged_in:call('/api/auth/logout',{})
after=snapshot();assert after==baseline
report={'observedAt':datetime.datetime.now(datetime.timezone.utc).isoformat(),'scope':'Local auth and order list/items/performance GET only; no order/settlement/export registration/statistics writes','markets':markets,'performanceDate':today,'performanceRows':len(performance['rows']),'sourceScopeKnown':False,'businessDigestPreserved':True,'loggedOut':True,**after}
(reports/'order-receipt-preview-20261128.json').write_text(json.dumps(report,indent=2)+'\n',encoding='utf-8');print(json.dumps(report))
