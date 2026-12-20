"""Actual webman+owned MySQL current deletion/restart/readback;run via suite runner."""
import http.cookiejar
import json
import os
from pathlib import Path
import shutil
import socket
import subprocess
import time
import urllib.error
import urllib.request
import uuid
root=Path(__file__).resolve().parents[2];reports=root/'docs/verification'
assert os.environ.get('DB_DRIVER')=='mysql' and os.environ.get('DB_HOST')=='127.0.0.1' and os.environ.get('DB_NAME','').endswith('_validation')
php=shutil.which('php');flags=subprocess.CREATE_NO_WINDOW;server=None;checks=[]
with socket.socket() as probe:probe.bind(('127.0.0.1',0));port=probe.getsockname()[1]
assert port not in [8789,8896,8787]
base=f'http://127.0.0.1:{port}';env=dict(os.environ,APP_HOST='127.0.0.1',APP_PORT=str(port),APP_ORIGIN=base,COOKIE_SECURE='false',WEBMAN_WORKERS='1',LOTTERY_SYNC_ENABLED='false',DELETION_WORKER_ENABLED='true',IMAGE_OCR_ENGINE='',DEMO_ACCESS_CODE='local-demo-gate',DEMO_LOGIN='demo@example.test',DEMO_PASSWORD='ChangeMe_12345')
seed=subprocess.run([php,'scripts/seed-catalog-deletion-http.php'],cwd=root/'backend',env=env,capture_output=True,timeout=30,creationflags=flags);assert seed.returncode==0,seed.stderr.decode(errors='replace')
business=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()));admin=urllib.request.build_opener();admin.addheaders=[('Cookie','dfh_admin=root')]
def request(opener,method,path,body=None,status=200):
 headers={'Content-Type':'application/json'} if body is not None else {}
 req=urllib.request.Request(base+path,data=None if body is None else json.dumps(body).encode(),headers=headers,method=method)
 try:
  with opener.open(req,timeout=15) as response:actual=response.status;value=json.load(response)
 except urllib.error.HTTPError as error:actual=error.code;value=json.load(error)
 assert actual==status,(method,path,actual,value.get('message'));return value.get('data') if actual<400 else value
def check(value,label):assert value,label;checks.append(label);print('PASS '+label,flush=True)
def stop():
 global server
 if server is not None and server.poll() is None:server.terminate();server.wait(timeout=20)
def start():
 global server
 output=open(reports/'catalog-deletion-http-server.log','ab')
 server=subprocess.Popen([php,'scripts/mysql-http-server.php'],cwd=root/'backend',env=env,stdout=output,stderr=subprocess.STDOUT,stdin=subprocess.DEVNULL,creationflags=flags);output.close()
 for attempt in range(80):
  assert server.poll() is None,'Webman stopped unexpectedly'
  try:
   if request(admin,'GET','/health')['storage']=='mysql':return
  except (OSError,AssertionError):pass
  time.sleep(.15)
 raise RuntimeError('Owned webman failed to start')
try:
 start();check(request(admin,'GET','/health')['storage']=='mysql','actual framework boundary reports MySQL storage')
 request(business,'POST','/api/auth/access',{'accessCode':'local-demo-gate'});request(business,'POST','/api/auth/login',{'username':'demo@example.test','password':'ChangeMe_12345'})
 before=request(admin,'GET','/api/admin/lottery/current?lotteryCode=MACAU');foreign=request(admin,'GET','/api/admin/lottery/issues?lotteryCode=HONG_KONG')
 check(before['issueNumber']=='2026801' and len(before['winningNumbers'])==7,'current original saved draw is actually served before delete')
 task=request(admin,'POST','/api/admin/lottery/deletions?lotteryCode=MACAU&issueNumber=2026801',{})
 for attempt in range(80):
  current=next(row for row in request(admin,'GET','/api/admin/lottery/deletions?lotteryCode=MACAU') if row['id']==task['id'])
  if current['status'] in ['COMPLETED','FAILED']:break
  time.sleep(.15)
 check(current['status']=='COMPLETED' and current['completed']==current['total'],'actual timer worker commits full cleanup through MySQL')
 check(request(admin,'GET','/api/admin/lottery/current?lotteryCode=MACAU')['issueNumber'] is None,'admin HTTP current explicitly becomes null')
 check(all(row['issueNumber']!='2026801' for row in request(admin,'GET','/api/admin/lottery/issues?lotteryCode=MACAU')['items']),'admin HTTP active catalog hides cleared period/draw')
 check(request(business,'GET','/api/current-issue?lotteryCode=MACAU')['current'] is None,'account HTTP context stops using deleted current')
 check(all(row['issueNumber']!='2026801' for row in request(business,'GET','/api/issues?lotteryCode=MACAU')['items']),'account HTTP history excludes removed draw')
 check(request(admin,'GET','/api/admin/lottery/issues?lotteryCode=HONG_KONG')==foreign,'other market HTTP projection unchanged')
 stop();start();check(request(admin,'GET','/api/admin/lottery/current?lotteryCode=MACAU')['issueNumber'] is None,'fresh real webman process reads normalized current null')
 check(request(admin,'POST','/api/admin/lottery/deletions?lotteryCode=MACAU&issueNumber=2026801',{})['id']==task['id'],'HTTP original scope replay returns same completed task after restart')
 check(request(admin,'PUT','/api/admin/lottery/issues/2026801/current?lotteryCode=MACAU',{},409)['code']=='ISSUE_DATA_DELETED','stale HTTP current setter cannot recreate deleted period')
 rows=request(admin,'GET','/api/admin/lottery/issues?lotteryCode=MACAU')['items'];row=next(row for row in rows if row['issueNumber']=='2026802')
 request(admin,'PUT','/api/admin/lottery/issues/2026802/current?lotteryCode=MACAU',{'expectedRevision':row['revision'],'requestId':str(uuid.uuid4())})
 check(request(business,'GET','/api/current-issue?lotteryCode=MACAU')['current']=='2026802','explicit HTTP administrative assignment restores existing valid period')
 receipt=request(business,'POST','/api/bets/manual',{'requestId':str(uuid.uuid4()),'salespersonId':'manager','lotteryCode':'MACAU','issueNumber':'2026802','playCode':'特码','items':[{'number':1,'amount':'3.00'}]},201)
 check(receipt['order']['totalAmount']=='3.00','actual wager enters explicitly restored current via webman/MySQL')
 stop();start();check(request(business,'GET','/api/current-issue?lotteryCode=MACAU')['current']=='2026802','second process restart retains explicit restored period')
 check(all(row['issueNumber']!='2026801' for row in request(business,'GET','/api/issues?lotteryCode=MACAU')['items']),'later booking/restart cannot republish cleared draw')
finally:
 stop();report={'kind':'Actual owned webman timer+HTTP+fresh MySQL and two process restarts','checks':checks,'passed':len(checks)==15,'ownedServerStopped':server is None or server.poll() is not None,'port':port,'sourceRequests':0,'dailyBusinessWrites':0}
 (reports/'catalog-deletion-http-readback-20261128.json').write_text(json.dumps(report,ensure_ascii=False,indent=2)+'\n',encoding='utf-8')
print('PASSED '+str(len(checks))+' actual webman MySQL catalog deletion assertions')
