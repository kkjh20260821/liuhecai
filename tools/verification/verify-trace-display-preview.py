"""GET current trace presentation modules and read daily business JSON only."""
import datetime
import hashlib
import json
from pathlib import Path
import urllib.request

root = Path(__file__).resolve().parents[2]
reports = []
for relative, tokens in {
    'src/components/QuickTraceDialog.vue': ['quick-trace-presentation', 'QuickTraceResult', 'loadInterpretation'],
    'src/components/QuickTraceResult.vue': ['normalization-evidence', 'saveable', 'total-comparison', 'traceFormula'],
    'src/domain/quickTraceDisplay.js': ['traceSelectors', 'traceFormula', 'traceDeclaredTotal', 'traceSummary'],
    'src/quick-trace.css': ['quick-trace-presentation', 'font-size:20px', 'width:min(760px'],
}.items():
    with urllib.request.urlopen('http://127.0.0.1:5180/' + relative, timeout=15) as response:
        content = response.read()
        assert response.status == 200
    assert all(token in content.decode('utf-8') for token in tokens), relative
    reports.append({'module': relative, 'servedSha256': hashlib.sha256(content).hexdigest(),
                    'sourceSha256': hashlib.sha256((root / 'frontend' / relative).read_bytes()).hexdigest()})
state = json.loads((root / 'backend/runtime/preview-final-20261125.json').read_text(encoding='utf-8-sig'))
business = {key: value for key, value in state.items() if key not in {
    'gateSessions', 'sessions', 'devices', 'clientDevices', 'authAttempts', 'identity',
}}
digest = hashlib.sha256(json.dumps(business, sort_keys=True, separators=(',', ':'), ensure_ascii=False).encode()).hexdigest()
assert digest == '6e38f1af6d8ff4ecf924ada9691e154bd579efd2bf6f99aa6f1de6067efda552'
counts = {key: len(state[key]) for key in ['orders', 'salespersons', 'feedback']}
assert counts == {'orders': 28, 'salespersons': 12, 'feedback': 2}
report = {'observedAt': datetime.datetime.now(datetime.timezone.utc).isoformat(),
          'scope': 'GET served Vue/JS/CSS modules and read daily JSON only; no auth or business writes',
          'modules': reports, 'requiredTokensPresent': True, 'businessDigest': digest,
          'nonAuthKeys': len(business), 'counts': counts, 'businessPreserved': True}
(root / 'docs/verification/trace-display-preview-20261128.json').write_text(json.dumps(report, indent=2) + '\n', encoding='utf-8')
print(json.dumps({'modules': len(reports), 'businessPreserved': True, 'counts': counts}))
