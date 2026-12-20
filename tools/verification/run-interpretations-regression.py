"""Independent local service fixtures; never point at daily preview state."""
import json
from pathlib import Path
import subprocess
import argparse

root = Path(__file__).resolve().parents[2]
parser = argparse.ArgumentParser()
parser.add_argument('--prefix', choices=['interpretations', 'entry-aliases'], default='interpretations')
prefix = parser.parse_args().prefix
scripts = ['quick-parser-golden.php', 'quick-task-smoke.php', 'quick-trace-smoke.php', 'quick-review-gate-smoke.php',
           'quick-review-gate-image-smoke.php', 'quick-compound-smoke.php', 'quick-package-total-smoke.php',
           'quick-conditional-combination-smoke.php', 'quick-bare-price-smoke.php', 'admin-regression-smoke.php',
           'current-document-smoke.php']
results = []
for name in scripts:
    output = root / 'docs/verification' / (prefix + '-' + name.removesuffix('.php') + '-20261128.txt')
    with output.open('wb') as stream:
        process = subprocess.run(['php', str(root / 'backend/scripts' / name)], cwd=root, stdout=stream,
                                 stderr=subprocess.STDOUT, timeout=120)
    text = output.read_text(encoding='utf-8', errors='replace')
    result = {'script': name, 'exitCode': process.returncode, 'log': str(output), 'lastLine': text.strip().splitlines()[-1]}
    results.append(result)
    print(json.dumps(result), flush=True)
(root / ('docs/verification/' + prefix + '-service-regression-20261128.json')).write_text(json.dumps(results, indent=2) + '\n', encoding='utf-8')
assert all(row['exitCode'] == 0 for row in results)
