import {test,expect} from '@playwright/test'
import path from 'node:path'
const a='history-child-a',b='history-child-b',wrap=data=>({code:0,data})
async function json(response){expect(response.ok(),await response.text()).toBeTruthy();return (await response.json()).data}
async function signIn(request,username='demo@example.test',password='ChangeMe_12345'){
  await json(await request.post('/api/auth/access',{data:{accessCode:'local-demo-gate'}}))
  await json(await request.post('/api/auth/login',{data:{username,password}}))
}
async function login(page){await signIn(page.request);await page.goto('/rewards');await expect(page.locator('[data-account="'+a+'"]')).toBeVisible()}
const row=(page,id)=>page.locator('[data-account="'+id+'"]')
const history=page=>page.locator('.invite-order-history')
async function expand(page,id=a){await row(page,id).getByRole('button',{name:'展开详情',exact:true}).click()}
async function capture(page,name){await page.evaluate(()=>window.scrollTo(0,0));await page.screenshot({path:path.resolve('../docs/verification/'+name),fullPage:true})}

test('HTTP history authenticates parent, excludes other partitions and never reveals raw orders',async({page,browser})=>{
  expect((await page.request.get('/api/invites/'+a+'/orders')).status()).toBe(401)
  await signIn(page.request)
  const response=await json(await page.request.get('/api/invites/'+a+'/orders?ownerId='+b+'&days=1'))
  expect(response.account.id).toBe(a);expect(response.items).toHaveLength(30);expect(response.totalCount).toBe(4)
  expect(response.items.reduce((n,item)=>n+item.orderCount,0)).toBe(4)
  expect(response.scope).toMatchObject({timeZone:'Asia/Shanghai',days:30,counted:'ACTIVE_ORDER_RECORDS',sourceCountVerified:false})
  expect(JSON.stringify(response)).not.toMatch(/PRIVATE HISTORY|password|49\.00|order-0/)
  expect((await json(await page.request.get('/api/invites/'+b+'/orders'))).totalCount).toBe(2)
  for(const id of ['demo-account','history-child-grandchild','history-child-deleted','not-found'])expect((await page.request.get('/api/invites/'+id+'/orders')).status()).toBe(404)
  const context=await browser.newContext({baseURL:'http://127.0.0.1:5174'})
  try{
    await signIn(context.request,a+'@example.test','InviteHistory_123')
    expect((await context.request.get('/api/invites/'+b+'/orders')).status()).toBe(404)
    expect((await context.request.get('/api/invites/demo-account/orders')).status()).toBe(404)
    expect((await json(await context.request.get('/api/invites/history-child-grandchild/orders'))).totalCount).toBe(1)
  }finally{await context.close()}
})

test('only one account opens, refresh retains it, desktop and mobile history scroll internally',async({page})=>{
  const errors=[];page.on('pageerror',error=>errors.push(error.message))
  await login(page);await expect(row(page,'demo-account').getByRole('button',{name:'展开详情',exact:true})).toHaveCount(0)
  await expand(page);await expect(history(page).locator('tbody tr')).toHaveCount(30);await expect(history(page).locator('.invite-orders-total b')).toHaveText('4笔')
  const trigger=row(page,a).getByRole('button',{name:'收起详情',exact:true});await expect(trigger).toHaveAttribute('aria-expanded','true');await expect(trigger).toHaveAttribute('aria-controls','invite-orders-'+a)
  const result=await json(await page.request.get('/api/invites/'+a+'/orders'));expect(await history(page).locator('tbody tr').evaluateAll(els=>els.map(e=>e.dataset.businessDate))).toEqual(result.items.map(item=>item.businessDate))
  await capture(page,'local-invitation-orders-desktop.png')
  await page.locator('.reward-search').getByRole('button',{name:'刷新',exact:true}).click();await expect(trigger).toHaveAttribute('aria-expanded','true');await expect(history(page).locator('.invite-orders-total b')).toHaveText('4笔')
  await expand(page,b);await expect(history(page)).toHaveCount(1);await expect(history(page)).toContainText(b+'@example.test');await expect(history(page).locator('.invite-orders-total b')).toHaveText('2笔');await expect(row(page,a).getByRole('button',{name:'展开详情',exact:true})).toBeVisible()
  await page.setViewportSize({width:390,height:844});await expect(page.locator('html')).toHaveJSProperty('scrollWidth',390)
  const scroll=history(page).locator('.invite-orders-scroll');expect(await scroll.evaluate(el=>el.scrollWidth>el.clientWidth&&el.scrollHeight>el.clientHeight)).toBe(true)
  await capture(page,'local-invitation-orders-mobile.png')
  await scroll.evaluate(el=>{el.scrollLeft=el.scrollWidth;el.scrollTop=el.scrollHeight});await expect(history(page).locator('tbody tr').last()).toBeVisible()
  await history(page).screenshot({path:path.resolve('../docs/verification/local-invitation-orders-mobile-scrolled.png')})
  await row(page,b).getByRole('button',{name:'收起详情',exact:true}).click();await expect(history(page)).toHaveCount(0)
  expect(errors).toEqual([])
})

test('first failure never displays false zero rows; retry and malformed refresh preserve a valid snapshot',async({page})=>{
  await login(page);const result=await json(await page.request.get('/api/invites/'+a+'/orders'));let phase=0
  await page.route('**/api/invites/'+a+'/orders',route=>phase===0?route.fulfill({status:503,json:{code:'TEST',message:'统计暂不可用'}}):route.fulfill({json:wrap(phase===2?{...result,totalCount:result.totalCount+1}:result)}))
  await expand(page);await expect(history(page).getByRole('alert')).toContainText('统计暂不可用');await expect(history(page).locator('tbody tr')).toHaveCount(0);await expect(history(page).locator('.invite-orders-total b')).toHaveText('—笔')
  phase=1;await history(page).getByRole('button',{name:'重试',exact:true}).click();await expect(history(page).locator('tbody tr')).toHaveCount(30)
  phase=2;await page.locator('.reward-search').getByRole('button',{name:'刷新',exact:true}).click();await expect(history(page).getByRole('alert')).toContainText('已有记录已保留');await expect(history(page).locator('.invite-orders-total b')).toHaveText('4笔')
  await capture(page,'local-invitation-orders-refresh-error.png')
  phase=1;await history(page).getByRole('button',{name:'重试',exact:true}).click();await expect(history(page).getByRole('alert')).toHaveCount(0)
})

test('late read for collapsed account cannot overwrite the newly opened account or survive filtering and tab switch',async({page})=>{
  await login(page);const result=await json(await page.request.get('/api/invites/'+a+'/orders'));let release,started=false
  await page.route('**/api/invites/'+a+'/orders',async route=>{started=true;await new Promise(resolve=>release=resolve);await route.fulfill({json:wrap(result)}).catch(()=>{})})
  await expand(page);await expect.poll(()=>started).toBe(true);await expect(history(page).getByRole('status')).toContainText('正在读取');await expect(history(page).locator('tbody tr')).toHaveCount(0)
  await expand(page,b);await expect(history(page)).toContainText(b+'@example.test');await expect(history(page).locator('.invite-orders-total b')).toHaveText('2笔');release()
  await expect(history(page)).not.toContainText(a+'@example.test')
  await page.getByLabel('搜索邀请账号').fill('no-account-matches');await page.locator('.reward-search').getByRole('button',{name:'查找',exact:true}).click();await expect(history(page)).toHaveCount(0)
  await page.locator('.reward-search').getByRole('button',{name:'刷新',exact:true}).click();await expect(row(page,b).getByRole('button',{name:'收起详情',exact:true})).toBeVisible();await expect(history(page).locator('tbody tr')).toHaveCount(30)
  await page.getByRole('button',{name:'返利管理',exact:true}).click();await expect(history(page)).toHaveCount(0)
  await page.getByRole('button',{name:'邀请注册',exact:true}).click();await expect(row(page,b).getByRole('button',{name:'展开详情',exact:true})).toBeVisible();await expect(history(page)).toHaveCount(0)
})

test('15 second timeout can retry and an identity switch clears the open child history',async({page})=>{
  await login(page);await page.clock.install();let release,started=false
  await page.route('**/api/invites/'+a+'/orders',async route=>{started=true;await new Promise(resolve=>release=resolve);await route.abort().catch(()=>{})})
  await expand(page);await expect.poll(()=>started).toBe(true);await page.clock.fastForward(15001);await expect(history(page).getByRole('alert')).toContainText('读取超时');await expect(history(page).locator('tbody tr')).toHaveCount(0)
  release();await page.unroute('**/api/invites/'+a+'/orders');await history(page).getByRole('button',{name:'重试',exact:true}).click();await expect(history(page).locator('.invite-orders-total b')).toHaveText('4笔')
  await signIn(page.request,a+'@example.test','InviteHistory_123');const me=await json(await page.request.get('/api/auth/me'))
  await page.evaluate(async account=>{const state=await import('/src/state/account.js');state.setAccount(account)},me)
  await expect(history(page)).toHaveCount(0);await expect(row(page,'history-child-grandchild')).toBeVisible();await expect(row(page,b)).toHaveCount(0)
  await expand(page,'history-child-grandchild');await expect(history(page).locator('.invite-orders-total b')).toHaveText('1笔')
})
