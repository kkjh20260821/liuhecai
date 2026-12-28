import {test,expect} from '@playwright/test'
import path from 'node:path'
import { adminPaths } from './adminEntryPaths'
const { admin: ADMIN_ENTRY, ledger: LEDGER_ENTRY } = adminPaths()
const password='IsolatedTrial_123',adminPath=ADMIN_ENTRY
async function login(page,account='demo@example.test',pass='ChangeMe_12345',url='/rewards'){
  await page.goto(url);await page.getByLabel('access',{exact:true}).fill('local-demo-gate');await page.getByRole('button',{name:'下一步',exact:true}).click();await page.getByLabel('账号',{exact:true}).fill(account);await page.getByLabel('密码',{exact:true}).fill(pass);await page.getByRole('button',{name:'登录',exact:true}).click();await expect(page).toHaveURL(url)
}
async function json(response){expect(response.ok(),await response.text()).toBeTruthy();return (await response.json()).data}
async function child(request,name){const d=await json(await request.post('/api/invites/account-drafts',{data:{}}));return json(await request.post('/api/invites',{data:{draftId:d.draftId,name,password,confirmPassword:password,planCode:'TRIAL',rewardRate:0}}))}
async function remove(request,row){return json(await request.delete(`/api/invites/${row.id}`,{data:{revision:row.revision}}))}

test('review, lost response retry, new login and deletion invalidate only the invited account',async({page,browser})=>{
  await login(page);const start=await json(await page.request.get('/api/invites'))
  await expect(page.getByLabel('登录账号',{exact:true})).toHaveValue(/^cc\d+@qq\.com$/)
  const account=await page.getByLabel('登录账号',{exact:true}).inputValue()
  await page.getByLabel('代理名称',{exact:true}).fill('浏览器邀请甲');await page.getByLabel('登录密码',{exact:true}).fill(password);await page.getByLabel('确认密码',{exact:true}).fill(password)
  await page.getByRole('button',{name:'创建临时代理账户',exact:true}).click();const dialog=page.getByRole('dialog',{name:'确认邀请注册',exact:true});await expect(dialog).toContainText(account)
  await dialog.getByRole('button',{name:'返回',exact:true}).click();expect((await json(await page.request.get('/api/invites'))).summary.invitedCount).toBe(start.summary.invitedCount)
  let saved,attempts=0
  await page.route('**/api/invites',async route=>{if(route.request().method()!=='POST')return route.continue();attempts++;if(attempts===1){const response=await route.fetch();saved=await json(response);return route.abort('failed')}await route.continue()})
  await page.getByRole('button',{name:'创建临时代理账户',exact:true}).click();await dialog.getByRole('button',{name:'确认注册',exact:true}).click();await expect(dialog.getByRole('alert')).toBeVisible();await expect(dialog).toContainText(account)
  await dialog.getByRole('button',{name:'确认注册',exact:true}).click();await expect(dialog).toHaveCount(0);await expect(page.getByRole('status')).toContainText('已创建');expect((await json(await page.request.get('/api/invites'))).summary.invitedCount).toBe(start.summary.invitedCount+1)
  await page.evaluate(()=>window.scrollTo(0,0));await page.screenshot({path:path.resolve('../docs/verification/local-invitation-created.png'),fullPage:true})
  const ctx=await browser.newContext({baseURL:'http://127.0.0.1:5174'}),user=await ctx.newPage()
  try{
    await login(user,account,password,'/sales');expect((await json(await user.request.get('/api/salespersons'))).map(x=>x.id)).toEqual([]);expect((await json(await user.request.get('/api/auth/me'))).id).toBe(saved.id)
    const row=page.locator(`[data-account="${saved.id}"]`);await row.getByRole('button',{name:'删除试用账号'}).click();await page.getByRole('dialog',{name:'删除试用账号'}).getByRole('button',{name:'确认删除'}).click();await expect(row).toHaveCount(0)
    expect((await user.request.get('/api/auth/me')).status()).toBe(401);expect((await page.request.get('/api/auth/me')).status()).toBe(200);expect((await json(await page.request.get('/api/invites'))).summary.remainingInviteCount).toBe(start.summary.remainingInviteCount)
  }finally{await ctx.close()}
})

test('two HTTP identities isolate all business routes, exports, feedback and admin lifecycle',async({page,browser})=>{
  await login(page);const a=await child(page.request,'HTTP隔离甲'),b=await child(page.request,'HTTP隔离乙')
  const ca=await browser.newContext({baseURL:'http://127.0.0.1:5174'}),cb=await browser.newContext({baseURL:'http://127.0.0.1:5174'}),aa=await ca.newPage(),bb=await cb.newPage()
  try{
    await login(aa,a.account,password,'/sales');await login(bb,b.account,password,'/sales')
    const person=await json(await aa.request.post('/api/salespersons',{data:{name:'仅甲业务员',shareRate:0,configs:[]}}))
    expect((await bb.request.get(`/api/salespersons/${person.id}`)).status()).toBe(404)
    expect((await bb.request.put(`/api/salespersons/${person.id}`,{data:{...person,name:'越权'}})).status()).toBe(404)
    expect((await bb.request.delete(`/api/salespersons/${person.id}`)).status()).toBe(404)
    await json(await aa.request.put('/api/issue-settings/macau',{data:{dailyOpenTime:'11:22'}}))
    const issue=(await json(await aa.request.get('/api/current-issue?lotteryCode=MACAU'))).current
    const payload={requestId:crypto.randomUUID(),salespersonId:person.id,lotteryCode:'MACAU',issueNumber:issue,items:[{number:1,amount:'12.34'}]}
    const order=(await json(await aa.request.post('/api/bets/tema',{data:payload}))).order
    expect((await bb.request.post('/api/bets/tema',{data:payload})).status()).toBe(422)
    expect((await bb.request.get(`/api/bets/tema/${order.id}/items`)).status()).toBe(404)
    expect((await json(await bb.request.get(`/api/bets/manual/submissions/${payload.requestId}`))).status).toBe('MISSING')
    expect((await json(await bb.request.get('/api/bets/tema'))).total).toBe(0)
    const task={taskId:'same-http-task-id',rawText:'特码 03 各10',salespersonId:'manager',sourceLotteryCode:'MACAU',sourceIssueNumber:issue}
    await json(await aa.request.post('/api/bets/quick/tasks',{data:task}));await json(await bb.request.post('/api/bets/quick/tasks',{data:{...task,rawText:'特码 04 各20'}}))
    await expect.poll(async()=>(await json(await aa.request.get(`/api/bets/quick/tasks/${task.taskId}`))).status).toBe('SUCCESS')
    await expect.poll(async()=>(await json(await bb.request.get(`/api/bets/quick/tasks/${task.taskId}`))).status).toBe('SUCCESS')
    const aTask=await json(await aa.request.get(`/api/bets/quick/tasks/${task.taskId}`)),bTask=await json(await bb.request.get(`/api/bets/quick/tasks/${task.taskId}`));expect(aTask.orderIds).not.toEqual(bTask.orderIds)
    await json(await aa.request.post('/api/account/order-exports',{data:{exportType:'TABLE',orderIds:[order.id]},headers:{'Idempotency-Key':crypto.randomUUID()}}))
    expect((await json(await aa.request.get('/api/account/membership'))).exportUsed).toBe(1);expect((await json(await bb.request.get('/api/account/membership'))).exportUsed).toBe(0)
    expect((await bb.request.post('/api/account/order-exports',{data:{exportType:'TABLE',orderIds:[order.id]},headers:{'Idempotency-Key':crypto.randomUUID()}})).status()).toBe(404)
    const feedback=await json(await aa.request.post('/api/feedback',{data:{requestId:crypto.randomUUID(),title:'甲私密反馈',body:'乙不可读取',category:'OTHER'}}))
    expect((await bb.request.get(`/api/feedback/${feedback.thread.id}`)).status()).toBe(404)
    expect((await aa.request.get('/api/admin/accounts')).status()).toBe(401)
    await page.goto(`${adminPath}/login`);await page.getByLabel('账号',{exact:true}).fill('admin@example.test');await page.getByLabel('密码',{exact:true}).fill('ChangeAdmin_12345');await page.getByRole('button',{name:'进入系统'}).click();await page.getByRole('button',{name:'会员管理',exact:true}).click()
    await page.getByLabel('搜索会员账号或姓名').fill(a.account);await page.locator('.am-search').getByRole('button',{name:'搜索',exact:true}).click();const row=page.locator(`[data-member-id="${a.id}"]`);await row.getByRole('button',{name:'管理会员',exact:true}).click();const drawer=page.getByRole('dialog',{name:'会员管控',exact:true});await drawer.getByRole('button',{name:'禁止登录',exact:true}).click();const disable=page.getByRole('dialog',{name:'禁止登录',exact:true});await disable.getByLabel('操作原因').fill('验证独立账号停用');await disable.getByRole('button',{name:'确认停用'}).click();await expect(disable).toHaveCount(0)
    expect((await aa.request.get('/api/auth/me')).status()).toBe(401);expect((await bb.request.get('/api/auth/me')).status()).toBe(200)
    await page.setViewportSize({width:390,height:844});await page.screenshot({path:path.resolve('../docs/verification/local-account-admin-mobile.png')});expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBeTruthy()
    await drawer.getByRole('button',{name:'恢复登录',exact:true}).click();const enable=page.getByRole('dialog',{name:'恢复登录',exact:true});await enable.getByLabel('操作原因').fill('验证独立账号恢复');await enable.getByRole('button',{name:'确认启用'}).click();await expect(enable).toHaveCount(0);expect((await aa.request.get('/api/auth/me')).status()).toBe(401)
    await login(aa,a.account,password,'/bet-details');await expect(aa.locator(`[data-order-id="${order.id}"]`)).toBeVisible()
  }finally{await ca.close();await cb.close()}
})

test('mobile pagination, search, remark and organization keep visible account context',async({page})=>{
  await login(page);const rows=[];for(let i=0;i<11;i++)rows.push(await child(page.request,`分页代理${i}`))
  await page.reload();await page.setViewportSize({width:390,height:844});await expect(page.locator('.reward-account')).toHaveCount(10);await page.getByRole('button',{name:'下一页',exact:true}).click();await expect(page.locator('.reward-pagination')).toContainText('2 / 2')
  await page.getByLabel('搜索邀请账号').fill(rows[10].account);await page.locator('.reward-search').getByRole('button',{name:'查找',exact:true}).click();await expect(page.locator('.reward-account')).toHaveCount(1)
  await page.getByRole('button',{name:'备注',exact:true}).click();await page.getByRole('dialog',{name:'编辑备注'}).getByLabel('备注',{exact:true}).fill('手机备注');await page.getByRole('dialog',{name:'编辑备注'}).getByRole('button',{name:'保存'}).click();await expect(page.locator('.reward-account')).toContainText('手机备注')
  await page.screenshot({path:path.resolve('../docs/verification/local-invitations-mobile.png')});expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBeTruthy()
  await page.getByRole('button',{name:'返利管理',exact:true}).click();await expect(page).toHaveURL('/rewards?tab=rebates');await expect(page.locator('.reward-organization')).toContainText(rows[10].account)
  const row=page.locator('.reward-org-node').filter({hasText:rows[10].account});await expect(row.getByRole('spinbutton')).toHaveCount(0);await expect(row.getByRole('button',{name:'保存比例'})).toHaveCount(0);await expect(row.locator('.reward-org-readonly')).toContainText('0.00%')
})
