import { test, expect } from '@playwright/test'
import path from 'node:path'
import { adminPaths } from './adminEntryPaths'
const { admin: ADMIN_ENTRY, ledger: LEDGER_ENTRY } = adminPaths()

const adminPath=ADMIN_ENTRY,shots=path.resolve('../docs/verification')
const row=(page,id)=>page.locator(`[data-member-id="${id}"]`)
async function data(response){expect(response.ok(),await response.text()).toBeTruthy();return (await response.json()).data}
async function admin(page){
  await page.goto(`${adminPath}/login`)
  await page.getByLabel('账号',{exact:true}).fill('admin@example.test');await page.getByLabel('密码',{exact:true}).fill('ChangeAdmin_12345')
  await page.getByRole('button',{name:'进入系统'}).click();await page.getByRole('button',{name:'会员管理',exact:true}).click()
  await expect(row(page,'demo-account')).toBeVisible()
}
async function business(request,id,password='MemberTest_123'){
  await data(await request.post('/api/auth/access',{data:{code:'local-demo-gate'}}))
  return request.post('/api/auth/login',{data:{username:`${id}@example.test`,password,remember:true}})
}
async function members(request){return data(await request.get('/api/admin/members'))}
async function member(request,id){return (await members(request)).find(item=>item.userId===id)}
async function openDrawer(page,id){await row(page,id).getByRole('button',{name:'管理会员',exact:true}).click();return page.getByRole('dialog',{name:'会员管控',exact:true})}
async function search(page,text){await page.getByLabel('搜索会员账号或姓名').fill(text);await page.locator('.am-search').getByRole('button',{name:'搜索',exact:true}).click();await expect(page.locator('.am-panel')).toHaveAttribute('aria-busy','false')}
async function closeDrawer(page){await page.getByRole('dialog',{name:'会员管控',exact:true}).getByRole('button',{name:'关闭会员管控',exact:true}).click()}
async function mutate(request,id,action,body={}){const current=await member(request,id);return request.fetch(`/api/admin/members/${id}/${action}`,{method:['display-name','status','password'].includes(action)?'PUT':'POST',data:{revision:current.revision,requestId:crypto.randomUUID(),...body}})}

test('member entry codes: admin assignment, self-service change and shared restore', async ({page,browser})=>{
  await admin(page)
  const id='am-future', first='Fixture-A-'+crypto.randomUUID(), second='Fixture-B-'+crypto.randomUUID()
  await search(page,id)
  const drawer=await openDrawer(page,id)
  const edit=drawer.getByRole('button',{name:'设置入口口令',exact:true})
  await edit.click()
  const modal=page.getByRole('dialog',{name:'设置会员入口口令'})
  await modal.getByLabel('新入口口令',{exact:true}).fill(first)
  await modal.getByLabel('确认入口口令',{exact:true}).fill(first)
  await modal.getByRole('button',{name:'保存入口口令'}).click()
  await expect(drawer).toContainText('已设独立口令')
  const ctx=await browser.newContext({baseURL:'http://127.0.0.1:5174',viewport:{width:390,height:844}})
  try {
    const client=await ctx.newPage()
    await client.goto('/login?mobile=1')
    await client.locator('#access-code').fill(first)
    await client.getByRole('button',{name:'下一步'}).click()
    await expect(client.locator('#login-account')).toHaveValue(id+'@example.test')
    await expect(client.locator('#login-account')).toHaveJSProperty('readOnly',true)
    await client.locator('#login-password').fill('MemberTest_123')
    await client.getByRole('button',{name:'登录',exact:true}).click()
    await client.getByRole('button',{name:'设置',exact:true}).click()
    await client.getByRole('menuitem',{name:/^入口口令/}).click()
    const dialog=client.getByRole('dialog',{name:'入口口令',exact:true})
    await expect(dialog).toContainText('已设独立口令')
    await dialog.getByLabel('当前登录密码').fill('MemberTest_123')
    await dialog.getByLabel('新入口口令',{exact:true}).fill(second)
    await dialog.getByLabel('确认入口口令').fill(second)
    await dialog.getByRole('button',{name:'保存入口口令'}).click()
    await expect(client.getByRole('status').filter({hasText:'入口口令已更新'})).toBeVisible()
    await data(await ctx.request.post('/api/auth/logout',{data:{}}))
    expect((await ctx.request.post('/api/auth/access',{data:{accessCode:first}})).status()).toBe(401)
    expect((await data(await ctx.request.post('/api/auth/access',{data:{accessCode:second}}))).username).toBe(id+'@example.test')
    await data(await ctx.request.post('/api/auth/login',{data:{username:id+'@example.test',password:'MemberTest_123'}}))
    if(await drawer.count())await closeDrawer(page)
    await search(page,id);await openDrawer(page,id);await edit.click()
    await modal.getByLabel('入口方式').selectOption({label:'恢复公共口令'})
    await modal.getByRole('button',{name:'确认恢复公共口令'}).click()
    await expect(drawer).toContainText('使用公共口令')
    await data(await business(ctx.request,id))
  } finally { await ctx.close() }
})

test('canonical member list, filters, hierarchy and mobile dialog use real identities',async({page})=>{
  const errors=[];page.on('pageerror',e=>errors.push(e.message));await admin(page)
  const list=await members(page.request);expect(list).toHaveLength(9);expect(list.some(m=>m.userId==='finance-same-email')).toBeFalsy()
  expect(await page.locator('.am-table th').allTextContents()).toEqual(['会员','已录','已导','当前套餐','会员状态','账号状态','在线','返佣比例','累计充值','钱包余额','注册时间','到期时间','操作'])
  await expect(row(page,'am-life-a').locator('td').nth(1)).toHaveText('—')
  await expect(row(page,'am-life-a').locator('td').nth(9)).toContainText('123.45')
  await page.screenshot({path:path.join(shots,'local-admin-members-desktop.png'),fullPage:true})
  await page.locator('.am-filters').getByRole('button',{name:/^已过期/}).click();await expect(page.locator('[data-member-id]')).toHaveCount(1)
  await page.locator('.am-filters').getByRole('button',{name:/^全部会员/}).click()
  await page.getByRole('button',{name:/层级图 查看上下级关系/}).click();await expect(page.locator('[data-relation-id]')).toHaveCount(9)
  await page.getByRole('button',{name:'全部收起',exact:true}).click();await expect(page.locator('[data-relation-id]')).toHaveCount(1)
  await search(page,'am-life-b');await expect(page.locator('[data-relation-id]')).toHaveCount(3)
  await expect(page.locator('[data-relation-id="am-life-a"]')).toBeVisible()
  await page.getByRole('button',{name:/会员列表 账号与套餐管控/}).click();await search(page,'am-life-a')
  await expect(page.locator('[data-member-id]')).toHaveCount(2) // Parent account also participates in search.
  const drawer=await openDrawer(page,'am-life-a');await expect(drawer).toContainText('am-life-a@example.test')
  await expect(drawer.getByRole('button',{name:'会员上分',exact:true})).toHaveCount(0)
  await page.screenshot({path:path.join(shots,'local-admin-members-drawer.png'),fullPage:true})
  await page.keyboard.press('Escape');await expect(drawer).toHaveCount(0)
  await expect(row(page,'am-life-a').getByRole('button',{name:'管理会员'})).toBeFocused()
  await page.setViewportSize({width:390,height:844});await page.locator('.am-table-scroll').evaluate(e=>e.scrollLeft=0)
  await page.screenshot({path:path.join(shots,'local-admin-members-mobile.png'),fullPage:true})
  expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBeTruthy()
  await openDrawer(page,'am-life-a');await page.getByRole('button',{name:'重置密码',exact:true}).click()
  const modal=page.getByRole('dialog',{name:'重置会员密码',exact:true});await expect(modal.getByLabel('新密码',{exact:true})).toBeFocused()
  await modal.getByLabel('新密码',{exact:true}).fill('新密码'.repeat(9));await modal.getByLabel('确认新密码',{exact:true}).fill('新密码'.repeat(9))
  await modal.getByRole('button',{name:'确认重置'}).click();await expect(modal.getByRole('alert')).toContainText('72')
  await page.screenshot({path:path.join(shots,'local-admin-members-password-mobile.png'),fullPage:true})
  await page.keyboard.press('Escape');await expect(modal).toHaveCount(0);await expect(page.getByRole('button',{name:'重置密码',exact:true})).toBeFocused()
  expect(errors).toEqual([])
})

test('password, disable, enable and force logout invalidate only the target real account',async({page,browser})=>{
  const a=await browser.newContext({baseURL:'http://127.0.0.1:5174'}),b=await browser.newContext({baseURL:'http://127.0.0.1:5174'})
  try{
    await data(await business(a.request,'am-life-a'));await data(await business(b.request,'am-life-b'));await admin(page)
    const finance=await data(await page.request.get('/api/admin/finance-members?keyword=am-life-a'))
    const drawer=await openDrawer(page,'am-life-a');await drawer.getByRole('button',{name:'重置密码'}).click()
    const modal=page.getByRole('dialog',{name:'重置会员密码'});await modal.getByLabel('新密码',{exact:true}).fill('NewMemberTest_456');await modal.getByLabel('确认新密码',{exact:true}).fill('NewMemberTest_456')
    await modal.getByRole('button',{name:'确认重置'}).click();await expect(modal).toHaveCount(0)
    expect((await a.request.get('/api/auth/me')).status()).toBe(401);expect((await b.request.get('/api/auth/me')).status()).toBe(200)
    expect((await business(a.request,'am-life-a')).status()).toBe(401);await data(await business(a.request,'am-life-a','NewMemberTest_456'))
    await drawer.getByRole('button',{name:'禁止登录',exact:true}).click();const disable=page.getByRole('dialog',{name:'禁止登录',exact:true})
    await disable.getByLabel('操作原因').fill('浏览器验证停用');await disable.getByRole('button',{name:'确认停用'}).click();await expect(disable).toHaveCount(0)
    expect((await a.request.get('/api/auth/me')).status()).toBe(401);expect((await business(a.request,'am-life-a','NewMemberTest_456')).status()).toBe(401)
    await drawer.getByRole('button',{name:'恢复登录',exact:true}).click();const enable=page.getByRole('dialog',{name:'恢复登录',exact:true})
    await enable.getByLabel('操作原因').fill('浏览器验证恢复');await enable.getByRole('button',{name:'确认启用'}).click();await expect(enable).toHaveCount(0)
    expect((await a.request.get('/api/auth/me')).status()).toBe(401);await data(await business(a.request,'am-life-a','NewMemberTest_456'))
    await closeDrawer(page);await page.locator('.admin-header').getByRole('button',{name:'刷新',exact:true}).click()
    await openDrawer(page,'am-life-a');await expect(drawer.getByRole('button',{name:'强制下线',exact:true})).toBeEnabled()
    await drawer.getByRole('button',{name:'强制下线',exact:true}).click();const force=page.getByRole('dialog',{name:'强制全部下线',exact:true})
    await force.getByRole('button',{name:'确认强制下线'}).click();await expect(force).toHaveCount(0)
    expect((await a.request.get('/api/auth/me')).status()).toBe(401);expect((await b.request.get('/api/auth/me')).status()).toBe(200)
    expect(await data(await page.request.get('/api/admin/finance-members?keyword=am-life-a'))).toEqual(finance)
  }finally{await a.close();await b.close()}
})

test('targeted unlock clears one indexed login lock and preserves another',async({page,browser})=>{
  const ctx=await browser.newContext({baseURL:'http://127.0.0.1:5174'})
  try{
    expect((await business(ctx.request,'am-locked-a')).status()).toBe(429);expect((await business(ctx.request,'am-locked-b')).status()).toBe(429)
    await admin(page);const drawer=await openDrawer(page,'am-locked-a');await drawer.getByRole('button',{name:'解除登录锁定',exact:true}).click()
    const modal=page.getByRole('dialog',{name:'解除登录锁定'});await modal.getByRole('button',{name:'确认解除锁定'}).click();await expect(modal).toHaveCount(0)
    await data(await business(ctx.request,'am-locked-a'));expect((await business(ctx.request,'am-locked-b')).status()).toBe(429)
    expect((await member(page.request,'am-locked-a')).lockedUntil).toBeNull();expect((await member(page.request,'am-locked-b')).lockedUntil).not.toBeNull()
  }finally{await ctx.close()}
})

test('lost expiry response retries the same mutation and bulk ignores the current search',async({page})=>{
  await admin(page);const before=await member(page.request,'am-future');await openDrawer(page,'am-future');await page.getByRole('button',{name:'延长有效期',exact:true}).click()
  const modal=page.getByRole('dialog',{name:'延长会员有效期',exact:true});await modal.getByLabel('延长天数').fill('2')
  const attempts=[];let committed
  await page.route('**/api/admin/members/am-future/extend-expiry',async route=>{
    attempts.push({body:route.request().postDataJSON(),key:route.request().headers()['idempotency-key']})
    if(attempts.length===1){committed=await data(await route.fetch());return route.abort('failed')}
    return route.continue()
  })
  await modal.getByRole('button',{name:'确认延期',exact:true}).click();await expect(modal.getByRole('alert')).toContainText('结果尚未确认')
  await expect(page.getByRole('button',{name:'会员管理',exact:true})).toBeDisabled();await expect(modal.getByLabel('延长天数')).toBeDisabled()
  await page.keyboard.press('Escape');await expect(modal).toBeVisible()
  await modal.getByRole('button',{name:'重试本次操作'}).click();await expect(modal).toHaveCount(0);expect(attempts[1]).toEqual(attempts[0])
  const after=await member(page.request,'am-future');expect(Date.parse(after.expiresAt)-Date.parse(before.expiresAt)).toBe(2*86400000);expect(after.revision).toBe(committed.member.revision)
  await closeDrawer(page);await search(page,'am-future');await expect(page.locator('[data-member-id]')).toHaveCount(1)
  const allBefore=await members(page.request);await page.getByRole('button',{name:'延长全部会员有效期',exact:true}).click();const bulk=page.getByRole('dialog',{name:'延长全部会员有效期',exact:true})
  await expect(bulk).toContainText('当前搜索和筛选条件不限制操作范围');await bulk.getByLabel('延长天数').fill('1')
  const response=page.waitForResponse(r=>r.url().endsWith('/api/admin/members/extend-all-expiry')&&r.request().method()==='POST');await bulk.getByRole('button',{name:'确认全部延期'}).click()
  const receipt=await data(await response);await expect(bulk).toHaveCount(0);expect(receipt.targetCount).toBe(allBefore.length);expect(receipt.skippedMembers).toBe(1);expect(receipt.affectedMembers).toBe(allBefore.length-1)
  const allAfter=await members(page.request)
  for(const item of allBefore){const next=allAfter.find(r=>r.userId===item.userId);if(!item.expiresAt){expect(next.expiresAt).toBeNull();continue}if(Date.parse(item.expiresAt)>Date.now())expect(Date.parse(next.expiresAt)-Date.parse(item.expiresAt)).toBe(86400000);else expect(Date.parse(next.expiresAt)).toBeGreaterThan(Date.now()+86390000)}
})

test('concurrent rename rejects stale revision, preserves draft, and applies after explicit refresh',async({page})=>{
  await admin(page);await row(page,'am-revision').locator('.am-name').click();const modal=page.getByRole('dialog',{name:'修改会员姓名'})
  await modal.getByLabel('会员姓名').fill('浏览器最终姓名');await data(await mutate(page.request,'am-revision','display-name',{displayName:'另一操作员修改'}))
  await modal.getByRole('button',{name:'确认修改'}).click();await expect(modal.getByRole('alert')).toContainText('变化');await expect(modal.getByLabel('会员姓名')).toHaveValue('浏览器最终姓名')
  await modal.getByRole('button',{name:'刷新会员版本并保留表单'}).click();await expect(modal.getByRole('button',{name:'确认修改'})).toBeEnabled()
  await modal.getByRole('button',{name:'确认修改'}).click();await expect(modal).toHaveCount(0);await expect(row(page,'am-revision')).toContainText('浏览器最终姓名')
  expect((await member(page.request,'am-revision')).displayName).toBe('浏览器最终姓名')
})

test('explicit administrator scope and accounting sessions cannot escape into other identities',async({page,browser})=>{
  await page.context().addCookies([{name:'dfh_admin',value:'am-scoped-admin',url:'http://127.0.0.1:5174'}]);await page.goto(adminPath)
  await expect(page.getByRole('heading',{name:'会员管理',exact:true})).toBeVisible();await expect(page.locator('[data-member-id]')).toHaveCount(1)
  await expect(page.getByRole('button',{name:'数据总览',exact:true})).toHaveCount(0);await expect(page.getByRole('button',{name:'意见反馈',exact:true})).toBeVisible()
  expect((await members(page.request)).map(x=>x.userId)).toEqual(['am-future'])
  expect((await page.request.put('/api/admin/members/am-life-a/display-name',{data:{revision:1,requestId:crypto.randomUUID(),displayName:'越界姓名'}})).status()).toBe(404)
  const relations=await data(await page.request.get('/api/admin/relations'));expect(relations).toHaveLength(1);expect(relations[0].parentUserId).toBeNull()
  const receipt=await data(await page.request.post('/api/admin/members/extend-all-expiry',{data:{days:1,requestId:crypto.randomUUID()}}));expect(receipt.targetCount).toBe(1)
  const ctx=await browser.newContext({baseURL:'http://127.0.0.1:5174'})
  try{
    await ctx.addCookies([{name:'dfh_admin',value:'am-feedback-admin',url:'http://127.0.0.1:5174'}]);const identity=await data(await ctx.request.get('/api/admin/auth/me'));expect(identity.memberScope.mode).toBe('NONE')
    expect((await ctx.request.get('/api/admin/members')).status()).toBe(403)
    const other=await ctx.newPage();await other.goto(adminPath);await expect(other.getByRole('heading',{name:'意见反馈',exact:true})).toBeVisible();await expect(other.getByRole('button',{name:'会员管理',exact:true})).toHaveCount(0)
    await ctx.clearCookies();await data(await ctx.request.post('/api/accounting-access/public/login',{data:{accessCode:'LOCAL-LEDGER-DEMO'}}))
    expect((await ctx.request.get('/api/admin/members')).status()).toBe(401)
    expect((await ctx.request.post('/api/admin/members/am-future/force-logout',{data:{revision:1,requestId:crypto.randomUUID()}})).status()).toBe(401)
  }finally{await ctx.close()}
})

test('administrator identity change clears stale rows and late reads cannot restore them',async({page})=>{
  await admin(page)
  await page.context().addCookies([{name:'dfh_admin',value:'am-scoped-admin',url:'http://127.0.0.1:5174'}])
  await page.locator('.admin-header').getByRole('button',{name:'刷新',exact:true}).click()
  await expect(page.getByRole('alert')).toContainText('管理员账号已变更');await expect(page.locator('[data-member-id]')).toHaveCount(0)
  await page.getByRole('button',{name:'重试读取'}).click();await expect(page.locator('[data-member-id]')).toHaveCount(1)
  let release,arrived;const waiting=new Promise(resolve=>arrived=resolve),barrier=new Promise(resolve=>release=resolve)
  await page.route('**/api/admin/members?**',async route=>{const response=await route.fetch();arrived();await barrier;await route.fulfill({response}).catch(()=>{})},{times:1})
  await page.locator('.admin-header').getByRole('button',{name:'刷新',exact:true}).click();await waiting
  await page.getByRole('button',{name:'意见反馈',exact:true}).click()
  await data(await page.request.post('/api/admin/auth/login',{data:{username:'admin@example.test',password:'ChangeAdmin_12345'}}))
  await page.getByRole('button',{name:'会员管理',exact:true}).click();await expect(page.locator('[data-member-id]')).toHaveCount(9)
  release();await expect(row(page,'am-life-a')).toBeVisible();await expect(row(page,'am-future')).toBeVisible()
  await page.context().clearCookies();await page.locator('.admin-header').getByRole('button',{name:'刷新',exact:true}).click();await expect(page).toHaveURL(/\/login\?expired=1$/)
})

test('administrator local account wallet receipt retries once and full-price membership binds a plan',async({page})=>{
  await admin(page)
  const before=await member(page.request,'am-life-a'),financeBefore=await data(await page.request.get('/api/admin/finance-members?keyword=am-life-a'))
  await search(page,'am-life-a');const drawer=await openDrawer(page,'am-life-a')
  await drawer.getByRole('button',{name:'上分',exact:true}).click()
  const wallet=page.getByRole('dialog',{name:'会员钱包上分',exact:true})
  await wallet.getByLabel('金额',{exact:true}).fill('1000.00');await wallet.getByLabel('备注',{exact:true}).fill('本地钱包功能验证')
  const attempts=[];let committed
  await page.route('**/api/admin/members/am-life-a/account-wallet/recharge',async route=>{
    attempts.push({body:route.request().postDataJSON(),key:route.request().headers()['idempotency-key']})
    if(attempts.length===1){committed=await data(await route.fetch());return route.abort('failed')}
    return route.continue()
  })
  await wallet.getByRole('button',{name:'确认上分'}).click();await expect(wallet.getByRole('alert')).toContainText('结果尚未确认')
  await wallet.getByRole('button',{name:'重试本次操作'}).click();await expect(wallet).toHaveCount(0);expect(attempts[1]).toEqual(attempts[0])
  let after=await member(page.request,'am-life-a');expect(after.walletBalance).toBe((Number(before.walletBalance)+1000).toFixed(2));expect(after.walletVersion).toBe(committed.walletVersion)
  expect(await data(await page.request.get('/api/admin/finance-members?keyword=am-life-a'))).toEqual(financeBefore)
  await drawer.getByRole('button',{name:'调整套餐',exact:true}).click()
  const plan=page.getByRole('dialog',{name:'调整会员套餐',exact:true});await expect(plan.getByLabel('正式套餐')).toBeVisible()
  await plan.getByLabel('正式套餐').selectOption('PROFESSIONAL');await expect(plan).toContainText('¥888.00')
  await plan.getByRole('button',{name:'确认全价调整'}).click();await expect(plan).toHaveCount(0)
  after=await member(page.request,'am-life-a');expect(after.planCode).toBe('PROFESSIONAL');expect(after.planName).toBe('会员版');expect(after.walletBalance).toBe((Number(before.walletBalance)+1000-888).toFixed(2))
  expect(after.capabilities.membership).toBe(true)
  expect(after.expiresAt).not.toBe(before.expiresAt)
  const auth=await page.request.post('/api/auth/access',{data:{code:'local-demo-gate'}});await data(auth)
  await data(await page.request.post('/api/auth/login',{data:{username:'am-life-a@example.test',password:'NewMemberTest_456',remember:false}}))
  const identity=await data(await page.request.get('/api/auth/me'))
  expect(identity.planCode).toBe('PROFESSIONAL')
  expect(identity.permissions).toContain('ORDER_REVIEW')
})

test('super administrator adds a formal member and the member signs in',async({page,browser})=>{
  await admin(page)
  const address=`created-${Date.now()}@example.test`
  const password=`Fixture-${crypto.randomUUID()}`
  await page.getByRole('button',{name:'+ 添加会员',exact:true}).click()
  const modal=page.getByRole('dialog',{name:'添加会员',exact:true})
  await modal.getByLabel('登录账号',{exact:true}).fill(address)
  await modal.getByLabel('会员姓名',{exact:true}).fill('新增正式会员')
  await modal.getByLabel('登录密码',{exact:true}).fill(password)
  await modal.getByLabel('确认密码',{exact:true}).fill(password)
  await modal.getByLabel('正式套餐',{exact:true}).selectOption('BASIC')
  const reply=page.waitForResponse(r=>r.url().endsWith('/api/admin/members/create')&&r.request().method()==='POST')
  await modal.getByRole('button',{name:'创建会员',exact:true}).click()
  const created=await data(await reply)
  await expect(modal).toHaveCount(0)
  await expect(row(page,created.member.userId)).toContainText(address)
  expect(created.member).toMatchObject({account:address,planCode:'BASIC',membershipStatus:'PAID'})
  const ctx=await browser.newContext({baseURL:'http://127.0.0.1:5174'})
  try {
    await data(await ctx.request.post('/api/auth/access',{data:{code:'local-demo-gate'}}))
    await data(await ctx.request.post('/api/auth/login',{data:{username:address,password}}))
    expect(await data(await ctx.request.get('/api/auth/me'))).toMatchObject({login:address,planCode:'BASIC',entitlementMode:'BOUND'})
  } finally {await ctx.close()}
})
