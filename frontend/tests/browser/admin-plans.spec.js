import {test,expect} from '@playwright/test'
import path from 'node:path'
import { adminPaths } from './adminEntryPaths'
const { admin: ADMIN_ENTRY, ledger: LEDGER_ENTRY } = adminPaths()

const adminPath=ADMIN_ENTRY,shots=path.resolve('../docs/verification')
const planFields=['planName','price','durationDays','active','sortOrder','rankingLimit','permissions']
const card=(page,code)=>page.locator(`[data-plan-code="${code}"]`)
async function data(response){expect(response.ok(),await response.text()).toBeTruthy();const result=await response.json();expect([0,'0']).toContain(result.code);return result.data}
async function adminLogin(request){await data(await request.post('/api/admin/auth/login',{data:{username:'admin@example.test',password:'ChangeAdmin_12345'}}))}
async function business(request){await data(await request.post('/api/auth/access',{data:{accessCode:'local-demo-gate'}}));await data(await request.post('/api/auth/login',{data:{username:'demo@example.test',password:'ChangeMe_12345'}}))}
async function listing(request){return data(await request.get('/api/admin/plans'))}
async function current(request,code){return (await listing(request)).find(p=>p.planCode===code)}
function payload(plan,changes={}){return {...Object.fromEntries(planFields.map(k=>[k,plan[k]])),revision:plan.revision,catalogVersion:plan.catalogVersion,requestId:crypto.randomUUID(),...changes}}
async function save(request,code,changes={},baseline){const p=baseline||await current(request,code),body=payload(p,changes);return request.put('/api/admin/plans/'+code,{data:body,headers:{'Idempotency-Key':body.requestId}})}
async function restore(request,plan){await data(await save(request,plan.planCode,Object.fromEntries(planFields.map(k=>[k,plan[k]]))))}
async function openAdmin(page){await adminLogin(page.request);await page.goto(adminPath);await page.getByRole('button',{name:'套餐管理',exact:true}).click();await expect(card(page,'BASIC')).toBeVisible()}

test('catalog changes feed options and quotes while inactive current plans and identity history remain intact',async({page})=>{
  expect((await page.request.get('/api/admin/plans')).status()).toBe(401)
  await adminLogin(page.request);await business(page.request)
  const before=await current(page.request,'ENTERPRISE'),identity=await data(await page.request.get('/api/auth/me'))
  try{
    const saved=await data(await save(page.request,'ENTERPRISE',{planName:'配置报价专业版',price:'1999.99',durationDays:45,rankingLimit:2345}))
    expect(saved.revision).toBe(before.revision+1);expect(saved.catalogVersion).not.toBe(before.catalogVersion)
    const catalog=await data(await page.request.get('/api/invites/catalog')),sourcePlans=await data(await page.request.get('/api/invites/plans')),options=await data(await page.request.get('/api/invites/self/renewal-options'))
    expect(sourcePlans).toHaveLength(7)
    expect(catalog).toMatchObject({catalogMode:'LOCAL_CONFIGURED',catalogVersion:saved.catalogVersion,paymentAvailable:true,paymentMethod:'ACCOUNT_WALLET',intentRequired:true,externalPayment:false})
    expect(Date.parse(catalog.updatedAt)).not.toBeNaN()
    expect(options.plans.find(p=>p.planCode==='ENTERPRISE')).toMatchObject({price:'1999.99',durationDays:45,rankingLimit:2345,planName:'配置报价专业版'})
    const quote=await data(await page.request.get('/api/invites/self/renewal-quote?planCode=ENTERPRISE'))
    expect(quote).toMatchObject({catalogVersion:saved.catalogVersion,planPrice:'1999.99',paymentAmount:'1999.99',paymentAvailable:true,paymentMethod:'ACCOUNT_WALLET',intentRequired:true,externalPayment:false})
    expect(Date.parse(quote.expiresAt)-Date.parse(options.account.expiresAt)).toBe(45*86400000)
    await data(await save(page.request,'ENTERPRISE',{active:false}))
    const inactive=await data(await page.request.get('/api/invites/self/renewal-options'))
    expect(inactive.account.planCode).toBe('ENTERPRISE');expect(inactive.unavailableReason).toBeNull();expect(inactive.plans.some(p=>p.planCode==='ENTERPRISE')).toBeFalsy()
    expect((await page.request.get('/api/invites/self/renewal-quote?planCode=ENTERPRISE')).status()).toBe(404)
    const after=await data(await page.request.get('/api/auth/me'));expect(after).toEqual(identity)
  }finally{await restore(page.request,before)}
})

test('new zero-price plan cannot overwrite existing codes, replay twice or gain administrative permissions',async({page})=>{
  await adminLogin(page.request);await business(page.request)
  const basic=await current(page.request,'BASIC'),body=payload(basic,{revision:0,planName:'浏览器零价格',price:'0.00',permissions:['IMAGE_BET','FREQUENCY_RANK','ADMIN_REPLENISHMENT'],sortOrder:500})
  const write=()=>page.request.put('/api/admin/plans/BROWSER_ZERO',{data:body,headers:{'Idempotency-Key':body.requestId}})
  const first=await data(await write()),second=await data(await write())
  expect(second).toMatchObject({revision:first.revision,catalogVersion:first.catalogVersion,replayed:true})
  const quote=await data(await page.request.get('/api/invites/renewal-child/renewal-quote?planCode=BROWSER_ZERO'))
  expect(quote).toMatchObject({planPrice:'0.00',paymentAmount:'0.00',netCost:'0.00',canAfford:true,paymentAvailable:true,paymentMethod:'ACCOUNT_WALLET',intentRequired:true,externalPayment:false})
  expect((await page.request.put('/api/admin/plans/BROWSER_ZERO',{data:{...body,planName:'不同内容'}})).status()).toBe(409)
  const fresh=await current(page.request,'BROWSER_ZERO')
  expect((await save(page.request,'BROWSER_ZERO',{revision:0},fresh)).status()).toBe(409)
  expect((await save(page.request,'BROWSER_ZERO',{permissions:[...fresh.permissions,'ADMIN_PLANS']},fresh)).status()).toBe(422)
  await data(await save(page.request,'BROWSER_ZERO',{active:false}))
})

test('ordinary plan administrators edit normal plans but cannot change TRIAL or cross authentication boundaries',async({page,browser})=>{
  await page.context().addCookies([{name:'dfh_admin',value:'ap-plans-admin',url:'http://127.0.0.1:5174'}])
  const identity=await data(await page.request.get('/api/admin/auth/me'));expect(identity.planCapabilities).toEqual({read:true,write:true,trialRankingLimit:false})
  const original=await current(page.request,'BASIC'),trial=await current(page.request,'TRIAL')
  expect(trial.capabilities.write).toBe(false)
  expect((await save(page.request,'TRIAL',{rankingLimit:trial.rankingLimit+1},trial)).status()).toBe(403)
  try{expect((await data(await save(page.request,'BASIC',{planName:'普通管理员配置'}))).planName).toBe('普通管理员配置')}
  finally{await restore(page.request,original)}
  await page.goto(adminPath);await page.getByRole('button',{name:'套餐管理',exact:true}).click()
  await expect(card(page,'BASIC')).toBeVisible();await expect(page.getByRole('button',{name:'会员管理',exact:true})).toHaveCount(0)
  const other=await browser.newContext({baseURL:'http://127.0.0.1:5174'})
  try{
    await other.addCookies([{name:'dfh_admin',value:'ap-other-admin',url:'http://127.0.0.1:5174'}])
    expect((await other.request.get('/api/admin/plans')).status()).toBe(403)
    await other.clearCookies();await business(other.request);expect((await other.request.get('/api/admin/plans')).status()).toBe(401)
    await other.clearCookies();await data(await other.request.post('/api/accounting-access/public/login',{data:{accessCode:'LOCAL-LEDGER-DEMO'}}));expect((await other.request.get('/api/admin/plans')).status()).toBe(401)
  }finally{await other.close()}
})

test('renewal dialog detects stale catalog and refreshes before showing new configured amounts',async({page})=>{
  await adminLogin(page.request);await business(page.request)
  const before=await current(page.request,'ENTERPRISE')
  try{
    await page.goto('/rewards')
    const self=page.locator('[data-account="demo-account"]');await expect(self).toBeVisible();await self.getByRole('button',{name:'续费',exact:true}).click()
    const dialog=page.getByRole('dialog',{name:'套餐续费',exact:true});await expect(dialog.getByRole('radio').filter({hasText:before.planName})).toBeVisible()
    await data(await save(page.request,'ENTERPRISE',{price:'2000.00'}))
    await dialog.getByRole('radio').filter({hasText:before.planName}).click();await expect(dialog.getByRole('alert')).toContainText('套餐目录已更新')
    await expect(dialog.locator('[data-quote-field="planPrice"]')).toHaveCount(0)
    await dialog.getByRole('button',{name:'重新读取套餐',exact:true}).click();await dialog.getByRole('radio').filter({hasText:before.planName}).click()
    await expect(dialog.locator('[data-quote-field="planPrice"]')).toHaveText('¥2000.00');await expect(dialog).toContainText('目录版本')
    await expect(dialog.getByRole('button',{name:'锁定价格并继续',exact:true})).toBeEnabled()
    await expect(dialog).toContainText('下一步只创建锁价意图，尚不扣款')
  }finally{await restore(page.request,before)}
})

test('desktop and mobile cards save normal fields, optional features and a new zero-price plan while preserving another draft',async({page})=>{
  const errors=[];page.on('pageerror',e=>errors.push(e.message));await openAdmin(page)
  const original=await current(page.request,'BASIC'),trial=await current(page.request,'TRIAL'),count=(await listing(page.request)).length
  await page.screenshot({path:path.join(shots,'local-admin-plans-desktop.png'),fullPage:true})
  await expect(card(page,'TRIAL').getByLabel('会员级别名称')).toBeDisabled();await expect(card(page,'TRIAL').getByLabel('有效天数')).toBeDisabled()
  await expect(card(page,'BASIC').getByLabel('套餐编码',{exact:true})).toBeDisabled()
  await expect(card(page,'BASIC').getByRole('button',{name:/图片投注/})).toBeDisabled()
  await card(page,'PROFESSIONAL').getByLabel('会员级别名称').fill('保留另一卡草稿')
  await card(page,'BASIC').getByLabel('会员级别名称').fill('界面修改基础版')
  await card(page,'BASIC').getByLabel('套餐价格').fill('456.78');await card(page,'BASIC').getByLabel('有效天数').fill('35');await card(page,'BASIC').getByLabel('可查看条数').fill('456')
  await card(page,'BASIC').getByRole('button',{name:'快捷解析',exact:true}).click()
  await card(page,'BASIC').getByRole('button',{name:'保存套餐',exact:true}).click()
  await expect(card(page,'BASIC')).toContainText('已保存');await expect(card(page,'PROFESSIONAL').getByLabel('会员级别名称')).toHaveValue('保留另一卡草稿')
  const saved=await current(page.request,'BASIC');expect(saved).toMatchObject({planName:'界面修改基础版',price:'456.78',durationDays:35,rankingLimit:456});expect(saved.permissions.includes('AUTO_PROCESS')).toBe(!original.permissions.includes('AUTO_PROCESS'))
  await card(page,'PROFESSIONAL').getByRole('button',{name:'核对后使用新版本'}).click()
  await page.getByRole('button',{name:'＋ 新增会员级别',exact:true}).click()
  const draft=page.locator('[data-plan-key^="new-"]').last();await draft.getByLabel('套餐编码',{exact:true}).fill('ui_zero');await draft.getByLabel('会员级别名称').fill('界面零价格')
  await draft.getByRole('button',{name:'保存套餐',exact:true}).click();await expect(card(page,'UI_ZERO')).toContainText('已保存')
  expect((await listing(page.request)).length).toBe(count+1);expect((await current(page.request,'UI_ZERO')).price).toBe('0.00')
  await card(page,'TRIAL').getByLabel('可查看条数').fill(String(trial.rankingLimit+1));await card(page,'TRIAL').getByRole('button',{name:'保存试用条数'}).click();await expect(card(page,'TRIAL')).toContainText('已保存')
  expect((await current(page.request,'TRIAL')).rankingLimit).toBe(trial.rankingLimit+1)
  await page.setViewportSize({width:390,height:844});await page.evaluate(()=>scrollTo(0,0));await page.screenshot({path:path.join(shots,'local-admin-plans-mobile.png'),fullPage:true})
  expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBeTruthy();expect(errors).toEqual([])
  await restore(page.request,original);await restore(page.request,trial)
})

test('conflicting edits and explicit refresh retain drafts; leaving can cancel without losing changes',async({page})=>{
  await openAdmin(page);const original=await current(page.request,'BASIC')
  await card(page,'BASIC').getByLabel('会员级别名称').fill('冲突后保留草稿')
  await data(await save(page.request,'BASIC',{planName:'另一管理员已修改'}))
  await card(page,'BASIC').getByRole('button',{name:'保存套餐'}).click();await expect(card(page,'BASIC').getByRole('alert')).toContainText('变化')
  await card(page,'BASIC').getByRole('button',{name:'刷新目录并保留草稿'}).click();await expect(card(page,'BASIC')).toContainText('另一管理员已修改');await expect(card(page,'BASIC').getByLabel('会员级别名称')).toHaveValue('冲突后保留草稿')
  await card(page,'BASIC').getByRole('button',{name:'核对后使用新版本'}).click();await card(page,'BASIC').getByRole('button',{name:'保存套餐'}).click();await expect(card(page,'BASIC')).toContainText('已保存')
  await card(page,'BASIC').getByLabel('套餐价格').fill('123.00')
  const cancel=page.waitForEvent('dialog').then(d=>d.dismiss());await page.getByRole('button',{name:'意见反馈',exact:true}).click();await cancel;await expect(card(page,'BASIC').getByLabel('套餐价格')).toHaveValue('123.00')
  await page.locator('.admin-header').getByRole('button',{name:'刷新',exact:true}).click();await expect(card(page,'BASIC').getByLabel('套餐价格')).toHaveValue('123.00')
  const leave=page.waitForEvent('dialog').then(d=>d.accept());await page.getByRole('button',{name:'意见反馈',exact:true}).click();await leave;await expect(card(page,'BASIC')).toHaveCount(0)
  await page.getByRole('button',{name:'套餐管理',exact:true}).click();await expect(card(page,'BASIC').getByLabel('套餐价格')).toHaveValue(original.price)
  await restore(page.request,original)
})

test('lost committed response freezes the exact attempt, blocks navigation, and retries once with the original key',async({page})=>{
  await openAdmin(page);const original=await current(page.request,'BASIC');await page.clock.install()
  let release,committed=false;const writes=[]
  await page.route('**/api/admin/plans/BASIC',async route=>{
    const req=route.request();if(req.method()!=='PUT')return route.continue()
    writes.push({body:req.postData(),key:req.headers()['idempotency-key']});const response=await route.fetch()
    if(writes.length===1){committed=true;await new Promise(resolve=>release=resolve)}
    await route.fulfill({response}).catch(()=>{})
  })
  await card(page,'BASIC').getByLabel('会员级别名称').fill('丢响应原请求')
  await card(page,'BASIC').getByRole('button',{name:'保存套餐'}).click();await expect.poll(()=>committed).toBeTruthy()
  await page.clock.fastForward(15001);await expect(card(page,'BASIC').getByRole('alert')).toContainText('尚未确认')
  await expect(card(page,'BASIC').getByLabel('会员级别名称')).toBeDisabled();await expect(page.getByRole('button',{name:'意见反馈',exact:true})).toBeDisabled();await expect(page.getByRole('button',{name:'退出',exact:true})).toBeDisabled()
  release();await card(page,'BASIC').getByRole('button',{name:'重试本次保存'}).click();await expect(card(page,'BASIC')).toContainText('已保存')
  expect(writes).toHaveLength(2);expect(writes[0]).toEqual(writes[1]);expect((await current(page.request,'BASIC')).revision).toBe(original.revision+1)
  await expect(page.getByRole('button',{name:'意见反馈',exact:true})).toBeEnabled()
  await page.unroute('**/api/admin/plans/BASIC');await restore(page.request,original)
})

test('identity switch clears drafts and a late directory read cannot restore a departed page',async({page})=>{
  await openAdmin(page);await card(page,'BASIC').getByLabel('会员级别名称').fill('旧身份草稿')
  await page.context().addCookies([{name:'dfh_admin',value:'ap-plans-admin',url:'http://127.0.0.1:5174'}])
  await page.locator('.admin-header').getByRole('button',{name:'刷新',exact:true}).click();await expect(page.getByRole('alert')).toContainText('管理员账号已变更');await expect(page.locator('[data-plan-code]')).toHaveCount(0)
  await page.getByRole('button',{name:'刷新重试'}).click();await expect(card(page,'BASIC')).toBeVisible();await expect(card(page,'TRIAL').getByLabel('可查看条数')).toBeDisabled()
  let release,started=false
  await page.route('**/api/admin/plans',async route=>{const response=await route.fetch();started=true;await new Promise(resolve=>release=resolve);await route.fulfill({response}).catch(()=>{})},{times:1})
  await page.locator('.admin-header').getByRole('button',{name:'刷新',exact:true}).click();await expect.poll(()=>started).toBeTruthy()
  await page.getByRole('button',{name:'意见反馈',exact:true}).click();release();await expect(page.locator('[data-plan-code]')).toHaveCount(0)
  await page.getByRole('button',{name:'套餐管理',exact:true}).click();await expect(card(page,'BASIC')).toBeVisible();await expect(card(page,'BASIC').getByLabel('会员级别名称')).not.toHaveValue('旧身份草稿')
  await page.context().clearCookies();await page.locator('.admin-header').getByRole('button',{name:'刷新',exact:true}).click();await expect(page).toHaveURL(/\/login\?expired=1$/)
})
