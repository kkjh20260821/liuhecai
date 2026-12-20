"""Replay the previous shipped component then restore current source, preserving both."""
import hashlib
import os
from pathlib import Path
import shutil
import subprocess
import zipfile
root=Path(__file__).resolve().parents[2];component=root/'frontend/src/components/OrderList.vue'
current=component.read_bytes();backup=root/'backend/runtime/deployment-backups/workbench-scheduler-current-20261128.vue'
assert not backup.exists(),'Existing baseline replay backup;inspect before reuse'
backup.parent.mkdir(parents=True,exist_ok=True);backup.write_bytes(current)
with zipfile.ZipFile(root/'releases/dafuhao-web-20261128-030510.zip') as archive:previous=archive.read('dafuhao-web/frontend/src/components/OrderList.vue')
node=Path(shutil.which('node'));npm=node.parent/'node_modules/npm/bin/npm-cli.js'
try:
    component.write_bytes(previous)
    with(root/'docs/verification/workbench-scheduler-baseline-20261128.txt').open('wb') as output:
        result=subprocess.run([str(node),str(npm),'exec','--','playwright','test','--config','playwright.workbench-scheduler.config.js'],cwd=root/'frontend',env=dict(os.environ,DFH_SCHEDULER_BASELINE='true'),stdout=output,stderr=subprocess.STDOUT,timeout=180,creationflags=subprocess.CREATE_NO_WINDOW)
    assert result.returncode==0,'Inspect previous shipped component baseline'
finally:
    assert component.read_bytes()==previous,'Component changed during replay;current task source is preserved in private backup'
    component.write_bytes(current)
    assert hashlib.sha256(component.read_bytes()).digest()==hashlib.sha256(backup.read_bytes()).digest()
print('Prior shipped component baseline captured; current source restored byte-identically')
