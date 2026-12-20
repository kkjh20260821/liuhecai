"""Verify a clean delivery tree without importing or starting application code."""
import argparse
import hashlib
import json
import pathlib
import sys

parser = argparse.ArgumentParser()
parser.add_argument('--root', type=pathlib.Path, default=pathlib.Path(__file__).resolve().parents[2])
parser.add_argument('--allow-generated', action='store_true')
args = parser.parse_args()
root = args.root.resolve()
manifest = json.loads((root / 'RELEASE-MANIFEST.json').read_text(encoding='utf-8'))
expected = {entry['path']: entry for entry in manifest['files']}
assert len(expected) == len(manifest['files']), 'Duplicate manifest paths'
errors = []
for relative, entry in expected.items():
    path = root / relative
    if not path.resolve().is_relative_to(root) or path.is_symlink() or not path.is_file():
        errors.append({'path': relative, 'error': 'missing/unsafe'})
        continue
    content = path.read_bytes()
    if len(content) != entry['bytes'] or hashlib.sha256(content).hexdigest() != entry['sha256']:
        errors.append({'path': relative, 'error': 'content mismatch'})
extras = []
for path in root.rglob('*'):
    if not path.is_file():
        continue
    relative = path.relative_to(root).as_posix()
    if relative == 'RELEASE-MANIFEST.json' or relative in expected:
        continue
    generated = relative == 'backend/.env' or any(relative.startswith(prefix) for prefix in
        ['backend/runtime/', 'backend/storage/', 'frontend/node_modules/', 'verification/'])
    if not (args.allow_generated and generated):
        extras.append(relative)
report = {'passed': not errors and not extras, 'verifiedFiles': len(expected), 'contentErrors': errors,
          'unexpectedFiles': extras, 'scope': 'File integrity only, not application correctness, source-site equivalence or a digital signature'}
print(json.dumps(report, ensure_ascii=False))
sys.exit(0 if report['passed'] else 1)
