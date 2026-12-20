"""Sequential isolated notification/browser regression, no daily or source writes."""
from pathlib import Path
import shutil
import subprocess
root=Path(__file__).resolve().parents[2]
node=Path(shutil.which('node'));npm=node.parent/'node_modules/npm/bin/npm-cli.js'
for name in ['stream-retry','sidebar-settlement','feedback','rewards']:
    print('RUN '+name,flush=True)
    target=root/('docs/verification/stream-retry-'+name+'-20261128.txt')
    with target.open('wb') as output:
        result=subprocess.run([str(node),str(npm),'exec','--','playwright','test','--config','playwright.'+name+'.config.js'],cwd=root/'frontend',stdout=output,stderr=subprocess.STDOUT,timeout=360,creationflags=subprocess.CREATE_NO_WINDOW)
    assert result.returncode==0,'Inspect '+str(target)
    print('PASS '+name,flush=True)
