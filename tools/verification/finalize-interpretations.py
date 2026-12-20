"""Record verified source-observed candidates, regressions and distributable."""
import datetime
import hashlib
import json
from pathlib import Path
import re

root = Path(__file__).resolve().parents[2]
reports = root / 'docs/verification'


def read(name):
    return json.loads((reports / name).read_text(encoding='utf-8'))


def write(name, value):
    (reports / name).write_text(json.dumps(value, indent=2, ensure_ascii=False) + '\n', encoding='utf-8')


build = read('web-release-build-20261128.json')
validation = read('web-release-validation-20261128.json')
mysql = read('interpretations-mysql-summary.json')
preview = read('interpretations-preview-20261128.json')
diff = read('interpretations-release-diff-20261128.json')
regression = read('interpretations-service-regression-20261128.json')
assert validation['passed'] and validation['archiveSha256'] == build['sha256']
assert len(validation['checks']) == 18 and all(row['passed'] for row in validation['checks'])
assert mysql['success'] and mysql['shutdown'] and mysql['tableCount'] == 84 and mysql['remainingTriggers'] == 0
assert all(row['exitCode'] == 0 for row in regression)
assert preview['businessDigestPreserved'] and diff['frontendByteIdentical'] and not diff['parserEngineChanged']
logs = {'interpretations-service-20261128.txt': 'PASSED 66', 'interpretations-browser-20261128.txt': '2 passed',
        'interpretations-quick-20261128.txt': '28 passed', 'interpretations-settlement-review-20261128.txt': '1 passed',
        'interpretations-mysql.txt': 'PASSED 13'}
for name, token in logs.items():
    assert token in (reports / name).read_text(encoding='utf-8-sig'), name
baseline = read('interpretation-baseline-20261128.json')
assert len(baseline) == 22 and all(not row.get('interpretations') for row in baseline)
evidence = []
total = nonempty = 0
for name in ['quick-interpretations-live-20261128.json', 'quick-interpretation-edits-live-20261128.json']:
    path = root / 'docs/evidence' / name
    data = json.loads(path.read_text(encoding='utf-8'))
    assert all(row['status'] == 200 and str(row['result']['code']) == '0' for row in data['observations'])
    total += len(data['observations'])
    nonempty += sum(bool(row['result']['data']['parseResult']['interpretations']) for row in data['observations'])
    evidence.append({'path': path.relative_to(root).as_posix(), 'sha256': hashlib.sha256(path.read_bytes()).hexdigest(),
                     'observations': len(data['observations'])})
assert total == 22 and nonempty == 7
archive = Path(build['archive'])
assert hashlib.sha256(archive.read_bytes()).hexdigest() == build['sha256']
clean_logs = Path(validation['extractedRoot']).parent / 'verification'
assert '# pass 197' in (clean_logs / 'unit.txt').read_text(encoding='utf-8')
assert '222 modules transformed' in (clean_logs / 'build.txt').read_text(encoding='utf-8')
stamp = datetime.datetime.now(datetime.timezone.utc).isoformat()
summary = {'generatedAt': stamp, 'scope': 'Source-observed bounded single-character deletion suggestions; not complete source interpretation search, direct typo aliases or financial equivalence',
    'contract': 'docs/quick-interpretation-search-contract.md', 'implementation': 'docs/quick-interpretation-search-implementation.md',
    'sourceEvidence': evidence, 'sourceReadOnlyObservations': total, 'sourceNonemptyCandidateCases': nonempty,
    'sourceTaskOrderConfigurationWrites': 0, 'sourceObservationSessionsLoggedOut': True,
    'baselineCandidateCases': 0, 'baselineEvidence': 'docs/verification/interpretation-baseline-20261128.json',
    'servicePassed': 66, 'mysqlPassed': 13, 'newBrowserPassed': 2, 'fullQuickBrowserPassed': 28, 'settlementReviewBrowserPassed': 1,
    'serviceRegression': regression, 'unitPassed': 197, 'buildModules': 222,
    'productionChangedFiles': diff['changedApplicationFiles'] + diff['addedApplicationFiles'],
    'frontendSourceAndDistByteIdenticalFiles': diff['frontendSourceAndDistFiles'],
    'schemaChanged': False, 'migrationFiles': 25, 'tables': 84,
    'parserEngineChanged': False, 'engineVersion': preview['engineVersion'], 'traceVersion': 'local-trace-20261128-v19',
    'candidateLimits': {'characters': 2000, 'positions': 128, 'attempts': 64, 'results': 8},
    'completeSourceSearch': False, 'candidateNeverAuthorizesOriginal': True,
    'dailyPreviewEvidence': 'docs/verification/interpretations-preview-20261128.json',
    'dailyBusinessPreserved': True, 'dailyKeys': preview['nonAuthKeys'], 'dailyCounts': preview['counts'],
    'releaseDiffEvidence': 'docs/verification/interpretations-release-diff-20261128.json',
    'archive': str(archive), 'sha256': build['sha256'], 'archiveBytes': build['archiveBytes'], 'files': build['files'],
    'cleanReleaseChecksPassed': 18, 'releaseValidation': archive.with_suffix('.validation.json').relative_to(root).as_posix(),
    'logs': list(logs),
    'initialFailures': [
        {'logs': ['interpretations-service-initial-20261128.txt', 'interpretations-service-second-20261128.txt'],
         'reason': 'Test used enabled instead of allowed and wrong reference calculator arguments/money field; fixture corrected, product unchanged'},
        {'log': 'interpretations-mysql-initial.txt',
         'reason': 'PHP strict in-memory80.0 vs JSON80 receipt comparison; use canonical digest as existing SQL tests do, product unchanged'},
        {'log': 'interpretations-browser-initial-20261128.txt',
         'reason': 'Test guessed nonexistent retry label; actual same-save button retained, then2pass'},
    ],
    'limitations': ['Finite local supported play/pool vocabulary and one deletion; no arbitrary source vocabulary, substitutions or multi-edit combination search',
                   'Source direct recognition of 复是/复始/复/特吗 remains a separate local gap',
                   'Original base-status/token equivalence not claimed for all22 observations; candidate projections are compared',
                   'Source nonzero financial equivalence and full-site equivalence remain unproven',
                   'Nginx finances not rerun for this backend trace change; Linux/systemd/TLS onsite unverified']}
write('interpretations-summary-20261128.json', summary)
release = {'archive': str(archive), 'sha256': build['sha256'], 'archiveBytes': build['archiveBytes'], 'files': build['files'],
    'migrationFiles': 25, 'generatedAt': stamp, 'buildEvidence': archive.with_suffix('.build.json').relative_to(root).as_posix(),
    'validationEvidence': summary['releaseValidation'], 'implementation': summary['implementation'], 'validationChecks': 18,
    'sourceAndMigrationsCopiedByteForByte': True, 'unitPassed': 197, 'buildModules': 222, 'rebuiltDistFilesIdentical': 88,
    'actualIsolatedBetAmount': '30.00', 'ownedApiPortReleased': validation['ownedProcessStopped'], 'archiveUnchanged': validation['archiveUnchanged'],
    'changesFromPreviousArchive': 'QuickTraceService v19 plus QuickInterpretationSearch; frontend/source/dist byte-identical; parser enginev16 and migrations unchanged',
    'previousArchive': 'releases/dafuhao-web-20261128-000532.zip',
    'previousSummary': 'docs/verification/web-release-summary-trace-display-20261128.json', 'dailyPreview': preview,
    'scope': 'Clean source/runtime distribution; source equivalence and Linux/systemd/TLS remain unproven'}
write('web-release-summary-20261128.json', release)
archive_relative = archive.relative_to(root).as_posix()
for relative in ['README.md', 'docs/web-delivery.md', 'docs/site-inventory.md', 'docs/feature-coverage-matrix.md', 'docs/completion-audit.md', 'docs/deployment.md']:
    path = root / relative
    content = path.read_text(encoding='utf-8')
    if '[真实解释候选与明确修正]' in content.split('\n\n')[1]:
        continue
    content = content.replace('2026-11-28最新交付：[解析过程的选号与计价展示]', '2026-11-28此前交付：[解析过程的选号与计价展示]', 1)
    doc = 'docs/quick-interpretation-search-implementation.md' if relative == 'README.md' else './quick-interpretation-search-implementation.md'
    package = archive_relative if relative == 'README.md' else '../' + archive_relative
    paragraph = (f'2026-11-28最新交付：[真实解释候选与明确修正]({doc})接通已验证词上的有界单字删除；'
                 '坏词仍不可保存，候选须载入并重新核对整单。22条新源只读回执（7条非空候选）投影、服务66、独立MySQL13、'
                 '新网页2/2、完整快捷28/28、结算复核1/1、11项服务套件及干净包197单元/222模块构建通过。'
                 f'最新[源码运行ZIP]({package})926文件、18项验收通过；仅新增/修改2份后端文件，256份前端源码及dist逐字节保持。'
                 'trace v19、下注engine v16及25迁移/84表保持；日常37业务键和28单/12业务员/2反馈保持。'
                 '完整词库/多编辑搜索、部分源直接错字别名及非零财务等价仍未证明。')
    first, rest = content.split('\n', 1)
    path.write_text(first + '\n\n' + paragraph + '\n' + rest, encoding='utf-8')
audit = read('goal-requirements-audit-2026-11-27.json')
audit['generatedAt'] = stamp
for requirement in audit['requirements']:
    for evidence in [summary['contract'], summary['implementation'], 'docs/verification/interpretations-summary-20261128.json']:
        if evidence not in requirement['evidence']:
            requirement['evidence'].append(evidence)
    note = (' Actual candidate search:22new read-only source observations7nonempty; bounded single-character deletion supported play/pool vocabulary; '
            'candidate correction spans/selections/counts/money compared.66service/13MySQL/newBrowser2/fullQuick28/reviewBrowser1/11serviceSuites/'
            'packaged197units222build18checks passed.Only2backend source files;256frontend source/dist files unchanged. '
            'Tracev19/enginev16/25migrations84tables.37daily keys/28orders/12people/2feedback unchanged. '
            'Latest926file archive20261128-002348. Complete vocabulary/multiedit search, source direct typo aliases and source nonzero finance remain unproven.')
    if 'Latest926file archive20261128-002348' not in requirement.get('verified', ''):
        requirement['verified'] = requirement.get('verified', '') + note
audit['overallStatus'] = 'web_reconstruction_in_progress_source_equivalence_unproven'
audit['latestLocalVerification'] = 'docs/verification/interpretations-summary-20261128.json'
audit['latestInterpretationDelivery'] = 'docs/verification/interpretations-summary-20261128.json'
write('goal-requirements-audit-2026-11-27.json', audit)
print(json.dumps({'archive': str(archive), 'sha256': build['sha256'], 'sourceObservations': total, 'checks': 18}))
