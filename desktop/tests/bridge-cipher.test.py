"""Cipher-layer round-trip tests for bridge_server.py (channel B).

Builds synthetic SQLCipher-style encrypted databases for both generations,
then exercises verify_key / decrypt_database / apply_wal against the bridge.
Run: python tests/bridge-cipher.test.py  (needs pycryptodome)
"""
import hashlib
import hmac
import importlib.util
import json
import os
import struct
import tempfile
import unittest
from unittest.mock import patch
from pathlib import Path

from Crypto.Cipher import AES

_SPEC = importlib.util.spec_from_file_location('bridge', Path(__file__).resolve().parents[1] / 'resources' / 'wechat-decrypt-bridge' / 'bridge_server.py')
bridge = importlib.util.module_from_spec(_SPEC)
_SPEC.loader.exec_module(bridge)


def build_gen(key: bytes, name: str):
    salt = os.urandom(16)
    algo = {'3': 'sha1', '4': 'sha512'}[name]
    enc = hashlib.pbkdf2_hmac(algo, key, salt, {'3': 64000, '4': 256000}[name], 32)
    mac = hashlib.pbkdf2_hmac(algo, enc, bytes(b ^ 0x3A for b in salt), 2, 32)
    hm = getattr(hashlib, algo)
    hmac_len, pad = {'3': (20, 12), '4': (64, 0)}[name]
    page1_body = 4096 - 16 - 16 - hmac_len - pad   # 4032 / 4000
    page_body = 4096 - 16 - hmac_len - pad         # 4048 / 4016

    def mk(pgno: int, plain: bytes) -> bytes:
        iv = os.urandom(16)
        enc_body = AES.new(enc, AES.MODE_CBC, iv).encrypt(plain)
        page = enc_body + iv + hmac.new(mac, enc_body + iv + struct.pack('<I', pgno), hm).digest() + b'\x00' * pad
        assert len(page) == 4096
        return page

    def mk1(plain: bytes) -> bytes:
        iv = os.urandom(16)
        enc_body = AES.new(enc, AES.MODE_CBC, iv).encrypt(plain)
        return salt + enc_body + iv + hmac.new(mac, enc_body + iv + struct.pack('<I', 1), hm).digest() + b'\x00' * pad

    return salt, mk, mk1, page1_body, page_body


def build_raw_4x(key: bytes):
    """Weixin 4.x WCDB: 32-byte AES key is used directly; HMAC uses 2-iter PBKDF2."""
    salt = os.urandom(16)
    mac = hashlib.pbkdf2_hmac('sha512', key, bytes(b ^ 0x3A for b in salt), 2, 32)
    p1len, pblen = 4000, 4016

    def mk(pgno: int, plain: bytes) -> bytes:
        iv = os.urandom(16)
        enc_body = AES.new(key, AES.MODE_CBC, iv).encrypt(plain)
        page = enc_body + iv + hmac.new(mac, enc_body + iv + struct.pack('<I', pgno), hashlib.sha512).digest()
        assert len(page) == 4096
        return page

    def mk1(plain: bytes) -> bytes:
        iv = os.urandom(16)
        enc_body = AES.new(key, AES.MODE_CBC, iv).encrypt(plain)
        return salt + enc_body + iv + hmac.new(mac, enc_body + iv + struct.pack('<I', 1), hashlib.sha512).digest()

    return salt, mk, mk1, p1len, pblen


class BridgeCipherTest(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.key = os.urandom(32)

    def test_win32_api_uses_pointer_sized_module_handles(self):
        if bridge.kernel32 is None:
            self.skipTest('Win32 APIs are unavailable on this platform')
        self.assertEqual(bridge.psapi.GetModuleInformation.argtypes[1], bridge.ctypes.c_void_p)
        self.assertEqual(bridge.psapi.GetModuleFileNameExW.argtypes[1], bridge.ctypes.c_void_p)
        self.assertEqual(bridge.kernel32.ReadProcessMemory.argtypes[1], bridge.ctypes.c_void_p)
        # Typical 64-bit image bases must remain representable as pointers.
        address = 0x00007FF612345678
        self.assertEqual(bridge.ctypes.c_void_p(address).value, address)

    def test_4x_module_only_scan_is_incomplete_not_nonresident(self):
        class FakeReader:
            def __init__(self, pid): self.pid, self.handle, self.open_error = pid, True, 0
            def module_range(self, _name): return (0x1000, 0x2000) if self.pid == 1 else None
            def regions(self, _start, _end):
                if self.pid == 1: yield 0x1000, 0x2000
            def read_chunks(self, start, _end): yield start, b'no legacy cache here'
            def all_readable_regions(self): return iter(())
            def close(self): pass

        instance = bridge.Bridge(self.tmp.name)
        with patch.object(bridge, 'enumerate_pids', return_value=[1, 2]), \
             patch.object(bridge, 'MemoryReader', FakeReader), \
             patch.dict(os.environ, {'DFH_WECHAT_DECRYPT_FULL_SCAN': '0'}):
            instance._scan_key({'generation': '4x'}, 'unused.db')
        self.assertEqual(instance.scan_code, 'KEY_SCAN_INCOMPLETE')
        self.assertFalse(instance.scan_details['pids'][0]['full_scan'])
        self.assertEqual(instance.scan_details['pids'][0]['private_regions'], 0)
        self.assertTrue(instance.scan_details['pids'][1]['module_error'])
        self.assertIn('不能判断', instance.scan_note)

    def test_4x_default_scan_runs_bounded_private_memory(self):
        class FakeReader:
            def __init__(self, pid): self.pid, self.handle, self.open_error = pid, True, 0
            def module_range(self, _name): return (0x1000, 0x2000) if self.pid == 1 else None
            def regions(self, _start, _end):
                if self.pid == 1: yield 0x1000, 0x2000
            def read_chunks(self, start, _end): yield start, b'no legacy cache here'
            def all_readable_regions(self):
                if self.pid == 1: yield 0x3000, 0x4000, 0x20000
            def close(self): pass

        instance = bridge.Bridge(self.tmp.name)
        with patch.object(bridge, 'enumerate_pids', return_value=[1, 2]), \
             patch.object(bridge, 'MemoryReader', FakeReader), \
             patch.dict(os.environ, {}, clear=False):
            os.environ.pop('DFH_WECHAT_DECRYPT_FULL_SCAN', None)
            instance._scan_key({'generation': '4x'}, 'unused.db')
        self.assertEqual(instance.scan_code, 'KEY_CACHE_NOT_FOUND')
        self.assertTrue(instance.scan_details['pids'][0]['full_scan'])
        self.assertTrue(instance.scan_details['pids'][0]['private_scan_complete'])
        self.assertEqual(instance.scan_details['pids'][0]['private_regions'], 1)

    def test_4x_raw_hmac_matches_wcdb_without_passphrase_kdf(self):
        salt, mk, mk1, p1len, pblen = build_raw_4x(self.key)
        hdr = b'SQLite format 3\x00' + os.urandom(p1len - 16)
        db = os.path.join(self.tmp.name, 'message_0.db')
        with open(db, 'wb') as handle:
            handle.write(mk1(hdr) + mk(2, os.urandom(pblen)))
        self.assertEqual(bridge.verify_key_any(bridge.PROFILE_4X, self.key, db), 'raw')
        self.assertTrue(bridge.verify_key(bridge.PROFILE_4X, self.key, db, raw=True))
        self.assertFalse(bridge.verify_key(bridge.PROFILE_4X, self.key, db, raw=False))
        out = os.path.join(self.tmp.name, 'message_0-plain.db')
        self.assertTrue(bridge.decrypt_database(bridge.PROFILE_4X, self.key, db, out, raw=True))
        self.assertEqual(open(out, 'rb').read()[:16], b'SQLite format 3\x00')

    def test_4x_salt_anchor_recovers_adjacent_key(self):
        salt, _mk, mk1, p1len, _pblen = build_raw_4x(self.key)
        hdr = b'SQLite format 3\x00' + os.urandom(p1len - 16)
        db = os.path.join(self.tmp.name, 'message_0.db')
        with open(db, 'wb') as handle:
            handle.write(mk1(hdr))
        blob = b'pad' + self.key + salt + b'tail'

        class FakeReader:
            def __init__(self, pid): self.pid, self.handle, self.open_error = pid, True, 0
            def module_range(self, _name): return (0x1000, 0x2000)
            def regions(self, _start, _end): yield 0x1000, 0x2000
            def read_chunks(self, start, _end): yield start, blob
            def all_readable_regions(self): yield 0x3000, 0x4000, 0x20000
            def read(self, _address, _size): return None
            def close(self): pass

        instance = bridge.Bridge(self.tmp.name)
        with patch.object(bridge, 'enumerate_pids', return_value=[1]), \
             patch.object(bridge, 'MemoryReader', FakeReader), \
             patch.dict(os.environ, {}, clear=False):
            os.environ.pop('DFH_WECHAT_DECRYPT_FULL_SCAN', None)
            instance._scan_key({'generation': '4x'}, db)
        self.assertEqual(instance.scan_code, 'KEY_FOUND')
        self.assertEqual(instance.key_hex, self.key.hex())
        self.assertGreaterEqual(instance.scan_details['pids'][0]['salt_hits'], 1)

    def test_4x_xor_masked_x96_blob_is_recovered(self):
        salt, _mk, mk1, p1len, _pblen = build_raw_4x(self.key)
        hdr = b'SQLite format 3\x00' + os.urandom(p1len - 16)
        db = os.path.join(self.tmp.name, 'message_0.db')
        with open(db, 'wb') as handle:
            handle.write(mk1(hdr))
        plain = b"x'" + (self.key.hex() + salt.hex()).encode() + b"'"
        blob = bytes(b ^ bridge.WCDB_CIPHER_XOR_MASK[i % 32] for i, b in enumerate(plain))
        recovered = bridge.recover_xor_x96(b'zz' + blob + b'yy', salt)
        self.assertEqual(recovered, self.key)

        class FakeReader:
            def __init__(self, pid): self.pid, self.handle, self.open_error = pid, True, 0
            def module_range(self, _name): return (0x1000, 0x2000)
            def regions(self, _start, _end): yield 0x1000, 0x2000
            def read_chunks(self, start, _end): yield start, blob
            def all_readable_regions(self): yield 0x3000, 0x4000, 0x20000
            def close(self): pass

        instance = bridge.Bridge(self.tmp.name)
        with patch.object(bridge, 'enumerate_pids', return_value=[1]), \
             patch.object(bridge, 'MemoryReader', FakeReader), \
             patch.dict(os.environ, {}, clear=False):
            os.environ.pop('DFH_WECHAT_DECRYPT_FULL_SCAN', None)
            instance._scan_key({'generation': '4x'}, db)
        self.assertEqual(instance.scan_code, 'KEY_FOUND')
        self.assertEqual(instance.key_hex, self.key.hex())
        self.assertGreaterEqual(instance.scan_details['pids'][0]['xor_hits'], 1)

    def test_4x_private_heap_cache_is_verified(self):
        key = self.key
        cache = b"x'" + (key.hex() + os.urandom(16).hex()).encode() + b"'"
        class FakeReader:
            def __init__(self, pid): self.pid, self.handle, self.open_error = pid, True, 0
            def module_range(self, _name): return (0x1000, 0x2000)
            def regions(self, _start, _end): yield 0x1000, 0x2000
            def read_chunks(self, start, _end):
                yield start, cache if start == 0x3000 else b'no cache in module'
            def all_readable_regions(self):
                yield 0x3000, 0x4000, 0x20000
            def close(self): pass

        instance = bridge.Bridge(self.tmp.name)
        with patch.object(bridge, 'enumerate_pids', return_value=[1]), \
             patch.object(bridge, 'MemoryReader', FakeReader), \
             patch.object(bridge, 'verify_key', return_value=True), \
             patch.dict(os.environ, {}, clear=False):
            os.environ.pop('DFH_WECHAT_DECRYPT_FULL_SCAN', None)
            instance._scan_key({'generation': '4x'}, 'unused.db')
        self.assertEqual(instance.scan_code, 'KEY_FOUND')
        self.assertEqual(instance.key_hex, key.hex())
        self.assertEqual(instance.key_source, 'memory-scan')

    def test_4x_completed_bounded_scan_reports_cache_not_found_without_claiming_absence(self):
        class FakeReader:
            def __init__(self, pid): self.pid, self.handle, self.open_error = pid, True, 0
            def module_range(self, _name): return (0x1000, 0x2000) if self.pid == 1 else None
            def regions(self, _start, _end):
                if self.pid == 1: yield 0x1000, 0x2000
            def read_chunks(self, start, _end): yield start, b'no legacy cache here'
            def all_readable_regions(self):
                if self.pid == 1: yield 0x3000, 0x4000, 0x20000
            def close(self): pass

        instance = bridge.Bridge(self.tmp.name)
        with patch.object(bridge, 'enumerate_pids', return_value=[1, 2]), \
             patch.object(bridge, 'MemoryReader', FakeReader), \
             patch.dict(os.environ, {'DFH_WECHAT_DECRYPT_FULL_SCAN': '1'}):
            instance._scan_key({'generation': '4x'}, 'unused.db')
        self.assertEqual(instance.scan_code, 'KEY_CACHE_NOT_FOUND')
        self.assertTrue(instance.scan_details['pids'][0]['private_scan_complete'])
        self.assertEqual(instance.scan_details['pids'][1]['private_regions'], 0)
        self.assertIn('不能据此断言', instance.scan_note)

    def test_both_generations_verify_decrypt(self):
        for name, profile in (('3', bridge.PROFILE_3X), ('4', bridge.PROFILE_4X)):
            salt, mk, mk1, p1len, pblen = build_gen(self.key, name)
            hdr = b'SQLite format 3\x00' + os.urandom(p1len - 16)
            page1 = mk1(hdr)
            p2_plain, p3_plain = os.urandom(pblen), os.urandom(pblen)
            db = os.path.join(self.tmp.name, f'{name}.db')
            with open(db, 'wb') as handle:
                handle.write(page1 + mk(2, p2_plain) + mk(3, p3_plain))
            self.assertTrue(bridge.verify_key(profile, self.key, db), f'{name} verify')
            self.assertFalse(bridge.verify_key(profile, os.urandom(32), db), f'{name} wrong key accepted')
            out = os.path.join(self.tmp.name, f'{name}-plain.db')
            self.assertTrue(bridge.decrypt_database(profile, self.key, db, out))
            blob = open(out, 'rb').read()
            self.assertEqual(blob[:16], b'SQLite format 3\x00', f'{name} header rebuilt')
            self.assertEqual(blob[16:16 + len(hdr)], hdr, f'{name} page1 payload')
            self.assertEqual(blob[4096:4096 + pblen], p2_plain, f'{name} page2')
            self.assertEqual(blob[8192:8192 + pblen], p3_plain, f'{name} page3')

    def test_wal_merge_and_generation_cutoff(self):
        salt, mk, mk1, p1len, pblen = build_gen(self.key, '3')
        page1 = mk1(b'SQLite format 3\x00' + os.urandom(p1len - 16))
        db = os.path.join(self.tmp.name, 'MicroMsg.db')
        with open(db, 'wb') as handle:
            handle.write(page1 + os.urandom(4096) + os.urandom(4096))
        out = os.path.join(self.tmp.name, 'plain.db')
        self.assertTrue(bridge.decrypt_database(bridge.PROFILE_3X, self.key, db, out))
        salt1 = struct.unpack('>I', os.urandom(4))[0]
        salt2 = struct.unpack('>I', os.urandom(4))[0]
        wal_hdr = struct.pack('>8I', 0x377F0682, 0, 4096, 1, salt1, salt2, 0, 0)
        p2b, p3b = os.urandom(pblen), os.urandom(pblen)
        frames = (
            struct.pack('>IIIIII', 2, 0, salt1, salt2, 0, 0) + mk(2, p2b)
            + struct.pack('>IIIIII', 3, 4, salt1, salt2, 0, 0) + mk(3, p3b)
        )
        ns1 = struct.unpack('>I', os.urandom(4))[0]
        ns2 = struct.unpack('>I', os.urandom(4))[0]
        next_gen = struct.pack('>IIIIII', 2, 0, ns1, ns2, 0, 0) + os.urandom(4096)
        wal = os.path.join(self.tmp.name, 'MicroMsg.db-wal')
        with open(wal, 'wb') as handle:
            handle.write(wal_hdr + frames + next_gen)
        applied = bridge.apply_wal(bridge.PROFILE_3X, self.key, wal, out)
        blob = open(out, 'rb').read()
        self.assertEqual(applied, 2)
        self.assertEqual(blob[4096:4096 + pblen], p2b)
        self.assertEqual(blob[8192:8192 + pblen], p3b)

    def test_4x_plain_cache_message_db_is_polled(self):
        self.assertTrue(bridge.is_message_db_file('db_storage_message_message_0.db'))
        self.assertTrue(bridge.is_message_db_file('Msg_MicroMsg.db'))
        self.assertFalse(bridge.is_message_db_file('db_storage_message_message_0.db-wal'))
        self.assertFalse(bridge.is_message_db_file('db_storage_message_message_resource.db'))
        self.assertFalse(bridge.is_message_db_file('db_storage_message_message_fts.db'))
        self.assertFalse(bridge.is_message_db_file('db_storage_contact_contact.db'))
        self.assertFalse(bridge.is_message_db_file('db_storage_chatbot_chatbot_message.db'))

    def test_poll_4x_emits_from_flattened_message_db(self):
        import sqlite3
        work = Path(self.tmp.name) / 'plain'
        work.mkdir()
        db = work / 'db_storage_message_message_0.db'
        conn = sqlite3.connect(db)
        conn.execute('CREATE TABLE Name2Id (user_name TEXT, is_session INTEGER)')
        conn.execute('INSERT INTO Name2Id(rowid, user_name, is_session) VALUES (1, ?, 0)', ('wxid_self',))
        conn.execute('INSERT INTO Name2Id(rowid, user_name, is_session) VALUES (2, ?, 1)', ('56414726363@chatroom',))
        conn.execute('CREATE TABLE Msg_abc (local_id INTEGER, server_id INTEGER, local_type INTEGER, real_sender_id INTEGER, create_time INTEGER, message_content TEXT, WCDB_CT_message_content INTEGER)')
        conn.execute('INSERT INTO Msg_abc VALUES (12, 2345902826412371464, 1, 1, 1797585801, ?, 0)', ('各10',))
        conn.commit()
        conn.close()
        instance = bridge.Bridge(self.tmp.name)
        instance.work_dir = str(work)
        instance.account = {'generation': '4x', 'label': 'wxid_self_e228'}
        instance.rooms = {'56414726363@chatroom': '测试群号'}
        emitted = []
        instance._emit = emitted.append
        instance._poll_messages()
        self.assertEqual(len(emitted), 1)
        self.assertEqual(emitted[0]['content'], '各10')
        self.assertEqual(emitted[0]['username'], '56414726363@chatroom')
        self.assertEqual(emitted[0]['sender_id'], 'wxid_self')
        self.assertEqual(emitted[0]['chat_profile'], '测试群号')

    def test_decode_wx_text_accepts_utf8_and_zstd_blobs(self):
        self.assertEqual(bridge.decode_wx_text(None), '')
        self.assertEqual(bridge.decode_wx_text(' 测试群号 '), '测试群号')
        self.assertEqual(bridge.decode_wx_text('测试群号'.encode('utf-8')), '测试群号')
        try:
            import zstandard
        except ImportError:
            self.skipTest('zstandard unavailable')
        packed = zstandard.ZstdCompressor().compress('测试群号'.encode('utf-8'))
        self.assertEqual(bridge.decode_wx_text(packed), '测试群号')
        self.assertEqual(bridge.decode_wx_text(b'\x00' + packed), '测试群号')

    def test_4x_contact_blob_and_chat_room_fill_rooms(self):
        import sqlite3
        work = Path(self.tmp.name) / 'plain'
        work.mkdir()
        contact = work / 'db_storage_contact_contact.db'
        conn = sqlite3.connect(contact)
        conn.execute('CREATE TABLE contact (id INTEGER, username TEXT, nick_name BLOB, remark TEXT)')
        conn.execute('CREATE TABLE chat_room (id INTEGER, username TEXT, owner TEXT, ext_buffer BLOB)')
        conn.execute('INSERT INTO contact VALUES (1, ?, ?, ?)',
                     ('1234567890@chatroom', '测试群号'.encode('utf-8'), ''))
        conn.execute('INSERT INTO contact VALUES (2, ?, ?, ?)',
                     ('wxid_member', '成员甲'.encode('utf-8'), '备注甲'))
        conn.execute('INSERT INTO chat_room VALUES (1, ?, ?, ?)',
                     ('1234567890@chatroom', 'wxid_owner', b'\x00'))
        conn.commit()
        conn.close()
        session = work / 'db_storage_session_session.db'
        conn = sqlite3.connect(session)
        conn.execute('CREATE TABLE SessionTable (username TEXT, last_sender_display_name TEXT)')
        conn.execute('INSERT INTO SessionTable VALUES (?, ?)', ('1234567890@chatroom', '成员甲'))
        conn.commit()
        conn.close()
        instance = bridge.Bridge(self.tmp.name)
        instance.work_dir = str(work)
        instance._load_contacts()
        self.assertEqual(instance.rooms.get('1234567890@chatroom'), '测试群号')
        self.assertEqual(instance.contacts.get('wxid_member'), '成员甲')
        rooms = [{"group_id": bridge.decode_wx_text(room), "group_name": bridge.decode_wx_text(name)}
                 for room, name in instance.rooms.items()
                 if str(room).endswith('@chatroom') and bridge.decode_wx_text(name)]
        self.assertEqual(rooms, [{'group_id': '1234567890@chatroom', 'group_name': '测试群号'}])
        json.dumps({"ok": True, "rooms": rooms}, ensure_ascii=False)

    def test_4x_key_map_keeps_per_account_paths(self):
        live_key, other_key = os.urandom(32), os.urandom(32)
        live_salt, live_mk, live_mk1, live_p1len, _ = build_raw_4x(live_key)
        other_salt, other_mk, other_mk1, other_p1len, _ = build_raw_4x(other_key)
        live_dir = Path(self.tmp.name) / 'xwechat_files' / 'wxid_live_1' / 'db_storage'
        other_dir = Path(self.tmp.name) / 'xwechat_files' / 'wxid_old_1' / 'db_storage'
        live_contact = live_dir / 'contact' / 'contact.db'
        other_contact = other_dir / 'contact' / 'contact.db'
        live_msg = live_dir / 'message' / 'message_0.db'
        other_msg = other_dir / 'message' / 'message_0.db'
        for path, mk1, p1len in (
            (live_contact, live_mk1, live_p1len), (live_msg, live_mk1, live_p1len),
            (other_contact, other_mk1, other_p1len), (other_msg, other_mk1, other_p1len),
        ):
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_bytes(mk1(b'SQLite format 3\x00' + os.urandom(p1len - 16)))
        os.utime(live_msg, None)
        os.utime(other_msg, (1, 1))
        instance = bridge.Bridge(self.tmp.name)
        instance.profile = bridge.PROFILE_4X
        instance.key_mode = 'raw'
        details = {
            'key_map': {
                str(live_contact.resolve()): live_key.hex(),
                str(live_msg.resolve()): live_key.hex(),
                'contact.db': live_key.hex(),
                'message_0.db': live_key.hex(),
                str(other_contact.resolve()): other_key.hex(),
                str(other_msg.resolve()): other_key.hex(),
            }
        }
        instance.key_map = dict(details['key_map'])
        instance.key_hex = live_key.hex()
        live_resolved = instance._key_for_db(str(live_contact))
        other_resolved = instance._key_for_db(str(other_contact))
        self.assertEqual(live_resolved[0], live_key)
        self.assertEqual(other_resolved[0], other_key)
        self.assertNotEqual(live_resolved[0], other_resolved[0])
        live_out = Path(self.tmp.name) / 'live-contact-plain.db'
        other_out = Path(self.tmp.name) / 'other-contact-plain.db'
        self.assertTrue(bridge.decrypt_database(bridge.PROFILE_4X, live_resolved[0], str(live_contact), str(live_out), raw=True))
        self.assertTrue(bridge.decrypt_database(bridge.PROFILE_4X, other_resolved[0], str(other_contact), str(other_out), raw=True))
        self.assertEqual(live_out.read_bytes()[:16], b'SQLite format 3\x00')
        self.assertEqual(other_out.read_bytes()[:16], b'SQLite format 3\x00')

    def test_3x_contact_nickname_still_matches_salesperson(self):
        import sqlite3
        work = Path(self.tmp.name) / 'plain3'
        work.mkdir()
        micromsg = work / 'Msg_MicroMsg.db'
        conn = sqlite3.connect(micromsg)
        conn.execute('CREATE TABLE Contact (UserName TEXT, NickName TEXT)')
        conn.execute('CREATE TABLE ChatRoom (ChatRoomName TEXT, UserNameList TEXT)')
        conn.execute('INSERT INTO Contact VALUES (?, ?)', ('111@chatroom', '测试群号'))
        conn.execute('INSERT INTO ChatRoom VALUES (?, ?)', ('111@chatroom', 'wxid_a'))
        conn.commit()
        conn.close()
        instance = bridge.Bridge(self.tmp.name)
        instance.work_dir = str(work)
        instance._load_contacts()
        self.assertEqual(instance.rooms.get('111@chatroom'), '测试群号')


if __name__ == '__main__':
    unittest.main()
