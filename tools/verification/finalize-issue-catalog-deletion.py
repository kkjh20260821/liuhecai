"""Require final catalog state, SQL rollback/restart and full delivered source verification."""
import datetime
import hashlib
import json
from pathlib import Path
import re
import zipfile
root=Path(__file__).resolve().parents[2];reports=root/'docs/verification'
def read(name):return json.loads((reports/name).read_text(encoding='utf-8-sig'))
def write(name,value):(reports/name).write_text(json.dumps(value,ensure_ascii=False,indent=2)+'\n',encoding='utf-8')
logs={'issue-catalog-deletion-browser-final-20261128.txt':2,'issue-catalog-deletion-regression-browser-20261128.txt':3,'issue-catalog-deletion-current-browser-20261128.txt':3,'issue-catalog-deletion-manual-browser-final-20261128.txt':7,'issue-catalog-deletion-settlement-browser-final-20261128.txt':5,'issue-catalog-deletion-quick-browser-20261128.txt':28,'issue-catalog-deletion-issues-browser-20261128.txt':9}
for name,count in logs.items():assert re.search(r'\b'+str(count)+r' passed\b',(reports/name).read_text(encoding='utf-8-sig')),name
pure=read('issue-catalog-deletion-pure-summary-20261128.json');preview=read('issue-catalog-deletion-preview-20261128.json');browser=read('issue-catalog-deletion-browser-readback-20261128.json');http=read('catalog-deletion-http-readback-20261128.json')
assert pure['passed'] and len(pure['suites'])==13 and sum(row['assertions'] or 0 for row in pure['suites'])==622 and len(pure['lintFiles'])==19
assert browser['currentAfterDeletion'] is None and browser['oldDrawNotPublished'] and browser['foreignMarketTask']=='SUCCESS' and browser['explicitRestoredIssue']=='2026802' and browser['actualRestoredStake']=='3.00' and browser['pageErrors']==[]
baseline=(reports/'issue-catalog-deletion-before-final-20261128.txt').read_text(encoding='utf-8-sig');assert '"issueStillActive":true' in baseline and '"current":"2026801"' in baseline
assert http['passed'] and http['ownedServerStopped'] and len(http['checks'])==15
for name,count in [('catalog-deletion-mysql.txt',21),('issue-deletion-mysql.txt',13),('catalog-deletion-http-mysql.txt',15)]:assert f'PASSED {count} ' in (reports/name).read_text(encoding='utf-8-sig'),name
for name in ['catalog-deletion-mysql-summary.json','issue-deletion-mysql-summary.json','catalog-deletion-http-mysql-summary.json']:
 value=read(name);assert value['success'] and value['shutdown'] and value['repeatMigrationSkips']==26 and value['remainingTriggers']==0 and value['tableCount']==84,name
assert preview['passed'] and preview['businessKeys']==37 and preview['counts']=={'orders':28,'salespersons':12,'feedback':2} and preview['businessDigest']=='6e38f1af6d8ff4ecf924ada9691e154bd579efd2bf6f99aa6f1de6067efda552'
build=read('web-release-build-20261128.json');validation=read('web-release-validation-20261128.json');archive=Path(build['archive'])
assert validation['passed'] and validation['archiveSha256']==build['sha256'] and all(row['passed'] for row in validation['checks']) and len(validation['checks'])==21
assert hashlib.sha256(archive.read_bytes()).hexdigest()==build['sha256'] and build['migrationFiles']==26
prior=root/'releases/dafuhao-web-20261128-040843.zip'
with zipfile.ZipFile(prior) as old,zipfile.ZipFile(archive) as new:
 prefix='dafuhao-web/';a={name[len(prefix):]:old.read(name) for name in old.namelist()};b={name[len(prefix):]:new.read(name) for name in new.namelist()}
 app=lambda name:name.startswith(('frontend/src/','backend/'))
 changed=sorted(name for name in a.keys()&b.keys() if app(name) and a[name]!=b[name]);added=sorted(name for name in b.keys()-a.keys() if app(name))
 expected=sorted(pure['lintFiles']+['frontend/src/components/AdminIssueDeletion.vue','frontend/src/components/AdminLotteryManual.vue','frontend/src/domain/lotteryManual.js','frontend/src/state/market.js'])
 assert changed==expected,(changed,expected)
 assert added==['backend/database/migrations/026_nullable_current_issue.sql'] and not [name for name in a.keys()-b.keys() if app(name)]
 migrations=[name for name in a if name.startswith('backend/database/migrations/')];assert len(migrations)==25 and all(a[name]==b[name] for name in migrations)
 unchanged=sum(1 for name in a if name.startswith('backend/') and name in b and a[name]==b[name])
clean=Path(validation['extractedRoot']).parent/'verification'
assert '# pass 234' in (clean/'unit.txt').read_text(encoding='utf-8') and '238 modules transformed' in (clean/'build.txt').read_text(encoding='utf-8')
stamp=datetime.datetime.now(datetime.timezone.utc).isoformat()
summary={'generatedAt':stamp,'scope':'New whole-issue cleanup removes activity period/draw in final transaction;explicit no-current state and admin recovery;native clients excluded',
 'contract':'docs/issue-catalog-deletion-contract.md','implementation':'docs/issue-catalog-deletion-implementation.md','baselineRetainedIssue':True,'actualBrowserReadback':browser,
 'newBrowserPassed':2,'regressionBrowserPassed':55,'logs':logs,'phpSuites':13,'phpAssertions':622,'phpLintFiles':19,'mysqlAssertions':49,'realWebmanMysqlHttpAssertions':15,
 'mysqlFault':'Final draw deletion injected failure rolls back completion,cursor,current and catalog/draw;retry resumes prior committed batches',
 'mysqlRestarts':'Separate normalized store reopen and two real webman process restarts;old draw not reprojected',
 'unitPassed':234,'buildModules':238,'productionChangedFiles':changed,'productionAddedFiles':added,'backendUnchangedFiles':unchanged,'originalMigrationBytesPreserved':25,
 'migrations':26,'tables':84,'dailyPreview':preview,'sourceRequests':0,'sourceBusinessWrites':0,
 'archive':str(archive),'sha256':build['sha256'],'files':build['files'],'archiveBytes':build['archiveBytes'],'cleanReleaseChecksPassed':21,
 'limits':['Source deletion success/current recovery and storage/audit behavior not observed;local policy explicit','Existing completed old-scope cleanup tasks are not implicitly upgraded or rerun',
 'Private relational issue keys and audit snapshots may remain;activity membership and all published draw versions removed','Source nonzero financial,initial whole-site and production payment equivalence unproven',
 'Linux/systemd/TLS onsite verification remains unavailable'],
 'environmentRecovery':'Owned closed validation DB directories reversibly moved to other workspace volume after disk-full;paths in issue-catalog-deletion-temp-relocation-20261128.json'}
write('issue-catalog-deletion-summary-20261128.json',summary)
backup=reports/'web-release-summary-workbench-read-failure-20261128.json'
if not backup.exists():backup.write_bytes((reports/'web-release-summary-20261128.json').read_bytes())
write('web-release-summary-20261128.json',{'generatedAt':stamp,'archive':str(archive),'sha256':build['sha256'],'archiveBytes':build['archiveBytes'],'files':build['files'],'migrationFiles':26,
 'validationChecks':21,'validationEvidence':archive.with_suffix('.validation.json').relative_to(root).as_posix(),'implementation':summary['implementation'],'unitPassed':234,'buildModules':238,
 'previousArchive':str(prior),'dailyPreview':preview,'scope':summary['scope']+';source full-site/financial equivalence unproven'})
for relative in ['README.md','docs/web-delivery.md','docs/site-inventory.md','docs/feature-coverage-matrix.md','docs/completion-audit.md','docs/deployment.md']:
 path=root/relative;content=path.read_text(encoding='utf-8').replace('2026-11-28最新交付：[工作台签名失败边界]','2026-11-28此前交付：[工作台签名失败边界]',1)
 doc=summary['implementation'] if relative=='README.md' else './issue-catalog-deletion-implementation.md';package=archive.relative_to(root).as_posix() if relative=='README.md' else '../'+archive.relative_to(root).as_posix()
 paragraph=(f'2026-11-28最新交付：[整期清理期号及开奖结果]({doc})：最终事务移除活动期号、全部开奖版本与当前指向；删除当前期后明确留空，管理员可恢复尚存期/开新期，不自动改投历史期。新网页2/原清理3/进度3/开奖7/结算5/完整快捷28/开奖页9、PHP622/MySQL49（含真实webman HTTP15与两次重启）、234单元/238模块构建及21项干净包验收通过。'
  f'[源码运行ZIP]({package}){build["files"]}文件，新增026迁移、仍84表，原25迁移字节保持；日常37业务键/28单/12人员/2反馈保持。旧完成任务不自动补删；源成功删除策略、非零财务和全站等价仍未证明。')
 first,rest=content.split('\n',1);path.write_text(first+'\n\n'+paragraph+'\n'+rest,encoding='utf-8')
for relative in ['docs/issue-deletion-contract.md','docs/issue-deletion-implementation.md','docs/issue-deletion-current-contract.md','docs/issue-deletion-current-implementation.md','docs/admin-lottery-settlement-contract.md']:
 path=root/relative;content=path.read_text(encoding='utf-8');first,rest=content.split('\n',1)
 path.write_text(first+'\n\n2026-11-28后续：[期号与开奖结果清理](issue-catalog-deletion-implementation.md)已交付。新任务在最终事务移除活动期号/开奖，删除当前期后明确未配置，新增026迁移；下文“保留期号/开奖”属于旧范围历史记录，不代表新任务。旧已完成任务不会自动补删；源成功策略仍未实证。\n'+rest,encoding='utf-8')
audit=read('goal-requirements-audit-2026-11-27.json');audit['generatedAt']=stamp
for row in audit['requirements']:
 for item in [summary['contract'],summary['implementation'],'docs/verification/issue-catalog-deletion-summary-20261128.json','docs/verification/catalog-deletion-http-readback-20261128.json']:
  if item not in row['evidence']:row['evidence'].append(item)
audit['latestLocalVerification']=audit['latestCatalogDeletionDelivery']='docs/verification/issue-catalog-deletion-summary-20261128.json';audit['overallStatus']='web_reconstruction_in_progress_source_equivalence_unproven';write('goal-requirements-audit-2026-11-27.json',audit)
with(root/summary['implementation']).open('a',encoding='utf-8') as output:output.write(f'\n## 最终验收\n\n新网页2、相关回归55通过；PHP13套622断言/19份生产PHP lint、MySQL49断言（真实webman HTTP15）通过；234单元、238模块构建、21项干净验包通过。26迁移/84表，原25迁移逐字节保持；日常37业务键、28/12/2记录保持。\n\n运行包：`{archive.name}`；SHA256：`{build["sha256"]}`。汇总证据：`docs/verification/issue-catalog-deletion-summary-20261128.json`。\n')
print(json.dumps({'archive':str(archive),'sha256':build['sha256'],'browserPassed':57,'phpAssertions':622,'mysqlAssertions':49,'unitPassed':234,'migrations':26,'cleanChecks':21}))
