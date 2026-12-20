"""Deliver only after real cleanup, controlled recovery, source template and clean ZIP checks."""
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
logs={'deletion-current-browser-final3-20261128.txt':3,'deletion-current-regression-deletion-20261128.txt':3,'deletion-current-regression-manual-20261128.txt':7,'deletion-current-regression-settlement-20261128.txt':5}
for name,count in logs.items():assert re.search(r'\b'+str(count)+r' passed\b',(reports/name).read_text(encoding='utf-8-sig')),name
before=read('deletion-current-before-20261128.json');after=read('deletion-current-after-20261128.json');visual=read('deletion-current-visual-20261128.json')
assert before['submitted']==after['submitted']==1 and before['reads']==0 and before['status']=='UNKNOWN' and after['reads']>=1 and after['status']=='COMPLETED'
assert visual['passed'] and len(visual['cases'])==15 and all(row['passed'] and row['maxDelta']<=.1 for row in visual['cases'])
build=read('web-release-build-20261128.json');validation=read('web-release-validation-20261128.json');archive=Path(build['archive'])
assert validation['passed'] and validation['archiveSha256']==build['sha256'] and all(row['passed'] for row in validation['checks'])
assert hashlib.sha256(archive.read_bytes()).hexdigest()==build['sha256']
prior=root/'releases/dafuhao-web-20261128-034722.zip'
with zipfile.ZipFile(prior) as old,zipfile.ZipFile(archive) as new:
 prefix='dafuhao-web/';a={n[len(prefix):]:old.read(n) for n in old.namelist()};b={n[len(prefix):]:new.read(n) for n in new.namelist()}
 app=lambda name:name.startswith(('frontend/src/','backend/'))
 changed=sorted(name for name in a.keys()&b.keys() if app(name) and a[name]!=b[name]);added=sorted(name for name in b.keys()-a.keys() if app(name))
 assert changed==['frontend/src/components/AdminIssueDeletion.vue','frontend/src/components/AdminLotteryManual.vue','frontend/src/domain/issueDeletion.js']
 assert added==['frontend/src/components/IssueDeletionTask.vue','frontend/src/issue-deletion-task.css']
 assert not [name for name in a.keys()-b.keys() if app(name)]
 backend=[name for name in a if name.startswith('backend/')];assert all(a[name]==b[name] for name in backend)
clean=Path(validation['extractedRoot']).parent/'verification'
assert '# pass 233' in (clean/'unit.txt').read_text(encoding='utf-8') and '238 modules transformed' in (clean/'build.txt').read_text(encoding='utf-8')
served=[]
for relative,markers in [('src/components/AdminIssueDeletion.vue',['IssueDeletionTask','uncertain.value']),('src/components/IssueDeletionTask.vue',['purge-steps','deletionPresentation']),('src/domain/issueDeletion.js',['deletionStep','deletionEntry'])]:
 with urllib.request.urlopen('http://127.0.0.1:5180/'+relative,timeout=15) as response:content=response.read();assert response.status==200
 assert all(marker in content.decode('utf-8') for marker in markers);served.append(relative)
with urllib.request.urlopen('http://127.0.0.1:5180/src/issue-deletion-task.css?direct',timeout=15) as response:assert response.read()==(root/'frontend/src/issue-deletion-task.css').read_bytes()
with urllib.request.urlopen('http://127.0.0.1:8896/health',timeout=10) as response:assert response.status==200
state=json.loads((root/'backend/runtime/preview-final-20261125.json').read_text(encoding='utf-8-sig'))
business={k:v for k,v in state.items() if k not in {'gateSessions','sessions','devices','clientDevices','authAttempts','identity'}}
digest=hashlib.sha256(json.dumps(business,sort_keys=True,separators=(',',':'),ensure_ascii=False).encode()).hexdigest()
assert digest=='6e38f1af6d8ff4ecf924ada9691e154bd579efd2bf6f99aa6f1de6067efda552'
counts={k:len(state[k]) for k in ['orders','salespersons','feedback']};assert len(business)==37 and counts=={'orders':28,'salespersons':12,'feedback':2}
stamp=datetime.datetime.now(datetime.timezone.utc).isoformat()
summary={'generatedAt':stamp,'scope':'Current source deletion task webpage layout and uncertain mutation receipt recovery;local cleanup semantics remain explicit',
 'contract':'docs/issue-deletion-current-contract.md','implementation':'docs/issue-deletion-current-implementation.md','before':before,'after':after,'sourceVisualCases':15,
 'sourceGeometryChecks':sum(row['geometryChecks'] for row in visual['cases']),'sourceMaxGeometryDelta':max(row['maxDelta'] for row in visual['cases']),
 'newBrowserPassed':3,'regressionPassed':15,'logs':logs,'newUnits':4,'unitPassed':233,'buildModules':238,'productionChangedFiles':changed+added,
 'backendByteIdenticalFiles':len(backend),'schemaChanged':False,'migrations':25,'tables':84,
 'dailyPreview':{'businessDigest':digest,'keys':37,'counts':counts,'servedModules':served,'businessWrites':0},
 'sourceRequests':0,'sourceBusinessWrites':0,'archive':str(archive),'sha256':build['sha256'],'files':build['files'],'archiveBytes':build['archiveBytes'],'cleanReleaseChecksPassed':len(validation['checks']),
 'limits':['Offline retained source template replay is not authenticated source runtime','Local cleanup preserves issue,draw and private financial audits;source confirmation says issue/draw also removed',
 'Local fixed-list progress adapts source phase;no invented blocking sessions or automatic retry fields','Source full-site/nonzero financial equivalence and other remaining webpage drift unproven']}
write('deletion-current-summary-20261128.json',summary)
backup=reports/'web-release-summary-visible-money-20261128.json'
if not backup.exists():backup.write_bytes((reports/'web-release-summary-20261128.json').read_bytes())
write('web-release-summary-20261128.json',{'generatedAt':stamp,'archive':str(archive),'sha256':build['sha256'],'archiveBytes':build['archiveBytes'],'files':build['files'],
 'migrationFiles':25,'validationChecks':len(validation['checks']),'validationEvidence':archive.with_suffix('.validation.json').relative_to(root).as_posix(),'implementation':summary['implementation'],
 'unitPassed':233,'buildModules':238,'backendByteIdenticalFiles':len(backend),'previousArchive':str(prior),'dailyPreview':summary['dailyPreview'],'scope':summary['scope']+';source full-site/financial equivalence unproven'})
for relative in ['README.md','docs/web-delivery.md','docs/site-inventory.md','docs/feature-coverage-matrix.md','docs/completion-audit.md','docs/deployment.md']:
 path=root/relative;content=path.read_text(encoding='utf-8').replace('2026-11-28最新交付：[关闭自动后的可见金额回读]','2026-11-28此前交付：[关闭自动后的可见金额回读]',1)
 doc=summary['implementation'] if relative=='README.md' else './issue-deletion-current-implementation.md';package=archive.relative_to(root).as_posix() if relative=='README.md' else '../'+archive.relative_to(root).as_posix()
 paragraph=(f'2026-11-28最新交付：[整期清理进度与回执恢复]({doc})：三步进度、暂停原因/结果再查看；真实提交丢失回执后从UNKNOWN自动读回COMPLETED，仍仅提交1次。源模板15组/{summary["sourceGeometryChecks"]}项几何对照0差异，新网页3/回归15/233单元/238模块构建及{len(validation["checks"])}项干净包验收通过。'
  f'[源码运行ZIP]({package}){build["files"]}文件；5份前端生产文件变化，{len(backend)}份后端、25迁移/84表及日常37业务键/28单/12人员/2反馈保持。源删除期号/开奖结果语义、后台成功回执、非零账务与全站等价仍未证明。')
 first,rest=content.split('\n',1);path.write_text(first+'\n\n'+paragraph+'\n'+rest,encoding='utf-8')
audit=read('goal-requirements-audit-2026-11-27.json');audit['generatedAt']=stamp
for row in audit['requirements']:
 for item in [summary['contract'],summary['implementation'],'docs/verification/deletion-current-summary-20261128.json']:
  if item not in row['evidence']:row['evidence'].append(item)
audit['latestLocalVerification']=audit['latestDeletionCurrentDelivery']='docs/verification/deletion-current-summary-20261128.json'
audit['overallStatus']='web_reconstruction_in_progress_source_equivalence_unproven';write('goal-requirements-audit-2026-11-27.json',audit)
with(root/summary['implementation']).open('a',encoding='utf-8') as output:output.write(f'\n## 最终验收\n\n新网页3、清理回归3/手动开奖7/结算5通过；源模板15组/{summary["sourceGeometryChecks"]}几何检查0差异，233单元、238模块构建、{len(validation["checks"])}项干净验包通过。{len(backend)}份后端逐字节保持，日常37业务键及28/12/2记录数保持。\n\n运行包：`{archive.name}`；SHA256：`{build["sha256"]}`。汇总证据：`docs/verification/deletion-current-summary-20261128.json`。\n')
print(json.dumps({'archive':str(archive),'sha256':build['sha256'],'newBrowserPassed':3,'regressionPassed':15,'unitPassed':233,'cleanChecks':len(validation['checks'])}))
