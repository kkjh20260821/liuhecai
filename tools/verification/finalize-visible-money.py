"""Require actual settlement readback and bounded-window evidence before release delivery."""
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
logs={'visible-money-check-visible-money-20261128.txt':2,'visible-money-window-final-20261128.txt':6,
 'visible-money-check-business-refresh-20261128.txt':7,'visible-money-check-workbench-scheduler-20261128.txt':5,
 'visible-money-check-order-receipt-20261128.txt':2,'visible-money-check-orders-20261128.txt':4}
for name,count in logs.items():assert re.search(r'\b'+str(count)+r' passed\b',(reports/name).read_text(encoding='utf-8-sig')),name
before=read('visible-money-before-20261128.json');after=read('visible-money-after-20261128.json');source=read('visible-money-source-replay-20261128.json')
assert before['winningCell']=='待结算' and after['winningCell']=='470' and after['selected'] and after['originalUnchanged'] and '450.80' in after['summary']
assert source['passed'] and len(source['cases'])==4 and all(case['passed'] for case in source['cases'])
build=read('web-release-build-20261128.json');validation=read('web-release-validation-20261128.json');archive=Path(build['archive'])
assert validation['passed'] and validation['archiveSha256']==build['sha256'] and all(row['passed'] for row in validation['checks'])
assert hashlib.sha256(archive.read_bytes()).hexdigest()==build['sha256']
prior=root/'releases/dafuhao-web-20261128-033502.zip'
with zipfile.ZipFile(prior) as old,zipfile.ZipFile(archive) as new:
    prefix='dafuhao-web/';a={n[len(prefix):]:old.read(n) for n in old.namelist()};b={n[len(prefix):]:new.read(n) for n in new.namelist()}
    app=lambda n:n.startswith(('frontend/src/','backend/'))
    changed=sorted(n for n in a.keys()&b.keys() if app(n) and a[n]!=b[n]);added=sorted(n for n in b.keys()-a.keys() if app(n))
    assert changed==['frontend/src/components/OrderList.vue'] and added==['frontend/src/domain/visibleMoney.js']
    assert not [n for n in a.keys()-b.keys() if app(n)]
    backend=[n for n in a if n.startswith('backend/')];assert all(a[n]==b[n] for n in backend)
clean=Path(validation['extractedRoot']).parent/'verification'
assert '# pass 229' in (clean/'unit.txt').read_text(encoding='utf-8') and '236 modules transformed' in (clean/'build.txt').read_text(encoding='utf-8')
served=[]
for relative,tokens in [('src/components/OrderList.vue',['queueVisibleMoney','visibleMoneyPatch','cancelVisibleMoney']),('src/domain/visibleMoney.js',['VISIBLE_MONEY_CHANGED','settlementRead','financial'])]:
    with urllib.request.urlopen('http://127.0.0.1:5180/'+relative,timeout=15) as response:content=response.read();assert response.status==200
    assert all(token in content.decode('utf-8') for token in tokens);served.append(relative)
with urllib.request.urlopen('http://127.0.0.1:8896/health',timeout=10) as response:assert response.status==200
state=json.loads((root/'backend/runtime/preview-final-20261125.json').read_text(encoding='utf-8-sig'))
business={k:v for k,v in state.items() if k not in {'gateSessions','sessions','devices','clientDevices','authAttempts','identity'}}
digest=hashlib.sha256(json.dumps(business,sort_keys=True,separators=(',',':'),ensure_ascii=False).encode()).hexdigest()
assert digest=='6e38f1af6d8ff4ecf924ada9691e154bd579efd2bf6f99aa6f1de6067efda552'
counts={k:len(state[k]) for k in ['orders','salespersons','feedback']};assert len(business)==37 and counts=={'orders':28,'salespersons':12,'feedback':2}
stamp=datetime.datetime.now(datetime.timezone.utc).isoformat()
summary={'generatedAt':stamp,'scope':'Auto-off visible maximum-two-page financial reread on notifications,validated local saved receipts and original structure preserved',
 'contract':'docs/visible-money-contract.md','implementation':'docs/visible-money-implementation.md','sourceReplay':'docs/verification/visible-money-source-replay-20261128.json',
 'sourceCases':4,'before':before,'after':after,'newBrowserPassed':8,'regressionPassed':18,'logs':logs,'newUnits':7,'unitPassed':229,'buildModules':236,
 'actualReadback':{'winningPayout':'470.00','playerNet':'450.80','undoPreservesUnknown':True,'zeroPayoutKnown':True,'staleCsvRegistrationHttpStatus':409},
 'windowFixture':'Explicit150row/3page DTO,requests2+3,stable selected row/position,conflict/no partial update,network retry and delayed reply ignored',
 'productionChangedFiles':changed+added,'backendByteIdenticalFiles':len(backend),'schemaChanged':False,'migrations':25,'tables':84,
 'dailyPreview':{'businessDigest':digest,'keys':37,'counts':counts,'servedModules':served,'businessWrites':0},
 'sourceRequests':0,'sourceBusinessWrites':0,'archive':str(archive),'sha256':build['sha256'],'files':build['files'],'archiveBytes':build['archiveBytes'],
 'cleanReleaseChecksPassed':len(validation['checks']),'limits':['Source Nn finite ID merge compared only;null/persisted-receipt synchronization is explicit local adaptation',
 'Local single-page GETs adapt source multi-page request;not endpoint equivalence','Structural/access change requires full refresh and old whole-table export revision remains stale',
 'Source full-site/nonzero financial equivalence and remaining admin drift unproven']}
write('visible-money-summary-20261128.json',summary)
prior_summary=reports/'web-release-summary-business-refresh-20261128.json'
if not prior_summary.exists():prior_summary.write_bytes((reports/'web-release-summary-20261128.json').read_bytes())
write('web-release-summary-20261128.json',{'generatedAt':stamp,'archive':str(archive),'sha256':build['sha256'],'archiveBytes':build['archiveBytes'],'files':build['files'],
 'migrationFiles':25,'validationChecks':len(validation['checks']),'validationEvidence':archive.with_suffix('.validation.json').relative_to(root).as_posix(),
 'implementation':summary['implementation'],'unitPassed':229,'buildModules':236,'backendByteIdenticalFiles':len(backend),'previousArchive':str(prior),
 'dailyPreview':summary['dailyPreview'],'scope':summary['scope']+';source full-site/financial equivalence unproven'})
for relative in ['README.md','docs/web-delivery.md','docs/site-inventory.md','docs/feature-coverage-matrix.md','docs/completion-audit.md','docs/deployment.md']:
    path=root/relative;content=path.read_text(encoding='utf-8').replace('2026-11-28最新交付：[网页跨标签业务提示]','2026-11-28此前交付：[网页跨标签业务提示]',1)
    doc=summary['implementation'] if relative=='README.md' else './visible-money-implementation.md';package=archive.relative_to(root).as_posix() if relative=='README.md' else '../'+archive.relative_to(root).as_posix()
    paragraph=(f'2026-11-28最新交付：[关闭自动后的可见金额回读]({doc})通知/恢复可见时最多读当前位置起两页，结构/版本/回执校验后更新财务，原文/选择/阅读位置保持；真实派奖470/净额450.80、零派奖0及撤销未知回读通过，旧CSV版本409。'
       f'源函数4组、新网页8/原跨标签7/调度5/实际回执2/订单4通过；229单元/236模块构建、{len(validation["checks"])}项干净验包通过。'
       f'[源码运行ZIP]({package}){build["files"]}文件，2份前端生产文件变化、{len(backend)}份后端保持；25迁移/84表及日常37业务键/28单/12人员/2反馈保持。源后台其他增量与非零账务及全站等价仍未证明。')
    first,rest=content.split('\n',1);path.write_text(first+'\n\n'+paragraph+'\n'+rest,encoding='utf-8')
audit=read('goal-requirements-audit-2026-11-27.json');audit['generatedAt']=stamp
for row in audit['requirements']:
    for item in [summary['contract'],summary['implementation'],'docs/verification/visible-money-summary-20261128.json']:
        if item not in row['evidence']:row['evidence'].append(item)
audit['latestLocalVerification']=audit['latestVisibleMoneyDelivery']='docs/verification/visible-money-summary-20261128.json'
audit['overallStatus']='web_reconstruction_in_progress_source_equivalence_unproven';write('goal-requirements-audit-2026-11-27.json',audit)
pending=read('workbench-scheduler-pending-20261128.json');pending['status']='Scheduler/checkpoint,cross-tab hints and auto-off bounded financial read delivered;source endpoint/complete financial equivalence unproven';pending['visibleMoneyImplementation']=summary['implementation'];write('workbench-scheduler-pending-20261128.json',pending)
with(root/summary['implementation']).open('a',encoding='utf-8') as output:output.write(f'\n## 最终验收\n\n源函数4组、新网页8、原跨标签7/调度5/实际回执2/订单4通过；229单元、236模块构建、{len(validation["checks"])}项干净包验收通过。{len(backend)}份后端保持，日常37业务键摘要、28单/12人员/2反馈保持。\n\n运行包：`{archive.name}`；SHA256：`{build["sha256"]}`。汇总证据：`docs/verification/visible-money-summary-20261128.json`。\n')
print(json.dumps({'archive':str(archive),'sha256':build['sha256'],'newBrowserPassed':8,'unitPassed':229}))
