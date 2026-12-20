"""Sequential focused browser verification for partial financial reads."""
from pathlib import Path
import shutil
import subprocess
root=Path(__file__).resolve().parents[2];node=Path(shutil.which('node'));npm=node.parent/'node_modules/npm/bin/npm-cli.js'
for suite in ['visible-money','visible-money-window','business-refresh','workbench-scheduler','order-receipt','orders']:
    print('RUN '+suite,flush=True)
    target=root/('docs/verification/visible-money-check-'+suite+'-20261128.txt')
    with target.open('wb') as output:result=subprocess.run([str(node),str(npm),'exec','--','playwright','test','--config','playwright.'+suite+'.config.js'],cwd=root/'frontend',stdout=output,stderr=subprocess.STDOUT,timeout=300,creationflags=subprocess.CREATE_NO_WINDOW)
    assert result.returncode==0,'Inspect '+str(target)
    print('PASS '+suite,flush=True)
