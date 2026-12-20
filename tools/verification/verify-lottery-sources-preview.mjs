// Current preview verification: admin session lifecycle and source GETs only.
import assert from 'node:assert/strict'
import {readFile,writeFile} from 'node:fs/promises'
import {execFileSync} from 'node:child_process'
import {resolve} from 'node:path'
const base=process.argv[2]||'http://127.0.0.1:5180'
assert.ok(['127.0.0.1','localhost'].includes(new URL(base).hostname),'Local preview only')
const cookies=new Map(),evidence={observedAt:new Date().toISOString(),base,scope:'Local admin login/logout; GET source listings and imported issue overview only; no source configuration test or business write'}
async function request(path,body,status=200){
 const response=await fetch(base+path,{method:body?'POST':'GET',redirect:'error',signal:AbortSignal.timeout(15000),headers:{Accept:'application/json','Content-Type':'application/json',Origin:base,Cookie:[...cookies].map(([k,v])=>`${k}=${v}`).join('; ')},body:body?JSON.stringify(body):undefined})
 for(const value of response.headers.getSetCookie()){const pair=value.split(';')[0],i=pair.indexOf('=');cookies.set(pair.slice(0,i),pair.slice(i+1))}
 assert.equal(response.status,status,path);const result=await response.json();if(status!==200)return result;assert.equal(Number(result.code),0,path);return result.data
}
let loggedIn=false
try{
 evidence.health=await request('/health');await request('/api/admin/lottery/sources',undefined,401)
 await request('/api/admin/auth/login',{username:process.env.ADMIN_LOGIN||'admin@example.test',password:process.env.ADMIN_PASSWORD||'ChangeAdmin_12345'});loggedIn=true
 evidence.markets={}
 for(const market of ['MACAU','HONG_KONG']){
  const source=await request('/api/admin/lottery/sources?lotteryCode='+market)
  assert.equal(source.lotteryCode,market);assert.equal(source.canManage,true);assert.equal(source.synchronizationAvailable,false);assert.equal(source.testingAvailable,false)
  assert.deepEqual(source.sources,[]);assert.deepEqual(source.logs,[])
  evidence.markets[market]={sources:source.sources.length,logs:source.logs.length,synchronizationAvailable:source.synchronizationAvailable,testingAvailable:source.testingAvailable}
 }
 await request('/api/admin/lottery/sources?lotteryCode=OTHER',undefined,422)
 await request('/api/admin/lottery/sources?lotteryCode=MACAU&ownerId=other',undefined,422)
 const issues=await request('/api/admin/issues');assert.equal(issues.markets.length,2)
 const component=await fetch(base+'/src/components/AdminLotterySources.vue');assert.equal(component.status,200);const text=await component.text();for(const marker of ['澳门数据源','香港数据源','sourceTestResult','最近 30 条记录'])assert.ok(text.includes(marker),marker)
 evidence.servedSourceDialog=true
}finally{if(loggedIn)await request('/api/admin/auth/logout',{})}
const before=JSON.parse(await readFile('backend/runtime/preview-before-lottery-sources-20261126.json','utf8'))
const php='$f=fopen($argv[1],"rb");if(!$f||!flock($f,LOCK_SH))throw new RuntimeException("lock");try{echo stream_get_contents($f);}finally{flock($f,LOCK_UN);fclose($f);}'
const after=JSON.parse(execFileSync('php',['-r',php,resolve('backend/runtime/preview-final-20261125.json')],{encoding:'utf8',maxBuffer:16*1024*1024,windowsHide:true}))
const keys=['orders','salespersons','feedback','accountBusiness','quickTasks','orderRevisions','orderActions','payments','walletReceipts','members','walletBalances','walletLedger','lotterySources','issueCatalog','issueSettings','adminAudit']
for(const key of keys)assert.deepEqual(after[key],before[key],`Preserve ${key}`)
evidence.preserved={orders:after.orders.length,salespersons:after.salespersons.length,feedback:after.feedback.length,equalContentKeys:keys}
await writeFile('docs/verification/lottery-sources-preview-http.json',JSON.stringify(evidence,null,2)+'\n')
console.log(JSON.stringify(evidence,null,2))
