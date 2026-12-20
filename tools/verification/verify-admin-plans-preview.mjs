import assert from 'node:assert/strict'
import {readFile,writeFile} from 'node:fs/promises'
import {execFileSync} from 'node:child_process'
import {resolve} from 'node:path'
const base=process.argv[2]||'http://127.0.0.1:5180'
if(!['127.0.0.1','localhost'].includes(new URL(base).hostname))throw new Error('Local preview only')
const cookies=new Map(),evidence={observedAt:new Date().toISOString(),base,scope:'Local login, catalog/options reads and logout only; no catalog or financial writes'}
async function request(path,body){
 const response=await fetch(base+path,{method:body?'POST':'GET',redirect:'error',signal:AbortSignal.timeout(15000),headers:{Accept:'application/json','Content-Type':'application/json',Origin:base,Cookie:[...cookies].map(([k,v])=>`${k}=${v}`).join('; ')},body:body?JSON.stringify(body):undefined})
 for(const value of response.headers.getSetCookie()){const pair=value.split(';')[0],i=pair.indexOf('=');cookies.set(pair.slice(0,i),pair.slice(i+1))}
 assert.equal(response.status,200,path);const result=await response.json();if('code'in result)assert.equal(result.code,0,path);return result.data??result
}
let admin=false,user=false
try{
 evidence.health=await request('/health')
 await request('/api/admin/auth/login',{username:process.env.DEMO_ADMIN_LOGIN||'admin@example.test',password:process.env.DEMO_ADMIN_PASSWORD||'ChangeAdmin_12345'});admin=true
 evidence.capabilities=(await request('/api/admin/auth/me')).planCapabilities
 assert.deepEqual(evidence.capabilities,{read:true,write:true,trialRankingLimit:true})
 const plans=await request('/api/admin/plans');assert.ok(Array.isArray(plans));assert.ok(plans.some(p=>p.planCode==='TRIAL'));assert.ok(plans.every(p=>p.catalogVersion&&p.revision>=1))
 evidence.directory={count:plans.length,bareArray:true,version:plans[0].catalogVersion}
 await request('/api/auth/access',{accessCode:process.env.DEMO_ACCESS_CODE||'local-demo-gate'})
 await request('/api/auth/login',{username:process.env.DEMO_LOGIN||'demo@example.test',password:process.env.DEMO_PASSWORD||'ChangeMe_12345'});user=true
 const catalog=await request('/api/invites/plans'),options=await request('/api/invites/self/renewal-options')
 assert.equal(catalog.catalogVersion,plans[0].catalogVersion);assert.equal(options.catalogVersion,catalog.catalogVersion);assert.equal(options.paymentAvailable,false)
 evidence.sharedCatalog={version:catalog.catalogVersion,mode:catalog.catalogMode,optionsCount:options.plans.length,paymentAvailable:options.paymentAvailable}
 evidence.served=[]
 for(const [path,marker] of [['/src/components/AdminPlans.vue','MEMBERSHIP LEVELS'],['/src/domain/adminPlans.js','createAdminPlanAttempt'],['/src/views/AdminView.vue','AdminPlans'],['/src/domain/membershipRenewal.js','LOCAL_CONFIGURED']]){
   const response=await fetch(base+path);assert.equal(response.status,200);assert.ok((await response.text()).includes(marker));evidence.served.push(path)
 }
}finally{if(user)await request('/api/auth/logout',{});if(admin)await request('/api/admin/auth/logout',{});evidence.loggedOut=true}
const before=JSON.parse(await readFile('backend/runtime/preview-before-admin-plans-20261125.json','utf8'))
const php='$f=fopen($argv[1],"rb");if(!$f||!flock($f,LOCK_SH))throw new RuntimeException("lock");try{echo stream_get_contents($f);}finally{flock($f,LOCK_UN);fclose($f);}'
const after=JSON.parse(execFileSync('php',['-r',php,resolve('backend/runtime/preview-final-20261125.json')],{encoding:'utf8',maxBuffer:16*1024*1024,windowsHide:true}))
const keys=['orders','salespersons','feedback','accountBusiness','quickTasks','orderRevisions','orderActions','payments','walletReceipts','members','walletBalances','walletLedger','membershipCatalog','membershipCatalogReceipts','membershipCatalogAudit']
for(const key of keys)assert.deepEqual(after[key],before[key],`Preserve ${key}`)
evidence.preserved={orders:after.orders.length,salespersons:after.salespersons.length,feedback:after.feedback.length,equalContentKeys:keys}
await writeFile('docs/verification/admin-plans-preview-http.json',JSON.stringify(evidence,null,2)+'\n');console.log(JSON.stringify(evidence,null,2))
