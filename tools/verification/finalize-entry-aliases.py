"""Record observed entry-syntax delivery; keep full source-equivalence goal open."""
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
mysql = read('entry-aliases-mysql-summary.json')
preview = read('entry-aliases-preview-20261128.json')
diff = read('entry-aliases-release-diff-20261128.json')
regression = read('entry-aliases-service-regression-20261128.json')
assert validation['passed'] and validation['archiveSha256'] == build['sha256']
assert len(validation['checks']) == 20 and all(row['passed'] for row in validation['checks'])
assert mysql['success'] and mysql['shutdown'] and mysql['tableCount'] == 84 and mysql['remainingTriggers'] == 0
assert all(row['exitCode'] == 0 for row in regression)
assert preview['businessDigestPreserved'] and diff['frontendByteIdentical']
logs = {'entry-aliases-service-20261128.txt': 'PASSED 109', 'entry-aliases-browser-initial-20261128.txt': '2 passed',
        'entry-aliases-quick-20261128.txt': '28 passed', 'entry-aliases-settlement-review-20261128.txt': '1 passed',
        'entry-aliases-mysql.txt': 'PASSED 13', 'entry-aliases-interpretations-regression-20261128.txt': 'PASSED 66'}
for name, token in logs.items():
    assert token in (reports / name).read_text(encoding='utf-8-sig'), name
baseline = read('entry-aliases-before-20261128.json')
assert len(baseline) == 30
source = []
for name in ['quick-entry-aliases-live-20261128.json', 'quick-entry-alias-boundaries-live-20261128.json']:
    path = root / 'docs/evidence' / name
    data = json.loads(path.read_text(encoding='utf-8'))
    assert all(row['status'] == 200 and str(row['result']['code']) == '0' for row in data['observations'])
    source.append({'path': path.relative_to(root).as_posix(), 'sha256': hashlib.sha256(path.read_bytes()).hexdigest(), 'observations': len(data['observations'])})
assert sum(row['observations'] for row in source) == 30
archive = Path(build['archive'])
assert hashlib.sha256(archive.read_bytes()).hexdigest() == build['sha256']
clean_logs = Path(validation['extractedRoot']).parent / 'verification'
assert '# pass 197' in (clean_logs / 'unit.txt').read_text(encoding='utf-8')
assert '222 modules transformed' in (clean_logs / 'build.txt').read_text(encoding='utf-8')
stamp = datetime.datetime.now(datetime.timezone.utc).isoformat()
summary = {'generatedAt': stamp,
    'scope': 'Source-observed conditional normalization, single-character compound marker and lexical entry action; not arbitrary aliases or all partial-source diagnostics',
    'contract': 'docs/quick-entry-aliases-contract.md', 'implementation': 'docs/quick-entry-aliases-implementation.md',
    'sourceEvidence': source, 'newSourceReadOnlyObservations': 30, 'earlierGapObservations': 4,
    'sourceProjectionCases': 21, 'explicitPartialDiagnosticOrPreviewDivergences': 9,
    'sourceTaskOrderConfigurationWrites': 0, 'sourceObservationSessionsLoggedOut': True,
    'baselineEvidence': 'docs/verification/entry-aliases-before-20261128.json',
    'baselineSaveableCases': sum(bool(row.get('saveable')) for row in baseline),
    'servicePassed': 109, 'mysqlPassed': 13, 'newBrowserPassed': 2, 'fullQuickBrowserPassed': 28, 'settlementReviewBrowserPassed': 1,
    'interpretationRegressionPassed': 66, 'serviceRegression': regression, 'unitPassed': 197, 'buildModules': 222,
    'productionChangedFiles': diff['changedApplicationFiles'] + diff['addedApplicationFiles'],
    'frontendSourceAndDistByteIdenticalFiles': diff['frontendSourceAndDistFiles'],
    'schemaChanged': False, 'migrationFiles': 25, 'tables': 84,
    'engineVersion': 'literal-mapped-runtime-20261128-v17', 'previewVersion': 'observed-preview-20261128-v19', 'traceVersion': 'local-trace-20261128-v20',
    'oldEngineQueuedPreviewsRequireRevalidation': True, 'existingOrdersRepriced': False,
    'dailyPreviewEvidence': 'docs/verification/entry-aliases-preview-20261128.json',
    'dailyBusinessPreserved': True, 'dailyKeys': preview['nonAuthKeys'], 'dailyCounts': preview['counts'],
    'releaseDiffEvidence': 'docs/verification/entry-aliases-release-diff-20261128.json',
    'archive': str(archive), 'sha256': build['sha256'], 'archiveBytes': build['archiveBytes'], 'files': build['files'],
    'cleanReleaseChecksPassed': 20, 'releaseValidation': archive.with_suffix('.validation.json').relative_to(root).as_posix(),
    'logs': list(logs),
    'initialFailures': [
        {'log': 'entry-aliases-service-initial-20261128.txt', 'reason': 'One source preview accepted partial unspaced 复始; explicitly retain local strict rejection and classify diagnostic divergence instead of authorizing partial writes'},
        {'log': 'entry-aliases-mysql-initial.txt', 'reason': 'Cross-play edit retains deleted old-source audit items; scope SQL assertion to active-order items, product unchanged'},
    ],
    'limitations': ['30 new source samples do not prove the complete language vocabulary;9 source partial diagnostic/preview paths explicitly differ',
                   'Whole token stream and aggregate sourceSpan equivalence not claimed; tested selectors and normalization source ranges are preserved',
                   'Source nonzero financial equivalence, complete interpretation search and whole-site equivalence remain unproven',
                   'Nginx finances not rerun for this parser change; Linux/systemd/TLS onsite unverified']}
write('entry-aliases-summary-20261128.json', summary)
release = {'archive': str(archive), 'sha256': build['sha256'], 'archiveBytes': build['archiveBytes'], 'files': build['files'],
    'migrationFiles': 25, 'generatedAt': stamp, 'buildEvidence': archive.with_suffix('.build.json').relative_to(root).as_posix(),
    'validationEvidence': summary['releaseValidation'], 'implementation': summary['implementation'], 'validationChecks': 20,
    'sourceAndMigrationsCopiedByteForByte': True, 'unitPassed': 197, 'buildModules': 222, 'rebuiltDistFilesIdentical': 88,
    'actualIsolatedBetAmount': '30.00', 'ownedApiPortReleased': validation['ownedProcessStopped'], 'archiveUnchanged': validation['archiveUnchanged'],
    'changesFromPreviousArchive': 'QuickEntrySyntax plus4backend files; frontend/source/dist byte-identical; enginev17, 25migrations unchanged',
    'previousArchive': 'releases/dafuhao-web-20261128-002348.zip',
    'previousSummary': 'docs/verification/web-release-summary-interpretations-20261128.json', 'dailyPreview': preview,
    'scope': 'Clean source/runtime distribution; source equivalence and Linux/systemd/TLS remain unproven'}
write('web-release-summary-20261128.json', release)
archive_relative = archive.relative_to(root).as_posix()
for relative in ['README.md', 'docs/web-delivery.md', 'docs/site-inventory.md', 'docs/feature-coverage-matrix.md', 'docs/completion-audit.md', 'docs/deployment.md']:
    path = root / relative
    content = path.read_text(encoding='utf-8')
    if '[录入起始词与短复式]' in content.split('\n\n')[1]:
        continue
    content = content.replace('2026-11-28最新交付：[真实解释候选与明确修正]', '2026-11-28此前交付：[真实解释候选与明确修正]', 1)
    doc = 'docs/quick-entry-aliases-implementation.md' if relative == 'README.md' else './quick-entry-aliases-implementation.md'
    package = archive_relative if relative == 'README.md' else '../' + archive_relative
    paragraph = (f'2026-11-28最新交付：[录入起始词与短复式]({doc})接通有条件“特吗/复始”规范、单字“复”和起始“是”，原文/金额块/UTF-16位置保留；'
                 '中途声明和未知片段不自动入账。30条新源只读回执21范围内对照、9部分诊断/preview差异单列；原4条直接识别缺口关闭。'
                 '服务109/MySQL13/新网页2/完整快捷28/结算复核1/解释回归66/11服务套件通过，包内197单元/222模块构建。'
                 f'最新[源码运行ZIP]({package})927文件、20项验收通过；5份后端源文件变化，256份前端源码/dist保持。'
                 'engine v17/preview v19/trace v20，无新DDL；日常37业务键和28单/12业务员/2反馈保持。全部词库、部分诊断及源非零财务等价仍未证明。')
    first, rest = content.split('\n', 1)
    path.write_text(first + '\n\n' + paragraph + '\n' + rest, encoding='utf-8')
audit = read('goal-requirements-audit-2026-11-27.json')
audit['generatedAt'] = stamp
for requirement in audit['requirements']:
    for item in [summary['contract'], summary['implementation'], 'docs/verification/entry-aliases-summary-20261128.json']:
        if item not in requirement['evidence']:
            requirement['evidence'].append(item)
    note = (' Entry syntax:30new source read-only samples21projection cases9explicit partial-diagnostic/preview differences;'
            '4earlier direct-recognition samples closed.Conditional 特吗/复始, short复, lexical是;source selectors/normalization UTF16 retained. '
            '109service/13MySQL/newBrowser2/fullQuick28/reviewBrowser1/interpretation66/11serviceSuites/packaged197units222build20checks passed. '
            '5backend sources;256frontend source/dist files unchanged.Enginev17/previewv19/tracev20;25migrations84tables. '
            '37daily keys/28orders/12people/2feedback unchanged.Latest927file archive20261128-004003. '
            'All-language/token/partial diagnostic and source nonzero-financial equivalence unproven.')
    if 'Latest927file archive20261128-004003' not in requirement.get('verified', ''):
        requirement['verified'] = requirement.get('verified', '') + note
audit['overallStatus'] = 'web_reconstruction_in_progress_source_equivalence_unproven'
audit['latestLocalVerification'] = 'docs/verification/entry-aliases-summary-20261128.json'
audit['latestParserDelivery'] = 'docs/verification/entry-aliases-summary-20261128.json'
audit['latestEntrySyntaxDelivery'] = 'docs/verification/entry-aliases-summary-20261128.json'
write('goal-requirements-audit-2026-11-27.json', audit)
print(json.dumps({'archive': str(archive), 'sha256': build['sha256'], 'sourceObservations': 30, 'checks': 20}))
