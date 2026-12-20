"""Finalize proven insertion dialog delivery without shrinking the whole-site objective."""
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
preview = read('order-insert-preview-20261128.json')
diff = read('order-insert-release-diff-20261128.json')
geometry = read('order-insert-geometry-20261128.json')
records = read('order-insert-real-records-20261128.json')
assert validation['passed'] and len(validation['checks']) == 21 and all(row['passed'] for row in validation['checks'])
assert validation['archiveSha256'] == build['sha256'] and preview['businessDigestPreserved'] and preview['servedCurrentSourceVerified']
assert diff['backendByteIdenticalFiles'] == 607 and len(diff['changedApplicationFiles']) == len(diff['addedApplicationFiles']) == 2
assert len(geometry['observations']) == 3 and all(not row['deltas'] for row in geometry['observations'])
assert records['groups'] == records['readBackItems'] == 2 and records['total'] == '5.75' and records['sameRequest'] and records['rowsDirectlyAfterAnchor']
assert read('order-insert-context-before-20261128.json')['dialogCount'] == 1
assert read('order-insert-context-after-20261128.json')['dialogCount'] == 0
logs = {'order-insert-functional-initial-20261128.txt': '11 passed', 'order-insert-orders-20261128.txt': '4 passed',
        'order-insert-order-receipt-20261128.txt': '2 passed', 'order-insert-unit-20261128.txt': '# pass 197',
        'order-insert-build-20261128.txt': '229 modules transformed', 'order-insert-baseline-20261128.txt': '1 passed',
        'order-insert-context-baseline-20261128.txt': '1 passed'}
for name, marker in logs.items():
    assert marker in (reports / name).read_text(encoding='utf-8-sig'), name
archive = Path(build['archive'])
assert hashlib.sha256(archive.read_bytes()).hexdigest() == build['sha256']
clean = Path(validation['extractedRoot']).parent / 'verification'
assert '# pass 197' in (clean / 'unit.txt').read_text(encoding='utf-8')
assert '229 modules transformed' in (clean / 'build.txt').read_text(encoding='utf-8')
stamp = datetime.datetime.now(datetime.timezone.utc).isoformat()
summary = {'generatedAt': stamp, 'scope': 'Vue source-shaped order insertion dialog, original submission identity and scoped request lifecycle;backend unchanged',
    'contract': 'docs/order-insert-dialog-contract.md', 'implementation': 'docs/order-insert-dialog-implementation.md',
    'sourceEvidence': 'docs/evidence/order-insert-dialog-static-20261128.json', 'sourceNetworkRequestsThisModule': 0, 'sourceBusinessWritesThisModule': 0,
    'baseline': 'docs/verification/order-insert-before-20261128.json',
    'contextBaseline': 'docs/verification/order-insert-context-before-20261128.json',
    'sourceComparisonKind': geometry['kind'], 'layoutWidths': [1440, 800, 390], 'replayViews': 3,
    'geometryAndStyleMeasurements': sum(row['measurements'] for row in geometry['observations']), 'geometryDeltas': 0,
    'numericTolerancePixels': .1, 'stringComparison': 'exact', 'geometryEvidence': 'docs/verification/order-insert-geometry-20261128.json',
    'browserPassed': 11, 'multiPlayInsertionGroups': 2, 'multiPlayInsertionAmount': '5.75',
    'sameRawAfterEditAndRestoreReusesSubmission': True, 'twentySecondTimeoutRecoveryTested': True,
    'lateResponsesAfterAccountPersonMarketIssueUnmountTested': True, 'shortViewport': '390x400',
    'actualReadbackEvidence': 'docs/verification/order-insert-real-records-20261128.json',
    'originalOrdersBrowserPassed': 4, 'settlementReceiptBrowserPassed': 2, 'unitPassed': 197, 'buildModules': 229,
    'productionChangedFiles': diff['changedApplicationFiles'] + diff['addedApplicationFiles'], 'backendByteIdenticalFiles': 607,
    'schemaChanged': False, 'migrationFiles': 25, 'tables': 84, 'engineVersion': 'literal-mapped-runtime-20261128-v17',
    'dailyPreview': preview, 'releaseDiffEvidence': 'docs/verification/order-insert-release-diff-20261128.json',
    'archive': str(archive), 'sha256': build['sha256'], 'archiveBytes': build['archiveBytes'], 'files': build['files'],
    'cleanReleaseChecksPassed': 21, 'releaseValidation': archive.with_suffix('.validation.json').relative_to(root).as_posix(),
    'logs': list(logs), 'initialFailures': [],
    'limitations': ['Retained-template HTML/full original CSS replay is not live source runtime or whole-site pixel proof',
                   'Source server insertion ordering,source nonzerofinancial equivalence and complete website equivalence remain unproven',
                   'Scope guards,expectedRevision,focus trap/restoration and short-viewport scrolling are explicit local adaptations',
                   'No backend or DDL changes;MySQL,Nginxfinancial and Linux/systemd/TLS onsite not rerun for this UI module']}
write('order-insert-summary-20261128.json', summary)
prior = reports / 'web-release-summary-direct-entry-20261128.json'
if not prior.exists():
    prior.write_bytes((reports / 'web-release-summary-20261128.json').read_bytes())
write('web-release-summary-20261128.json', {'generatedAt': stamp, 'archive': str(archive), 'sha256': build['sha256'],
    'archiveBytes': build['archiveBytes'], 'files': build['files'], 'migrationFiles': 25,
    'buildEvidence': archive.with_suffix('.build.json').relative_to(root).as_posix(), 'validationEvidence': summary['releaseValidation'],
    'implementation': summary['implementation'], 'validationChecks': 21, 'sourceAndMigrationsCopiedByteForByte': True,
    'unitPassed': 197, 'buildModules': 229, 'rebuiltDistFilesIdentical': diff['distFiles'], 'actualIsolatedBetAmount': '30.00',
    'ownedApiPortReleased': validation['ownedProcessStopped'], 'archiveUnchanged': validation['archiveUnchanged'],
    'previousArchive': 'releases/dafuhao-web-20261128-012859.zip', 'previousSummary': prior.relative_to(root).as_posix(),
    'changesFromPreviousArchive': '4Vue sources/styles;607backend files byte-identical;source-shaped insertion modal and request lifecycle;25migrations84tables unchanged',
    'dailyPreview': preview, 'scope': 'Web source/runtime delivery;sourcefinancial equivalence and Linux/systemd/TLS remain unproven'})
for relative in ['README.md', 'docs/web-delivery.md', 'docs/site-inventory.md', 'docs/feature-coverage-matrix.md', 'docs/completion-audit.md', 'docs/deployment.md']:
    path = root / relative
    content = path.read_text(encoding='utf-8')
    if '[订单下方插入弹窗]' in content.split('\n\n')[1]:
        continue
    content = content.replace('2026-11-28最新交付：[平码、平特尾与平特肖金额页]', '2026-11-28此前交付：[平码、平特尾与平特肖金额页]', 1)
    doc = 'docs/order-insert-dialog-implementation.md' if relative == 'README.md' else './order-insert-dialog-implementation.md'
    package = archive.relative_to(root).as_posix() if relative == 'README.md' else '../' + archive.relative_to(root).as_posix()
    paragraph = (f'2026-11-28最新交付：[订单下方插入弹窗]({doc})对齐720px编辑器、原文引用和初始焦点，修复彩种切换保留旧弹窗；'
        '账号/人员/市场/期次及卸载取消等待、忽略迟到回执，已保存插入仍可回读。相同提交原文改后还原仍复用原请求。'
        '新增网页11项、实际多玩法5.75元插入/逐注回读与超时恢复，三宽度270项留存模板CSS重放0超差（数值容差0.1px）；'
        '原订单4/结算回读2/单元197/229模块构建通过。'
        f'最新[源码运行ZIP]({package})936文件、21项干净解压验收通过；4份前端文件变化、607份后端逐字节保持。'
        '无新DDL，日常37业务键和28单/12业务员/2反馈保持；源非零财务及全站等价仍未证明。')
    first, rest = content.split('\n', 1)
    path.write_text(first + '\n\n' + paragraph + '\n' + rest, encoding='utf-8')
audit = read('goal-requirements-audit-2026-11-27.json')
audit['generatedAt'] = stamp
for row in audit['requirements']:
    for item in [summary['contract'], summary['implementation'], 'docs/verification/order-insert-summary-20261128.json']:
        if item not in row['evidence']:
            row['evidence'].append(item)
    note = (' Order insert dialog:11newBrowser/actual2groups5.75CNY+timeoutandlate-response receipt checks;3static template+CSS replays270geometry/style checks0deltas(.1px);'
            '4orders/2settlementReceipt/197units/229build/21clean checks;4frontend files/607backend files unchanged;936file archive20261128-014229. '
            'Source-shaped modal;scope/unmount guards explicit local adaptation;25migrations84tables/daily37keys28orders12people2feedback unchanged.Sourcefinancial/full-site equivalence unproven.')
    if '936file archive20261128-014229' not in row.get('verified', ''):
        row['verified'] = row.get('verified', '') + note
audit['overallStatus'] = 'web_reconstruction_in_progress_source_equivalence_unproven'
audit['latestLocalVerification'] = 'docs/verification/order-insert-summary-20261128.json'
audit['latestVisualDelivery'] = 'docs/verification/order-insert-summary-20261128.json'
audit['latestOrderInsertDelivery'] = 'docs/verification/order-insert-summary-20261128.json'
write('goal-requirements-audit-2026-11-27.json', audit)
print(json.dumps({'archive': str(archive), 'sha256': build['sha256'], 'checks': 21, 'layoutMeasurements': summary['geometryAndStyleMeasurements']}))
