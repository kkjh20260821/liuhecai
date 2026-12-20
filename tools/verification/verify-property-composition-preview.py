"""Read-only deployed property previews; daily wagers and async jobs remain untouched."""
import datetime
import hashlib
import http.cookiejar
import json
import os
import pathlib
import re
import sys
import urllib.request

root=pathlib.Path(__file__).resolve().parents[2]
reports=root/'docs/verification'
state_path=root/'backend/runtime/preview-final-20261125.json'
baseline_path=reports/'property-composition-preview-baseline-20261128.json'

def snapshot():
    state=json.loads(state_path.read_text(encoding='utf-8-sig'))
    business={k:v for k,v in state.items() if k not in {'gateSessions','sessions','devices','clientDevices','authAttempts','identity'}}
    return {'businessDigest':hashlib.sha256(json.dumps(business,sort_keys=True,separators=(',',':'),ensure_ascii=False).encode()).hexdigest(),'nonAuthKeys':len(business),'counts':{k:len(state.get(k,[])) for k in ['orders','salespersons','feedback']}}

if '--capture-baseline' in sys.argv:
    value=snapshot();baseline_path.write_text(json.dumps(value,indent=2)+'\n',encoding='utf-8');print(json.dumps(value));sys.exit(0)
baseline=json.loads(baseline_path.read_text(encoding='utf-8'))
assert snapshot()==baseline
opener=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))

def call(path,body):
    request=urllib.request.Request('http://127.0.0.1:8896'+path,data=json.dumps(body).encode(),headers={'Content-Type':'application/json','Accept':'application/json'})
    with opener.open(request,timeout=15) as response:
        value=json.load(response);assert response.status==200 and value['code']=='0',path;return value['data']

logged_in=False
try:
    call('/api/auth/access',{'accessCode':os.getenv('DEMO_ACCESS_CODE','local-demo-gate')})
    call('/api/auth/login',{'username':os.getenv('DEMO_LOGIN','demo@example.test'),'password':os.getenv('DEMO_PASSWORD','ChangeMe_12345')});logged_in=True
    per_set=call('/api/bets/quick/preview',{'rawText':'特码红波蓝波各10'})
    assert per_set['betCount']==33 and per_set['totalAmount']==20 and per_set['selectionAmounts'][:17]==[0.59]*14+[0.58]*3
    trace=call('/api/bets/quick/trace',{'rawText':'特码红波蓝波各10'})
    assert trace['saveable'] and trace['parseResult']['clauses'][0]['amountScope']=='EACH_NUMBER_SET'
    per_number=call('/api/bets/quick/preview',{'rawText':'特码红波蓝波各数10'})
    assert per_number['betCount']==33 and per_number['totalAmount']==330
    package=call('/api/bets/quick/preview',{'rawText':'特码红波蓝波包10'})
    assert package['selectionAmounts']==[0.31]*10+[0.30]*23 and package['totalAmount']==10
    intersection=call('/api/bets/quick/trace',{'rawText':'特码红波大单各10'})
    assert intersection['saveable'] and intersection['executableTotal']==30 and [e['number'] for e in intersection['parseResult']['clauses'][0]['expandedNumbers']]==[29,35,45]
    for raw in ['特码红波蓝波各0.01','平码红波蓝波各10','二全中红波各10','特码'+'红波'*295+'各10']:
        invalid=call('/api/bets/quick/trace',{'rawText':raw});assert not invalid['saveable'] and not invalid['executable']
    version=re.search(r"public const VERSION='([^']+)'",(root/'backend/app/support/ParserRuleRuntime.php').read_text(encoding='utf-8')).group(1)
    assert per_set['parserIdentity']['engineVersion']==version
finally:
    if logged_in:call('/api/auth/logout',{})
after=snapshot();assert after==baseline
report={'observedAt':datetime.datetime.now(datetime.timezone.utc).isoformat(),'scope':'Local auth, quick preview/trace only; no task/order/settlement/export/statistics writes','engineVersion':version,'propertySetCount':33,'propertySetTotal':20,'perNumberTotal':330,'globalPackageTotal':10,'intersectionNumbers':[29,35,45],'invalidInputsBlocked':4,'businessDigestPreserved':True,'loggedOut':True,**after}
(reports/'property-composition-preview-20261128.json').write_text(json.dumps(report,indent=2)+'\n',encoding='utf-8');print(json.dumps(report))
