"""Compare entry-syntax release against the preceding interpretation release."""
import json
from pathlib import Path
import zipfile

root = Path(__file__).resolve().parents[2]
build = json.loads((root / 'docs/verification/web-release-build-20261128.json').read_text(encoding='utf-8'))
previous = root / 'releases/dafuhao-web-20261128-002348.zip'
current = Path(build['archive'])
prefix = 'dafuhao-web/'
with zipfile.ZipFile(previous) as old, zipfile.ZipFile(current) as new:
    before = {name[len(prefix):]: old.read(name) for name in old.namelist() if not name.endswith('/')}
    after = {name[len(prefix):]: new.read(name) for name in new.namelist() if not name.endswith('/')}
    app = lambda name: name.startswith(('frontend/src/', 'backend/'))
    common = before.keys() & after.keys()
    files = sorted(name for name in common if app(name))
    changed = [name for name in files if before[name] != after[name]]
    added = sorted(name for name in after.keys() - before.keys() if app(name))
    removed = sorted(name for name in before.keys() - after.keys() if app(name))
    assert changed == ['backend/app/support/ParserRuleRuntime.php', 'backend/app/support/QuickCompoundSyntax.php',
                       'backend/app/support/QuickParser.php', 'backend/app/support/QuickTraceService.php'], changed
    assert added == ['backend/app/support/QuickEntrySyntax.php'] and not removed
    front = [name for name in common if name.startswith(('frontend/src/', 'frontend/dist/'))]
    assert all(before[name] == after[name] for name in front)
    assert {name for name in before if name.startswith(('frontend/src/', 'frontend/dist/'))} == {
        name for name in after if name.startswith(('frontend/src/', 'frontend/dist/'))}
    report = {'previousArchive': str(previous), 'archive': str(current), 'sha256': build['sha256'],
              'comparedApplicationFiles': len(files), 'changedApplicationFiles': changed, 'addedApplicationFiles': added,
              'removedApplicationFiles': removed, 'frontendSourceAndDistFiles': len(front), 'frontendByteIdentical': True,
              'migrationFilesByteIdentical': True, 'engineVersion': 'literal-mapped-runtime-20261128-v17',
              'previewVersion': 'observed-preview-20261128-v19', 'traceVersion': 'local-trace-20261128-v20'}
(root / 'docs/verification/entry-aliases-release-diff-20261128.json').write_text(json.dumps(report, indent=2) + '\n', encoding='utf-8')
print(json.dumps(report))
