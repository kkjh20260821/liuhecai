#!/usr/bin/env python3
"""WeChat local database decrypt bridge (channel B).

Protocol surface (mirrors the reference client's bridge contract):
  stdin/stdout : WXDL1-CLIENT <challenge>  ->  WXDL1-READY <hmac-sha256(token, challenge)>
                 PORT=<port>               (printed once the HTTP server is listening)
  GET  /health   -> {ok, protocol:2, ...}
  GET  /accounts -> {ok, accounts:[{id,label,directory,wxid}]}
  POST /start    -> {ok}   body {accountId}
  GET  /status   -> {ok, monitoring, starting, phase, account_id, error, wxid}
  GET  /stream   -> SSE with incrementing ids, events: message / image_update
  POST /stop     -> {ok}

Decryption constants follow SQLCipher as shipped by WeChat:
  3.9.x : PBKDF2-HMAC-SHA1 64000 iters (page key), HMAC-SHA1, reserve 48B
  4.x   : PBKDF2-HMAC-SHA512 256000 iters, HMAC-SHA512, reserve 80B
Verified against page-1 HMAC only (fast, per SQLCipher sqlcipher_page_hmac).
"""
from __future__ import annotations

import hashlib
import hmac as hmac_mod
import json
import os
import re
import shutil
import struct
import sys
import tempfile
import threading
import time
import base64
import zlib
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from typing import Callable, Optional

try:
    import winreg
except Exception:  # pragma: no cover - non-Windows development
    winreg = None

# Nuitka 打包后 PYTHONIOENCODING 可能不生效，stderr 会按本地 ASCII 编码把中文替换成 '?'。
# 启动时显式把标准流重配为 UTF-8，保证 Node 侧按 utf8 解码不出现乱码。
for _stream in (sys.stderr, sys.stdout):
    try:
        _stream.reconfigure(encoding="utf-8", errors="backslashreplace")
    except Exception:
        pass

try:
    from Crypto.Cipher import AES  # pycryptodome
except Exception:  # pragma: no cover
    AES = None

# ---------------------------------------------------------------------------
# Encrypted key cache (optimised from dafuhaovip secret_cache pattern)
# Persists the last successful scan so restarts skip the 1-3 min memory scan.
# File: {data_dir}/key_cache.json  -  AES-256-GCM, key derived from MachineGuid.
# ---------------------------------------------------------------------------

def _machine_seed() -> bytes:
    """Stable per-machine bytes used to derive the cache encryption key."""
    try:
        if winreg:
            with winreg.OpenKey(winreg.HKEY_LOCAL_MACHINE,
                                r"SOFTWARE\Microsoft\Cryptography") as k:
                guid, _ = winreg.QueryValueEx(k, "MachineGuid")
                return hashlib.sha256(guid.encode()).digest()
    except Exception:
        pass
    import socket
    return hashlib.sha256(socket.gethostname().encode()).digest()


def _cache_aes_key(data_dir: str) -> bytes:
    """32-byte AES key: PBKDF2(machine_seed, sha256(data_dir), 100_000)."""
    salt = hashlib.sha256(os.path.abspath(data_dir).encode()).digest()
    return hashlib.pbkdf2_hmac("sha256", _machine_seed(), salt, 100_000, 32)


_KEY_CACHE_FILE = "key_cache.json"
_KEY_CACHE_VERSION = 2
# v2: {"v":2, "accounts": {account_id: {key_hex,key_mode,key_map,profile}}}
# v1: 顶层单账号结构（只存最后一次成功扫描），读取时自动迁移为 v2。
_MAX_CACHE_ACCOUNTS = 8


def _cache_seed_source() -> str:
    """机器种子来源诊断：MachineGuid / hostname。"""
    try:
        if winreg:
            with winreg.OpenKey(winreg.HKEY_LOCAL_MACHINE,
                                r"SOFTWARE\Microsoft\Cryptography"):
                return "MachineGuid"
    except Exception:
        pass
    return "hostname"


def _read_cache_accounts(data_dir: str) -> dict:
    """读取缓存里的 accounts 映射（不解密则返回空）。"""
    path = os.path.join(data_dir, _KEY_CACHE_FILE)
    if not os.path.isfile(path):
        return {}
    try:
        with open(path, "r", encoding="utf-8") as fh:
            data = json.load(fh)
    except Exception as exc:
        log(f"⚠️ 密钥缓存文件损坏，忽略并删除: {exc}")
        invalidate_key_cache(data_dir)
        return {}
    accounts = data.get("accounts") if isinstance(data, dict) else None
    if isinstance(accounts, dict):
        return accounts
    # v1 迁移：旧结构顶层就是单账号条目
    if (isinstance(data, dict) and isinstance(data.get("key_hex"), str)
            and len(data.get("key_hex")) == 64 and data.get("account_id")):
        return {data["account_id"]: {
            "key_hex": data["key_hex"],
            "key_mode": data.get("key_mode") or "",
            "key_map": dict(data.get("key_map") or {}),
            "profile": data.get("profile") or "",
        }}
    return {}


def _write_cache_accounts(data_dir: str, accounts: dict) -> None:
    """把 accounts 映射整体加密写入缓存文件（原子替换）。"""
    from Crypto.Random import get_random_bytes
    payload = json.dumps({"v": _KEY_CACHE_VERSION, "accounts": accounts},
                         ensure_ascii=False).encode("utf-8")
    aes_key = _cache_aes_key(data_dir)
    nonce = get_random_bytes(16)
    cipher = AES.new(aes_key, AES.MODE_GCM, nonce=nonce)
    ct, tag = cipher.encrypt_and_digest(payload)
    blob = {
        "nonce": base64.b64encode(nonce).decode(),
        "tag":   base64.b64encode(tag).decode(),
        "ct":    base64.b64encode(ct).decode(),
    }
    path = os.path.join(data_dir, _KEY_CACHE_FILE)
    tmp = path + ".tmp"
    with open(tmp, "w", encoding="utf-8") as fh:
        json.dump(blob, fh)
    os.replace(tmp, path)


def save_key_cache(data_dir: str, account_id: str, key_hex: str,
                   key_mode: str, key_map: dict, profile_name: str) -> None:
    """加密保存全部已扫描账号的密钥，下次任一账号 start 都可跳过内存扫描。"""
    if AES is None:
        log("⚠️ 密钥缓存不可用：AES(pycryptodome) 未加载")
        return
    if not key_hex or len(key_hex) != 64:
        return
    try:
        accounts = _read_cache_accounts(data_dir)
        accounts[account_id] = {
            "key_hex": key_hex,
            "key_mode": key_mode or "",
            "key_map": {k: v for k, v in (key_map or {}).items()},
            "profile": profile_name or "",
        }
        # 只保留最近使用的几个账号，避免长期运行无限增长
        if len(accounts) > _MAX_CACHE_ACCOUNTS:
            ordered = list(accounts.items())[-_MAX_CACHE_ACCOUNTS:]
            accounts = dict(ordered)
        _write_cache_accounts(data_dir, accounts)
        log(f"💾 密钥缓存已保存 account={account_id} 共{len(accounts)}个账号 seed={_cache_seed_source()}")
    except Exception as exc:
        log(f"⚠️ 密钥缓存写入失败（已忽略）: {exc}")


def load_key_cache(data_dir: str, account_id: str = "") -> "dict | None":
    """返回指定账号的缓存条目；account_id 为空时返回任意第一个可用条目。"""
    if AES is None:
        return None
    try:
        path = os.path.join(data_dir, _KEY_CACHE_FILE)
        if not os.path.isfile(path):
            return None
        with open(path, "r", encoding="utf-8") as fh:
            blob = json.load(fh)
        aes_key = _cache_aes_key(data_dir)
        nonce = base64.b64decode(blob["nonce"])
        tag   = base64.b64decode(blob["tag"])
        ct    = base64.b64decode(blob["ct"])
        cipher = AES.new(aes_key, AES.MODE_GCM, nonce=nonce)
        payload = cipher.decrypt_and_verify(ct, tag)
        data = json.loads(payload.decode("utf-8"))
        if not isinstance(data, dict) or data.get("v") != _KEY_CACHE_VERSION:
            return None
        accounts = data.get("accounts")
        if not isinstance(accounts, dict):
            return None
        entry = accounts.get(account_id) if account_id else next(iter(accounts.values()), None)
        if not isinstance(entry, dict):
            return None
        if not isinstance(entry.get("key_hex"), str) or len(entry["key_hex"]) != 64:
            return None
        entry = dict(entry)
        entry["account_id"] = account_id or next(
            (aid for aid, row in accounts.items() if row is entry), "")
        log(f"✅ 命中密钥缓存 account={entry['account_id']} seed={_cache_seed_source()}")
        return entry
    except Exception as exc:
        # 解密失败通常意味着 MachineGuid/hostname 变化或文件被篡改；日志给出原因而不是静默
        log(f"⚠️ 密钥缓存读取失败: {exc}")
        return None


def invalidate_key_cache(data_dir: str, account_id: str = "") -> None:
    """只删指定账号的缓存条目；不传 account_id 则整个缓存文件删除。"""
    try:
        path = os.path.join(data_dir, _KEY_CACHE_FILE)
        if not account_id:
            os.remove(path)
            return
        accounts = _read_cache_accounts(data_dir)
        if account_id in accounts:
            accounts.pop(account_id)
            if accounts:
                _write_cache_accounts(data_dir, accounts)
                log(f"🗑️ 已从密钥缓存移除 account={account_id} 剩余{len(accounts)}个账号")
            else:
                os.remove(path)
    except OSError:
        pass


SQLITE_HEADER = b"SQLite format 3\x00"
ZSTD_MAGIC = b"\x28\xb5\x2f\xfd"


def quote_ident(name: str) -> str:
    return '"' + str(name).replace('"', '""') + '"'


def decode_wx_text(value) -> str:
    """Normalize a WeChat TEXT/BLOB cell to a stripped unicode string.

    4.x WCDB stores some nick_name/remark values as UTF-8 bytes or zstd.
    Bytes must never reach /rooms JSON — json.dumps would fail and the
    desktop would treat the room list as empty, leaving every group 待发现.
    """
    if value is None:
        return ""
    if isinstance(value, memoryview):
        value = value.tobytes()
    if isinstance(value, bytes):
        raw = bytes(value).strip(b"\x00")
        if not raw:
            return ""
        for skip in (0, 1, 4, 8):
            if len(raw) > skip + 4 and raw[skip:skip + 4] == ZSTD_MAGIC:
                try:
                    import zstandard
                    raw = zstandard.ZstdDecompressor().decompress(raw[skip:], max_output_size=1_000_000)
                except Exception:
                    pass
                break
        return raw.decode("utf-8", "ignore").strip("\x00").strip()
    return str(value).strip("\x00").strip()


def table_names(conn) -> dict[str, str]:
    return {row[0].lower(): row[0] for row in conn.execute("SELECT name FROM sqlite_master WHERE type='table'")}


def column_names(conn, table: str) -> dict[str, str]:
    return {row[1].lower(): row[1] for row in conn.execute(f"PRAGMA table_info({quote_ident(table)})")}


def pick_column(cols: dict[str, str], *names: str) -> str:
    for name in names:
        found = cols.get(name.lower())
        if found:
            return found
    return ""


def is_message_db_file(name: str) -> bool:
    """Plain-cache filenames are flattened (db_storage_message_message_0.db).

    4.x stores chats in message_0.db; the old 'msg' substring never appears in
    'message', so a naive filter silently skipped every 4.x chat database.
    """
    lowered = os.path.basename(name).lower()
    if not lowered.endswith(".db"):
        return False
    if any(tag in lowered for tag in ("media", "fts", "resource", "weclaw", "chatbot")):
        return False
    return "micromsg" in lowered or "message_" in lowered or lowered.startswith("msg")


_log_file_path: str = ""
_log_file_handle = None

def _open_log_file() -> None:
    global _log_file_handle, _log_file_path
    path = os.environ.get("DFH_BRIDGE_LOG_FILE", "").strip()
    if not path:
        return
    _log_file_path = path
    try:
        os.makedirs(os.path.dirname(path), exist_ok=True)
        _log_file_handle = open(path, "a", encoding="utf-8", buffering=1)
        return
    except Exception:
        _log_file_handle = None
    # 指定路径打不开（例如安装目录无写权限）时，回退到用户临时目录，保证日志仍能落盘
    try:
        fallback = os.path.join(tempfile.gettempdir(), "dafuhao-bridge-debug.log")
        os.makedirs(os.path.dirname(fallback), exist_ok=True)
        _log_file_handle = open(fallback, "a", encoding="utf-8", buffering=1)
        _log_file_path = fallback
        sys.stderr.write(f"[bridge] 日志文件回退到 {fallback}\n")
    except Exception:
        _log_file_handle = None


def log(message: str) -> None:
    # Handshake lives on stdout (PORT=/WXDL1-READY). Diagnostic lines go to
    # stderr so a long scan cannot fill the parent's unread stdout pipe.
    ts = time.strftime("%Y-%m-%d %H:%M:%S", time.localtime())
    line = f"[bridge] {message}\n"
    ts_line = f"{ts} [bridge] {message}\n"
    sys.stderr.write(line)
    sys.stderr.flush()
    if _log_file_handle:
        try:
            _log_file_handle.write(ts_line)
        except Exception:
            pass


# ---------------------------------------------------------------------------
# SQLCipher page decryption (3.x and 4.x variants)
# ---------------------------------------------------------------------------

class BridgeError(ValueError):
    """A user-actionable bridge failure with a stable machine-readable code."""

    def __init__(self, message: str, code: str, details: dict | None = None):
        super().__init__(message)
        self.code = code
        self.details = details or {}


class CipherProfile:
    def __init__(self, kdf_hash: str, kdf_iters: int, hmac_hash: str, hmac_size: int, reserve: int, fast_iters: int = 2):
        self.kdf_hash = kdf_hash
        self.kdf_iters = kdf_iters
        self.hmac_hash = hmac_hash
        self.hmac_size = hmac_size
        self.reserve = reserve
        self.fast_iters = fast_iters

    @property
    def page_size(self) -> int:
        return 4096

    @property
    def payload_size(self) -> int:
        return self.page_size - self.reserve  # 4048 (3.x) / 4016 (4.x)

    @property
    def hmac_offset(self) -> int:
        return self.page_size - self.reserve + 16  # after IV


PROFILE_3X = CipherProfile("sha1", 64000, "sha1", 20, 48)
PROFILE_4X = CipherProfile("sha512", 256000, "sha512", 64, 80)


def derive_keys(profile: CipherProfile, key: bytes, salt: bytes, raw: bool = False) -> tuple[bytes, bytes]:
    if raw:
        # Weixin 4.1+/4.2.x WCDB: the 32-byte blob is already the AES key.
        # HMAC key is PBKDF2-HMAC-SHA512(raw_key, salt XOR 0x3A, 2). See wx-cli-again.
        mac_salt = bytes(b ^ 0x3A for b in salt)
        mac_key = hashlib.pbkdf2_hmac(profile.kdf_hash, key, mac_salt, profile.fast_iters, 32)
        return key, mac_key
    enc_key = hashlib.pbkdf2_hmac(profile.kdf_hash, key, salt, profile.kdf_iters, 32)
    mac_salt = bytes(b ^ 0x3A for b in salt)
    mac_key = hashlib.pbkdf2_hmac(profile.kdf_hash, enc_key, mac_salt, profile.fast_iters, 32)
    return enc_key, mac_key


def verify_page1(profile: CipherProfile, enc_key: bytes, mac_key: bytes, page1: bytes, header_size: int = 16) -> bool:
    if AES is None:
        return False
    end = profile.page_size - profile.reserve + 16  # ciphertext payload + IV
    body = page1[header_size:end]
    h = hmac_mod.new(mac_key, body + struct.pack("<I", 1), getattr(hashlib, profile.hmac_hash))
    stored = page1[profile.hmac_offset:profile.hmac_offset + profile.hmac_size]
    return hmac_mod.compare_digest(h.digest(), stored)


def snapshot_file(src: str) -> str | None:
    """Copy a live WeChat file so HMAC/decrypt is not blocked by exclusive locks."""
    try:
        fd, dest = tempfile.mkstemp(prefix="dfh-wx-", suffix=os.path.splitext(src)[1] or ".db")
        os.close(fd)
        shutil.copyfile(src, dest)
        return dest
    except OSError:
        return None


def verify_key(profile: CipherProfile, key: bytes, db_path: str, raw: bool = False) -> bool:
    snapshot = snapshot_file(db_path)
    path = snapshot or db_path
    try:
        with open(path, "rb") as handle:
            head = handle.read(profile.page_size)
        if len(head) < profile.page_size:
            return False
        salt = head[:16]
        enc_key, mac_key = derive_keys(profile, key, salt, raw=raw)
        return verify_page1(profile, enc_key, mac_key, head)
    except OSError:
        return False
    finally:
        if snapshot:
            try:
                os.remove(snapshot)
            except OSError:
                pass


def verify_key_any(profile: CipherProfile, key: bytes, db_path: str) -> str | None:
    """Return 'raw', 'passphrase', or None."""
    if profile is PROFILE_4X and verify_key(profile, key, db_path, raw=True):
        return "raw"
    if verify_key(profile, key, db_path, raw=False):
        return "passphrase"
    return None


def decrypt_page(profile: CipherProfile, enc_key: bytes, page: bytes, pgno: int, data_start: int) -> bytes:
    """Decrypt one full 4096B page; returns the content area (payload size)."""
    iv = page[profile.page_size - profile.reserve:profile.page_size - profile.reserve + 16]
    body = page[data_start:profile.page_size - profile.reserve]
    plain = AES.new(enc_key, AES.MODE_CBC, iv).decrypt(body)
    if pgno == 1 and data_start == 16:
        # Page 1's salt replaced the plaintext header: rebuild it in front of the
        # decrypted body (16B header + 4032B plain = 4048B content area).
        plain = SQLITE_HEADER + plain
    return plain


def decrypt_database(profile: CipherProfile, key: bytes, src: str, dst: str, raw: bool = False) -> bool:
    if AES is None:
        return False
    snapshot = snapshot_file(src)
    path = snapshot or src
    blob = b""
    try:
        with open(path, "rb") as handle:
            blob = handle.read()
    except OSError:
        return False
    finally:
        if snapshot:
            try:
                os.remove(snapshot)
            except OSError:
                pass
    if len(blob) < profile.page_size:
        return False
    salt = blob[:16]
    enc_key, _ = derive_keys(profile, key, salt, raw=raw)
    with open(dst, "wb") as out:
        for index in range(0, len(blob) // profile.page_size):
            page = blob[index * profile.page_size:(index + 1) * profile.page_size]
            out.write(decrypt_page(profile, enc_key, page, index + 1, 16 if index == 0 else 0))
            out.write(page[profile.page_size - profile.reserve:])
    return True


def wal_frames(wal_path: str) -> list[tuple[int, bytes, bytes]]:
    """Valid WAL frames as (pgno, page_bytes, frame_header).

    SQLite WAL layout: 32B header (salt1@16..20, salt2@20..24), then frames of
    24B header (pgno BE@0, dbsize BE@4, salt1@8, salt2@12) + one page. A frame
    belongs to the current generation only when its salts match the header.
    Strictly, only frames up to the last commit are durable, but for live
    collection we take every matching frame — the poller re-derives state from
    row timestamps, so a torn uncommitted tail costs nothing.
    """
    frames: list[tuple[int, bytes, bytes]] = []
    try:
        with open(wal_path, "rb") as handle:
            blob = handle.read()
    except OSError:
        return frames
    if len(blob) < 32:
        return frames
    header_salt = blob[16:24]
    page_size = struct.unpack(">I", blob[8:12])[0] or 4096
    offset = 32
    while offset + 24 + page_size <= len(blob):
        head = blob[offset:offset + 24]
        page = blob[offset + 24:offset + 24 + page_size]
        pgno = struct.unpack(">I", head[0:4])[0]
        if head[8:16] != header_salt or pgno == 0:
            break  # salt change = post-checkpoint generation
        frames.append((pgno, page, head))
        offset += 24 + page_size
    return frames


def apply_wal(profile: CipherProfile, key: bytes, wal_path: str, plain_db: str, raw: bool = False) -> int:
    """Decrypt WAL pages and write them into the plaintext db copy. Returns page count."""
    if AES is None:
        return 0
    with open(plain_db, "rb") as handle:
        if handle.read(16) != SQLITE_HEADER:
            return 0
    original = wal_path[:-4]  # abc.db-wal -> abc.db
    db_snap = snapshot_file(original)
    wal_snap = snapshot_file(wal_path)
    try:
        src = db_snap or original
        wal = wal_snap or wal_path
        with open(src, "rb") as handle:
            db_salt = handle.read(16)
        if len(db_salt) != 16:
            return 0
        enc_key, _ = derive_keys(profile, key, db_salt, raw=raw)
        applied = 0
        with open(plain_db, "r+b") as out:
            for pgno, page, _head in wal_frames(wal):
                plain = decrypt_page(profile, enc_key, page, pgno, 0)
                needed = pgno * profile.page_size
                out.seek(0, os.SEEK_END)
                size = out.tell()
                if size < needed:
                    out.write(b"\x00" * (needed - size))
                out.seek((pgno - 1) * profile.page_size)
                out.write(plain[:profile.page_size])
                applied += 1
        return applied
    except OSError:
        return 0
    finally:
        for path in (db_snap, wal_snap):
            if path:
                try:
                    os.remove(path)
                except OSError:
                    pass


# ---------------------------------------------------------------------------
# Key discovery from the WeChat process memory
# ---------------------------------------------------------------------------

try:
    import ctypes
    from ctypes import wintypes
    kernel32 = ctypes.WinDLL("kernel32", use_last_error=True)
    psapi = ctypes.WinDLL("psapi", use_last_error=True)

    # Declare pointer-sized Win32 signatures explicitly. Without argtypes ctypes
    # defaults integer arguments to c_int; 64-bit module/base addresses then raise
    # OverflowError: int too long to convert on Weixin 4.x.
    kernel32.OpenProcess.argtypes = [wintypes.DWORD, wintypes.BOOL, wintypes.DWORD]
    kernel32.OpenProcess.restype = wintypes.HANDLE
    kernel32.CloseHandle.argtypes = [wintypes.HANDLE]
    kernel32.CloseHandle.restype = wintypes.BOOL
    kernel32.VirtualQueryEx.argtypes = [wintypes.HANDLE, ctypes.c_void_p, ctypes.c_void_p, ctypes.c_size_t]
    kernel32.VirtualQueryEx.restype = ctypes.c_size_t
    kernel32.ReadProcessMemory.argtypes = [wintypes.HANDLE, ctypes.c_void_p, ctypes.c_void_p, ctypes.c_size_t, ctypes.POINTER(ctypes.c_size_t)]
    kernel32.ReadProcessMemory.restype = wintypes.BOOL
    kernel32.CreateToolhelp32Snapshot.argtypes = [wintypes.DWORD, wintypes.DWORD]
    kernel32.CreateToolhelp32Snapshot.restype = wintypes.HANDLE
    psapi.EnumProcessModulesEx.argtypes = [wintypes.HANDLE, ctypes.POINTER(ctypes.c_void_p), wintypes.DWORD, ctypes.POINTER(wintypes.DWORD), wintypes.DWORD]
    psapi.EnumProcessModulesEx.restype = wintypes.BOOL
    psapi.GetModuleInformation.argtypes = [wintypes.HANDLE, ctypes.c_void_p, ctypes.c_void_p, wintypes.DWORD]
    psapi.GetModuleInformation.restype = wintypes.BOOL
    psapi.GetModuleFileNameExW.argtypes = [wintypes.HANDLE, ctypes.c_void_p, wintypes.LPWSTR, wintypes.DWORD]
    psapi.GetModuleFileNameExW.restype = wintypes.DWORD

    class MODULEINFO(ctypes.Structure):
        _fields_ = [
            ("lpBaseOfDll", ctypes.c_void_p),
            ("SizeOfImage", wintypes.DWORD),
            ("EntryPoint", ctypes.c_void_p),
        ]

    PROCESS_VM_READ = 0x0010
    PROCESS_QUERY_INFORMATION = 0x0400
    LIST_MODULES_ALL = 0x03
    MEM_COMMIT = 0x1000
    PAGE_GUARD = 0x100
    PAGE_NOACCESS = 0x01
    READABLE = {0x02, 0x04, 0x08, 0x10, 0x20, 0x40, 0x80}  # read/write/execute and copy-on-write variants
except Exception:  # non-Windows dev shell
    kernel32 = None


class MemoryReader:
    """ReadProcessMemory helpers; only committed readable regions are scanned."""

    def __init__(self, pid: int):
        self.pid = pid
        self.handle = kernel32.OpenProcess(PROCESS_QUERY_INFORMATION | PROCESS_VM_READ, False, pid) if kernel32 else None
        self.open_error = ctypes.get_last_error() if kernel32 and not self.handle else 0

    def close(self) -> None:
        if self.handle:
            kernel32.CloseHandle(self.handle)
            self.handle = None

    def module_range(self, name: str) -> tuple[int, int] | None:
        if not self.handle:
            return None
        needed = ctypes.c_ulong()
        count = 1024
        while True:
            buffers = (ctypes.c_void_p * count)()
            module_array = ctypes.cast(buffers, ctypes.POINTER(ctypes.c_void_p))
            if not psapi.EnumProcessModulesEx(self.handle, module_array, ctypes.sizeof(buffers), ctypes.byref(needed), LIST_MODULES_ALL):
                return None
            actual = needed.value // ctypes.sizeof(ctypes.c_void_p)
            if actual <= count:
                break
            count = actual
        target = name.lower()
        for index in range(min(actual, count)):
            info = MODULEINFO()
            if psapi.GetModuleInformation(self.handle, buffers[index], ctypes.byref(info), ctypes.sizeof(info)):
                name_buffer = ctypes.create_unicode_buffer(512)
                psapi.GetModuleFileNameExW(self.handle, buffers[index], name_buffer, 512)
                if os.path.basename(name_buffer.value or "").lower() == target:
                    base = int(info.lpBaseOfDll or 0)
                    size = int(info.SizeOfImage or 0)
                    if base and size:
                        return base, base + size
        return None

    def regions(self, start: int, end: int):
        address = start
        mbi_size = 48
        while address < end:
            mbi = ctypes.create_string_buffer(mbi_size)
            if not kernel32.VirtualQueryEx(self.handle, ctypes.c_void_p(address), mbi, mbi_size):
                break
            region_size = struct.unpack_from("<Q", mbi.raw, 24)[0]
            state = struct.unpack_from("<I", mbi.raw, 32)[0]
            protect = struct.unpack_from("<I", mbi.raw, 36)[0]
            if region_size <= 0:
                address += 0x1000
                continue
            region_end = min(address + region_size, end)
            base_protect = protect & 0xff
            if state == MEM_COMMIT and not (protect & PAGE_GUARD) and base_protect in READABLE:
                yield address, region_end
            address += region_size or 0x1000

    def all_readable_regions(self, start: int = 0x10000, end: int = 0x7FFFFFFFFFFFFFFF):
        """Yield all committed readable regions in a 64-bit target process."""
        address = start
        mbi_size = 48
        while address < end:
            mbi = ctypes.create_string_buffer(mbi_size)
            if not kernel32.VirtualQueryEx(self.handle, ctypes.c_void_p(address), mbi, mbi_size):
                break
            base = struct.unpack_from("<Q", mbi.raw, 0)[0]
            region_size = struct.unpack_from("<Q", mbi.raw, 24)[0]
            state = struct.unpack_from("<I", mbi.raw, 32)[0]
            protect = struct.unpack_from("<I", mbi.raw, 36)[0]
            kind = struct.unpack_from("<I", mbi.raw, 40)[0]
            if region_size <= 0:
                address += 0x1000
                continue
            region_end = min(base + region_size, end)
            base_protect = protect & 0xff
            if state == MEM_COMMIT and not (protect & PAGE_GUARD) and base_protect in READABLE:
                yield base, region_end, kind
            address = max(address + region_size, region_end)

    def read_chunks(self, start: int, end: int, chunk_size: int = 4 * 1024 * 1024):
        """Read a remote range in bounded chunks with a small pattern overlap."""
        overlap = 128
        cursor = start
        previous = b""
        while cursor < end:
            size = min(chunk_size, end - cursor)
            data = self.read(cursor, size)
            if data:
                chunk_start = cursor - len(previous)
                yield chunk_start, previous + data
                previous = data[-overlap:]
            else:
                previous = b""
            cursor += size

    def read(self, address: int, size: int) -> bytes | None:
        if size <= 0 or not self.handle:
            return None
        buffer = ctypes.create_string_buffer(size)
        read = ctypes.c_size_t()
        if kernel32.ReadProcessMemory(self.handle, ctypes.c_void_p(address), buffer, size, ctypes.byref(read)) and read.value == size:
            return buffer.raw[:read.value]
        return None


def enumerate_pids(names: set[str]) -> list[int]:
    """tasklist-free PID lookup via toolhelp snapshot."""
    if not kernel32:
        return []
    TH32CS_SNAPPROCESS = 0x2

    class PROCESSENTRY32(ctypes.Structure):
        _fields_ = [("dwSize", ctypes.c_ulong), ("cntUsage", ctypes.c_ulong), ("th32ProcessID", ctypes.c_ulong),
                    ("th32DefaultHeapID", ctypes.c_void_p), ("th32ModuleID", ctypes.c_ulong), ("cntThreads", ctypes.c_ulong),
                    ("th32ParentProcessID", ctypes.c_ulong), ("pcPriClassBase", ctypes.c_long), ("dwFlags", ctypes.c_ulong),
                    ("szExeFile", ctypes.c_char * 260)]

    kernel32.Process32First.argtypes = [wintypes.HANDLE, ctypes.c_void_p]
    kernel32.Process32First.restype = wintypes.BOOL
    kernel32.Process32Next.argtypes = [wintypes.HANDLE, ctypes.c_void_p]
    kernel32.Process32Next.restype = wintypes.BOOL
    snap = kernel32.CreateToolhelp32Snapshot(TH32CS_SNAPPROCESS, 0)
    pids = []
    if snap and snap != ctypes.c_void_p(-1).value:
        entry = PROCESSENTRY32()
        entry.dwSize = ctypes.sizeof(PROCESSENTRY32)
        ok = kernel32.Process32First(snap, ctypes.byref(entry))
        while ok:
            name = entry.szExeFile.decode("mbcs", "ignore").lower()
            if name in names:
                pids.append(entry.th32ProcessID)
            ok = kernel32.Process32Next(snap, ctypes.byref(entry))
        kernel32.CloseHandle(snap)
    return pids


def find_keys_3x(reader: MemoryReader, probe_db: str) -> list[str]:
    """PyWxDump-style scan: device markers inside WeChatWin.dll, pointer deref, verify."""
    found: list[str] = []
    if not reader.handle:
        return found
    rng = reader.module_range("WeChatWin.dll")
    if not rng:
        return found
    anchors: list[int] = []
    for marker in (b"iphone\x00", b"android\x00", b"ipad\x00"):
        hits = 0
        for base, limit in reader.regions(*rng):
            blob = reader.read(base, limit - base)
            if not blob:
                continue
            offset = 0
            while hits < 2:
                offset = blob.find(marker, offset)
                if offset < 0:
                    break
                anchors.append(base + offset)
                hits += 1
                offset += 1
    for anchor in sorted(set(anchors), reverse=True):
        for address in range(anchor, max(anchor - 2000, rng[0]), -8):
            raw = reader.read(address, 8)
            if not raw:
                continue
            pointer = struct.unpack("<Q", raw)[0]
            candidate = reader.read(pointer, 32)
            if candidate and verify_key(PROFILE_3X, candidate, probe_db):
                token = candidate.hex()
                if token not in found:
                    found.append(token)
    return found


X96_PATTERN = re.compile(rb"x'([0-9a-fA-F]{96})'")  # WCDB cached key: 64 hex key + 32 hex salt
X96_PLAIN_LEN = 99  # x' + 96 hex + '
MEM_PRIVATE = 0x20000
MEM_MAPPED = 0x40000
MEM_IMAGE = 0x1000000
HEAP_KINDS = {MEM_PRIVATE, MEM_MAPPED}
PRIVATE_SCAN_BUDGET = 512 * 1024 * 1024
LARGE_IMAGE_SKIP = 64 * 1024 * 1024
_HEX_BYTES = frozenset(b"0123456789abcdefABCDEF")
# Fixed 32-byte repeating XOR mask used by WCDB.Config.Cipher on Weixin 4.1+/4.2.x.
# Verified on Windows 4.2.1.11 by wx-cli-again #13 / #14 (20/20 databases).
WCDB_CIPHER_XOR_MASK = bytes([
    0xd2, 0xc7, 0x44, 0x24, 0x58, 0x02, 0x00, 0x00,
    0x00, 0x48, 0x89, 0x44, 0x24, 0x50, 0x48, 0x8b,
    0x45, 0x00, 0x48, 0x84, 0x4c, 0x24, 0x48, 0x48,
    0x89, 0x44, 0x25, 0x40, 0x48, 0x58, 0x4c, 0x24,
])
XOR_PREFIX = bytes([b"x"[0] ^ WCDB_CIPHER_XOR_MASK[0], b"'"[0] ^ WCDB_CIPHER_XOR_MASK[1]])
XOR_SUFFIX = bytes([b"'"[0] ^ WCDB_CIPHER_XOR_MASK[(X96_PLAIN_LEN - 1) % 32]])


def decode_x96_window(window: bytes, mask: bytes | None = None) -> bytes | None:
    if len(window) != X96_PLAIN_LEN:
        return None
    body = bytearray(96)
    for index in range(96):
        value = window[2 + index] ^ (mask[(2 + index) % 32] if mask else 0)
        if value not in _HEX_BYTES:
            return None
        body[index] = value | 0x20 if 65 <= value <= 70 else value
    try:
        return bytes.fromhex(body[:64].decode("ascii"))
    except ValueError:
        return None


def iter_xor_x96(blob: bytes):
    """Yield 32-byte keys from WCDB 4.1+/4.2.x XOR-masked x'96...' blobs."""
    start = 0
    while True:
        index = blob.find(XOR_PREFIX, start)
        if index < 0 or index + X96_PLAIN_LEN > len(blob):
            return
        if blob[index + X96_PLAIN_LEN - 1] == XOR_SUFFIX[0]:
            key = decode_x96_window(blob[index:index + X96_PLAIN_LEN], WCDB_CIPHER_XOR_MASK)
            if key:
                yield key
                start = index + X96_PLAIN_LEN
                continue
        start = index + 1


def recover_xor_x96(blob: bytes, salt: bytes | None = None) -> bytes | None:
    """Recover the first XOR-masked x'96...' key. `salt` is ignored."""
    del salt
    return next(iter_xor_x96(blob), None)


def scan_x96_patterns(blob: bytes, details: dict):
    """Yield plaintext or XOR-masked x'96...' caches in one memory chunk."""
    for match in X96_PATTERN.finditer(blob):
        details["legacy_matches"] += 1
        try:
            yield bytes.fromhex(match.group(1).decode()[:64])
        except ValueError:
            continue
    for key in iter_xor_x96(blob):
        details["xor_hits"] += 1
        yield key


def full_scan_enabled() -> bool:
    """Bounded private-heap scanning is on by default; set DFH_WECHAT_DECRYPT_FULL_SCAN=0 to skip it."""
    raw = os.environ.get("DFH_WECHAT_DECRYPT_FULL_SCAN")
    if raw is None or not str(raw).strip():
        return True
    return str(raw).strip().lower() not in {"0", "false", "no", "off"}


def find_keys_4x(reader: MemoryReader, probe_db: str, details: dict | None = None) -> list[str]:
    """Find legacy WCDB x'96...' caches and collect bounded scan evidence.

    Weixin 4.1+ commonly keeps the cipher object only during login. A zero
    result therefore needs to be reported as a distinct, actionable state.
    Bounded private-heap scanning (512 MiB) is the default so a module miss
    is not reported as KEY_SCAN_INCOMPLETE. Disable with DFH_WECHAT_DECRYPT_FULL_SCAN=0.
    """
    found: list[str] = []
    candidates: list[bytes] = []
    seen: set[bytes] = set()
    details = details if details is not None else {}
    details.update({
        "module": "", "module_regions": 0, "module_bytes": 0,
        "legacy_matches": 0, "salt_hits": 0, "salt_candidates": 0, "xor_hits": 0,
        "private_regions": 0, "private_bytes": 0, "candidates": 0,
        "private_scan_complete": False,
        "full_scan": full_scan_enabled(),
    })
    if not reader.handle:
        details["open_process"] = False
        return found
    details["open_process"] = True
    rng = reader.module_range("Weixin.dll") or reader.module_range("WeChatWin.dll")
    if not rng:
        details["module_error"] = "Weixin.dll/WeChatWin.dll 未加载或无法读取"
        return found
    details["module"] = {"start": hex(rng[0]), "end": hex(rng[1]), "size": rng[1] - rng[0]}

    salt = b""
    try:
        with open(probe_db, "rb") as handle:
            salt = handle.read(16)
    except OSError:
        salt = b""
    if len(salt) != 16:
        salt = b""
    salts = [salt] if salt else []
    probes = [probe_db]
    normalized = os.path.normpath(probe_db)
    marker = os.sep + "db_storage"
    index = normalized.lower().rfind(marker.lower())
    storage = ""
    if index >= 0:
        storage = normalized[:index + len(marker)]
    extra_dirs = []
    if storage and os.path.isdir(storage):
        extra_dirs.append(storage)
        account_folder = os.path.dirname(storage)
        files_root = os.path.dirname(account_folder)
        if os.path.isdir(files_root) and "xwechat_files" in os.path.normcase(files_root):
            for name in os.listdir(files_root):
                candidate_dir = os.path.join(files_root, name, "db_storage")
                if os.path.isdir(candidate_dir) and candidate_dir not in extra_dirs:
                    extra_dirs.append(candidate_dir)
    probe_owners: dict[str, dict] = {}
    known_accounts = account_directories() if extra_dirs else []
    for storage_dir in extra_dirs:
        owner = next((row for row in known_accounts if os.path.normcase(os.path.join(row["directory"], "db_storage")) == os.path.normcase(storage_dir)), None)
        for root, _dirs, files in os.walk(storage_dir):
            for name in files:
                if not name.endswith(".db"):
                    continue
                path = os.path.join(root, name)
                if path not in probes:
                    probes.append(path)
                if owner:
                    probe_owners[path] = owner
                try:
                    with open(path, "rb") as handle:
                        head = handle.read(16)
                    if len(head) == 16 and head[:15] != b"SQLite format 3" and head not in salts:
                        salts.append(head)
                except OSError:
                    pass
    details["probe_dbs"] = len(probes)
    details["probe_salts"] = len(salts)

    def remember(candidate: bytes) -> None:
        if not candidate or len(candidate) != 32 or candidate in seen:
            return
        if all(b == 0 for b in candidate) or len(set(candidate)) == 1:
            return
        seen.add(candidate)
        candidates.append(candidate)

    def scan_range(base: int, limit: int, counter: str) -> None:
        for _chunk_start, blob in reader.read_chunks(base, limit):
            details[counter] += len(blob)
            for candidate in scan_x96_patterns(blob, details):
                remember(candidate)
            for item in salts:
                offset = 0
                hits = 0
                while hits < 8:
                    pos = blob.find(item, offset)
                    if pos < 0:
                        break
                    details["salt_hits"] += 1
                    hits += 1
                    offset = pos + 1
                    for rel in (-48, -40, -32, 0, 8, 16):
                        start = pos + rel if rel < 0 else pos + 16 + rel
                        if 0 <= start <= len(blob) - 32:
                            details["salt_candidates"] += 1
                            remember(blob[start:start + 32])

    # Match wx-cli-again Windows scanner: all readable pages except huge images.
    details["module_regions"] = 0
    details["module_bytes"] = 0
    if details["full_scan"]:
        budget = PRIVATE_SCAN_BUDGET
        details["private_budget"] = budget
        scan_start = time.monotonic()
        last_log_time = scan_start
        regions_scanned = 0
        bytes_scanned = 0
        log(f"🔍 开始全量内存扫描 budget={budget // 1024 // 1024}MB pid={reader.pid}")
        for base, limit, kind in reader.all_readable_regions():
            if limit <= base:
                continue
            size = limit - base
            if kind == MEM_IMAGE and size > LARGE_IMAGE_SKIP:
                continue
            if budget <= 0:
                details["private_budget_exhausted"] = True
                break
            end = min(limit, base + budget)
            details["private_regions"] += 1
            regions_scanned += 1
            chunk_start_t = time.monotonic()
            scan_range(base, end, "private_bytes")
            chunk_elapsed = time.monotonic() - chunk_start_t
            chunk_size = end - base
            bytes_scanned += chunk_size
            budget -= chunk_size
            # 每个超过 1 秒的块单独记录（卡住诊断）
            if chunk_elapsed >= 1.0:
                log(f"  ⚠️ 慢块 base={hex(base)} size={chunk_size // 1024}KB kind={kind:#x} 耗时={chunk_elapsed:.1f}s")
            # 每 5 秒打一次进度
            now = time.monotonic()
            if now - last_log_time >= 5.0:
                elapsed = now - scan_start
                mb_done = bytes_scanned // 1024 // 1024
                budget_left = budget // 1024 // 1024
                log(f"  进度 {elapsed:.0f}s 已扫 {mb_done}MB 剩余预算 {budget_left}MB regions={regions_scanned} candidates={len(candidates)}")
                last_log_time = now
        total_elapsed = time.monotonic() - scan_start
        log(f"🏁 全量扫描完成 耗时={total_elapsed:.1f}s regions={regions_scanned} bytes={bytes_scanned // 1024 // 1024}MB candidates={len(candidates)} budget_exhausted={details.get('private_budget_exhausted', False)}")
        details["private_scan_complete"] = bool(details["private_regions"] and details["private_bytes"]
                                                and not details.get("private_budget_exhausted"))
        if details["private_regions"] and not details["private_bytes"]:
            details["private_read_failed"] = True
    details["candidates"] = len(candidates)
    preferred = [path for path in probes if os.path.basename(path) == "message_0.db"]
    preferred += [path for path in probes if os.path.basename(path).startswith("message_") and path not in preferred]
    preferred += [path for path in probes if path not in preferred]
    selected_dir = os.path.dirname(probe_db)
    def score(path: str) -> tuple[int, int]:
        name = os.path.basename(path)
        same_tree = 0 if os.path.normcase(path).startswith(os.path.normcase(os.path.dirname(os.path.dirname(probe_db)))) else 1
        rank = 0 if name == "message_0.db" else 1 if name.startswith("message_") else 2
        return rank, same_tree
    preferred.sort(key=score)
    key_map: dict[str, str] = {}
    for path in preferred:
        for candidate in candidates:
            if verify_key(PROFILE_4X, candidate, path, raw=True):
                key_map[os.path.abspath(path)] = candidate.hex()
                break

    def _mtime(path: str) -> float:
        try:
            return os.path.getmtime(path)
        except OSError:
            return 0.0

    live_messages = [path for path in key_map if os.path.basename(path).lower() == "message_0.db"]
    live_path = max(live_messages, key=_mtime) if live_messages else ""
    published = dict(key_map)
    if live_path:
        live_root = os.path.normcase(os.path.abspath(os.path.dirname(os.path.dirname(os.path.dirname(live_path)))))
        for path, token in key_map.items():
            if os.path.normcase(path).startswith(live_root):
                published[os.path.basename(path)] = token
        found.append(key_map[live_path])
        details["verified_db"] = "message_0.db"
        details["verified_path"] = live_path
        details["key_mode"] = "raw"
        owner = probe_owners.get(live_path) or probe_owners.get(os.path.abspath(probe_db)) or probe_owners.get(probe_db)
        if owner:
            details["matched_account"] = owner["label"]
            details["matched_directory"] = owner["directory"]
            details["matched_id"] = owner["id"]
        details["key_map"] = published
        details["mapped_dbs"] = len(key_map)
        return found
    details["key_map"] = published
    details["mapped_dbs"] = len(key_map)
    for candidate in candidates:
        if verify_key(PROFILE_4X, candidate, probe_db, raw=False):
            token = candidate.hex()
            if token not in found:
                found.append(token)
            details["key_mode"] = "passphrase"
            return found
    if key_map:
        token = next(iter(key_map.values()))
        found.append(token)
        first = next(path for path, value in key_map.items() if value == token)
        details["verified_db"] = os.path.basename(first)
        details["verified_path"] = first
        details["key_mode"] = "raw"
        owner = probe_owners.get(first)
        if owner:
            details["matched_account"] = owner["label"]
            details["matched_directory"] = owner["directory"]
            details["matched_id"] = owner["id"]
    return found



# ---------------------------------------------------------------------------
# Account directories
# ---------------------------------------------------------------------------

def _registry_install_paths() -> list[str]:
    paths: list[str] = []
    if winreg is None:
        return paths
    for root, key_name in ((winreg.HKEY_CURRENT_USER, r"Software\Tencent\Weixin"),
                           (winreg.HKEY_LOCAL_MACHINE, r"Software\Tencent\Weixin"),
                           (winreg.HKEY_LOCAL_MACHINE, r"Software\WOW6432Node\Tencent\Weixin"),
                           (winreg.HKEY_CURRENT_USER, r"Software\Tencent\WeChat"),
                           (winreg.HKEY_LOCAL_MACHINE, r"Software\Tencent\WeChat")):
        try:
            with winreg.OpenKey(root, key_name) as key:
                value, _ = winreg.QueryValueEx(key, "InstallPath")
                if isinstance(value, str) and value.strip():
                    paths.append(value.strip())
        except (FileNotFoundError, OSError):
            continue
    return paths


def _candidate_xwechat_roots() -> list[str]:
    roots: list[str] = []
    configured = os.environ.get("DFH_WECHAT_DATA_DIR", "").strip()
    if configured:
        roots.append(configured)
    documents = os.path.join(os.path.expanduser("~"), "Documents")
    userprofile = os.path.expanduser("~")
    localappdata = os.environ.get("LOCALAPPDATA") or ""
    appdata = os.environ.get("APPDATA") or ""
    roots.extend([
        os.path.join(documents, "xwechat_files"),
        os.path.join(userprofile, "xwechat_files"),
        os.path.join(appdata, "xwechat_files"),
        os.path.join(localappdata, "xwechat_files"),
        os.path.join(localappdata, "Tencent", "WeChat", "xwechat_files"),
        os.path.join(localappdata, "Tencent", "Weixin", "xwechat_files"),
        os.path.join(appdata, "Tencent", "WeChat", "xwechat_files"),
        os.path.join(appdata, "Tencent", "Weixin", "xwechat_files"),
    ])
    # Read WeChat's own registry settings for a user-customised data path.
    for key_path, value_name in [
        (r"Software\Tencent\WeChat", "FileSavePath"),
        (r"Software\Tencent\WeChat", "FileDownloadPath"),
        (r"Software\Tencent\WeChat", "UserDataSavePath"),
        (r"Software\Tencent\Weixin", "FileSavePath"),
        (r"Software\Tencent\Weixin", "UserDataSavePath"),
    ]:
        try:
            if winreg:
                with winreg.OpenKey(winreg.HKEY_CURRENT_USER, key_path) as key:
                    value, _ = winreg.QueryValueEx(key, value_name)
                    if isinstance(value, str) and value.strip():
                        v = value.strip()
                        roots.append(v)
                        roots.append(os.path.join(v, "xwechat_files"))
        except (FileNotFoundError, OSError):
            continue
    for install in _registry_install_paths():
        install_path = os.path.abspath(install)
        roots.extend([
            os.path.join(os.path.dirname(install_path), "xwechat_files"),
            os.path.join(os.path.dirname(os.path.dirname(install_path)), "xwechat_files"),
            os.path.join(install_path, "xwechat_files"),
        ])
    # Common portable/custom layouts, including D:\wechat\TencentWeixin\Weixin.
    # Also cover drive-root placements such as H:\xwechat_files (WeChat lets
    # users pick any directory via "存储位置" in settings).
    for drive in "CDEFGHIJKLMNOPQRSTUVWXYZ":
        roots.extend([
            f"{drive}:\\xwechat_files",
            f"{drive}:\\wechat\\xwechat_files",
            f"{drive}:\\Tencent\\xwechat_files",
            f"{drive}:\\WeChat\\xwechat_files",
        ])
    unique: list[str] = []
    seen: set[str] = set()
    for root in roots:
        normalized = os.path.normcase(os.path.normpath(root))
        if normalized not in seen:
            seen.add(normalized)
            unique.append(root)
    return unique


def account_directories() -> list[dict]:
    """Locate WeChat data directories (3.x WeChat Files / 4.x xwechat_files)."""
    accounts: list[dict] = []
    documents = os.path.join(os.path.expanduser("~"), "Documents")
    base3_roots = [os.path.join(documents, "WeChat Files")]
    for base3 in base3_roots:
        if os.path.isdir(base3):
            for name in os.listdir(base3):
                directory = os.path.join(base3, name)
                if os.path.isdir(os.path.join(directory, "Msg")) and re.match(r"^wxid_[A-Za-z0-9_-]+$", name):
                    accounts.append({"id": hashlib.sha256(name.encode()).hexdigest(), "label": name,
                                     "directory": directory, "generation": "3x"})
    for base4 in _candidate_xwechat_roots():
        if not os.path.isdir(base4):
            continue
        for name in os.listdir(base4):
            directory = os.path.join(base4, name)
            # Accept any account folder that has db_storage, not just wxid_* names.
            # Some account types (phone/email login) may use different folder names.
            if os.path.isdir(os.path.join(directory, "db_storage")):
                accounts.append({"id": hashlib.sha256(("4x:" + os.path.abspath(directory)).encode()).hexdigest(), "label": name,
                                 "directory": directory, "generation": "4x"})
    dedup: dict[str, dict] = {}
    for row in accounts:
        dedup[row["id"]] = row
    rows = list(dedup.values())

    def activity(row: dict) -> float:
        probe = probe_db_for(row["directory"], row["generation"])
        try:
            return os.path.getmtime(probe) if probe else os.path.getmtime(row["directory"])
        except OSError:
            return 0.0

    rows.sort(key=activity, reverse=True)
    for row in rows:
        row["lastActive"] = int(activity(row))
    return rows


def probe_db_for(directory: str, generation: str) -> str | None:
    """A stable encrypted db used for key verification."""
    if generation == "3x":
        msg = os.path.join(directory, "Msg", "MicroMsg.db")
        if os.path.isfile(msg):
            return msg
        for name in os.listdir(os.path.join(directory, "Msg")) if os.path.isdir(os.path.join(directory, "Msg")) else []:
            if name.endswith(".db"):
                return os.path.join(directory, "Msg", name)
    else:
        storage = os.path.join(directory, "db_storage")
        preferred = [
            os.path.join(storage, "message", "message_0.db"),
            os.path.join(storage, "contact", "contact.db"),
            os.path.join(storage, "session", "session.db"),
            os.path.join(storage, "general", "general.db"),
        ]
        for path in preferred:
            if os.path.isfile(path):
                return path
        for root, _dirs, files in os.walk(storage):
            for name in files:
                if name.endswith(".db") and not name.endswith("_fts.db"):
                    return os.path.join(root, name)
    return None


# ---------------------------------------------------------------------------
# Message source: decrypt dbs, monitor WAL, query new messages
# ---------------------------------------------------------------------------

class Bridge:
    POLL_SECONDS = 2.0

    def __init__(self, data_dir: str):
        self.data_dir = data_dir
        self.lock = threading.RLock()
        self.profile: CipherProfile | None = None
        self.key_hex = ""
        self.key_mode = ""  # 'raw' for Weixin 4.x AES keys, 'passphrase' for SQLCipher KDF
        self.key_map: dict[str, str] = {}  # db basename -> 64-hex raw/passphrase key
        self.key_source = ""
        self.scan_note = ""
        self.scan_code = ""
        self.scan_details: dict = {}
        self.account: dict | None = None
        self.work_dir = ""
        self.sse_clients: list[tuple[int, Callable[[str], None]]] = []
        self.sse_seq = self._load_seq()
        self.monitor_thread: threading.Thread | None = None
        self.stop_event = threading.Event()
        self.status = "idle"
        self.phase = "idle"
        self.error = ""
        self.error_code = ""
        self.cursor: dict[str, tuple[int, int]] = self._load_cursor()  # table -> (last_create_time, last_local_id)
        self.contacts: dict[str, str] = {}
        self.rooms: dict[str, str] = {}
        # SSE replay ring (last 500 events) — required for Last-Event-ID reconnect.
        self.sse_ring: list[tuple[int, str]] = []
        # Background /start thread (non-blocking start support)
        self._start_thread: threading.Thread | None = None
        # Seq persistence: write to disk once per poll cycle, not per message.
        self._dirty_seq: bool = False
        # WAL mtime cache: skip apply_wal when the WAL file has not changed.
        self._wal_mtimes: dict[str, float] = {}
        # Files whose plaintext copy was updated this cycle (invalidate DB conn + Name2Id cache).
        self._wal_applied: set[str] = set()
        # Contact-file mtime cache: skip full contact reload when nothing changed.
        self._contact_mtimes: dict[str, float] = {}
        # Open plaintext SQLite connections, keyed by basename. Reused across cycles.
        self._db_conns: dict[str, "sqlite3.Connection"] = {}
        # Name2Id / session_names cache per plaintext file, cleared on WAL apply.
        self._name2id_cache: dict[str, dict[int, str]] = {}
        self._session_cache: dict[str, list[str]] = {}
        # MD5-hex -> talker name, built from Name2Id session rows on first access.
        self._digest_map_cache: dict[str, dict[str, str]] = {}
        # MD5 -> talker reverse-lookup cache (brute-force fallback, rarely used).
        self._talker_cache: dict[str, str] = {}

    # -- account / key ----------------------------------------------------
    def accounts(self) -> list[dict]:
        return account_directories()

    def _canonical_db_path(self, path: str) -> str:
        try:
            return os.path.normcase(os.path.realpath(path))
        except OSError:
            return os.path.normcase(os.path.abspath(path))

    def _key_for_db(self, src: str) -> tuple[bytes, bool] | None:
        wanted = self._canonical_db_path(src)
        base = os.path.basename(src)
        path_tokens: list[str] = []
        base_tokens: list[str] = []
        for stored, token in self.key_map.items():
            if not token:
                continue
            if os.path.isabs(stored) or os.sep in stored or "/" in stored:
                if self._canonical_db_path(stored) == wanted and token not in path_tokens:
                    path_tokens.append(token)
            elif stored == base and token not in base_tokens:
                base_tokens.append(token)
        tokens = path_tokens + [token for token in base_tokens if token not in path_tokens]
        if self.key_hex and self.key_hex not in tokens:
            tokens.append(self.key_hex)
        profile = self.profile or PROFILE_4X
        preferred = self.key_mode == "raw" or bool(path_tokens or base_tokens)
        modes = (True, False) if preferred else (False, True)
        for token in tokens:
            try:
                key = bytes.fromhex(token)
            except ValueError:
                continue
            for raw in modes:
                if verify_key(profile, key, src, raw=raw):
                    return key, raw
        return None

    def _decrypt_tree(self, directory: str, generation: str) -> None:
        self.work_dir = os.path.join(self.data_dir, "plain")
        # Do NOT unconditionally wipe: existing files reused via mtime check below.
        os.makedirs(self.work_dir, exist_ok=True)
        profile = PROFILE_3X if generation == "3x" else PROFILE_4X
        self.profile = profile
        roots = [os.path.join(directory, "Msg")] if generation == "3x" else [os.path.join(directory, "db_storage")]
        deferred: list[tuple[str, str, str]] = []  # (src, rel, dst) for non-needed files
        for root in roots:
            for base, _dirs, files in os.walk(root):
                for name in files:
                    if not name.endswith(".db"):
                        continue
                    src = os.path.join(base, name)
                    rel = os.path.relpath(src, directory).replace(os.sep, "_")
                    dst = os.path.join(self.work_dir, rel)
                    needed = name.lower() in {"contact.db", "session.db", "message_0.db", "micromsg.db"}
                    if not needed and os.path.exists(dst) and os.path.getmtime(src) <= os.path.getmtime(dst) + 0.001:
                        continue
                    resolved = self._key_for_db(src)
                    if not resolved:
                        if needed:
                            log(f"skip decrypt {rel}: no matching key")
                        continue
                    key, raw = resolved
                    needed = name.lower() in {"contact.db", "session.db", "message_0.db", "micromsg.db"}
                    if needed:
                        if decrypt_database(profile, key, src, dst, raw=raw):
                            log(f"🔓 解密 {rel}")
                        else:
                            log(f"skip decrypt {rel}: page decrypt failed")
                    else:
                        deferred.append((src, rel, dst, key, raw))

        def _decrypt_deferred() -> None:
            for src, rel, dst, key, raw in deferred:
                if self.stop_event.is_set():
                    break
                if decrypt_database(profile, key, src, dst, raw=raw):
                    log(f"🔓 [bg] 解密 {rel}")

        if deferred:
            t = threading.Thread(target=_decrypt_deferred, daemon=True)
            t.start()

    def start(self, account_id: str, cache_only: bool = False) -> None:
        accounts = {row["id"]: row for row in self.accounts()}
        account = accounts.get(account_id)
        if not account:
            raise BridgeError("账号不存在或数据目录已移除", "ACCOUNT_NOT_FOUND")
        probe = probe_db_for(account["directory"], account["generation"])
        if not probe:
            raise BridgeError("数据目录中没有可校验的数据库", "DATABASE_NOT_FOUND")
        self.profile = PROFILE_3X if account["generation"] == "3x" else PROFILE_4X
        # cache_only=True: only use cached key, skip memory scan entirely (fast reconnect)
        if cache_only and not self.key_hex:
            cached = load_key_cache(self.data_dir, account_id)
            if cached:
                cached_key = cached.get("key_hex", "")
                if cached_key and len(cached_key) == 64:
                    cached_profile = PROFILE_3X if account["generation"] == "3x" else PROFILE_4X
                    mode = verify_key_any(cached_profile, bytes.fromhex(cached_key), probe)
                    if mode:
                        self.key_hex = cached_key
                        self.key_mode = mode
                        self.key_map = dict(cached.get("key_map") or {})
                        self.key_source = "cache"
            if not self.key_hex:
                raise BridgeError("缓存密钥已失效，请重新启动监听",
                                  "CACHE_UNAVAILABLE")
        # Key precedence: env override > operator-injected (/key) > memory scan.
        # An earlier operator key must survive a failed /start retry.
        env_key = os.environ.get("DFH_WECHAT_DECRYPT_KEY", "").strip().lower()
        if env_key:
            if len(env_key) != 64 or any(ch not in "0123456789abcdef" for ch in env_key):
                raise BridgeError("DFH_WECHAT_DECRYPT_KEY 必须是 64 位十六进制字符", "KEY_FORMAT_INVALID")
            mode = verify_key_any(self.profile, bytes.fromhex(env_key), probe)
            if not mode:
                raise BridgeError("DFH_WECHAT_DECRYPT_KEY 与当前微信账号数据库不匹配", "KEY_INVALID")
            self.key_hex = env_key
            self.key_mode = mode
            self.key_source = "env"
        elif not self.key_hex:
            # --- try key cache before expensive memory scan ---
            cached = load_key_cache(self.data_dir, account_id)
            if cached:
                cached_key = cached.get("key_hex", "")
                if cached_key and len(cached_key) == 64:
                    cached_profile = PROFILE_3X if account["generation"] == "3x" else PROFILE_4X
                    mode = verify_key_any(cached_profile, bytes.fromhex(cached_key), probe)
                    if mode:
                        log("⚡ 密钥缓存命中，跳过内存扫描")
                        self.key_hex = cached_key
                        self.key_mode = mode
                        self.key_map = dict(cached.get("key_map") or {})
                        self.key_source = "cache"
                    else:
                        log("⚠️ 密钥缓存失效，重新扫描")
                        invalidate_key_cache(self.data_dir, account_id)
            if not self.key_hex:
                self.key_source = ""
                self._scan_key(account, probe)
        if not self.key_hex:
            code = self.scan_code or "KEY_NOT_FOUND"
            raise BridgeError(self.scan_note or "未能取得数据库密钥", code, self.scan_details)
        # Persist key to cache immediately so next start skips scanning
        if self.key_source != "cache":
            _pname = "3x" if (self.profile is PROFILE_3X) else "4x"
            save_key_cache(self.data_dir, account_id, self.key_hex, self.key_mode,
                           self.key_map, _pname)
        self.error = ""
        self.error_code = ""
        self.status = "starting"
        self.phase = "decrypting"
        self._decrypt_tree(account["directory"], account["generation"])
        self.account = account
        self._refresh_wal()
        self._load_contacts()
        log(f"rooms loaded: {sum(1 for room, name in self.rooms.items() if room.endswith('@chatroom') and name)}")
        self.status = "monitoring"
        self.phase = "monitoring"
        self.stop_event.clear()
        self.monitor_thread = threading.Thread(target=self._monitor_loop, daemon=True)
        self.monitor_thread.start()

    def _scan_key(self, account: dict, probe: str) -> None:
        self.phase = "acquiring_keys"
        names = {"wechat.exe", "weixin.exe"}
        pids = enumerate_pids(names)
        log(f"扫描进程: {pids}")
        if not pids:
            self.scan_code = "WECHAT_PROCESS_NOT_FOUND"
            self.scan_note = "未发现 WeChat.exe/Weixin.exe 进程，请先启动并登录微信"
            self.scan_details = {"pids": [], "generation": account["generation"]}
            log(self.scan_note)
            return
        scan_total_start = time.monotonic()
        scan_rows = []
        for pid in pids:
            reader = MemoryReader(pid)
            try:
                details = {"pid": pid, "open_error": reader.open_error}
                if not reader.handle:
                    details["module_error"] = "OpenProcess failed"
                    scan_rows.append(details)
                    log(f"⚠️ pid={pid} OpenProcess 失败: {reader.open_error}")
                    continue
                log(f"🔎 pid={pid} 开始扫描内存密钥 (generation={account['generation']}) probe={probe}")
                pid_start = time.monotonic()
                if account["generation"] == "3x":
                    keys = find_keys_3x(reader, probe)
                    details["legacy_matches"] = len(keys)
                    log(f"   legacy_matches={len(keys)} 耗时={time.monotonic()-pid_start:.1f}s")
                else:
                    keys = find_keys_4x(reader, probe, details)
                    log(f"   module={details.get('module')} candidates={details.get('candidates')} "
                        f"salt_hits={details.get('salt_hits')} xor_hits={details.get('xor_hits')} "
                        f"private_scan_complete={details.get('private_scan_complete')} "
                        f"private_budget_exhausted={details.get('private_budget_exhausted')} "
                        f"module_error={details.get('module_error')} keys_found={len(keys)} "
                        f"耗时={time.monotonic()-pid_start:.1f}s")
                scan_rows.append(details)
                for key in keys:
                    profile = self.profile or (PROFILE_3X if account["generation"] == "3x" else PROFILE_4X)
                    self.profile = profile
                    self.key_hex = key
                    self.key_mode = details.get("key_mode") or verify_key_any(profile, bytes.fromhex(key), probe) or ("raw" if account["generation"] == "4x" else "passphrase")
                    self.key_map = dict(details.get("key_map") or {})
                    if os.path.abspath(probe) not in self.key_map:
                        self.key_map[os.path.abspath(probe)] = key
                        self.key_map[os.path.basename(probe)] = key
                    self.key_source = "memory-scan"
                    self.scan_code = "KEY_FOUND"
                    if details.get("matched_directory"):
                        account["directory"] = details["matched_directory"]
                        account["label"] = details.get("matched_account") or account["label"]
                        account["id"] = details.get("matched_id") or account["id"]
                    self.scan_details = {"pids": scan_rows, "generation": account["generation"]}
                    log(f"✅ 已取得数据库密钥 总耗时={time.monotonic()-scan_total_start:.1f}s")
                    return
            finally:
                reader.close()
        total_elapsed = time.monotonic() - scan_total_start
        self.scan_details = {"pids": scan_rows, "generation": account["generation"]}
        if (not any(row.get("module") for row in scan_rows)
                and any(row.get("module_error") for row in scan_rows)):
            self.scan_code = "WECHAT_MODULE_UNAVAILABLE"
            self.scan_note = "微信进程可见，但无法读取 Weixin.dll 模块；请用与微信相同或更高权限启动客户端"
        elif account["generation"] == "4x":
            private_scan_complete = any(row.get("private_scan_complete") for row in scan_rows)
            if private_scan_complete:
                self.scan_code = "KEY_CACHE_NOT_FOUND"
                self.scan_note = ("模块与已扫描的私有内存中都未发现可校验的明文或异或掩码密钥缓存；"
                                  "这只表示缓存特征未命中，不能据此断言数据库密钥不存在或不驻留")
            else:
                self.scan_code = "KEY_SCAN_INCOMPLETE"
                self.scan_note = ("Weixin.dll 模块扫描已完成，但旧式密钥缓存命中为 0；"
                                  "私有内存扫描未执行或未完整覆盖，因此目前不能判断密钥是否驻留")
        else:
            self.scan_code = "KEY_SCAN_MISS"
            self.scan_note = "微信进程可读但未找到可校验密钥，请检查微信版本和采集端权限"
        log(f"❌ 密钥扫描失败 code={self.scan_code} 总耗时={total_elapsed:.1f}s")
        log(self.scan_note)
        log(f"🔍 扫描详情: {json.dumps(self.scan_details, ensure_ascii=False, default=str)}")

    # -- contacts ---------------------------------------------------------
    def _remember_user(self, contacts: dict[str, str], rooms: dict[str, str], user, *names) -> None:
        user = decode_wx_text(user)
        if not user:
            return
        display = next((name for name in (decode_wx_text(value) for value in names) if name), "")
        if display:
            contacts[user] = display
        if user.endswith("@chatroom"):
            if display:
                rooms[user] = display
            elif user not in rooms:
                rooms[user] = contacts.get(user, "")

    def _load_contact_file(self, path: str, contacts: dict[str, str], rooms: dict[str, str]) -> None:
        import sqlite3
        conn = None
        try:
            conn = sqlite3.connect(f"file:{path}?mode=ro", uri=True)
            tables = table_names(conn)
            for logical, actual in tables.items():
                cols = column_names(conn, actual)
                if logical in {"contact", "stranger", "rcontact"} or (logical.startswith("rcontact") and "ext" not in logical):
                    user_col = pick_column(cols, "username", "UserName")
                    if not user_col:
                        continue
                    nick_col = pick_column(cols, "nick_name", "NickName", "nickname")
                    remark_col = pick_column(cols, "remark", "Remark")
                    fields = [user_col] + [col for col in (nick_col, remark_col) if col]
                    for row in conn.execute(f"SELECT {', '.join(quote_ident(col) for col in fields)} FROM {quote_ident(actual)}"):
                        self._remember_user(contacts, rooms, *row)
                elif logical in {"chatroom", "chat_room"}:
                    user_col = pick_column(cols, "username", "UserName", "ChatRoomName")
                    name_col = pick_column(cols, "ChatRoomName", "nick_name", "NickName", "nickname")
                    if not user_col:
                        continue
                    select = [user_col] + ([name_col] if name_col and name_col != user_col else [])
                    for row in conn.execute(f"SELECT {', '.join(quote_ident(col) for col in select)} FROM {quote_ident(actual)}"):
                        room = decode_wx_text(row[0])
                        name = decode_wx_text(row[1]) if len(row) > 1 else ""
                        if room.endswith("@chatroom"):
                            self._remember_user(contacts, rooms, room, name, contacts.get(room, ""))
                        elif name.endswith("@chatroom"):
                            self._remember_user(contacts, rooms, name, room, contacts.get(name, ""))
                elif logical in {"sessiontable", "session"}:
                    user_col = pick_column(cols, "username", "UserName", "strUsrName")
                    if not user_col:
                        continue
                    for row in conn.execute(f"SELECT {quote_ident(user_col)} FROM {quote_ident(actual)}"):
                        user = decode_wx_text(row[0])
                        if user.endswith("@chatroom"):
                            self._remember_user(contacts, rooms, user, contacts.get(user, ""))
                elif logical == "name2id":
                    user_col = pick_column(cols, "user_name", "username", "UserName")
                    if not user_col:
                        continue
                    for row in conn.execute(f"SELECT {quote_ident(user_col)} FROM {quote_ident(actual)}"):
                        user = decode_wx_text(row[0])
                        if user.endswith("@chatroom"):
                            self._remember_user(contacts, rooms, user, contacts.get(user, ""))
        except sqlite3.Error:
            return  # corrupt/foreign contact db: skip without blocking
        finally:
            if conn is not None:
                try:
                    conn.close()
                except sqlite3.Error:
                    pass

    def _load_contacts(self) -> None:
        if not self.work_dir or not os.path.isdir(self.work_dir):
            with self.lock:
                self.contacts = {}
                self.rooms = {}
            return
        files = os.listdir(self.work_dir)
        contact_files = []
        message_files = []
        for file in files:
            lowered = file.lower()
            if not lowered.endswith(".db") or "fts" in lowered or "media" in lowered:
                continue
            path = os.path.join(self.work_dir, file)
            if "micromsg" in lowered or "contact" in lowered or "session" in lowered:
                contact_files.append(path)
            elif "msg" in lowered or "message" in lowered:
                message_files.append(path)
        # Rebuild only when at least one contact DB has changed on disk.
        all_paths = contact_files + message_files
        new_mtimes = {}
        changed = False
        for path in all_paths:
            try:
                mt = os.path.getmtime(path)
            except OSError:
                mt = 0.0
            new_mtimes[path] = mt
            if self._contact_mtimes.get(path) != mt:
                changed = True
        if not changed and self.contacts:
            return  # nothing changed; keep the existing contact/room dicts
        contacts: dict[str, str] = {}
        rooms: dict[str, str] = {}
        for path in contact_files:
            self._load_contact_file(path, contacts, rooms)
        for path in message_files:
            self._load_contact_file(path, contacts, rooms)
        self._contact_mtimes = new_mtimes
        with self.lock:
            self.contacts = contacts
            self.rooms = rooms

    # -- message polling --------------------------------------------------
    def _monitor_loop(self) -> None:
        while not self.stop_event.is_set():
            found = 0
            try:
                self._wal_applied.clear()
                self._refresh_wal()
                self._load_contacts()
                found = self._poll_messages()
            except Exception as exc:  # keep the loop alive
                log(f"monitor error: {exc}")
            if self._dirty_seq:
                self._save_seq()
                self._save_cursor()
                self._dirty_seq = False
            # Adaptive cadence: stay fast while traffic flows, back off when idle.
            delay = 0.3 if found else self.POLL_SECONDS
            self.stop_event.wait(delay)

    def _refresh_wal(self) -> None:
        if not self.account:
            return
        roots = ([os.path.join(self.account["directory"], "Msg")]
                 if self.account["generation"] == "3x"
                 else [os.path.join(self.account["directory"], "db_storage")])
        for root in roots:
            for base, _dirs, files in os.walk(root):
                for name in files:
                    if not name.endswith("-wal"):
                        continue
                    wal = os.path.join(base, name)
                    # Skip WALs that have not changed since we last applied them.
                    try:
                        mtime = os.path.getmtime(wal)
                    except OSError:
                        continue
                    if self._wal_mtimes.get(wal) == mtime:
                        continue
                    rel = os.path.relpath(wal[:-4], self.account["directory"]).replace(os.sep, "_")
                    dst = os.path.join(self.work_dir, rel)
                    if os.path.exists(dst):
                        try:
                            original = wal[:-4]
                            resolved = self._key_for_db(original)
                            if resolved:
                                key, raw = resolved
                                applied = apply_wal(self.profile, key, wal, dst, raw=raw)
                            else:
                                applied = apply_wal(self.profile, bytes.fromhex(self.key_hex), wal, dst, raw=self.key_mode == "raw")
                            if applied:
                                # Record that this plaintext file was updated so the
                                # connection pool and Name2Id cache are invalidated.
                                self._wal_applied.add(dst)
                        except Exception as extra:
                            log(f"wal apply {rel}: {extra}")
                    # Update mtime regardless of apply outcome to avoid re-trying a
                    # WAL that decrypt consistently fails on (e.g. wrong key variant).
                    self._wal_mtimes[wal] = mtime

    def _poll_messages(self) -> int:
        import sqlite3
        found = 0
        current = set()
        for file in os.listdir(self.work_dir):
            if not is_message_db_file(file):
                continue
            path = os.path.join(self.work_dir, file)
            current.add(file)
            # WAL pages were merged into the plaintext copy this cycle: the pooled
            # connection's page cache is stale, so drop it (and Name2Id caches).
            if path in self._wal_applied:
                self._drop_conn(file)
            conn = self._db_conns.get(file)
            if conn is None:
                try:
                    conn = sqlite3.connect(f"file:{path}?mode=ro", uri=True)
                except sqlite3.Error:
                    continue
                self._db_conns[file] = conn
            try:
                tables = {row[0] for row in conn.execute("SELECT name FROM sqlite_master WHERE type='table'")}
                if self.account and self.account["generation"] == "3x" and "MSG" in tables:
                    found += self._poll_3x(conn, file)
                elif self.account and self.account["generation"] == "4x":
                    for table in tables:
                        if table.startswith("Msg_"):
                            found += self._poll_4x(conn, file, table)
            except sqlite3.Error:
                # Stale handle or corrupt copy: drop it so the next cycle reconnects.
                self._drop_conn(file)
        # Drop pooled connections for files that disappeared from work_dir.
        for file in list(self._db_conns):
            if file not in current:
                self._drop_conn(file)
        return found

    def _drop_conn(self, file: str) -> None:
        conn = self._db_conns.pop(file, None)
        self._name2id_cache.pop(file, None)
        self._session_cache.pop(file, None)
        self._digest_map_cache.pop(file, None)
        if conn is not None:
            # Windows locks open files: a leaked read handle would wedge the
            # decrypted copy (and the temp dir cleanup) forever.
            try:
                conn.close()
            except Exception:
                pass

    def _seq_path(self) -> str:
        return os.path.join(self.data_dir, "seq.json")

    def _load_seq(self) -> int:
        """Resume the SSE counter across restarts so event ids never regress.
        The desktop persists its cursor; restarted ids would be treated as
        duplicates, silently dropping every new message."""
        try:
            with open(self._seq_path(), "r", encoding="utf-8") as handle:
                return int(json.load(handle).get("sse_seq", 0))
        except (OSError, ValueError, json.JSONDecodeError):
            return 0  # first run: materialized on first emit / stop

    def _save_seq(self) -> None:
        try:
            os.makedirs(self.data_dir, exist_ok=True)
            with open(self._seq_path(), "w", encoding="utf-8") as handle:
                json.dump({"sse_seq": getattr(self, "sse_seq", 0)}, handle)
        except OSError:
            pass  # counter persistence must never break message delivery

    def _cursor_path(self) -> str:
        return os.path.join(self.data_dir, "cursor.json")

    def _load_cursor(self) -> dict:
        try:
            with open(self._cursor_path(), "r", encoding="utf-8") as handle:
                raw = json.load(handle)
            # stored as {"key": [create_time, local_id]}
            return {k: tuple(v) for k, v in raw.items() if isinstance(v, list) and len(v) == 2}
        except (OSError, ValueError, json.JSONDecodeError):
            return {}

    def _save_cursor(self) -> None:
        try:
            os.makedirs(self.data_dir, exist_ok=True)
            with open(self._cursor_path(), "w", encoding="utf-8") as handle:
                json.dump({k: list(v) for k, v in self.cursor.items()}, handle)
        except OSError:
            pass
    def _emit(self, event: dict) -> None:
        with self.lock:
            self.sse_seq += 1
            payload = json.dumps(event, ensure_ascii=False)
            # Maintain replay ring for SSE reconnect (Last-Event-ID). Keep last 500 events.
            self.sse_ring.append((self.sse_seq, payload))
            if len(self.sse_ring) > 500:
                self.sse_ring = self.sse_ring[-500:]
            self._dirty_seq = True
            for sid, send in list(self.sse_clients):
                try:
                    send(f"id: {self.sse_seq}\nevent: message\ndata: {payload}\n\n")
                except Exception:
                    self.sse_clients = [row for row in self.sse_clients if row[0] != sid]

    @staticmethod
    def _split_group(content: str) -> tuple[str, str]:
        match = re.match(r"^([^:\n@][^:\n]{0,127}):\r?\n([\s\S]+)$", content)
        if match:
            return match.group(1).strip(), match.group(2).strip()
        return "", content.strip()

    def _poll_3x(self, conn, file: str) -> int:
        if file not in self.cursor:
            # First open: initialize to tail so we only deliver new messages.
            tail = conn.execute(
                "SELECT CreateTime, localId FROM MSG ORDER BY CreateTime DESC, localId DESC LIMIT 1"
            ).fetchone()
            self.cursor[file] = tuple(tail) if tail else (0, 0)
            self._dirty_seq = True  # persist the tail position
        last = self.cursor.get(file, (0, 0))
        rows = conn.execute(
            "SELECT localId, MsgSvrID, Type, SubType, CreateTime, IsSender, StrTalker, StrContent, CompressContent, BytesExtra "
            "FROM MSG WHERE (CreateTime, localId) > (?, ?) AND Type IN (1, 10000) ORDER BY CreateTime, localId LIMIT 500",
            last,
        ).fetchall()
        emitted = 0
        for local_id, svr_id, msg_type, _sub, created, is_sender, talker, content, _compress, _extra in rows:
            if not content:
                continue
            body = content if isinstance(content, str) else (content or b"").decode("utf-8", "ignore")
            is_group = talker.endswith("@chatroom")
            if msg_type == 10000:
                self._emit_recall(local_id, svr_id, created, talker, body, file)
                emitted += 1
                continue
            display = body
            if is_group:
                sender_id, display = self._split_group(body)
                if not sender_id:
                    sender_id = self.account["label"] if is_sender else ""
            elif is_sender:
                continue  # self private message: skip
            else:
                sender_id = talker
            if not sender_id:
                continue
            self.cursor[file] = (created, local_id)
            self._emit({
                "type": "文本", "username": talker, "content": display,
                "timestamp": int(created), "msg_id": str(svr_id or 0) or f"{created}{local_id:010d}",
                "local_id": local_id, "chat": self.rooms.get(talker, self.contacts.get(talker, "")),
                "sender_id": sender_id, "sender_profile": self.contacts.get(sender_id, ""),
                "chat_profile": self.rooms.get(talker, self.contacts.get(talker, "")),
                "is_self_message": bool(is_sender), "is_group": is_group,
                "message_id": f"{file}:{local_id}",
            })
            emitted += 1
        return emitted

    REVOKE_RE = re.compile(r"revokemsg[\s\S]{0,200}?newmsgid[=\"\\s>]+(\d+)", re.IGNORECASE)

    def _emit_recall(self, local_id, svr_id, created, talker, body: str, file: str) -> None:
        """Type-10000 system rows carry a revokemsg xml naming the withdrawn
        message (newmsgid). Surface the target so the workbench can review and
        cancel the affected order; non-revoke system notices are skipped."""
        if "revokemsg" not in body:
            return
        match = self.REVOKE_RE.search(body)
        target_server_id = match.group(1) if match else ""
        self.cursor[file] = (int(created), local_id)
        self._emit({
            "type": "recall", "username": talker,
            "target_server_id": target_server_id,
            "timestamp": int(created),
            "msg_id": str(svr_id or 0) or f"{created}{local_id:08d}",
            "local_id": local_id, "is_group": talker.endswith("@chatroom"),
            "chat": self.rooms.get(talker, self.contacts.get(talker, "")),
            "chat_profile": self.rooms.get(talker, self.contacts.get(talker, "")),
            "message_id": f"{file}:{local_id}",
        })
    def _poll_4x(self, conn, file: str, table: str) -> int:
        cursor_key = table
        if cursor_key not in self.cursor:
            # First open: initialize to tail so we only deliver new messages.
            try:
                tail = conn.execute(
                    f"SELECT create_time, local_id FROM {table} ORDER BY create_time DESC, local_id DESC LIMIT 1"
                ).fetchone()
                self.cursor[cursor_key] = tuple(tail) if tail else (0, 0)
            except Exception:
                self.cursor[cursor_key] = (0, 0)
            self._dirty_seq = True  # persist the tail position
        last = self.cursor.get(cursor_key, (0, 0))
        try:
            rows = conn.execute(
                f"SELECT local_id, server_id, local_type, real_sender_id, create_time, message_content, WCDB_CT_message_content "
                f"FROM {table} WHERE (create_time, local_id) > (?, ?) AND (local_type & 4294967295) IN (1, 10000) "
                f"ORDER BY create_time, local_id LIMIT 500",
                last,
            ).fetchall()
            # Name2Id and session_names are stable between WAL applies: cache by file.
            if file not in self._name2id_cache:
                def _name_text(value) -> str:
                    if isinstance(value, bytes):
                        return value.decode("utf-8", "ignore").strip("\x00").strip()
                    return (value or "").strip("\x00").strip() if isinstance(value, str) else ""
                name_rows = {row[0]: _name_text(row[1]) for row in conn.execute("SELECT rowid, user_name FROM Name2Id")}
                try:
                    session_rows = [row[0] for row in conn.execute("SELECT user_name FROM Name2Id WHERE is_session = 1")]
                except sqlite3.Error:
                    session_rows = [row[0] for row in conn.execute("SELECT user_name FROM Name2Id")]
                session_names = [name for name in (_name_text(v) for v in session_rows) if name]
                self._name2id_cache[file] = name_rows
                self._session_cache[file] = session_names
                # Msg_<md5(talker)> reverse map: session names first, then known contacts/rooms.
                digest_map = {hashlib.md5(name.encode()).hexdigest(): name for name in session_names}
                for name in list(self.rooms) + list(self.contacts):
                    digest_map.setdefault(hashlib.md5(name.encode()).hexdigest(), name)
                self._digest_map_cache[file] = digest_map
        except sqlite3.Error:
            return 0
        name_rows = self._name2id_cache[file]
        # Table name is Msg_<md5(talker)>: reverse lookup is authoritative and
        # unambiguous even when one session DB file holds several conversations.
        table_talker = self._digest_map_cache[file].get(table[4:] if table.startswith("Msg_") else table) \
            or self._talker_for_table(table)
        emitted = 0
        my_wxid = self.account["label"] if self.account else ""
        for local_id, svr_id, _kind, sender_ref, created, content, compress_flag in rows:
            body = ""
            if compress_flag == 4 and content:
                try:
                    import zstandard
                    body = zstandard.ZstdDecompressor().decompress(content).decode("utf-8", "ignore")
                except Exception:
                    body = (content or b"").decode("utf-8", "ignore")
            elif isinstance(content, bytes):
                body = content.decode("utf-8", "ignore")
            elif isinstance(content, str):
                body = content
            if not body:
                continue
            username = table_talker
            is_group = username.endswith("@chatroom")
            # 4.x stores sender in real_sender_id (rowid into Name2Id), never in content prefix.
            # sender_ref may be NULL (0 / None) for system messages — skip those.
            sender_id = name_rows.get(sender_ref or 0, "") if isinstance(sender_ref, int) else ""
            if is_group:
                if not sender_id:
                    continue  # no sender → system/recall message, skip
            else:
                # 1-on-1: sender is the talker (other party) or ourselves.
                if not sender_id:
                    sender_id = username
                if sender_id == my_wxid:
                    continue  # outbound message, skip
            if not username or not sender_id:
                continue
            self.cursor[cursor_key] = (created, local_id)
            self._emit({
                "type": "文本", "username": username, "content": body,
                "timestamp": int(created), "msg_id": str(svr_id or 0) or f"{created}{local_id:08d}",
                "local_id": local_id, "sender_id": sender_id,
                "sender_profile": self.contacts.get(sender_id, ""),
                "chat_profile": self.rooms.get(username, self.contacts.get(username, "")),
                "is_self_message": False, "is_group": is_group,
                "message_id": f"{table}:{local_id}",
            })
            emitted += 1
        return emitted

    def _talker_for_table(self, table: str) -> str:
        """Msg_<md5(talker)> — reverse lookup via contact nicknames is ambiguous;
        the caller binds rooms by group name, so resolve through ChatRoom mapping."""
        cached = self._talker_cache.get(table)
        if cached is not None:
            return cached
        digest = table[4:]
        for room in self.rooms:
            if hashlib.md5(room.encode()).hexdigest() == digest:
                self._talker_cache[table] = room
                return room
        for contact in self.contacts:
            if hashlib.md5(contact.encode()).hexdigest() == digest:
                self._talker_cache[table] = contact
                return contact
        return ""

    # -- lifecycle ---------------------------------------------------------
    def stop(self) -> None:
        self.stop_event.set()
        self._save_seq()
        self._save_cursor()
        if self.monitor_thread and self.monitor_thread is not threading.current_thread():
            self.monitor_thread.join(timeout=5)
        # Close all pooled connections before wiping the plaintext tree.
        # Windows will not release file handles held by open SQLite connections,
        # and shutil.rmtree would then leave files behind silently.
        for file in list(self._db_conns):
            self._drop_conn(file)
        self._wal_mtimes.clear()
        self._contact_mtimes.clear()
        self._talker_cache.clear()
        self._digest_map_cache.clear()
        # Keep plaintext tree between restarts for incremental decryption.
        # Set DFH_BRIDGE_KEEP_PLAIN=0 to force wipe (original behaviour).
        if os.environ.get("DFH_BRIDGE_KEEP_PLAIN", "1").strip() == "0":
            work_dir = self.work_dir
            if work_dir and os.path.isdir(work_dir):
                # Windows releases file handles asynchronously; retry the wipe.
                for _attempt in range(6):
                    shutil.rmtree(work_dir, ignore_errors=True)
                    if not os.path.isdir(work_dir):
                        log("plain db cache wiped")
                        break
                    time.sleep(0.5)
                if os.path.isdir(work_dir):
                    survivors = []
                    for base, _dirs, files in os.walk(work_dir):
                        for name in files:
                            survivors.append(os.path.relpath(os.path.join(base, name), work_dir))
                    log(f"plain db cache wipe incomplete, survivors: {survivors}")
        else:
            log("📂 plain db 缓存已保留，下次启动走增量解密")
        self.work_dir = ""
        self.status = "idle"
        self.phase = "idle"
        self.error = ""
        self.error_code = ""
        self.account = None


# ---------------------------------------------------------------------------
# HTTP surface
# ---------------------------------------------------------------------------

class BridgeServer:
    def __init__(self, token: str, data_dir: str):
        self.token = token
        self.bridge = Bridge(data_dir)
        self.httpd: ThreadingHTTPServer | None = None

    def authed(self, headers) -> bool:
        provided = headers.get("X-Wechat-Control-Token", "")
        return hmac_mod.compare_digest(provided, self.token)

    def sse_send(self, sid: int, chunk: str) -> None:
        # stored in bridge.sse_clients by the stream handler
        pass

    def handle(self, handler: BaseHTTPRequestHandler) -> None:
        path = handler.path.split("?")[0]
        try:
            if not self.authed(handler.headers) and path not in ("/health",):
                handler.send_response(403)
                handler.end_headers()
                return
            if path == "/health":
                body = {"ok": True, "protocol": 2, "unified_start_protocol": 2,
                        "reconnect_cache_only": 1, "status": self.bridge.status}
            elif path == "/accounts" and handler.command == "GET":
                rows = []
                for row in self.bridge.accounts():
                    rows.append({"id": row["id"], "label": row["label"], "directory": row["directory"],
                                 "wxid": row["label"], "generation": row["generation"],
                                 "lastActive": int(row.get("lastActive") or 0)})
                body = {"ok": True, "accounts": rows}
            elif path == "/start" and handler.command == "POST":
                length = int(handler.headers.get("Content-Length") or 0)
                try:
                    payload = json.loads(handler.rfile.read(length) or b"{}")
                except json.JSONDecodeError:
                    payload = {}
                account_id_req = payload.get("accountId", "")
                cache_only_req = bool(payload.get("cacheOnly", False))
                # Non-blocking: run start() in a daemon thread, return immediately.
                # Client polls /status to track acquiring_keys->decrypting->monitoring.
                if self.bridge._start_thread and self.bridge._start_thread.is_alive():
                    body = {"ok": False, "error": "启动已在进行中，请轮询 /status", "error_code": "START_IN_PROGRESS"}
                else:
                    def _run_start(aid=account_id_req, co=cache_only_req):
                        try:
                            self.bridge.start(aid, cache_only=co)
                        except BridgeError as exc:
                            self.bridge.status = "error"
                            self.bridge.error = str(exc)[:300]
                            self.bridge.error_code = exc.code
                        except Exception as exc:
                            log(f"start failed: {exc}")
                            self.bridge.status = "error"
                            self.bridge.error = str(exc)[:300]
                            self.bridge.error_code = "START_FAILED"
                    t = threading.Thread(target=_run_start, daemon=True)
                    self.bridge._start_thread = t
                    t.start()
                    body = {"ok": True, "async": True}
            elif path == "/status":
                with self.bridge.lock:
                    named_rooms = sum(1 for room, name in self.bridge.rooms.items()
                                      if str(room).endswith("@chatroom") and decode_wx_text(name))
                # 3.0.83: Local binding view support
                account = self.bridge.account or {}
                wxid = account.get("label", "")
                # Determine submit skip reason based on binding state
                # For now, return empty string (no skip) if we have a wxid
                submit_skip_reason = "" if wxid else "当前无可提交的业务员绑定，仅展示"
                body = {"ok": True, "monitoring": self.bridge.status == "monitoring",
                        "starting": self.bridge.status == "starting", "phase": self.bridge.phase,
                        "account_id": account.get("id", ""),
                        "wxid": wxid,
                        "key_source": self.bridge.key_source, "key_scan_code": self.bridge.scan_code,
                        "key_scan_note": self.bridge.scan_note, "key_scan_details": self.bridge.scan_details,
                        "error": self.bridge.error, "error_code": self.bridge.error_code,
                        "room_count": named_rooms,
                        "submit_skip_reason": submit_skip_reason}
            elif path == "/local-binding-view" and handler.command == "GET":
                with self.bridge.lock:
                    account = self.bridge.account or {}
                    wxid = account.get("label", "")
                    submit_skip_reason = "" if wxid else "当前无可提交的业务员绑定，仅展示"
                    body = {"ok": True, "wxid": wxid,
                            "account": {"id": account.get("id", ""), "label": wxid, "directory": account.get("directory", "")},
                            "submit_skip_reason": submit_skip_reason,
                            "is_supported": True}
            elif path == "/rooms" and handler.command == "GET":
                with self.bridge.lock:
                    snapshot = list(self.bridge.rooms.items())
                rooms = []
                for room, name in snapshot:
                    group_id = decode_wx_text(room)
                    group_name = decode_wx_text(name)
                    if group_id.endswith("@chatroom") and group_name:
                        rooms.append({"group_id": group_id, "group_name": group_name})
                body = {"ok": True, "rooms": rooms}
            elif path == "/key" and handler.command == "POST":
                length = int(handler.headers.get("Content-Length") or 0)
                try:
                    payload = json.loads(handler.rfile.read(length) or b"{}")
                except json.JSONDecodeError:
                    payload = {}
                try:
                    accepted = self.bridge.inject_key(payload.get("key", ""), payload.get("accountId", ""))
                    body = {"ok": accepted, "key_source": self.bridge.key_source}
                except ValueError as exc:
                    body = {"ok": False, "error": str(exc), "error_code": "KEY_INVALID"}
            elif path == "/stop" and handler.command == "POST":
                self.bridge.stop()
                body = {"ok": True}
            elif path == "/stream" and handler.command == "GET":
                self._stream(handler)
                return
            else:
                body = {"ok": False, "error": "unsupported"}
            payload = json.dumps(body, ensure_ascii=False).encode("utf-8")
            handler.send_response(200)
            handler.send_header("Content-Type", "application/json; charset=utf-8")
            handler.send_header("Content-Length", str(len(payload)))
            handler.end_headers()
            handler.wfile.write(payload)
        except (BrokenPipeError, ConnectionResetError):
            pass

    def _stream(self, handler: BaseHTTPRequestHandler) -> None:
        sid = id(handler)
        queue: list[str] = []
        ready = threading.Event()

        # Resume support: replay buffered events newer than Last-Event-ID.
        try:
            last_id = int(handler.headers.get("Last-Event-ID", "0"))
        except ValueError:
            last_id = 0
        replay = []
        if last_id > 0:
            with self.bridge.lock:
                replay = [(eid, payload) for eid, payload in self.bridge.sse_ring if eid > last_id]
        def send(chunk: str) -> None:
            queue.append(chunk)
            ready.set()

        with self.bridge.lock:
            self.bridge.sse_clients.append((sid, send))
        handler.send_response(200)
        handler.send_header("Content-Type", "text/event-stream")
        handler.send_header("Cache-Control", "no-store")
        handler.end_headers()
        try:
            handler.wfile.write(b": hb\n\n")
            for eid, payload in replay:
                handler.wfile.write(f"id: {eid}\nevent: message\ndata: {payload}\n\n".encode("utf-8"))
            handler.wfile.flush()
            while True:
                ready.wait(15)
                if queue:
                    chunk = "".join(queue)
                    queue.clear()
                    ready.clear()
                    handler.wfile.write(chunk.encode("utf-8"))
                    handler.wfile.flush()
                else:
                    handler.wfile.write(b": hb\n\n")
                    handler.wfile.flush()
        except (BrokenPipeError, ConnectionResetError, OSError):
            pass
        finally:
            with self.bridge.lock:
                self.bridge.sse_clients = [row for row in self.bridge.sse_clients if row[0] != sid]


def main() -> None:
    token = os.environ.get("DFH_BRIDGE_TOKEN", "")
    data_dir = os.environ.get("DFH_BRIDGE_DATA_DIR") or os.path.join(os.path.expanduser("~"), ".wechat-bridge")
    os.makedirs(data_dir, exist_ok=True)
    _open_log_file()
    log(f"bridge 启动 pid={os.getpid()} data_dir={data_dir}")
    log(f"密钥缓存: AES={'可用' if AES is not None else '不可用(pycryptodome未加载)'} seed={_cache_seed_source()}")
    server = BridgeServer(token, data_dir)
    port = 0
    args = sys.argv[1:]
    if "--port" in args:
        port = int(args[args.index("--port") + 1])
    _Handler.bridge_server = server
    httpd = ThreadingHTTPServer(("127.0.0.1", port), _Handler)
    actual = httpd.server_address[1]
    sys.stdout.write(f"PORT={actual}\n")
    sys.stdout.flush()

    def read_control() -> None:
        for line in sys.stdin:
            line = line.strip()
            if line.startswith("WXDL1-CLIENT "):
                challenge = line.split(" ", 1)[1].strip()
                digest = hmac_mod.new(token.encode(), challenge.encode(), hashlib.sha256).hexdigest()
                sys.stdout.write(f"WXDL1-READY {digest}\n")
                sys.stdout.flush()
            elif line == "STOP":
                httpd.shutdown()
                break
        else:
            # stdin EOF: the parent died. Exit so no orphaned bridge keeps files locked.
            log("stdin closed; exiting")
            httpd.shutdown()

    threading.Thread(target=read_control, daemon=True).start()
    httpd.serve_forever()


class _Handler(BaseHTTPRequestHandler):
    """Standard socketserver contract: (request, client_address, server).

    The BridgeServer instance rides on a class attribute set by the factory —
    a custom __init__ signature breaks ThreadingHTTPServer's 3-argument call.
    """
    server_version = "WechatDecryptBridge/1"
    bridge_server: "BridgeServer | None" = None

    def do_GET(self) -> None:
        self.bridge_server.handle(self)

    def do_POST(self) -> None:
        self.bridge_server.handle(self)

    def log_message(self, fmt: str, *args) -> None:  # quiet
        return


if __name__ == "__main__":
    main()
