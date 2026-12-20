import {test,expect} from '@playwright/test'
import fs from 'node:fs/promises'
import path from 'node:path'

const baseline=process.env.DFH_MANUAL_CONTEXT_BASELINE==='true'
async function login(page){
 await page.addInitScript(()=>localStorage.setItem('dfh:sales-preferences:v1:demo-account',JSON.stringify({clipboard:false,autoRefresh:false,autoRegion:true})))
 await page.goto('/sales');await page.getByLabel('access',{exact:true}).fill('local-demo-gate');await page.getByRole('button',{name:'下一步',exact:true}).click()
 await page.getByLabel('账号',{exact:true}).fill('demo@example.test');await page.getByLabel('密码',{exact:true}).fill('ChangeMe_12345');await page.getByRole('button',{name:'登录',exact:true}).click()
 await expect(page).toHaveURL('/sales');await expect(page.locator('.params strong').first()).not.toHaveText('—')
 await page.getByLabel('号码 1 金额',{exact:true}).fill('10')
 await expect(page.getByRole('button',{name:'下注',exact:true})).toBeEnabled()
}
async function confirm(page){if(await page.getByLabel('单注金额',{exact:true}).count()){await page.getByRole('button',{name:'下注',exact:true}).click();await expect(page.locator('.confirm-dialog')).toBeVisible()}else await expect(page.getByRole('button',{name:'下注',exact:true})).toBeEnabled()}
async function send(page){if(await page.locator('.confirm-dialog').count())await page.getByRole('button',{name:/^确认下注 /}).click();else await page.getByRole('button',{name:'下注',exact:true}).click()}
async function account(page,id){await page.evaluate(async id=>{const {identity,setAccount}=await import('/src/state/account.js');setAccount({...identity.account,id})},id)}
async function holdPost(page,{failure=false}={}){
 let received=false,payload,response,release
 const gate=new Promise(resolve=>release=resolve)
 await page.route('**/api/bets/tema',async route=>{
  if(route.request().method()!=='POST')return route.continue()
  payload=route.request().postDataJSON()
  if(!failure)response=await route.fetch()
  received=true;await gate
  if(failure)await route.fulfill({status:503,json:{code:'TEST_UNAVAILABLE',message:'controlled response failure'}})
  else await route.fulfill({response})
 })
 return {received:()=>received,payload:()=>payload,response:()=>response,release}
}
async function saveEvidence(name,value){await fs.writeFile(path.resolve(`../docs/verification/manual-flow-context-${name}-${baseline?'before':'after'}-20261128.json`),JSON.stringify(value,null,2)+'\n')}

test('pending real manual success cannot replace a different salesperson draft or publish its success there',async({page})=>{
 await login(page);await confirm(page);const held=await holdPost(page)
 await send(page);await expect.poll(held.received).toBe(true)
 expect(held.response().status()).toBe(201)
 // The real storage listener can reassign the active person from another tab,
 // even while the submitting confirmation blocks pointer interaction locally.
 await page.evaluate(()=>window.dispatchEvent(new StorageEvent('storage',{key:'dfh:salesperson:v1:demo-account',newValue:'1'})))
 await expect(page.locator('.confirm-dialog')).toHaveCount(0)
 await page.getByLabel('号码 2 金额',{exact:true}).fill('27')
 held.release();await expect(page.getByRole('button',{name:'下注',exact:true})).toBeEnabled()
 const observed={kind:'Isolated real Webman bet; held successful HTTP response, then salesperson changed',status:await page.locator('.sales-workspace > .inline-notice,.sales-results-scroll > .inline-notice').allTextContents(),newDraft:await page.getByLabel('号码 2 金额',{exact:true}).inputValue()}
 await saveEvidence('person',observed)
 expect(observed.newDraft).toBe('27')
 if(!baseline)expect(observed.status.join(' ')).not.toContain('已记录：')
 const receipt=(await (await page.request.get('/api/bets/manual/submissions/'+held.payload().requestId)).json()).data
 expect(receipt.status).toBe('RECORDED')
})

test('switching accounts invalidates an open confirmation and clears the former account manual draft',async({page})=>{
 await login(page);await page.getByRole('button',{name:'连码',exact:true}).click()
 for(const n of ['01','02','03'])await page.locator('.combination-entry .combo-selection').getByRole('button',{name:n,exact:true}).click()
 await page.getByLabel('单注金额',{exact:true}).fill('10');await confirm(page)
 let posts=0;page.on('request',request=>{if(request.method()==='POST'&&request.url().endsWith('/api/bets/tema'))posts++})
 await account(page,'isolated-next-account')
 const observed={kind:'Local UI identity transition only; no source request',confirmationCount:await page.locator('.confirm-dialog').count(),draft:await page.getByLabel('单注金额',{exact:true}).inputValue(),posts}
 await saveEvidence('account',observed)
 if(!baseline){await expect(page.locator('.confirm-dialog')).toHaveCount(0);await expect(page.getByLabel('单注金额',{exact:true})).toHaveValue('');expect(posts).toBe(0)}
})

test('old failed POST after account change or unmount cannot initiate a receipt recovery read',async({page})=>{
 test.skip(baseline,'Baseline records only the two independently observed failures')
 await login(page);await confirm(page);const held=await holdPost(page,{failure:true})
 let reads=0;page.on('request',request=>{if(request.url().includes('/api/bets/manual/submissions/'))reads++})
 await send(page);await expect.poll(held.received).toBe(true)
 await account(page,'isolated-next-account');held.release()
 await expect(page.getByRole('button',{name:'下注',exact:true})).toBeDisabled()
 await page.waitForTimeout(300);expect(reads).toBe(0);await expect(page.locator('.sales-workspace')).not.toContainText('提交结果尚未确认')
 await page.getByLabel('号码 1 金额',{exact:true}).fill('11');await confirm(page)
 const second=await holdPost(page,{failure:true});await send(page);await expect.poll(second.received).toBe(true)
 await page.getByRole('navigation',{name:'主导航'}).getByRole('link',{name:'开奖数据'}).click();await expect(page).toHaveURL('/issues')
 second.release();await page.waitForTimeout(300);expect(reads).toBe(0)
})

test('same-context lost response recovers the real receipt and preserves a newer edited amount',async({page})=>{
 test.skip(baseline,'Normal recovery regression after the context fix')
 await login(page);await confirm(page)
 let payload,readCount=0
 page.on('request',request=>{if(request.url().includes('/api/bets/manual/submissions/'))readCount++})
 const held=await holdPost(page)
 await send(page);await expect.poll(held.received).toBe(true);payload=held.payload()
 // An ordinary late success keeps any amount edited after confirmation.
 await page.getByLabel('号码 1 金额',{exact:true}).fill('23')
 held.release();await expect(page.locator('.confirm-dialog')).toHaveCount(0)
 await expect(page.getByLabel('号码 1 金额',{exact:true})).toHaveValue('23')
 await expect(page.locator('.sales-results-scroll')).toContainText('已记录：')
 await page.unroute('**/api/bets/tema');await confirm(page)
 await page.route('**/api/bets/tema',async route=>{
  if(route.request().method()!=='POST')return route.continue()
  payload=route.request().postDataJSON();const response=await route.fetch();expect(response.status()).toBe(201)
  await route.fulfill({status:503,json:{code:'TEST_LOST_RESPONSE',message:'controlled lost response'}})
 })
 await send(page);await expect(page.locator('.confirm-dialog')).toHaveCount(0)
 await expect(page.getByLabel('号码 1 金额',{exact:true})).toHaveValue('');expect(readCount).toBe(1)
 const receipt=(await (await page.request.get('/api/bets/manual/submissions/'+payload.requestId)).json()).data;expect(receipt.status).toBe('RECORDED')
})

test('a real persisted receipt arriving after account change cannot clear the new account draft',async({page})=>{
 test.skip(baseline,'Late recovery read is checked after the context fix')
 await login(page);await confirm(page)
 let received=false,release,payload
 const gate=new Promise(resolve=>release=resolve)
 await page.route('**/api/bets/tema',async route=>{
  if(route.request().method()!=='POST')return route.continue()
  payload=route.request().postDataJSON();const response=await route.fetch();expect(response.status()).toBe(201)
  await route.fulfill({status:503,json:{code:'TEST_LOST_RESPONSE',message:'controlled lost response'}})
 })
 await page.route('**/api/bets/manual/submissions/*',async route=>{const response=await route.fetch();received=true;await gate;await route.fulfill({response})})
 await send(page);await expect.poll(()=>received).toBe(true)
 await account(page,'isolated-next-account');await page.getByLabel('号码 3 金额',{exact:true}).fill('31')
 release();await expect(page.getByRole('button',{name:'下注',exact:true})).toBeEnabled()
 await expect(page.getByLabel('号码 3 金额',{exact:true})).toHaveValue('31')
 await expect(page.locator('.sales-results-scroll')).not.toContainText('已记录：')
 await expect(page.locator('.sales-results-scroll')).not.toContainText('提交结果尚未确认')
 expect(payload.requestId).toBeTruthy()
})

test('an uncertain submission retries the original request id exactly once and reads one real order',async({page})=>{
 test.skip(baseline,'Same-scope original-request retry regression')
 await login(page);await confirm(page)
 const payloads=[]
 await page.route('**/api/bets/tema',async route=>{
  if(route.request().method()!=='POST')return route.continue()
  payloads.push(route.request().postDataJSON())
  if(payloads.length===1)return route.fulfill({status:503,json:{code:'TEST_BEFORE_COMMIT',message:'controlled unavailable before commit'}})
  const response=await route.fetch();expect(response.status()).toBe(201);await route.fulfill({response})
 })
 await send(page)
 await expect(page.locator('.sales-results-scroll')).toContainText('提交结果尚未确认')
 await expect(page.getByRole('button',{name:'下注',exact:true})).toBeDisabled()
 await page.getByRole('button',{name:'重试本次下注',exact:true}).click();await expect(page.locator('.confirm-dialog')).toHaveCount(0)
 expect(payloads).toHaveLength(2);expect(payloads[1]).toEqual(payloads[0])
 const listing=(await (await page.request.get('/api/bets/tema?lotteryCode=MACAU')).json()).data
 expect(listing.items.filter(row=>row.requestId===payloads[0].requestId)).toHaveLength(1)
})

for(const kind of ['classification','combination'])test(`late ${kind} bet success stays with its original salesperson`,async({page})=>{
 test.skip(baseline,'Both shared manual endpoint families use the same scope guard')
 await login(page)
 if(kind==='classification'){
  await page.getByRole('button',{name:'平码',exact:true}).click();await page.getByLabel('号码 4 金额',{exact:true}).fill('12')
 }else{
  await page.getByRole('button',{name:'连码',exact:true}).click()
  for(const n of ['01','02','03'])await page.locator('.combination-entry .combo-selection').getByRole('button',{name:n,exact:true}).click()
  await page.getByLabel('单注金额',{exact:true}).fill('15')
 }
 await confirm(page)
 let received=false,payload,response,release
 const gate=new Promise(resolve=>release=resolve),endpoint=kind==='classification'?'/api/bets/manual':'/api/bets/manual/combination'
 await page.route('**'+endpoint,async route=>{payload=route.request().postDataJSON();response=await route.fetch();received=true;await gate;await route.fulfill({response})})
 await send(page);await expect.poll(()=>received).toBe(true);expect(response.status()).toBe(201)
 await page.evaluate(()=>window.dispatchEvent(new StorageEvent('storage',{key:'dfh:salesperson:v1:demo-account',newValue:'1'})))
 release();await expect(page.locator('.confirm-dialog')).toHaveCount(0)
 await expect(page.locator('.sales-results-scroll')).not.toContainText('已记录：')
 const receipt=(await (await page.request.get('/api/bets/manual/submissions/'+payload.requestId)).json()).data;expect(receipt.status).toBe('RECORDED')
})

test('old configuration and recording-status reads cannot reenable intake in a changed account',async({page})=>{
 test.skip(baseline,'Account-scoped supporting read regression')
 await login(page)
 let configCalls=0,statusCalls=0,releaseConfig,releaseStatus
 const configGate=new Promise(resolve=>releaseConfig=resolve),statusGate=new Promise(resolve=>releaseStatus=resolve)
 await page.route('**/api/bets/play-context?*',async route=>{
  const own=++configCalls,response=await route.fetch(),body=await response.json()
  if(own===1)await configGate
  else Object.assign(body.data,{allowed:false,oddsA:'12.00'})
  await route.fulfill({json:body})
 })
 await page.route('**/api/system/recording-status',async route=>{
  const own=++statusCalls
  if(own===1)await statusGate
  await route.fulfill({json:{code:0,data:{blocked:own!==1,message:own===1?'':'new-account-paused',remainingSeconds:10}}})
 })
 await page.evaluate(()=>{window.dispatchEvent(new Event('dfh:refresh'));window.dispatchEvent(new Event('focus'))})
 await expect.poll(()=>configCalls).toBe(1);await expect.poll(()=>statusCalls).toBe(1)
 await account(page,'isolated-next-account')
 await expect(page.locator('.params strong').first()).toHaveText('12.00')
 await expect(page.locator('.sales-workspace')).toContainText('new-account-paused')
 releaseConfig();releaseStatus();await page.waitForTimeout(300)
 await page.getByLabel('号码 5 金额',{exact:true}).fill('17')
 await expect(page.getByRole('button',{name:'下注',exact:true})).toBeDisabled()
 await expect(page.locator('.params strong').first()).toHaveText('12.00')
 await expect(page.locator('.sales-workspace')).toContainText('new-account-paused')
})
