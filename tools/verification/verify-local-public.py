"""Read-only deployment checks; auth values stay in memory, no source-site credentials."""
import datetime
import hashlib
import http.cookiejar
import json
from pathlib import Path
import re
import urllib.error
import urllib.request

ROOT = Path(__file__).resolve().parents[2]
RUN = ROOT/'backend/runtime/local-public'
private = json.loads((RUN/'private/environment.json').read_text(encoding='utf-8'))
environment = private['environment']
base = private['url']
cookies = http.cookiejar.CookieJar()
opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(cookies))
checks = []

def check(label, ok, **facts):
    checks.append({'check': label, 'passed': bool(ok), **facts})
    print(('PASS ' if ok else 'FAIL ')+label, flush=True)
    if not ok:
        raise RuntimeError(label)

def request(path, payload=None):
    raw = None if payload is None else json.dumps(payload).encode()
    req = urllib.request.Request(base+path, data=raw, headers={'Content-Type': 'application/json', 'Origin': base, 'User-Agent': 'Local-Deployment-Readback'})
    try:
        response = opener.open(req, timeout=25)
    except urllib.error.HTTPError as error:
        response = error
    content = response.read()
    return response.status, response.headers, content

def api(path, payload=None):
    status, headers, body = request(path, payload)
    data = json.loads(body)
    if status != 200 or str(data.get('code')) != '0':
        raise RuntimeError('Read/auth failed: '+path+' '+str(status)+' '+str(data.get('code')))
    return data['data']

before = json.loads((RUN/'private/baseline.json').read_text(encoding='utf-8'))
logged_in = False
admin_in = False
report = {'checkedAt': datetime.datetime.now(datetime.timezone(datetime.timedelta(hours=8))).isoformat(), 'url': base, 'checks': checks}
try:
    for path in ['/', '/sales', '/bet-details', '/issues', '/dfh-control-75d3957c717019e8']:
        status, headers, body = request(path)
        check('Vue static route '+path, status == 200 and body == (ROOT/'frontend/dist/index.html').read_bytes())
    health = api('/health')
    check('Public health uses retained storage', health['status'] == 'ok' and health['storage'] == 'json')
    for path, expected in [('/api/auth/me', 401), ('/assets/no-such-file.js', 404), ('/.env', 403), ('/uploads/test', 404), ('/private-downloads/test', 404)]:
        check('Anonymous boundary '+path, request(path)[0] == expected)
    assets = list((ROOT/'frontend/dist/assets').rglob('*'))
    for asset in assets:
        if asset.is_file():
            status, headers, body = request('/'+asset.relative_to(ROOT/'frontend/dist').as_posix())
            if status != 200 or hashlib.sha256(body).digest() != hashlib.sha256(asset.read_bytes()).digest():
                raise RuntimeError('Asset mismatch '+asset.name)
    check('All built assets match files', True, assets=len([p for p in assets if p.is_file()]))
    api('/api/auth/access', {'accessCode': environment['DEMO_ACCESS_CODE']})
    api('/api/auth/login', {'username': environment['DEMO_LOGIN'], 'password': environment['DEMO_PASSWORD'], 'remember': False})
    logged_in = True
    account = api('/api/auth/me')
    check('Retained business account login', bool(account))
    persons = api('/api/salespersons')
    if isinstance(persons, dict):
        persons = persons.get('items', persons.get('salespersons', []))
    expected_persons = [p for p in before['salespersons'] if str(p['id']) != 'manager' and p.get('status', 'ACTIVE') != 'DELETED']
    check('Retained salesperson readback', {str(p['id']) for p in persons} == {str(p['id']) for p in expected_persons}, count=len(persons), managerExcludedByApi=True)
    for market in ['MACAU', 'HONGKONG']:
        orders = api('/api/bets/tema?lotteryCode='+market+'&allSalespeople=true&pageSize=50')
        internal = 'MACAU' if market == 'MACAU' else 'HONGKONG'
        expected = [r for r in before['orders'] if r.get('lotteryCode') == internal and r.get('status') not in ['DELETED', 'CANCELLED', 'REMOVED']]
        # Runtime may retain an external market alias in old orders.
        if internal == 'HONGKONG':
            expected = [r for r in before['orders'] if r.get('lotteryCode') in ['HONGKONG', 'HONG_KONG'] and r.get('status') not in ['DELETED', 'CANCELLED', 'REMOVED']]
        check('Order listing reachable '+market, isinstance(orders.get('items'), list), returned=orders.get('total'))
    api('/api/auth/logout', {})
    logged_in = False
    check('Business logout clears own session', request('/api/auth/me')[0] == 401)
    api('/api/admin/auth/login', {'username': environment['DEMO_ADMIN_LOGIN'], 'password': environment['DEMO_ADMIN_PASSWORD']})
    admin_in = True
    check('Retained administrator login', bool(api('/api/admin/auth/me')))
    api('/api/admin/auth/logout', {})
    admin_in = False
    after = json.loads(Path(environment['DFH_STATE_PATH']).read_text(encoding='utf-8'))
    allowed = {'sessions', 'gateSessions', 'rememberedSessions', 'devices', 'clientDevices', 'authAttempts', 'identity', 'adminSessions', 'adminCredentials', 'adminAuthAttempts', 'lastLoginAt', 'lastActiveAt'}
    changed = [key for key in set(before)|set(after) if before.get(key) != after.get(key)]
    unexpected = [key for key in changed if key not in allowed]
    check('No business data changed', not unexpected, changedAuthKeys=changed, unexpectedKeys=unexpected)
    check('All existing orders preserved exactly', before['orders'] == after['orders'], count=len(after['orders']))
    check('All existing feedback preserved exactly', before['feedback'] == after['feedback'], count=len(after['feedback']))
    report['passed'] = True
finally:
    if logged_in:
        try:
            api('/api/auth/logout', {})
        except Exception:
            pass
    if admin_in:
        try:
            api('/api/admin/auth/logout', {})
        except Exception:
            pass
    report.setdefault('passed', False)
    (RUN/'verification.json').write_text(json.dumps(report, ensure_ascii=False, indent=2)+'\n', encoding='utf-8')
