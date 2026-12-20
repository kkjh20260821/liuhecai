import assert from 'node:assert/strict'
import { readFile, writeFile } from 'node:fs/promises'
import { execFileSync } from 'node:child_process'
import { resolve } from 'node:path'

const base=process.argv[2]||'http://127.0.0.1:5180'
const checkViewLimit=process.argv.includes('--view-limit')
assert.ok(['127.0.0.1','localhost'].includes(new URL(base).hostname),'Local preview only')
const cookies=new Map(), evidence={observedAt:new Date().toISOString(),base,scope:'Local authenticated GETs and session login/logout only; no business mutation'}
async function request(path,body,status=200){
  const response=await fetch(base+path,{method:body?'POST':'GET',redirect:'error',signal:AbortSignal.timeout(15000),headers:{Accept:'application/json','Content-Type':'application/json',Origin:base,Cookie:[...cookies].map(([k,v])=>`${k}=${v}`).join('; ')},body:body?JSON.stringify(body):undefined})
  for(const value of response.headers.getSetCookie()){const pair=value.split(';')[0],i=pair.indexOf('=');cookies.set(pair.slice(0,i),pair.slice(i+1))}
  assert.equal(response.status,status,path)
  const result=await response.json()
  if(status===200)assert.ok(result.code===0||result.code==='0',path)
  return result.data
}
let loggedIn=false
try{
  evidence.health=await request('/health')
  await request('/api/auth/access',{accessCode:process.env.DEMO_ACCESS_CODE||'local-demo-gate'})
  await request('/api/auth/login',{username:process.env.DEMO_LOGIN||'demo@example.test',password:process.env.DEMO_PASSWORD||'ChangeMe_12345'});loggedIn=true
  const people=await request('/api/salespersons')
  assert.ok(Array.isArray(people)&&people.every(person=>String(person.id)!=='manager'))
  assert.equal(new Set(people.map(person=>String(person.id))).size,people.length)
  evidence.directory={shape:'array',count:people.length,containsManager:false}
  const issue=await request('/api/current-issue?lotteryCode=MACAU')
  const groups=await request(`/api/data-center/summary?lotteryCode=MACAU&issueNumber=${issue.current}&allSalespeople=true`)
  const snapshot=await request(`/api/data-center/snapshot?lotteryCode=MACAU&issueNumber=${issue.current}&allSalespeople=true`)
  assert.equal(groups.length,8)
  assert.deepEqual(groups,snapshot.groups.map(group=>({...group,localReplenishmentAmount:group.replenishmentAmount,replenishmentAmount:null})))
  assert.ok(groups.every(group=>group.grossAmount===null&&group.netAmount===null&&group.replenishmentAmount===null&&/^\d+\.\d{2}$/.test(group.recordedAmount)))
  await request('/api/data-center/summary?lotteryCode=MACAU&issueNumber=1900001&allSalespeople=true',undefined,409)
  evidence.summary={rows:groups.length,recordedAmountsMatchCanonical:true,unknownFinancialFieldsRemainNull:true,staleIssueStatus:409}
  if(checkViewLimit){
    const page=await request(`/api/bets/tema?lotteryCode=MACAU&issueNumber=${issue.current}`)
    const workbench=await request(`/api/bets/workbench-read/orders?lotteryCode=MACAU&issueNumber=${issue.current}`)
    const membership=await request('/api/account/membership')
    const invites=await request('/api/invites')
    assert.equal(page.viewLimit,workbench.access.viewLimit)
    assert.equal(page.viewLimit,membership.rankingLimit)
    assert.equal(page.visibleTotal,page.viewLimit===null?page.total:Math.min(page.total,page.viewLimit))
    assert.equal(page.viewLimited,page.visibleTotal<page.total)
    if(page.viewLimit!==null)assert.ok(page.items.length<=page.viewLimit)
    evidence.viewing={viewLimit:page.viewLimit,membershipLimit:membership.rankingLimit,independentExportLimit:membership.exportLimit,total:page.total,visibleTotal:page.visibleTotal,newTrialDays:invites.summary.trialDays}
    const response=await fetch(base+'/src/components/OrderList.vue');assert.equal(response.status,200);assert.ok((await response.text()).includes('pollAccess'))
  }
  evidence.served=[]
  for(const [path,marker] of [['/src/domain/salesDirectory.js','normalizeSalespeople'],['/src/domain/apiResponse.js',"body.code !== '0'"],['/src/state/salespeople.js','includeManager: true']]){
    const response=await fetch(base+path);assert.equal(response.status,200);assert.ok((await response.text()).includes(marker));evidence.served.push(path)
  }
}finally{if(loggedIn)await request('/api/auth/logout',{})}
const before=JSON.parse(await readFile(checkViewLimit?'backend/runtime/preview-before-order-view-limit-20261126.json':'backend/runtime/preview-before-sales-directory-20261126.json','utf8'))
const php='$f=fopen($argv[1],"rb");if(!$f||!flock($f,LOCK_SH))throw new RuntimeException("lock");try{echo stream_get_contents($f);}finally{flock($f,LOCK_UN);fclose($f);}'
const after=JSON.parse(execFileSync('php',['-r',php,resolve('backend/runtime/preview-final-20261125.json')],{encoding:'utf8',maxBuffer:16*1024*1024,windowsHide:true}))
const keys=['orders','salespersons','feedback','accountBusiness','quickTasks','orderRevisions','orderActions','payments','walletReceipts','members','walletBalances','walletLedger']
for(const key of keys)assert.deepEqual(after[key],before[key],`Preserve ${key}`)
evidence.preserved={orders:after.orders.length,salespersons:after.salespersons.length,feedback:after.feedback.length,equalContentKeys:keys}
await writeFile(checkViewLimit?'docs/verification/order-view-limit-preview-http.json':'docs/verification/sales-directory-preview-http.json',JSON.stringify(evidence,null,2)+'\n')
console.log(JSON.stringify(evidence,null,2))
