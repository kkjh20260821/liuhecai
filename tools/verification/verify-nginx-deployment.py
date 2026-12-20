"""Exercise the delivered nginx server block against a fresh isolated webman process."""
import argparse
import base64
import datetime
import hashlib
import http.client
import http.cookiejar
import json
import os
import pathlib
import platform
import secrets
import shutil
import signal
import socket
import subprocess
import struct
import time
import urllib.error
import urllib.request
import uuid
import zlib

root = pathlib.Path(__file__).resolve().parents[2]
parser = argparse.ArgumentParser()
parser.add_argument('--nginx', type=pathlib.Path)
parser.add_argument('--mime-types', type=pathlib.Path)
parser.add_argument('--api-port', type=int, default=0)
parser.add_argument('--proxy-port', type=int, default=0)
parser.add_argument('--settlement', action='store_true', help='Run the local reference settle/undo cycle through the proxy')
parser.add_argument('--financial-matrix', action='store_true', help='Owned fresh MySQL29-play matrix, requires isolated DB environment')
args = parser.parse_args()
if args.financial_matrix:
    assert not args.settlement and os.getenv('DB_DRIVER')=='mysql' and os.getenv('DB_HOST')=='127.0.0.1' and os.getenv('DB_NAME','').endswith('_validation')
    assert os.getenv('DB_PORT')=='33307'
    assert (pathlib.Path(r'C:\Program Files\MySQL\MySQL Server 8.0\bin\mysql.exe')).is_file()
nginx = args.nginx or (root / 'backend/runtime/verification-tools/nginx-1.30.8/nginx.exe' if os.name == 'nt' else pathlib.Path(shutil.which('nginx') or '/usr/sbin/nginx'))
assert nginx.is_file(), 'Provide --nginx or fetch the pinned Windows validation runtime first'
nginx = nginx.resolve()
php = shutil.which('php')
assert php, 'PHP CLI is required'
def free_port():
    with socket.socket() as s:
        s.bind(('127.0.0.1', 0))
        return s.getsockname()[1]


api_port, proxy_port = args.api_port or free_port(), args.proxy_port or free_port()
assert 1024 < api_port < 65536 and 1024 < proxy_port < 65536 and api_port != proxy_port
assert api_port not in (8896, 8789) and proxy_port not in (5180, 5174)


def available(port):
    with socket.socket() as s:
        try:
            s.bind(('127.0.0.1', port))
            return True
        except OSError:
            return False


assert available(api_port) and available(proxy_port), 'Validation ports already in use; no existing process will be stopped'
fixture = root / 'backend/runtime' / ('nginx-validation-' + uuid.uuid4().hex[:12])
fixture.mkdir()
assert fixture.resolve().is_relative_to((root / 'backend/runtime').resolve())
for directory in ['conf', 'logs', 'temp', 'feedback', 'images', 'security', 'webman-runtime']:
    (fixture / directory).mkdir()
template_path = root / 'deploy/nginx.conf'
template_bytes = template_path.read_bytes()
template = template_bytes.decode('utf-8').replace('\r\n', '\n')
replacements = {
    'listen 80;': f'listen 127.0.0.1:{proxy_port};',
    'server_name rebuild.example.test;': 'server_name 127.0.0.1;',
    'root /srv/dafuhao/frontend/dist;': 'root "' + (root / 'frontend/dist').as_posix() + '";',
    'http://127.0.0.1:8787': f'http://127.0.0.1:{api_port}',
}
for old, new in replacements.items():
    assert old in template
    template = template.replace(old, new)
mime = args.mime_types or (nginx.parent / 'conf/mime.types' if os.name == 'nt' else pathlib.Path('/etc/nginx/mime.types'))
assert mime.is_file(), 'Nginx mime.types is required'
config = ('worker_processes 1;\ndaemon off;\npid logs/nginx.pid;\nerror_log logs/error.log info;\n'
          'events { worker_connections 128; }\nhttp {\ninclude "' + mime.as_posix() + '";\n'
          'default_type application/octet-stream;\naccess_log logs/access.log;\n'
          'client_body_temp_path temp/client_body;\nproxy_temp_path temp/proxy;\nfastcgi_temp_path temp/fastcgi;\n'
          'uwsgi_temp_path temp/uwsgi;\nscgi_temp_path temp/scgi;\n' + template + '\n}\n')
(fixture / 'conf/nginx.conf').write_bytes(config.encode('utf-8'))
(fixture / 'backend-start.php').write_text('''<?php
// Test launcher: isolate PID/log/view paths while running the delivered webman application.
function runtime_path(string $path = ''): string {
    $base = getenv('DFH_VALIDATION_RUNTIME');
    if (!$base) throw new RuntimeException('Validation runtime path missing');
    return $base . ($path === '' ? '' : DIRECTORY_SEPARATOR . ltrim($path, DIRECTORY_SEPARATOR));
}
chdir(getenv('DFH_VALIDATION_BACKEND'));
require getcwd() . '/vendor/autoload.php';
support\\App::run();
''', encoding='utf-8')
prefix = fixture.as_posix() + '/'
nginx_command = [str(nginx), '-p', prefix, '-c', 'conf/nginx.conf']
creation = {'creationflags': subprocess.CREATE_NO_WINDOW} if os.name == 'nt' else {'start_new_session': True}
env = os.environ.copy()
password = secrets.token_urlsafe(24)
admin_password = secrets.token_urlsafe(24)
env.update({
    'APP_ENV': 'local', 'APP_DEBUG': 'false', 'APP_KEY': secrets.token_hex(32),
    'APP_HOST': '127.0.0.1', 'APP_PORT': str(api_port), 'APP_ORIGIN': f'http://127.0.0.1:{proxy_port}',
    'DFH_VALIDATION_RUNTIME': str(fixture / 'webman-runtime'), 'DFH_VALIDATION_BACKEND': str(root / 'backend'),
    'DB_DRIVER': 'mysql' if args.financial_matrix else 'json', 'DFH_STATE_PATH': str(fixture / 'state.json'),
    'SECURITY_STATE_PATH': str(fixture / 'security'), 'DFH_FEEDBACK_STORAGE': str(fixture / 'feedback'),
    'DFH_IMAGE_CASE_STORAGE': str(fixture / 'images'), 'WEBMAN_WORKERS': '1',
    'IMAGE_OCR_ENGINE': '',
    'DEMO_ACCESS_CODE': 'nginx-validation-gate', 'DEMO_LOGIN': 'nginx-validation@example.test', 'DEMO_PASSWORD': password,
    'DEMO_ADMIN_LOGIN': 'nginx-settlement-admin@example.test', 'DEMO_ADMIN_PASSWORD': admin_password,
    'COOKIE_SECURE': 'false', 'ALLOW_DEMO_SEED': 'false', 'BILLING_DEMO_MODE': 'false',
    'RECORDING_BLOCKED_UNTIL': '', 'SECURITY_TRUSTED_PROXIES': '127.0.0.1/32,::1/128',
    'SECURITY_ALLOWED_HOSTS': '127.0.0.1', 'DOMAIN_PLATFORM_HOSTS': '127.0.0.1',
    **{key: 'false' for key in ['QUICK_WORKER_ENABLED', 'REGRESSION_WORKER_ENABLED', 'SECURITY_WORKER_ENABLED',
                               'IMAGE_OCR_WORKER_ENABLED', 'SETTLEMENT_WORKER_ENABLED', 'DELETION_WORKER_ENABLED',
                               'DOCUMENT_STATISTICS_WORKER_ENABLED', 'LOTTERY_SYNC_ENABLED']},
})
if args.settlement or args.financial_matrix:
    env['SETTLEMENT_WORKER_ENABLED'] = 'true'
base = f'http://127.0.0.1:{proxy_port}'
opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
report = {'observedAt': datetime.datetime.now(datetime.timezone.utc).isoformat(), 'platform': platform.system(),
          'scope': ('Real nginx server block + production Vue dist + isolated MySQL webman; not Linux/systemd/TLS or source financial equivalence' if args.financial_matrix else 'Real nginx server block + production Vue dist + isolated JSON webman; not Linux/systemd/MySQL/TLS or source financial equivalence'),
          'fixture': str(fixture), 'ports': {'proxy': proxy_port, 'api': api_port},
          'settlementCycleEnabled': args.settlement, 'financialMatrixEnabled': args.financial_matrix, 'appDebug': env['APP_DEBUG'] == 'true',
          'templateSha256': hashlib.sha256(template_bytes).hexdigest(),
          'renderedSha256': hashlib.sha256((fixture / 'conf/nginx.conf').read_bytes()).hexdigest(), 'checks': []}
api = edge = None
handles = []


def check(name, condition, **facts):
    report['checks'].append({'name': name, 'passed': bool(condition), **facts})
    if args.financial_matrix:
        print(('PASS ' if condition else 'FAIL ') + name, flush=True)
    assert condition, name


def request(path, body=None, accept='application/json', timeout=10, method=None, headers=None):
    data = None if body is None else json.dumps(body).encode()
    req = urllib.request.Request(base + path, data=data, method=method,
                                 headers={'Origin': base, 'Content-Type': 'application/json', 'Accept': accept, **(headers or {})})
    try:
        return opener.open(req, timeout=timeout)
    except urllib.error.HTTPError as response:
        return response


def call(path, body=None, timeout=10, method=None, headers=None):
    with request(path, body, timeout=timeout, method=method, headers=headers) as response:
        status, headers, value = response.status, response.headers, json.load(response)
    assert status in (200, 201) and str(value['code']) == '0', f'API failed {path}: {status} {value.get("code")} {value.get("message")}'
    return status, headers, value['data']


def wait_operation(task_id):
    observed = []
    deadline = time.monotonic() + 15
    while time.monotonic() < deadline:
        _, _, task = call('/api/admin/lottery/operations/' + task_id + '?lotteryCode=MACAU')
        if not observed or observed[-1] != task['status']:
            observed.append(task['status'])
        if task['status'] == 'COMPLETED':
            return task, observed
        assert task['status'] in ['QUEUED', 'RUNNING'], 'Unexpected terminal/review settlement status: ' + task['status']
        time.sleep(.1)
    raise AssertionError('Settlement operation did not complete through proxy')


def ready(url, process):
    deadline = time.monotonic() + 15
    while time.monotonic() < deadline:
        assert process.poll() is None, 'Owned validation process exited during startup'
        try:
            with urllib.request.urlopen(url, timeout=1) as response:
                if response.status == 200:
                    return
        except (OSError, urllib.error.URLError):
            pass
        time.sleep(.1)
    raise AssertionError('Owned validation process did not become ready')


def daily():
    source = root / 'backend/runtime/preview-final-20261125.json'
    if not source.exists():
        return None
    state = json.loads(source.read_text(encoding='utf-8-sig'))
    business = {k: v for k, v in state.items() if k not in {'gateSessions', 'sessions', 'devices', 'clientDevices', 'authAttempts', 'identity'}}
    return {'digest': hashlib.sha256(json.dumps(business, sort_keys=True, separators=(',', ':'), ensure_ascii=False).encode()).hexdigest(),
            'keys': len(business), 'counts': {k: len(state[k]) for k in ['orders', 'salespersons', 'feedback']}}


def stop_owned(process):
    if process is None or process.poll() is not None:
        return
    if os.name == 'nt':
        subprocess.run(['taskkill', '/PID', str(process.pid), '/T', '/F'], capture_output=True, creationflags=subprocess.CREATE_NO_WINDOW, timeout=10)
    else:
        assert os.getpgid(process.pid) == process.pid
        os.killpg(process.pid, signal.SIGTERM)
    try:
        process.wait(timeout=5)
    except subprocess.TimeoutExpired:
        if os.name != 'nt':
            os.killpg(process.pid, signal.SIGKILL)
        else:
            process.kill()
        process.wait(timeout=5)


def financial_snapshot():
    state = json.loads((fixture / 'state.json').read_text(encoding='utf-8'))
    keys = ['orders', 'settlementPolicies', 'settlementOperations', 'settlementIssueStates', 'issueCatalog']
    data = {key: state.get(key) for key in keys}
    return hashlib.sha256(json.dumps(data, sort_keys=True, separators=(',', ':'), ensure_ascii=False).encode()).hexdigest()


baseline = daily()
try:
    syntax = subprocess.run(nginx_command + ['-t'], cwd=fixture, capture_output=True, text=True, timeout=10, **creation)
    (fixture / 'logs/syntax.txt').write_text(syntax.stdout + syntax.stderr, encoding='utf-8')
    check('nginx template syntax', syntax.returncode == 0)
    for name in ['webman', 'nginx']:
        handles.append((fixture / f'logs/{name}-console.txt').open('wb'))
    api = subprocess.Popen([php, str(fixture / 'backend-start.php'), 'start'], cwd=root / 'backend', env=env,
                           stdout=handles[0], stderr=subprocess.STDOUT, **creation)
    ready(f'http://127.0.0.1:{api_port}/health', api)
    check('webman process runtime isolated', (fixture / 'webman-runtime/logs').is_dir(),
          runtimePath=str(fixture / 'webman-runtime'), pidFile=str(fixture / 'webman-runtime/dafuhao.pid'))
    edge = subprocess.Popen(nginx_command, cwd=fixture, stdout=handles[1], stderr=subprocess.STDOUT, **creation)
    ready(base + '/health', edge)
    pid = int((fixture / 'logs/nginx.pid').read_text().strip())
    check('nginx master ownership', pid == edge.pid)
    health_status, _, health = call('/health')
    check('webman health JSON through proxy', health_status == 200 and health['status'] == 'ok' and health['storage'] == ('mysql' if args.financial_matrix else 'json'))
    index = (root / 'frontend/dist/index.html').read_bytes()
    for route in ['/', '/sales', '/bet-details', '/issues']:
        with request(route) as response:
            check('Vue history ' + route, response.status == 200 and response.read() == index)
    assets = []
    for asset in sorted((root / 'frontend/dist/assets').rglob('*')):
        if not asset.is_file():
            continue
        name = asset.relative_to(root / 'frontend/dist/assets').as_posix()
        with request('/assets/' + name) as response:
            received = response.read()
            cache_controls = response.headers.get_all('Cache-Control', [])
            content_type = response.headers.get('Content-Type', '')
            valid_type = (asset.suffix != '.css' or content_type.startswith('text/css')) and (asset.suffix != '.js' or 'javascript' in content_type)
            assets.append({'asset': name, 'matched': response.status == 200 and received == asset.read_bytes()
                           and 'immutable' in ','.join(cache_controls) and valid_type,
                           'contentType': content_type, 'cacheControl': cache_controls,
                           'receivedSha256': hashlib.sha256(received).hexdigest()})
    check('all production asset bytes MIME and cache', bool(assets) and all(asset['matched'] for asset in assets), assets=assets, assetCount=len(assets))
    with request('/assets/does-not-exist.js') as response:
        check('missing asset is 404', response.status == 404)
    for route, expected in [('/.env', 403), ('/.git/config', 403), ('/uploads/private.png', 404), ('/private-downloads/package.zip', 404)]:
        with request(route) as response:
            check('private route ' + route, response.status == expected, status=response.status)
    with request('/api/auth/me') as response:
        check('anonymous API authentication through proxy', response.status == 401 and 'application/json' in response.headers.get('Content-Type', ''))
    call('/api/auth/access', {'accessCode': 'nginx-validation-gate'})
    status, headers, _ = call('/api/auth/login', {'username': 'nginx-validation@example.test', 'password': password})
    cookie = headers.get('Set-Cookie', '')
    check('login cookie passed through proxy', status == 200 and 'HttpOnly' in cookie and 'SameSite=Lax' in cookie)
    _, _, issue = call('/api/current-issue?lotteryCode=MACAU')
    body = {'requestId': 'nginx-validation-bet', 'salespersonId': 'manager', 'lotteryCode': 'MACAU',
            'issueNumber': issue['current'], 'items': [{'number': 7, 'amount': '10.00'}, {'number': 8, 'amount': '20.00'}]}
    status, _, receipt = call('/api/bets/tema', body)
    check('manual bet through proxy', status == 201 and receipt['order']['totalAmount'] == '30.00', amount='30.00')
    repeated, _, replay = call('/api/bets/tema', body)
    check('same bet idempotency through proxy', repeated == 200 and replay['order']['id'] == receipt['order']['id'])
    _, _, listing = call('/api/bets/tema?lotteryCode=MACAU')
    check('order and financial readback', listing['total'] == 1 and listing['summary']['amount'] == '30.00'
          and listing['summary']['settlement'] is None and listing['items'][0]['totalAmount'] == '30.00')
    for route in ['/api/current-issue/events', '/api/bets/updates']:
        started = time.monotonic()
        with request(route, accept='text/event-stream') as response:
            first = response.readline().decode().strip()
            elapsed = time.monotonic() - started
            check('unbuffered SSE ' + route, response.status == 200 and response.headers.get('Content-Type', '').startswith('text/event-stream')
                  and first == 'event: ready' and elapsed < 5, firstEvent=first, elapsedSeconds=round(elapsed, 3))
    small_png = base64.b64decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aJ1sAAAAASUVORK5CYII=')
    comment = b'Comment\0' + b'A' * (19 * 1024 * 1024)
    chunk = b'tEXt' + comment
    image = small_png[:-12] + struct.pack('>I', len(comment)) + chunk + struct.pack('>I', zlib.crc32(chunk)) + small_png[-12:]
    assert 19 * 1024 * 1024 < len(image) < 20 * 1024 * 1024
    status, _, image_case = call('/api/bets/quick/image-cases', {'sourceType': 'PASTE', 'sourceKey': 'nginx-validation-large-image',
                                'salespersonId': None, 'fallbackLotteryCode': 'MACAU', 'contentType': 'image/png',
                                'imageBase64': base64.b64encode(image).decode()}, timeout=30)
    check('19MiB PNG upload through actual proxy', status == 201 and image_case['sizeBytes'] == len(image)
          and image_case['status'] == 'RECEIVED' and image_case['orderId'] is None, originalBytes=len(image), ocrExecuted=False)
    with request(image_case['imageUrl'], timeout=30) as response:
        original = response.read()
        check('authenticated original image bytes through proxy', response.status == 200 and original == image,
              sha256=hashlib.sha256(original).hexdigest())
    _, _, after_image = call('/api/bets/tema?lotteryCode=MACAU')
    check('image retention does not create an invented bet', after_image['total'] == 1 and after_image['summary']['amount'] == '30.00')
    connection = http.client.HTTPConnection('127.0.0.1', proxy_port, timeout=10)
    try:
        connection.putrequest('POST', '/api/auth/access')
        connection.putheader('Content-Length', str(33 * 1024 * 1024))
        connection.endheaders()
        response = connection.getresponse()
        check('32MiB body header limit', response.status == 413, declaredBodyBytes=33 * 1024 * 1024, sentBodyBytes=0)
        response.read()
    finally:
        connection.close()
    if args.financial_matrix:
        from financial_matrix_cases import run_matrix
        report['scope']='Actual Windows nginx + current Vue dist + isolated webman/MySQL29-play reference settlement;not sourcefinancial/Linux/systemd/TLS equivalence'
        def restart_api():
            global api
            stop_owned(api)
            api=subprocess.Popen([php,str(fixture/'backend-start.php'),'start'],cwd=root/'backend',env=env,stdout=handles[0],stderr=subprocess.STDOUT,**creation)
            ready(f'http://127.0.0.1:{api_port}/health',api)
        report['financialMatrix']=run_matrix(call,request,check,restart_api,env,receipt['order'],admin_password,root)
    if args.settlement:
        order_id = receipt['order']['id']
        target_issue = issue['current']
        original_items = listing['items'][0]['items']
        call('/api/admin/auth/login', {'username': 'nginx-settlement-admin@example.test', 'password': admin_password})
        _, _, policy = call('/api/admin/lottery/settlement-policy?lotteryCode=MACAU')
        call('/api/admin/lottery/settlement-policy?lotteryCode=MACAU',
             {'expectedRevision': policy['revision'], 'modelVersion': policy['modelVersion'], 'oddsMode': 'GROSS'}, method='PUT')
        _, _, catalog = call('/api/admin/lottery/issues?lotteryCode=MACAU')
        target = next(row for row in catalog['items'] if row['issueNumber'] == target_issue)
        draw_time = datetime.datetime.fromisoformat(target['drawAt'].replace('Z', '+00:00'))
        if draw_time.tzinfo is None:
            draw_time = draw_time.replace(tzinfo=datetime.timezone(datetime.timedelta(hours=8)))
        opened = (draw_time - datetime.timedelta(hours=12)).isoformat()
        call('/api/admin/lottery/issues/' + target_issue + '?lotteryCode=MACAU',
             {'expectedRevision': target['revision'], 'requestId': 'nginx-settlement-draw',
              'openAt': opened, 'drawAt': draw_time.isoformat(), 'numbers': [1, 2, 3, 4, 5, 10, 7]}, method='PUT')
        _, _, saved_issue = call('/api/current-issue?lotteryCode=MACAU')
        check('stored draw closes proxy intake', saved_issue['status'] == 'CLOSED', issueNumber=target_issue)
        with request('/api/bets/tema', {**body, 'requestId': 'nginx-after-close-bet'}) as response:
            rejected = json.load(response)
            check('closed proxy issue rejects a new bet', response.status == 409 and rejected['code'] == 'ISSUE_CLOSED')
        settlement_path = '/api/admin/lottery/issues/' + target_issue + '/settle-task?lotteryCode=MACAU'
        task_headers = {'Idempotency-Key': 'nginx-settlement-request'}
        _, _, queued = call(settlement_path, {}, headers=task_headers)
        completed, statuses = wait_operation(queued['id'])
        check('reference settlement completes through proxy', completed['status'] == 'COMPLETED'
              and completed['sourceSettlementProven'] is False, statuses=list(dict.fromkeys([queued['status']] + statuses)), model=policy['modelVersion'])
        _, _, repeated_task = call(settlement_path, {}, headers=task_headers)
        check('settlement task replay does not duplicate awards', repeated_task['id'] == completed['id'] and repeated_task['status'] == 'COMPLETED')
        before_reads = financial_snapshot()
        _, _, settled_list = call('/api/bets/tema?lotteryCode=MACAU')
        settled = next(row for row in settled_list['items'] if row['id'] == order_id)
        expected = {'amount': '30.00', 'rebate': '1.20', 'win': '470.00', 'settlement': '441.20'}
        check('settled ledger summary exact readback', settled_list['total'] == 1 and settled_list['summary'] == expected
              and settled['status'] == 'SETTLED' and settled['settlementRead']['money']['playerNet'] == '441.20', expected=expected)
        _, _, item_read = call('/api/bets/tema/' + order_id + '/items')
        check('settled winning and losing item receipts', len(item_read) == 2
              and sorted((row['resultStatus'], row['winAmount'], row['settlementAmount']) for row in item_read)
              == [('LOST', '0.00', '-19.20'), ('WON', '470.00', '460.40')])
        _, _, sidebar = call('/api/bets/settlements?lotteryCode=MACAU&issueNumber=' + target_issue)
        check('sidebar reads saved net through proxy', any(str(row['salespersonId']) == 'manager' and row['settlement'] == '441.20' for row in sidebar))
        _, _, center = call('/api/data-center/snapshot?lotteryCode=MACAU')
        check('data center reads same saved financial receipt', center['settlement']['status'] == 'SETTLED'
              and center['settlement']['money']['playerNet'] == '441.20')
        _, _, exported = call('/api/bets/tema/image-export?lotteryCode=MACAU&variant=detail')
        check('image API carries same saved net through proxy', len(exported['rows']) == 1
              and exported['rows'][0]['settlementRead']['money']['playerNet'] == '441.20')
        check('financial reads preserve saved authoritative state', financial_snapshot() == before_reads, digest=before_reads)
        stop_owned(api)
        api = subprocess.Popen([php, str(fixture / 'backend-start.php'), 'start'], cwd=root / 'backend', env=env,
                               stdout=handles[0], stderr=subprocess.STDOUT, **creation)
        ready(f'http://127.0.0.1:{api_port}/health', api)
        _, _, resumed_list = call('/api/bets/tema?lotteryCode=MACAU')
        check('restart preserves completed receipt before undo', resumed_list['summary'] == expected
              and resumed_list['items'][0]['settlementRead'] == settled['settlementRead']
              and resumed_list['items'][0]['status'] == 'SETTLED')
        with request('/api/bets/tema/' + order_id + '?requestId=nginx-settled-delete', method='DELETE') as response:
            check('settled order cannot be directly deleted through proxy', response.status == 409)
        _, _, undo = call('/api/admin/lottery/issues/' + target_issue + '/undo-task?lotteryCode=MACAU', {},
                          headers={'Idempotency-Key': 'nginx-undo-request'})
        _, undo_statuses = wait_operation(undo['id'])
        _, _, restored_list = call('/api/bets/tema?lotteryCode=MACAU')
        restored = restored_list['items'][0]
        check('undo restores unknown final money through proxy', restored_list['total'] == 1 and restored['status'] == 'RECORDED'
              and restored_list['summary']['settlement'] is None and restored_list['summary']['win'] is None
              and restored['totalAmount'] == '30.00', statuses=undo_statuses)
        _, _, old_task = call('/api/admin/lottery/operations/' + completed['id'] + '?lotteryCode=MACAU')
        check('original settlement is authoritatively undone', old_task['status'] == 'UNDONE')
        stop_owned(api)
        api = subprocess.Popen([php, str(fixture / 'backend-start.php'), 'start'], cwd=root / 'backend', env=env,
                               stdout=handles[0], stderr=subprocess.STDOUT, **creation)
        ready(f'http://127.0.0.1:{api_port}/health', api)
        _, _, restarted_list = call('/api/bets/tema?lotteryCode=MACAU')
        restarted = restarted_list['items'][0]
        check('restart preserves original order after undo', restarted['id'] == order_id and restarted['status'] == 'RECORDED'
              and restarted['items'] == original_items and restarted_list['summary']['settlement'] is None)
        _, _, replay_undone = call(settlement_path, {}, headers=task_headers)
        check('late old submit stays UNDONE after restart', replay_undone['id'] == completed['id'] and replay_undone['status'] == 'UNDONE')
        report['settlementEvidence'] = {'issueNumber': target_issue, 'orderId': order_id,
            'numbers': [1, 2, 3, 4, 5, 10, 7], 'policy': completed['policy'],
            'savedSummary': settled_list['summary'], 'savedOrderReceipt': settled['settlementRead'],
            'savedItemResults': [{'resultStatus': row['resultStatus'], 'amount': row['amount'],
                                  'winAmount': row['winAmount'], 'settlementAmount': row['settlementAmount']} for row in item_read],
            'sidebarNet': next(row['settlement'] for row in sidebar if str(row['salespersonId']) == 'manager'),
            'dataCenterReceipt': center['settlement'], 'undoSummary': restored_list['summary'],
            'finalOrderStatus': restarted['status'], 'originalTaskStatus': replay_undone['status'],
            'originalItemDigest': hashlib.sha256(json.dumps(original_items, sort_keys=True).encode()).hexdigest(),
            'finalItemDigest': hashlib.sha256(json.dumps(restarted['items'], sort_keys=True).encode()).hexdigest()}
        call('/api/admin/auth/logout', {})
    call('/api/auth/logout', {})
    with request('/api/auth/me') as response:
        check('logout authentication through proxy', response.status == 401)
    check('deployment source template unchanged', template_path.read_bytes() == template_bytes)
    if baseline is not None:
        check('daily preview business preserved', daily() == baseline, **baseline)
    else:
        report['dailyPreview'] = 'No workspace preview state file present; no daily target contacted'
    report['passed'] = True
except Exception as error:
    report['passed'] = False
    report['error'] = type(error).__name__ + ': ' + str(error)
finally:
    if edge is not None and edge.poll() is None:
        subprocess.run(nginx_command + ['-s', 'quit'], cwd=fixture, capture_output=True, timeout=10, **creation)
        try:
            edge.wait(timeout=5)
        except subprocess.TimeoutExpired:
            stop_owned(edge)
    stop_owned(api)
    for handle in handles:
        handle.close()
    deadline = time.monotonic() + 5
    while time.monotonic() < deadline and not (available(api_port) and available(proxy_port)):
        time.sleep(.1)
    report['ownedProcessesStopped'] = all(process is None or process.poll() is not None for process in (api, edge))
    report['portsReleased'] = available(api_port) and available(proxy_port)
    report['passed'] = report.get('passed', False) and report['ownedProcessesStopped'] and report['portsReleased']
    report_name = 'financial-matrix-nginx-20261128.json' if args.financial_matrix else 'nginx-settlement-20261128.json' if args.settlement else 'nginx-deployment-20261128.json'
    (root / 'docs/verification' / report_name).write_text(json.dumps(report, indent=2, ensure_ascii=False) + '\n', encoding='utf-8')
print(json.dumps({'passed': report['passed'], 'checks': len(report['checks']), 'fixture': str(fixture),
                  'portsReleased': report['portsReleased'], 'error': report.get('error')}))
raise SystemExit(0 if report['passed'] else 1)
