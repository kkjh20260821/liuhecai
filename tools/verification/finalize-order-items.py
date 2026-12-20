"""Finalize item-dialog evidence after all targeted regressions and packaged checks pass."""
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
preview = read('order-items-preview-20261128.json')
diff = read('order-items-release-diff-20261128.json')
geometry = read('order-items-geometry-20261128.json')
deletion = read('order-items-delete-readback-20261128.json')
receipt = read('order-items-settlement-readback-20261128.json')
assert validation['passed'] and len(validation['checks']) == 21 and all(row['passed'] for row in validation['checks'])
assert validation['archiveSha256'] == build['sha256'] and preview['businessDigestPreserved'] and preview['servedCurrentSourceVerified']
assert diff['backendByteIdenticalFiles'] == 607 and len(diff['changedApplicationFiles']) == len(diff['addedApplicationFiles']) == 2
assert len(geometry['observations']) == 9 and all(not row['deltas'] for row in geometry['observations'])
assert deletion['afterFirst'] == '20.00' and deletion['lastItemRemovesOrder'] and deletion['remainingStableItem']
assert receipt['zeroHighlightedFromSavedResult'] and receipt['undoRemovesHighlight']
logs = {'order-items-browser-20261128.txt': '12 passed', 'order-items-receipt-20261128.txt': '2 passed',
        'order-items-orders-20261128.txt': '4 passed', 'order-items-settlement-20261128.txt': '4 passed',
        'order-items-order-receipt-20261128.txt': '2 passed', 'order-items-quick-20261128.txt': '28 passed',
        'order-items-unit-20261128.txt': '# pass 197', 'order-items-build-20261128.txt': '231 modules transformed'}
for name, token in logs.items():
    assert token in (reports / name).read_text(encoding='utf-8-sig'), name
archive = Path(build['archive'])
assert hashlib.sha256(archive.read_bytes()).hexdigest() == build['sha256']
clean = Path(validation['extractedRoot']).parent / 'verification'
assert '# pass 197' in (clean / 'unit.txt').read_text(encoding='utf-8')
assert '231 modules transformed' in (clean / 'build.txt').read_text(encoding='utf-8')
stamp = datetime.datetime.now(datetime.timezone.utc).isoformat()
summary = {'generatedAt': stamp, 'scope': 'Business order-item modal,source layout/readout,stable deletions and saved-reference result highlighting;backend unchanged',
    'contract': 'docs/order-items-dialog-contract.md', 'implementation': 'docs/order-items-dialog-implementation.md',
    'sourceEvidence': 'docs/evidence/order-items-dialog-static-20261128.json', 'sourceNetworkRequestsThisModule': 0, 'sourceBusinessWritesThisModule': 0,
    'baseline': 'docs/verification/order-items-before-20261128.json', 'sourceComparisonKind': geometry['kind'],
    'layoutWidths': [1440, 900, 390], 'replayViews': 9, 'geometryAndStyleMeasurements': sum(row['measurements'] for row in geometry['observations']),
    'geometryDeltas': 0, 'numericTolerancePixels': .1, 'stringComparison': 'exact', 'geometryEvidence': 'docs/verification/order-items-geometry-20261128.json',
    'browserPassed': 12, 'newActualSettlementBrowserPassed': 2, 'deletionReadback': deletion, 'settlementReadback': receipt,
    'parseErrorCase': 'Controlled ERROR list DTO and actual local whole-order delete,not a source ERROR creation receipt',
    'originalOrdersBrowserPassed': 4, 'settlementPreviewBrowserPassed': 4, 'settlementReceiptBrowserPassed': 2, 'fullQuickBrowserPassed': 28,
    'unitPassed': 197, 'buildModules': 231, 'productionChangedFiles': diff['changedApplicationFiles'] + diff['addedApplicationFiles'],
    'backendByteIdenticalFiles': 607, 'schemaChanged': False, 'migrationFiles': 25, 'tables': 84, 'engineVersion': 'literal-mapped-runtime-20261128-v17',
    'dailyPreview': preview, 'releaseDiffEvidence': 'docs/verification/order-items-release-diff-20261128.json',
    'archive': str(archive), 'sha256': build['sha256'], 'archiveBytes': build['archiveBytes'], 'files': build['files'],
    'cleanReleaseChecksPassed': 21, 'releaseValidation': archive.with_suffix('.validation.json').relative_to(root).as_posix(), 'logs': list(logs),
    'initialFailures': [{'log': 'order-items-functional-initial-20261128.txt', 'passed': 10, 'failed': 1,
        'reason': 'Delete confirmation keyboard expectation included close control;explicit cancel/confirm keyboard loop implemented,all12including geometry rerun passed'}],
    'limitations': ['Retained-template/full original CSS replay suppresses explicit local refresh/preview additions;not live source or whole-site proof',
        'Local saved-receipt zero-payout WON highlighting and settled odds are explicit local adaptations',
        'Read errors preserve previous values;source delete refetch catch-empty behavior intentionally not used',
        'Source nonzerofinancial and full-site equivalence remain unproven;Linux/systemd/TLS onsite unverified',
        'No backend or DDL changes;MySQL/Nginxfinancial not rerun for this UI module']}
write('order-items-summary-20261128.json', summary)
prior = reports / 'web-release-summary-order-insert-20261128.json'
if not prior.exists():
    prior.write_bytes((reports / 'web-release-summary-20261128.json').read_bytes())
write('web-release-summary-20261128.json', {'generatedAt': stamp, 'archive': str(archive), 'sha256': build['sha256'],
    'archiveBytes': build['archiveBytes'], 'files': build['files'], 'migrationFiles': 25,
    'buildEvidence': archive.with_suffix('.build.json').relative_to(root).as_posix(), 'validationEvidence': summary['releaseValidation'],
    'implementation': summary['implementation'], 'validationChecks': 21, 'sourceAndMigrationsCopiedByteForByte': True,
    'unitPassed': 197, 'buildModules': 231, 'rebuiltDistFilesIdentical': diff['distFiles'], 'actualIsolatedBetAmount': '30.00',
    'ownedApiPortReleased': validation['ownedProcessStopped'], 'archiveUnchanged': validation['archiveUnchanged'],
    'previousArchive': 'releases/dafuhao-web-20261128-014229.zip', 'previousSummary': prior.relative_to(root).as_posix(),
    'changesFromPreviousArchive': '4Vue sources/styles;607backend files identical;business item modal and optional nested reference layer;25migrations84tables unchanged',
    'dailyPreview': preview, 'scope': 'Web source/runtime delivery;sourcefinancial equivalence and Linux/systemd/TLS remain unproven'})
for relative in ['README.md', 'docs/web-delivery.md', 'docs/site-inventory.md', 'docs/feature-coverage-matrix.md', 'docs/completion-audit.md', 'docs/deployment.md']:
    path = root / relative
    content = path.read_text(encoding='utf-8')
    if '[业务员投注子项弹窗]' in content.split('\n\n')[1]:
        continue
    content = content.replace('2026-11-28最新交付：[订单下方插入弹窗]', '2026-11-28此前交付：[订单下方插入弹窗]', 1)
    doc = 'docs/order-items-dialog-implementation.md' if relative == 'README.md' else './order-items-dialog-implementation.md'
    package = archive.relative_to(root).as_posix() if relative == 'README.md' else '../' + archive.relative_to(root).as_posix()
    paragraph = (f'2026-11-28最新交付：[业务员投注子项弹窗]({doc})补齐原文、六列表格、彩球/生肖、解析错误和中奖标记；'
        '删除成功后读取失败保留内容，15秒读取及归属/卸载保护，嵌套确认/试算焦点与层级可用。'
        '新增网页12/真实结算2项、30→20元子项删除及最终REMOVED、470元中奖与零派奖WON/撤销回读；'
        '9种留存模板CSS重放1872项0超差（数值容差0.1px，隐藏本地刷新/试算附加按钮）。'
        '原订单4/试算4/回执2/完整快捷28/单元197/231模块构建通过。'
        f'最新[源码运行ZIP]({package})938文件、21项干净解压验收通过；4份前端文件变化、607份后端逐字节保持。'
        '无新DDL，日常37业务键和28单/12业务员/2反馈保持；源非零财务及全站等价仍未证明。')
    first, rest = content.split('\n', 1)
    path.write_text(first + '\n\n' + paragraph + '\n' + rest, encoding='utf-8')
audit = read('goal-requirements-audit-2026-11-27.json')
audit['generatedAt'] = stamp
for row in audit['requirements']:
    for item in [summary['contract'], summary['implementation'], 'docs/verification/order-items-summary-20261128.json']:
        if item not in row['evidence']:
            row['evidence'].append(item)
    note = (' Order items:12newBrowser/2actualSettlement;30to20CNYdelete,zero-payoutWONandundo;9static template+CSS replays1872checks0deltas(.1px,localactions suppressed);'
        '4orders/4preview/2receipt/28quick/197units/231build/21clean checks;4frontend files/607backend identical;938file archive20261128-020124. '
        '25migrations84tables/daily37keys28orders12people2feedback unchanged.Sourcefinancial/full-site equivalence unproven.')
    if '938file archive20261128-020124' not in row.get('verified', ''):
        row['verified'] = row.get('verified', '') + note
audit['overallStatus'] = 'web_reconstruction_in_progress_source_equivalence_unproven'
audit['latestLocalVerification'] = audit['latestVisualDelivery'] = 'docs/verification/order-items-summary-20261128.json'
audit['latestOrderItemsDelivery'] = 'docs/verification/order-items-summary-20261128.json'
write('goal-requirements-audit-2026-11-27.json', audit)
print(json.dumps({'archive': str(archive), 'sha256': build['sha256'], 'checks': 21, 'layoutMeasurements': summary['geometryAndStyleMeasurements']}))
