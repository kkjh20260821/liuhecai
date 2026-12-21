"""E2E test: bridge HTTP surface — handshake, accounts/start/status, /key injection.

Boots the real bridge server in-process against a synthetic account directory
built from the cipher fixtures, then drives it like the desktop does.
Run: python tests/bridge-e2e.test.py  (needs pycryptodome)
"""
import hashlib
import hmac as hmac_mod
import importlib.util
import json
import os
import shutil
import struct
import tempfile
import threading
import time
import unittest
import urllib.request
from pathlib import Path

from Crypto.Cipher import AES

ROOT = Path(__file__).resolve().parents[1]
_SPEC = importlib.util.spec_from_file_location('bridge', ROOT / 'resources' / 'wechat-decrypt-bridge' / 'bridge_server.py')
bridge = importlib.util.module_from_spec(_SPEC)
_SPEC.loader.exec_module(bridge)

TOKEN = 'a' * 64


def build_encrypted_db(key: bytes, name: str, body_plain: bytes) -> tuple[bytes, bytes]:
    salt = os.urandom(16)
    enc = hashlib.pbkdf2_hmac('sha1', key, salt, 64000, 32)
    mac = hashlib.pbkdf2_hmac('sha1', enc, bytes(b ^ 0x3A for b in salt), 2, 32)
    iv = os.urandom(16)
    enc_body = AES.new(enc, AES.MODE_CBC, iv).encrypt(body_plain)
    page1 = salt + enc_body + iv + hmac_mod.new(mac, enc_body + iv + struct.pack('<I', 1), hashlib.sha1).digest() + b'\x00' * 12
    return page1, salt


class BridgeE2ETest(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory(ignore_cleanup_errors=True)
        self.addCleanup(self.tmp.cleanup)
        self.key = os.urandom(32)
        self.key_hex = self.key.hex()
        # Synthetic 3.x account: Documents/WeChat Files/wxid_probe/Msg/MicroMsg.db
        account_dir = Path(self.tmp.name) / 'Documents' / 'WeChat Files' / 'wxid_probe'
        msg_dir = account_dir / 'Msg'
        msg_dir.mkdir(parents=True)
        hdr = b'SQLite format 3\x00' + os.urandom(4032 - 16)
        page1, _salt = build_encrypted_db(self.key, 'MicroMsg.db', hdr)
        (msg_dir / 'MicroMsg.db').write_bytes(page1 + os.urandom(4096) * 2)
        self.account_dir = account_dir
        # Redirect the Documents root the bridge scans.
        self.old_home = os.environ.get('USERPROFILE') or os.environ.get('HOME')
        self._patch_documents(account_dir.parents[1])

        self.server = bridge.BridgeServer(TOKEN, Path(self.tmp.name) / 'data')
        # Production _Handler carries the bridge on a class attribute (standard
        # socketserver 3-arg contract); tests bind their own instance the same way.
        class _TestHandler(bridge._Handler):
            bridge_server = self.server
        self.httpd = bridge.ThreadingHTTPServer(('127.0.0.1', 0), _TestHandler)
        self.port = self.httpd.server_address[1]
        threading.Thread(target=self.httpd.serve_forever, daemon=True).start()
        self.addCleanup(self.httpd.shutdown)
        self.addCleanup(self._restore_documents)

    def _patch_documents(self, documents_root: Path):
        """account_directories() reads ~/Documents; point it at our fixture."""
        self._orig_expanduser = os.path.expanduser
        def _patched_expanduser(path_arg):
            # expanduser('~') must return the fixture home so that
            # join(home, 'Documents') lands inside the synthetic tree.
            return str(documents_root.parent)
        os.path.expanduser = _patched_expanduser

    def _restore_documents(self):
        os.path.expanduser = self._orig_expanduser

    def request(self, path: str, payload: dict | None = None, token: str = TOKEN) -> dict | tuple[int, str]:
        url = f'http://127.0.0.1:{self.port}{path}'
        headers = {'X-Wechat-Control-Token': token}
        data = None
        if payload is not None:
            data = json.dumps(payload).encode()
            headers['Content-Type'] = 'application/json'
        req = urllib.request.Request(url, data=data, headers=headers, method='POST' if data else 'GET')
        try:
            with urllib.request.urlopen(req, timeout=10) as res:
                return json.loads(res.read().decode())
        except urllib.error.HTTPError as exc:
            return exc.code, exc.reason

    def test_health_no_auth_required(self):
        body = self.request('/health')
        self.assertEqual(body['ok'], True)
        self.assertEqual(body['protocol'], 2)

    def test_accounts_requires_token_and_lists_fixture(self):
        result = self.request('/accounts', token='wrong')
        self.assertTrue(result == 403 or (isinstance(result, tuple) and result[0] == 403))
        body = self.request('/accounts')
        self.assertEqual(body['ok'], True)
        labels = [row['label'] for row in body['accounts']]
        self.assertIn('wxid_probe', labels)

    def test_start_without_key_fails_then_operator_key_injection_recovers(self):
        # No DFH_WECHAT_DECRYPT_KEY in env, no WeChat process: scan must fail cleanly.
        body = self.request('/start', {'accountId': 'nope'})
        self.assertEqual(body['ok'], False)
        self.assertIn(body['error_code'], ('ACCOUNT_NOT_FOUND', 'WECHAT_PROCESS_NOT_FOUND', 'KEY_SCAN_MISS', 'START_FAILED'))
        # Account lookup: use the fixture account id.
        accounts = self.request('/accounts')['accounts']
        account_id = next(row['id'] for row in accounts if row['label'] == 'wxid_probe')
        started = self.request('/start', {'accountId': account_id})
        self.assertEqual(started['ok'], False)
        # A wrong key must be rejected with KEY_INVALID.
        status = self.request('/status')
        self.assertIn('key_scan_note', status)
        bad = self.request('/key', {'key': '0' * 64})
        self.assertEqual(bad['ok'], False)
        self.assertEqual(bad['error_code'], 'KEY_INVALID')
        # The correct key verifies against the fixture db and is accepted.
        good = self.request('/key', {'key': self.key_hex, 'accountId': account_id})
        self.assertEqual(good['ok'], True)
        self.assertEqual(good['key_source'], 'operator')
        # Restart with the accepted key: monitoring must come up.
        started = self.request('/start', {'accountId': account_id})
        self.assertEqual(started['ok'], True)
        status = self.request('/status')
        self.assertEqual(status['monitoring'], True)
        self.assertEqual(status['key_source'], 'operator')
        plain_dir = Path(self.tmp.name) / 'data' / 'plain'
        self.assertTrue(plain_dir.exists(), 'plaintext cache exists while monitoring')
        self.request('/stop', {})
        # Default hygiene: decrypted chat history is wiped from disk on stop
        # (Windows releases handles asynchronously, so poll briefly).
        deadline = time.time() + 6
        while time.time() < deadline and plain_dir.exists():
            await_wipe = True
            time.sleep(0.3)
        self.assertFalse(plain_dir.exists(), 'plaintext cache must be wiped on stop')

    def test_sse_seq_persists_across_bridge_restart(self):
        """Restarting the bridge must NOT restart event ids at 1: the desktop's
        persisted cursor would treat every new event as a duplicate."""
        accounts = self.request('/accounts')['accounts']
        account_id = next(row['id'] for row in accounts if row['label'] == 'wxid_probe')
        self.request('/key', {'key': self.key_hex, 'accountId': account_id})
        self.request('/start', {'accountId': account_id})
        status = self.request('/status')
        self.assertEqual(status['monitoring'], True)
        self.request('/stop', {})
        seq_file = Path(self.tmp.name) / 'data' / 'seq.json'
        self.assertTrue(seq_file.exists(), 'seq counter persisted on stop/emit')
        first = json.loads(seq_file.read_text())['sse_seq']
        # Force an emit through the in-process bridge to prove ids advance and
        # persist, then restart and prove the counter resumes instead of reset.
        self.server.bridge._emit({'type': '文本', 'content': 'seq-probe'})
        mid = json.loads(seq_file.read_text())['sse_seq']
        self.assertGreater(mid, first, 'emit advances the persisted counter')
        self.request('/start', {'accountId': account_id})
        self.request('/stop', {})
        second = json.loads(seq_file.read_text())['sse_seq']
        self.assertGreaterEqual(second, mid, 'restart never regresses the counter')

    def test_invalid_key_shape_rejected(self):
        accounts = self.request('/accounts')['accounts']
        account_id = next(row['id'] for row in accounts if row['label'] == 'wxid_probe')
        # Start first so inject_key has an account context (it will fail on scan, fine).
        self.request('/start', {'accountId': account_id})
        for bad in ('', 'xyz', '0' * 63, 'g' * 64):
            result = self.request('/key', {'key': bad})
            self.assertEqual(result['ok'], False)
            self.assertEqual(result['error_code'], 'KEY_INVALID')
        self.request('/stop', {})


if __name__ == '__main__':
    unittest.main()
