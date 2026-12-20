"""Record observed module results and refresh delivery entry points."""
import datetime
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
preview = read('dashboard-context-preview-20261128.json')
diff = read('dashboard-context-release-diff-20261128.json')
assert validation['passed'] and validation['archiveSha256'] == build['sha256']
assert len(validation['checks']) == 16 and all(check['passed'] for check in validation['checks'])
assert preview['businessPreserved'] and diff['backendByteIdentical']
assert diff['changedApplicationFiles'] == ['frontend/src/views/DashboardView.vue']
logs = {
    'dashboard-context-browser-20261128.txt': '7 passed',
    'dashboard-context-dashboard-20261128.txt': '11 passed',
    'dashboard-context-settlement-20261128.txt': '3 passed',
    'dashboard-context-window-20261128.txt': '1 passed',
    'dashboard-context-unit-20261128.txt': '# pass 197',
    'dashboard-context-build-20261128.txt': '220 modules transformed',
}
for name, token in logs.items():
    assert token in (verification / name).read_text(encoding='utf-8-sig'), name
stamp = datetime.datetime.now(datetime.timezone.utc).isoformat()
archive = Path(build['archive'])
archive_relative = archive.relative_to(root).as_posix()
summary = {
    'generatedAt': stamp,
    'scope': 'Dashboard async scope guards; retained source read lifecycle plus isolated local UI identity and actual saved operation tests; not source financial equivalence',
    'contract': 'docs/data-center-context-contract.md',
    'implementation': 'docs/data-center-context-implementation.md',
    'sourceEvidence': 'docs/evidence/data-center-context-static-20261128.json',
    'sourceNetworkRequests': 0,
    'baselineSnapshot': read('dashboard-context-snapshot-before-20261128.json'),
    'fixedSnapshot': read('dashboard-context-snapshot-after-20261128.json'),
    'baselineSubmission': read('dashboard-context-submission-before-20261128.json'),
    'fixedSubmission': read('dashboard-context-submission-after-20261128.json'),
    'browserPassed': 7, 'dashboardRegressionPassed': 11,
    'persistedSettlementRegressionPassed': 3, 'realWindowRegressionPassed': 1,
    'unitPassed': 197, 'buildModules': 220,
    'productionChangedFiles': ['frontend/src/views/DashboardView.vue'],
    'backendChanged': False, 'schemaChanged': False, 'parserChanged': False,
    'migrationFiles': 25, 'tables': 84, 'engine': 'literal-mapped-runtime-20261128-v16',
    'dailyPreviewEvidence': 'docs/verification/dashboard-context-preview-20261128.json',
    'dailyBusinessPreserved': True, 'dailyKeys': preview['nonAuthKeys'], 'dailyCounts': preview['counts'],
    'releaseDiffEvidence': 'docs/verification/dashboard-context-release-diff-20261128.json',
    'comparedApplicationFiles': diff['comparedApplicationFiles'], 'byteIdenticalBackendFiles': diff['backendFiles'],
    'archive': str(archive), 'sha256': build['sha256'], 'archiveBytes': build['archiveBytes'], 'files': build['files'],
    'cleanReleaseChecksPassed': 16,
    'releaseValidation': archive.with_suffix('.validation.json').relative_to(root).as_posix(),
    'logs': list(logs),
    'initialFailureRecords': ['dashboard-context-browser-first-full-20261128.txt', 'dashboard-context-dashboard-initial-20261128.txt'],
    'initialFailures': [
        'New test fixture had already saved replenishment and reduced holdings; funded isolated unique-number wagers, then all7 passed; no product change',
        'Original dashboard regression10pass1fail waited for response now canceled; assert exact requestfailed instead, then full11 passed; initial log reconstructed from captured exec output after failed copy',
    ],
    'limitations': [
        'UI identity conversion tests retain the same server cookie; actual distinct-account isolation is covered separately by existing persisted settlement regression',
        'Source account-switch, successful replenishment and nonzero financial equivalence remain unproven',
        'A sent POST may persist; stale receipt suppression does not roll back saved operations',
        'Linux/systemd/TLS not validated; Nginx and broader finance suites not rerun for this Vue-only change',
    ],
}
write('dashboard-context-summary-20261128.json', summary)
release = {
    'archive': str(archive), 'sha256': build['sha256'], 'archiveBytes': build['archiveBytes'],
    'files': build['files'], 'migrationFiles': 25, 'generatedAt': stamp,
    'buildEvidence': archive.with_suffix('.build.json').relative_to(root).as_posix(),
    'validationEvidence': summary['releaseValidation'], 'implementation': summary['implementation'],
    'validationChecks': 16, 'sourceAndMigrationsCopiedByteForByte': True,
    'unitPassed': 197, 'buildModules': 220, 'rebuiltDistFilesIdentical': 88,
    'actualIsolatedBetAmount': '30.00', 'ownedApiPortReleased': validation['ownedProcessStopped'],
    'archiveUnchanged': validation['archiveUnchanged'],
    'changesFromPreviousArchive': 'DashboardView read and saved replenishment response scope isolation only; all605 backend files byte-identical',
    'previousArchive': 'releases/dafuhao-web-20261127-232835.zip',
    'previousSummary': 'docs/verification/web-release-summary-data-sources-20261128.json',
    'dailyPreview': preview,
    'scope': 'Clean source/runtime distribution; source equivalence and Linux/systemd/TLS remain unproven',
}
write('web-release-summary-20261128.json', release)
for relative in ['README.md', 'docs/web-delivery.md', 'docs/site-inventory.md',
                 'docs/feature-coverage-matrix.md', 'docs/completion-audit.md', 'docs/deployment.md']:
    path = root / relative
    content = path.read_text(encoding='utf-8')
    if '[数据中心异步读取与补货回执归属]' in content.split('\n\n')[1]:
        continue
    content = content.replace('2026-11-28最新交付：[数据中心投注来源弹窗]', '2026-11-28此前交付：[数据中心投注来源弹窗]', 1)
    doc_link = 'docs/data-center-context-implementation.md' if relative == 'README.md' else './data-center-context-implementation.md'
    zip_link = archive_relative if relative == 'README.md' else '../' + archive_relative
    paragraph = (
        f'2026-11-28最新交付：[数据中心异步读取与补货回执归属]({doc_link})已补齐账号/彩种/期次/玩法/人员与代次保护、15秒读取超时/取消；'
        '切换后旧快照和已保存补货的迟到回执不能影响新页面，同范围重试复用原请求，已保存操作仍可回读。'
        '新增网页7/7、原数据中心11/11、实际结算/撤销及账户隔离3/3、真实窗口1/1、单元197/197和220模块构建通过。'
        f'最新[源码运行ZIP]({zip_link})922文件，干净解压16项验收通过；770份应用源文件中仅DashboardView.vue变化，605份后端文件逐字节保持。'
        '日常37业务键及28单/12业务员/2反馈保持，源非零账本与全站等价仍未证明。'
    )
    first, rest = content.split('\n', 1)
    path.write_text(first + '\n\n' + paragraph + '\n' + rest, encoding='utf-8')
audit_path = verification / 'goal-requirements-audit-2026-11-27.json'
audit = json.loads(audit_path.read_text(encoding='utf-8'))
audit['generatedAt'] = stamp
for requirement in audit['requirements']:
    for evidence in [summary['contract'], summary['implementation'], 'docs/verification/dashboard-context-summary-20261128.json']:
        if evidence not in requirement['evidence']:
            requirement['evidence'].append(evidence)
    sentence = (' Dashboard context isolation:before old snapshot date accepted/old saved success shown;after immediate0rows/new date retained/old success0. '
                'Browser7/dashboard11/realSettlement3/realWindow1/unit197/build220/cleanZIP16 passed. '
                'OnlyDashboardView changed across770app files;605backend files byte-identical. '
                'UI identity conversion is not real account switch; separate actual-account regression retained. '
                '37daily keys and28/12/2 unchanged; source nonzero finance and full equivalence remain unproven. Latest922file archive234428.')
    if 'Latest922file archive234428.' not in requirement.get('verified', ''):
        requirement['verified'] = requirement.get('verified', '') + sentence
audit['overallStatus'] = 'web_reconstruction_in_progress_source_equivalence_unproven'
audit['latestLocalVerification'] = 'docs/verification/dashboard-context-summary-20261128.json'
audit['latestDashboardContextDelivery'] = 'docs/verification/dashboard-context-summary-20261128.json'
audit_path.write_text(json.dumps(audit, indent=2, ensure_ascii=False) + '\n', encoding='utf-8')
print(json.dumps({'archive': str(archive), 'sha256': build['sha256'], 'checks': 16, 'docsUpdated': 6}))
