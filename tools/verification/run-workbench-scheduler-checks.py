"""Sequential isolated scheduler regressions; browser suites own 5174/8789."""
from pathlib import Path
import shutil
import subprocess
root=Path(__file__).resolve().parents[2];node=Path(shutil.which('node'));npm=node.parent/'node_modules/npm/bin/npm-cli.js'
for suite in ['workbench','workbench-priority','workbench-viewport','order-receipt','quick']:
    print('RUN '+suite,flush=True)
    command=[str(node),str(npm),'exec','--','playwright','test','--config','playwright.'+suite+'.config.js']
    if suite=='quick':command+=['--grep','pending implicit pools|lost queue response|process modal is read-only|amount groups retain']
    target=root/('docs/verification/workbench-scheduler-regression-'+suite+'-20261128.txt')
    with target.open('wb') as output:result=subprocess.run(command,cwd=root/'frontend',stdout=output,stderr=subprocess.STDOUT,timeout=360,creationflags=subprocess.CREATE_NO_WINDOW)
    assert result.returncode==0,'Inspect '+str(target)
    print('PASS '+suite,flush=True)
