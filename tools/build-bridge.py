#!/usr/bin/env python3
"""Build a standalone bridge_server.exe via Nuitka (channel B distribution).

Output: desktop/dist/bridge/bridge_server.exe + bridge-manifest.json
  { "version": ..., "sha256": { "bridge_server.exe": ... }, "python": "3.12" }
The desktop prefers DFH_WECHAT_DECRYPT_EXE (or resources/wechat-decrypt/bridge_server.exe)
over the .py script, so a packaged EXE removes the target machine's Python and
pycryptodome/zstandard requirements entirely.

Usage:
  python tools/build-bridge.py                 # build exe + manifest into desktop/dist/bridge
  python tools/build-bridge.py --check         # verify an existing build's hashes
  python tools/build-bridge.py --publish       # also copy the build into desktop/resources/wechat-decrypt
  python tools/build-bridge.py --version 0.2.1 # stamp the manifest (CI passes the tag)

The desktop reads `resources/wechat-decrypt/bridge_server.exe` and verifies it
against the sibling `bridge-manifest.json`, so --publish is what makes a build
part of the shipped client. It is opt-in because a local build during
development should not silently replace the committed resource copy.
"""
from __future__ import annotations

import argparse
import hashlib
import json
import os
import re
import shutil
import subprocess
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
BRIDGE_SRC = ROOT / "desktop" / "resources" / "wechat-decrypt-bridge" / "bridge_server.py"
OUT_DIR = ROOT / "desktop" / "dist" / "bridge"
MANIFEST = OUT_DIR / "bridge-manifest.json"
PUBLISH_DIR = ROOT / "desktop" / "resources" / "wechat-decrypt"
PUBLISH_MANIFEST = PUBLISH_DIR / "bridge-manifest.json"
EXE_NAME = "bridge_server.exe"
VERSION_RE = re.compile(r"^[0-9A-Za-z][0-9A-Za-z._+-]{0,63}$")


def sha256(path: Path) -> str:
    digest = hashlib.sha256()
    with open(path, "rb") as handle:
        for chunk in iter(lambda: handle.read(1 << 20), b""):
            digest.update(chunk)
    return digest.hexdigest()


def normalize_version(value: str | None) -> str:
    version = (value or os.environ.get("BRIDGE_VERSION") or "local").strip()
    if not VERSION_RE.match(version):
        raise SystemExit(f"invalid bridge version: {version!r}")
    return version


def build(python: str, version: str, publish: bool) -> int:
    if not BRIDGE_SRC.exists():
        print(f"bridge source missing: {BRIDGE_SRC}", file=sys.stderr)
        return 1
    OUT_DIR.mkdir(parents=True, exist_ok=True)
    cmd = [
        python, "-m", "nuitka",
        "--onefile",
        "--assume-yes-for-downloads",
        f"--output-dir={OUT_DIR}",
        f"--output-filename={EXE_NAME}",
        # The bridge imports ctypes/sqlite3/http.server only from the stdlib plus
        # optional pycryptodome/zstandard — keep them included explicitly.
        "--include-package=Crypto",
        "--noinclude-pytest-mode=nofollow",
        "--noinclude-unittest-mode=nofollow",
        "--nofollow-import-to=Crypto.SelfTest",
        "--include-package=zstandard",
        "--windows-console-mode=force",  # the desktop reads PORT=/WXDL1-READY from stdout
        str(BRIDGE_SRC),
    ]
    print("+", " ".join(cmd))
    result = subprocess.run(cmd)
    if result.returncode != 0:
        return result.returncode
    exe = OUT_DIR / EXE_NAME
    if not exe.exists():
        print("Nuitka reported success but no exe was produced", file=sys.stderr)
        return 1
    manifest = {
        "version": version,
        "python": f"{sys.version_info.major}.{sys.version_info.minor}",
        "sha256": {EXE_NAME: sha256(exe)},
        "entry": {"cmd": EXE_NAME, "args": ["--port", "0"]},
    }
    MANIFEST.write_text(json.dumps(manifest, indent=2) + "\n", encoding="utf-8")
    print(f"built {exe} ({exe.stat().st_size} bytes)")
    print(f"manifest {MANIFEST}")
    if publish:
        PUBLISH_DIR.mkdir(parents=True, exist_ok=True)
        shutil.copy2(exe, PUBLISH_DIR / EXE_NAME)
        PUBLISH_MANIFEST.write_text(json.dumps(manifest, indent=2) + "\n", encoding="utf-8")
        print(f"published {PUBLISH_DIR / EXE_NAME}")
    return 0


def check(directory: Path, manifest_path: Path, require_publish: bool = False) -> int:
    if not manifest_path.exists():
        print(f"no manifest at {manifest_path}", file=sys.stderr)
        return 1
    data = json.loads(manifest_path.read_text(encoding="utf-8"))
    expected = data.get("sha256") or {}
    if EXE_NAME not in expected:
        print(f"manifest does not pin {EXE_NAME}", file=sys.stderr)
        return 1
    for name, digest in expected.items():
        path = directory / name
        if not path.exists():
            print(f"missing {name} in {directory}", file=sys.stderr)
            return 1
        actual = sha256(path)
        if actual != digest:
            print(f"hash mismatch {name}: {actual} != {digest}", file=sys.stderr)
            return 1
        print(f"ok {name} = {actual[:16]}…")
    if require_publish:
        if not (PUBLISH_DIR / EXE_NAME).exists():
            print(f"published bridge missing: {PUBLISH_DIR / EXE_NAME}", file=sys.stderr)
            return 1
        published = sha256(PUBLISH_DIR / EXE_NAME)
        if published != expected[EXE_NAME]:
            print(f"published bridge differs from manifest: {published} != {expected[EXE_NAME]}", file=sys.stderr)
            return 1
        if not PUBLISH_MANIFEST.exists() or json.loads(PUBLISH_MANIFEST.read_text(encoding="utf-8")) != data:
            print("published manifest differs from the build manifest", file=sys.stderr)
            return 1
        print(f"published {EXE_NAME} matches the build manifest")
    print("bridge distribution verified")
    return 0


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("--check", action="store_true", help="verify an existing build instead of building")
    parser.add_argument("--publish", action="store_true", help="copy the build into desktop/resources/wechat-decrypt")
    parser.add_argument("--version", default=None, help="manifest version stamp (default: $BRIDGE_VERSION or 'local')")
    parser.add_argument("--python", default=sys.executable)
    args = parser.parse_args(argv)
    version = normalize_version(args.version)
    if args.check:
        return check(OUT_DIR, MANIFEST, require_publish=args.publish)
    return build(args.python, version, args.publish)


if __name__ == "__main__":
    sys.exit(main())