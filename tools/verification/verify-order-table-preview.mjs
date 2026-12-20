import assert from 'node:assert/strict'
import { readFile, writeFile } from 'node:fs/promises'
import { execFileSync } from 'node:child_process'
import { resolve } from 'node:path'
const base=process.argv[2]||'http://127.0.0.1:5180'
if(!['127.0.0.1','localhost'].includes(new URL(base).hostname))throw new Error('Local preview only')
const cookies=new Map(), evidence={observedAt:new Date().toISOString(),base,scope:'Authenticated GET report/list and served frontend; no business mutation'}
async function request(path,body){
 const response=await fetch(base+path,{method:body?'POST':'GET',redirect:'error',signal:AbortSignal.timeout(15000),headers:{Accept:'application/json','Content-Type':'application/json',Origin:base,Cookie:[...cookies].map(([k,v])=>`${k}=${v}`).join('; ')},body:body?JSON.stringify(body):undefined})
 for(const value of response.headers.getSetCookie()){const pair=value.split(';')[0],i=pair.indexOf('=');cookies.set(pair.slice(0,i),pair.slice(i+1))}
 assert.equal(response.status,200,path);const result=await response.json();if('code'in result)assert.equal(result.code,0,path);return result.data??result
}
let loggedIn=false
try{
 evidence.health=await request('/health')
 await request('/api/auth/access',{accessCode:process.env.DEMO_ACCESS_CODE||'local-demo-gate'})
 await request('/api/auth/login',{username:process.env.DEMO_LOGIN||'demo@example.test',password:process.env.DEMO_PASSWORD||'ChangeMe_12345',remember:false});loggedIn=true
 const date=new Date().toLocaleDateString('en-CA',{timeZone:'Asia/Shanghai'})
 const report=await request(`/api/bets/tema/salesperson-report?date=${date}`)
 assert.equal(report.date,date);assert.equal(report.scope.sourceScopeKnown,false);assert.equal(report.scope.timeZone,'Asia/Shanghai');assert.ok(Array.isArray(report.rows));assert.ok(report.rows.every(row=>row.salespersonId!=='manager'))
 evidence.report={date,rowCount:report.rows.length,summary:report.summary,scope:report.scope}
 const orders=await request('/api/bets/tema?lotteryCode=MACAU')
 assert.ok(orders.items.every(row=>Object.hasOwn(row,'displayStatus')&&Object.hasOwn(row,'rebate')&&Object.hasOwn(row,'amount')))
 evidence.orders={total:orders.total,summary:orders.summary,displayAliasCount:orders.items.length}
 evidence.served=[]
 for(const [path,marker] of [['/src/components/OrderList.vue','SalesReportDialog'],['/src/components/OrderTextDialog.vue','initialText'],['/src/views/BetDetailsView.vue','SalesSidebar'],['/src/order-table.css','statistics-orders']]){const response=await fetch(base+path);assert.equal(response.status,200);assert.ok((await response.text()).includes(marker));evidence.served.push(path)}
}finally{if(loggedIn){await request('/api/auth/logout',{});evidence.loggedOut=true}}
const before=JSON.parse(await readFile('backend/runtime/preview-before-order-table-20261125.json','utf8'))
const php='$f=fopen($argv[1],"rb");if(!$f||!flock($f,LOCK_SH))throw new RuntimeException("lock");try{echo stream_get_contents($f);}finally{flock($f,LOCK_UN);fclose($f);}'
const after=JSON.parse(execFileSync('php',['-r',php,resolve('backend/runtime/preview-final-20261125.json')],{encoding:'utf8',maxBuffer:16*1024*1024,windowsHide:true}))
const keys=['orders','salespersons','feedback','accountBusiness','quickTasks','orderRevisions','orderActions','payments','walletReceipts']
for(const key of keys)assert.deepEqual(after[key],before[key],`Preserve ${key}`)
evidence.preserved={orders:after.orders.length,salespersons:after.salespersons.length,feedback:after.feedback.length,equalContentKeys:keys}
await writeFile('docs/verification/order-table-preview-http.json',JSON.stringify(evidence,null,2)+'\n')
console.log(JSON.stringify(evidence,null,2))
