import {test,expect} from '@playwright/test'
import path from 'node:path'
import { adminPaths } from './adminEntryPaths'
const { admin: ADMIN_ENTRY, ledger: LEDGER_ENTRY } = adminPaths()
const adminPath=ADMIN_ENTRY,password='InviteBrowser_12345'
const section=p=>p.locator('.admin-invite-page'),agents=p=>p.locator('.agent-rows article')
const agent=(p,account)=>agents(p).filter({hasText:account})
async function data(r){expect(r.ok(),await r.text()).toBeTruthy();return (await r.json()).data}
async function login(page,username='admin@example.test',pass='ChangeAdmin_12345'){
 await data(await page.request.post('/api/admin/auth/login',{data:{username,password:pass}}));await page.goto(adminPath)
 await page.getByRole('button',{name:'邀请代理',exact:true}).click();await expect(section(page)).toBeVisible();await expect(section(page)).toHaveAttribute('aria-busy','false');await expect(page.getByLabel('账号主体')).toHaveValue(/^\d{3,20}$/)
}
async function fill(page,body,name='浏览器试用代理'){
 await page.getByLabel('账号主体').fill(body);await page.getByLabel('代理名称',{exact:true}).fill(name);await page.getByLabel('登录密码',{exact:true}).fill(password);await page.getByLabel('确认密码',{exact:true}).fill(password)
 const rate=page.getByLabel('下级返利比例',{exact:true});if(await rate.count())await rate.fill('12.5')
}
async function create(page,body,name){await fill(page,body,name);await page.getByRole('button',{name:'创建临时代理账号',exact:true}).click();await expect(agent(page,`cc${body}@qq.com`)).toBeVisible();await expect(section(page)).toHaveAttribute('aria-busy','false');return `cc${body}@qq.com`}
async function summary(page){return data(await page.request.get('/api/admin/invites'))}
async function remove(page,account){await agent(page,account).getByRole('button',{name:'删除',exact:true}).click();await page.getByRole('dialog',{name:'删除临时代理'}).getByRole('button',{name:'确认删除'}).click();await expect(agent(page,account)).toHaveCount(0)}

test('real trial creation, member directory, business login, remark, deletion and quota restoration',async({page,browser})=>{
 const errors=[];page.on('pageerror',e=>errors.push(e.message));await login(page);const before=await summary(page)
 const account=await create(page,'910000001','完整链路代理');const created=(await summary(page)).invites.find(r=>r.account===account)
 expect((await data(await page.request.get('/api/admin/members'))).some(r=>r.userId===created.id)).toBeTruthy()
 const context=await browser.newContext({baseURL:'http://127.0.0.1:5174'})
 try{
  await data(await context.request.post('/api/auth/access',{data:{code:'local-demo-gate'}}));await data(await context.request.post('/api/auth/login',{data:{username:account,password}}))
  expect((await data(await context.request.get('/api/auth/me'))).id).toBe(created.id)
  const membership=await data(await context.request.get('/api/account/membership'));expect(JSON.stringify(membership)).toContain('TRIAL')
  await agent(page,account).getByLabel(`${account} 内部备注`).fill('备注持久保存');await page.getByRole('heading',{name:'已邀请代理',exact:true}).click();await expect(agent(page,account)).toContainText('已保存')
  expect((await summary(page)).invites.find(r=>r.id===created.id).remark).toBe('备注持久保存')
  await page.evaluate(()=>window.scrollTo(0,0));await page.screenshot({path:path.resolve('../docs/verification/local-admin-invites-desktop.png'),fullPage:true})
  expect(await page.locator('.agent-rows').evaluate(e=>e.scrollWidth<=e.clientWidth)).toBeTruthy()
  await page.setViewportSize({width:390,height:844});await page.screenshot({path:path.resolve('../docs/verification/local-admin-invites-mobile.png'),fullPage:true});expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBeTruthy()
  await agent(page,account).getByRole('button',{name:'删除',exact:true}).click();const dialog=page.getByRole('dialog',{name:'删除临时代理'});await expect(dialog).toContainText('完整链路代理');await expect(dialog.getByRole('button',{name:'取消',exact:true})).toBeFocused();await page.keyboard.press('Shift+Tab');await expect(dialog.getByRole('button',{name:'确认删除'})).toBeFocused();await page.screenshot({path:path.resolve('../docs/verification/local-admin-invites-delete-mobile.png')});await page.keyboard.press('Escape');await expect(agent(page,account).getByRole('button',{name:'删除',exact:true})).toBeFocused();expect((await context.request.get('/api/auth/me')).status()).toBe(200)
  await remove(page,account);expect((await context.request.get('/api/auth/me')).status()).toBe(401);expect((await summary(page)).remainingInviteCount).toBe(before.remainingInviteCount)
  const history=await data(await page.request.get('/api/admin/invites/operations?targetKeyword='+account));expect(history.total).toBe(2);expect(new Set(history.items.map(r=>r.actionCode))).toEqual(new Set(['MEMBER_INVITED','TEMPORARY_MEMBER_DELETED']))
  expect(errors).toEqual([])
 }finally{await context.close()}
})

test('lost create and delete responses replay the same idempotency key once',async({page})=>{
 await login(page);const keys={POST:[],DELETE:[]};await page.route('**/api/admin/invites{,/*}',async route=>{
  const method=route.request().method();if(!keys[method])return route.continue();keys[method].push(route.request().headers()['idempotency-key']);const response=await route.fetch();expect(response.ok()).toBeTruthy();if(keys[method].length===1)return route.abort('failed');return route.fulfill({response})
 })
 await fill(page,'910000002','重试代理');await page.getByRole('button',{name:'创建临时代理账号',exact:true}).click();await expect(section(page).getByRole('alert')).toContainText('尚未确认')
 await page.getByRole('button',{name:'重试本次操作',exact:true}).click();const account='cc910000002@qq.com';await expect(agent(page,account)).toBeVisible();expect((await summary(page)).invites.filter(r=>r.account===account)).toHaveLength(1)
 await agent(page,account).getByRole('button',{name:'删除',exact:true}).click();const dialog=page.getByRole('dialog',{name:'删除临时代理'});await dialog.getByRole('button',{name:'确认删除'}).click();await expect(dialog.getByRole('alert')).toContainText('尚未确认');await dialog.getByRole('button',{name:'重试本次操作'}).click();await expect(dialog).toHaveCount(0);await expect(agent(page,account)).toHaveCount(0)
 for(const method of ['POST','DELETE']){expect(keys[method]).toHaveLength(2);expect(new Set(keys[method]).size).toBe(1)}
 expect((await data(await page.request.get('/api/admin/invites/operations?targetKeyword='+account))).total).toBe(2)
})

test('ordinary invite-only role can create without plans permission and cannot cross organizations',async({page,browser})=>{
 await login(page);const account=await create(page,'910000003','超管独立代理');const target=(await summary(page)).invites.find(r=>r.account===account)
 await data(await page.request.post('/api/admin/roles/admins',{headers:{'Idempotency-Key':crypto.randomUUID()},data:{username:'browser_invite_only',displayName:'仅邀请管理员',password,permissions:['ADMIN_INVITES']}}))
 const context=await browser.newContext({baseURL:'http://127.0.0.1:5174'}),other=await context.newPage()
 try{
  await login(other,'browser_invite_only',password);await expect(other.getByLabel('下级返利比例',{exact:true})).toHaveCount(0);await expect(agents(other)).toHaveCount(0);expect((await other.request.get('/api/admin/plans')).status()).toBe(403)
  const own=await create(other,'910000004','权限独立代理');expect((await summary(other)).invites.map(r=>r.account)).toEqual([own]);expect((await summary(page)).invites.some(r=>r.account===own)).toBeFalsy()
  expect((await other.request.delete('/api/admin/invites/'+target.id,{headers:{'Idempotency-Key':crypto.randomUUID()},data:{expectedRevision:target.revision}})).status()).toBe(404)
  const events=await data(await other.request.get('/api/admin/invites/operations'));expect(events.total).toBe(1);expect(events.items[0].targetAccount).toBe(own);await remove(other,own)
 }finally{await context.close()}
 await remove(page,account)
})

test('remark conflict preserves draft, explicit reload does not open deletion, invalid DTO disables writes',async({page})=>{
 await login(page);const account=await create(page,'910000005','冲突代理'),current=(await summary(page)).invites.find(r=>r.account===account),remark=agent(page,account).getByLabel(`${account} 内部备注`)
 await data(await page.request.put('/api/admin/invites/'+current.id+'/remark',{headers:{'Idempotency-Key':crypto.randomUUID()},data:{remark:'其他窗口新备注',expectedRevision:current.revision}}))
 await remark.fill('未保存草稿');await page.getByRole('heading',{name:'已邀请代理',exact:true}).click();await expect(section(page).getByRole('alert')).toContainText('资料已变化');await expect(remark).toHaveValue('未保存草稿');await expect(remark).toBeDisabled()
 page.once('dialog',d=>d.accept());await page.getByRole('button',{name:'重新读取配置'}).click();await expect(remark).toHaveValue('其他窗口新备注');await expect(page.getByRole('dialog')).toHaveCount(0)
 await page.route('**/api/admin/invites?*',route=>route.fulfill({json:{code:0,data:{}}}));await page.getByRole('button',{name:'↻ 刷新数据'}).click();await expect(section(page).getByRole('alert')).toContainText('响应不完整');await expect(page.getByRole('button',{name:'创建临时代理账号'})).toBeDisabled();await expect(agent(page,account).getByRole('button',{name:'删除',exact:true})).toBeDisabled()
 await page.unroute('**/api/admin/invites?*');await section(page).getByRole('button',{name:'重新读取',exact:true}).click();await expect(remark).toBeEnabled();await remove(page,account)
})

test('queries encode literal input, reject invalid dates and preserve history errors',async({page})=>{
 await login(page);const account=await create(page,'910000006','筛选代理');const queries=[];page.on('request',r=>{if(r.url().includes('/api/admin/invites?'))queries.push(new URL(r.url()).searchParams.get('keyword'))})
 const search=page.getByPlaceholder('搜索账号或备注');await search.fill('a&b=1');await page.locator('.invite-list header').getByRole('button',{name:'搜索',exact:true}).click();await expect(agents(page)).toHaveCount(0);expect(queries.at(-1)).toBe('a&b=1')
 await search.fill(account);await page.locator('.invite-list header').getByRole('button',{name:'搜索',exact:true}).click();await expect(agents(page)).toHaveCount(1)
 await page.getByLabel('开始日期',{exact:true}).fill('2026-11-25');await page.getByLabel('结束日期',{exact:true}).fill('2026-11-24');await page.getByRole('button',{name:'查询记录',exact:true}).click();await expect(page.locator('.operation-history').getByRole('alert')).toContainText('结束日期不能早于开始日期')
 await page.route('**/api/admin/invites/operations?*',route=>route.fulfill({status:503,json:{message:'历史暂不可用'}}));await page.getByRole('button',{name:'↻ 刷新数据'}).click();await expect(page.locator('.operation-history').getByRole('alert')).toContainText('历史暂不可用');await expect(page.locator('.history-empty').filter({hasText:'没有邀请'})).toHaveCount(0)
 await page.unroute('**/api/admin/invites/operations?*');await remove(page,account)
})

test('pending write blocks navigation and edited account-only draft requires explicit leave',async({page})=>{
 await login(page);await page.getByLabel('账号主体').fill('910000007');let prompt='';page.once('dialog',async d=>{prompt=d.message();await d.dismiss()});await page.getByRole('button',{name:'会员管理',exact:true}).click();expect(prompt).toContain('未保存');await expect(section(page)).toBeVisible()
 let release,arrived;const ready=new Promise(r=>arrived=r),hold=new Promise(r=>release=r)
 await page.route('**/api/admin/invites',async route=>{if(route.request().method()!=='POST')return route.continue();const response=await route.fetch();arrived();await hold;await route.fulfill({response})})
 await fill(page,'910000007','保存中代理');await page.getByRole('button',{name:'创建临时代理账号'}).click();await ready
 await expect(page.getByRole('button',{name:'会员管理',exact:true})).toBeDisabled();await expect(page.getByRole('button',{name:'退出',exact:true})).toBeDisabled();release();await expect(agent(page,'cc910000007@qq.com')).toBeVisible();await expect(page.getByRole('button',{name:'会员管理',exact:true})).toBeEnabled();await remove(page,'cc910000007@qq.com')
})

test('late summary and history responses cannot replace newer reads',async({page})=>{
 await login(page);let release,arrived,seen=0;const ready=new Promise(r=>arrived=r),hold=new Promise(r=>release=r)
 await page.route('**/api/admin/invites?*',async route=>{const response=await route.fetch();if(++seen!==1)return route.fulfill({response});const payload=await response.json();payload.data.invitedCount=99;arrived();await hold;await route.fulfill({json:payload}).catch(()=>{})})
 await page.getByRole('button',{name:'↻ 刷新数据'}).click();await ready;await page.locator('.admin-header').getByRole('button',{name:'刷新',exact:true}).click();await expect(section(page)).toHaveAttribute('aria-busy','false');release();await page.unrouteAll({behavior:'wait'});await expect(page.locator('.invite-metrics article').first().locator('strong')).not.toHaveText('99')
 let releaseHistory,historyArrived,historySeen=0;const historyReady=new Promise(r=>historyArrived=r),historyHold=new Promise(r=>releaseHistory=r)
 await page.route('**/api/admin/invites/operations?*',async route=>{const response=await route.fetch();if(++historySeen!==1)return route.fulfill({response});const payload=await response.json();payload.data.total=999;historyArrived();await historyHold;await route.fulfill({json:payload}).catch(()=>{})})
 await page.getByRole('button',{name:'近 7 天',exact:true}).click();await historyReady;await page.getByRole('button',{name:'全部时间',exact:true}).click();await expect(page.locator('.history-empty').filter({hasText:'正在查询'})).toHaveCount(0);releaseHistory();await page.unrouteAll({behavior:'wait'});await expect(page.locator('.history-head>span')).not.toContainText('999')
})
