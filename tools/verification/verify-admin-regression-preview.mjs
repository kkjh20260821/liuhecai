// Daily preview verification only authenticates, reads and signs out. No regression cases, runs or configuration writes.
import assert from 'node:assert/strict'
import {readFile,writeFile} from 'node:fs/promises'
import {execFileSync} from 'node:child_process'
import {resolve} from 'node:path'
import {isDeepStrictEqual} from 'node:util'
const base=process.argv[2]||'http://127.0.0.1:5180',backup=process.argv[3]
assert.ok(['localhost','127.0.0.1'].includes(new URL(base).hostname)&&backup)
const before=JSON.parse(await readFile(backup,'utf8')),cookies=new Map(),evidence={observedAt:new Date().toISOString(),base,scope:'Login/GET/logout only; no daily preview cases, runs, gold flags, rules, publications or orders changed',success:false}
async function call(path,body,expected=200){
 const response=await fetch(base+path,{method:body?'POST':'GET',redirect:'error',signal:AbortSignal.timeout(15000),headers:{Accept:'application/json','Content-Type':'application/json',Cookie:[...cookies].map(([k,v])=>k+'='+v).join('; ')},body:body?JSON.stringify(body):undefined})
 for(const value of response.headers.getSetCookie()){const pair=value.split(';')[0],i=pair.indexOf('=');cookies.set(pair.slice(0,i),pair.slice(i+1))}
 assert.equal(response.status,expected,path);const result=await response.json();return result.data??result
}
let admin=false,business=false
try{
 evidence.health=await call('/health');await call('/api/admin/regression-cases',undefined,401);evidence.anonymousDenied=true
 await call('/api/admin/auth/login',{username:process.env.DEMO_ADMIN_LOGIN||'admin@example.test',password:process.env.DEMO_ADMIN_PASSWORD||'ChangeAdmin_12345'});admin=true
 const listing=await call('/api/admin/regression-cases'),context=await call('/api/admin/regression-cases/context'),options=await call('/api/admin/regression-cases/options')
 assert.ok(Number.isInteger(listing.revision)&&Array.isArray(listing.items)&&Number.isInteger(listing.total)&&Array.isArray(options))
 assert.equal(listing.total,0);assert.equal(listing.revision,0);assert.ok(context.ruleVersion&&options.some(item=>item.value==='TE_MA'))
 evidence.regression={revision:listing.revision,total:listing.total,summary:listing.summary,ruleVersion:context.ruleVersion,playOptions:options.length}
 await call('/api/auth/access',{accessCode:process.env.DEMO_ACCESS_CODE||'local-demo-gate'});await call('/api/auth/login',{username:process.env.DEMO_LOGIN||'demo@example.test',password:process.env.DEMO_PASSWORD||'ChangeMe_12345'});business=true
 const conditions=await call('/api/bets/quick/conditions?lotteryCode=MACAU');assert.ok(conditions.items.length>0);evidence.businessConditions=conditions.items.length
 for(const [file,marker]of [['/src/components/AdminRegressionCases.vue','回归案例'],['/src/views/AdminView.vue','AdminRegressionCases']]){const response=await fetch(base+file);assert.equal(response.status,200);assert.ok((await response.text()).includes(marker))}evidence.updatedVueServed=true
}finally{try{if(business)await call('/api/auth/logout',{})}finally{if(admin)await call('/api/admin/auth/logout',{})}}
await call('/api/admin/regression-cases',undefined,401);evidence.loggedOut=true
const php='$f=fopen($argv[1],"rb");if(!$f||!flock($f,LOCK_SH))throw new RuntimeException("lock");try{echo stream_get_contents($f);}finally{flock($f,LOCK_UN);fclose($f);}'
const after=JSON.parse(execFileSync('php',['-r',php,resolve('backend/runtime/preview-final-20261125.json')],{encoding:'utf8',windowsHide:true,maxBuffer:16*1024*1024}))
const authentication=new Set(['sessions','gateSessions','rememberedSessions','authAttempts','adminSessions','adminAuthAttempts','identity'])
const keys=[...new Set([...Object.keys(before),...Object.keys(after)])].filter(k=>!authentication.has(k)).sort()
for(const key of keys)assert.ok(isDeepStrictEqual(before[key],after[key]),'Preserve '+key)
const withoutActivity=value=>Object.fromEntries(Object.entries(value||{}).filter(([key])=>!['lastLoginAt','lastActiveAt'].includes(key)))
assert.ok(isDeepStrictEqual(withoutActivity(before.identity),withoutActivity(after.identity)))
evidence.preserved={orders:after.orders.length,salespersons:after.salespersons.length,feedback:after.feedback.length,equalContentKeys:keys,identityExceptActivity:true,backup};evidence.success=true
await writeFile('docs/verification/admin-regression-preview-http.json',JSON.stringify(evidence,null,2)+'\n');console.log(JSON.stringify(evidence,null,2))
