"""Replay the one timing failure after the sequential browser run has exited."""
import json
import os
from pathlib import Path
import subprocess
import time

root = Path(__file__).resolve().parents[2]
out = Path(json.loads((root/'docs/verification/business-validation-current.json').read_text(encoding='utf-8'))['output'])
assert (out/'browser-preservation.json').exists(), 'Wait for the sequential browser runner to finish'
rows = json.loads((out/'browser-results.json').read_text(encoding='utf-8'))
assert len(rows) == 7 and all(r['passed'] for r in rows if r['name'] != 'browser-quick')
start = time.monotonic()
with (out/'browser-quick-replay.log').open('w', encoding='utf-8') as log:
    result = subprocess.run(['node', 'node_modules/@playwright/test/cli.js', 'test', '--config=playwright.quick.config.js', '--grep=amount groups retain their prices', '--reporter=line', '--output='+str(out/'browser-quick-replay-artifacts')], cwd=root/'frontend', stdout=log, stderr=subprocess.STDOUT, timeout=120, creationflags=subprocess.CREATE_NO_WINDOW if os.name == 'nt' else 0)
report = {'passed': result.returncode == 0, 'exitCode': result.returncode, 'browserTests': 1, 'seconds': round(time.monotonic()-start, 2), 'log': 'browser-quick-replay.log', 'change': 'Await successful current workbench order read after reload before asserting the saved money. No production code or amount assertion changed.', 'initialFailurePreserved': True}
(out/'browser-quick-replay.json').write_text(json.dumps(report, indent=2)+'\n', encoding='utf-8')
print(json.dumps(report))
raise SystemExit(result.returncode)
