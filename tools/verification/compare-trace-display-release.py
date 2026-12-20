"""Verify trace presentation is the only application delta in the release."""
import hashlib
import json
from pathlib import Path
import zipfile

root = Path(__file__).resolve().parents[2]
build = json.loads((root / 'docs/verification/web-release-build-20261128.json').read_text(encoding='utf-8'))
previous = root / 'releases/dafuhao-web-20261127-234428.zip'
current = Path(build['archive'])
prefix = 'dafuhao-web/'
with zipfile.ZipFile(previous) as old, zipfile.ZipFile(current) as new:
    old_files = {name[len(prefix):]: old.read(name) for name in old.namelist() if not name.endswith('/')}
    new_files = {name[len(prefix):]: new.read(name) for name in new.namelist() if not name.endswith('/')}
    is_app = lambda name: name.startswith(('frontend/src/', 'backend/'))
    common = old_files.keys() & new_files.keys()
    application = sorted(name for name in common if is_app(name))
    changes = [name for name in application if old_files[name] != new_files[name]]
    added = sorted(name for name in new_files.keys() - old_files.keys() if is_app(name))
    removed = sorted(name for name in old_files.keys() - new_files.keys() if is_app(name))
    assert changes == ['frontend/src/components/QuickTraceDialog.vue'], changes
    assert added == ['frontend/src/components/QuickTraceResult.vue', 'frontend/src/domain/quickTraceDisplay.js', 'frontend/src/quick-trace.css'], added
    assert not removed
    backend = [name for name in application if name.startswith('backend/')]
    assert all(old_files[name] == new_files[name] for name in backend)
    report = {'previousArchive': str(previous), 'archive': str(current),
              'sha256': hashlib.sha256(current.read_bytes()).hexdigest(),
              'comparedApplicationFiles': len(application), 'changedApplicationFiles': changes,
              'addedApplicationFiles': added, 'removedApplicationFiles': removed,
              'backendFiles': len(backend), 'backendByteIdentical': True,
              'allChangedCommonFiles': sorted(name for name in common if old_files[name] != new_files[name])}
(root / 'docs/verification/trace-display-release-diff-20261128.json').write_text(json.dumps(report, indent=2) + '\n', encoding='utf-8')
print(json.dumps({key: report[key] for key in ['comparedApplicationFiles', 'changedApplicationFiles', 'addedApplicationFiles', 'backendFiles', 'backendByteIdentical']}))
