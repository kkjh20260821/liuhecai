"""Check currently served Vue modules and preserved daily business, with GET/read only."""
import datetime
import hashlib
import json
from pathlib import Path
import urllib.request

root = Path(__file__).resolve().parents[2]
modules = []
for relative, tokens in {
    'src/views/SalesView.vue': ['CombinationConfirmDialog', 'allowHongKong', 'manual-recovery', 'currentSubmission'],
    'src/components/QuickEntry.vue': ['confirmHongKong', 'snapshot.preview', 'previewCheck'],
    'src/state/useHongKongIntakeWarning.js': ['hongKongRestDay', 'includeBetCount', 'accepted'],
    'src/domain/manualFlow.js': ['combinationPreview', 'hongKongRestDay'],
}.items():
    with urllib.request.urlopen('http://127.0.0.1:5180/' + relative, timeout=15) as response:
        content = response.read()
        assert response.status == 200 and 'javascript' in response.headers['Content-Type']
    assert all(token in content.decode('utf-8') for token in tokens), relative
    modules.append({'module': relative, 'servedSha256': hashlib.sha256(content).hexdigest(),
                    'sourceSha256': hashlib.sha256((root / 'frontend' / relative).read_bytes()).hexdigest(),
                    'requiredTokensPresent': True})
state = json.loads((root / 'backend/runtime/preview-final-20261125.json').read_text(encoding='utf-8-sig'))
business = {key: value for key, value in state.items() if key not in {
    'gateSessions', 'sessions', 'devices', 'clientDevices', 'authAttempts', 'identity',
}}
digest = hashlib.sha256(json.dumps(business, sort_keys=True, separators=(',', ':'), ensure_ascii=False).encode()).hexdigest()
assert digest == '6e38f1af6d8ff4ecf924ada9691e154bd579efd2bf6f99aa6f1de6067efda552'
counts = {key: len(state[key]) for key in ['orders', 'salespersons', 'feedback']}
assert counts == {'orders': 28, 'salespersons': 12, 'feedback': 2}
report = {'observedAt': datetime.datetime.now(datetime.timezone.utc).isoformat(),
          'scope': 'GET served Vue modules and read daily JSON only; no auth or business writes',
          'modules': modules, 'businessDigest': digest, 'nonAuthKeys': len(business),
          'counts': counts, 'businessPreserved': True}
(root / 'docs/verification/manual-flow-preview-20261128.json').write_text(json.dumps(report, indent=2) + '\n', encoding='utf-8')
print(json.dumps(report))
