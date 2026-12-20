"""Local login plus reward GET checks; never writes business or wallet records."""
import datetime
import hashlib
import http.cookiejar
import json
import os
import pathlib
import urllib.error
import urllib.request

root = pathlib.Path(__file__).resolve().parents[2]
state_path = root / 'backend/runtime/preview-final-20261125.json'
before = json.loads(state_path.read_text(encoding='utf-8-sig'))
base = 'http://127.0.0.1:8896'
jar = http.cookiejar.CookieJar()
opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar))

def call(path, body=None):
    request = urllib.request.Request(base + path, data=None if body is None else json.dumps(body).encode(),
        headers={'Content-Type': 'application/json', 'Accept': 'application/json'})
    with opener.open(request, timeout=10) as response:
        payload = json.load(response)
        assert response.status == 200 and payload['code'] == '0', path
        return payload['data']

for path in ('/api/invites', '/api/invites/rewards', '/api/invites/rewards-ledger'):
    try:
        urllib.request.urlopen(base + path, timeout=10)
        raise AssertionError('Anonymous request succeeded: ' + path)
    except urllib.error.HTTPError as error:
        assert error.code == 401, path

logged_in = False
try:
    call('/api/auth/access', {'accessCode': os.getenv('DEMO_ACCESS_CODE', 'local-demo-gate')})
    call('/api/auth/login', {'username': os.getenv('DEMO_LOGIN', 'demo@example.test'), 'password': os.getenv('DEMO_PASSWORD', 'ChangeMe_12345')})
    logged_in = True
    entries = call('/api/invites/rewards')
    ledger = call('/api/invites/rewards-ledger?page=1')
    assert isinstance(entries, list) and ledger['total'] == len(entries)
    assert [row['id'] for row in ledger['items']] == [row['id'] for row in entries[:10]]
    assert isinstance(ledger['walletAmount'], str)
    assert all('ownerId' not in row for row in entries)
    accounts = call('/api/invites')
    assert accounts['complete'] is True and isinstance(accounts['items'], list)
    assert len(accounts['items']) == accounts['summary']['invitedCount'] + 1
    assert accounts['items'][0]['id'] == accounts['self']['id']
    assert all(row['parentId'] == accounts['self']['id'] for row in accounts['items'][1:])
    legacy_accounts = call('/api/invites?page=1')
    assert legacy_accounts['page'] == 1 and len(legacy_accounts['items']) <= 10
    organization = call('/api/invites/rebates')
    assert isinstance(organization['items'], list)
    assert all(isinstance(row.get('editable'), bool) for row in organization['items'])
finally:
    if logged_in:
        call('/api/auth/logout', {})

after = json.loads(state_path.read_text(encoding='utf-8-sig'))
auth_keys = {'gateSessions', 'sessions', 'devices', 'clientDevices', 'authAttempts', 'identity'}
business_before = {key: value for key, value in before.items() if key not in auth_keys}
business_after = {key: value for key, value in after.items() if key not in auth_keys}
assert business_before == business_after, 'Business state changed during read-only probe'
evidence = {'observedAt': datetime.datetime.now(datetime.timezone.utc).isoformat(), 'base': base,
    'scope': 'Local authentication, reward GETs and logout; no source request or business mutation',
    'anonymousStatus': 401, 'array': {'status': 200, 'bareArray': True, 'count': len(entries)},
    'ledger': {'status': 200, 'pageSize': 10, 'page': ledger['page'], 'total': ledger['total'], 'walletMetadataPresent': True},
    'rebateOrganization': {'status': 200, 'nodeCount': len(organization['items']), 'allCapabilityFlagsBoolean': True,
        'scope': 'Existing local nodes only; an empty list does not prove nonempty source editability policy'},
    'invitationSnapshot': {'status': 200, 'complete': True, 'accountCount': len(accounts['items']),
        'directCount': accounts['summary']['invitedCount'], 'legacyPageStatus': 200,
        'scope': 'Current local account only; nonempty source policy remains unverified'},
    'preservedBusinessKeyCount': len(business_before),
    'preservedCounts': {key: len(after.get(key, [])) for key in ('orders', 'salespersons', 'feedback')}, 'loggedOut': True}
with urllib.request.urlopen('http://127.0.0.1:5180/src/views/RewardsView.vue', timeout=10) as response:
    module = response.read()
    text = module.decode('utf-8')
    assert all(marker in text for marker in ['saveRebate', 'canSaveRebate', 'rateDrafts', '保存比例'])
    assert all(marker in text for marker in ['invitationSnapshot', 'turnInvitationPage', 'applyInvitationView'])
    assert "edit('rate'" not in text
    evidence['servedInlineRebate'] = {'status': response.status, 'sha256': hashlib.sha256(module).hexdigest()}
    evidence['servedClientInvitationPagination'] = True
(root / 'docs/verification/rewards-transport-preview-2026-11-27.json').write_text(json.dumps(evidence, indent=2) + '\n', encoding='utf-8')
print(json.dumps(evidence))
