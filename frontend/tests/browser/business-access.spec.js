import {test,expect} from '@playwright/test'
import path from 'node:path'
import { adminPaths } from './adminEntryPaths'
const { admin: ADMIN_ENTRY, ledger: LEDGER_ENTRY } = adminPaths()

const errors=new WeakMap()
test.beforeEach(({page})=>{const found=[];errors.set(page,found);page.on('pageerror',e=>found.push(e.message))})
test.afterEach(({page})=>expect(errors.get(page)).toEqual([]))
async function data(response){expect(response.ok(),await response.text()).toBe(true);return (await response.json()).data}
async function signIn(request,kind='demo'){
  await data(await request.post('/api/auth/access',{data:{accessCode:'local-demo-gate'}}))
  return data(await request.post('/api/auth/login',{data:{username:kind==='demo'?'demo@example.test':'policy-'+kind+'@example.test',password:kind==='demo'?'ChangeMe_12345':'PolicyTest_123'}}))
}
async function navigate(page,target){return page.evaluate(async target=>{try{return await (await import('/src/router.js')).default.push(target),null}catch(e){return e.message}},target)}
async function capture(page,name){await page.screenshot({path:path.resolve('../docs/verification/'+name),fullPage:false})}
const modules=[['data','/','数据中心'],['sales','/sales','业务员'],['review','/bet-details','统计明细'],['issues','/issues','开奖数据'],['invites','/rewards','邀请奖励'],['account','/subscription','订阅管理'],['download','/download','下载']]

test('seven restricted administrator modules keep their own page and filter desktop/mobile navigation',async({page})=>{
  for(const [kind,target,label] of modules){
    await test.step(kind,async()=>{
      await signIn(page.request,kind);await page.goto('/');await expect(page).toHaveURL(target)
      if(kind==='download'){await expect(page.getByRole('link',{name:'返回业务系统'})).toBeVisible();return}
      const nav=page.getByRole('navigation',{name:'主导航'})
      await expect(nav.getByRole('link')).toHaveText(['data','sales','review','issues'].includes(kind)?[label,'意见反馈']:['意见反馈'])
      await page.getByRole('button',{name:'设置',exact:true}).click()
      const menu=page.getByRole('menu',{name:'账户设置'})
      await expect(menu.getByRole('menuitem',{name:'充值 给直属下级钱包充值',exact:true})).toHaveCount(1)
      await expect(menu.getByRole('menuitem').filter({hasText:'邀请奖励'})).toHaveCount(kind==='invites'?1:0)
      await expect(menu.getByRole('menuitem').filter({hasText:'订阅管理'})).toHaveCount(kind==='account'?1:0)
      await page.keyboard.press('Escape')
    })
  }
  await signIn(page.request,'sales');await page.goto('/sales/add?mobile=1');await expect(page).toHaveURL('/sales/add?mobile=1')
  await capture(page,'local-business-permissions-desktop.png')
  await page.setViewportSize({width:390,height:844});await capture(page,'local-business-permissions-mobile.png')
  expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBe(true)
  await page.goto('/devices?mobile=1');await expect(page).toHaveURL('/sales?mobile=1')
})

test('real HTTP enforces module scopes, shared reads and rejected writes independently of the UI',async({page})=>{
  const paths={data:'/api/data-center/summary',sales:'/api/bets/quick/tasks',review:'/api/bets/tema',issues:'/api/issues',invites:'/api/invites/rebates',account:'/api/account/devices',download:'/api/client-downloads'}
  for(const [kind] of modules){
    await signIn(page.request,kind)
    for(const [owner,endpoint] of Object.entries(paths)){
      const allowed=owner===kind||(owner==='review'&&kind==='sales')
      expect((await page.request.get(endpoint)).status(),kind+' -> '+endpoint).toBe(allowed?200:403)
    }
    expect((await page.request.get('/api/account/membership')).status()).toBe(200)
    expect((await page.request.get('/api/current-issue')).status()).toBe(200)
    expect((await page.request.get('/api/admin/accounts')).status()).toBe(401)
  }
  await signIn(page.request,'review');const before=await data(await page.request.get('/api/salespersons'))
  expect((await page.request.post('/api/salespersons',{data:{name:'越权写入',shareRate:0,configs:[]}})).status()).toBe(403)
  expect((await page.request.post('/api/bets/tema',{data:{items:[]}})).status()).toBe(403)
  expect((await page.request.post('/api/bets/manual',{data:{}})).status()).toBe(403)
  expect((await page.request.post('/api/bets/manual/combination',{data:{}})).status()).toBe(403)
  expect((await page.request.post('/api/bets/quick/tasks',{data:{}})).status()).toBe(403)
  expect((await page.request.post('/api/invites/account-drafts',{data:{}})).status()).toBe(403)
  expect((await page.request.delete('/api/account/devices/unknown')).status()).toBe(403)
  expect((await page.request.get('/api/account/payments')).status()).toBe(403)
  expect(await data(await page.request.get('/api/salespersons'))).toEqual(before)
})

test('shared recharge works without invitation-page access and excludes grandchildren',async({page})=>{
  await signIn(page.request,'sales');await page.goto('/sales')
  expect((await page.request.get('/api/invites/rebates')).status()).toBe(403)
  const recipients=await data(await page.request.get('/api/invites/wallet-recipients'))
  expect(recipients.items).toHaveLength(12);expect(recipients.items.every(r=>r.parentId==='policy-sales')).toBe(true)
  expect(JSON.stringify(recipients)).not.toMatch(/passwordHash|policy-child-13/)
  await page.getByRole('button',{name:'设置',exact:true}).click();await page.getByRole('menuitem',{name:'充值 给直属下级钱包充值',exact:true}).click()
  const dialog=page.getByRole('dialog',{name:'给下级充值',exact:true})
  await expect(dialog.getByLabel('选择直属下级',{exact:true}).locator('option')).toHaveCount(13)
  await dialog.getByLabel('选择直属下级',{exact:true}).selectOption('policy-child-12');await dialog.getByLabel('充值金额',{exact:false}).fill('10')
  await dialog.getByRole('button',{name:'确认演示充值',exact:true}).click();await expect(dialog).toHaveCount(0)
  const membership=await data(await page.request.get('/api/account/membership'));expect(membership.walletAmount).toBe('90.00')
  expect((await page.request.post('/api/invites/policy-child-13/wallet-transfer',{data:{amount:'1'},headers:{'Idempotency-Key':crypto.randomUUID()}})).status()).toBe(404)
})

test('missing feature/role gates apply to boss and super admin; inconsistent module grants never loop',async({page})=>{
  for(const kind of ['staff','boss','super']){
    await signIn(page.request,kind);await page.goto('/bet-details');await expect(page).toHaveURL('/?forbidden=ORDER_REVIEW')
    await page.goto('/issues');await expect(page).toHaveURL(kind==='staff'?'/?forbidden=SUPER_ADMIN,BOSS':'/issues')
  }
  for(const kind of ['none','broken-review','broken-issues']){
    await signIn(page.request,kind);let reads=0;const observer=r=>{if(r.url().endsWith('/api/auth/me'))reads++};page.on('request',observer)
    await page.goto('/');await expect(page).toHaveURL(`${ADMIN_ENTRY}/login`);expect(reads).toBeLessThan(4);page.off('request',observer)
    await page.goto('/feedback');await expect(page).toHaveURL('/feedback')
  }
})

test('503 navigation preserves draft and session, then retries the requested page',async({page})=>{
  await signIn(page.request);await page.goto('/rewards');await page.getByLabel('代理名称',{exact:true}).fill('未提交草稿')
  await page.route('**/api/auth/me',r=>r.fulfill({status:503,json:{code:'TEMPORARY',message:'身份暂不可用'}}))
  await page.getByRole('link',{name:'业务员',exact:true}).click()
  const dialog=page.getByRole('alertdialog',{name:'页面打开失败'})
  await expect(dialog).toBeVisible();await expect(page).toHaveURL('/rewards');await expect(page.getByLabel('代理名称',{exact:true})).toHaveValue('未提交草稿')
  expect((await page.request.get('/api/auth/me')).status()).toBe(200)
  await capture(page,'local-business-navigation-retry.png')
  await page.unroute('**/api/auth/me');await dialog.getByRole('button',{name:'重试打开'}).click();await expect(page).toHaveURL('/sales')
})

test('initial identity read failure can retry without falsely reporting an expired login',async({page})=>{
  await signIn(page.request)
  await page.route('**/api/auth/me',r=>r.fulfill({status:503,json:{code:'TEMPORARY',message:'身份暂不可用'}}))
  await page.goto('/sales');const dialog=page.getByRole('alertdialog',{name:'页面打开失败'});await expect(dialog).toBeVisible()
  await page.unroute('**/api/auth/me');await dialog.getByRole('button',{name:'重试打开'}).click();await expect(page.getByRole('navigation',{name:'主导航'})).toBeVisible();await expect(page).toHaveURL('/sales')
})

test('401 still clears local identity and preserves the requested login destination',async({page})=>{
  await signIn(page.request);await page.goto('/rewards');await page.context().clearCookies()
  await page.getByRole('link',{name:'业务员',exact:true}).click();await expect.poll(()=>new URL(page.url()).pathname).toBe('/login')
  expect(new URL(page.url()).searchParams.get('redirect')).toBe('/sales');await expect(page.getByRole('button',{name:'下一步'})).toBeVisible()
})

test('older navigation identity response cannot replace a newer navigation',async({page})=>{
  await signIn(page.request);await page.goto('/sales')
  let release,startedResolve;const started=new Promise(r=>startedResolve=r),hold=new Promise(r=>release=r)
  await page.route('**/api/auth/me',async route=>{const response=await route.fetch(),body=await response.json();body.data.displayName='迟到身份';startedResolve();await hold;await route.fulfill({response,json:body})},{times:1})
  await page.evaluate(()=>{window.pendingNavigation=import('/src/router.js').then(({default:router})=>router.push('/devices')).catch(()=>{})})
  await started;await navigate(page,'/rewards');await expect(page).toHaveURL('/rewards');release();await page.evaluate(()=>window.pendingNavigation)
  await expect(page.locator('.business-header .user-initial')).toContainText('演示账号');await expect(page).toHaveURL('/rewards')
})
