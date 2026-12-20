"""Restart only the known loopback preview, keeping its process environment in memory."""
import argparse
import json
import pathlib
import re
import shutil
import subprocess
import time
import urllib.request
import psutil

root = pathlib.Path(__file__).resolve().parents[2]
parser = argparse.ArgumentParser()
parser.add_argument('--pid', type=int, required=True)
parser.add_argument('--backup', required=True)
parser.add_argument('--monitor-backup', help='Optional new runtime directory for the stopped preview SecurityStore sidecar')
parser.add_argument('--external-backup-root', type=pathlib.Path, help='Explicit alternative backup directory when the workspace volume is full')
args = parser.parse_args()
process = psutil.Process(args.pid)
environment = process.environ()
cwd = pathlib.Path(process.cwd()).resolve()
command = process.cmdline()
state_path = (root / 'backend/runtime/preview-final-20261125.json').resolve()
backup = (root / args.backup).resolve()
assert cwd == (root / 'backend').resolve() and command[-1] == 'windows.php'
assert pathlib.Path(command[0]).name.lower() == 'php.exe'
assert environment.get('APP_PORT') == '8896' and environment.get('APP_HOST') == '127.0.0.1'
assert environment.get('DB_DRIVER') == 'json'
assert environment.get('BILLING_DEMO_MODE') in [None, '', 'false']
if not environment.get('BILLING_DEMO_MODE'):
    # The application enables demo billing only for the exact value "true".
    # An unset process variable is safe only when .env cannot enable it either.
    assert not re.search(r'^\s*(?:export\s+)?BILLING_DEMO_MODE\s*=', (cwd / '.env').read_text(encoding='utf-8-sig'), re.M), 'Inspect .env billing configuration before restarting'
assert pathlib.Path(environment['DFH_STATE_PATH']).resolve() == state_path
backup_root = args.external_backup_root.resolve() if args.external_backup_root else state_path.parent
assert backup.parent == backup_root and backup.name.startswith('preview-before-') and not backup.exists()
monitor_backup = (root / args.monitor_backup).resolve() if args.monitor_backup else None
monitor_source = pathlib.Path(environment.get('SECURITY_STATE_PATH') or (str(state_path) + '.security')).resolve()
if monitor_backup is not None:
    assert monitor_backup.parent == backup_root and monitor_backup.name.startswith('preview-before-') and not monitor_backup.exists()
    assert monitor_source.parent == state_path.parent and monitor_source.is_dir(), 'Inspect monitoring state before backup'
children = process.children(recursive=True)
system_root = next(value for key, value in environment.items() if key.upper() == 'SYSTEMROOT')
assert all(child.ppid() == process.pid and pathlib.Path(child.exe()).resolve() == (pathlib.Path(system_root) / 'System32/conhost.exe').resolve() for child in children), 'Unexpected preview process tree; inspect before restarting'
with urllib.request.urlopen('http://127.0.0.1:8896/health', timeout=10) as response:
    assert response.status == 200
php = '''$f=fopen($argv[1],"rb");if(!$f||!flock($f,LOCK_SH))throw new RuntimeException("lock");try{echo stream_get_contents($f);}finally{flock($f,LOCK_UN);fclose($f);}'''
snapshot = subprocess.check_output([command[0], '-r', php, str(state_path)], creationflags=subprocess.CREATE_NO_WINDOW)
state = json.loads(snapshot)
for bucket in [state, *state.get('accountBusiness', {}).values()]:
    image_cases=bucket.get('quickImageCases', {})
    assert not any(item.get('status') in ['OCR_QUEUED','OCR_PROCESSING'] for item in (image_cases.values() if isinstance(image_cases,dict) else image_cases)), 'Image OCR queues must be idle before preview upgrade'
    tasks = bucket.get('quickTasks', {})
    assert not any(item.get('status') in ['QUEUED', 'RUNNING', 'PENDING', 'PROCESSING', 'PREVIEW'] for item in (tasks.values() if isinstance(tasks, dict) else tasks)), 'Every account queue must be idle'
assert not any(job.get('state') in ['RUNNING', 'SAVING'] for job in state.get('regressionState', {}).get('jobs', {}).values()), 'Regression jobs must be idle before preview upgrade'
assert not any(job.get('status') in ['QUEUED', 'RUNNING'] for job in state.get('settlementOperations', {}).values()), 'Settlement jobs must be idle before preview upgrade'
assert not any(job.get('status') in ['QUEUED', 'RUNNING'] for job in state.get('issueDeletionJobs', {}).values()), 'Deletion jobs must be idle before preview upgrade'
assert not any(job.get('status') == 'RUNNING' for job in state.get('currentDocumentRuns', {}).values()), 'Current-document statistics must be idle before preview upgrade'
backup_root.mkdir(parents=True, exist_ok=True)
with backup.open('xb') as file:
    file.write(snapshot)
process.terminate()
process.wait(timeout=10)
if monitor_backup is not None:
    # The sole known preview worker has stopped; include any recovery journal.
    shutil.copytree(monitor_source, monitor_backup)
with (cwd / 'runtime/admin-members-preview.stdout.log').open('ab') as out, (cwd / 'runtime/admin-members-preview.stderr.log').open('ab') as err:
    child = subprocess.Popen(command, cwd=cwd, env=environment, stdin=subprocess.DEVNULL, stdout=out, stderr=err, creationflags=subprocess.CREATE_NO_WINDOW | subprocess.CREATE_NEW_PROCESS_GROUP)
for attempt in range(40):
    try:
        with urllib.request.urlopen('http://127.0.0.1:8896/health', timeout=2) as response:
            health = json.load(response)
            if response.status == 200:
                break
    except (OSError, ValueError):
        time.sleep(0.25)
else:
    raise RuntimeError('Preview did not become healthy; original state backup preserved')
assert child.poll() is None
after = json.loads(subprocess.check_output([command[0], '-r', php, str(state_path)], creationflags=subprocess.CREATE_NO_WINDOW))
keys = ['orders','salespersons','feedback','accountBusiness','quickTasks','orderRevisions','orderActions','payments','walletReceipts','members','walletBalances','walletLedger']
for key in keys:
    assert after.get(key) == state.get(key), f'Unexpected change to {key}'
print(json.dumps({'pid':child.pid,'health':health,'backup':str(backup),'monitorBackup':str(monitor_backup) if monitor_backup else None,'preserved':keys}, ensure_ascii=False))
