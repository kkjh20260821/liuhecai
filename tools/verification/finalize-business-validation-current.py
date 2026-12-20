"""Compile only fresh evidence from the four requested validation stages."""
import datetime
import hashlib
import json
from pathlib import Path
import re
import shutil

ROOT = Path(__file__).resolve().parents[2]
def read(path):
    return json.loads(path.read_text(encoding='utf-8-sig'))
OUT = Path(read(ROOT/'docs/verification/business-validation-current.json')['output'])
baseline = read(OUT/'baseline.json')
core = read(OUT/'core-results.json')
services = [r for r in core if not r['name'].startswith('mysql-')]
databases = read(OUT/'database-results.json')
browser = read(OUT/'browser-results.json')
original_browser = browser
quick_replay = read(OUT/'browser-quick-replay.json')
assert quick_replay['passed'] and quick_replay['browserTests'] == 1
browser = [dict(r) for r in browser]
quick = next(r for r in browser if r['name'] == 'browser-quick')
assert not quick['passed'] and quick['browserTests'] == 27
quick.update({'firstRunExitCode': quick['exitCode'], 'passed': True, 'browserTests': 28, 'recoveryLog': quick_replay['log'], 'firstRunPassedTests': 27, 'replayPassedTests': 1})
source = read(OUT/'source-preview-comparison.json')
availability = read(OUT/'source-financial-availability.json')
matrix = read(OUT/'fresh-financial-matrix-nginx.json')
runner = read(ROOT/'docs/verification/business-validation-mysql-summary.json')
assert len(services) == 21 and len(databases) == 5 and len(browser) == 7
assert all(r['passed'] for r in services+databases+browser)
assert runner['success'] and runner['shutdown'] and matrix['passed'] and matrix['portsReleased'] and matrix['ownedProcessesStopped']
assert source['sourceComplete'] and availability['complete']
assert datetime.datetime.fromisoformat(matrix['observedAt'].replace('Z', '+00:00')).timestamp() > (OUT/'baseline.json').stat().st_mtime
auth = {'gateSessions', 'sessions', 'devices', 'clientDevices', 'authAttempts', 'identity'}
state = read(ROOT/'backend/runtime/preview-final-20261125.json')
business = {k: v for k, v in state.items() if k not in auth}
digest = hashlib.sha256(json.dumps(business, ensure_ascii=False, sort_keys=True, separators=(',', ':')).encode()).hexdigest()
assert digest == baseline['businessDigest']
for filename, expected in baseline['productionFiles'].items():
    assert hashlib.sha256((ROOT/filename).read_bytes()).hexdigest() == expected, filename
for name in ['core-preservation.json', 'browser-preservation.json']:
    assert read(OUT/name)['unchanged']
for name in ['business-validation-mysql-summary.json', 'business-validation-migrations.txt', 'business-validation-migrations-repeat.txt', 'business-validation-mysql.txt']:
    shutil.copy2(ROOT/'docs/verification'/name, OUT/name)
assets = OUT/'web-artifacts'
assets.mkdir(exist_ok=True)
for path in (ROOT/'docs/verification').iterdir():
    if path.is_file() and path.suffix in {'.csv', '.png'} and path.stat().st_mtime >= (OUT/'baseline.json').stat().st_mtime:
        shutil.copy2(path, assets/path.name)
for row in databases:
    row['assertions'] = len(re.findall(r'^PASS ', (OUT/('fresh-'+row['suite']+'.log')).read_text(encoding='utf-8'), re.M))
differences = [r for r in source['cases'] if not r['passed']]
assert len(differences) == 1 and differences[0]['sample'] == 'chinese'
summary = {
    'generatedAt': datetime.datetime.now(datetime.timezone(datetime.timedelta(hours=8), 'Asia/Shanghai')).isoformat(),
    'scope': 'Four requested web business validations; source preview comparison plus isolated local end-to-end tests. No source financial-equivalence claim.',
    'localPassed': True, 'sourceFullyEquivalent': False,
    'sourcePreview': {'cases': len(source['cases']), 'matchingCases': len(source['cases'])-len(differences), 'plays': len(source['plays']), 'comparedFields': len(source['fields']), 'fallbackMarket': 'MACAU', 'differences': differences},
    'serviceSuites': services, 'serviceAssertions': sum(r['assertions'] for r in services),
    'databaseSuites': databases, 'databaseAssertions': sum(r['assertions'] for r in databases),
    'browserSuites': browser, 'browserTests': sum(r.get('browserTests', 0) for r in browser),
    'browserFirstRun': original_browser, 'browserQuickRecovery': quick_replay,
    'financialMatrix': matrix['financialMatrix'], 'matrixChecks': len(matrix['checks']),
    'sourceFinancialAvailability': availability,
    'recoveredInfrastructureFailures': {'initialFailedSuites': [r for r in core if r['name'].startswith('mysql-')], 'cause': 'Windows MAX_PATH exceeded in long temporary MySQL table paths; business tests had not started', 'batchWatchdogFailure': {'seconds': 300, 'evidence': 'database-timeout-attempt/business-validation-mysql-summary.json', 'effect': 'Parent stopped its MySQL after child-batch timeout; in-flight financial matrix then received HTTP500. Original logs and stopped database directory preserved.'}, 'recovery': 'Shorter owned runtime, 1200-second parent batch budget, one MySQL server with five independently fresh databases; no production schema/code changes'},
    'preservation': {'previewBusinessUnchanged': True, 'businessDigest': digest, 'businessKeys': len(business), 'orders': len(state['orders']), 'productionFilesUnchanged': len(baseline['productionFiles']), 'sourceBusinessWrites': 0, 'ownedMysqlStopped': runner['shutdown'], 'ownedProxyStopped': matrix['ownedProcessesStopped']},
    'remainingLimits': ['Chinese 元/角 preview differs: source returns 10 for 壹拾元伍角, local refuses the incomplete money grammar.', 'Current source financial reads contain only zero amounts and null player results; no source nonzero settlement/undo/review success sample is available.', 'Local whole-issue atomic settlement is proven; source successful batch/partial commit semantics remain unproven.'],
}
(OUT/'summary.json').write_text(json.dumps(summary, ensure_ascii=False, indent=2)+'\n', encoding='utf-8')
def link(filename):
    return '['+filename+']('+filename+')'
rows = '\n'.join('| '+r['suite']+' | '+str(r['assertions'])+' | '+str(r['repeatMigrationSkips'])+' / '+str(r['tables'])+' / '+str(r['remainingTriggers'])+' | 通过 |' for r in databases)
browser_rows = '\n'.join('| '+r['name'].removeprefix('browser-')+' | '+str(r.get('browserTests', 0))+' | 通过 |' for r in browser)
cycles = '\n'.join('| '+c['market']+' | '+c['mode']+' | '+' | '.join(c['money'][k] for k in ['stake', 'payout', 'rebate', 'playerNet'])+' |' for c in matrix['financialMatrix']['cycles'])
report = f'''# 下注、结算、异常恢复与对账验证

验证时间：{summary['generatedAt']}。仅网页端。本轮本地验证通过；源站解析39例中38例一致，存在1例已知金额语法边界。源站非零结算、撤销和复核成功行为仍无可比样本，不能据本地通过宣称资金逻辑完全一致。

## 1. 下注解析金额

重新登录源站，以只读preview串行复核29种玩法及10个边界样本，共39例。按本次源站观察到的期次、赔率、返水和占成对齐配置，比较{len(source['fields'])}个语义/注数/金额字段，38例一致；不比较本地签名哈希，不向源站写订单或任务。

本次39例默认市场均为MACAU；澳门和香港期次分别只读取得。后文两地结算矩阵是本地验证，不将其计为源站香港解析或财务等价证明。

已通过小数分值、重复号码、包总额余分、声明合计、红波包额/逐号金额、最小组合金额、非法号码和超精度拒绝。完整本地解析回归包括73条历史源站预览样本及中文金额、连续号码、组合、原单修改、幂等和复核门禁。

**明确差异：** `特码01各壹拾元伍角`，本次源站HTTP200且预览10元；本地返回`QUICK_BET_NEW_UNSUPPORTED`并拒绝执行。既有中文金额规则已记录“角”在源preview/trace中存在截取与待核差异，本地要求改写成明确小数后重新预览，不截掉未识别后缀。该例没有计为通过，也没有据此开放截断入账。

证据：{link('source-inputs.json')}、{link('source-preview.json')}、{link('source-preview-comparison.json')}、{link('quick-parser-golden.log')}、{link('quick-chinese-amount-smoke.log')}。

## 2. 各玩法结算

通过实际Nginx→webman→MySQL链路写入140笔原单，覆盖澳门/香港各29玩法、每地70个中奖/未中/A-B档样本。分别运行GROSS与NET，共280次逐注结果验证、4轮结算→进程重启→撤销→重启。预期值来自独立Python Decimal ROUND_HALF_UP计算及预先声明的中奖选择，不从PHP待测计算器生成。

{len(matrix['checks'])}项集成检查通过。核对逐注、订单、全账号汇总、侧栏、数据中心、导出接口和SQL定点金额；录单后修改当前配置，仍按原单快照结算。订阅钱包保持不变。

| 彩种 | 口径 | 本金 | 派奖 | 返水 | 玩家净额 |
|---|---|---:|---:|---:|---:|
{cycles}

这证明当前本地参考模型的内部一致性；源站当前资金数据为零，无法确认其含本金/净利、输单返水和占成公式与本模型一致。

证据：{link('fresh-financial-matrix-nginx.json')}、{link('fresh-financial-matrix.log')}。

## 3. 失败、撤销、复核

真实MySQL故障注入覆盖结算账号汇总写入失败、撤销订单头写入失败、复核审计/回执失败，以及批量删除第二账号失败。检查整笔事务回滚，无半笔派奖、残留汇总或先删后失败。

同时验证同任务重试、丢失响应重放、策略变更后按原回执撤销、原单/开奖/任务版本变化拒绝覆盖、缺原配置转REVIEW_WAIT、明确确认配置后多玩法拆单、带原因删除、显式重试完成，以及撤销保留审计和已明确删除的原单。

本地整期原子提交已证明；源站成功任务的分批或部分成功边界尚未获得运行证据。

证据：{link('fresh-issue-settlement.log')}、{link('fresh-settlement-review.log')}、{link('issue-settlement-smoke.log')}、{link('settlement-review-smoke.log')}。

## 4. 统计与导出对账

使用已保存结算回执核对订单逐注/合计、业务员业绩、侧栏、数据中心、CSV和图片导出数据。覆盖隐藏返水列不改变净额、WIN派奖舍入0与未结算null有别、撤销清空实时财务字段但保留审计、重复导出不重复计额、额度超限和跨账号回执约束。

网页实测样本：本金20.00、返水0.80、派奖470.00、净额450.80；CSV保留460.40和-9.60两笔净额及450.80合计。零派奖中奖样本保留WON/0.00/-0.01，撤销后恢复待结算。图片已验证实际下载及PNG格式；导出渲染数据也由服务/前端断言核对，不将截图像素检查当作逐元OCR证明。

证据：{link('fresh-order-receipt.log')}、{link('fresh-order-exports.log')}、{link('order-settlement-receipt-smoke.log')}、{link('order-export-smoke.log')}、[网页下载与截图](web-artifacts/)。

## 本次执行汇总

21组PHP服务测试，共{summary['serviceAssertions']}个断言；5组新库验证；7组网页套件，共{summary['browserTests']}个用例。以下计数按层列示，不把覆盖同一行为的不同层检查当作互不重复的业务场景。

快捷网页首轮27/28通过，剩余1例在保存成功、刷新后的默认5秒断言结束时仍显示“正在读取”。trace显示登录与初始读取串行完成后工作台请求仍在途；未见金额断言反例。测试改为明确等待刷新后的成功订单读取响应，原30元及两注10/20元断言保持，使用全新fixture单独复跑1/1通过。最终覆盖按28个不同用例计算，不称首轮28/28，也没有改生产代码放宽行为。原失败trace位于`browser-quick-artifacts/`；复跑见{link('browser-quick-replay.log')}及{link('browser-quick-replay.json')}。

| 新库套件 | 业务/链路检查 | 重复迁移跳过 / 表 / 残留触发器 | 结果 |
|---|---:|---|---|
{rows}

| 网页套件 | 用例 | 结果 |
|---|---:|---|
{browser_rows}

最初5次数据库尝试因Windows临时目录过长，在迁移阶段失败，尚未执行业务断言。保留原日志后改用短目录，同一专属MySQL进程下为5组分别创建新库重跑；未修改生产表结构来迁就验证。

首次短目录批次又被父验证脚本的300秒预算中断：父进程关闭其专属数据库后，在途矩阵读取返回500。该批不计通过，原日志与已停止的数据目录完整保留，见`database-timeout-attempt/`和{link('database-timeout-relocation.json')}。父预算已改为1200秒，再以独立新库重跑，最终结果以上表及`fresh-*`证据为准。

日常预览37个业务键、28单保持；356个生产源文件哈希保持。业务摘要：`{digest}`。隔离MySQL、Nginx/webman均已退出，验证端口释放；本轮源站业务写入0次，独立观察会话已退出。凭据和Cookie未落盘。

机器汇总：{link('summary.json')}；原始执行清单：{link('core-results.json')}、{link('database-results.json')}、{link('browser-results.json')}。首次路径故障日志保留在`mysql-*.log`与`*-migrations.txt`中，最终结论取`fresh-*`报告。

## 复跑

在PowerShell运行，5组数据库检查使用专属33307端口；网页套件顺序占用5174/8789，与日常5180/8896分离。需要Node/PHP/Python、MySQL8、验证Nginx及Edge运行时，路径沿用项目配置。

```powershell
Set-Location D:\\liuhecai
# 21组PHP检查，再用五个独立新库跑代理结算矩阵与故障注入
python tools/verification/run-business-validation-current.py core
# 七组网页测试，依次执行
python tools/verification/run-business-validation-current.py browser
# 用已采集源响应复核，无网络或源站写入
$audit = (Get-Content docs/verification/business-validation-current.json | ConvertFrom-Json).output
php backend/scripts/validate-current-source-preview.php "$audit/source-preview.json" "$audit/source-preview-comparison-replay.json"
```

最后一条比较因明确保留的“角”差异返回退出码1，这是38/39的对比结果，不是本地39例全部通过。重新取源样本时仅临时设置采集脚本声明的凭据环境变量，完成后清除；不要将源站凭据写入`.env`或报告。
'''
(OUT/'REPORT.md').write_text(report, encoding='utf-8')
print(json.dumps({'localPassed': True, 'serviceAssertions': summary['serviceAssertions'], 'databaseAssertions': summary['databaseAssertions'], 'browserTests': summary['browserTests'], 'sourceMatchingCases': 38, 'sourceCases': 39, 'report': str(OUT/'REPORT.md')}, ensure_ascii=False))
