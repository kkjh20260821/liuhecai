"""Run the mutating HTTP smoke only against a newly created fixture process."""
import json
import os
import pathlib
import re
import socket
import subprocess
import time
import urllib.request

root = pathlib.Path(__file__).resolve().parents[2]
backend = root / 'backend'
with socket.socket() as probe:
    assert probe.connect_ex(('127.0.0.1', 8789)) != 0, '8789 is occupied; finish the existing test first'
env = os.environ.copy()
env.update(DEMO_ACCESS_CODE='local-demo-gate', DEMO_LOGIN='demo@example.test', DEMO_PASSWORD='ChangeMe_12345', DB_DRIVER='json')
startup = backend / 'runtime' / f'verification-smoke-start-{os.getpid()}.log'
errors = startup.with_suffix('.err.log')
output = root / 'docs/verification/business-directory-http-2026-11-26.txt'
preview = backend / 'runtime/preview-final-20261125.json'
before = json.loads(preview.read_text(encoding='utf-8-sig')) if preview.exists() else None
succeeded = False
state = None
with startup.open('wb') as out, errors.open('wb') as err:
    child = subprocess.Popen(['php', 'scripts/browser-server.php', 'dashboard'], cwd=backend, env=env,
                             stdin=subprocess.DEVNULL, stdout=out, stderr=err, creationflags=subprocess.CREATE_NO_WINDOW)
try:
    for attempt in range(60):
        assert child.poll() is None, 'Fixture exited; inspect its startup log'
        try:
            with urllib.request.urlopen('http://127.0.0.1:8789/health', timeout=1) as response:
                if response.status == 200:
                    break
        except OSError:
            time.sleep(0.25)
    else:
        raise RuntimeError('Fixture startup timed out')
    match = re.search(r'Browser fixture: (verification-browser-[A-Za-z0-9_-]+\.json)', startup.read_text(encoding='utf-8-sig'))
    assert match, 'Fixture did not declare its isolated state'
    state = (backend / 'runtime' / match[1]).resolve()
    assert state.parent == (backend / 'runtime').resolve() and state.exists()
    env.update(DFH_STATE_PATH=str(state), DFH_TEST_ISSUES='true')
    with output.open('wb') as log:
        result = subprocess.run(['php', 'scripts/smoke.php', 'http://127.0.0.1:8789'], cwd=backend, env=env,
                                stdin=subprocess.DEVNULL, stdout=log, stderr=subprocess.STDOUT,
                                creationflags=subprocess.CREATE_NO_WINDOW, timeout=180)
    print(output.read_text(encoding='utf-8-sig'))
    assert result.returncode == 0, 'HTTP smoke failed; see its verification log'
    succeeded = True
finally:
    if child.poll() is None:
        child.terminate()
        child.wait(timeout=10)
    if before is not None:
        after = json.loads(preview.read_text(encoding='utf-8-sig'))
        for key in ['orders', 'salespersons', 'feedback', 'accountBusiness', 'payments', 'walletReceipts']:
            assert before.get(key) == after.get(key), f'Preview business state changed: {key}'
    # Keep startup logs on failure for diagnosis; successful fixture runs leave
    # no private state or sidecar directories behind in the shared runtime.
    if succeeded and state is not None:
        for path in (state, pathlib.Path(str(state) + '.security'), startup, errors):
            if path.is_dir():
                import shutil
                shutil.rmtree(path)
            elif path.exists():
                path.unlink()
    print(json.dumps({'fixtureStopped': child.poll() is not None, 'dailyPreviewBusinessPreserved': True}))
