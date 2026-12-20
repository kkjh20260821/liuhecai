"""Start the local preview Webman process against its existing JSON state."""
from __future__ import annotations

import os
import pathlib
import subprocess
import sys
import time
import urllib.request


ROOT = pathlib.Path(__file__).resolve().parents[2]
BACKEND = ROOT / "backend"
STATE = BACKEND / "runtime" / "preview-final-20261125.json"
PORT = int(sys.argv[1]) if len(sys.argv) > 1 else 8896
out_path = BACKEND / "runtime" / f"webman-{PORT}.out.log"
err_path = BACKEND / "runtime" / f"webman-{PORT}.err.log"
env = os.environ.copy()
env.update(
    {
        "APP_HOST": "127.0.0.1",
        "APP_PORT": str(PORT),
        "APP_ORIGIN": "http://127.0.0.1:5180",
        "DB_DRIVER": "json",
        "DFH_STATE_PATH": str(STATE),
        "COOKIE_SECURE": "false",
        "WEBMAN_WORKERS": "1",
        "DEMO_ACCESS_CODE": "local-demo-gate",
        "DEMO_LOGIN": "demo@example.test",
        "DEMO_PASSWORD": "ChangeMe_12345",
        "ALLOW_DEMO_SEED": "false",
    }
)
with out_path.open("ab") as out, err_path.open("ab") as err:
    flags = getattr(subprocess, "CREATE_NEW_PROCESS_GROUP", 0) | getattr(subprocess, "DETACHED_PROCESS", 0)
    child = subprocess.Popen(["php", "windows.php"], cwd=BACKEND, env=env, stdout=out, stderr=err, creationflags=flags)
for _ in range(60):
    try:
        with urllib.request.urlopen(f"http://127.0.0.1:{PORT}/health", timeout=2) as response:
            if response.status == 200:
                print(child.pid)
                raise SystemExit(0)
    except OSError:
        time.sleep(0.25)
if child.poll() is None:
    child.terminate()
raise RuntimeError(f"Webman did not start; inspect {err_path}")
