"""Sequential isolated dashboard regressions; browser suites own 5174/8789."""
from pathlib import Path
import shutil
import subprocess

root=Path(__file__).resolve().parents[2]
node=Path(shutil.which('node'))
npm=node.parent/'node_modules/npm/bin/npm-cli.js'
for name,config in [('dashboard','dashboard'),('context','dashboard-context'),('window','dashboard-window'),('settlement','data-center-settlement')]:
    print('RUN '+name,flush=True)
    target=root/'docs/verification'/('dashboard-access-regression-'+name+'-20261128.txt')
    with target.open('wb') as output:
        result=subprocess.run([str(node),str(npm),'exec','--','playwright','test','--config','playwright.'+config+'.config.js'],cwd=root/'frontend',stdout=output,stderr=subprocess.STDOUT,timeout=300,creationflags=subprocess.CREATE_NO_WINDOW)
    assert result.returncode==0,'Inspect '+str(target)
    print('PASS '+name,flush=True)
