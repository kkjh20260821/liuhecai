"""Run cross-tab integration regressions sequentially on private browser servers."""
from pathlib import Path
import shutil
import subprocess
root=Path(__file__).resolve().parents[2];node=Path(shutil.which('node'));npm=node.parent/'node_modules/npm/bin/npm-cli.js'
for suite in ['workbench-scheduler','manual-flow','orders','order-receipt','quick']:
    print('RUN '+suite,flush=True)
    command=[str(node),str(npm),'exec','--','playwright','test','--config','playwright.'+suite+'.config.js']
    if suite=='quick':command+=['--grep','lost queue response|mixed Macau-preview|shared region and play|process modal is read-only']
    target=root/('docs/verification/business-refresh-regression-'+suite+'-20261128.txt')
    with target.open('wb') as output:result=subprocess.run(command,cwd=root/'frontend',stdout=output,stderr=subprocess.STDOUT,timeout=360,creationflags=subprocess.CREATE_NO_WINDOW)
    assert result.returncode==0,'Inspect '+str(target)
    print('PASS '+suite,flush=True)
