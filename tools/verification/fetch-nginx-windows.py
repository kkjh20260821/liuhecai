"""Download the observed official Windows validation runtime inside this workspace."""
import datetime
import hashlib
import json
import pathlib
import urllib.request
import zipfile

root = pathlib.Path(__file__).resolve().parents[2]
version = '1.30.8'
url = f'https://nginx.org/download/nginx-{version}.zip'
target = root / 'backend/runtime/verification-tools'
target.mkdir(parents=True, exist_ok=True)
archive = target / f'nginx-{version}.zip'
if not archive.exists():
    with urllib.request.urlopen(url, timeout=30) as response:
        data = response.read(8 * 1024 * 1024 + 1)
        assert response.status == 200 and len(data) <= 8 * 1024 * 1024
    archive.write_bytes(data)
assert hashlib.sha256(archive.read_bytes()).hexdigest() == 'ccd0c03ff665d4534e6595e455624ededc9eeb11a81a6a128920fcc928be1151'
with zipfile.ZipFile(archive) as source:
    for info in source.infolist():
        resolved = (target / info.filename).resolve()
        assert resolved.is_relative_to(target.resolve()) and ':' not in info.filename and info.filename.startswith(f'nginx-{version}/')
    source.extractall(target)
binary = target / f'nginx-{version}/nginx.exe'
assert binary.is_file()
report = {'observedAt': datetime.datetime.now(datetime.timezone.utc).isoformat(),
          'url': url, 'releasePage': 'https://nginx.org/en/download.html', 'version': version,
          'archiveSha256': hashlib.sha256(archive.read_bytes()).hexdigest(),
          'binarySha256': hashlib.sha256(binary.read_bytes()).hexdigest(),
          'archiveBytes': archive.stat().st_size, 'binary': str(binary),
          'scope': 'Official HTTPS download and locally observed hashes; no independent PGP signature verification claimed'}
(root / 'docs/verification/nginx-runtime-20261128.json').write_text(json.dumps(report, indent=2) + '\n', encoding='utf-8')
print(json.dumps(report))
