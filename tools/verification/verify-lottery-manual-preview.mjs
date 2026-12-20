// Loopback administrator reads only; no schedule activation, result edit or issue creation.
import assert from 'node:assert/strict'
import {readFile,writeFile} from 'node:fs/promises'
import {execFileSync} from 'node:child_process'
import {resolve} from 'node:path'
const base=process.argv[2]||'http://127.0.0.1:5180'
assert.ok(['127.0.0.1','localhost'].includes(new URL(base).hostname),'Local preview only')
const cookies=new Map(),out={observedAt:new Date().toISOString(),base,scope:'Local admin login/logout and GET current/issues/status/settings/next-opening only; no schedule or result writes'}
async function request(path,body,status=200){
 const r=await fetch(base+path,{method:body?'POST':'GET',redirect:'error',signal:AbortSignal.timeout(15000),headers:{Accept:'application/json','Content-Type':'application/json',Origin:base,Cookie:[...cookies].map(([k,v])=>`${k}=${v}`).join('; ')},body:body?JSON.stringify(body):undefined})
 for(const v of r.headers.getSetCookie()){const pair=v.split(';')[0],i=pair.indexOf('=');cookies.set(pair.slice(0,i),pair.slice(i+1))}
 assert.equal(r.status,status,path);const j=await r.json();if(status!==200)return j;assert.equal(Number(j.code),0,path);return j.data
}
let loggedIn=false
try{
 out.health=await request('/health');await request('/api/admin/lottery/current',undefined,401)
 await request('/api/admin/auth/login',{username:process.env.ADMIN_LOGIN||'admin@example.test',password:process.env.ADMIN_PASSWORD||'ChangeAdmin_12345'});loggedIn=true;out.markets={}
 for(const market of ['MACAU','HONG_KONG']){
  const current=await request('/api/admin/lottery/current?lotteryCode='+market),list=await request('/api/admin/lottery/issues?lotteryCode='+market+'&page=1&pageSize=1'),status=await request('/api/admin/lottery/issues/status?lotteryCode='+market+'&page=1&pageSize=1'),settings=await request('/api/admin/lottery/settings/'+market),next=await request('/api/admin/lottery/next-opening?lotteryCode='+market)
  assert.equal(current.lotteryCode,market);assert.equal(list.items.length,1);assert.equal(status.length,1);assert.equal(settings.revision,0);assert.equal(settings.automaticSynchronizationAvailable,false);assert.equal(next.issueNumber,'');assert.equal(next.drawAt,null)
  out.markets[market]={issueNumber:current.issueNumber,scheduledIssueNumber:current.scheduledIssueNumber,total:list.total,pageSize:list.pageSize,manualRevision:settings.revision,automaticSynchronizationAvailable:false,emptyUnprovenSuggestion:true}
 }
 await request('/api/admin/lottery/issues?pageSize=101',undefined,422)
 await request('/api/admin/lottery/current?ownerId=other',undefined,422)
 const r=await fetch(base+'/src/components/AdminLotteryManual.vue');assert.equal(r.status,200);const compiled=await r.text();for(const marker of ['确认开期','重新读取核对','保存修改','scheduleBaseline'])assert.ok(compiled.includes(marker),marker);out.servedManualPage=true
}finally{if(loggedIn)await request('/api/admin/auth/logout',{})}
const before=JSON.parse(await readFile('backend/runtime/preview-before-lottery-manual-20261126.json','utf8'))
const php='$f=fopen($argv[1],"rb");if(!$f||!flock($f,LOCK_SH))throw new RuntimeException("lock");try{echo stream_get_contents($f);}finally{flock($f,LOCK_UN);fclose($f);}'
const after=JSON.parse(execFileSync('php',['-r',php,resolve('backend/runtime/preview-final-20261125.json')],{encoding:'utf8',maxBuffer:16*1024*1024,windowsHide:true}))
const keys=['orders','salespersons','feedback','accountBusiness','quickTasks','orderRevisions','orderActions','payments','walletReceipts','members','walletBalances','walletLedger','lotterySources','issueCatalog','issueSettings','adminAudit','lotteryManagement','lotteryManagementReceipts']
for(const key of keys)assert.deepEqual(after[key],before[key],`Preserve ${key}`)
out.preserved={orders:after.orders.length,salespersons:after.salespersons.length,feedback:after.feedback.length,equalContentKeys:keys}
await writeFile('docs/verification/lottery-manual-preview-http.json',JSON.stringify(out,null,2)+'\n');console.log(JSON.stringify(out,null,2))
