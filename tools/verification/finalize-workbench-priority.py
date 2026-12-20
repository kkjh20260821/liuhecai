"""Seal priority-refresh delivery only after source replay and required regressions."""
import datetime
import hashlib
import json
from pathlib import Path
import re
import urllib.request
import zipfile
root=Path(__file__).resolve().parents[2];reports=root/'docs/verification'
def read(name):return json.loads((reports/name).read_text(encoding='utf-8-sig'))
def write(name,data):(reports/name).write_text(json.dumps(data,ensure_ascii=False,indent=2)+'\n',encoding='utf-8')
logs={'workbench-priority-browser-20261128.txt':6,'workbench-priority-regression-workbench-viewport-20261128.txt':3,
      'workbench-priority-regression-workbench-20261128.txt':13,'workbench-priority-regression-orders-20261128.txt':4,
      'workbench-priority-regression-order-receipt-20261128.txt':2,'workbench-priority-regression-quick-20261128.txt':28}
for name,count in logs.items():assert re.search(r'\b'+str(count)+r' passed\b',(reports/name).read_text(encoding='utf-8-sig')),name
before=read('workbench-priority-before-20261128.json');after=read('workbench-priority-after-20261128.json');source=read('workbench-priority-source-replay-20261128.json')
assert before['firstPage']==1 and after['firstPage']==9 and after['requestPages']==[9,10,1,2,3,4,5,6,7,8]
assert after['rows']==500 and abs(after['anchorDelta'])<=1 and source['passed'] and len(source['cases'])==21
build=read('web-release-build-20261128.json');validation=read('web-release-validation-20261128.json');archive=Path(build['archive'])
assert validation['passed'] and validation['archiveSha256']==build['sha256'] and all(row['passed'] for row in validation['checks'])
assert hashlib.sha256(archive.read_bytes()).hexdigest()==build['sha256']
prior=root/'releases/dafuhao-web-20261128-025615.zip'
with zipfile.ZipFile(prior) as old,zipfile.ZipFile(archive) as new:
    prefix='dafuhao-web/'
    a={n[len(prefix):]:old.read(n) for n in old.namelist()};b={n[len(prefix):]:new.read(n) for n in new.namelist()}
    app=lambda n:n.startswith(('frontend/src/','backend/'))
    changed=sorted(n for n in a.keys()&b.keys() if app(n) and a[n]!=b[n]);added=sorted(n for n in b.keys()-a.keys() if app(n))
    assert changed==['frontend/src/components/OrderList.vue'] and added==['frontend/src/domain/workbenchRefresh.js']
    backend=[n for n in a if n.startswith('backend/')];assert all(a[n]==b[n] for n in backend)
clean=Path(validation['extractedRoot']).parent/'verification'
assert '# pass 211' in (clean/'unit.txt').read_text(encoding='utf-8')
assert '233 modules transformed' in (clean/'build.txt').read_text(encoding='utf-8')
served=[]
for relative,tokens in [('src/components/OrderList.vue',['collectPriorityRefresh','visibleWorkbenchPage']),('src/domain/workbenchRefresh.js',['Promise.all','WORKBENCH_REFRESH_CHANGED'])]:
    with urllib.request.urlopen('http://127.0.0.1:5180/'+relative,timeout=15) as response:content=response.read();assert response.status==200
    assert all(token in content.decode('utf-8') for token in tokens);served.append(relative)
with urllib.request.urlopen('http://127.0.0.1:8896/health',timeout=10) as response:assert response.status==200
state=json.loads((root/'backend/runtime/preview-final-20261125.json').read_text(encoding='utf-8-sig'))
business={k:v for k,v in state.items() if k not in {'gateSessions','sessions','devices','clientDevices','authAttempts','identity'}}
digest=hashlib.sha256(json.dumps(business,sort_keys=True,separators=(',',':'),ensure_ascii=False).encode()).hexdigest()
assert digest=='6e38f1af6d8ff4ecf924ada9691e154bd579efd2bf6f99aa6f1de6067efda552'
counts={k:len(state[k]) for k in ['orders','salespersons','feedback']};assert len(business)==37 and counts=={'orders':28,'salespersons':12,'feedback':2}
stamp=datetime.datetime.now(datetime.timezone.utc).isoformat()
summary={'generatedAt':stamp,'scope':'Current published source-aligned visible four-page batch prioritization for quiet workbench refresh;atomic local page merge',
    'contract':'docs/workbench-priority-refresh-contract.md','implementation':'docs/workbench-priority-refresh-implementation.md',
    'sourceReplay':'docs/verification/workbench-priority-source-replay-20261128.json','sourceCases':21,
    'before':before,'after':after,'baselineAnchorLimitation':'Initial baseline toggle used UI click scrolling;only its request ordering is comparative evidence',
    'newBrowserPassed':6,'regressionBrowserPassed':50,'logs':logs,'newUnits':8,'unitPassed':211,'buildModules':233,
    'productionChangedFiles':changed+added,'backendByteIdenticalFiles':len(backend),'schemaChanged':False,'migrations':25,'tables':84,
    'dailyPreview':{'businessDigest':digest,'keys':37,'counts':counts,'servedModules':served,'businessWrites':0},
    'sourceNetworkRequestsThisModule':0,'sourceBusinessWrites':0,'archive':str(archive),'sha256':build['sha256'],'files':build['files'],
    'archiveBytes':build['archiveBytes'],'cleanReleaseChecksPassed':len(validation['checks']),
    'limitations':['Current source multi-page endpoint adapted to existing local single-page API,not endpoint equivalence','Source replay fixes Qe true;actual local revision/access/summary guards tested independently','Remaining source refresh scheduler/admin changes and nonzero financial equivalence unproven']}
write('workbench-priority-summary-20261128.json',summary)
previous_summary=reports/'web-release-summary-stream-retry-20261128.json'
if not previous_summary.exists():previous_summary.write_bytes((reports/'web-release-summary-20261128.json').read_bytes())
write('web-release-summary-20261128.json',{'generatedAt':stamp,'archive':str(archive),'sha256':build['sha256'],'archiveBytes':build['archiveBytes'],'files':build['files'],
    'migrationFiles':25,'validationChecks':len(validation['checks']),'validationEvidence':archive.with_suffix('.validation.json').relative_to(root).as_posix(),
    'implementation':summary['implementation'],'unitPassed':211,'buildModules':233,'backendByteIdenticalFiles':len(backend),'previousArchive':str(prior),
    'dailyPreview':summary['dailyPreview'],'scope':summary['scope']+';source full-site/financial equivalence unproven'})
for relative in ['README.md','docs/web-delivery.md','docs/site-inventory.md','docs/feature-coverage-matrix.md','docs/completion-audit.md','docs/deployment.md']:
    path=root/relative;content=path.read_text(encoding='utf-8').replace('2026-11-28最新交付：[通知重连与当前源站复采]','2026-11-28此前交付：[通知重连与当前源站复采]',1)
    doc=summary['implementation'] if relative=='README.md' else './workbench-priority-refresh-implementation.md';package=archive.relative_to(root).as_posix() if relative=='README.md' else '../'+archive.relative_to(root).as_posix()
    paragraph=(f'2026-11-28最新交付：[工作台可见页优先刷新]({doc})按当前发布四页分组优先读取，500行第10页从先1改为先9/10，最终自然排序且锚点0px；版本/汇总冲突、失败、自动关闭和缩页不混合旧新金额。'
        f'源函数21组对照、新网页6/原阅读3/工作台13/订单4/实际回执2/快捷28通过；211单元/233模块构建及{len(validation["checks"])}项干净验包通过。'
        f'[源码运行ZIP]({package}){build["files"]}文件，2份前端生产文件变化，{len(backend)}份后端保持；25迁移/84表及日常37业务键/28单/12人员/2反馈保持。源其他调度/后台增量及非零财务等价仍未证明。')
    first,rest=content.split('\n',1);path.write_text(first+'\n\n'+paragraph+'\n'+rest,encoding='utf-8')
audit=read('goal-requirements-audit-2026-11-27.json');audit['generatedAt']=stamp
for row in audit['requirements']:
    for item in [summary['implementation'],summary['contract'],'docs/verification/workbench-priority-summary-20261128.json']:
        if item not in row['evidence']:row['evidence'].append(item)
audit['latestLocalVerification']=audit['latestVisiblePriorityDelivery']='docs/verification/workbench-priority-summary-20261128.json'
audit['overallStatus']='web_reconstruction_in_progress_source_equivalence_unproven';write('goal-requirements-audit-2026-11-27.json',audit)
with(root/summary['implementation']).open('a',encoding='utf-8') as output:output.write(f'\n## 最终验收\n\n源函数21组、新网页6项、原阅读3/工作台13/订单4/实际回执2/快捷28通过。干净包{len(validation["checks"])}项、211单元/233模块构建通过；{len(backend)}份后端保持，日常37业务键摘要、28单/12人员/2反馈保持。\n\n运行包：`{archive.name}`；SHA256：`{build["sha256"]}`。完整证据：`docs/verification/workbench-priority-summary-20261128.json`。\n')
print(json.dumps({'archive':str(archive),'sha256':build['sha256'],'newBrowserPassed':6,'unitPassed':211}))
