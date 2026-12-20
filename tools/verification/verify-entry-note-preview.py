"""Verify deployed note semantics without submitting daily task/order mutations."""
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
baseline_path=reports/'entry-note-preview-baseline-20261128.json'
state_path=root/'backend/runtime/preview-final-20261125.json'

def snapshot():
    state=json.loads(state_path.read_text(encoding='utf-8-sig'))
    business={k:v for k,v in state.items() if k not in {'gateSessions','sessions','devices','clientDevices','authAttempts','identity'}}
    return {'businessDigest':hashlib.sha256(json.dumps(business,sort_keys=True,separators=(',',':'),ensure_ascii=False).encode()).hexdigest(),'nonAuthKeys':len(business),'counts':{k:len(state.get(k,[])) for k in ['orders','salespersons','feedback']}}

if '--capture-baseline' in sys.argv:
    baseline=snapshot()
    baseline_path.write_text(json.dumps(baseline,indent=2)+'\n',encoding='utf-8')
    print(json.dumps(baseline))
    sys.exit(0)

baseline=json.loads(baseline_path.read_text(encoding='utf-8'))
assert snapshot()==baseline,'Daily business changed before preview verification'
opener=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))

def call(path,body=None):
    request=urllib.request.Request('http://127.0.0.1:8896'+path,data=None if body is None else json.dumps(body).encode(),headers={'Content-Type':'application/json','Accept':'application/json'})
    with opener.open(request,timeout=15) as response:
        value=json.load(response)
        assert response.status==200 and value['code']=='0',path
        return value['data']

logged_in=False
try:
    call('/api/auth/access',{'accessCode':os.getenv('DEMO_ACCESS_CODE','local-demo-gate')})
    call('/api/auth/login',{'username':os.getenv('DEMO_LOGIN','demo@example.test'),'password':os.getenv('DEMO_PASSWORD','ChangeMe_12345')})
    logged_in=True
    raw='特码01各10不要01各20'
    preview=call('/api/bets/quick/preview',{'rawText':raw})
    assert preview['numbers']==[1,1] and preview['selectionAmounts']==[10,20] and preview['totalAmount']==30
    trace=call('/api/bets/quick/trace',{'rawText':raw})
    assert trace['saveable'] and trace['executableTotal']==30 and len(trace['canonicalCommands'])==2
    assert trace['parseResult']['normalizationEdits'][0]['type']=='CONFIRMED_MANUAL_ENTRY_NOTE'
    choice=call('/api/bets/quick/trace',{'rawText':'特码01不要02各10'})
    assert choice['saveable'] and choice['executableBetCount']==2 and choice['executableTotal']==20
    for raw in ['特码01各10不要02','特码01 02不要02各10','特码01至05除03各10']:
        invalid=call('/api/bets/quick/trace',{'rawText':raw})
        assert not invalid['saveable'] and not invalid['executable'] and invalid['executableTotal']==0
    compound=call('/api/bets/quick/trace',{'rawText':'不要复式\n三中三01 02 03 04各10'})
    assert compound['saveable'] and compound['executableTotal']==40
    version=re.search(r"public const VERSION='([^']+)'",(root/'backend/app/support/ParserRuleRuntime.php').read_text(encoding='utf-8')).group(1)
    assert preview['parserIdentity']['engineVersion']==version
finally:
    if logged_in:call('/api/auth/logout',{})

after=snapshot()
assert after==baseline,'Daily business changed during preview-only verification'
report={'observedAt':datetime.datetime.now(datetime.timezone.utc).isoformat(),'scope':'Local auth, quick preview/trace only; no task/order/settlement/deletion/statistics writes','engineVersion':version,'independentPriceTotal':30,'internalNonduplicateTotal':20,'unsafeNotesBlocked':3,'compoundHeaderTotal':40,'businessDigestPreserved':True,'loggedOut':True,**after}
(reports/'entry-note-preview-20261128.json').write_text(json.dumps(report,indent=2)+'\n',encoding='utf-8')
print(json.dumps(report))
