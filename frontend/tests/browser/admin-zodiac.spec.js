import {test,expect} from '@playwright/test'
import path from 'node:path'
import { adminPaths } from './adminEntryPaths'
const { admin: ADMIN_ENTRY, ledger: LEDGER_ENTRY } = adminPaths()
const admin=ADMIN_ENTRY, year=new Date().getFullYear(), endpoint='/api/admin/zodiac-configs/'+year
async function data(response){expect(response.ok(),await response.text()).toBeTruthy();const body=await response.json();expect(body.code).toBe(0);return body.data}
async function login(page){await data(await page.request.post('/api/admin/auth/login',{data:{username:'admin@example.test',password:'ChangeAdmin_12345'}}));await page.goto(admin);await page.getByRole('button',{name:'生肖配置',exact:true}).click();await expect(page.locator('.year-choice-grid button').first()).toBeEnabled()}
async function current(request){return data(await request.get(endpoint))}
async function save(request,name){const prior=await current(request);return data(await request.put(endpoint,{data:{yearZodiac:name,expectedRevision:prior.revision}}))}
const choose=(page,name)=>page.locator('.year-choice-grid').getByRole('button',{name:new RegExp(name+'年')}).click()
test('desktop annual selection saves one mapping used by conditions, parser, data center and audit',async({page})=>{
  const errors=[];page.on('pageerror',e=>errors.push(e.message));expect((await page.request.get(endpoint)).status()).toBe(401);await login(page)
  const before=await current(page.request)
  try{
    await choose(page,'龙');await expect(page.locator('[data-zodiac="龙"] .zodiac-card-numbers')).toHaveText('0113253749')
    await page.getByRole('button',{name:'保存当前配置',exact:true}).click();await expect(page.locator('.zodiac-notice')).toContainText('已保存为龙年')
    await page.screenshot({path:path.resolve('../docs/verification/local-admin-zodiac-desktop.png'),fullPage:true})
    await data(await page.request.post('/api/auth/access',{data:{accessCode:'local-demo-gate'}}));await data(await page.request.post('/api/auth/login',{data:{username:'demo@example.test',password:'ChangeMe_12345'}}))
    const conditions=await data(await page.request.get('/api/bets/quick/conditions')),preview=await data(await page.request.post('/api/bets/quick/preview',{data:{rawText:'马各100',fallbackLotteryCode:'MACAU'}}))
    expect(conditions.items.find(r=>r.key==='马').numbers).toEqual([11,23,35,47]);expect(preview.numbers).toEqual([11,23,35,47])
    const center=await data(await page.request.get('/api/data-center/snapshot'));expect(center.rows.find(r=>r.number===1).zodiac).toBe('龙')
    const audit=await data(await page.request.get('/api/admin/audit-logs?actionCode=ZODIAC_CONFIG_UPDATED'));expect(audit.items[0].summary).toContain('年度生肖')
    expect((await page.request.put('/api/zodiac-configs/'+year,{data:{yearZodiac:'虎'}})).status()).toBe(405)
    expect(errors).toEqual([])
  }finally{await save(page.request,before.yearZodiac)}
})
test('mobile layout keeps drafts on a stale save, refreshes explicitly and confirms leaving',async({page})=>{
  await page.setViewportSize({width:390,height:844});await login(page);const before=await current(page.request)
  try{
    await choose(page,'猪');await save(page.request,'牛');await page.getByRole('button',{name:'保存当前配置',exact:true}).click()
    await expect(page.getByRole('alert')).toContainText('需要核对');await expect(page.getByRole('button',{name:'保存当前配置',exact:true})).toBeDisabled()
    await page.getByRole('alert').getByRole('button',{name:'重新读取配置'}).click();await expect(page.locator('.year-choice-grid button[aria-pressed="true"]')).toContainText('猪年')
    await expect(page.locator('.zodiac-notice')).toContainText('不同');await expect(page.getByRole('button',{name:'保存当前配置',exact:true})).toBeEnabled()
    await page.screenshot({path:path.resolve('../docs/verification/local-admin-zodiac-mobile.png'),fullPage:true})
    expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBeTruthy()
    const cancel=page.waitForEvent('dialog').then(d=>d.dismiss());await page.getByRole('button',{name:'数据总览',exact:true}).click();await cancel;await expect(page.locator('.admin-zodiac')).toBeVisible()
    const leave=page.waitForEvent('dialog').then(d=>d.accept());await page.getByRole('button',{name:'数据总览',exact:true}).click();await leave;await expect(page.locator('.admin-zodiac')).toHaveCount(0)
  }finally{await save(page.request,before.yearZodiac)}
})
test('lost successful save does not submit twice and is resolved by authoritative read',async({page})=>{
  await login(page);const before=await current(page.request);let writes=0
  try{
    await choose(page,'蛇');await page.route('**'+endpoint,async route=>{if(route.request().method()!=='PUT')return route.continue();writes++;await route.fetch();await route.abort('failed')})
    await page.getByRole('button',{name:'保存当前配置',exact:true}).click();await expect(page.getByRole('alert')).toContainText('需要核对')
    await expect(page.getByRole('button',{name:'保存当前配置',exact:true})).toBeDisabled();expect(writes).toBe(1)
    await page.getByRole('alert').getByRole('button',{name:'重新读取配置'}).click();await expect(page.locator('.zodiac-notice')).toContainText('已从服务器核对')
    await expect(page.getByRole('button',{name:'保存当前配置',exact:true})).toBeDisabled();expect(writes).toBe(1);expect((await current(page.request)).yearZodiac).toBe('蛇')
  }finally{await save(page.request,before.yearZodiac)}
})
test('invalid response cannot enable saving and delayed reads cannot restore a departed page',async({page})=>{
  await data(await page.request.post('/api/admin/auth/login',{data:{username:'admin@example.test',password:'ChangeAdmin_12345'}}))
  await page.route('**'+endpoint,route=>route.fulfill({json:{code:0,data:{year,yearZodiac:'马',persisted:true,revision:1,groups:[]}}}))
  await page.goto(admin);await page.getByRole('button',{name:'生肖配置',exact:true}).click();await expect(page.getByRole('alert')).toContainText('不完整');await expect(page.getByRole('button',{name:'保存当前配置'})).toBeDisabled()
  await page.unroute('**'+endpoint);let release
  await page.route('**'+endpoint,async route=>{const response=await route.fetch();await new Promise(resolve=>release=resolve);await route.fulfill({response}).catch(()=>{})})
  await page.getByRole('alert').getByRole('button',{name:'重新读取配置'}).click();await expect.poll(()=>typeof release).toBe('function')
  await page.getByRole('button',{name:'数据总览',exact:true}).click();release();await expect(page.locator('.admin-zodiac')).toHaveCount(0);await expect(page.locator('.admin-header h1')).toHaveText('数据总览')
})

test('manual zodiac bets reject an old configuration and keep recorded odds after a later change',async({page})=>{
  await login(page);const before=await current(page.request)
  await data(await page.request.post('/api/auth/access',{data:{accessCode:'local-demo-gate'}}));await data(await page.request.post('/api/auth/login',{data:{username:'demo@example.test',password:'ChangeMe_12345'}}))
  try{
    const old=await data(await page.request.get('/api/current-issue'))
    const chosen=before.yearZodiac==='龙'?'虎':'龙';await save(page.request,chosen)
    const requestId=crypto.randomUUID(),payload={requestId,lotteryCode:'MACAU',issueNumber:old.current,playCode:'PING_TE_XIAO',items:[{number:chosen,amount:'10'}],zodiacRevision:old.zodiacConfig.revision}
    const rejected=await page.request.post('/api/bets/manual',{data:payload});expect(rejected.status()).toBe(409);expect((await rejected.json()).code).toBe('ZODIAC_CHANGED')
    const refreshed=await data(await page.request.get('/api/current-issue'));payload.zodiacRevision=refreshed.zodiacConfig.revision
    const receipt=await data(await page.request.post('/api/bets/manual',{data:payload}));expect(receipt.order.configSnapshot.zodiacConfig.yearZodiac).toBe(chosen)
    const items=await data(await page.request.get('/api/bets/tema/'+receipt.id+'/items'));expect(items[0].odds).toBe(receipt.order.configSnapshot.oddsB??receipt.order.configSnapshot.oddsA)
    await save(page.request,chosen==='龙'?'蛇':'牛')
    expect(await data(await page.request.get('/api/bets/tema/'+receipt.id+'/items'))).toEqual(items)
    expect((await data(await page.request.post('/api/bets/manual',{data:payload}))).id).toBe(receipt.id)
  }finally{await save(page.request,before.yearZodiac)}
})
