"""Publish delivery evidence only after independent MySQL matrix and regressions pass."""
import datetime
import hashlib
import json
from pathlib import Path
import re
import urllib.request
import zipfile

root = Path(__file__).resolve().parents[2]
reports = root / 'docs/verification'


def read(name):
    return json.loads((reports / name).read_text(encoding='utf-8-sig'))


def write(name, value):
    (reports / name).write_text(json.dumps(value, ensure_ascii=False, indent=2) + '\n', encoding='utf-8')


matrix = read('financial-matrix-nginx-20261128.json')
assert matrix['passed'] and all(row['passed'] for row in matrix['checks'])
assert matrix['appDebug'] is False
assert matrix['portsReleased'] and matrix['ownedProcessesStopped']
for suite in ['financial-matrix', 'normalized-business', 'issue-settlement']:
    value = read(suite + '-mysql-summary.json')
    assert value['success'] and value['shutdown'] and value['repeatMigrationSkips'] == 25
    assert value['remainingTriggers'] == 0 and value['tableCount'] == 84
mysql_assertions = {}
for suite, count in [('normalized-business', 24), ('issue-settlement', 16)]:
    log = (reports / (suite + '-mysql.txt')).read_text(encoding='utf-8-sig')
    match = re.search(r'PASSED (\d+)', log)
    assert match and int(match.group(1)) == count
    mysql_assertions[suite] = count
evidence = matrix['financialMatrix']
assert evidence['originalOrders'] == 140 and evidence['itemEvaluations'] == 280
assert evidence['walletUnchanged'] and len(evidence['cycles']) == 4
build = read('web-release-build-20261128.json')
validation = read('web-release-validation-20261128.json')
assert validation['passed'] and all(row['passed'] for row in validation['checks'])
assert validation['archiveSha256'] == build['sha256']
archive = Path(build['archive'])
assert hashlib.sha256(archive.read_bytes()).hexdigest() == build['sha256']
prior_archive = root / 'releases/dafuhao-web-20261128-020124.zip'
with zipfile.ZipFile(prior_archive) as before, zipfile.ZipFile(archive) as after:
    assert set(before.namelist()) == set(after.namelist())
    changed = [name.removeprefix('dafuhao-web/') for name in before.namelist() if before.read(name) != after.read(name)]
    product = [name for name in changed if name.startswith(('backend/', 'frontend/'))]
    assert product == ['backend/app/support/NormalizedBusinessRepository.php'], product
    dist_count = sum(name.startswith('dafuhao-web/frontend/dist/') for name in after.namelist())
clean = Path(validation['extractedRoot']).parent / 'verification'
assert '# pass 197' in (clean / 'unit.txt').read_text(encoding='utf-8')
assert '231 modules transformed' in (clean / 'build.txt').read_text(encoding='utf-8')
state = json.loads((root / 'backend/runtime/preview-final-20261125.json').read_text(encoding='utf-8-sig'))
business = {k: v for k, v in state.items() if k not in {'gateSessions', 'sessions', 'devices', 'clientDevices', 'authAttempts', 'identity'}}
digest = hashlib.sha256(json.dumps(business, sort_keys=True, separators=(',', ':'), ensure_ascii=False).encode()).hexdigest()
assert digest == '6e38f1af6d8ff4ecf924ada9691e154bd579efd2bf6f99aa6f1de6067efda552'
counts = {k: len(state[k]) for k in ['orders', 'salespersons', 'feedback']}
assert len(business) == 37 and counts == {'orders': 28, 'salespersons': 12, 'feedback': 2}
with urllib.request.urlopen('http://127.0.0.1:8896/health', timeout=10) as response:
    assert response.status == 200
with urllib.request.urlopen('http://127.0.0.1:5180', timeout=10) as response:
    assert response.status == 200
stamp = datetime.datetime.now(datetime.timezone.utc).isoformat()
summary = {'generatedAt': stamp, 'scope': 'Actual nginx/webman/MySQL reference settlement matrix, salesperson revision projection repair; not source financial equivalence',
    'contract': 'docs/financial-matrix-contract.md', 'implementation': 'docs/financial-matrix-implementation.md',
    'matrixEvidence': 'docs/verification/financial-matrix-nginx-20261128.json', 'matrixChecksPassed': len(matrix['checks']),
    'markets': 2, 'plays': 29, 'originalOrders': 140, 'itemEvaluations': 280,
    'cycles': [{k: v for k, v in row.items() if k != 'cases'} for row in evidence['cycles']],
    'oracle': evidence['oracle'], 'walletUnchanged': True, 'currentProfileChangedBeforeSettlement': True,
    'productionChangedFiles': product, 'archiveChangedFiles': changed, 'distByteIdenticalFiles': dist_count,
    'schemaChanged': False, 'migrationFiles': 25, 'tables': 84,
    'mysqlSuites': {suite: read(suite + '-mysql-summary.json') for suite in ['financial-matrix', 'normalized-business', 'issue-settlement']},
    'mysqlRegressionAssertions': mysql_assertions,
    'unitPassed': 197, 'buildModules': 231, 'cleanReleaseChecksPassed': len(validation['checks']),
    'dailyPreview': {'digest': digest, 'keys': len(business), 'counts': counts, 'httpHealth': True, 'businessWrites': 0},
    'archive': str(archive), 'sha256': build['sha256'], 'files': build['files'], 'archiveBytes': build['archiveBytes'],
    'sourceRequestsThisModule': 0, 'sourceBusinessWritesThisModule': 0,
    'limitations': ['Source nonzero financial and full-site equivalence unproven', 'Windows actual proxy/MySQL run does not prove Linux/systemd/TLS deployment']}
write('financial-matrix-summary-20261128.json', summary)
old_summary = reports / 'web-release-summary-order-items-20261128.json'
if not old_summary.exists():
    old_summary.write_bytes((reports / 'web-release-summary-20261128.json').read_bytes())
write('web-release-summary-20261128.json', {'generatedAt': stamp, 'archive': str(archive), 'sha256': build['sha256'],
    'archiveBytes': build['archiveBytes'], 'files': build['files'], 'migrationFiles': 25,
    'validationEvidence': archive.with_suffix('.validation.json').relative_to(root).as_posix(),
    'implementation': summary['implementation'], 'validationChecks': len(validation['checks']),
    'unitPassed': 197, 'buildModules': 231, 'rebuiltDistFilesIdentical': dist_count,
    'previousArchive': str(prior_archive), 'changesFromPreviousArchive': product,
    'mysqlMatrixEvidence': summary['matrixEvidence'], 'dailyPreview': summary['dailyPreview'],
    'scope': summary['scope']})
totals = '\n'.join('| ' + row['market'] + ' | ' + row['mode'] + ' | ' + ' | '.join(row['money'][k] for k in ['stake', 'payout', 'rebate', 'playerNet', 'allocatedShare', 'retained']) + ' |' for row in evidence['cycles'])
implementation = root / summary['implementation']
content = implementation.read_text(encoding='utf-8')
content += (f'\n## 最终验收记录\n\n真实代理/MySQL共{len(matrix["checks"])}项检查通过，140原单、280次逐注计算及4次结算/撤销闭环通过；每次结算与撤销后均重启回读。25迁移重跑全部SKIP，84表、无遗留触发器，隔离进程及端口已释放。常规关系投影和整期故障回滚MySQL专项通过。新包197项单元、231模块构建与{len(validation["checks"])}项干净解压验收通过；{dist_count}份dist文件与上一包相同。\n\n'
    '| 市场 | 策略 | 本金 | 派奖 | 返水 | 玩家净额 | 分配占成 | 保留净额 |\n|---|---|---:|---:|---:|---:|---:|---:|\n' + totals + '\n\n'
    f'运行包：`{archive.name}`；SHA256：`{build["sha256"]}`。日常37业务键、28单/12人员/2反馈摘要保持，未向日常预览写入结算。最终摘要：`docs/verification/financial-matrix-summary-20261128.json`。\n')
implementation.write_text(content, encoding='utf-8')
for relative in ['README.md', 'docs/web-delivery.md', 'docs/site-inventory.md', 'docs/feature-coverage-matrix.md', 'docs/completion-audit.md', 'docs/deployment.md']:
    path = root / relative
    content = path.read_text(encoding='utf-8').replace('2026-11-28最新交付：[业务员投注子项弹窗]', '2026-11-28此前交付：[业务员投注子项弹窗]', 1)
    doc = summary['implementation'] if relative == 'README.md' else './financial-matrix-implementation.md'
    package = archive.relative_to(root).as_posix() if relative == 'README.md' else '../' + archive.relative_to(root).as_posix()
    paragraph = (f'2026-11-28最新交付：[真实MySQL下注与结算矩阵]({doc})完成港澳29玩法140笔录单、GROSS/NET共280次逐注核对及4次结算/撤销；'
        f'Nginx→webman→MySQL共{len(matrix["checks"])}项通过，独立Decimal核对七项金额，变更当前配置后仍按原单快照结算，重启及幂等回读通过。'
        f'修复MySQL业务员新增/编辑微秒令牌投影，无新DDL。最新[源码运行ZIP]({package}){build["files"]}文件、{len(validation["checks"])}项干净解压验收、197单元及231模块构建通过；'
        '前端保持。25迁移/84表及日常37业务键、28单/12人员/2反馈保持；源非零财务与全站等价仍未证明。')
    first, rest = content.split('\n', 1)
    path.write_text(first + '\n\n' + paragraph + '\n' + rest, encoding='utf-8')
audit = read('goal-requirements-audit-2026-11-27.json')
audit['generatedAt'] = stamp
for row in audit['requirements']:
    for item in [summary['contract'], summary['implementation'], 'docs/verification/financial-matrix-summary-20261128.json']:
        if item not in row['evidence']:
            row['evidence'].append(item)
audit['overallStatus'] = 'web_reconstruction_in_progress_source_equivalence_unproven'
audit['latestLocalVerification'] = audit['latestFinancialMatrixDelivery'] = 'docs/verification/financial-matrix-summary-20261128.json'
write('goal-requirements-audit-2026-11-27.json', audit)
print(json.dumps({'archive': str(archive), 'checks': len(matrix['checks']), 'sha256': build['sha256']}))
