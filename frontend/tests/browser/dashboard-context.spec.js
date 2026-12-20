import {test,expect} from '@playwright/test'
import fs from 'node:fs/promises'
import path from 'node:path'

const baseline=process.env.DFH_DASHBOARD_CONTEXT_BASELINE==='true'
async function login(page){
 await page.goto('/');await page.getByLabel('access',{exact:true}).fill('local-demo-gate');await page.getByRole('button',{name:'下一步',exact:true}).click()
 await page.getByLabel('账号',{exact:true}).fill('demo@example.test');await page.getByLabel('密码',{exact:true}).fill('ChangeMe_12345');await page.getByRole('button',{name:'登录',exact:true}).click()
 await expect(page.locator('.dc-number-columns tbody tr')).toHaveCount(49);await page.getByRole('switch',{name:'自动',exact:true}).uncheck()
}
async function account(page,id){await page.evaluate(async id=>{const {identity,setAccount}=await import('/src/state/account.js');setAccount(id?{...identity.account,id}:null)},id)}
const save=(name,value)=>fs.writeFile(path.resolve(`../docs/verification/dashboard-context-${name}-${baseline?'before':'after'}-20261128.json`),JSON.stringify(value,null,2)+'\n')

test('an account transition clears its data immediately and ignores the previous pending snapshot',async({page})=>{
 await login(page);let calls=0,release,releaseNew,received=false,newReceived=false
 const gate=new Promise(resolve=>release=resolve),newGate=new Promise(resolve=>releaseNew=resolve)
 await page.route('**/api/data-center/snapshot?*',async route=>{
  const own=++calls,response=await route.fetch(),body=await response.json()
  if(own===1){body.data.businessDate='2099-01-01';received=true;await gate}else{body.data.businessDate='2099-02-02';newReceived=true;await newGate}
  try{await route.fulfill({json:body})}catch{}
 })
 await page.locator('.dc-refresh').getByRole('button',{name:'刷新',exact:true}).click();await expect.poll(()=>received).toBe(true)
 await account(page,'dashboard-next-account')
 if(!baseline)await expect.poll(()=>newReceived).toBe(true)
 const immediately={rows:await page.locator('.dc-number-columns tbody tr').count(),businessDate:await page.locator('.dc-context b').first().textContent()}
 if(!baseline)expect(immediately.rows).toBe(0)
 releaseNew();release();if(baseline)await expect(page.locator('.dc-context b').first()).toHaveText('2099-01-01');else await expect(page.locator('.dc-context b').first()).toHaveText('2099-02-02')
 const observed={kind:'Isolated real snapshot DTO with marked date and local UI identity transition; not source session or business mutation',calls,immediately,finalDate:await page.locator('.dc-context b').first().textContent()}
 await save('snapshot',observed)
 if(!baseline)expect(observed.finalDate).not.toBe('2099-01-01')
})

test('a saved replenishment response arriving after account change cannot publish old success',async({page})=>{
 await login(page)
 await page.getByLabel('吃平均数',{exact:true}).fill('5');await page.getByRole('button',{name:'吃平均数',exact:true}).click()
 const preview=page.getByRole('dialog',{name:'核对补货方案'});await expect(preview).toBeVisible()
 let release,received=false,payload,result
 const gate=new Promise(resolve=>release=resolve)
 await page.route('**/api/data-center/tema-replenishment',async route=>{payload=route.request().postDataJSON();const response=await route.fetch();expect(response.status()).toBe(201);result=(await response.json()).data;received=true;await gate;try{await route.fulfill({response})}catch{}})
 await preview.getByRole('button',{name:'确认记录本地补货',exact:true}).click();await expect.poll(()=>received).toBe(true)
 await account(page,'dashboard-next-account')
 if(!baseline)await expect(preview).toHaveCount(0)
 release()
 if(baseline)await expect(page.getByRole('status').filter({hasText:'本地补货操作已记录'})).toBeVisible()
 else await expect(page.getByRole('status').filter({hasText:'本地补货操作已记录'})).toHaveCount(0)
 const observed={kind:'Real isolated local replenishment operation persisted before delayed response; UI identity changed, server identity unchanged',requestId:payload.requestId,serverSaved:Boolean(result.id||result.record?.id),oldSuccessCount:await page.getByRole('status').filter({hasText:'本地补货操作已记录'}).count()}
 await save('submission',observed)
 const records=(await (await page.request.get('/api/data-center/tema-replenishment-records?lotteryCode=MACAU&issueNumber=2026327')).json()).data
 expect(records.some(record=>record.requestId===payload.requestId)).toBe(true)
})

async function plan(page,value){await page.getByLabel('吃平均数',{exact:true}).fill(value);await page.getByRole('button',{name:'吃平均数',exact:true}).click();await expect(page.getByRole('dialog',{name:'核对补货方案'})).toBeVisible()}
const preview=page=>page.getByRole('dialog',{name:'核对补货方案'})
async function fund(page,number){
 const issue=(await (await page.request.get('/api/current-issue?lotteryCode=MACAU')).json()).data.current
 expect((await page.request.post('/api/bets/tema',{data:{requestId:crypto.randomUUID(),salespersonId:'manager',lotteryCode:'MACAU',issueNumber:issue,items:[{number,amount:'50.00'}]}})).status()).toBe(201)
 await page.locator('.dc-refresh').getByRole('button',{name:'刷新',exact:true}).click();await expect(page.locator(`[data-selection="${number}"] .dc-source-amount`)).toHaveText('50.00')
}

test('an old saved response cannot close the new account plan or release its pending submit lock',async({page})=>{
 test.skip(baseline,'Independent generations for old/new operation responses')
 await login(page);await fund(page,39);const attempts=[]
 await page.route('**/api/data-center/tema-replenishment',async route=>{
  const attempt={payload:route.request().postDataJSON(),saved:false};attempt.gate=new Promise(resolve=>attempt.release=resolve);attempts.push(attempt)
  const response=await route.fetch();expect(response.status()).toBe(201);attempt.saved=true;await attempt.gate;try{await route.fulfill({response})}catch{}
 })
 await plan(page,'5');await preview(page).getByRole('button',{name:'确认记录本地补货',exact:true}).click();await expect.poll(()=>attempts[0]?.saved).toBe(true)
 await account(page,'dashboard-next-account');await expect(preview(page)).toHaveCount(0);await expect(page.locator('.dc-number-columns tbody tr')).toHaveCount(49)
 await plan(page,'1');await preview(page).getByRole('button',{name:'确认记录本地补货',exact:true}).click();await expect.poll(()=>attempts[1]?.saved).toBe(true)
 attempts[0].release();await page.waitForTimeout(150)
 await expect(preview(page).getByRole('button',{name:'提交中…',exact:true})).toBeDisabled()
 await expect(page.getByRole('status').filter({hasText:'本地补货操作已记录'})).toHaveCount(0)
 attempts[1].release();await expect(preview(page)).toHaveCount(0);await expect(page.getByRole('status').filter({hasText:'本地补货操作已记录'})).toBeVisible()
 const records=(await (await page.request.get('/api/data-center/tema-replenishment-records?lotteryCode=MACAU&issueNumber=2026327')).json()).data
 for(const attempt of attempts)expect(records.filter(row=>row.requestId===attempt.payload.requestId)).toHaveLength(1)
})

test('same-context lost replenishment response retries its original body and saves one operation',async({page})=>{
 test.skip(baseline,'Retain exact idempotency request across response loss')
 await login(page);await fund(page,40);const payloads=[]
 await page.route('**/api/data-center/tema-replenishment',async route=>{
  payloads.push(route.request().postDataJSON());const response=await route.fetch();expect(response.status()).toBe(payloads.length===1?201:200)
  if(payloads.length===1)await route.fulfill({status:503,json:{code:'TEST_LOST_RESPONSE',message:'接收结果未知'}})
  else await route.fulfill({response})
 })
 await plan(page,'3');await preview(page).getByRole('button',{name:'确认记录本地补货',exact:true}).click();await expect(preview(page).getByRole('alert')).toContainText('接收结果未知')
 await preview(page).getByRole('button',{name:'确认记录本地补货',exact:true}).click();await expect(preview(page)).toHaveCount(0)
 expect(payloads).toHaveLength(2);expect(payloads[1]).toEqual(payloads[0])
 await expect(page.getByRole('status').filter({hasText:'相同请求未重复写入'})).toBeVisible()
 const records=(await (await page.request.get('/api/data-center/tema-replenishment-records?lotteryCode=MACAU&issueNumber=2026327')).json()).data
 expect(records.filter(row=>row.requestId===payloads[0].requestId)).toHaveLength(1)
})

test('old supplementary reads cannot overwrite new account history, people or display window',async({page})=>{
 test.skip(baseline,'Scope every independent dashboard read')
 let peopleCalls=0,historyCalls=0,windowCalls=0,releasePeople,releaseHistory,releaseWindow
 let oldPeople=false,oldHistory=false,oldWindow=false
 const peopleGate=new Promise(resolve=>releasePeople=resolve),historyGate=new Promise(resolve=>releaseHistory=resolve),windowGate=new Promise(resolve=>releaseWindow=resolve)
 await page.route('**/api/salespersons',async route=>{
  const own=++peopleCalls,response=await route.fetch(),body=await response.json()
  for(const person of body.data)person.name=own===1?'旧账号业务员':'新账号业务员'
  if(own===1){oldPeople=true;await peopleGate}try{await route.fulfill({json:body})}catch{}
 })
 await page.route('**/api/data-center/tema-replenishment-records?*',async route=>{
  const own=++historyCalls,response=await route.fetch(),body=await response.json()
  body.data=[{id:own===1?'old-history':'new-history',issueNumber:'2026327',createdAt:'2026-11-28T10:00:00+08:00',items:[{number:1,amount:own===1?'1.00':'2.00'}],totalAmount:own===1?'1.00':'2.00',numberCount:1,operationType:'AVERAGE'}]
  if(own===1){oldHistory=true;await historyGate}try{await route.fulfill({json:body})}catch{}
 })
 await page.route('**/api/data-center/display-window?*',async route=>{
  const own=++windowCalls,data={lotteryCode:'MACAU',issueNumber:'2026327',available:true,displayAt:new Date(Date.now()-60000).toISOString(),endsAt:new Date(Date.now()+(own===1?30:120)*60000).toISOString()}
  if(own===1){oldWindow=true;await windowGate}try{await route.fulfill({json:{code:0,data}})}catch{}
 })
 await login(page);await expect.poll(()=>oldPeople&&oldHistory&&oldWindow).toBe(true)
 await account(page,'dashboard-next-account');await expect.poll(()=>historyCalls).toBeGreaterThan(1);await expect.poll(()=>windowCalls).toBeGreaterThan(1);await expect.poll(()=>peopleCalls).toBeGreaterThan(1)
 await expect(page.locator('.dc-replenishment-record')).toHaveCount(1)
 await expect(page.locator('.dc-window')).toHaveAttribute('data-known','true')
 const before=await page.locator('.dc-window').textContent();expect(before).toMatch(/01:59:|02:00:/)
 releasePeople();releaseHistory();releaseWindow();await page.waitForTimeout(150)
 await expect(page.locator('.dc-window')).toContainText(before.slice(0,-2))
 await expect(page.locator('.dc-replenishment-record')).toContainText('2.00')
 await page.getByRole('combobox',{name:'搜索业务员'}).focus();await expect(page.getByRole('listbox')).toContainText('新账号业务员');await expect(page.getByRole('listbox')).not.toContainText('旧账号业务员')
})

test('unmount after a real saved operation ignores its late response and starts no further dashboard read',async({page})=>{
 test.skip(baseline,'Unmounted component cannot process an old POST receipt')
 await login(page);await fund(page,41);let release,received=false,reads=0
 const gate=new Promise(resolve=>release=resolve)
 page.on('request',request=>{if(request.url().includes('/api/data-center/snapshot?'))reads++})
 await page.route('**/api/data-center/tema-replenishment',async route=>{const response=await route.fetch();expect(response.status()).toBe(201);received=true;await gate;try{await route.fulfill({response})}catch{}})
 await plan(page,'4');await preview(page).getByRole('button',{name:'确认记录本地补货',exact:true}).click();await expect.poll(()=>received).toBe(true)
 await page.evaluate(async()=>{const {default:router}=await import('/src/router.js');await router.push('/issues')});await expect(page).toHaveURL('/issues')
 const before=reads;release();await page.waitForTimeout(150);expect(reads).toBe(before)
 await expect(page.getByRole('status').filter({hasText:'本地补货操作已记录'})).toHaveCount(0)
})

test('snapshot timeout is recoverable and clearing the account stops further dashboard reads',async({page})=>{
 test.skip(baseline,'Bounded current read and logout clear')
 await login(page);let release,received=false,calls=0
 const gate=new Promise(resolve=>release=resolve)
 await page.route('**/api/data-center/snapshot?*',async route=>{calls++;const response=await route.fetch();received=true;await gate;try{await route.fulfill({response})}catch{}})
 await page.clock.install();await page.locator('.dc-refresh').getByRole('button',{name:'刷新',exact:true}).click();await expect.poll(()=>received).toBe(true)
 await page.clock.fastForward(15001);await expect(page.locator('.data-center-view').getByRole('alert')).toContainText('数据中心读取超时')
 await expect(page.locator('.dc-number-columns tbody tr')).toHaveCount(0)
 await page.unroute('**/api/data-center/snapshot?*');release();await page.getByRole('button',{name:'重新加载',exact:true}).click();await expect(page.locator('.dc-number-columns tbody tr')).toHaveCount(49)
 await account(page,null);await expect(page.locator('.dc-number-columns tbody tr')).toHaveCount(0)
 const count=calls;await page.clock.fastForward(35000);expect(calls).toBe(count)
})
