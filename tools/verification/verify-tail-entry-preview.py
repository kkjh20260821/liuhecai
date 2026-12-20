"""Daily preview GET-only asset checks and exact business-state preservation."""
import hashlib
import json
import re
import urllib.request
from pathlib import Path

root = Path(__file__).resolve().parents[2]
reports = root / 'docs/verification'
baseline = json.loads((reports / 'tail-entry-baseline-state-20261128.json').read_text(encoding='utf-8'))
state = json.loads((root / 'backend/runtime/preview-final-20261125.json').read_text(encoding='utf-8-sig'))
business = {key: value for key, value in state.items() if key not in {'gateSessions', 'sessions', 'devices', 'clientDevices', 'authAttempts', 'identity'}}
digest = hashlib.sha256(json.dumps(business, sort_keys=True, separators=(',', ':'), ensure_ascii=False).encode()).hexdigest()
assert digest == baseline['businessDigest']
counts = {key: len(state[key]) for key in ['orders', 'salespersons', 'feedback']}
assert counts == baseline['counts'] and len(business) == baseline['nonAuthKeys']
dist = root / 'frontend/dist'
index = (dist / 'index.html').read_bytes()
with urllib.request.urlopen('http://127.0.0.1:5180/', timeout=15) as response:
    served_index = response.read()
    assert response.status == 200
dev = b'/@vite/client' in served_index
if not dev:
    assert served_index == index
assets = re.findall(r'(?:src|href)="(/assets/[^\"]+)"', index.decode()) if not dev else []
sales = list((dist / 'assets').glob('SalesView-*.js'))
assert len(sales) == 1 and '尾数连选号' in sales[0].read_text(encoding='utf-8')
if not dev:
    assets.append('/assets/' + sales[0].name)
records = []
if dev:
    for url, marker in [('/src/views/SalesView.vue', 'TailCombinationEntry'), ('/src/components/TailCombinationEntry.vue', '尾数连选号'), ('/src/main.js', 'tail-entry.css')]:
        with urllib.request.urlopen('http://127.0.0.1:5180' + url, timeout=15) as response:
            body = response.read()
            assert response.status == 200 and marker in body.decode('utf-8')
        records.append({'path': url, 'servedCompiledModule': True, 'sha256': hashlib.sha256(body).hexdigest()})
    with urllib.request.urlopen('http://127.0.0.1:5180/src/tail-entry.css?direct', timeout=15) as response:
        css = response.read()
        assert response.status == 200 and css == (root / 'frontend/src/tail-entry.css').read_bytes()
    records.append({'path': '/src/tail-entry.css?direct', 'byteIdentical': True, 'sha256': hashlib.sha256(css).hexdigest()})
for url in assets:
    expected = (dist / url.lstrip('/')).read_bytes()
    with urllib.request.urlopen('http://127.0.0.1:5180' + url, timeout=15) as response:
        assert response.status == 200 and response.read() == expected
    records.append({'path': url, 'sha256': hashlib.sha256(expected).hexdigest()})
with urllib.request.urlopen('http://127.0.0.1:8896/health', timeout=15) as response:
    assert response.status == 200
report = {'scope': 'Daily preview static assets and backend health GET only; no auth or business writes',
          'frontendMode': 'Vite development server, compiled current source modules' if dev else 'Vite dist preview',
          'servedDistByteIdentical': not dev, 'servedCurrentSourceVerified': dev, 'assets': records, 'backendHealth': True,
          'businessDigestPreserved': True, 'businessDigest': digest, 'nonAuthKeys': len(business), 'counts': counts}
(reports / 'tail-entry-preview-20261128.json').write_text(json.dumps(report, indent=2) + '\n', encoding='utf-8')
print(json.dumps(report))
