import assert from 'node:assert/strict'
import {readFile,writeFile} from 'node:fs/promises'
import {execFileSync} from 'node:child_process'
import {resolve} from 'node:path'

const base=process.argv[2]||'http://127.0.0.1:5180'
const review=process.argv.includes('--review')
assert.ok(['127.0.0.1','localhost'].includes(new URL(base).hostname),'Local preview only')
const cookies=new Map(),evidence={observedAt:new Date().toISOString(),base,scope:'Session login/logout and business GETs only; no image upload, recognition, repair or order mutation'}
async function request(path,body,status=200){
  const response=await fetch(base+path,{method:body?'POST':'GET',redirect:'error',signal:AbortSignal.timeout(15000),headers:{Accept:'application/json','Content-Type':'application/json',Origin:base,Cookie:[...cookies].map(([k,v])=>`${k}=${v}`).join('; ')},body:body?JSON.stringify(body):undefined})
  for(const value of response.headers.getSetCookie()){const pair=value.split(';')[0],i=pair.indexOf('=');cookies.set(pair.slice(0,i),pair.slice(i+1))}
  assert.equal(response.status,status,path)
  const result=await response.json();if(status!==200)return result
  assert.ok(result.code===0||result.code==='0',path);return result.data
}
let loggedIn=false
try{
  evidence.health=await request('/health')
  await request('/api/auth/access',{accessCode:process.env.DEMO_ACCESS_CODE||'local-demo-gate'})
  await request('/api/auth/login',{username:process.env.DEMO_LOGIN||'demo@example.test',password:process.env.DEMO_PASSWORD||'ChangeMe_12345'});loggedIn=true
  const stamp=await request('/api/bets/workbench-read/images')
  assert.equal(typeof stamp,'string');assert.match(stamp,/^[a-f0-9]{64}$/)
  const cases=await request('/api/bets/quick/image-cases');assert.ok(Array.isArray(cases))
  assert.ok(cases.every(row=>row.ocrAvailable===false),'Daily preview must retain its unconfigured engine')
  assert.equal(await request('/api/bets/workbench-read/images'),stamp)
  evidence.images={stamp,stable:true,count:cases.length,caseEnginesUnconfigured:cases.every(row=>row.ocrAvailable===false)}
  const response=await fetch(base+'/src/components/QuickEntry.vue');assert.equal(response.status,200)
  const served=await response.text()
  for(const marker of ['QuickImageCaseDialog','canImageProcess','重试图片提交'])assert.ok(served.includes(marker),marker)
  evidence.servedQuickEntry=true
  const component=await fetch(base+'/src/components/QuickImageCaseDialog.vue');assert.equal(component.status,200)
  const compiled=await component.text()
  for(const marker of ['预览修正结果','确认修复并入单','原图预览','linkedOrders','pendingSuggestion'])assert.ok(compiled.includes(marker),marker)
  evidence.servedImageReview=true
  if(review){
    const missing=await request('/api/bets/quick/image-cases/img_missing/order',undefined,404)
    const reverse=await request('/api/bets/quick/image-cases/order/order_missing',undefined,404)
    assert.equal(missing.code,'IMAGE_CASE_NOT_FOUND');assert.equal(reverse.code,'ORDER_NOT_FOUND')
    evidence.linkedReadRoutes={caseOrder:missing.code,orderImage:reverse.code}
  }
}finally{if(loggedIn)await request('/api/auth/logout',{})}
const before=JSON.parse(await readFile(review?'backend/runtime/preview-before-image-review-20261126.json':'backend/runtime/preview-before-image-ocr-20261126.json','utf8'))
const php='$f=fopen($argv[1],"rb");if(!$f||!flock($f,LOCK_SH))throw new RuntimeException("lock");try{echo stream_get_contents($f);}finally{flock($f,LOCK_UN);fclose($f);}'
const after=JSON.parse(execFileSync('php',['-r',php,resolve('backend/runtime/preview-final-20261125.json')],{encoding:'utf8',maxBuffer:16*1024*1024,windowsHide:true}))
const keys=['orders','salespersons','feedback','accountBusiness','quickTasks','orderRevisions','orderActions','payments','walletReceipts','members','walletBalances','walletLedger']
for(const key of keys)assert.deepEqual(after[key],before[key],`Preserve ${key}`)
evidence.preserved={orders:after.orders.length,salespersons:after.salespersons.length,feedback:after.feedback.length,equalContentKeys:keys}
await writeFile(review?'docs/verification/image-review-preview-http.json':'docs/verification/image-ocr-preview-http.json',JSON.stringify(evidence,null,2)+'\n')
console.log(JSON.stringify(evidence,null,2))
