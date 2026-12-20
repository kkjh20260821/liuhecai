// Read-only business/monitor verification against the existing loopback preview.
import assert from 'node:assert/strict'
import {readFile,writeFile} from 'node:fs/promises'
import {execFileSync} from 'node:child_process'
import {resolve} from 'node:path'
const base=process.argv[2]||'http://127.0.0.1:5180'
assert.ok(['127.0.0.1','localhost'].includes(new URL(base).hostname),'Local preview only')
const cookies=new Map(),evidence={observedAt:new Date().toISOString(),base,scope:'Local admin login/logout and GET resource/history/diagnostics only; no configuration or business writes'}
async function request(path,body,status=200){
 const response=await fetch(base+path,{method:body?'POST':'GET',redirect:'error',signal:AbortSignal.timeout(15000),headers:{Accept:'application/json','Content-Type':'application/json',Origin:base,Cookie:[...cookies].map(([k,v])=>`${k}=${v}`).join('; ')},body:body?JSON.stringify(body):undefined})
 for(const value of response.headers.getSetCookie()){const pair=value.split(';')[0],i=pair.indexOf('=');cookies.set(pair.slice(0,i),pair.slice(i+1))}
 assert.equal(response.status,status,path)
 const result=await response.json();if(status!==200)return result
 assert.equal(Number(result.code),0,path);return result.data
}
let loggedIn=false
try{
 evidence.health=await request('/health')
 await request('/api/admin/security-config/resources',undefined,401)
 await request('/api/admin/auth/login',{username:process.env.ADMIN_LOGIN||'admin@example.test',password:process.env.ADMIN_PASSWORD||'ChangeAdmin_12345'});loggedIn=true
 const snapshot=await request('/api/admin/security-config/resources')
 assert.equal(snapshot.runtime,'PHP');assert.ok(snapshot.memoryTotal>0&&snapshot.memoryFree<=snapshot.memoryTotal&&snapshot.heapUsed>0)
 assert.equal(snapshot.stale,false);assert.equal(snapshot.collectorError,null)
 assert.ok(snapshot.pools.every(pool=>pool.status==='UNAVAILABLE'&&pool.active===null))
 const history=await request('/api/admin/security-config/resources/history?minutes=15')
 assert.equal(history.state,'OK');assert.ok(history.points.some(row=>row.snapshot.instanceId===snapshot.instanceId))
 const diagnostic=await request('/api/admin/security-config/resources/diagnostics')
 assert.equal(diagnostic.database.available,false);assert.deepEqual(diagnostic.database.rows,[])
 await request('/api/admin/security-config/resources?pid=1',undefined,422)
 const component=await fetch(base+'/src/components/AdminResourceMonitor.vue');assert.equal(component.status,200)
 const compiled=await component.text();for(const marker of ['资源与请求趋势','当前排查现场','资源历史时段'])assert.ok(compiled.includes(marker),marker)
 evidence.resources={instanceId:snapshot.instanceId,sampledAt:snapshot.sampledAt,runtime:snapshot.runtime,operatingSystem:snapshot.operatingSystem,processors:snapshot.processors,systemCpu:snapshot.systemCpu,processCpu:snapshot.processCpu,memoryTotal:snapshot.memoryTotal,heapUsed:snapshot.heapUsed,unavailablePools:true}
 evidence.history={state:history.state,points:history.points.length,bucketSeconds:history.bucketSeconds}
 evidence.diagnostics={databaseAvailable:diagnostic.database.available,rows:diagnostic.database.rows.length};evidence.servedMonitor=true
}finally{if(loggedIn)await request('/api/admin/auth/logout',{})}
const before=JSON.parse(await readFile('backend/runtime/preview-before-admin-resources-20261126.json','utf8'))
const php='$f=fopen($argv[1],"rb");if(!$f||!flock($f,LOCK_SH))throw new RuntimeException("lock");try{echo stream_get_contents($f);}finally{flock($f,LOCK_UN);fclose($f);}'
const after=JSON.parse(execFileSync('php',['-r',php,resolve('backend/runtime/preview-final-20261125.json')],{encoding:'utf8',maxBuffer:16*1024*1024,windowsHide:true}))
const keys=['orders','salespersons','feedback','accountBusiness','quickTasks','orderRevisions','orderActions','payments','walletReceipts','members','walletBalances','walletLedger']
for(const key of keys)assert.deepEqual(after[key],before[key],`Preserve ${key}`)
evidence.preserved={orders:after.orders.length,salespersons:after.salespersons.length,feedback:after.feedback.length,equalContentKeys:keys}
await writeFile('docs/verification/admin-resources-preview-http.json',JSON.stringify(evidence,null,2)+'\n')
console.log(JSON.stringify(evidence,null,2))
