"""Focused pure PHP regressions and PHP syntax checks; no daily-state mutations."""
import json
from pathlib import Path
import re
import subprocess
import zipfile
root=Path(__file__).resolve().parents[2];reports=root/'docs/verification';records=[]
suites=['issue-catalog-deletion','issue-deletion','issue-deletion-overlap','issue-catalog','lottery-manual','lottery-sync','opening-times','issue-settlement','settlement-review','quick-task','image-ocr','admin-parser','admin-regression']
for suite in suites:
 script=root/'backend/scripts'/(suite+'-smoke.php');assert script.is_file(),str(script)
 result=subprocess.run(['php',str(script)],cwd=root,capture_output=True,timeout=180,creationflags=subprocess.CREATE_NO_WINDOW)
 content=(result.stdout+result.stderr).decode('utf-8',errors='replace');(reports/('issue-catalog-check-'+suite+'-20261128.txt')).write_text(content,encoding='utf-8')
 assert result.returncode==0 and not re.search(r'PHP (Warning|Fatal|Parse)',content),suite
 matches=re.findall(r'PASSED\s+(\d+)',content);records.append({'suite':suite,'assertions':int(matches[-1]) if matches else None,'passed':True});print('PASS '+suite,flush=True)
with zipfile.ZipFile(root/'releases/dafuhao-web-20261128-040843.zip') as archive:
 changed=[]
 for path in sorted((root/'backend/app').rglob('*.php')):
  relative=path.relative_to(root).as_posix();old='dafuhao-web/'+relative
  if old in archive.namelist() and archive.read(old)==path.read_bytes():continue
  result=subprocess.run(['php','-l',str(path)],cwd=root,capture_output=True,timeout=30,creationflags=subprocess.CREATE_NO_WINDOW);assert result.returncode==0,str(path);changed.append(relative)
(reports/'issue-catalog-deletion-pure-summary-20261128.json').write_text(json.dumps({'scope':'Isolated PHP fixtures and changed production PHP lint;no source or daily business mutation','suites':records,'lintFiles':changed,'passed':True},ensure_ascii=False,indent=2)+'\n',encoding='utf-8')
print(json.dumps({'suites':len(records),'assertions':sum(row['assertions'] or 0 for row in records),'phpLintFiles':len(changed)}),flush=True)
