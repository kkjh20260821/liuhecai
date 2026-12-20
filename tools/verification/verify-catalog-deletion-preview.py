"""Read current preview modules, health and complete business-state digest;no business writes."""
import hashlib
import json
from pathlib import Path
import urllib.request
root=Path(__file__).resolve().parents[2];reports=root/'docs/verification'
def snapshot():
 state=json.loads((root/'backend/runtime/preview-final-20261125.json').read_text(encoding='utf-8-sig'))
 business={key:value for key,value in state.items() if key not in {'gateSessions','sessions','devices','clientDevices','authAttempts','identity'}}
 return hashlib.sha256(json.dumps(business,sort_keys=True,separators=(',',':'),ensure_ascii=False).encode()).hexdigest(),len(business),{key:len(state[key]) for key in ['orders','salespersons','feedback']}
before=snapshot();assert before==('6e38f1af6d8ff4ecf924ada9691e154bd579efd2bf6f99aa6f1de6067efda552',37,{'orders':28,'salespersons':12,'feedback':2})
modules=[]
for relative,markers in [('src/domain/lotteryManual.js',['v.issueNumber===null','v.currentIssueNumber===null']),('src/state/market.js',['issue?.current===null','当前期未配置']),('src/components/AdminIssueDeletion.vue',['本期期号和开奖号码也会删除']),('src/components/AdminLotteryManual.vue',['current.issueNumber===null','不会自动选择历史期收单'])]:
 with urllib.request.urlopen('http://127.0.0.1:5180/'+relative,timeout=15) as response:content=response.read();assert response.status==200
 assert all(marker in content.decode('utf-8') for marker in markers),relative;modules.append({'path':relative,'sha256':hashlib.sha256(content).hexdigest()})
with urllib.request.urlopen('http://127.0.0.1:8896/health',timeout=10) as response:assert response.status==200
restart=json.loads((reports/'issue-catalog-deletion-preview-restart-final-20261128.json').read_text(encoding='utf-8-sig'));assert restart['health']['data']['status']=='ok'
assert snapshot()==before
report={'scope':'Existing daily preview restart and frontend/health GET;no deletion or other business writes','businessDigest':before[0],'businessKeys':before[1],'counts':before[2],'servedCurrentModules':modules,'restartedPid':restart['pid'],'backup':restart['backup'],'passed':True}
(reports/'issue-catalog-deletion-preview-20261128.json').write_text(json.dumps(report,ensure_ascii=False,indent=2)+'\n',encoding='utf-8');print(json.dumps({'passed':True,'businessKeys':before[1],'counts':before[2]}))
