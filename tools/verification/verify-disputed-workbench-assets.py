"""GET the current Vite preview modules, separately from the production dist build."""
import datetime
import hashlib
import json
import pathlib
import urllib.request

root = pathlib.Path(__file__).resolve().parents[2]
rows = []
for relative, required in {
    'src/domain/workbenchOrders.js': ['accountedAmount:', 'disputedRecognizedAmounts', 'moneyOverride'],
    'src/components/OrderList.vue': ['workbenchOrders(data)', 'workbenchOrders(next)', 'parse-disputed-arrow'],
}.items():
    with urllib.request.urlopen('http://127.0.0.1:5180/' + relative, timeout=15) as response:
        content = response.read()
        assert response.status == 200 and 'javascript' in response.headers['Content-Type']
    served = content.decode('utf-8')
    assert all(part in served for part in required), relative
    rows.append({'module': relative, 'requiredTokensPresent': True,
                 'servedSha256': hashlib.sha256(content).hexdigest(),
                 'sourceSha256': hashlib.sha256((root / 'frontend' / relative).read_bytes()).hexdigest()})
report = {'observedAt': datetime.datetime.now(datetime.timezone.utc).isoformat(),
          'scope': 'GET local Vite development modules only; production dist validated separately by build', 'modules': rows}
target = root / 'docs/verification/disputed-workbench-preview-assets-20261128.json'
target.write_text(json.dumps(report, indent=2) + '\n', encoding='utf-8')
print(json.dumps(report))
