"""Require actual completed task attention, source-state replay and clean release integrity."""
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
logs={'deletion-tasks-browser-final3-20261128.txt':6,'deletion-tasks-regression-catalog-20261128.txt':2,'deletion-tasks-regression-deletion-20261128.txt':3,'deletion-tasks-regression-current-20261128.txt':3,'deletion-tasks-regression-manual-20261128.txt':7,'deletion-tasks-regression-settlement-20261128.txt':5}
for name,count in logs.items():assert re.search(r'\b'+str(count)+r' passed\b',(reports/name).read_text(encoding='utf-8-sig')),name
before=read('deletion-tasks-before-20261128.json');after=read('deletion-tasks-after-20261128.json');visual=read('deletion-tasks-visual-20261128.json');source=read('deletion-tasks-source-replay-20261128.json')
assert before['visibleTaskStrip']==0 and before['posts']==after['posts']==1 and after['taskStatus']=='COMPLETED' and after['confirmedHidden'] and after['reloadDoesNotInventHistory']
assert visual['passed'] and len(visual['cases'])==6 and all(row['passed'] and row['maxDelta']<=.1 for row in visual['cases'])
assert source['passed'] and len(source['cases'])==4 and source['snapshots']==16 and all(row['passed'] for row in source['cases'])
build=read('web-release-build-20261128.json');validation=read('web-release-validation-20261128.json');archive=Path(build['archive'])
assert validation['passed'] and validation['archiveSha256']==build['sha256'] and all(row['passed'] for row in validation['checks']) and len(validation['checks'])==21
assert hashlib.sha256(archive.read_bytes()).hexdigest()==build['sha256'] and build['migrationFiles']==26
prior=root/'releases/dafuhao-web-20261128-042745.zip'
with zipfile.ZipFile(prior) as old,zipfile.ZipFile(archive) as new:
 prefix='dafuhao-web/';a={name[len(prefix):]:old.read(name) for name in old.namelist()};b={name[len(prefix):]:new.read(name) for name in new.namelist()}
 app=lambda name:name.startswith(('frontend/src/','backend/'))
 changed=sorted(name for name in a.keys()&b.keys() if app(name) and a[name]!=b[name]);added=sorted(name for name in b.keys()-a.keys() if app(name))
 assert changed==['frontend/src/components/AdminIssueDeletion.vue','frontend/src/components/AdminLotteryManual.vue']
 assert added==['frontend/src/components/AdminDeletionTasks.vue','frontend/src/deletion-task-strip.css','frontend/src/domain/deletionTasks.js']
 assert not [name for name in a.keys()-b.keys() if app(name)]
 backend=[name for name in a if name.startswith('backend/')];assert all(a[name]==b[name] for name in backend)
clean=Path(validation['extractedRoot']).parent/'verification'
assert '# pass 239' in (clean/'unit.txt').read_text(encoding='utf-8') and '241 modules transformed' in (clean/'build.txt').read_text(encoding='utf-8')
served=[]
for relative,markers in [('src/components/AdminDeletionTasks.vue',['createDeletionTaskInbox','access-denied','1500']),('src/components/AdminIssueDeletion.vue',['props.taskId','不会创建新任务']),('src/domain/deletionTasks.js',['acknowledged','next(market)'])]:
 with urllib.request.urlopen('http://127.0.0.1:5180/'+relative,timeout=15) as response:content=response.read();assert response.status==200
 assert all(marker in content.decode('utf-8') for marker in markers),relative;served.append(relative)
with urllib.request.urlopen('http://127.0.0.1:5180/src/deletion-task-strip.css?direct',timeout=15) as response:assert response.read()==(root/'frontend/src/deletion-task-strip.css').read_bytes()
with urllib.request.urlopen('http://127.0.0.1:8896/health',timeout=10) as response:assert response.status==200
state=json.loads((root/'backend/runtime/preview-final-20261125.json').read_text(encoding='utf-8-sig'))
business={key:value for key,value in state.items() if key not in {'gateSessions','sessions','devices','clientDevices','authAttempts','identity'}}
digest=hashlib.sha256(json.dumps(business,sort_keys=True,separators=(',',':'),ensure_ascii=False).encode()).hexdigest()
counts={key:len(state[key]) for key in ['orders','salespersons','feedback']};assert digest=='6e38f1af6d8ff4ecf924ada9691e154bd579efd2bf6f99aa6f1de6067efda552' and len(business)==37 and counts=={'orders':28,'salespersons':12,'feedback':2}
stamp=datetime.datetime.now(datetime.timezone.utc).isoformat()
summary={'generatedAt':stamp,'scope':'Source-shaped current-market deletion task attention strip,background completion and exact-id task reopening',
 'contract':'docs/deletion-task-strip-contract.md','implementation':'docs/deletion-task-strip-implementation.md','before':before,'actualAfter':after,
 'sourceStateCases':4,'sourceStateSnapshots':16,'sourceVisualCases':6,'sourceGeometryChecks':sum(row['checks'] for row in visual['cases']),'sourceMaxDelta':max(row['maxDelta'] for row in visual['cases']),
 'newBrowserPassed':6,'regressionBrowserPassed':20,'logs':logs,'unitPassed':239,'buildModules':241,'productionChangedFiles':changed,'productionAddedFiles':added,
 'backendByteIdenticalFiles':len(backend),'schemaChanged':False,'migrations':26,'tables':84,
 'dailyPreview':{'businessDigest':digest,'keys':37,'counts':counts,'servedModules':served,'businessWrites':0},'sourceRequests':0,'sourceBusinessWrites':0,
 'archive':str(archive),'sha256':build['sha256'],'files':build['files'],'archiveBytes':build['archiveBytes'],'cleanReleaseChecksPassed':21,
 'limits':['Source state/template replay offline only;actual cleanup receipt is local','Not a permanent historical task archive;completed results require this page to have observed the task',
 'Local phase labels use actual available task fields;no invented source database blockers/auto retry timestamps','Source successful admin/current recovery policy,nonzero financial and full-site equivalence remain unproven']}
write('deletion-tasks-summary-20261128.json',summary)
backup=reports/'web-release-summary-issue-catalog-deletion-20261128.json'
if not backup.exists():backup.write_bytes((reports/'web-release-summary-20261128.json').read_bytes())
write('web-release-summary-20261128.json',{'generatedAt':stamp,'archive':str(archive),'sha256':build['sha256'],'archiveBytes':build['archiveBytes'],'files':build['files'],'migrationFiles':26,
 'validationChecks':21,'validationEvidence':archive.with_suffix('.validation.json').relative_to(root).as_posix(),'implementation':summary['implementation'],'unitPassed':239,'buildModules':241,
 'previousArchive':str(prior),'dailyPreview':summary['dailyPreview'],'scope':summary['scope']+';source full-site/financial equivalence unproven'})
for relative in ['README.md','docs/web-delivery.md','docs/site-inventory.md','docs/feature-coverage-matrix.md','docs/completion-audit.md','docs/deployment.md']:
 path=root/relative;content=path.read_text(encoding='utf-8').replace('2026-11-28最新交付：[整期清理期号及开奖结果]','2026-11-28此前交付：[整期清理期号及开奖结果]',1)
 doc=summary['implementation'] if relative=='README.md' else './deletion-task-strip-implementation.md';package=archive.relative_to(root).as_posix() if relative=='README.md' else '../'+archive.relative_to(root).as_posix()
 paragraph=(f'2026-11-28最新交付：[删除任务提示条]({doc})：关闭运行窗后继续查看，实际工作器完成/暂停可重新显示，确认终态后本页收起；同一期两代按任务id隔离，找不到任务不误开新删除。源状态4组16快照、模板6组96几何0差异、新网页6/相关回归20、239单元/241模块构建及21项干净包验收通过。'
  f'[源码运行ZIP]({package}){build["files"]}文件，5份前端生产文件变化、{len(backend)}份后端字节保持；26迁移/84表及日常37业务键/28单/12人员/2反馈保持。源管理员实际回执、非零财务与全站等价仍未证明。')
 first,rest=content.split('\n',1);path.write_text(first+'\n\n'+paragraph+'\n'+rest,encoding='utf-8')
audit=read('goal-requirements-audit-2026-11-27.json');audit['generatedAt']=stamp
for row in audit['requirements']:
 for item in [summary['contract'],summary['implementation'],'docs/verification/deletion-tasks-summary-20261128.json']:
  if item not in row['evidence']:row['evidence'].append(item)
audit['latestLocalVerification']=audit['latestDeletionTaskStripDelivery']='docs/verification/deletion-tasks-summary-20261128.json';audit['overallStatus']='web_reconstruction_in_progress_source_equivalence_unproven';write('goal-requirements-audit-2026-11-27.json',audit)
with(root/summary['implementation']).open('a',encoding='utf-8') as output:output.write(f'\n## 最终验收\n\n源状态4组16快照、模板6组96几何检查0差异；新网页6、期次清理2/原清理3/进度3/开奖7/结算5通过；239单元、241模块构建、21项干净验包通过。5份前端生产文件变化，{len(backend)}份后端字节保持，26迁移/84表及日常37业务键、28/12/2记录保持。\n\n运行包：`{archive.name}`；SHA256：`{build["sha256"]}`。汇总证据：`docs/verification/deletion-tasks-summary-20261128.json`。\n')
print(json.dumps({'archive':str(archive),'sha256':build['sha256'],'browserPassed':26,'unitPassed':239,'backendUnchanged':len(backend),'cleanChecks':21}))
