"""Unpack a delivery under releases/, rebuild/test it, and start its own bundled webman."""
import argparse
import hashlib
import http.cookiejar
import json
import os
import pathlib
import re
import secrets
import shutil
import signal
import socket
import subprocess
import time
import urllib.error
import urllib.request
import uuid
import zipfile

workspace = pathlib.Path(__file__).resolve().parents[2]
parser = argparse.ArgumentParser()
parser.add_argument('--archive', type=pathlib.Path)
args = parser.parse_args()
build = json.loads((workspace / 'docs/verification/web-release-build-20261128.json').read_text(encoding='utf-8'))
archive_path = (args.archive or pathlib.Path(build['archive'])).resolve()
assert archive_path.is_relative_to((workspace / 'releases').resolve()) and archive_path.is_file()
archive_hash = hashlib.sha256(archive_path.read_bytes()).hexdigest()
if not args.archive:
    assert archive_hash == build['sha256']
destination = workspace / 'releases' / ('validation-' + uuid.uuid4().hex[:12])
destination.mkdir()
with zipfile.ZipFile(archive_path) as archive:
    entries = archive.infolist()
    assert len(entries) == len({entry.filename for entry in entries})
    assert sum(entry.file_size for entry in entries) < 100 * 1024 * 1024
    for entry in entries:
        target = (destination / entry.filename).resolve()
        assert target.is_relative_to(destination.resolve()) and entry.filename.startswith('dafuhao-web/')
        assert ':' not in entry.filename and (entry.external_attr >> 16) & 0o170000 != 0o120000
    archive.extractall(destination)
root = destination / 'dafuhao-web'
logs = destination / 'verification'
logs.mkdir()
php, node = shutil.which('php'), shutil.which('node')
assert php and node
npm_cli = pathlib.Path(node).parent / 'node_modules/npm/bin/npm-cli.js'
assert npm_cli.is_file()
report = {'archive': str(archive_path), 'archiveSha256': archive_hash, 'extractedRoot': str(root),
          'scope': 'Clean release integrity, dependency install, all packaged units, reproducible Vue build and actual bundled webman JSON bet', 'checks': []}
creation = {'creationflags': subprocess.CREATE_NO_WINDOW} if os.name == 'nt' else {'start_new_session': True}
owned_process = None
process_log = None


def check(name, condition, **facts):
    report['checks'].append({'name': name, 'passed': bool(condition), **facts})
    assert condition, name


def run(name, command, cwd=root, timeout=180, env=None):
    print('RUN ' + name, flush=True)
    target = logs / (name + '.txt')
    with target.open('wb') as output:
        result = subprocess.run(command, cwd=cwd, stdout=output, stderr=subprocess.STDOUT,
                                timeout=timeout, env=env, **creation)
    check(name, result.returncode == 0, exitCode=result.returncode, log=str(target))
    return target.read_text(encoding='utf-8', errors='replace')


def manifest_check(name, generated=False):
    command = [shutil.which('python') or 'python', str(root / 'tools/release/verify-manifest.py')]
    if generated:
        command.append('--allow-generated')
    output = run(name, command)
    parsed = json.loads(output.strip())
    assert parsed['passed']
    return parsed


def dist_hashes():
    return {path.relative_to(root / 'frontend/dist').as_posix(): hashlib.sha256(path.read_bytes()).hexdigest()
            for path in (root / 'frontend/dist').rglob('*') if path.is_file()}


def stop_owned():
    if owned_process is None or owned_process.poll() is not None:
        return
    if os.name == 'nt':
        subprocess.run(['taskkill', '/PID', str(owned_process.pid), '/T', '/F'], capture_output=True,
                       timeout=10, creationflags=subprocess.CREATE_NO_WINDOW)
    else:
        assert os.getpgid(owned_process.pid) == owned_process.pid
        os.killpg(owned_process.pid, signal.SIGTERM)
    owned_process.wait(timeout=10)


try:
    assert not (root / 'backend/.env').exists()
    integrity = manifest_check('clean-manifest')
    manifest = json.loads((root / 'RELEASE-MANIFEST.json').read_text(encoding='utf-8'))
    bundled_engine = re.search(r"public const VERSION\s*=\s*'([^']+)';", (root / 'backend/app/support/ParserRuleRuntime.php').read_text(encoding='utf-8'))
    check('manifest parser identity matches bundled runtime', bool(bundled_engine) and manifest['sourceEngine'] == bundled_engine.group(1), engine=manifest['sourceEngine'])
    check('complete application source copied unchanged', all(
        (root / relative).is_file() and (root / relative).read_bytes() == path.read_bytes()
        for directory in ['backend/app', 'backend/config', 'backend/support', 'frontend/src']
        for path in (workspace / directory).rglob('*') if path.is_file()
        for relative in [path.relative_to(workspace)]))
    migrations = list((root / 'backend/database/migrations').glob('*.sql'))
    check('26 original migration bytes retained', len(migrations) == 26 and all(path.read_bytes() == (workspace / path.relative_to(root)).read_bytes() for path in migrations))
    run('composer-manifest', [php, 'composer.phar', 'validate', '--no-check-publish'], cwd=root / 'backend')
    npm_env = os.environ.copy()
    npm_env['npm_config_cache'] = str(logs / 'npm-cache')
    run('npm-ci', [node, str(npm_cli), 'ci', '--no-audit', '--no-fund'], cwd=root / 'frontend', env=npm_env)
    unit_output = run('unit', [node, str(npm_cli), 'test'], cwd=root / 'frontend')
    unit_counts = {key: int(value) for key, value in re.findall(r'^# (tests|pass|fail|cancelled|skipped|todo) (\d+)$', unit_output, re.MULTILINE)}
    check('all packaged units passed without skips or failures',
          set(unit_counts) == {'tests', 'pass', 'fail', 'cancelled', 'skipped', 'todo'}
          and unit_counts['tests'] == unit_counts['pass'] > 0
          and all(unit_counts[key] == 0 for key in ['fail', 'cancelled', 'skipped', 'todo']), **unit_counts)
    before_dist = dist_hashes()
    run('build', [node, str(npm_cli), 'run', 'build'], cwd=root / 'frontend')
    check('rebuilt Vue dist matches every prebuilt byte', dist_hashes() == before_dist, files=len(before_dist))
    with socket.socket() as server:
        server.bind(('127.0.0.1', 0))
        port = server.getsockname()[1]
    assert port not in [8896, 8787, 8789]
    base = f'http://127.0.0.1:{port}'
    password = secrets.token_urlsafe(24)
    env = os.environ.copy()
    env.update({'APP_HOST': '127.0.0.1', 'APP_PORT': str(port), 'APP_ORIGIN': base, 'APP_ENV': 'local', 'APP_DEBUG': 'false',
                'APP_KEY': secrets.token_hex(32), 'DB_DRIVER': 'json', 'DFH_STATE_PATH': str(root / 'backend/runtime/validation-state.json'),
                'SECURITY_STATE_PATH': str(root / 'backend/runtime/validation-security'),
                'DFH_FEEDBACK_STORAGE': str(root / 'backend/runtime/validation-feedback'),
                'DFH_IMAGE_CASE_STORAGE': str(root / 'backend/runtime/validation-images'),
                'DEMO_ACCESS_CODE': 'release-validation-gate', 'DEMO_LOGIN': 'release-validation@example.test', 'DEMO_PASSWORD': password,
                'COOKIE_SECURE': 'false', 'BILLING_DEMO_MODE': 'false', 'IMAGE_OCR_ENGINE': '', 'WEBMAN_WORKERS': '1',
                'DOMAIN_PLATFORM_HOSTS': '127.0.0.1', 'SECURITY_ALLOWED_HOSTS': '127.0.0.1', 'RECORDING_BLOCKED_UNTIL': '',
                **{key: 'false' for key in ['QUICK_WORKER_ENABLED', 'REGRESSION_WORKER_ENABLED', 'SECURITY_WORKER_ENABLED',
                   'IMAGE_OCR_WORKER_ENABLED', 'SETTLEMENT_WORKER_ENABLED', 'DELETION_WORKER_ENABLED', 'DOCUMENT_STATISTICS_WORKER_ENABLED', 'LOTTERY_SYNC_ENABLED']}})
    process_log = (logs / 'webman.txt').open('wb')
    print('RUN bundled-webman', flush=True)
    owned_process = subprocess.Popen([php, str(root / 'backend/start.php'), 'start'], cwd=root / 'backend', env=env,
                                    stdout=process_log, stderr=subprocess.STDOUT, **creation)
    deadline = time.monotonic() + 15
    ready = False
    while time.monotonic() < deadline:
        assert owned_process.poll() is None, 'Bundled webman exited before readiness'
        try:
            with urllib.request.urlopen(base + '/health', timeout=1) as response:
                health = json.load(response)
                ready = response.status == 200 and health['data']['status'] == 'ok'
                if ready:
                    break
        except OSError:
            pass
        time.sleep(.1)
    check('bundled vendor starts clean real webman', ready, port=port)
    opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))

    def call(path, body=None):
        request = urllib.request.Request(base + path, data=None if body is None else json.dumps(body).encode(), headers={'Content-Type': 'application/json', 'Origin': base})
        with opener.open(request, timeout=10) as response:
            result = json.load(response)
            assert str(result['code']) == '0'
            return response.status, result['data']

    try:
        opener.open(base + '/api/auth/me', timeout=10)
        raise AssertionError('Anonymous package API unexpectedly allowed')
    except urllib.error.HTTPError as response:
        check('packaged API anonymous boundary', response.code == 401)
    call('/api/auth/access', {'accessCode': 'release-validation-gate'})
    call('/api/auth/login', {'username': 'release-validation@example.test', 'password': password})
    if (root / 'backend/app/support/QuickInterpretationSearch.php').is_file():
        _, explanation = call('/api/bets/quick/trace', {'rawText': '三中三 假复式 01 02 03 04各10'})
        candidates = explanation['parseResult']['interpretations']
        check('clean release returns real candidate without authorizing original', not explanation['saveable']
              and len(candidates) == 1 and candidates[0]['totalAmount'] == 40 and candidates[0]['betCount'] == 4)
        _, explicit = call('/api/bets/quick/preview', {'rawText': candidates[0]['interpretedText']})
        check('clean release explicit interpretation revalidates whole amount', explicit['totalAmount'] == 40 and explicit['betCount'] == 4)
    if (root / 'backend/app/support/QuickEntrySyntax.php').is_file():
        _, alias = call('/api/bets/quick/preview', {'rawText': '特吗01各10是02各20'})
        check('clean release entry alias preserves independently priced items', alias['totalAmount'] == 30 and alias['betCount'] == 2
              and alias['selectionAmounts'] == [10, 20])
        _, short_pool = call('/api/bets/quick/trace', {'rawText': '三中三 复是01 02 03 04各10'})
        check('clean release single-character pool remains explicitly verified', short_pool['saveable']
              and short_pool['executableTotal'] == 40 and short_pool['executableBetCount'] == 4
              and short_pool['parserIdentity']['engineVersion'] == 'literal-mapped-runtime-20261128-v17')
    _, issue = call('/api/current-issue?lotteryCode=MACAU')
    payload = {'requestId': 'release-validation-bet', 'salespersonId': 'manager', 'lotteryCode': 'MACAU', 'issueNumber': issue['current'],
               'items': [{'number': 7, 'amount': '10.00'}, {'number': 8, 'amount': '20.00'}]}
    status, receipt = call('/api/bets/tema', payload)
    check('clean release actual manual bet', status == 201 and receipt['order']['totalAmount'] == '30.00')
    status, replay = call('/api/bets/tema', payload)
    check('clean release preserves submit idempotency', status == 200 and replay['order']['id'] == receipt['order']['id'])
    _, listing = call('/api/bets/tema?lotteryCode=MACAU')
    check('clean release persistent order readback', listing['total'] == 1 and listing['summary']['amount'] == '30.00'
          and listing['summary']['settlement'] is None)
    call('/api/auth/logout', {})
    stop_owned()
    check('owned packaged webman stopped', owned_process.poll() is not None)
    manifest_check('after-run-manifest', generated=True)
    report['passed'] = True
except Exception as error:
    report['passed'] = False
    report['error'] = type(error).__name__ + ': ' + str(error)
finally:
    stop_owned()
    if process_log:
        process_log.close()
    report['ownedProcessStopped'] = owned_process is None or owned_process.poll() is not None
    report['archiveUnchanged'] = hashlib.sha256(archive_path.read_bytes()).hexdigest() == archive_hash
    report['passed'] = report.get('passed', False) and report['ownedProcessStopped'] and report['archiveUnchanged']
    (workspace / 'docs/verification/web-release-validation-20261128.json').write_text(json.dumps(report, indent=2) + '\n', encoding='utf-8')
    archive_path.with_suffix('.validation.json').write_text(json.dumps(report, indent=2) + '\n', encoding='utf-8')
print(json.dumps({'passed': report['passed'], 'checks': len(report['checks']), 'extractedRoot': str(root), 'error': report.get('error')}))
raise SystemExit(0 if report['passed'] else 1)
