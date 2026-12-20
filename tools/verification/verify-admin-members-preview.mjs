import assert from 'node:assert/strict'
import { readFile, writeFile } from 'node:fs/promises'
import { execFileSync } from 'node:child_process'
import { resolve } from 'node:path'
const base=process.argv[2]||'http://127.0.0.1:5180'
if(!['127.0.0.1','localhost'].includes(new URL(base).hostname))throw new Error('Local preview only')
const cookies=new Map(), evidence={observedAt:new Date().toISOString(),base,scope:'Admin login, authenticated reads and logout; no member or financial mutations'}
async function request(path,body){
 const response=await fetch(base+path,{method:body?'POST':'GET',redirect:'error',signal:AbortSignal.timeout(15000),headers:{Accept:'application/json','Content-Type':'application/json',Origin:base,Cookie:[...cookies].map(([k,v])=>`${k}=${v}`).join('; ')},body:body?JSON.stringify(body):undefined})
 for(const value of response.headers.getSetCookie()){const pair=value.split(';')[0],i=pair.indexOf('=');cookies.set(pair.slice(0,i),pair.slice(i+1))}
 assert.equal(response.status,200,path);const result=await response.json();if('code'in result)assert.equal(result.code,0,path);return result.data??result
}
let loggedIn=false
try{
 evidence.health=await request('/health')
 await request('/api/admin/auth/login',{username:process.env.DEMO_ADMIN_LOGIN||'admin@example.test',password:process.env.DEMO_ADMIN_PASSWORD||'ChangeAdmin_12345'});loggedIn=true
 const admin=await request('/api/admin/auth/me');assert.ok(admin.roles.includes('SUPER_ADMIN'));assert.equal(admin.memberScope.mode,'ALL')
 evidence.capabilities=admin.memberCapabilities
 const members=await request('/api/admin/members'),relations=await request('/api/admin/relations'),finance=await request('/api/admin/finance-members')
 assert.ok(Array.isArray(members)&&Array.isArray(relations));assert.ok(Array.isArray(finance.items));assert.ok(members.some(row=>row.userId==='demo-account'))
 assert.ok(members.every(row=>row.revision>=1&&row.capabilities.status===true));assert.ok(members.every(row=>!['member_demo','finance-same-email'].includes(row.userId)))
 evidence.directory={memberCount:members.length,relationCount:relations.length,financeMemberCount:finance.total,bareMemberArray:true}
 evidence.served=[]
 for(const [path,marker] of [['/src/components/AdminMembers.vue','am-panel'],['/src/domain/adminMembers.js','retainedAdminMemberAttempt'],['/src/views/AdminView.vue','finance-members']]){const response=await fetch(base+path);assert.equal(response.status,200);assert.ok((await response.text()).includes(marker));evidence.served.push(path)}
}finally{if(loggedIn){await request('/api/admin/auth/logout',{});evidence.loggedOut=true}}
const before=JSON.parse(await readFile('backend/runtime/preview-before-admin-members-20261125.json','utf8'))
const php='$f=fopen($argv[1],"rb");if(!$f||!flock($f,LOCK_SH))throw new RuntimeException("lock");try{echo stream_get_contents($f);}finally{flock($f,LOCK_UN);fclose($f);}'
const after=JSON.parse(execFileSync('php',['-r',php,resolve('backend/runtime/preview-final-20261125.json')],{encoding:'utf8',maxBuffer:16*1024*1024,windowsHide:true}))
const keys=['orders','salespersons','feedback','accountBusiness','quickTasks','orderRevisions','orderActions','payments','walletReceipts','members','walletBalances','walletLedger']
for(const key of keys)assert.deepEqual(after[key],before[key],`Preserve ${key}`)
evidence.preserved={orders:after.orders.length,salespersons:after.salespersons.length,feedback:after.feedback.length,equalContentKeys:keys}
await writeFile('docs/verification/admin-members-preview-http.json',JSON.stringify(evidence,null,2)+'\n')
console.log(JSON.stringify(evidence,null,2))
