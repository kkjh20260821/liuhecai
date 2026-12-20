"""Require current-source evidence, targeted regressions and clean release before delivery."""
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
logs={'stream-retry-stream-retry-20261128.txt':3,'stream-retry-sidebar-settlement-20261128.txt':3,'stream-retry-feedback-20261128.txt':6,'stream-retry-rewards-20261128.txt':21}
for name,count in logs.items():assert re.search(r'\b'+str(count)+r' passed\b',(reports/name).read_text(encoding='utf-8-sig')),name
source=read('stream-retry-source-replay-20261128.json');runtime=read('source-business-recheck-20261128.json');comparison=read('source-release-comparison-20261128.json')
assert source['passed'] and len(source['cases'])==3 and runtime['complete'] and len(runtime['observations'])==5
assert comparison['oldFiles']==comparison['newFiles']==64
assert all(row['settlement']['nonzero']==0 for row in runtime['observations'] if 'settlement' in row)
build=read('web-release-build-20261128.json');validation=read('web-release-validation-20261128.json');archive=Path(build['archive'])
assert validation['passed'] and validation['archiveSha256']==build['sha256'] and all(row['passed'] for row in validation['checks'])
assert hashlib.sha256(archive.read_bytes()).hexdigest()==build['sha256']
prior=root/'releases/dafuhao-web-20261128-024259.zip'
with zipfile.ZipFile(prior) as old,zipfile.ZipFile(archive) as new:
    prefix='dafuhao-web/'
    a={n[len(prefix):]:old.read(n) for n in old.namelist()};b={n[len(prefix):]:new.read(n) for n in new.namelist()}
    application=lambda n:n.startswith(('frontend/src/','backend/'))
    changed=sorted(n for n in a.keys()&b.keys() if application(n) and a[n]!=b[n])
    added=sorted(n for n in b.keys()-a.keys() if application(n))
    assert changed==['frontend/src/domain/feedbackStream.js','frontend/src/views/RewardsView.vue']
    assert added==['frontend/src/domain/streamRetry.js']
    backend=[n for n in a if n.startswith('backend/')];assert all(a[n]==b[n] for n in backend)
clean=Path(validation['extractedRoot']).parent/'verification'
assert '# pass 203' in (clean/'unit.txt').read_text(encoding='utf-8')
build_log=(clean/'build.txt').read_text(encoding='utf-8');modules=int(re.search(r'(\d+) modules transformed',build_log).group(1))
served=[]
for relative,tokens in [('src/domain/feedbackStream.js',['streamRetryDelay','schedule(1000)']),('src/views/RewardsView.vue',['rewardOnline','streamTerminal']),('src/domain/streamRetry.js',['0.75','0.25'])]:
    with urllib.request.urlopen('http://127.0.0.1:5180/'+relative,timeout=15) as response:content=response.read();assert response.status==200
    assert all(token in content.decode('utf-8') for token in tokens);served.append(relative)
with urllib.request.urlopen('http://127.0.0.1:8896/health',timeout=10) as response:assert response.status==200
state=json.loads((root/'backend/runtime/preview-final-20261125.json').read_text(encoding='utf-8-sig'))
business={k:v for k,v in state.items() if k not in {'gateSessions','sessions','devices','clientDevices','authAttempts','identity'}}
digest=hashlib.sha256(json.dumps(business,sort_keys=True,separators=(',',':'),ensure_ascii=False).encode()).hexdigest()
assert digest=='6e38f1af6d8ff4ecf924ada9691e154bd579efd2bf6f99aa6f1de6067efda552'
counts={k:len(state[k]) for k in ['orders','salespersons','feedback']};assert len(business)==37 and counts=={'orders':28,'salespersons':12,'feedback':2}
stamp=datetime.datetime.now(datetime.timezone.utc).isoformat()
summary={'generatedAt':stamp,'scope':'Current public release recapture and source-aligned jitter/recovery for settlement/feedback/reward notifications',
 'contract':'docs/stream-retry-contract.md','implementation':'docs/stream-retry-implementation.md','sourceRuntimeEvidence':'docs/verification/source-business-recheck-20261128.json',
 'sourceReleaseComparison':'docs/verification/source-release-comparison-20261128.json','sourceReplay':'docs/verification/stream-retry-source-replay-20261128.json',
 'sourceBusinessWrites':0,'publicFiles':64,'remainingSourceModulesToReview':[name for name in comparison['requiresReview'] if name!='rewardWalletStream.js'],
 'browserPassed':3,'regressionPassed':30,'browserLogs':logs,'sourceReplayCases':3,'newUnitTests':6,'unitPassed':203,'buildModules':modules,
 'productionChangedFiles':changed+added,'backendByteIdenticalFiles':len(backend),'schemaChanged':False,'migrationFiles':25,'tables':84,
 'dailyPreview':{'businessDigest':digest,'keys':37,'counts':counts,'servedModules':served,'businessWrites':0},
 'archive':str(archive),'sha256':build['sha256'],'archiveBytes':build['archiveBytes'],'files':build['files'],'cleanReleaseChecksPassed':len(validation['checks']),
 'limits':['Current source business data is zero, nonzero financial equivalence unproven','Source visible-page refresh and admin changes require separate review','Browser/native UI tools unavailable; current runtime capture used authorized HTTP GETs','Source replay uses failed-response sandbox,not live stream interruption']}
write('stream-retry-summary-20261128.json',summary)
old_summary=reports/'web-release-summary-dashboard-access-20261128.json'
if not old_summary.exists():old_summary.write_bytes((reports/'web-release-summary-20261128.json').read_bytes())
write('web-release-summary-20261128.json',{'generatedAt':stamp,'archive':str(archive),'sha256':build['sha256'],'archiveBytes':build['archiveBytes'],'files':build['files'],
 'migrationFiles':25,'validationChecks':len(validation['checks']),'validationEvidence':archive.with_suffix('.validation.json').relative_to(root).as_posix(),
 'implementation':summary['implementation'],'unitPassed':203,'buildModules':modules,'backendByteIdenticalFiles':len(backend),'previousArchive':str(prior),'dailyPreview':summary['dailyPreview'],
 'scope':'Vue/webman delivery;current source full-site/financial equivalence unproven'})
for relative in ['README.md','docs/web-delivery.md','docs/site-inventory.md','docs/feature-coverage-matrix.md','docs/completion-audit.md','docs/deployment.md']:
    path=root/relative;text=path.read_text(encoding='utf-8').replace('2026-11-28最新交付：[数据中心权益与原单来源]','2026-11-28此前交付：[数据中心权益与原单来源]',1)
    doc=summary['implementation'] if relative=='README.md' else './stream-retry-implementation.md';package=archive.relative_to(root).as_posix() if relative=='README.md' else '../'+archive.relative_to(root).as_posix()
    paragraph=(f'2026-11-28最新交付：[通知重连与当前源站复采]({doc})重新只读采集64份公开资源及当前期/数据中心/9行全零结算；按新发布脚本接入75%–100%随机退避、online单次调度和有效连接保持。'
      f'3组源函数对照、新网页3/原侧栏3/反馈6/奖励21项通过，203单元及{modules}模块构建、{len(validation["checks"])}项干净验包通过。[源码运行ZIP]({package}){build["files"]}文件；'
      f'3份前端生产文件变化，{len(backend)}份后端保持；25迁移/84表及日常37业务键/28单/12人员/2反馈保持。源可见页刷新与后台增量仍待复核，源非零财务和全站等价未证明。')
    first,rest=text.split('\n',1);path.write_text(first+'\n\n'+paragraph+'\n'+rest,encoding='utf-8')
audit=read('goal-requirements-audit-2026-11-27.json');audit['generatedAt']=stamp
for row in audit['requirements']:
    for item in [summary['implementation'],summary['contract'],'docs/verification/stream-retry-summary-20261128.json']:
        if item not in row['evidence']:row['evidence'].append(item)
audit['latestLocalVerification']=audit['latestCurrentSourceDelivery']='docs/verification/stream-retry-summary-20261128.json'
audit['overallStatus']='web_reconstruction_in_progress_source_equivalence_unproven';write('goal-requirements-audit-2026-11-27.json',audit)
with (root/summary['implementation']).open('a',encoding='utf-8') as output:output.write(f'\n## 最终验收\n\n新网页3、原侧栏3/反馈6/奖励21通过；203单元、{modules}模块构建、{len(validation["checks"])}项干净包验收通过。{len(backend)}份后端保持，25迁移/84表及日常37业务键摘要、28单/12人员/2反馈保持。\n\n运行包：`{archive.name}`；SHA256：`{build["sha256"]}`。汇总证据：`docs/verification/stream-retry-summary-20261128.json`。\n')
print(json.dumps({'archive':str(archive),'sha256':build['sha256'],'unitPassed':203,'backendByteIdenticalFiles':len(backend)}))
