"""Re-run the four requested business checks without touching the daily preview."""
import argparse
import datetime
import hashlib
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import sys
import time

ROOT = Path(__file__).resolve().parents[2]
OUT = Path(json.loads((ROOT / 'docs/verification/business-validation-current.json').read_text())['output'])
FLAGS = subprocess.CREATE_NO_WINDOW if os.name == 'nt' else 0
parser = argparse.ArgumentParser()
parser.add_argument('group', choices=['core', 'browser', 'snapshot'])
args = parser.parse_args()
PREVIEW = ROOT / 'backend/runtime/preview-final-20261125.json'
AUTH = {'gateSessions', 'sessions', 'devices', 'clientDevices', 'authAttempts', 'identity'}

def snapshot():
    state = json.loads(PREVIEW.read_text(encoding='utf-8-sig'))
    business = {k: v for k, v in state.items() if k not in AUTH}
    files = [p for base in ['backend/app', 'backend/config', 'backend/database', 'frontend/src'] for p in (ROOT/base).rglob('*') if p.is_file()]
    return {'businessDigest': hashlib.sha256(json.dumps(business, ensure_ascii=False, sort_keys=True, separators=(',', ':')).encode()).hexdigest(),
            'businessKeys': len(business), 'orders': len(state.get('orders', [])),
            'productionFiles': {p.relative_to(ROOT).as_posix(): hashlib.sha256(p.read_bytes()).hexdigest() for p in files}}

if args.group == 'snapshot':
    (OUT/'baseline.json').write_text(json.dumps(snapshot(), indent=2)+'\n')
    print('Baseline captured', flush=True)
    sys.exit(0)

results = []
def run(name, command, cwd=ROOT, timeout=1000):
    print('RUN '+name, flush=True)
    start = time.monotonic()
    environment = dict(os.environ, DB_DRIVER='json')
    with (OUT/(name+'.log')).open('w', encoding='utf-8') as log:
        try:
            code = subprocess.run(command, cwd=cwd, env=environment, stdout=log, stderr=subprocess.STDOUT, timeout=timeout, creationflags=FLAGS).returncode
        except subprocess.TimeoutExpired:
            code = -1
    content = (OUT/(name+'.log')).read_text(encoding='utf-8', errors='replace')
    passes = len(re.findall(r'^PASS ', content, re.M))
    browser_count = re.search(r'(\d+) passed', content)
    result = {'name': name, 'exitCode': code, 'passed': code == 0, 'seconds': round(time.monotonic()-start, 2), 'log': name+'.log', 'assertions': passes}
    if args.group == 'browser' and browser_count:
        result['browserTests'] = int(browser_count.group(1))
    results.append(result)
    (OUT/(args.group+'-results.json')).write_text(json.dumps(results, indent=2)+'\n')
    print(('PASS ' if code == 0 else 'FAIL ')+name+' '+str(result['seconds'])+'s', flush=True)
    return code == 0

if args.group == 'core':
    scripts = ['quick-parser-golden', 'quick-chinese-amount-smoke', 'quick-number-sequence-smoke',
               'quick-package-total-smoke', 'quick-declared-total-smoke', 'quick-property-composition-smoke',
               'quick-bare-price-smoke', 'quick-pingma-selector-smoke', 'quick-conditional-combination-smoke',
               'quick-compound-smoke', 'quick-entry-aliases-smoke', 'quick-interpretations-smoke',
               'quick-review-gate-smoke', 'quick-task-smoke', 'quick-trace-smoke',
               'issue-settlement-smoke', 'settlement-review-smoke', 'order-settlement-receipt-smoke',
               'order-export-smoke', 'data-center-settlement-smoke', 'sidebar-settlement-smoke']
    for script in scripts:
        run(script, ['php', str(ROOT/'backend/scripts'/(script+'.php'))], timeout=180)
    runtime = ROOT/'backend/runtime/short-validation'
    runtime.mkdir(exist_ok=True)
    if shutil.disk_usage(runtime).free < 350_000_000:
        raise RuntimeError('Insufficient space for a preserved MySQL instance with five fresh databases')
    patterns = ['business-validation-mysql-summary.json', 'business-validation-mysql.txt',
                'business-validation-migrations.txt', 'business-validation-migrations-repeat.txt',
                'financial-matrix-nginx-20261128.json']
    old = OUT/'previous-generic-reports'
    old.mkdir(exist_ok=True)
    for filename in patterns:
        path = ROOT/'docs/verification'/filename
        if path.exists() and not (old/filename).exists():
            shutil.copy2(path, old/filename)
    run('mysql-business-validation', [sys.executable, str(ROOT/'tools/verification/run-normalized-business-mysql.py'), '--suite', 'business-validation', '--runtime-root', str(runtime)], timeout=1300)
    for filename in patterns:
        path = ROOT/'docs/verification'/filename
        if path.exists():
            shutil.copy2(path, OUT/filename)
else:
    for suite in ['quick', 'issue-settlement', 'settlement-review', 'order-receipt', 'exports', 'data-center-settlement', 'sidebar-settlement']:
        run('browser-'+suite, ['node', 'node_modules/@playwright/test/cli.js', 'test', '--config=playwright.'+suite+'.config.js', '--reporter=line', '--output='+str(OUT/('browser-'+suite+'-artifacts'))], cwd=ROOT/'frontend', timeout=900)

baseline = json.loads((OUT/'baseline.json').read_text())
after = snapshot()
unchanged = baseline == after
(OUT/(args.group+'-preservation.json')).write_text(json.dumps({'unchanged': unchanged, 'businessDigestBefore': baseline['businessDigest'], 'businessDigestAfter': after['businessDigest'], 'productionFiles': len(after['productionFiles'])}, indent=2)+'\n')
print(json.dumps({'group': args.group, 'suites': len(results), 'passed': sum(row['passed'] for row in results), 'previewAndProductionUnchanged': unchanged}), flush=True)
sys.exit(0 if unchanged and all(row['passed'] for row in results) else 1)
