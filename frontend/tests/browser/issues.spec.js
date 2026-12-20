import { test, expect } from '@playwright/test'
import path from 'node:path'

const errors=new WeakMap()
test.beforeEach(({page})=>{const list=[];errors.set(page,list);page.on('pageerror',e=>list.push(e.message))})
test.afterEach(({page})=>expect(errors.get(page)).toEqual([]))
async function login(page,expectedRows=20){
  await page.goto('/issues')
  await page.getByLabel('access',{exact:true}).fill('local-demo-gate')
  await page.getByRole('button',{name:'下一步',exact:true}).click()
  await page.getByLabel('账号',{exact:true}).fill('demo@example.test')
  await page.getByLabel('密码',{exact:true}).fill('ChangeMe_12345')
  await page.getByRole('button',{name:'登录',exact:true}).click()
  await expect(page).toHaveURL('/issues')
  await expect(page.locator('.issues-table tbody tr')).toHaveCount(expectedRows)
}
async function read(response){expect(response.ok(),await response.text()).toBeTruthy();return (await response.json()).data}
const history=page=>page.locator('.issues-history')
const row=(page,issue)=>page.locator(`[data-issue="${issue}"]`)
const time=page=>page.getByLabel('我的每日开盘时间',{exact:true})
const save=page=>page.getByRole('button',{name:'保存时间',exact:true})
const switchTo=(page,name)=>page.getByRole('group',{name:'选择开奖彩种'}).getByRole('button',{name,exact:true}).click()

test('paged imported history, source-shaped counts and independent Hong Kong selection',async({page})=>{
  expect((await page.request.get('/api/issues')).status()).toBe(401)
  await login(page)
  await expect(history(page).locator('th')).toHaveText(['期号','注单','状态','时间安排','开奖结果'])
  await expect(row(page,'2026012').locator('.issues-count')).toHaveText('3注')
  await expect(row(page,'2026012').locator('.issues-status')).toHaveText('开盘')
  await expect(row(page,'2026011').locator('.issues-status')).toHaveText('关盘')
  await expect(row(page,'2026010').locator('.issues-status')).toHaveText('已结算')
  await expect(row(page,'2026001').locator('.issues-ball small')).toHaveText(Array(7).fill('蛇'))
  await expect(save(page)).toBeDisabled()
  await page.screenshot({path:path.resolve('../docs/verification/local-issues-desktop.png'),fullPage:true})
  const ids=await history(page).locator('tbody tr').evaluateAll(nodes=>nodes.map(n=>n.dataset.issue))
  await history(page).getByRole('button',{name:'下一页',exact:true}).click()
  await expect(history(page).locator('tbody tr')).toHaveCount(5)
  await expect(history(page).locator('footer')).toContainText('第 2 页 · 共 25 条记录')
  const older=await history(page).locator('tbody tr').evaluateAll(nodes=>nodes.map(n=>n.dataset.issue))
  expect(older.some(id=>ids.includes(id))).toBe(false)
  await expect(history(page).getByRole('button',{name:'下一页',exact:true})).toBeDisabled()
  await switchTo(page,'香港')
  await expect(history(page).locator('tbody tr')).toHaveCount(3)
  await expect(history(page).locator('h1')).toHaveText('香港开奖记录')
  await expect(history(page).locator('footer')).toContainText('第 1 页')
  await expect(time(page)).toBeDisabled();await expect(save(page)).toHaveCount(0)
  await expect(page.locator('.issue-strip .lottery-tabs button.active')).toHaveText('澳门')
  await expect(page.locator('.issue-view>b')).toHaveText('2026012')
  await expect(page.locator('.issues-draw-time')).toContainText('21:30:00')
})

test('draw-changed SSE reloads the shared issue snapshot in the application shell',async({page})=>{
  let issueReads=0
  await page.route('**/api/current-issue?lotteryCode=MACAU',async route=>{
    const response=await route.fetch(),payload=await response.json()
    issueReads++
    if(issueReads>1){payload.data.current='2099999';payload.data.issueNumber='2099999'}
    await route.fulfill({response,body:JSON.stringify(payload)})
  })
  await page.route('**/api/current-issue/events',route=>route.fulfill({status:200,headers:{'content-type':'text/event-stream; charset=utf-8','cache-control':'no-cache'},body:'event: ready\nid: initial\ndata: {"revision":"initial"}\n\nevent: draw-changed\nid: changed\ndata: {"revision":"changed"}\n\n'}))
  await login(page)
  await expect.poll(()=>issueReads).toBeGreaterThan(1)
  await expect(page.locator('.issue-view>b')).toHaveText('2099999')
})

test('seconds preference persists, inherits to Hong Kong, and never rewrites imported arrangements',async({page})=>{
  await login(page)
  const before=await read(await page.request.get('/api/issues?lotteryCode=MACAU'))
  await time(page).fill('16:25:37');await save(page).click()
  await expect(page.locator('.issues-success')).toContainText('自动开盘尚未接入')
  await expect(save(page)).toBeDisabled()
  const setting=await read(await page.request.get('/api/issue-settings/MACAU'))
  expect(setting.openTime).toBe('16:25:37');expect(setting.currentOpenTime).toBe('16:45:20')
  const after=await read(await page.request.get('/api/issues?lotteryCode=MACAU'))
  expect(after.items).toEqual(before.items)
  await page.reload();await expect(time(page)).toHaveValue('16:25:37')
  await switchTo(page,'香港');await expect(time(page)).toHaveValue('16:25:37')
  expect((await page.request.put('/api/issue-settings/HONG_KONG',{data:{openTime:'10:00:00'}})).status()).toBe(422)
  await switchTo(page,'澳门');await expect(time(page)).toBeEnabled()
  await time(page).fill('');await expect(save(page)).toBeDisabled()
  const invalid=await page.request.put('/api/issue-settings/MACAU',{data:{openTime:'25:00:00'}})
  expect(invalid.status()).toBe(422)
})

test('status polling preserves nonzero counts and unsaved edits; 30 seconds reloads complete counts',async({page})=>{
  await page.clock.install({time:new Date('2026-11-24T00:00:00Z')})
  await page.clock.pauseAt(new Date('2026-11-24T00:00:01Z'))
  await login(page)
  let full=0,status=0
  page.on('request',r=>{if(r.url().includes('/api/issues?'))full++;if(r.url().includes('/api/issues/status?'))status++})
  await time(page).fill('12:34:56')
  const observed=page.waitForResponse(r=>r.url().includes('/api/issues/status?'))
  const settingRead=page.waitForResponse(r=>r.url().endsWith('/api/issue-settings/MACAU'))
  await page.clock.runFor(5100)
  await Promise.all([(await observed).finished(),(await settingRead).finished()])
  await expect(row(page,'2026012').locator('.issues-count')).toHaveText('3注')
  await expect(time(page)).toHaveValue('12:34:56');expect(status).toBeGreaterThan(0);expect(full).toBe(0)
  // Move the freshness deadline without fast-forwarding a live request's timeout.
  // A changed full response proves the table reloads, rather than merely making a request.
  await page.route('**/api/issues?*',async route=>{
    const response=await route.fetch(),body=await response.json()
    body.data.items.find(item=>item.issueNumber==='2026012').betCount=4
    await route.fulfill({response,json:body})
  })
  await page.clock.setSystemTime(new Date('2026-11-24T00:00:36Z'))
  const nextFull=page.waitForResponse(r=>r.url().includes('/api/issues?'))
  await page.clock.runFor(5100);await (await nextFull).finished()
  expect(full).toBeGreaterThan(0)
  await expect(time(page)).toHaveValue('12:34:56')
  await expect(row(page,'2026012').locator('.issues-count')).toHaveText('4注')
  await expect(page.locator('.issues-error')).toHaveCount(0)
})

test('concurrent preference change requires review; lost success response is resolved by readback',async({page})=>{
  await login(page)
  await time(page).fill('12:15:36')
  const old=await read(await page.request.get('/api/issue-settings/MACAU'))
  await read(await page.request.put('/api/issue-settings/MACAU',{data:{openTime:'13:45:00',expectedRevision:old.revision}}))
  await save(page).click()
  await expect(page.locator('.issues-error')).toContainText('开盘时间设置已变化')
  await expect(time(page)).toHaveValue('12:15:36')
  await save(page).click();await expect(page.locator('.issues-success')).toContainText('已保存')
  let writes=0
  await page.route('**/api/issue-settings/MACAU',async route=>{
    if(route.request().method()!=='PUT')return route.continue()
    writes++;const response=await route.fetch();expect(response.ok()).toBeTruthy();await route.abort('failed')
  })
  await time(page).fill('14:22:11');await save(page).click()
  await expect(page.locator('.issues-success')).toContainText('已保存')
  await expect(save(page)).toBeDisabled();expect(writes).toBe(1)
  expect((await read(await page.request.get('/api/issue-settings/MACAU'))).openTime).toBe('14:22:11')
})

test('delayed old market response never replaces new market and read errors can retry',async({page})=>{
  await login(page)
  let releaseOld,markStarted,releaseNew,markNewStarted
  const released=new Promise(resolve=>{releaseOld=resolve}),started=new Promise(resolve=>{markStarted=resolve})
  const nextReleased=new Promise(resolve=>{releaseNew=resolve}),nextStarted=new Promise(resolve=>{markNewStarted=resolve})
  let delayed=false
  await page.route('**/api/issues?*',async route=>{
    if(!delayed){delayed=true;const response=await route.fetch();markStarted();await released;try{await route.fulfill({response})}catch(_){} }
    else if(route.request().url().includes('lotteryCode=HONGKONG')){
      const response=await route.fetch();markNewStarted();await nextReleased;await route.fulfill({response})
    }
    else await route.continue()
  })
  await page.getByRole('button',{name:'刷新',exact:true}).click();await started
  await switchTo(page,'香港');await nextStarted
  await expect(history(page).locator('h1')).toHaveText('澳门开奖记录')
  await expect(row(page,'2026012')).toHaveCount(1)
  await expect(page.locator('.issues-refreshing')).toHaveText('正在更新 香港 数据…')
  releaseNew();await expect(history(page).locator('tbody tr')).toHaveCount(3)
  releaseOld();await expect(history(page).locator('h1')).toHaveText('香港开奖记录')
  await expect(row(page,'2026003')).toHaveCount(1);await expect(row(page,'2026012')).toHaveCount(0)
  await page.unroute('**/api/issues?*')
  await page.route('**/api/issues?*',route=>route.abort('failed'),{times:1})
  await switchTo(page,'澳门');await expect(page.locator('.issues-error')).toBeVisible()
  await expect(history(page).locator('h1')).toHaveText('香港开奖记录')
  await expect(history(page).locator('tbody tr')).toHaveCount(3)
  await page.getByRole('button',{name:'重新加载',exact:true}).click()
  await expect(history(page).locator('tbody tr')).toHaveCount(20)
})

test('mobile issue cards fit the viewport and sidebar navigation preserves chosen salesperson',async({page})=>{
  await login(page);await page.setViewportSize({width:390,height:844})
  await expect(page.locator('html')).toHaveJSProperty('scrollWidth',390)
  expect(await row(page,'2026012').evaluate(e=>getComputedStyle(e).display)).toBe('grid')
  await page.screenshot({path:path.resolve('../docs/verification/local-issues-mobile.png'),fullPage:true})
  await page.getByLabel('搜索业务员',{exact:true}).fill('开奖验收')
  await expect(page.locator('.shared-sales-list article')).toHaveCount(1)
  await page.locator('.salesperson-select').filter({hasText:'开奖验收业务员'}).click()
  await expect(page).toHaveURL('/sales')
  await expect(page.locator('.salesperson.selected')).toContainText('开奖验收业务员')
})

test('API role checks cannot be bypassed through status or settings paths',async({page})=>{
  for(const token of ['issues-staff-session','issues-admin-session']){
    for(const endpoint of ['/api/issues','/api/issues/status','/api/issue-settings/MACAU']){
      expect((await page.request.get(endpoint,{headers:{Authorization:'Bearer '+token}})).status()).toBe(403)
    }
    expect((await page.request.put('/api/issue-settings/MACAU',{headers:{Authorization:'Bearer '+token},data:{openTime:'10:00:00'}})).status()).toBe(403)
  }
  expect((await page.request.get('/api/issues',{headers:{Authorization:'Bearer issues-super-session'}})).status()).toBe(200)
})

test('desktop issue history matches the live source card geometry',async({page})=>{
  await page.setViewportSize({width:1579,height:901})
  await page.route('**/api/issues?*',async route=>{
    const url=new URL(route.request().url())
    if(url.pathname!=='/api/issues')return route.continue()
    const response=await route.fetch(),body=await response.json()
    body.data.items=body.data.items.slice(0,4)
    body.data.total=4
    await route.fulfill({response,json:body})
  })
  await login(page,4)
  const geometry=await page.evaluate(()=>{
    const selectors=['.issues-command','.issues-history','.issues-history>header','.issues-table-scroll','.issues-history>footer']
    return Object.fromEntries(selectors.map(selector=>{
      const element=document.querySelector(selector)
      const r=element.getBoundingClientRect()
      return [selector,{x:r.x,y:r.y,width:r.width,height:r.height}]
    }))
  })
  const source={
    '.issues-command':{x:274,y:125,width:1281,height:106},
    '.issues-history':{x:274,y:247,width:1281,height:496},
    '.issues-history>header':{x:275,y:248,width:1279,height:74},
    '.issues-table-scroll':{x:275,y:322,width:1279,height:362},
    '.issues-history>footer':{x:275,y:684,width:1279,height:58}
  }
  for(const selector of Object.keys(source))for(const [dimension,expected] of Object.entries(source[selector])){
    expect(Math.abs(geometry[selector][dimension]-expected),`${selector} ${dimension}`).toBeLessThanOrEqual(1)
  }
  await page.screenshot({path:path.resolve('../docs/verification/local-issues-source-desktop-2026-11-26.png'),fullPage:true})
})
