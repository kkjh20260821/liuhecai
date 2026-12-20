"""GET current Vite source modules; do not register exports or write orders."""
import datetime
import hashlib
import json
import pathlib
import urllib.request

root = pathlib.Path(__file__).resolve().parents[2]
modules = []
for relative, required in {
    'src/domain/orderRead.js': ['salesRaw(row).replace'],
    'src/domain/orderImages.js': ['displayRaw: salesRaw(row)', 'row.displayRaw.toLowerCase()', 'row.displayRaw ?? row.rawText'],
}.items():
    with urllib.request.urlopen('http://127.0.0.1:5180/' + relative, timeout=15) as response:
        content = response.read()
        assert response.status == 200 and 'javascript' in response.headers['Content-Type']
    served = content.decode('utf-8')
    assert all(token in served for token in required), relative
    modules.append({'module': relative, 'requiredTokensPresent': True,
                    'servedSha256': hashlib.sha256(content).hexdigest(),
                    'sourceSha256': hashlib.sha256((root / 'frontend' / relative).read_bytes()).hexdigest()})
report = {'observedAt': datetime.datetime.now(datetime.timezone.utc).isoformat(),
          'scope': 'GET current local Vite development modules only; production dist built separately', 'modules': modules}
(root / 'docs/verification/manual-display-export-preview-20261128.json').write_text(json.dumps(report, indent=2) + '\n', encoding='utf-8')
print(json.dumps(report))
