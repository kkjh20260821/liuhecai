import { test, expect } from '@playwright/test'
import path from 'node:path'
import { adminPaths } from './adminEntryPaths'
const { admin: ADMIN_ENTRY, ledger: LEDGER_ENTRY } = adminPaths()

const captured=new WeakMap()
test.beforeEach(({page})=>{const errors=[];captured.set(page,errors);page.on('pageerror',e=>errors.push(e.message))})
test.afterEach(({page})=>expect(captured.get(page)).toEqual([]))
async function data(response){expect(response.ok(),await response.text()).toBe(true);return (await response.json()).data}
async function signIn(request,kind='paid'){
  await data(await request.post('/api/auth/access',{data:{accessCode:'local-demo-gate'}}))
  return data(await request.post('/api/auth/login',{data:{username:'access-'+kind+'@example.test',password:'AccessTest_123'}}))
}
async function visit(page,kind='paid',url='/rewards?tab=rewards'){await signIn(page.request,kind);await page.goto(url);await expect(page.getByRole('heading',{name:'奖励钱包',exact:true})).toBeVisible()}
async function screenshot(page,name){await page.screenshot({path:path.resolve('../docs/verification/'+name),fullPage:false})}
const expiry={code:'MEMBERSHIP_EXPIRED',message:'权益已到期',data:null}
async function triggerExpiry(page){await page.evaluate(async()=>{const {api}=await import('/src/api.js');await api.get('/api/current-issue?testExpiry=1').catch(()=>{})})}

test('expired trial can log in; every business deep link returns to the wallet and preserves mobile mode',async({page})=>{
  await page.goto('/sales?mobile=1')
  await page.getByLabel('入口验证内容',{exact:true}).fill('local-demo-gate');await page.getByRole('button',{name:'下一步',exact:true}).click()
  await page.getByLabel('账号',{exact:true}).fill('access-trial@example.test');await page.getByLabel('密码',{exact:true}).fill('AccessTest_123');await page.getByRole('button',{name:'登录',exact:true}).click()
  await expect(page).toHaveURL('/rewards?tab=rewards&mobile=1')
  expect((await data(await page.request.get('/api/auth/me'))).trialExpired).toBe(true)
  const paths=['/','/sales','/sales/add','/sales/manager-replenishment/edit','/bet-details','/issues','/download','/subscription','/devices','/tutorials','/trial-expired','/wechat-auto-prototype','/rewards?tab=rebates','/unknown']
  for(const entry of paths)await test.step(entry,async()=>{await page.goto(entry+(entry.includes('?')?'&':'?')+'mobile=1');await expect(page).toHaveURL('/rewards?tab=rewards&mobile=1')})
  await page.goto('/banks/add?mobile=1');await expect(page).toHaveURL('/rewards?mobile=1')
  await page.goto('/feedback?mobile=1');await expect(page).toHaveURL('/feedback?mobile=1');await expect(page.getByRole('navigation',{name:'到期账号导航'})).toBeVisible()
  await page.goto('/rewards/?mobile=1');await expect(page.getByRole('button',{name:'续费',exact:true}).first()).toBeVisible()
  const before=await data(await page.request.get('/api/salespersons'))
  expect((await page.request.post('/api/salespersons',{data:{name:'不应写入',shareRate:0,configs:[]}})).status()).toBe(403)
  expect(await data(await page.request.get('/api/salespersons'))).toEqual(before)
  expect((await page.request.post('/api/invites/account-drafts',{data:{}})).status()).toBe(403)
  await page.goto(`${ADMIN_ENTRY}/login`);await expect(page.getByRole('button',{name:'进入系统'})).toBeVisible()
})

test('expired paid wallet shows balance, own quote and mobile layout without registration or delegated renewal',async({page})=>{
  const posts=[],issueReads=[];page.on('request',r=>{if(r.method()==='POST')posts.push(r.url());if(r.url().includes('/api/current-issue'))issueReads.push(r.url())})
  await visit(page)
  await expect(page.locator('.expired-wallet-summary')).toContainText('¥1,234.56')
  await expect(page.getByRole('button',{name:'返利管理',exact:true})).toHaveCount(0)
  await expect(page.getByRole('navigation',{name:'主导航'})).toHaveCount(0)
  await screenshot(page,'local-expired-wallet-desktop.png')
  await page.locator('.rewards-tabs').getByRole('button',{name:'续费',exact:true}).click()
  await expect(page.locator('.self-renew-guide')).toContainText('账号已到期')
  await expect(page.locator('input[name="invite_account_subject"]')).toHaveCount(0)
  const own=page.locator('[data-account="access-paid"]'),child=page.locator('[data-account="access-child"]')
  await expect(child).toContainText('账号到期后不可代续');await expect(child.getByRole('button',{name:'续费',exact:true})).toHaveCount(0)
  await own.getByRole('button',{name:'续费',exact:true}).click()
  const dialog=page.getByRole('dialog',{name:'套餐续费',exact:true});await expect(dialog.getByRole('radio')).toHaveCount(6)
  await dialog.getByRole('radio').filter({hasText:'基础版'}).click();await expect(dialog.getByRole('button',{name:/暂未开放付款|本地钱包购买暂不可用|确认购买|锁定价格并继续/})).toBeVisible()
  await page.keyboard.press('Escape');await expect(dialog).toHaveCount(0)
  await screenshot(page,'local-expired-renewal-desktop.png')
  await page.setViewportSize({width:390,height:844});await screenshot(page,'local-expired-renewal-mobile.png')
  expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBe(true)
  await page.locator('.rewards-tabs').getByRole('button',{name:'奖励明细'}).click();await expect(page.locator('.expired-wallet-summary')).toContainText('1,234.56')
  await screenshot(page,'local-expired-wallet-mobile.png')
  expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBe(true)
  expect(posts.filter(url=>/account-drafts|\/renew$|\/subscriptions$/.test(url))).toEqual([]);expect(issueReads).toEqual([])
})

test('wallet refresh rejects missing money, retains the last snapshot and recovers',async({page})=>{
  await visit(page);await expect(page.locator('.expired-wallet-summary')).toContainText('1,234.56')
  await page.route('**/api/invites?page=1',async route=>{const response=await route.fetch();const body=await response.json();delete body.data.summary.walletAmount;await route.fulfill({response,json:body})})
  await page.getByRole('button',{name:'刷新缓存',exact:true}).click()
  await expect(page.getByRole('alert')).toContainText('钱包余额信息不完整')
  await expect(page.locator('.expired-wallet-summary')).toContainText('1,234.56');await expect(page.locator('.expired-wallet-summary')).toContainText('上次成功')
  await page.unroute('**/api/invites?page=1');await page.getByRole('alert').getByRole('button',{name:'重试',exact:true}).click();await expect(page.getByRole('alert')).toHaveCount(0)
})

test('expired account retains feedback; failed logout keeps the session until retry succeeds',async({page})=>{
  await visit(page)
  const ticket=await data(await page.request.post('/api/feedback',{data:{requestId:crypto.randomUUID(),title:'到期仍可反馈',body:'隔离测试反馈内容',category:'OTHER'}}))
  await page.getByRole('link',{name:'意见反馈',exact:true}).click();await expect(page).toHaveURL('/feedback');await expect(page.getByText('到期仍可反馈',{exact:true}).first()).toBeVisible()
  expect((await page.request.get('/api/feedback/'+ticket.thread.id)).status()).toBe(200)
  await page.route('**/api/auth/logout',route=>route.fulfill({status:503,json:{code:'TEMPORARY',message:'退出暂时失败'}}))
  await page.getByRole('button',{name:'退出登录',exact:true}).click();const dialog=page.getByRole('dialog',{name:'确认退出'})
  await dialog.getByRole('button',{name:'退出',exact:true}).click();await expect(dialog.getByRole('alert')).toContainText('退出暂时失败');expect((await page.request.get('/api/auth/me')).status()).toBe(200)
  await page.unroute('**/api/auth/logout');await dialog.getByRole('button',{name:'退出',exact:true}).click();await expect(page).toHaveURL('/login');expect((await page.request.get('/api/auth/me')).status()).toBe(401)
})

test('same session recovers after isolated demo renewal, with retry when identity refresh fails',async({page})=>{
  await visit(page,'recover');const before=(await data(await page.request.get('/api/auth/me'))).id
  const renewed=await data(await page.request.post('/api/account/subscriptions',{data:{planCode:'DEMO_30D'},headers:{'Idempotency-Key':crypto.randomUUID()}}))
  expect(renewed.simulated).toBe(true)
  expect((await data(await page.request.get('/api/auth/me')))).toMatchObject({id:before,trialExpired:false})
  await page.route('**/api/auth/me',r=>r.fulfill({status:503,json:{code:'TEMPORARY',message:'身份读取暂时失败'}}))
  await page.getByRole('button',{name:'刷新缓存'}).click();await expect(page.getByRole('status')).toContainText('身份读取暂时失败');await expect(page.locator('.expired-membership-header')).toBeVisible()
  await page.unroute('**/api/auth/me');await page.getByRole('button',{name:'刷新缓存'}).click()
  await expect(page.getByRole('heading',{name:'邀请奖励',exact:true})).toBeVisible();await expect(page.getByRole('navigation',{name:'主导航'})).toBeVisible()
  await page.getByRole('link',{name:'业务员',exact:true}).click();await expect(page).toHaveURL('/sales')
})

test('valid account skips legacy expiry view and does not misinterpret a child-expired error',async({page})=>{
  await signIn(page.request,'active');await page.goto('/trial-expired?mobile=1');await expect(page).toHaveURL('/?mobile=1')
  await page.route('**/api/current-issue?testExpiry=1',r=>r.fulfill({status:403,json:expiry}))
  const checked=page.waitForResponse(r=>r.url().endsWith('/api/auth/me'));await triggerExpiry(page);await checked
  await expect(page).toHaveURL('/?mobile=1');await expect(page.locator('.expired-membership-header')).toHaveCount(0)
})

test('business expiry response rechecks identity and redirects without an unhandled navigation error',async({page})=>{
  await signIn(page.request,'active');await page.goto('/sales');await expect(page.getByRole('navigation',{name:'主导航'})).toBeVisible()
  await page.route('**/api/auth/me',async r=>{const response=await r.fetch();const body=await response.json();body.data.trialExpired=true;await r.fulfill({response,json:body})})
  await page.route('**/api/current-issue?testExpiry=1',r=>r.fulfill({status:403,json:{...expiry,code:'TRIAL_EXPIRED'}}))
  await triggerExpiry(page);await expect(page).toHaveURL('/rewards?tab=rewards');await expect(page.getByRole('heading',{name:'奖励钱包',exact:true})).toBeVisible()
})

test('a delayed expiry identity check cannot overwrite a subsequent login identity',async({page})=>{
  await signIn(page.request,'active');await page.goto('/sales')
  // Navigation load can finish before the router's initial identity GET. The
  // expiry probe requires an established identity to launch its confirmation.
  await expect(page.locator('.business-header .user-initial')).toContainText('访问验证 active')
  let release,startedResolve;const started=new Promise(resolve=>startedResolve=resolve),hold=new Promise(resolve=>release=resolve)
  await page.route('**/api/auth/me',async r=>{const response=await r.fetch();const body=await response.json();body.data.trialExpired=true;startedResolve();await hold;await r.fulfill({response,json:body})},{times:1})
  await page.route('**/api/current-issue?testExpiry=1',r=>r.fulfill({status:403,json:expiry}))
  await triggerExpiry(page);await started
  // Change the real cookie identity and navigate while the old identity check is held.
  await data(await page.request.post('/api/auth/access',{data:{accessCode:'local-demo-gate'}}));await data(await page.request.post('/api/auth/login',{data:{username:'demo@example.test',password:'ChangeMe_12345'}}))
  await page.getByRole('link',{name:'意见反馈',exact:true}).click();await expect(page).toHaveURL('/feedback');release()
  await expect(page.locator('.business-header .user-initial')).toContainText('演示账号');await expect(page.locator('.expired-membership-header')).toHaveCount(0)
})


test('wallet and reward arrays apply independently when one read is slow or fails',async({page})=>{
  await visit(page);await expect(page.locator('.expired-wallet-summary')).toContainText('1,234.56')
  let phase='hold',failLedger=false;const releases=[]
  await page.route('**/api/invites?page=1',async route=>{
    const response=await route.fetch(),body=await response.json()
    if(phase==='hold'){await new Promise(resolve=>releases.push(resolve));return route.fulfill({status:503,json:{code:'TEST',message:'余额读取失败'}}).catch(()=>{})}
    body.data.summary.walletAmount='42.00';await route.fulfill({response,json:body})
  })
  await page.route('**/api/invites/rewards',route=>failLedger?route.fulfill({status:503,json:{code:'TEST',message:'账本读取失败'}}):route.fulfill({json:{code:'0',data:[{id:701,entryType:'ADMIN_RECHARGE',title:'独立流水',sourceAccount:'admin@example.test',createdAt:'2026-11-27T12:00:00+08:00',amount:1,balanceAfter:1}]}}))
  try{
    await page.evaluate(()=>window.dispatchEvent(new Event('dfh:refresh')))
    await expect(page.locator('.reward-ledger-row')).toContainText('独立流水')
    await expect.poll(()=>releases.length).toBeGreaterThan(0)
    // The ledger has applied while the account-summary transport remains held.
    await expect(page.locator('.expired-wallet-summary')).toContainText('1,234.56')
    phase='ok';releases.forEach(release=>release())
    await expect(page.locator('.wallet-read-error')).toContainText('余额读取失败')
    failLedger=true;await page.evaluate(()=>window.dispatchEvent(new Event('dfh:refresh')))
    await expect(page.locator('.expired-wallet-summary strong')).toHaveText('¥42.00')
    await expect(page.locator('.wallet-read-error')).toHaveCount(0)
    await expect(page.getByRole('alert')).toContainText('账本读取失败')
    await expect(page.locator('.reward-ledger-row')).toContainText('独立流水')
  }finally{releases.forEach(release=>release())}
})
