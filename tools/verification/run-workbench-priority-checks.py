"""Browser regressions sequentially own 5174/8789; no daily or source mutation."""
from pathlib import Path
import shutil
import subprocess
root=Path(__file__).resolve().parents[2];node=Path(shutil.which('node'));npm=node.parent/'node_modules/npm/bin/npm-cli.js'
for suite in ['workbench-viewport','workbench','orders','order-receipt','quick']:
    print('RUN '+suite,flush=True)
    target=root/('docs/verification/workbench-priority-regression-'+suite+'-20261128.txt')
    with target.open('wb') as output:
        result=subprocess.run([str(node),str(npm),'exec','--','playwright','test','--config','playwright.'+suite+'.config.js'],cwd=root/'frontend',stdout=output,stderr=subprocess.STDOUT,timeout=420,creationflags=subprocess.CREATE_NO_WINDOW)
    assert result.returncode==0,'Inspect '+str(target)
    print('PASS '+suite,flush=True)
