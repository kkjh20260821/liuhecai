// Only local session lifecycle and GET reads. Does not enable synchronization or configure a source.
import assert from 'node:assert/strict'
import {readFile,writeFile} from 'node:fs/promises'
import {execFileSync} from 'node:child_process'
import {resolve} from 'node:path'
const base=process.argv[2]||'http://127.0.0.1:5180',backup=process.argv[3]||'backend/runtime/preview-before-lottery-sync-20261126.json'
assert.ok(['127.0.0.1','localhost'].includes(new URL(base).hostname));assert.ok(resolve(backup).startsWith(resolve('backend/runtime')+'\\'))
const cookies=new Map(),out={observedAt:new Date().toISOString(),base,scope:'GETs and local administrator session lifecycle only; synchronization stays disabled'}
async function request(path,body,status=200){
 const r=await fetch(base+path,{method:body?'POST':'GET',headers:{Accept:'application/json','Content-Type':'application/json',Origin:base,Cookie:[...cookies].map(([k,v])=>`${k}=${v}`).join('; ')},body:body?JSON.stringify(body):undefined,signal:AbortSignal.timeout(15000),redirect:'error'})
 for(const v of r.headers.getSetCookie()){const pair=v.split(';')[0],i=pair.indexOf('=');cookies.set(pair.slice(0,i),pair.slice(i+1))}
 assert.equal(r.status,status,path);const j=await r.json();if(status===200){assert.equal(Number(j.code),0);return j.data}return j
}
let logged=false
try{
 out.health=await request('/health');await request('/api/admin/lottery/current',undefined,401)
 await request('/api/admin/auth/login',{username:process.env.ADMIN_LOGIN||'admin@example.test',password:process.env.ADMIN_PASSWORD||'ChangeAdmin_12345'});logged=true;out.markets={}
 for(const code of ['MACAU','HONG_KONG']){
  const settings=await request('/api/admin/lottery/settings/'+code),sources=await request('/api/admin/lottery/sources?lotteryCode='+code),current=await request('/api/admin/lottery/current?lotteryCode='+code)
  assert.equal(settings.autoMode,false);assert.equal(settings.automaticSynchronizationAvailable,false);assert.equal(settings.syncStatus.enabled,false);assert.equal(settings.syncStatus.workerAlive,false);assert.equal(settings.syncStatus.state,'MANUAL')
  assert.equal(sources.testingAvailable,false);assert.equal(sources.synchronizationAvailable,false);assert.deepEqual(sources.sources,[]);assert.deepEqual(sources.logs,[])
  out.markets[code]={issueNumber:current.issueNumber,autoMode:false,workerAlive:false,testingAvailable:false,sources:0,logs:0}
 }
 const r=await fetch(base+'/src/components/AdminLotteryManual.vue');assert.equal(r.status,200);const component=await r.text();for(const marker of ['自动采集未启用','syncStatus','切换开奖运行方式'])assert.ok(component.includes(marker));out.updatedComponentServed=true
}finally{if(logged)await request('/api/admin/auth/logout',{})}
const before=JSON.parse(await readFile(backup,'utf8'))
const php='$f=fopen($argv[1],"rb");if(!$f||!flock($f,LOCK_SH))throw new RuntimeException("lock");try{echo stream_get_contents($f);}finally{flock($f,LOCK_UN);fclose($f);}'
const after=JSON.parse(execFileSync('php',['-r',php,resolve('backend/runtime/preview-final-20261125.json')],{encoding:'utf8',maxBuffer:16*1024*1024,windowsHide:true}))
const authKeys=['adminSessions','adminAuthAttempts']
const keys=[...new Set([...Object.keys(before),...Object.keys(after)])].filter(k=>!authKeys.includes(k))
for(const k of keys)assert.deepEqual(after[k],before[k],k)
for(const k of ['lotterySync','lotterySyncHeartbeatAt','lotteryManagement'])assert.deepEqual(after[k],before[k],k)
out.preserved={orders:after.orders.length,salespersons:after.salespersons.length,feedback:after.feedback.length,equalContentKeys:keys.length,excludedSessionKeys:authKeys,workerStateUnchanged:true}
await writeFile('docs/verification/lottery-sync-preview-http.json',JSON.stringify(out,null,2)+'\n');console.log(JSON.stringify(out,null,2))
