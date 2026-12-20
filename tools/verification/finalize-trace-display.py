"""Publish only observed trace-display results and the verified archive."""
import datetime
import hashlib
import json
from pathlib import Path

root = Path(__file__).resolve().parents[2]
verification = root / 'docs/verification'


def read(name):
    return json.loads((verification / name).read_text(encoding='utf-8'))


def write(name, value):
    (verification / name).write_text(json.dumps(value, indent=2, ensure_ascii=False) + '\n', encoding='utf-8')


build = read('web-release-build-20261128.json')
validation = read('web-release-validation-20261128.json')
preview = read('trace-display-preview-20261128.json')
diff = read('trace-display-release-diff-20261128.json')
source = read('trace-display-source-functions-20261128.json')
geometry = read('trace-display-geometry-after-20261128.json')
assert validation['passed'] and validation['archiveSha256'] == build['sha256']
assert len(validation['checks']) == 16 and all(check['passed'] for check in validation['checks'])
assert preview['businessPreserved'] and diff['backendByteIdentical'] and source['passed']
logs = {'trace-display-browser-final-20261128.txt': '3 passed', 'trace-display-quick-20261128.txt': '28 passed',
        'trace-display-order-receipt-20261128.txt': '2 passed', 'trace-display-unit-20261128.txt': '# pass 197',
        'trace-display-build-20261128.txt': '222 modules transformed'}
for name, token in logs.items():
    assert token in (verification / name).read_text(encoding='utf-8-sig'), name
metrics = []
for report in geometry['reports']:
    values = [abs(report['local'][key][prop] - report['source'][key][prop]) for key in report['local'] for prop in report['local'][key]]
    assert max(values) == 0
    metrics.append({'viewport': report['viewport'], 'checks': len(values), 'maximumDifferencePx': max(values)})
stamp = datetime.datetime.now(datetime.timezone.utc).isoformat()
archive = Path(build['archive'])
assert hashlib.sha256(archive.read_bytes()).hexdigest() == build['sha256']
relative = archive.relative_to(root).as_posix()
summary = {'generatedAt': stamp,
    'scope': 'Trace dialog display from retained compiled source component and CSS plus actual isolated trace DTOs; no source network; source nonempty runtime and financial equivalence unproven',
    'contract': 'docs/quick-trace-display-contract.md', 'implementation': 'docs/quick-trace-display-implementation.md',
    'sourceEvidence': 'docs/evidence/quick-trace-display-static-20261128.json', 'sourceNetworkRequests': 0,
    'sourceFunctionChecks': source['checks'], 'sourceTraceRecords': source['sourceRecords'], 'sourceClauses': source['sourceClauses'],
    'geometry': metrics, 'browserPassed': 3, 'fullQuickRegressionPassed': 28, 'orderReceiptRegressionPassed': 2,
    'unitPassed': 197, 'buildModules': 222,
    'productionChangedFiles': diff['changedApplicationFiles'] + diff['addedApplicationFiles'],
    'backendChanged': False, 'schemaChanged': False, 'parserChanged': False, 'migrationFiles': 25, 'tables': 84,
    'engine': 'literal-mapped-runtime-20261128-v16', 'backendByteIdenticalFiles': diff['backendFiles'],
    'dailyPreviewEvidence': 'docs/verification/trace-display-preview-20261128.json',
    'dailyBusinessPreserved': True, 'dailyKeys': preview['nonAuthKeys'], 'dailyCounts': preview['counts'],
    'releaseDiffEvidence': 'docs/verification/trace-display-release-diff-20261128.json',
    'archive': str(archive), 'sha256': build['sha256'], 'archiveBytes': build['archiveBytes'], 'files': build['files'],
    'cleanReleaseChecksPassed': 16, 'releaseValidation': archive.with_suffix('.validation.json').relative_to(root).as_posix(),
    'logs': list(logs),
    'initialFailures': [
        {'log': 'trace-display-browser-first-full-20261128.txt', 'result': '2pass1fail',
         'reason': 'Partial executable DTO was displayed as passed despite saveable=false; adapted whole-order UI gate without backend changes'},
        {'log': 'trace-display-browser-copy-wrap-20261128.txt', 'result': '2pass1fail',
         'reason': 'Honest local interpretation-search message changed mobile wrapping; concise accurate wording restored measured layout'},
        {'log': 'trace-display-quick-initial-20261128.txt', 'result': '23pass5fail',
         'reason': 'Four outdated display assertions and one genuine annotation interaction regression: hiding result removed remaining options. Assertions updated to source display; result retained across annotation changes with invalid signature. Full final28pass required.'},
    ],
    'limitations': [
        'Source child render is retained compiled code with adapted Vue/API imports; wrapper uses retained template; rule label projected equally. This is local replay, not source populated runtime.',
        'Local saveable adapts whole-order approval; internal engine/cache identity projected to short market/version label; unfinished search cause not inferred.',
        'Interpretation candidate search is not implemented; display and read-only load event tested with controlled returned DTO only.',
        'Source nonzero financial equivalence and complete whole-site equivalence remain unproven.',
        'Nginx finance suites not rerun for this frontend change; Linux/systemd/TLS onsite remain unverified.',
    ]}
write('trace-display-summary-20261128.json', summary)
release = {'archive': str(archive), 'sha256': build['sha256'], 'archiveBytes': build['archiveBytes'], 'files': build['files'],
    'migrationFiles': 25, 'generatedAt': stamp, 'buildEvidence': archive.with_suffix('.build.json').relative_to(root).as_posix(),
    'validationEvidence': summary['releaseValidation'], 'implementation': summary['implementation'], 'validationChecks': 16,
    'sourceAndMigrationsCopiedByteForByte': True, 'unitPassed': 197, 'buildModules': 222, 'rebuiltDistFilesIdentical': 88,
    'actualIsolatedBetAmount': '30.00', 'ownedApiPortReleased': validation['ownedProcessStopped'], 'archiveUnchanged': validation['archiveUnchanged'],
    'changesFromPreviousArchive': 'QuickTraceDialog plus3frontend presentation files; all605backend files byte-identical',
    'previousArchive': 'releases/dafuhao-web-20261127-234428.zip',
    'previousSummary': 'docs/verification/web-release-summary-dashboard-context-20261128.json', 'dailyPreview': preview,
    'scope': 'Clean source/runtime distribution; source equivalence and Linux/systemd/TLS remain unproven'}
write('web-release-summary-20261128.json', release)
for file in ['README.md', 'docs/web-delivery.md', 'docs/site-inventory.md', 'docs/feature-coverage-matrix.md', 'docs/completion-audit.md', 'docs/deployment.md']:
    path = root / file
    content = path.read_text(encoding='utf-8')
    if '[解析过程的选号与计价展示]' in content.split('\n\n')[1]:
        continue
    content = content.replace('2026-11-28最新交付：[数据中心异步读取与补货回执归属]', '2026-11-28此前交付：[数据中心异步读取与补货回执归属]', 1)
    doc = 'docs/quick-trace-display-implementation.md' if file == 'README.md' else './quick-trace-display-implementation.md'
    package = relative if file == 'README.md' else '../' + relative
    paragraph = (f'2026-11-28最新交付：[解析过程的选号与计价展示]({doc})对齐选号结构、计价公式、声明差额、警告及自动兼容记录；'
                 '待复核原文按整单saveable阻断，勾选附言保留其他选项。283条保留trace/315子句共1276项纯函数对照、三宽度135项几何0差值、'
                 '新增网页3/3、完整快捷28/28、订单结算回读2/2、单元197/197和222模块构建通过。'
                 f'最新[源码运行ZIP]({package})925文件、干净解压16项验收通过；只改4份前端文件，605份后端逐字节保持。'
                 '本轮几何属于源编译模板本地重放，解释候选搜索未实现；日常37业务键和28单/12业务员/2反馈保持，源非零财务及全站等价仍未证明。')
    first, rest = content.split('\n', 1)
    path.write_text(first + '\n\n' + paragraph + '\n' + rest, encoding='utf-8')
audit = read('goal-requirements-audit-2026-11-27.json')
audit['generatedAt'] = stamp
for requirement in audit['requirements']:
    for item in [summary['contract'], summary['implementation'], 'docs/verification/trace-display-summary-20261128.json']:
        if item not in requirement['evidence']:
            requirement['evidence'].append(item)
    note = (' Trace display delivery:source compiled template replay3widths135geometry0px;283retained traces315clauses1276pure checks;'
            'newBrowser3/fullQuick28/orderReceipt2/unit197/build222/cleanZIP16 passed.4frontend files;605backend bytes unchanged. '
            'Whole-order approval adapts local saveable; incomplete search cause not invented, actual candidate search still unimplemented. '
            '37daily keys/28orders/12people/2feedback unchanged. Latest925file archive20261128-000532; source nonzero finance and whole-site equivalence unproven.')
    if 'Latest925file archive20261128-000532' not in requirement.get('verified', ''):
        requirement['verified'] = requirement.get('verified', '') + note
audit['overallStatus'] = 'web_reconstruction_in_progress_source_equivalence_unproven'
audit['latestLocalVerification'] = 'docs/verification/trace-display-summary-20261128.json'
audit['latestVisualDelivery'] = 'docs/verification/trace-display-summary-20261128.json'
audit['latestTraceDisplayDelivery'] = 'docs/verification/trace-display-summary-20261128.json'
write('goal-requirements-audit-2026-11-27.json', audit)
print(json.dumps({'archive': str(archive), 'sha256': build['sha256'], 'files': build['files'], 'validationChecks': 16, 'geometryChecks': 135}))
