"""Daily module/style GET and exact business state preservation;no orders written."""
import hashlib
import json
import urllib.request
from pathlib import Path

root = Path(__file__).resolve().parents[2]
reports = root / 'docs/verification'
baseline = json.loads((reports / 'order-insert-baseline-state-20261128.json').read_text(encoding='utf-8'))
state = json.loads((root / 'backend/runtime/preview-final-20261125.json').read_text(encoding='utf-8-sig'))
business = {key: value for key, value in state.items() if key not in {'gateSessions', 'sessions', 'devices', 'clientDevices', 'authAttempts', 'identity'}}
digest = hashlib.sha256(json.dumps(business, sort_keys=True, separators=(',', ':'), ensure_ascii=False).encode()).hexdigest()
counts = {key: len(state[key]) for key in ['orders', 'salespersons', 'feedback']}
assert digest == baseline['businessDigest'] and counts == baseline['counts'] and len(business) == baseline['nonAuthKeys']
records = []
for url, marker in [('/src/components/OrderList.vue', 'OrderInsertDialog'), ('/src/components/OrderInsertDialog.vue', 'initialScope'), ('/src/components/OrderActionDialog.vue', 'delete-current')]:
    with urllib.request.urlopen('http://127.0.0.1:5180' + url, timeout=15) as response:
        body = response.read()
        assert response.status == 200 and marker in body.decode('utf-8')
    records.append({'path': url, 'servedCompiledModule': True, 'sha256': hashlib.sha256(body).hexdigest()})
with urllib.request.urlopen('http://127.0.0.1:5180/src/order-insert.css?direct', timeout=15) as response:
    body = response.read()
    assert response.status == 200 and body == (root / 'frontend/src/order-insert.css').read_bytes()
records.append({'path': '/src/order-insert.css?direct', 'byteIdentical': True, 'sha256': hashlib.sha256(body).hexdigest()})
with urllib.request.urlopen('http://127.0.0.1:8896/health', timeout=15) as response:
    assert response.status == 200
assert any('insert-order-mask' in path.read_text(encoding='utf-8') for path in (root / 'frontend/dist/assets').glob('*.js'))
assert 'insert-after' not in (root / 'frontend/src/components/OrderActionDialog.vue').read_text(encoding='utf-8')
report = {'scope': 'Daily current Vue module/CSS and webman health GET only;no auth or business writes',
          'servedCurrentSourceVerified': True, 'backendHealth': True, 'assets': records,
          'businessDigestPreserved': True, 'businessDigest': digest, 'nonAuthKeys': len(business), 'counts': counts}
(reports / 'order-insert-preview-20261128.json').write_text(json.dumps(report, indent=2) + '\n', encoding='utf-8')
print(json.dumps(report))
