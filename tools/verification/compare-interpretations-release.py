"""Verify this release changes only candidate search in application sources."""
import json
from pathlib import Path
import zipfile

root = Path(__file__).resolve().parents[2]
build = json.loads((root / 'docs/verification/web-release-build-20261128.json').read_text(encoding='utf-8'))
previous = root / 'releases/dafuhao-web-20261128-000532.zip'
current = Path(build['archive'])
prefix = 'dafuhao-web/'
with zipfile.ZipFile(previous) as old, zipfile.ZipFile(current) as new:
    old_files = {name[len(prefix):]: old.read(name) for name in old.namelist() if not name.endswith('/')}
    new_files = {name[len(prefix):]: new.read(name) for name in new.namelist() if not name.endswith('/')}
    is_app = lambda name: name.startswith(('frontend/src/', 'backend/'))
    common = old_files.keys() & new_files.keys()
    app = sorted(name for name in common if is_app(name))
    changed = [name for name in app if old_files[name] != new_files[name]]
    added = sorted(name for name in new_files.keys() - old_files.keys() if is_app(name))
    removed = sorted(name for name in old_files.keys() - new_files.keys() if is_app(name))
    assert changed == ['backend/app/support/QuickTraceService.php'], changed
    assert added == ['backend/app/support/QuickInterpretationSearch.php'] and not removed
    frontend = [name for name in common if name.startswith(('frontend/src/', 'frontend/dist/'))]
    assert all(old_files[name] == new_files[name] for name in frontend)
    assert {name for name in old_files if name.startswith(('frontend/src/', 'frontend/dist/'))} == {
        name for name in new_files if name.startswith(('frontend/src/', 'frontend/dist/'))}
    report = {'previousArchive': str(previous), 'archive': str(current), 'sha256': build['sha256'],
              'comparedApplicationFiles': len(app), 'changedApplicationFiles': changed, 'addedApplicationFiles': added,
              'removedApplicationFiles': removed, 'frontendSourceAndDistFiles': len(frontend), 'frontendByteIdentical': True,
              'migrationFilesByteIdentical': True, 'parserEngineChanged': False}
(root / 'docs/verification/interpretations-release-diff-20261128.json').write_text(json.dumps(report, indent=2) + '\n', encoding='utf-8')
print(json.dumps(report))
