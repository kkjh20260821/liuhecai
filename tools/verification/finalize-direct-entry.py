"""Publish observed direct-entry evidence; keep full source equivalence unproven."""
import datetime
import hashlib
import json
from pathlib import Path

root = Path(__file__).resolve().parents[2]
reports = root / 'docs/verification'


def read(name):
    return json.loads((reports / name).read_text(encoding='utf-8'))


def write(name, value):
    (reports / name).write_text(json.dumps(value, indent=2, ensure_ascii=False) + '\n', encoding='utf-8')


build = read('web-release-build-20261128.json')
validation = read('web-release-validation-20261128.json')
preview = read('direct-entry-preview-20261128.json')
diff = read('direct-entry-release-diff-20261128.json')
geometry = read('direct-entry-geometry-20261128.json')
records = read('direct-entry-records-20261128.json')['records']
assert validation['passed'] and len(validation['checks']) == 21 and all(row['passed'] for row in validation['checks'])
assert validation['archiveSha256'] == build['sha256'] and preview['businessDigestPreserved'] and preview['servedCurrentSourceVerified']
assert diff['backendByteIdenticalFiles'] == 607 and len(diff['changedApplicationFiles']) == len(diff['addedApplicationFiles']) == 2
assert len(geometry['observations']) == 9 and all(not row['deltas'] for row in geometry['observations'])
assert len(records) == 3 and sum(row['count'] for row in records) == sum(row['readBack'] for row in records) == 71
assert sum(round(float(row['total']) * 100) for row in records) == 1775 and all(row['posts'] == 1 for row in records)
logs = {'direct-entry-browser-20261128.txt': '6 passed', 'direct-entry-manual-flow-20261128.txt': '10 passed',
        'direct-entry-manual-context-20261128.txt': '9 passed', 'direct-entry-workbench-20261128.txt': '13 passed',
        'direct-entry-unit-20261128.txt': '# pass 197', 'direct-entry-build-20261128.txt': '227 modules transformed',
        'direct-entry-baseline-final-20261128.txt': '1 passed'}
for name, token in logs.items():
    assert token in (reports / name).read_text(encoding='utf-8-sig'), name
archive = Path(build['archive'])
assert hashlib.sha256(archive.read_bytes()).hexdigest() == build['sha256']
clean = Path(validation['extractedRoot']).parent / 'verification'
assert '# pass 197' in (clean / 'unit.txt').read_text(encoding='utf-8')
assert '227 modules transformed' in (clean / 'build.txt').read_text(encoding='utf-8')
stamp = datetime.datetime.now(datetime.timezone.utc).isoformat()
summary = {'generatedAt': stamp, 'scope': 'Vue ordinary web direct amount entry for PING_MA,PING_TE_WEI,PING_TE_XIAO',
    'contract': 'docs/direct-entry-contract.md', 'implementation': 'docs/direct-entry-implementation.md',
    'sourceEvidence': 'docs/evidence/direct-entry-static-20261128.json', 'sourceNetworkRequestsThisModule': 0, 'sourceBusinessWritesThisModule': 0,
    'baseline': 'docs/verification/direct-entry-before-20261128.json',
    'baselineReproducedFromArchive': 'releases/dafuhao-web-20261128-011417.zip',
    'sourceComparisonKind': geometry['kind'], 'layoutWidths': [1080, 700, 390], 'replayViews': 9,
    'geometryAndColorMeasurements': sum(row['measurements'] for row in geometry['observations']), 'geometryDeltas': 0,
    'numericTolerancePixels': .1, 'stringComparison': 'exact', 'geometryEvidence': 'docs/verification/direct-entry-geometry-20261128.json',
    'browserPassed': 6, 'allSelectionOrders': 3, 'allSelectionItems': 71, 'allSelectionAmount': '17.75',
    'recoveryOrders': 1, 'recoveryAmount': '7.25', 'actualReadbackEvidence': 'docs/verification/direct-entry-records-20261128.json',
    'manualFlowBrowserPassed': 10, 'manualContextBrowserPassed': 9, 'workbenchBrowserPassed': 13, 'unitPassed': 197, 'buildModules': 227,
    'productionChangedFiles': diff['changedApplicationFiles'] + diff['addedApplicationFiles'], 'backendByteIdenticalFiles': 607,
    'schemaChanged': False, 'migrationFiles': 25, 'tables': 84, 'engineVersion': 'literal-mapped-runtime-20261128-v17',
    'dailyPreview': preview, 'releaseDiffEvidence': 'docs/verification/direct-entry-release-diff-20261128.json',
    'archive': str(archive), 'sha256': build['sha256'], 'archiveBytes': build['archiveBytes'], 'files': build['files'],
    'cleanReleaseChecksPassed': 21, 'releaseValidation': archive.with_suffix('.validation.json').relative_to(root).as_posix(), 'logs': list(logs),
    'initialFailures': [
        {'logs': ['direct-entry-baseline-20261128.txt', 'direct-entry-initial-20261128.txt', 'direct-entry-baseline-restored-20261128.txt'],
         'reason': 'Baseline was still running when source changed;Vue attribute lacked closing template backtick and test used wrong Chinese play label. Restored prior package Vue entry files, fixed label, completed independent baseline then restored corrected implementation'},
        {'log': 'direct-entry-functional-initial-20261128.txt', 'evidence': 'docs/verification/direct-entry-geometry-initial-20261128.json',
         'reason': '5functional tests passed,geometry found input border/radius global source rules omitted;derive includes source global input rules,full6tests then passed'},
    ],
    'limitations': ['Retained-template transcription and full original CSS replay is not live source runtime or whole-site pixel proof',
                   'Source nonzero financial equivalence and complete website equivalence remain unproven',
                   'No backend or DDL changes;MySQL,Nginxfinancial and Linux/systemd/TLS onsite not rerun for this UI module']}
write('direct-entry-summary-20261128.json', summary)
prior = reports / 'web-release-summary-combination-entry-20261128.json'
if not prior.exists():
    prior.write_bytes((reports / 'web-release-summary-20261128.json').read_bytes())
write('web-release-summary-20261128.json', {'generatedAt': stamp, 'archive': str(archive), 'sha256': build['sha256'],
    'archiveBytes': build['archiveBytes'], 'files': build['files'], 'migrationFiles': 25,
    'buildEvidence': archive.with_suffix('.build.json').relative_to(root).as_posix(), 'validationEvidence': summary['releaseValidation'],
    'implementation': summary['implementation'], 'validationChecks': 21, 'sourceAndMigrationsCopiedByteForByte': True,
    'unitPassed': 197, 'buildModules': 227, 'rebuiltDistFilesIdentical': diff['distFiles'], 'actualIsolatedBetAmount': '30.00',
    'ownedApiPortReleased': validation['ownedProcessStopped'], 'archiveUnchanged': validation['archiveUnchanged'],
    'previousArchive': 'releases/dafuhao-web-20261128-011417.zip', 'previousSummary': prior.relative_to(root).as_posix(),
    'changesFromPreviousArchive': '4Vue sources/styles;607backend files byte-identical;direct rows show numbers and A/B odds and submit in display order;25migrations84tables unchanged',
    'dailyPreview': preview, 'scope': 'Web source/runtime delivery;sourcefinancial equivalence and Linux/systemd/TLS remain unproven'})
for relative in ['README.md', 'docs/web-delivery.md', 'docs/site-inventory.md', 'docs/feature-coverage-matrix.md', 'docs/completion-audit.md', 'docs/deployment.md']:
    path = root / relative
    content = path.read_text(encoding='utf-8')
    if '[平码、平特尾与平特肖金额页]' in content.split('\n\n')[1]:
        continue
    content = content.replace('2026-11-28最新交付：[连码、不中与生肖连选号页]', '2026-11-28此前交付：[连码、不中与生肖连选号页]', 1)
    doc = 'docs/direct-entry-implementation.md' if relative == 'README.md' else './direct-entry-implementation.md'
    package = archive.relative_to(root).as_posix() if relative == 'README.md' else '../' + archive.relative_to(root).as_posix()
    paragraph = (f'2026-11-28最新交付：[平码、平特尾与平特肖金额页]({doc})补齐49号码五列表和10尾/12生肖四列表、号码映射与逐行A/B赔率；'
        '按显示顺序单击保存，保留原请求恢复及新编辑金额。新增网页6项、3单71项17.75元全选保存/逐注与回执回读，另7.25元原请求恢复；'
        '9种保留模板/原CSS重放10557项几何及样式0超差（数值容差0.1px）。'
        '原手工10/归属9/工作台13/单元197/227模块构建通过。'
        f'最新[源码运行ZIP]({package})934文件、21项干净解压验收通过；4份前端文件变化、607份后端逐字节保持。'
        '无新增DDL，日常37业务键和28单/12业务员/2反馈保持；源非零财务及全站等价仍未证明。')
    first, rest = content.split('\n', 1)
    path.write_text(first + '\n\n' + paragraph + '\n' + rest, encoding='utf-8')
audit = read('goal-requirements-audit-2026-11-27.json')
audit['generatedAt'] = stamp
for row in audit['requirements']:
    for item in [summary['contract'], summary['implementation'], 'docs/verification/direct-entry-summary-20261128.json']:
        if item not in row['evidence']:
            row['evidence'].append(item)
    note = (' Direct entry:3plays/3all-selection orders71items17.75CNY+7.25CNYrecovery;6browser;9static template+CSS replays10557geometry/style checks0deltas(.1px);'
            '10manual/9context/13workbench/197units/227build/21clean checks;4frontend files/607backend files unchanged;934file archive20261128-012859. '
            'Source row ordering and A/B display aligned;25migrations84tables/daily37keys28orders12people2feedback unchanged.Sourcefinancial/full-site equivalence unproven.')
    if '934file archive20261128-012859' not in row.get('verified', ''):
        row['verified'] = row.get('verified', '') + note
audit['overallStatus'] = 'web_reconstruction_in_progress_source_equivalence_unproven'
audit['latestLocalVerification'] = 'docs/verification/direct-entry-summary-20261128.json'
audit['latestDirectEntryDelivery'] = 'docs/verification/direct-entry-summary-20261128.json'
write('goal-requirements-audit-2026-11-27.json', audit)
print(json.dumps({'archive': str(archive), 'sha256': build['sha256'], 'checks': 21, 'layoutMeasurements': summary['geometryAndColorMeasurements']}))
