"""Explicit source/runtime allowlist; never recurse through the workspace root for delivery."""
import argparse
import datetime
import hashlib
import json
import os
import pathlib
import re
import zipfile

root = pathlib.Path(__file__).resolve().parents[2]
parser = argparse.ArgumentParser()
parser.add_argument('--output', type=pathlib.Path)
args = parser.parse_args()
stamp = datetime.datetime.now(datetime.timezone.utc).strftime('%Y%m%d-%H%M%S')
output = (args.output or root / 'releases' / f'dafuhao-web-{stamp}.zip').resolve()
assert output.is_relative_to((root / 'releases').resolve()), 'Release archive must remain under this workspace releases/'
assert not output.exists(), 'Existing release archives are preserved; choose a new output name'
output.parent.mkdir(parents=True, exist_ok=True)
files, records = {}, {}
forbidden = [value.encode() for value in os.getenv('DFH_RELEASE_FORBIDDEN_TOKENS', '').split('|') if value]


def digest(content):
    return hashlib.sha256(content).hexdigest()


def add(relative, content, origin, source=None, transform=None):
    path = pathlib.PurePosixPath(relative)
    assert not path.is_absolute() and '..' not in path.parts and ':' not in relative and relative not in files
    assert '.env' not in path.parts and 'node_modules' not in path.parts
    assert not relative.startswith(('backend/runtime/', 'backend/storage/')) or path.name in ('.gitkeep', '.htaccess')
    assert not any(token in content for token in forbidden), 'Forbidden identity marker present in release candidate: ' + relative
    files[relative] = content
    records[relative] = {'path': relative, 'bytes': len(content), 'sha256': digest(content), 'origin': origin}
    if source:
        source_path = root / source
        records[relative].update({'source': source, 'sourceSha256': digest(source_path.read_bytes())})
    if transform:
        records[relative]['transform'] = transform


def copy(relative):
    source = root / relative
    assert source.is_file() and not source.is_symlink() and source.resolve().is_relative_to(root)
    add(relative, source.read_bytes(), 'workspace bytes', source=relative)


def tree(relative, predicate=lambda path: True):
    directory = root / relative
    assert directory.is_dir() and not directory.is_symlink()
    for source in sorted(directory.rglob('*')):
        assert not source.is_symlink(), 'Symlinks require explicit review'
        if source.is_file() and predicate(source):
            copy(source.relative_to(root).as_posix())


for directory in ['backend/app', 'backend/config', 'backend/support', 'backend/vendor', 'backend/resources',
                  'backend/database/migrations', 'frontend/src', 'frontend/public', 'frontend/dist']:
    tree(directory)
tree('frontend/tests', lambda path: 'browser' not in path.relative_to(root / 'frontend/tests').parts and path.suffix == '.js')
for relative in ['backend/.env.example', 'backend/.gitignore', 'backend/composer.json', 'backend/composer.lock',
                 'backend/composer.phar', 'backend/start.php', 'backend/windows.php',
                 'backend/storage/.gitkeep', 'backend/storage/.htaccess',
                 'backend/database/seeds/issues.json', 'backend/database/seeds/quick-conditions.json',
                 'backend/database/seeds/membership-plans-reference-20261124-v1.json',
                 'frontend/index.html', 'frontend/package-lock.json', 'frontend/vite.config.js', 'frontend/.gitignore',
                 'tools/windows-image-ocr.ps1', 'tools/windows-resource-probe.ps1', 'tools/windows-resource-probe.vbs',
                 'tools/release/verify-manifest.py', 'deploy/nginx.conf', 'deploy/dafuhao.service', 'deploy/logrotate.conf']:
    copy(relative)
for name in ['bootstrap.php', 'migrate.php', 'seed-demo.php', 'import-issues.php', 'lottery-sync-worker.php',
             'calculate-reference-settlement.php', 'smoke.php', 'recording-status-smoke.php', 'replenishment-smoke.php', 'data-center-fixture.php']:
    copy('backend/scripts/' + name)
package_path = 'frontend/package.json'
package = json.loads((root / package_path).read_text(encoding='utf-8'))
package['scripts'] = {key: value for key, value in package['scripts'].items() if key in ('dev', 'build', 'preview', 'test')}
add(package_path, (json.dumps(package, indent=2, ensure_ascii=False) + '\n').encode(), 'release script profile', package_path,
    'Keep dev/build/preview/test scripts; dependencies and all source files unchanged')
for name in ['README.md', 'RUNBOOK.md', 'MODULES.md', 'BETTING.md', 'LIMITATIONS.md']:
    relative = 'deploy/release/' + name
    add(name, (root / relative).read_bytes(), 'release documentation', relative)
add('deploy/README.md', '# 部署模板\n\n本目录包含Nginx、systemd和日志轮转模板。安装步骤见包根目录的[RUNBOOK](../RUNBOOK.md)。\n'.encode(), 'release documentation')
add('backend/runtime/.gitkeep', b'', 'empty runtime placeholder')
fixtures = {
    'docs/evidence/admin-security-static.json': lambda data: {'syntheticReplayDTOs': data['syntheticReplayDTOs']},
    'docs/evidence/routes-static-2026-11-27.json': lambda data: [{'path': row['path']} for row in data],
    'docs/evidence/admin-zodiac-offline-replay.json': lambda data: {'selectionPreviews': data['selectionPreviews']},
    'docs/evidence/dashboard-contract-audit.json': lambda data: {'snippets': [row for row in data['snippets']
        if row.get('symbol') in ['je', 'Me', 'Ne', 'Fe'] and row.get('file') == 'HomeView-9y-hh3Ar.js']},
}


def route_projection(data):
    return {'routeCount': data['routeCount'], 'pageErrors': data['pageErrors'],
            'routes': [{'requestedPath': row['requestedPath'], 'navigationStatus': row['navigationStatus'],
                        'navigationError': row['navigationError'], 'apiResponses': [
                            {'method': request['method'], 'path': request['path'].split('?')[0]}
                            for request in row['apiResponses']]} for row in data['routes']],
            'blockedMutations': [{'method': request['method'], 'path': request['path'].split('?')[0]}
                                 for request in data['blockedMutations']]}


for name in ['live-route-runtime-2026-11-27.json', 'local-route-runtime-2026-11-27.json']:
    fixtures['docs/evidence/' + name] = route_projection
for relative, project in fixtures.items():
    data = json.loads((root / relative).read_text(encoding='utf-8'))
    add(relative, (json.dumps(project(data), indent=2, ensure_ascii=False) + '\n').encode(), 'minimal offline unit fixture', relative,
        'Project only fields consumed by packaged unit tests; omit rendered pages, response bodies, session and account payloads')
copy('docs/evidence/source-assets/HomeView-9y-hh3Ar.js')
for relative in ['README.md', 'RUNBOOK.md', 'MODULES.md', 'BETTING.md', 'LIMITATIONS.md', 'deploy/README.md']:
    for target in re.findall(r'\]\(([^)#]+)(?:#[^)]*)?\)', files[relative].decode('utf-8')):
        if '://' not in target:
            resolved = os.path.normpath(str(pathlib.PurePosixPath(relative).parent / target)).replace('\\', '/')
            assert resolved in files, 'Broken release document link: ' + resolved
engine_match = re.search(r"public const VERSION\s*=\s*'([^']+)';", files['backend/app/support/ParserRuleRuntime.php'].decode('utf-8'))
assert engine_match, 'Bundled parser runtime must declare its version'
manifest = {'formatVersion': 1, 'createdAt': datetime.datetime.now(datetime.timezone.utc).isoformat(),
            'name': 'dafuhao-web', 'scope': 'Vue/webman web source and prebuilt local delivery; source equivalence unproven',
            'sourceEngine': engine_match.group(1), 'migrations': '001-026',
            'files': [records[name] for name in sorted(records)],
            'excluded': ['Real .env files, credentials, business state, attachments, sessions and logs',
                         'node_modules, native clients, bulk research captures and research browser automation'],
            'integrityNote': 'SHA256 inventory is not a digital signature; verify the external archive hash separately'}
files['RELEASE-MANIFEST.json'] = (json.dumps(manifest, indent=2, ensure_ascii=False) + '\n').encode()
partial = output.with_suffix('.zip.part')
assert not partial.exists()
with zipfile.ZipFile(partial, 'w', compression=zipfile.ZIP_DEFLATED, compresslevel=9) as archive:
    for name in sorted(files):
        info = zipfile.ZipInfo('dafuhao-web/' + name, (2026, 11, 28, 0, 0, 0))
        info.compress_type = zipfile.ZIP_DEFLATED
        info.external_attr = 0o100644 << 16
        archive.writestr(info, files[name])
with zipfile.ZipFile(partial) as archive:
    assert archive.testzip() is None and len(archive.namelist()) == len(set(archive.namelist())) == len(files)
partial.rename(output)
archive_digest = digest(output.read_bytes())
output.with_suffix('.zip.sha256').write_text(archive_digest + '  ' + output.name + '\n', encoding='utf-8')
report = {'createdAt': manifest['createdAt'], 'archive': str(output), 'archiveBytes': output.stat().st_size,
          'sha256': archive_digest, 'files': len(files), 'migrationFiles': len([name for name in files if name.startswith('backend/database/migrations/')]),
          'forbiddenMarkerScanConfigured': bool(forbidden), 'forbiddenMarkerMatches': 0,
          'manifestSha256': digest(files['RELEASE-MANIFEST.json']), 'applicationSourceUnmodified': True,
          'packageScriptsProfile': list(package['scripts']), 'scope': manifest['scope']}
(root / 'docs/verification/web-release-build-20261128.json').write_text(json.dumps(report, indent=2) + '\n', encoding='utf-8')
output.with_suffix('.build.json').write_text(json.dumps(report, indent=2) + '\n', encoding='utf-8')
print(json.dumps(report))
