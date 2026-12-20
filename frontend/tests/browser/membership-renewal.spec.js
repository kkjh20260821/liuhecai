import {test,expect} from '@playwright/test'
import path from 'node:path'
const wrap=data=>({code:0,data})
const dialog=page=>page.getByRole('dialog',{name:/^(套餐续费|为邀请代理续费)$/})
const row=(page,id)=>page.locator('[data-account="'+id+'"]')
const card=(page,name)=>dialog(page).getByRole('radio').filter({hasText:name})
async function data(response){expect(response.ok(),await response.text()).toBe(true);return (await response.json()).data}
async function signIn(request,username='demo@example.test',password='ChangeMe_12345'){
  await data(await request.post('/api/auth/access',{data:{accessCode:'local-demo-gate'}}))
  await data(await request.post('/api/auth/login',{data:{username,password}}))
}
async function login(page){await signIn(page.request);await page.goto('/rewards');await expect(row(page,'demo-account')).toBeVisible()}
async function open(page,id='demo-account'){await row(page,id).getByRole('button',{name:'续费',exact:true}).click();await expect(dialog(page)).toBeVisible()}
async function capture(page,name){await page.screenshot({path:path.resolve('../docs/verification/'+name),fullPage:false})}

test('HTTP reference catalog and quotes enforce ownership, downgrade policy and read-only state',async({page,browser})=>{
  expect((await page.request.get('/api/invites/plans')).status()).toBe(401)
  expect((await page.request.get('/api/invites/self/renewal-options')).status()).toBe(401)
  await signIn(page.request)
  const before=await data(await page.request.get('/api/account/membership'))
  const catalog=await data(await page.request.get('/api/invites/catalog'))
  expect(catalog).toMatchObject({catalogMode:'REFERENCE',paymentAvailable:true,paymentMethod:'ACCOUNT_WALLET',externalPayment:false,intentRequired:true});expect(catalog.plans).toHaveLength(7)
  expect(catalog.plans.find(p=>p.planCode==='ENTERPRISE')).toMatchObject({planName:'专业版',price:'1888.00',durationDays:31,rankingLimit:1888})
  const options=await data(await page.request.get('/api/invites/self/renewal-options'))
  expect(options.account.id).toBe('demo-account');expect(options.plans.map(p=>p.planCode)).toEqual(['ENTERPRISE','CUSTOM','LEVEL_6','LEVEL_7'])
  const same=await data(await page.request.get('/api/invites/self/renewal-quote?planCode=ENTERPRISE'))
  expect(same).toMatchObject({accountId:'demo-account',payerId:'demo-account',action:'RENEWAL',planPrice:'1888.00',creditAmount:'0.00',paymentAmount:'1888.00',rewardAmount:'377.60',netCost:'1510.40',canAfford:true,paymentAvailable:true,paymentMethod:'ACCOUNT_WALLET',externalPayment:false,intentRequired:true})
  expect(Date.parse(same.expiresAt)-Date.parse(options.account.expiresAt)).toBe(31*86400000)
  const upgrade=await data(await page.request.get('/api/invites/self/renewal-quote?planCode=CUSTOM'))
  expect(upgrade.action).toBe('UPGRADE');expect(Number(upgrade.creditAmount)).toBeGreaterThan(300)
  expect(Number(upgrade.paymentAmount)).toBeGreaterThan(2500);expect(Number(upgrade.netCost)).toBeLessThan(2500);expect(upgrade.canAfford).toBe(false)
  expect((await page.request.get('/api/invites/self/renewal-quote?planCode=BASIC')).status()).toBe(409)
  expect((await page.request.get('/api/invites/self/renewal-quote?planCode[]=CUSTOM')).status()).toBe(422)
  for(const id of ['renewal-grandchild','renewal-deleted','missing-account'])expect((await page.request.get('/api/invites/'+id+'/renewal-options')).status()).toBe(404)
  const child=await data(await page.request.get('/api/invites/renewal-child/renewal-quote?planCode=BASIC'))
  expect(child).toMatchObject({accountId:'renewal-child',payerId:'demo-account',rewardRate:'15.00',paymentAmount:'399.00',rewardAmount:'59.85',netCost:'339.15'})
  expect(JSON.stringify(child)).not.toMatch(/password|session|rawText/i)
  const after=await data(await page.request.get('/api/account/membership'))
  expect(after).toEqual(before)
  const context=await browser.newContext({baseURL:'http://127.0.0.1:5174'})
  try{
    await signIn(context.request,'renewal-child@example.test','RenewalTest_123')
    expect((await context.request.get('/api/invites/demo-account/renewal-options')).status()).toBe(404)
    expect((await context.request.get('/api/invites/renewal-unknown/renewal-quote?planCode=BASIC')).status()).toBe(404)
    expect((await data(await context.request.get('/api/invites/self/renewal-options'))).account.id).toBe('renewal-child')
  }finally{await context.close()}
})

test('desktop same-plan and upgrade cards show quotes and the wallet purchase entry point',async({page})=>{
  const errors=[],purchases=[];page.on('pageerror',error=>errors.push(error.message));page.on('request',req=>{if(req.method()==='POST'&&/\/renew$/.test(req.url()))purchases.push(req.url())})
  await login(page)
  await open(page);await expect(dialog(page).getByRole('radio')).toHaveCount(4)
  await expect(dialog(page)).toContainText('请选择套餐');await expect(dialog(page).getByRole('radio',{checked:true})).toHaveCount(0)
  await card(page,'专业版').click();await expect(dialog(page)).toContainText('¥1510.40');await expect(dialog(page)).toContainText('本人续费');await expect(dialog(page).getByText('消费返利（20.00%）',{exact:true})).toBeVisible();await expect(dialog(page).locator('.membership-net-cost')).toContainText('实际成本')
  await expect(dialog(page).getByRole('button',{name:'锁定价格并继续',exact:true})).toBeEnabled()
  await capture(page,'local-renewal-same-plan-desktop.png')
  await card(page,'企业版').click();await expect(dialog(page)).toContainText('升级补差价');await expect(dialog(page)).toContainText('旧套餐剩余价值抵扣');await expect(dialog(page)).toContainText('钱包余额不足')
  await capture(page,'local-renewal-upgrade-desktop.png')
  await dialog(page).locator('[data-quote-field="netCost"]').scrollIntoViewIfNeeded()
  await capture(page,'local-renewal-upgrade-summary.png')
  await dialog(page).getByRole('button',{name:'关闭续费窗口',exact:true}).click();await expect(dialog(page)).toHaveCount(0)
  await expect(row(page,'demo-account').getByRole('button',{name:'续费',exact:true})).toBeFocused()
  expect(errors).toEqual([]);expect(purchases).toEqual([])
})

test('mobile downline quote uses the parent wallet, preserves footer and scrolls inside the dialog',async({page})=>{
  await login(page);await page.setViewportSize({width:390,height:844});await open(page,'renewal-child')
  await expect(dialog(page)).toHaveAccessibleName('为邀请代理续费');await expect(dialog(page).getByRole('radio')).toHaveCount(6)
  await card(page,'基础版').click();await expect(dialog(page)).toContainText('¥339.15');await expect(dialog(page)).toContainText('15.00%');await expect(dialog(page).getByText('差额返佣（15.00%）',{exact:true})).toBeVisible();await expect(dialog(page).locator('.membership-net-cost')).toContainText('返利后净成本');await expect(dialog(page)).toContainText('renewal-child@example.test')
  expect(await page.locator('html').evaluate(el=>el.scrollWidth<=window.innerWidth)).toBe(true)
  const footer=dialog(page).locator('footer');const box=await footer.boundingBox();expect(box.y+box.height).toBeLessThanOrEqual(845)
  await capture(page,'local-renewal-mobile-top.png')
  await dialog(page).getByText('费用结算',{exact:true}).scrollIntoViewIfNeeded()
  await capture(page,'local-renewal-mobile-quote.png')
  await page.keyboard.press('Escape');await expect(dialog(page)).toHaveCount(0);await expect(row(page,'renewal-child').getByRole('button',{name:'续费',exact:true})).toBeFocused()
})

test('catalog failures and malformed quote totals stay explicit and can retry without stale amounts',async({page})=>{
  await login(page)
  const options=await data(await page.request.get('/api/invites/self/renewal-options'))
  const quote=await data(await page.request.get('/api/invites/self/renewal-quote?planCode=ENTERPRISE'))
  let optionsGood=false,quoteGood=false
  await page.route('**/api/invites/self/renewal-options',route=>optionsGood?route.fulfill({json:wrap(options)}):route.fulfill({status:503,json:{code:'TEST',message:'套餐目录暂不可用'}}))
  await page.route('**/api/invites/self/renewal-quote?planCode=ENTERPRISE',route=>route.fulfill({json:wrap(quoteGood?quote:{...quote,netCost:'0.00'})}))
  await open(page);await expect(dialog(page).getByRole('alert')).toContainText('套餐目录暂不可用');await expect(dialog(page).getByRole('radio')).toHaveCount(0)
  optionsGood=true;await dialog(page).getByRole('button',{name:'重新读取套餐',exact:true}).click();await expect(dialog(page).getByRole('radio')).toHaveCount(4)
  await card(page,'专业版').click();await expect(dialog(page).getByRole('alert')).toBeVisible();await expect(dialog(page)).not.toContainText('¥1510.40')
  await capture(page,'local-renewal-invalid-quote.png')
  quoteGood=true;await dialog(page).getByRole('button',{name:/重试/}).click();await expect(dialog(page)).toContainText('¥1510.40');await expect(dialog(page).getByRole('alert')).toHaveCount(0)
})

test('late quote cannot replace another plan, reopen a closed dialog or survive identity switching',async({page})=>{
  await login(page);const quote=await data(await page.request.get('/api/invites/self/renewal-quote?planCode=ENTERPRISE'))
  let release,started=false
  await page.route('**/api/invites/self/renewal-quote?planCode=ENTERPRISE',async route=>{started=true;await new Promise(resolve=>release=resolve);await route.fulfill({json:wrap(quote)}).catch(()=>{})})
  await open(page);await card(page,'专业版').click();await expect.poll(()=>started).toBe(true)
  await card(page,'企业版').click();await expect(dialog(page)).toContainText('升级补差价');release()
  await expect(card(page,'企业版')).toHaveAttribute('aria-checked','true');await expect(dialog(page)).not.toContainText('¥1510.40')
  await page.keyboard.press('Escape');await expect(dialog(page)).toHaveCount(0)
  await open(page);await signIn(page.request,'renewal-child@example.test','RenewalTest_123');const me=await data(await page.request.get('/api/auth/me'))
  await page.evaluate(async account=>{const state=await import('/src/state/account.js');state.setAccount(account)},me)
  await expect(dialog(page)).toHaveCount(0);await expect(row(page,'renewal-grandchild')).toBeVisible()
  await open(page,'renewal-child');await expect(dialog(page)).toContainText('renewal-child@example.test');await expect(dialog(page)).not.toContainText('demo@example.test')
})

test('quote timeout retries and unknown paid membership never fabricates an upgrade estimate',async({page})=>{
  await login(page);await page.clock.install();let release,started=false
  await page.route('**/api/invites/self/renewal-quote?planCode=ENTERPRISE',async route=>{started=true;await new Promise(resolve=>release=resolve);await route.abort().catch(()=>{})})
  await open(page);await card(page,'专业版').click();await expect.poll(()=>started).toBe(true)
  await page.clock.fastForward(15001);await expect(dialog(page).getByRole('alert')).toContainText('超时')
  release();await page.unroute('**/api/invites/self/renewal-quote?planCode=ENTERPRISE');await dialog(page).getByRole('button',{name:/重试/}).click();await expect(dialog(page)).toContainText('¥1510.40')
  // Successful retry removes its focused button. Escape must still close the modal from body focus.
  await page.keyboard.press('Escape');await expect(dialog(page)).toHaveCount(0)
  await open(page,'renewal-unknown');await expect(dialog(page).getByRole('radio')).toHaveCount(0);await expect(dialog(page)).toContainText('套餐');await expect(dialog(page).getByRole('button',{name:'请选择套餐',exact:true})).toBeDisabled()
})

test('wallet purchase survives a lost commit response and replays one receipt without a second debit',async({page})=>{
  const errors=[]
  page.on('pageerror',error=>errors.push(error.message))
  await login(page)
  const beforeWallet=await data(await page.request.get('/api/invites/rewards-ledger'))
  const beforeMembership=await data(await page.request.get('/api/account/membership'))
  const beforeBalance=Number(beforeWallet.walletAmount)
  await open(page)
  await card(page,'专业版').click()
  await expect(dialog(page)).toContainText('¥1510.40')
  await dialog(page).getByRole('button',{name:'锁定价格并继续',exact:true}).click()
  await expect(dialog(page).getByText(/锁价剩余/)).toBeVisible()

  // Closing after the lock preserves the original quote/request in this account-scoped tab session.
  await dialog(page).getByRole('button',{name:'关闭续费窗口',exact:true}).click()
  await open(page)
  await expect(dialog(page).getByRole('button',{name:/确认购买/})).toBeEnabled()

  const commitBodies=[]
  await page.route('**/api/invites/self/renew',async route=>{
    commitBodies.push(route.request().postDataJSON())
    if(commitBodies.length===1){
      // Let the server commit, then drop the HTTP response to model an unknown client result.
      await route.fetch()
      await route.fulfill({status:503,contentType:'application/json',body:JSON.stringify({code:'NETWORK_UNKNOWN',message:'购买请求已发出，结果待确认'})})
      return
    }
    await route.continue()
  })
  await dialog(page).getByRole('button',{name:/确认购买/}).click()
  await expect(dialog(page).getByRole('button',{name:'使用原请求重试购买结果'})).toBeVisible()
  await dialog(page).getByRole('button',{name:'使用原请求重试购买结果'}).click()
  await expect(dialog(page).getByRole('heading',{name:'购买成功'})).toBeVisible()
  expect(commitBodies).toHaveLength(2)
  expect(commitBodies[1]).toEqual(commitBodies[0])

  const afterWallet=await data(await page.request.get('/api/invites/rewards-ledger'))
  const afterMembership=await data(await page.request.get('/api/account/membership'))
  const payments=await data(await page.request.get('/api/account/payments'))
  expect(Number(afterWallet.walletAmount)).toBe(beforeBalance-1888+377.60)
  expect(afterMembership.planName).toBe('专业版')
  expect(payments.filter(order=>order.origin==='LOCAL_WALLET_PURCHASE')).toHaveLength(1)
  expect(errors).toEqual([])
})
