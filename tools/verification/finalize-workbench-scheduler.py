"""Seal current-source scheduler alignment after focused browser and packaged checks."""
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
logs={'workbench-scheduler-browser-20261128.txt':5,'workbench-scheduler-regression-workbench-20261128.txt':13,
      'workbench-scheduler-regression-workbench-priority-20261128.txt':6,'workbench-scheduler-regression-workbench-viewport-20261128.txt':3,
      'workbench-scheduler-regression-order-receipt-20261128.txt':2,'workbench-scheduler-regression-quick-20261128.txt':4}
for name,count in logs.items():assert re.search(r'\b'+str(count)+r' passed\b',(reports/name).read_text(encoding='utf-8-sig')),name
before=read('workbench-scheduler-before-20261128.json');after=read('workbench-scheduler-after-20261128.json');source=read('workbench-scheduler-source-replay-20261128.json')
assert before['repeatedFullReads']==2 and after['repeatedFullReads']==0 and after['signatureReads']==3
assert source['passed'] and len(source['schedulerCases'])==3 and source['checkpoint']['passed'] and len(source['checkpoint']['actual'])==10
build=read('web-release-build-20261128.json');validation=read('web-release-validation-20261128.json');archive=Path(build['archive'])
assert validation['passed'] and validation['archiveSha256']==build['sha256'] and all(row['passed'] for row in validation['checks'])
assert hashlib.sha256(archive.read_bytes()).hexdigest()==build['sha256']
prior=root/'releases/dafuhao-web-20261128-030510.zip'
with zipfile.ZipFile(prior) as old,zipfile.ZipFile(archive) as new:
    prefix='dafuhao-web/';a={n[len(prefix):]:old.read(n) for n in old.namelist()};b={n[len(prefix):]:new.read(n) for n in new.namelist()}
    app=lambda n:n.startswith(('frontend/src/','backend/'))
    changed=sorted(n for n in a.keys()&b.keys() if app(n) and a[n]!=b[n]);added=sorted(n for n in b.keys()-a.keys() if app(n))
    assert not [n for n in a.keys()-b.keys() if app(n)]
    assert changed==['frontend/src/components/OrderList.vue'] and added==['frontend/src/domain/workbenchScheduler.js']
    backend=[n for n in a if n.startswith('backend/')];assert all(a[n]==b[n] for n in backend)
clean=Path(validation['extractedRoot']).parent/'verification'
assert '# pass 217' in (clean/'unit.txt').read_text(encoding='utf-8') and '234 modules transformed' in (clean/'build.txt').read_text(encoding='utf-8')
served=[]
for relative,tokens in [('src/components/OrderList.vue',['checkpoint.due','scheduler.hint','checkpoint.applied']),('src/domain/workbenchScheduler.js',['30000','2000','hint()'])]:
    with urllib.request.urlopen('http://127.0.0.1:5180/'+relative,timeout=15) as response:content=response.read();assert response.status==200
    assert all(token in content.decode('utf-8') for token in tokens);served.append(relative)
with urllib.request.urlopen('http://127.0.0.1:8896/health',timeout=10) as response:assert response.status==200
state=json.loads((root/'backend/runtime/preview-final-20261125.json').read_text(encoding='utf-8-sig'))
business={k:v for k,v in state.items() if k not in {'gateSessions','sessions','devices','clientDevices','authAttempts','identity'}}
digest=hashlib.sha256(json.dumps(business,sort_keys=True,separators=(',',':'),ensure_ascii=False).encode()).hexdigest()
assert digest=='6e38f1af6d8ff4ecf924ada9691e154bd579efd2bf6f99aa6f1de6067efda552'
counts={k:len(state[k]) for k in ['orders','salespersons','feedback']};assert len(business)==37 and counts=={'orders':28,'salespersons':12,'feedback':2}
stamp=datetime.datetime.now(datetime.timezone.utc).isoformat()
summary={'generatedAt':stamp,'scope':'Current source scheduler and 30-second successful-stamp checkpoint for compact workbench;explicit reads remain immediate',
    'contract':'docs/workbench-scheduler-contract.md','implementation':'docs/workbench-scheduler-implementation.md',
    'sourceReplay':'docs/verification/workbench-scheduler-source-replay-20261128.json','sourceSchedulerCases':3,'sourceCheckpointChecks':10,
    'before':before,'after':after,'newBrowserPassed':5,'regressionPassed':28,'logs':logs,'newUnitTests':6,'unitPassed':217,'buildModules':234,
    'productionChangedFiles':changed+added,'backendByteIdenticalFiles':len(backend),'schemaChanged':False,'migrations':25,'tables':84,
    'dailyPreview':{'businessDigest':digest,'keys':37,'counts':counts,'servedModules':served,'businessWrites':0},
    'sourceRequestsThisModule':0,'sourceBusinessWrites':0,'archive':str(archive),'sha256':build['sha256'],'files':build['files'],'archiveBytes':build['archiveBytes'],
    'cleanReleaseChecksPassed':len(validation['checks']),'limits':['Stamp override controls browser timing;actual JSON order reads are local,not source finance',
    'Same-window event only;cross-tab broadcast and auto-off visible-money patch remain pending','Source whole-site/nonzero financial equivalence remains unproven']}
write('workbench-scheduler-summary-20261128.json',summary)
prior_summary=reports/'web-release-summary-workbench-priority-20261128.json'
if not prior_summary.exists():prior_summary.write_bytes((reports/'web-release-summary-20261128.json').read_bytes())
write('web-release-summary-20261128.json',{'generatedAt':stamp,'archive':str(archive),'sha256':build['sha256'],'archiveBytes':build['archiveBytes'],'files':build['files'],
    'migrationFiles':25,'validationChecks':len(validation['checks']),'validationEvidence':archive.with_suffix('.validation.json').relative_to(root).as_posix(),
    'implementation':summary['implementation'],'unitPassed':217,'buildModules':234,'backendByteIdenticalFiles':len(backend),'previousArchive':str(prior),
    'dailyPreview':summary['dailyPreview'],'scope':summary['scope']+';source full-site/financial equivalence unproven'})
for relative in ['README.md','docs/web-delivery.md','docs/site-inventory.md','docs/feature-coverage-matrix.md','docs/completion-audit.md','docs/deployment.md']:
    path=root/relative;content=path.read_text(encoding='utf-8').replace('2026-11-28最新交付：[工作台可见页优先刷新]','2026-11-28此前交付：[工作台可见页优先刷新]',1)
    doc=summary['implementation'] if relative=='README.md' else './workbench-scheduler-implementation.md';package=archive.relative_to(root).as_posix() if relative=='README.md' else '../'+archive.relative_to(root).as_posix()
    paragraph=(f'2026-11-28最新交付：[工作台刷新调度与签名复核]({doc})对齐随机首延迟、2秒签名轮询和提示只提前已有任务；相同签名30秒内不重复整表读取，失败/草稿不占用成功检查点，主动录单仍即时回读。'
      f'上一发行包基线重复2次→当前0次；3组源时序/10次检查点、新网页5/原工作台13/优先页6/阅读3/实际回执2/快捷重点4通过。217单元/234模块构建及{len(validation["checks"])}项干净验包通过。'
      f'[源码运行ZIP]({package}){build["files"]}文件，2份前端生产文件变化、{len(backend)}份后端保持；25迁移/84表和日常37业务键/28单/12人员/2反馈保持。源跨标签/自动关闭可见金额分支及非零财务等价仍待核实。')
    first,rest=content.split('\n',1);path.write_text(first+'\n\n'+paragraph+'\n'+rest,encoding='utf-8')
audit=read('goal-requirements-audit-2026-11-27.json');audit['generatedAt']=stamp
for row in audit['requirements']:
    for item in [summary['contract'],summary['implementation'],'docs/verification/workbench-scheduler-summary-20261128.json']:
        if item not in row['evidence']:row['evidence'].append(item)
audit['latestLocalVerification']=audit['latestWorkbenchSchedulerDelivery']='docs/verification/workbench-scheduler-summary-20261128.json'
audit['overallStatus']='web_reconstruction_in_progress_source_equivalence_unproven';write('goal-requirements-audit-2026-11-27.json',audit)
pending=read('workbench-scheduler-pending-20261128.json');pending['status']='Scheduler A and checkpoint k delivered;cross-tab and auto-off visible-money patch remain pending';pending['implementation']=summary['implementation'];write('workbench-scheduler-pending-20261128.json',pending)
with(root/summary['implementation']).open('a',encoding='utf-8') as output:output.write(f'\n## 最终验收\n\n源时序3组/检查点10次、新网页5、原工作台13/优先页6/阅读3/实际回执2/快捷重点4通过；217单元、234模块构建、{len(validation["checks"])}项干净验包通过。{len(backend)}份后端保持，25迁移/84表及日常37业务键摘要、28单/12人员/2反馈保持。\n\n运行包：`{archive.name}`；SHA256：`{build["sha256"]}`。汇总证据：`docs/verification/workbench-scheduler-summary-20261128.json`。\n')
print(json.dumps({'archive':str(archive),'sha256':build['sha256'],'newBrowserPassed':5,'unitPassed':217}))
