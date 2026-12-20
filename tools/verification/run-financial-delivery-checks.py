"""Sequential dedicated-MySQL release checks; never share the owned validation port."""
import json
from pathlib import Path
import shutil
import subprocess
import sys

root = Path(__file__).resolve().parents[2]
reports = root / 'docs/verification'
prior = json.loads((reports / 'financial-matrix-mysql-summary.json').read_text(encoding='utf-8'))
matrix = json.loads((reports / 'financial-matrix-nginx-20261128.json').read_text(encoding='utf-8'))
assert prior['success'] and prior['shutdown'] and matrix['passed']
for name in ['financial-matrix-mysql-summary.json', 'financial-matrix-mysql.txt', 'financial-matrix-nginx-20261128.json']:
    source = reports / name
    target = source.with_name(source.stem + '-fixed-debug' + source.suffix)
    assert not target.exists(), 'Prior run evidence already preserved; inspect instead of overwriting it'
    shutil.copyfile(source, target)
for suite in ['financial-matrix', 'normalized-business', 'issue-settlement']:
    print('RUN ' + suite, flush=True)
    with (reports / ('financial-delivery-' + suite + '-run-20261128.txt')).open('wb') as output:
        result = subprocess.run([sys.executable, str(root / 'tools/verification/run-normalized-business-mysql.py'), '--suite', suite],
                                cwd=root, stdout=output, stderr=subprocess.STDOUT, timeout=1100,
                                creationflags=subprocess.CREATE_NO_WINDOW)
    assert result.returncode == 0, 'Inspect dedicated ' + suite + ' run evidence'
    print('PASS ' + suite, flush=True)
print('ALL THREE OWNED MYSQL RUNS PASSED', flush=True)
