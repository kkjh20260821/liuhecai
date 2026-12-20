"""Confirm the live Vite preview provides the new exporter modules using GET only."""
import datetime
import hashlib
import json
import pathlib
import urllib.request

root = pathlib.Path(__file__).resolve().parents[2]
observations = []
for relative, required in {
    'src/domain/workbenchOrders.js': ['workbenchRows', 'accountedRebate:'],
    'src/domain/orderImages.js': ['workbenchRows(payload.rows, payload)', 'row.accountedRebate'],
    'src/domain/orderRead.js': ["orderValue(row,'amount')", "orderValue(row,'rebate')"],
}.items():
    with urllib.request.urlopen('http://127.0.0.1:5180/' + relative, timeout=15) as response:
        content = response.read()
        assert response.status == 200 and 'javascript' in response.headers['Content-Type']
    text = content.decode('utf-8')
    assert all(token in text for token in required), relative
    observations.append({'module': relative, 'requiredTokensPresent': True,
                         'servedSha256': hashlib.sha256(content).hexdigest(),
                         'sourceSha256': hashlib.sha256((root / 'frontend' / relative).read_bytes()).hexdigest()})
report = {'observedAt': datetime.datetime.now(datetime.timezone.utc).isoformat(),
          'scope': 'GET local Vite development modules only; no export registration, order or task writes', 'modules': observations}
(root / 'docs/verification/disputed-export-preview-20261128.json').write_text(json.dumps(report, indent=2) + '\n', encoding='utf-8')
print(json.dumps(report))
