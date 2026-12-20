"""Record the delivered combination pages and retain the original goal's unproven scope."""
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
preview = read('combination-entry-preview-20261128.json')
diff = read('combination-entry-release-diff-20261128.json')
geometry = read('combination-entry-geometry-20261128.json')
assert validation['passed'] and len(validation['checks']) == 21 and all(row['passed'] for row in validation['checks'])
assert validation['archiveSha256'] == build['sha256'] and preview['businessDigestPreserved'] and preview['servedCurrentSourceVerified']
assert diff['backendByteIdenticalFiles'] == 607 and len(diff['changedApplicationFiles']) == 3 and len(diff['addedApplicationFiles']) == 2
assert len(geometry['observations']) == 18 and all(not row['deltas'] for row in geometry['observations'])
records = []
for group in ['连码', '不中', '生肖连']:
    records.extend(read(f'combination-entry-records-{group}-20261128.json')['records'])
assert len(records) == 42 and sum(row['count'] for row in records) == sum(row['readBack'] for row in records) == 85
assert sum(round(float(row['total']) * 100) for row in records) == 10625
logs = {'combination-entry-browser-20261128.txt': '6 passed', 'combination-entry-manual-flow-20261128.txt': '10 passed',
        'combination-entry-manual-context-20261128.txt': '9 passed', 'combination-entry-tail-20261128.txt': '5 passed',
        'combination-entry-workbench-20261128.txt': '13 passed', 'combination-entry-unit-20261128.txt': '# pass 197',
        'combination-entry-build-20261128.txt': '225 modules transformed'}
for name, marker in logs.items():
    assert marker in (reports / name).read_text(encoding='utf-8-sig'), name
archive = Path(build['archive'])
assert hashlib.sha256(archive.read_bytes()).hexdigest() == build['sha256']
clean = Path(validation['extractedRoot']).parent / 'verification'
assert '# pass 197' in (clean / 'unit.txt').read_text(encoding='utf-8')
assert '225 modules transformed' in (clean / 'build.txt').read_text(encoding='utf-8')
stamp = datetime.datetime.now(datetime.timezone.utc).isoformat()
summary = {'generatedAt': stamp, 'scope': 'Vue manual combination entry for21subplays:5number combinations,12unhit,4zodiac,normal/drag',
           'contract': 'docs/combination-entry-contract.md', 'implementation': 'docs/combination-entry-implementation.md',
           'sourceEvidence': 'docs/evidence/combination-entry-static-20261128.json', 'sourceNetworkRequestsThisModule': 0,
           'sourceBusinessWritesThisModule': 0, 'baseline': 'docs/verification/combination-entry-before-20261128.json',
           'sourceComparisonKind': geometry['kind'], 'layoutWidths': [1080, 700, 390], 'replayViews': 18,
           'geometryAndColorMeasurements': sum(row['measurements'] for row in geometry['observations']), 'geometryDeltas': 0,
           'numericTolerancePixels': .1, 'colorComparison': 'exact', 'geometryEvidence': 'docs/verification/combination-entry-geometry-20261128.json',
           'browserPassed': 6, 'actualIsolatedOrders': 42, 'actualIsolatedItems': 85, 'actualIsolatedTotal': '106.25',
           'actualReadbackEvidence': [f'docs/verification/combination-entry-records-{group}-20261128.json' for group in ['连码', '不中', '生肖连']],
           'manualFlowBrowserPassed': 10, 'manualContextBrowserPassed': 9, 'tailBrowserPassed': 5, 'workbenchBrowserPassed': 13,
           'unitPassed': 197, 'buildModules': 225,
           'productionChangedFiles': diff['changedApplicationFiles'] + diff['addedApplicationFiles'], 'backendByteIdenticalFiles': 607,
           'schemaChanged': False, 'migrationFiles': 25, 'tables': 84, 'engineVersion': 'literal-mapped-runtime-20261128-v17',
           'zodiacPreviewFix': 'Use issue-year zodiac order, including rotation on year-config change; source B boundary preserved',
           'responsiveAdaptation': 'Retain original wide number grids inside horizontal scrolling component; no page widening',
           'dailyPreview': preview, 'releaseDiffEvidence': 'docs/verification/combination-entry-release-diff-20261128.json',
           'archive': str(archive), 'sha256': build['sha256'], 'archiveBytes': build['archiveBytes'], 'files': build['files'],
           'cleanReleaseChecksPassed': 21, 'releaseValidation': archive.with_suffix('.validation.json').relative_to(root).as_posix(),
           'logs': list(logs),
           'initialFailures': [{'evidence': 'docs/verification/combination-entry-geometry-initial-20261128.txt',
                                'reason': '18input text-color differences from omitted source global input rule;derived CSS corrected and complete suite passed'}],
           'limitations': ['Static retained-template transcription/full original CSS replay is not live source runtime or whole-site pixel proof',
                           'Source nonzero financial equivalence and complete website equivalence remain unproven',
                           'No backend/DDL changes; MySQL,Nginxfinancial and Linux/systemd/TLS onsite not rerun for this UI module']}
write('combination-entry-summary-20261128.json', summary)
prior = reports / 'web-release-summary-tail-entry-20261128.json'
if not prior.exists():
    prior.write_bytes((reports / 'web-release-summary-20261128.json').read_bytes())
release = {'generatedAt': stamp, 'archive': str(archive), 'sha256': build['sha256'], 'archiveBytes': build['archiveBytes'],
           'files': build['files'], 'migrationFiles': 25, 'buildEvidence': archive.with_suffix('.build.json').relative_to(root).as_posix(),
           'validationEvidence': summary['releaseValidation'], 'implementation': summary['implementation'], 'validationChecks': 21,
           'sourceAndMigrationsCopiedByteForByte': True, 'unitPassed': 197, 'buildModules': 225, 'rebuiltDistFilesIdentical': diff['distFiles'],
           'actualIsolatedBetAmount': '30.00', 'ownedApiPortReleased': validation['ownedProcessStopped'], 'archiveUnchanged': validation['archiveUnchanged'],
           'previousArchive': 'releases/dafuhao-web-20261128-010038.zip', 'previousSummary': prior.relative_to(root).as_posix(),
           'changesFromPreviousArchive': '5Vue sources/styles;607backend files byte-identical;issue-year zodiac preview order corrected;25migrations84tables unchanged',
           'dailyPreview': preview, 'scope': 'Web source/runtime delivery;sourcefinancial equivalence and Linux/systemd/TLS remain unproven'}
write('web-release-summary-20261128.json', release)
for relative in ['README.md', 'docs/web-delivery.md', 'docs/site-inventory.md', 'docs/feature-coverage-matrix.md', 'docs/completion-audit.md', 'docs/deployment.md']:
    path = root / relative
    content = path.read_text(encoding='utf-8')
    if '[连码、不中与生肖连选号页]' in content.split('\n\n')[1]:
        continue
    content = content.replace('2026-11-28最新交付：[尾数连选号页]', '2026-11-28此前交付：[尾数连选号页]', 1)
    doc = 'docs/combination-entry-implementation.md' if relative == 'README.md' else './combination-entry-implementation.md'
    package = archive.relative_to(root).as_posix() if relative == 'README.md' else '../' + archive.relative_to(root).as_posix()
    paragraph = (f'2026-11-28最新交付：[连码、不中与生肖连选号页]({doc})补齐21子玩法普通/胆拖、五列彩球及选择状态、当期生肖映射与A/B参数；'
                 '生肖确认预览按年度配置排序，不中显示数字标签。新增网页6项、42单85注106.25元真实保存/逐注及回执回读；'
                 '18种保留模板与原CSS重放、14868项几何/颜色0超差（数值容差0.1px）。'
                 '原手工10/归属9/尾数5/工作台13/单元197/225模块构建通过。'
                 f'最新[源码运行ZIP]({package})932文件、21项干净解压验收通过；5份前端文件变化、607份后端逐字节保持。'
                 '无新增DDL，日常37业务键和28单/12业务员/2反馈保持；源非零财务及全站等价仍未证明。')
    first, rest = content.split('\n', 1)
    path.write_text(first + '\n\n' + paragraph + '\n' + rest, encoding='utf-8')
audit = read('goal-requirements-audit-2026-11-27.json')
audit['generatedAt'] = stamp
for row in audit['requirements']:
    for item in [summary['contract'], summary['implementation'], 'docs/verification/combination-entry-summary-20261128.json']:
        if item not in row['evidence']:
            row['evidence'].append(item)
    note = (' Combination entry:21subplays/42actual orders85items106.25CNY;6browser;18static template+CSS replays14868geometry/color checks0deltas(.1px);'
            '10manual/9context/5tail/13workbench/197units/225build/21clean checks;5frontend files/607backend files unchanged;932file archive20261128-011417. '
            'Issue-year zodiac preview order corrected;25migrations84tables/daily37keys28orders12people2feedback unchanged.Sourcefinancial/full-site equivalence unproven.')
    if '932file archive20261128-011417' not in row.get('verified', ''):
        row['verified'] = row.get('verified', '') + note
audit['overallStatus'] = 'web_reconstruction_in_progress_source_equivalence_unproven'
audit['latestLocalVerification'] = 'docs/verification/combination-entry-summary-20261128.json'
audit['latestCombinationEntryDelivery'] = 'docs/verification/combination-entry-summary-20261128.json'
write('goal-requirements-audit-2026-11-27.json', audit)
print(json.dumps({'archive': str(archive), 'sha256': build['sha256'], 'checks': 21, 'layoutMeasurements': summary['geometryAndColorMeasurements']}))
