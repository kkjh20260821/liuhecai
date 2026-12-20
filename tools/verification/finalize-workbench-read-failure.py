"""Check denial/temporary failure evidence before delivering the updated web archive."""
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
logs={'workbench-read-failure-browser-final-20261128.txt':5,'workbench-read-failure-regression-scheduler-20261128.txt':5,'workbench-read-failure-regression-visible-20261128.txt':2,'workbench-read-failure-regression-priority-20261128.txt':6}
for name,count in logs.items():assert re.search(r'\b'+str(count)+r' passed\b',(reports/name).read_text(encoding='utf-8-sig')),name
before=read('workbench-read-failure-before-20261128.json');after=read('workbench-read-failure-after-20261128.json')
denied_before=read('workbench-read-denial-before-20261128.json');denied_after=read('workbench-read-denial-after-20261128.json')
source=read('workbench-read-failure-source-20261128.json');drift=read('current-web-drift-review-20261128.json')
assert before['extraFullReads']==2 and after['extraFullReads']==0 and before['originalRowsRetained'] and after['originalRowsRetained']
assert denied_before['remainingRows']==2 and denied_after['remainingRows']==0 and denied_after['extraFullReads']==0
assert source['passed'] and len(source['cases'])==6 and all(row['passed'] for row in source['cases'])
assert len(drift['reviews'])==7 and len(drift['adminCssDifferences'])==5 and all('purge' in row['selector'] for row in drift['adminCssDifferences'])
build=read('web-release-build-20261128.json');validation=read('web-release-validation-20261128.json');archive=Path(build['archive'])
assert validation['passed'] and validation['archiveSha256']==build['sha256'] and all(row['passed'] for row in validation['checks'])
assert hashlib.sha256(archive.read_bytes()).hexdigest()==build['sha256']
prior=root/'releases/dafuhao-web-20261128-040114.zip'
with zipfile.ZipFile(prior) as old,zipfile.ZipFile(archive) as new:
 prefix='dafuhao-web/';a={name[len(prefix):]:old.read(name) for name in old.namelist()};b={name[len(prefix):]:new.read(name) for name in new.namelist()}
 app=lambda name:name.startswith(('frontend/src/','backend/'))
 changed=sorted(name for name in a.keys()&b.keys() if app(name) and a[name]!=b[name])
 assert changed==['frontend/src/components/OrderList.vue'] and not [name for name in a.keys()^b.keys() if app(name)]
 backend=[name for name in a if name.startswith('backend/')];assert all(a[name]==b[name] for name in backend)
clean=Path(validation['extractedRoot']).parent/'verification'
assert '# pass 233' in (clean/'unit.txt').read_text(encoding='utf-8') and '238 modules transformed' in (clean/'build.txt').read_text(encoding='utf-8')
with urllib.request.urlopen('http://127.0.0.1:5180/src/components/OrderList.vue',timeout=15) as response:
 content=response.read();assert response.status==200 and all(marker in content.decode('utf-8') for marker in ['clearDeniedRead','confirmed&&!reloaded&&active()','Temporary failures'])
with urllib.request.urlopen('http://127.0.0.1:8896/health',timeout=10) as response:assert response.status==200
state=json.loads((root/'backend/runtime/preview-final-20261125.json').read_text(encoding='utf-8-sig'))
business={key:value for key,value in state.items() if key not in {'gateSessions','sessions','devices','clientDevices','authAttempts','identity'}}
digest=hashlib.sha256(json.dumps(business,sort_keys=True,separators=(',',':'),ensure_ascii=False).encode()).hexdigest()
assert digest=='6e38f1af6d8ff4ecf924ada9691e154bd579efd2bf6f99aa6f1de6067efda552'
counts={key:len(state[key]) for key in ['orders','salespersons','feedback']};assert len(business)==37 and counts=={'orders':28,'salespersons':12,'feedback':2}
stamp=datetime.datetime.now(datetime.timezone.utc).isoformat()
summary={'generatedAt':stamp,'scope':'Current source signature failure-return branch;temporary failures preserve confirmed rows and access denials clear old read context',
 'contract':'docs/workbench-read-failure-contract.md','implementation':'docs/workbench-read-failure-implementation.md','before':before,'after':after,'denialBefore':denied_before,'denialAfter':denied_after,
 'sourcePureCases':6,'currentSourceDeltasReviewed':7,'newBrowserPassed':5,'regressionPassed':13,'logs':logs,'unitPassed':233,'buildModules':238,
 'productionChangedFiles':changed,'backendByteIdenticalFiles':len(backend),'schemaChanged':False,'migrations':25,'tables':84,
 'dailyPreview':{'businessDigest':digest,'keys':37,'counts':counts,'servedCurrentModule':True,'businessWrites':0},
 'sourceRequests':0,'sourceBusinessWrites':0,'archive':str(archive),'sha256':build['sha256'],'files':build['files'],'archiveBytes':build['archiveBytes'],'cleanReleaseChecksPassed':len(validation['checks']),
 'limits':['Source static exception branches replayed only;local failure responses controlled against actual local orders','Success DTO missing access fallback not extended',
 'Local deletion still preserves source-declared removed issue/draw','Full initial site and nonzero financial equivalence remain unproven;native client excluded']}
write('workbench-read-failure-summary-20261128.json',summary)
backup=reports/'web-release-summary-deletion-current-20261128.json'
if not backup.exists():backup.write_bytes((reports/'web-release-summary-20261128.json').read_bytes())
write('web-release-summary-20261128.json',{'generatedAt':stamp,'archive':str(archive),'sha256':build['sha256'],'archiveBytes':build['archiveBytes'],'files':build['files'],
 'migrationFiles':25,'validationChecks':len(validation['checks']),'validationEvidence':archive.with_suffix('.validation.json').relative_to(root).as_posix(),'implementation':summary['implementation'],
 'unitPassed':233,'buildModules':238,'backendByteIdenticalFiles':len(backend),'previousArchive':str(prior),'dailyPreview':summary['dailyPreview'],'scope':summary['scope']+';source full-site/financial equivalence unproven'})
for relative in ['README.md','docs/web-delivery.md','docs/site-inventory.md','docs/feature-coverage-matrix.md','docs/completion-audit.md','docs/deployment.md']:
 path=root/relative;content=path.read_text(encoding='utf-8').replace('2026-11-28最新交付：[整期清理进度与回执恢复]','2026-11-28此前交付：[整期清理进度与回执恢复]',1)
 doc=summary['implementation'] if relative=='README.md' else './workbench-read-failure-implementation.md';package=archive.relative_to(root).as_posix() if relative=='README.md' else '../'+archive.relative_to(root).as_posix()
 paragraph=(f'2026-11-28最新交付：[工作台签名失败边界]({doc})：503/断网/超时不再落入整表读取；403等拒绝清除旧订单、选择和弹窗，过期拒绝不影响新表。基线额外整表2→0、拒绝后旧单2→0；源失败分支6组、新网页5/原调度5/真实金额2/可见页优先6、233单元/238模块构建及{len(validation["checks"])}项干净包验收通过。'
  f'[源码运行ZIP]({package}){build["files"]}文件，仅OrderList前端生产文件变化，{len(backend)}份后端、25迁移/84表及日常37业务键/28单/12人员/2反馈保持。当前7个发布增量已复核，初始全站、源非零财务及删除期号/开奖范围仍未等价证明。')
 first,rest=content.split('\n',1);path.write_text(first+'\n\n'+paragraph+'\n'+rest,encoding='utf-8')
audit=read('goal-requirements-audit-2026-11-27.json');audit['generatedAt']=stamp
for row in audit['requirements']:
 for item in [summary['contract'],summary['implementation'],'docs/verification/workbench-read-failure-summary-20261128.json','docs/verification/current-web-drift-review-20261128.json']:
  if item not in row['evidence']:row['evidence'].append(item)
audit['latestLocalVerification']=audit['latestWorkbenchReadFailureDelivery']='docs/verification/workbench-read-failure-summary-20261128.json'
audit['latestCurrentReleaseReview']='docs/verification/current-web-drift-review-20261128.json'
audit['overallStatus']='web_reconstruction_in_progress_source_equivalence_unproven';write('goal-requirements-audit-2026-11-27.json',audit)
with(root/summary['implementation']).open('a',encoding='utf-8') as output:output.write(f'\n## 最终验收\n\n源失败分支6组，新网页5、原调度5/真实金额2/可见页优先6通过；233单元、238模块构建、{len(validation["checks"])}项干净验包通过。1份前端生产文件变化，{len(backend)}份后端逐字节保持；日常37业务键及28/12/2记录数保持。\n\n运行包：`{archive.name}`；SHA256：`{build["sha256"]}`。汇总证据：`docs/verification/workbench-read-failure-summary-20261128.json`。\n')
print(json.dumps({'archive':str(archive),'sha256':build['sha256'],'newBrowserPassed':5,'regressionPassed':13,'unitPassed':233,'cleanChecks':len(validation['checks'])}))
