"""Publish proven tail-page module evidence without claiming whole-site equivalence."""
import datetime
import hashlib
import json
from pathlib import Path

root = Path(__file__).resolve().parents[2]
reports = root / 'docs/verification'


def read(name):
    return json.loads((reports / name).read_text(encoding='utf-8'))


def write(name, data):
    (reports / name).write_text(json.dumps(data, indent=2, ensure_ascii=False) + '\n', encoding='utf-8')


build = read('web-release-build-20261128.json')
validation = read('web-release-validation-20261128.json')
preview = read('tail-entry-preview-20261128.json')
diff = read('tail-entry-release-diff-20261128.json')
geometry = read('tail-entry-geometry-20261128.json')
records = read('tail-entry-records-20261128.json')['records']
assert validation['passed'] and len(validation['checks']) == 21 and all(row['passed'] for row in validation['checks'])
assert validation['archiveSha256'] == build['sha256'] and preview['businessDigestPreserved']
assert preview['servedCurrentSourceVerified'] and diff['backendByteIdenticalFiles'] == 607
assert len(geometry['observations']) == 8 and all(not row['deltas'] for row in geometry['observations'])
assert len(records) == 8 and sum(row['count'] for row in records) == sum(row['readBack'] for row in records) == 32
assert sum(round(float(row['total']) * 100) for row in records) == 8000
logs = {'tail-entry-browser-20261128.txt': '5 passed', 'tail-entry-manual-flow-20261128.txt': '10 passed',
        'tail-entry-workbench-20261128.txt': '13 passed', 'tail-entry-unit-20261128.txt': '# pass 197',
        'tail-entry-build-20261128.txt': '224 modules transformed'}
for name, marker in logs.items():
    assert marker in (reports / name).read_text(encoding='utf-8-sig'), name
archive = Path(build['archive'])
assert hashlib.sha256(archive.read_bytes()).hexdigest() == build['sha256']
clean = Path(validation['extractedRoot']).parent / 'verification'
assert '# pass 197' in (clean / 'unit.txt').read_text(encoding='utf-8')
assert '224 modules transformed' in (clean / 'build.txt').read_text(encoding='utf-8')
stamp = datetime.datetime.now(datetime.timezone.utc).isoformat()
summary = {'generatedAt': stamp, 'scope': 'Vue tail combination intake page, normal and drag modes; existing webman and money rules unchanged',
           'contract': 'docs/tail-entry-contract.md', 'implementation': 'docs/tail-entry-implementation.md',
           'sourceEvidence': 'docs/evidence/tail-entry-static-20261128.json', 'sourceNetworkRequestsThisModule': 0,
           'sourceBusinessWritesThisModule': 0, 'baseline': 'docs/verification/tail-entry-before-20261128.json',
           'sourceComparisonKind': geometry['kind'], 'layoutWidths': [1080, 700, 390, 300],
           'geometryAndColorMeasurements': sum(row['measurements'] for row in geometry['observations']), 'geometryDeltas': 0, 'numericTolerancePixels': 0.1, 'colorComparison': 'exact',
           'geometryEvidence': 'docs/verification/tail-entry-geometry-20261128.json', 'browserPassed': 5,
           'actualIsolatedOrders': 8, 'actualIsolatedItems': 32, 'actualIsolatedTotal': '80.00',
           'actualReadbackEvidence': 'docs/verification/tail-entry-records-20261128.json',
           'manualFlowBrowserPassed': 10, 'workbenchBrowserPassed': 13, 'unitPassed': 197, 'buildModules': 224,
           'productionChangedFiles': diff['changedApplicationFiles'] + diff['addedApplicationFiles'],
           'backendByteIdenticalFiles': 607, 'schemaChanged': False, 'migrationFiles': 25, 'tables': 84,
           'engineVersion': 'literal-mapped-runtime-20261128-v17',
           'releaseManifestFix': 'Read sourceEngine from bundled ParserRuleRuntime; earlier manifest metadata incorrectly said v16 while bundled runtime was v17',
           'dailyPreview': preview, 'releaseDiffEvidence': 'docs/verification/tail-entry-release-diff-20261128.json',
           'archive': str(archive), 'sha256': build['sha256'], 'archiveBytes': build['archiveBytes'], 'files': build['files'],
           'cleanReleaseChecksPassed': 21, 'releaseValidation': archive.with_suffix('.validation.json').relative_to(root).as_posix(),
           'logs': list(logs),
           'initialFailures': [
               {'evidence': 'docs/verification/tail-entry-geometry-initial-20261128.txt', 'reason': 'Source inherited typography and category status rules omitted; derived isolated styles corrected, full 5-test suite rerun'},
               {'reason': 'Two style-generation/copy shell prefixes used the frontend cwd with root-relative paths; filesystem commands failed without mutations, corrected with absolute paths'},
               {'reason': 'Initial daily check assumed dist server; live GET proved Vite development mode, verifier now explicitly checks served compiled modules and byte-identical source CSS'},
           ],
           'limitations': ['Layout comparison is a retained HTML-template transcription plus full CSS replay, not live source runtime or whole-site pixel proof',
                           'Source nonzero settlement equivalence and whole-site equivalence remain unproven',
                           'No backend/DDL changes; MySQL, Nginx financial regression and Linux/systemd/TLS onsite not rerun for this UI module']}
write('tail-entry-summary-20261128.json', summary)
old = reports / 'web-release-summary-entry-aliases-20261128.json'
if not old.exists():
    old.write_bytes((reports / 'web-release-summary-20261128.json').read_bytes())
release = {'generatedAt': stamp, 'archive': str(archive), 'sha256': build['sha256'], 'archiveBytes': build['archiveBytes'],
           'files': build['files'], 'migrationFiles': 25, 'buildEvidence': archive.with_suffix('.build.json').relative_to(root).as_posix(),
           'validationEvidence': summary['releaseValidation'], 'implementation': summary['implementation'], 'validationChecks': 21,
           'sourceAndMigrationsCopiedByteForByte': True, 'unitPassed': 197, 'buildModules': 224,
           'actualIsolatedBetAmount': '30.00', 'ownedApiPortReleased': validation['ownedProcessStopped'], 'archiveUnchanged': validation['archiveUnchanged'],
           'previousArchive': 'releases/dafuhao-web-20261128-004003.zip',
           'changesFromPreviousArchive': '4 Vue source/style files;607 backend files byte-identical;manifest engine metadata now reads actual v17',
           'dailyPreview': preview, 'scope': 'Web source/runtime delivery; source financial equivalence and Linux/systemd/TLS remain unproven'}
write('web-release-summary-20261128.json', release)
for relative in ['README.md', 'docs/web-delivery.md', 'docs/site-inventory.md', 'docs/feature-coverage-matrix.md', 'docs/completion-audit.md', 'docs/deployment.md']:
    path = root / relative
    content = path.read_text(encoding='utf-8')
    if '[尾数连选号页]' in content.split('\n\n')[1]:
        continue
    content = content.replace('2026-11-28最新交付：[录入起始词与短复式]', '2026-11-28此前交付：[录入起始词与短复式]', 1)
    doc = 'docs/tail-entry-implementation.md' if relative == 'README.md' else './tail-entry-implementation.md'
    package = archive.relative_to(root).as_posix() if relative == 'README.md' else '../' + archive.relative_to(root).as_posix()
    paragraph = (f'2026-11-28最新交付：[尾数连选号页]({doc})补齐二至五尾连普通/拖头、彩球卡片、A/B参数和金额汇总。'
                 f'新增网页5项、8单32注80元实际保存及回读、四容器宽度{summary["geometryAndColorMeasurements"]}项几何/颜色对照0超差（数值容差0.1px）；'
                 '对照为留存模板与原CSS静态重放。原手工10/工作台13/单元197/224模块构建通过。'
                 f'最新[源码运行ZIP]({package})929文件、21项干净解压验收通过；4份前端文件变化、607份后端逐字节保持。'
                 '清单解析版本从包内读取v17，无新增DDL；日常37业务键和28单/12业务员/2反馈保持。源非零财务及全站等价仍未证明。')
    first, rest = content.split('\n', 1)
    path.write_text(first + '\n\n' + paragraph + '\n' + rest, encoding='utf-8')
audit = read('goal-requirements-audit-2026-11-27.json')
audit['generatedAt'] = stamp
for row in audit['requirements']:
    for item in [summary['contract'], summary['implementation'], 'docs/verification/tail-entry-summary-20261128.json']:
        if item not in row['evidence']:
            row['evidence'].append(item)
    note = (f' Tail entry:4frontend files/607backend files identical;5browser/8actual orders32items80CNY;'
            f'8static template+CSS replays{summary["geometryAndColorMeasurements"]}geometry/color checks0deltas;'
            '10manual/13workbench/197units/224build/21clean checks;929file archive20261128-010038. '
            '25migrations84tables/daily37keys28orders12people2feedback unchanged.Source financial/full-site equivalence unproven.')
    if '929file archive20261128-010038' not in row.get('verified', ''):
        row['verified'] = row.get('verified', '') + note
audit['overallStatus'] = 'web_reconstruction_in_progress_source_equivalence_unproven'
audit['latestLocalVerification'] = 'docs/verification/tail-entry-summary-20261128.json'
audit['latestTailEntryDelivery'] = 'docs/verification/tail-entry-summary-20261128.json'
write('goal-requirements-audit-2026-11-27.json', audit)
print(json.dumps({'archive': str(archive), 'sha256': build['sha256'], 'checks': 21, 'layoutMeasurements': summary['geometryAndColorMeasurements']}))
