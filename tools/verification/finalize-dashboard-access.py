"""Seal current-source access evidence, packaged integrity and read-only preview checks."""
import datetime
import hashlib
import json
from pathlib import Path
import re
import urllib.request
import zipfile

root=Path(__file__).resolve().parents[2]
reports=root/'docs/verification'
def read(name):return json.loads((reports/name).read_text(encoding='utf-8-sig'))
def write(name,value):(reports/name).write_text(json.dumps(value,ensure_ascii=False,indent=2)+'\n',encoding='utf-8')
logs={'dashboard-access-browser-20261128.txt':3,'dashboard-access-change-20261128.txt':2,
      'dashboard-access-regression-dashboard-20261128.txt':11,'dashboard-access-regression-context-20261128.txt':7,
      'dashboard-access-regression-window-20261128.txt':1,'dashboard-access-regression-settlement-20261128.txt':3}
for name,count in logs.items():
    assert re.search(r'\b'+str(count)+r' passed\b',(reports/name).read_text(encoding='utf-8-sig')),name
before=read('dashboard-access-before-20261128.json');after=read('dashboard-access-after-20261128.json')
assert before['sourceButtons']==0 and before['displayedOdds']=='-'
assert after['sourceButtons']==1 and after['displayedOdds']=='48.00' and after['frequencyButtons']==after['staffInputs']==0
build=read('web-release-build-20261128.json');validation=read('web-release-validation-20261128.json')
assert validation['passed'] and validation['archiveSha256']==build['sha256'] and all(row['passed'] for row in validation['checks'])
archive=Path(build['archive']);prior=root/'releases/dafuhao-web-20261128-021909.zip'
assert hashlib.sha256(archive.read_bytes()).hexdigest()==build['sha256']
with zipfile.ZipFile(prior) as old,zipfile.ZipFile(archive) as new:
    prefix='dafuhao-web/'
    old_files={n[len(prefix):]:old.read(n) for n in old.namelist()};new_files={n[len(prefix):]:new.read(n) for n in new.namelist()}
    application=lambda n:n.startswith(('frontend/src/','backend/'))
    assert {n for n in old_files if application(n)}=={n for n in new_files if application(n)}
    changed=sorted(n for n in old_files if application(n) and old_files[n]!=new_files[n])
    assert changed==['frontend/src/components/DataCenterTable.vue','frontend/src/views/DashboardView.vue'],changed
    backend=sum(n.startswith('backend/') for n in new_files)
clean=Path(validation['extractedRoot']).parent/'verification'
assert '# pass 197' in (clean/'unit.txt').read_text(encoding='utf-8')
assert '231 modules transformed' in (clean/'build.txt').read_text(encoding='utf-8')
served=[]
for relative,tokens in [('src/views/DashboardView.vue',['canViewSalespeople','canViewFrequency']),('src/components/DataCenterTable.vue',['row.amount','averageOdds'])]:
    with urllib.request.urlopen('http://127.0.0.1:5180/'+relative,timeout=15) as response:
        content=response.read();assert response.status==200 and 'javascript' in response.headers['Content-Type']
    assert all(token in content.decode('utf-8') for token in tokens)
    served.append({'module':relative,'sha256':hashlib.sha256(content).hexdigest()})
with urllib.request.urlopen('http://127.0.0.1:8896/health',timeout=10) as response:assert response.status==200
state=json.loads((root/'backend/runtime/preview-final-20261125.json').read_text(encoding='utf-8-sig'))
business={k:v for k,v in state.items() if k not in {'gateSessions','sessions','devices','clientDevices','authAttempts','identity'}}
digest=hashlib.sha256(json.dumps(business,sort_keys=True,separators=(',',':'),ensure_ascii=False).encode()).hexdigest()
assert digest=='6e38f1af6d8ff4ecf924ada9691e154bd579efd2bf6f99aa6f1de6067efda552'
counts={k:len(state[k]) for k in ['orders','salespersons','feedback']}
assert len(business)==37 and counts=={'orders':28,'salespersons':12,'feedback':2}
source=root/'docs/evidence/live-assets-2026-11-27/HomeView-DzT5Jejt.js';text=source.read_text(encoding='utf-8')
tokens=['ur(`SALESPERSON_VIEW`)','ur(`FREQUENCY_RANK`)','Number(e.amount)>0?Number(e.averageOdds).toFixed(2)', 'Number(t.amount)>0&&t.playCode']
assert all(token in text for token in tokens)
source_evidence={'kind':'Retained current published HomeView inspected offline;not new source runtime',
    'path':source.relative_to(root).as_posix(),'sha256':hashlib.sha256(source.read_bytes()).hexdigest(),
    'branches':[{'token':token,'excerpt':text[max(0,text.index(token)-70):text.index(token)+len(token)+100]} for token in tokens]}
write('dashboard-access-source-20261128.json',source_evidence)
stamp=datetime.datetime.now(datetime.timezone.utc).isoformat()
summary={'generatedAt':stamp,'scope':'Dashboard original-source access independent of optional counts and source-shaped permission controls;no backend business changes',
    'implementation':'docs/data-center-access-implementation.md','contract':'docs/data-center-access-contract.md','sourceEvidence':'docs/verification/dashboard-access-source-20261128.json',
    'sourceRequestsThisModule':0,'sourceBusinessWritesThisModule':0,'sourceComparison':'Retained current HomeView permission and original-amount branches;not live restricted-role evidence',
    'before':before,'after':after,'newBrowserPassed':5,'regressionBrowserPassed':22,'browserLogs':logs,
    'frequencyFixtureLimitation':'New purchased plans require frequency; omitted-frequency browser DTO is explicitly controlled,source pages and membership purchase equivalence are not inferred',
    'productionChangedFiles':changed,'backendByteIdenticalFiles':backend,'schemaChanged':False,'migrationFiles':25,'tables':84,
    'dailyPreview':{'businessDigest':digest,'keys':37,'counts':counts,'servedModules':served,'businessWrites':0,'health':True},
    'archive':str(archive),'sha256':build['sha256'],'archiveBytes':build['archiveBytes'],'files':build['files'],
    'cleanReleaseChecksPassed':len(validation['checks']),'unitPassed':197,'buildModules':231}
write('dashboard-access-summary-20261128.json',summary)
prior_summary=reports/'web-release-summary-financial-matrix-20261128.json'
if not prior_summary.exists():prior_summary.write_bytes((reports/'web-release-summary-20261128.json').read_bytes())
write('web-release-summary-20261128.json',{'generatedAt':stamp,'archive':str(archive),'sha256':build['sha256'],
    'archiveBytes':build['archiveBytes'],'files':build['files'],'migrationFiles':25,'validationChecks':len(validation['checks']),
    'validationEvidence':archive.with_suffix('.validation.json').relative_to(root).as_posix(),'implementation':summary['implementation'],
    'previousArchive':str(prior),'productionChangedFiles':changed,'backendByteIdenticalFiles':backend,'unitPassed':197,'buildModules':231,
    'dailyPreview':summary['dailyPreview'],'scope':'Vue/webman web delivery;source financial/full-site equivalence remains unproven'})
for relative in ['README.md','docs/web-delivery.md','docs/site-inventory.md','docs/feature-coverage-matrix.md','docs/completion-audit.md','docs/deployment.md']:
    path=root/relative;content=path.read_text(encoding='utf-8').replace('2026-11-28最新交付：[真实MySQL下注与结算矩阵]','2026-11-28此前交付：[真实MySQL下注与结算矩阵]',1)
    doc=summary['implementation'] if relative=='README.md' else './data-center-access-implementation.md'
    package=archive.relative_to(root).as_posix() if relative=='README.md' else '../'+archive.relative_to(root).as_posix()
    paragraph=(f'2026-11-28最新交付：[数据中心权益与原单来源]({doc})修复缺少次数时13单来源入口消失/赔率隐藏，按源权限分支显示次数与业务员筛选，同账号权益变化清除旧范围。'
        f'新增网页5项、原数据中心11/归属7/窗口1/实际结算3项通过；[源码运行ZIP]({package}){build["files"]}文件、{len(validation["checks"])}项干净验包、197单元/231模块构建通过。'
        f'仅2份Vue变化，{backend}份后端逐字节保持；25迁移/84表及日常37业务键、28单/12人员/2反馈保持。缺少次数字段为受控DTO分支，源风险预测及完整等价仍未证明。')
    first,rest=content.split('\n',1);path.write_text(first+'\n\n'+paragraph+'\n'+rest,encoding='utf-8')
audit=read('goal-requirements-audit-2026-11-27.json');audit['generatedAt']=stamp
for row in audit['requirements']:
    for item in [summary['implementation'],summary['contract'],'docs/verification/dashboard-access-summary-20261128.json']:
        if item not in row['evidence']:row['evidence'].append(item)
audit['latestLocalVerification']=audit['latestDashboardAccessDelivery']='docs/verification/dashboard-access-summary-20261128.json'
audit['overallStatus']='web_reconstruction_in_progress_source_equivalence_unproven';write('goal-requirements-audit-2026-11-27.json',audit)
implementation=root/summary['implementation']
with implementation.open('a',encoding='utf-8') as output:output.write(f'\n## 最终验收\n\n新增5项及原数据中心11/归属7/窗口1/实际结算3项通过。干净包{len(validation["checks"])}项验收、197单元/231模块构建通过；{backend}份后端逐字节保持，25迁移/84表不变。日常37业务键摘要和28单/12人员/2反馈保持。\n\n运行包：`{archive.name}`；SHA256：`{build["sha256"]}`。最终证据：`docs/verification/dashboard-access-summary-20261128.json`。\n')
print(json.dumps({'archive':str(archive),'sha256':build['sha256'],'newBrowserPassed':5,'backendByteIdenticalFiles':backend}))
