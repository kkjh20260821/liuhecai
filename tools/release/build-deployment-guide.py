"""Package the operator guide and non-secret templates separately from application releases."""
import datetime
import hashlib
import json
from pathlib import Path
import zipfile

ROOT = Path(__file__).resolve().parents[2]
OUTPUT = ROOT/'releases/dafuhao-deployment-guide-20261128.zip'
PREFIX = 'dafuhao-deployment-guide/'
FILES = {
    'DEPLOYMENT.zh-CN.md': 'docs/deployment-guide.zh-CN.md',
    'deploy/production.env.example': 'deploy/production.env.example',
    'deploy/nginx.conf': 'deploy/nginx.conf',
    'deploy/dafuhao.service': 'deploy/dafuhao.service',
    'deploy/logrotate.conf': 'deploy/logrotate.conf',
}
app = ROOT/'releases/dafuhao-web-20261128-094343.zip'
assert hashlib.sha256(app.read_bytes()).hexdigest() == '32650a485ad3dff89f1489d0344003025d629f4f85e0cd1eb175e2628c51464f'
pointer = json.loads((ROOT/'docs/verification/business-validation-current.json').read_text(encoding='utf-8'))
validation = json.loads((Path(pointer['output'])/'summary.json').read_text(encoding='utf-8'))
assert validation['localPassed']
data = {name: (ROOT/source).read_bytes() for name, source in FILES.items()}
data['README.md'] = '''# 部署资料

请先阅读 [DEPLOYMENT.zh-CN.md](DEPLOYMENT.zh-CN.md)。

本资料包用于2026-11-28的Vue/webman网页版部署，提供Ubuntu 24.04、MySQL8、Nginx、HTTPS、systemd、备份恢复、升级和Windows/宝塔说明。

源码运行包需另外取得：dafuhao-web-20261128-094343.zip。
本包不含账号密码、Cookie、业务订单、私有附件、TLS证书或数据库转储。
deploy/production.env.example全部REPLACE_配置值都要自行替换；已有站点不要覆盖原.env。
nginx.conf为HTTP起步模板；HTTPS与HTML缓存设置按手册补充。

verification-summary.json记录已观察的本地业务验证范围，不是Linux目标服务器已安装或公网TLS已验收的证明。
'''.encode('utf-8')
summary = {key: validation[key] for key in ['generatedAt', 'scope', 'localPassed', 'sourceFullyEquivalent', 'serviceAssertions', 'databaseAssertions', 'browserTests', 'matrixChecks', 'remainingLimits']}
summary['sourcePreview'] = {key: validation['sourcePreview'][key] for key in ['cases', 'matchingCases', 'plays', 'comparedFields', 'fallbackMarket']}
summary['schema'] = {'migrations': 26, 'tables': 84}
summary['applicationArchive'] = app.name
summary['applicationSha256'] = hashlib.sha256(app.read_bytes()).hexdigest()
summary['testedDeploymentEnvironment'] = 'Windows nginx/webman/MySQL; Linux/systemd/TLS target validation must be completed separately'
data['verification-summary.json'] = (json.dumps(summary, ensure_ascii=False, indent=2)+'\n').encode('utf-8')
manifest = {'createdAt': datetime.datetime.now(datetime.timezone.utc).isoformat(), 'files': [{'path': name, 'bytes': len(content), 'sha256': hashlib.sha256(content).hexdigest()} for name, content in sorted(data.items())]}
data['MANIFEST.json'] = (json.dumps(manifest, ensure_ascii=False, indent=2)+'\n').encode('utf-8')
with zipfile.ZipFile(OUTPUT, 'w', zipfile.ZIP_DEFLATED) as archive:
    for name, content in sorted(data.items()):
        archive.writestr(PREFIX+name, content)
with zipfile.ZipFile(OUTPUT) as archive:
    assert archive.testzip() is None
    assert len(archive.namelist()) == len(data)
    for name, content in data.items():
        assert archive.read(PREFIX+name) == content
sha = hashlib.sha256(OUTPUT.read_bytes()).hexdigest()
OUTPUT.with_suffix('.zip.sha256').write_text(sha+'  '+OUTPUT.name+'\n', encoding='ascii')
print(json.dumps({'archive': str(OUTPUT), 'bytes': OUTPUT.stat().st_size, 'files': len(data), 'sha256': sha}, ensure_ascii=False))
