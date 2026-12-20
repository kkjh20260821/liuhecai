"""GET current Vue modules and check daily business state; never create tasks or orders."""
import datetime
import hashlib
import json
import pathlib
import urllib.request

root=pathlib.Path(__file__).resolve().parents[2]
observations=[]
for relative,tokens in {
    'src/state/useWorkbenchViewport.js':['captureAnchor','onBeforeUpdate','syncFromScrollbar','ResizeObserver'],
    'src/components/OrderList.vue':['useWorkbenchViewport','tema-viewport-scrollbar','viewportScope'],
    'src/views/SalesView.vue':['viewport-scrollbar','viewport-scope'],
}.items():
    with urllib.request.urlopen('http://127.0.0.1:5180/'+relative,timeout=15) as response:
        content=response.read();assert response.status==200 and 'javascript' in response.headers['Content-Type']
    assert all(token in content.decode('utf-8') for token in tokens),relative
    observations.append({'module':relative,'servedSha256':hashlib.sha256(content).hexdigest(),'sourceSha256':hashlib.sha256((root/'frontend'/relative).read_bytes()).hexdigest(),'tokensPresent':True})
state=json.loads((root/'backend/runtime/preview-final-20261125.json').read_text(encoding='utf-8-sig'))
business={k:v for k,v in state.items() if k not in {'gateSessions','sessions','devices','clientDevices','authAttempts','identity'}}
digest=hashlib.sha256(json.dumps(business,sort_keys=True,separators=(',',':'),ensure_ascii=False).encode()).hexdigest()
assert digest=='6e38f1af6d8ff4ecf924ada9691e154bd579efd2bf6f99aa6f1de6067efda552'
counts={k:len(state[k]) for k in ['orders','salespersons','feedback']};assert counts=={'orders':28,'salespersons':12,'feedback':2}
report={'observedAt':datetime.datetime.now(datetime.timezone.utc).isoformat(),'scope':'GET Vite modules and read local preview state only; no auth or business writes','modules':observations,'businessDigest':digest,'nonAuthKeys':len(business),'counts':counts,'businessPreserved':True}
(root/'docs/verification/workbench-viewport-preview-20261128.json').write_text(json.dumps(report,indent=2)+'\n',encoding='utf-8')
print(json.dumps(report))
