import { test, expect } from '@playwright/test'
const { adminEntryPaths } = require('./adminEntryPaths')
const { admin: ADMIN_ENTRY, ledger: LEDGER_ENTRY } = adminEntryPaths()
import path from 'node:path'
import { adminPaths } from './adminEntryPaths'
const { admin: ADMIN_ENTRY, ledger: LEDGER_ENTRY } = adminPaths()
const adminPath=ADMIN_ENTRY
const apiPath='/api/admin/announcements'
const screenshots=path.resolve('../docs/verification')
const png=Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aX1sAAAAASUVORK5CYII=','base64')
const noticeInput=(title,extra={})=>({title,body:'第一段：系统维护通知。\n第二段：关闭公告不代表已阅读。 <script>alert(1)</script> 😀',kind:'MAINTENANCE',audience:'SELECTED',recipients:['user:demo-account'],reminder:'ONCE',startsAt:new Date(Date.now()-60000).toISOString(),endsAt:null,images:[],...extra})
async function loginUser(page){
  await page.goto('/subscription');await page.getByLabel('access',{exact:true}).fill('local-demo-gate');await page.getByRole('button',{name:'下一步',exact:true}).click();await page.getByLabel('账号',{exact:true}).fill('demo@example.test');await page.getByLabel('密码',{exact:true}).fill('ChangeMe_12345');await page.getByRole('button',{name:'登录',exact:true}).click();await expect(page).toHaveURL('/subscription')
}
async function loginAdmin(page){
  await page.goto(`${adminPath}/login`);await page.getByLabel('账号',{exact:true}).fill('admin@example.test');await page.getByLabel('密码',{exact:true}).fill('ChangeAdmin_12345');await page.getByRole('button',{name:'进入系统',exact:true}).click();await page.getByRole('button',{name:'公告管理',exact:true}).click();await expect(page.locator('.announcement-admin')).toBeVisible()
}
async function write(request,method,url,data,key=crypto.randomUUID()){
  const response=await request.fetch(url,{method,data,headers:{'Idempotency-Key':key}});expect(response.ok(),await response.text()).toBeTruthy();return (await response.json()).data
}
async function createPublished(request,title,extra={}){
  const saved=await write(request,'POST',apiPath,noticeInput(title,extra));return write(request,'POST',`${apiPath}/${saved.item.id}/publish`,{revision:saved.item.revision})
}
async function remove(request,id){
  const response=await request.get(`${apiPath}/${id}`);if(response.status()===404)return;const data=(await response.json()).data;await write(request,'DELETE',`${apiPath}/${id}?revision=${data.item.revision}`)
}
test('draft, publish, close, confirm and independent receipt readback on mobile',async({page,browser})=>{
  await loginAdmin(page);const userContext=await browser.newContext({viewport:{width:390,height:844},baseURL:'http://127.0.0.1:5174',timezoneId:'Asia/Shanghai',locale:'zh-CN'});const user=await userContext.newPage();let id
  try{
    await loginUser(user);const publicList=(await (await user.request.get('/api/announcements')).json()).data;expect(Object.keys(publicList).sort()).toEqual(['items','page','total']);await user.getByRole('button',{name:'公告',exact:true}).click();await expect(user.getByText('暂无公告',{exact:true})).toBeVisible();await user.getByRole('button',{name:'关闭公告',exact:true}).click()
    expect((await user.request.get(apiPath)).status()).toBe(401)
    await page.getByRole('button',{name:'＋ 新建公告',exact:true}).click();await page.getByLabel('公告标题',{exact:true}).fill('浏览器维护通知');await page.getByLabel('公告正文（文字或图片至少填写一项）',{exact:true}).fill(noticeInput('').body)
    await page.getByRole('combobox',{name:'接收范围',exact:true}).selectOption('SELECTED');await page.getByLabel('demo@example.test · 演示账号',{exact:true}).check()
    const saved=page.waitForResponse(r=>r.url().endsWith(apiPath)&&r.request().method()==='POST');await page.getByRole('button',{name:'保存草稿',exact:true}).click();id=(await (await saved).json()).data.item.id
    await expect(page.getByText('草稿已保存，尚未发布',{exact:true})).toBeVisible();expect((await (await user.request.get('/api/announcements')).json()).data.total).toBe(0)
    await page.getByRole('button',{name:'核对并发布',exact:true}).click();const confirmation=page.getByRole('dialog',{name:'确认发布公告',exact:true});await expect(confirmation).toContainText('指定 1 个账号');await confirmation.getByRole('button',{name:'返回修改',exact:true}).click();expect((await (await user.request.get('/api/announcements')).json()).data.total).toBe(0)
    await page.getByRole('button',{name:'核对并发布',exact:true}).click();await confirmation.getByRole('button',{name:'确认发布',exact:true}).click();await expect(page.getByText('公告已发布，将按设置的时间生效',{exact:true})).toBeVisible()
    await user.reload();const dialog=user.getByRole('dialog',{name:'浏览器维护通知',exact:true});await expect(dialog).toBeVisible();await expect(dialog.locator('article')).toContainText('<script>alert(1)</script>');await expect(dialog.locator('script')).toHaveCount(0)
    await user.screenshot({path:path.join(screenshots,'local-announcement-mobile.png')});await user.getByRole('button',{name:'关闭公告',exact:true}).click()
    let receipts=(await (await page.request.get(`${apiPath}/${id}/receipts`)).json()).data;expect(receipts.items[0].firstShownAt).toBeTruthy();expect(receipts.items[0].readAt).toBeNull()
    await user.getByRole('button',{name:'公告',exact:true}).click();await user.getByRole('button',{name:/浏览器维护通知/}).click();await dialog.getByRole('button',{name:'我已阅读',exact:true}).click();await expect(dialog).toHaveCount(0)
    receipts=(await (await page.request.get(`${apiPath}/${id}/receipts`)).json()).data;expect(receipts.items[0].readAt).toBeTruthy()
    await page.locator('tr').filter({hasText:'浏览器维护通知'}).getByRole('button',{name:'阅读回执',exact:true}).click();await expect(page.getByRole('dialog',{name:'阅读回执',exact:true})).toContainText('demo@example.test');await page.screenshot({path:path.join(screenshots,'local-announcement-receipts.png')})
    await user.reload();await expect(user.getByRole('dialog')).toHaveCount(0);expect(await user.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBeTruthy()
  }finally{if(id)await remove(page.request,id);await userContext.close()}
})
test('private image access, withdrawal and permanent deletion invalidate open content',async({page,browser})=>{
  await loginAdmin(page);const userContext=await browser.newContext({baseURL:'http://127.0.0.1:5174'});const user=await userContext.newPage();let id
  try{
    const data=await createPublished(page.request,'图片撤回验证',{body:'',images:[{name:'proof.png',contentType:'image/png',data:png.toString('base64')}]});id=data.item.id;const imageId=data.images[0].id
    await loginUser(user);await expect(user.getByRole('dialog',{name:'图片撤回验证',exact:true})).toBeVisible();const image=user.locator('.announcement-body img');await expect(image).toBeVisible();await expect.poll(()=>image.evaluate(el=>el.complete&&el.naturalWidth===1)).toBeTruthy()
    const url=`/api/announcements/${id}/images/${imageId}`;const file=await user.request.get(url);expect(file.status()).toBe(200);expect(await file.body()).toEqual(png);expect(file.headers()['cache-control']).toContain('no-store')
    const anonymous=await browser.newContext({baseURL:'http://127.0.0.1:5174'});expect((await anonymous.request.get(url)).status()).toBe(401);await anonymous.close()
    await page.getByRole('button',{name:'刷新',exact:true}).click();const row=page.locator('tr').filter({hasText:'图片撤回验证'});await row.getByRole('button',{name:'撤回',exact:true}).click();await page.getByRole('dialog',{name:'撤回公告',exact:true}).getByRole('button',{name:'确认撤回',exact:true}).click();await expect(page.getByText('公告已撤回',{exact:true})).toBeVisible()
    expect((await user.request.get(url)).status()).toBe(404);await user.evaluate(()=>window.dispatchEvent(new Event('dfh:refresh')));await expect(user.getByRole('dialog',{name:'图片撤回验证',exact:true})).toHaveCount(0);await expect(user.locator('.announcement-body img')).toHaveCount(0)
    await row.getByRole('button',{name:'永久删除',exact:true}).click();await page.getByRole('dialog',{name:'永久删除公告',exact:true}).getByRole('button',{name:'确认永久删除',exact:true}).click();await expect(page.getByText('公告正文、图片、接收名单和阅读记录已删除',{exact:true})).toBeVisible();expect((await page.request.get(`${apiPath}/${id}`)).status()).toBe(404)
  }finally{if(id)await remove(page.request,id);await userContext.close()}
})
test('lost draft response retries one write and LOGIN reminder restarts only after login',async({page,browser})=>{
  await loginAdmin(page);const userContext=await browser.newContext({baseURL:'http://127.0.0.1:5174'});const user=await userContext.newPage();let id;let intercepted=false
  try{
    await page.route('**/api/admin/announcements',async route=>{if(route.request().method()==='POST'&&!intercepted){intercepted=true;const response=await route.fetch();id=(await response.json()).data.item.id;await route.abort('failed')}else await route.continue()})
    await page.getByRole('button',{name:'＋ 新建公告',exact:true}).click();await page.getByLabel('公告标题',{exact:true}).fill('重登提醒');await page.getByLabel('公告正文（文字或图片至少填写一项）',{exact:true}).fill('每次登录确认一次');await page.getByRole('combobox',{name:'提醒方式',exact:true}).selectOption('LOGIN');await page.getByRole('combobox',{name:'接收范围',exact:true}).selectOption('SELECTED');await page.getByLabel('demo@example.test · 演示账号',{exact:true}).check();await page.getByLabel('上传公告图片').setInputFiles({name:'retry.png',mimeType:'image/png',buffer:png})
    await page.getByRole('button',{name:'保存草稿',exact:true}).click();await expect(page.locator('.ann-editor .ann-error')).toBeVisible();await page.getByRole('button',{name:'保存草稿',exact:true}).click();await expect(page.getByText('草稿已保存，尚未发布',{exact:true})).toBeVisible();const list=(await (await page.request.get(apiPath)).json()).data;expect(list.items.filter(row=>row.title==='重登提醒')).toHaveLength(1)
    await page.getByRole('button',{name:'核对并发布',exact:true}).click();await page.getByRole('dialog',{name:'确认发布公告',exact:true}).getByRole('button',{name:'确认发布',exact:true}).click();await expect(page.getByText('公告已发布，将按设置的时间生效',{exact:true})).toBeVisible()
    await loginUser(user);await expect(user.getByRole('dialog',{name:'重登提醒',exact:true})).toBeVisible();let failedRead=false;await user.route(`**/api/announcements/${id}/read`,async route=>{if(!failedRead){failedRead=true;await route.fulfill({status:503,contentType:'application/json',body:JSON.stringify({code:'UNAVAILABLE',message:'测试暂时不可用'})})}else await route.continue()})
    await user.getByRole('button',{name:'我已阅读',exact:true}).click();await expect(user.getByRole('alert')).toContainText('测试暂时不可用');await expect(user.getByRole('dialog',{name:'重登提醒',exact:true})).toBeVisible();await user.getByRole('button',{name:'重试',exact:true}).click();await expect(user.getByRole('dialog')).toHaveCount(0);await user.reload();await expect(user.getByRole('dialog')).toHaveCount(0)
    await user.request.post('/api/auth/logout',{data:{}});await loginUser(user);await expect(user.getByRole('dialog',{name:'重登提醒',exact:true})).toBeVisible()
  }finally{await page.unroute('**/api/admin/announcements');if(id)await remove(page.request,id);await userContext.close()}
})
test('history pages and manager recipient search preserve distinct announcement rows',async({page,browser})=>{
    await loginAdmin(page);const ids=[];const userContext=await browser.newContext({baseURL:'http://127.0.0.1:5174'});const user=await userContext.newPage()
  try{
    for(let i=0;i<21;i++){const data=await createPublished(page.request,`分页公告 ${String(i).padStart(2,'0')}`);ids.push(data.item.id)}
    expect((await (await page.request.get(apiPath)).json()).data.pageSize).toBe(20)
    await loginUser(user);await user.getByRole('button',{name:'关闭公告',exact:true}).click();await user.getByRole('button',{name:'公告',exact:true}).click();await expect(user.locator('.announcement-row')).toHaveCount(20);await user.getByRole('button',{name:'下一页',exact:true}).click();await expect(user.locator('.announcement-row')).toHaveCount(1);await user.getByRole('button',{name:'上一页',exact:true}).click();await expect(user.locator('.announcement-row')).toHaveCount(20)
    await page.getByRole('button',{name:'刷新',exact:true}).click();await page.setViewportSize({width:390,height:844});await page.screenshot({path:path.join(screenshots,'local-announcement-admin-mobile.png')});expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBeTruthy()
    await page.getByRole('button',{name:'＋ 新建公告',exact:true}).click();await page.getByRole('combobox',{name:'接收范围',exact:true}).selectOption('FILTER');await page.getByRole('combobox',{name:'会员状态',exact:true}).selectOption('PAID');await page.getByRole('button',{name:'查询接收范围',exact:true}).click();await expect(page.getByText('筛选 0 个账号（发布时固定名单）',{exact:true})).toBeVisible()
  }finally{for(const id of ids)await remove(page.request,id);await userContext.close()}
})
test('HTTP guards and stale writes reject without publishing or duplicating content',async({page,browser})=>{
  await loginAdmin(page);const userContext=await browser.newContext({baseURL:'http://127.0.0.1:5174'});const user=await userContext.newPage();let id
  try{
    await loginUser(user)
    expect((await user.request.post(apiPath,{data:noticeInput('denied')})).status()).toBe(401)
    expect((await user.request.get('/api/admin/announcement-inbox')).status()).toBe(401)
    const input=noticeInput('HTTP冲突验证'),key=crypto.randomUUID();const created=await write(page.request,'POST',apiPath,input,key);id=created.item.id
    expect((await write(page.request,'POST',apiPath,input,key)).item.id).toBe(id)
    expect((await page.request.post(apiPath,{data:{...input,title:'different'},headers:{'Idempotency-Key':key}})).status()).toBe(409)
    expect((await page.request.post(`${apiPath}/${id}/publish`,{data:{revision:0},headers:{'Idempotency-Key':crypto.randomUUID()}})).status()).toBe(409)
    expect((await user.request.get(`/api/announcements/${id}`)).status()).toBe(404)
    expect((await page.request.get(`${apiPath}?page=0`)).status()).toBe(422)
    expect((await page.request.post(apiPath,{data:{...input,images:[{name:'x.png',contentType:'image/png',data:Buffer.from('<script/>').toString('base64')}]},headers:{'Idempotency-Key':crypto.randomUUID()}})).status()).toBe(422)
    const published=await write(page.request,'POST',`${apiPath}/${id}/publish`,{revision:1});expect(published.item.state).toBe('PUBLISHED')
    const before=(await (await page.request.get(`${apiPath}/${id}`)).json()).data
    expect((await page.request.put(`${apiPath}/${id}`,{data:{...input,revision:2},headers:{'Idempotency-Key':crypto.randomUUID()}})).status()).toBe(409)
    expect((await (await page.request.get(`${apiPath}/${id}`)).json()).data).toEqual(before)
  }finally{if(id)await remove(page.request,id);await userContext.close()}
})
