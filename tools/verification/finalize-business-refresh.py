"""Seal cross-tab business hints after actual browser flows and clean release checks."""
import datetime
import hashlib
import json
from pathlib import Path
import re
import urllib.request
import zipfile
root=Path(__file__).resolve().parents[2];reports=root/'docs/verification'
def read(name):return json.loads((reports/name).read_text(encoding='utf-8-sig'))
def write(name,value):(reports/name).write_text(json.dumps(value,ensure_ascii=False,indent=2)+'\n',encoding='utf-8')
logs={'business-refresh-browser-20261128.txt':7,'business-refresh-regression-workbench-scheduler-20261128.txt':5,
 'business-refresh-regression-manual-flow-20261128.txt':10,'business-refresh-regression-orders-20261128.txt':4,
 'business-refresh-regression-order-receipt-20261128.txt':2,'business-refresh-regression-quick-20261128.txt':4}
for name,count in logs.items():assert re.search(r'\b'+str(count)+r' passed\b',(reports/name).read_text(encoding='utf-8-sig')),name
before=read('business-refresh-before-20261128.json');after=read('business-refresh-after-20261128.json');source=read('business-refresh-source-replay-20261128.json')
assert before['advance']==0 and after['advance']==1 and before['stake']==after['stake']=='7.50'
assert source['passed'] and len(source['cases'])==3 and all(case['passed'] for case in source['cases'])
build=read('web-release-build-20261128.json');validation=read('web-release-validation-20261128.json');archive=Path(build['archive'])
assert validation['passed'] and validation['archiveSha256']==build['sha256'] and all(row['passed'] for row in validation['checks'])
assert hashlib.sha256(archive.read_bytes()).hexdigest()==build['sha256']
prior=root/'releases/dafuhao-web-20261128-032039.zip'
with zipfile.ZipFile(prior) as old,zipfile.ZipFile(archive) as new:
    prefix='dafuhao-web/';a={n[len(prefix):]:old.read(n) for n in old.namelist()};b={n[len(prefix):]:new.read(n) for n in new.namelist()}
    app=lambda n:n.startswith(('frontend/src/','backend/'))
    changed=sorted(n for n in a.keys()&b.keys() if app(n) and a[n]!=b[n]);added=sorted(n for n in b.keys()-a.keys() if app(n))
    assert changed==['frontend/src/api.js','frontend/src/components/OrderList.vue','frontend/src/views/SalesView.vue'] and added==['frontend/src/domain/businessRefresh.js']
    assert not [n for n in a.keys()-b.keys() if app(n)]
    backend=[n for n in a if n.startswith('backend/')];assert all(a[n]==b[n] for n in backend)
clean=Path(validation['extractedRoot']).parent/'verification'
assert '# pass 222' in (clean/'unit.txt').read_text(encoding='utf-8') and '235 modules transformed' in (clean/'build.txt').read_text(encoding='utf-8')
served=[]
for relative,tokens in [('src/api.js',['isBusinessMutation','publishBusinessRefresh']),('src/components/OrderList.vue',['subscribeBusinessRefresh','stopBusinessRefresh']),('src/views/SalesView.vue',['quickRecorded','publishBusinessRefresh']),('src/domain/businessRefresh.js',['BroadcastChannel','storage','refresh'])]:
    with urllib.request.urlopen('http://127.0.0.1:5180/'+relative,timeout=15) as response:content=response.read();assert response.status==200
    assert all(token in content.decode('utf-8') for token in tokens);served.append(relative)
with urllib.request.urlopen('http://127.0.0.1:8896/health',timeout=10) as response:assert response.status==200
state=json.loads((root/'backend/runtime/preview-final-20261125.json').read_text(encoding='utf-8-sig'))
business={k:v for k,v in state.items() if k not in {'gateSessions','sessions','devices','clientDevices','authAttempts','identity'}}
digest=hashlib.sha256(json.dumps(business,sort_keys=True,separators=(',',':'),ensure_ascii=False).encode()).hexdigest()
assert digest=='6e38f1af6d8ff4ecf924ada9691e154bd579efd2bf6f99aa6f1de6067efda552'
counts={k:len(state[k]) for k in ['orders','salespersons','feedback']};assert len(business)==37 and counts=={'orders':28,'salespersons':12,'feedback':2}
stamp=datetime.datetime.now(datetime.timezone.utc).isoformat()
summary={'generatedAt':stamp,'scope':'Same-origin browser business-change hints via native BroadcastChannel/storage,actual local order receipts;receiver scope guards retained',
 'contract':'docs/business-refresh-contract.md','implementation':'docs/business-refresh-implementation.md','sourceReplay':'docs/verification/business-refresh-source-replay-20261128.json',
 'sourceCases':3,'before':before,'after':after,'newBrowserPassed':7,'regressionPassed':25,'logs':logs,'newUnits':5,'unitPassed':222,'buildModules':235,
 'productionChangedFiles':changed+added,'backendByteIdenticalFiles':len(backend),'schemaChanged':False,'migrations':25,'tables':84,
 'dailyPreview':{'businessDigest':digest,'keys':37,'counts':counts,'servedModules':served,'businessWrites':0},
 'sourceNetworkRequests':0,'sourceBusinessWrites':0,'archive':str(archive),'sha256':build['sha256'],'files':build['files'],'archiveBytes':build['archiveBytes'],
 'cleanReleaseChecksPassed':len(validation['checks']),'limits':['Two tabs share an actual browser login;cross-context distinct-user messaging not claimed',
 'Notification bodies contain only refresh;authorization still enforced by HTTP reads','Auto-off visible two-page financial patch remains pending','Source full-site/nonzero financial equivalence unproven']}
write('business-refresh-summary-20261128.json',summary)
previous_summary=reports/'web-release-summary-workbench-scheduler-20261128.json'
if not previous_summary.exists():previous_summary.write_bytes((reports/'web-release-summary-20261128.json').read_bytes())
write('web-release-summary-20261128.json',{'generatedAt':stamp,'archive':str(archive),'sha256':build['sha256'],'archiveBytes':build['archiveBytes'],'files':build['files'],
 'migrationFiles':25,'validationChecks':len(validation['checks']),'validationEvidence':archive.with_suffix('.validation.json').relative_to(root).as_posix(),
 'implementation':summary['implementation'],'unitPassed':222,'buildModules':235,'backendByteIdenticalFiles':len(backend),'previousArchive':str(prior),
 'dailyPreview':summary['dailyPreview'],'scope':summary['scope']+';source full-site/financial equivalence unproven'})
for relative in ['README.md','docs/web-delivery.md','docs/site-inventory.md','docs/feature-coverage-matrix.md','docs/completion-audit.md','docs/deployment.md']:
    path=root/relative;content=path.read_text(encoding='utf-8').replace('2026-11-28最新交付：[工作台刷新调度与签名复核]','2026-11-28此前交付：[工作台刷新调度与签名复核]',1)
    doc=summary['implementation'] if relative=='README.md' else './business-refresh-implementation.md';package=archive.relative_to(root).as_posix() if relative=='README.md' else '../'+archive.relative_to(root).as_posix()
    paragraph=(f'2026-11-28最新交付：[网页跨标签业务提示]({doc})接通成功写入/快捷完成→固定无业务正文提示→其他标签提前自身签名读取，频道及storage回退可用；真实7.50元录单提示从0→1，表单12.34元逐注回读。'
       f'3组源闭包对照、新网页7/原调度5/手工10/订单4/实际回执2/快捷重点4通过；222单元/235模块构建和{len(validation["checks"])}项干净验包通过。'
       f'[源码运行ZIP]({package}){build["files"]}文件、4份前端生产文件变化、{len(backend)}份后端保持；25迁移/84表及日常37业务键/28单/12人员/2反馈保持。源自动关闭时可见金额patch及非零账务等价仍待完成。')
    first,rest=content.split('\n',1);path.write_text(first+'\n\n'+paragraph+'\n'+rest,encoding='utf-8')
audit=read('goal-requirements-audit-2026-11-27.json');audit['generatedAt']=stamp
for row in audit['requirements']:
    for item in [summary['contract'],summary['implementation'],'docs/verification/business-refresh-summary-20261128.json']:
        if item not in row['evidence']:row['evidence'].append(item)
audit['latestLocalVerification']=audit['latestBusinessRefreshDelivery']='docs/verification/business-refresh-summary-20261128.json'
audit['overallStatus']='web_reconstruction_in_progress_source_equivalence_unproven';write('goal-requirements-audit-2026-11-27.json',audit)
pending=read('workbench-scheduler-pending-20261128.json');pending['status']='Scheduler/checkpoint and native cross-tab hints delivered;auto-off visible-money patch remains pending';pending['crossTabImplementation']=summary['implementation'];write('workbench-scheduler-pending-20261128.json',pending)
with(root/summary['implementation']).open('a',encoding='utf-8') as output:output.write(f'\n## 最终验收\n\n源闭包3组、新网页7、原调度5/手工10/订单4/实际回执2/快捷重点4通过；222单元、235模块构建、{len(validation["checks"])}项干净包验收通过。{len(backend)}份后端保持，日常37业务键摘要、28单/12人员/2反馈保持。\n\n运行包：`{archive.name}`；SHA256：`{build["sha256"]}`。证据：`docs/verification/business-refresh-summary-20261128.json`。\n')
print(json.dumps({'archive':str(archive),'sha256':build['sha256'],'newBrowserPassed':7,'unitPassed':222}))
