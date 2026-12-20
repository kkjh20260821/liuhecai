"""Read current Vue module and daily preview state without auth or business writes."""
import datetime
import hashlib
import json
from pathlib import Path
import urllib.request

root = Path(__file__).resolve().parents[2]
relative = 'src/views/SalesView.vue'
with urllib.request.urlopen('http://127.0.0.1:5180/' + relative, timeout=15) as response:
    content = response.read()
    assert response.status == 200 and 'javascript' in response.headers['Content-Type']
assert all(token in content.decode('utf-8') for token in [
    'currentSubmission', 'submissionGeneration', 'submissionScope', 'recordingGeneration', 'identity.account',
])
state = json.loads((root / 'backend/runtime/preview-final-20261125.json').read_text(encoding='utf-8-sig'))
business = {key: value for key, value in state.items() if key not in {
    'gateSessions', 'sessions', 'devices', 'clientDevices', 'authAttempts', 'identity',
}}
digest = hashlib.sha256(json.dumps(business, sort_keys=True, separators=(',', ':'), ensure_ascii=False).encode()).hexdigest()
assert digest == '6e38f1af6d8ff4ecf924ada9691e154bd579efd2bf6f99aa6f1de6067efda552'
counts = {key: len(state[key]) for key in ['orders', 'salespersons', 'feedback']}
assert counts == {'orders': 28, 'salespersons': 12, 'feedback': 2}
report = {
    'observedAt': datetime.datetime.now(datetime.timezone.utc).isoformat(),
    'scope': 'GET served Vue module and read daily JSON only; no auth or business writes',
    'module': relative, 'servedSha256': hashlib.sha256(content).hexdigest(),
    'sourceSha256': hashlib.sha256((root / 'frontend' / relative).read_bytes()).hexdigest(),
    'requiredTokensPresent': True, 'businessDigest': digest, 'nonAuthKeys': len(business),
    'counts': counts, 'businessPreserved': True,
}
(root / 'docs/verification/manual-context-preview-20261128.json').write_text(json.dumps(report, indent=2) + '\n', encoding='utf-8')
print(json.dumps(report))
