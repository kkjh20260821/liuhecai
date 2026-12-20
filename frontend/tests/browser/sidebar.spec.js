import { test, expect } from '@playwright/test'
import path from 'node:path'

const captured = new WeakMap()
test.beforeEach(({page})=>{const errors=[];captured.set(page,errors);page.on('pageerror',e=>errors.push(e.message))})
test.afterEach(({page})=>expect(captured.get(page)).toEqual([]))
async function login(page,target='/sales'){
  await page.goto(target)
  await page.getByLabel('access',{exact:true}).fill('local-demo-gate')
  await page.getByRole('button',{name:'下一步',exact:true}).click()
  await page.getByLabel('账号',{exact:true}).fill('demo@example.test')
  await page.getByLabel('密码',{exact:true}).fill('ChangeMe_12345')
  await page.getByRole('button',{name:'登录',exact:true}).click()
  await expect(page).toHaveURL(target)
  await expect(person(page,'manager')).toBeVisible()
}
async function data(response){expect(response.ok(),await response.text()).toBeTruthy();return (await response.json()).data}
const person=(page,id)=>page.locator(`.salesperson[data-person-id="${id}"]`)
const menu=page=>page.getByRole('menu',{name:/操作$/})
async function openMenu(page,id){await person(page,id).getByRole('button',{name:/^打开/}).click();await expect(menu(page)).toBeVisible()}
async function createPerson(page,name){
  const manager=await data(await page.request.get('/api/salespersons/manager-replenishment/current'))
  return data(await page.request.post('/api/salespersons',{data:{name,shareRate:'0',playConfigs:manager.playConfigs,rules:[]}}))
}

test('selection follows the account across pages, reloads, and edit-menu navigation',async({page})=>{
  await login(page,'/sales?salesperson=1')
  await expect(person(page,'1')).toHaveClass(/selected/)
  await page.getByRole('navigation',{name:'主导航'}).getByRole('link',{name:'开奖数据'}).click()
  await expect(page).toHaveURL('/issues')
  await expect(page.locator('.issues-page')).toBeVisible()
  await expect(person(page,'1')).toHaveClass(/selected/)
  await openMenu(page,'2')
  await expect(person(page,'1')).toHaveClass(/selected/)
  await menu(page).getByRole('menuitem',{name:'修改资料'}).click()
  await expect(page).toHaveURL('/sales/add?edit=2')
  await expect(page.getByRole('heading',{name:'修改业务员',exact:true})).toBeVisible()
  await person(page,'2').getByRole('button',{name:/^进入/}).click()
  await expect(page).toHaveURL('/sales');await expect(person(page,'2')).toHaveClass(/selected/)
  await page.reload();await expect(person(page,'2')).toHaveClass(/selected/)
  await page.getByRole('link',{name:/添加业务员/}).click()
  await expect(page.getByRole('heading',{name:'添加业务员',exact:true})).toBeVisible()
  await expect(person(page,'2')).toHaveClass(/selected/)
  await expect(page.locator('html')).toHaveJSProperty('scrollWidth',1440)
  await page.screenshot({path:path.resolve('../docs/verification/local-sidebar-form.png'),fullPage:false})
})

test('delete cancellation sends nothing; lost success is read back and history survives',async({page})=>{
  await login(page)
  const created=await createPerson(page,'侧栏删除验收')
  const id=created.profile?.id||created.id
  const issue=await data(await page.request.get('/api/current-issue?lotteryCode=MACAU'))
  const placed=await data(await page.request.post('/api/bets/tema',{data:{requestId:crypto.randomUUID(),salespersonId:id,lotteryCode:'MACAU',issueNumber:issue.current,items:[{number:1,amount:'10'},{number:2,amount:'20'}]}}))
  await page.getByRole('banner').getByRole('button',{name:'刷新',exact:true}).click()
  await person(page,id).getByRole('button',{name:/^进入/}).click()
  await expect(person(page,id)).toHaveClass(/selected/)
  let deletes=0
  await page.route('**/api/salespersons/'+id,async route=>{
    if(route.request().method()!=='DELETE')return route.continue()
    deletes++;const response=await route.fetch();expect(response.ok()).toBeTruthy();await route.abort('failed')
  })
  await openMenu(page,id);await menu(page).getByRole('menuitem',{name:'删除业务员'}).click()
  const dialog=page.getByRole('alertdialog',{name:'删除确认'})
  await expect(dialog).toContainText('历史业务数据会继续保留')
  await dialog.getByRole('button',{name:'取消',exact:true}).click()
  expect(deletes).toBe(0);await expect(person(page,id)).toBeVisible()
  await openMenu(page,id);await menu(page).getByRole('menuitem',{name:'删除业务员'}).click()
  await page.screenshot({path:path.resolve('../docs/verification/local-sidebar-delete.png')})
  await dialog.getByRole('button',{name:'确定删除',exact:true}).click()
  await expect(dialog).toHaveCount(0);await expect(person(page,id)).toHaveCount(0)
  await expect(person(page,'manager')).toHaveClass(/selected/);expect(deletes).toBe(1)
  expect((await page.request.get('/api/salespersons/'+id)).status()).toBe(404)
  const items=await data(await page.request.get(`/api/bets/tema/${placed.order.id}/items`))
  expect(items).toHaveLength(2);expect(items.map(item=>Number(item.amount))).toEqual([10,20])
})

test('manager cannot be deleted; menus work by keyboard and fit the mobile viewport',async({page})=>{
  await login(page,'/issues');await page.goto('/issues?mobile=1');await page.setViewportSize({width:390,height:844})
  await page.getByLabel('搜索业务员',{exact:true}).fill('管理员')
  const trigger=person(page,'manager').getByRole('button',{name:/^打开/})
  await trigger.press('ArrowDown')
  await expect(menu(page).getByRole('menuitem')).toHaveCount(1)
  await expect(menu(page).getByRole('menuitem',{name:'修改资料'})).toBeFocused()
  await menu(page).press('Escape');await expect(menu(page)).toHaveCount(0);await expect(trigger).toBeFocused()
  await page.getByLabel('搜索业务员',{exact:true}).fill('开奖验收')
  await openMenu(page,'issues-person')
  const bounds=await menu(page).boundingBox();expect(bounds.x).toBeGreaterThanOrEqual(0);expect(bounds.x+bounds.width).toBeLessThanOrEqual(390)
  await expect(page.locator('html')).toHaveJSProperty('scrollWidth',390)
  await page.screenshot({path:path.resolve('../docs/verification/local-sidebar-mobile-menu.png')})
  await menu(page).getByRole('menuitem',{name:'修改资料'}).click()
  await expect(page).toHaveURL('/sales/add?mobile=1&edit=issues-person')
  await expect(page.locator('html')).toHaveJSProperty('scrollWidth',390)
  await person(page,'issues-person').getByRole('button',{name:/^进入/}).click()
  await expect(page).toHaveURL('/sales?mobile=1')
  expect((await page.request.delete('/api/salespersons/manager')).status()).toBe(422)
})

test('a failed directory refresh keeps the selection and retry resolves a removed person',async({page})=>{
  await login(page,'/sales?salesperson=3')
  await page.route('**/api/salespersons',route=>route.abort('failed'),{times:1})
  await page.getByRole('banner').getByRole('button',{name:'刷新',exact:true}).click()
  await expect(page.locator('.shared-sidebar-error')).toBeVisible()
  await expect(person(page,'3')).toHaveClass(/selected/)
  expect((await page.request.delete('/api/salespersons/3')).ok()).toBeTruthy()
  await page.locator('.shared-sidebar-error').getByRole('button',{name:'重试'}).click()
  await expect(page.locator('.shared-sidebar-error')).toHaveCount(0)
  await expect(person(page,'3')).toHaveCount(0);await expect(person(page,'manager')).toHaveClass(/selected/)
})

test('an old account response cannot repopulate the new account sidebar',async({page})=>{
  await login(page,'/sales?salesperson=2')
  await expect(person(page,'2')).toHaveClass(/selected/)
  const draft=await data(await page.request.post('/api/invites/account-drafts',{data:{}}))
  const child=await data(await page.request.post('/api/invites',{data:{draftId:draft.draftId,name:'侧栏隔离账号',password:'SidebarTest_12345',confirmPassword:'SidebarTest_12345',planCode:'TRIAL',rewardRate:0}}))
  let release,started
  const released=new Promise(resolve=>release=resolve),observed=new Promise(resolve=>started=resolve)
  await page.route('**/api/salespersons',async route=>{
    const response=await route.fetch();started();await released
    try{await route.fulfill({response})}catch(_){}
  },{times:1})
  await page.getByRole('banner').getByRole('button',{name:'刷新',exact:true}).click();await observed
  await data(await page.request.post('/api/auth/logout',{data:{}}))
  await data(await page.request.post('/api/auth/access',{data:{accessCode:'local-demo-gate'}}))
  await data(await page.request.post('/api/auth/login',{data:{username:child.login,password:'SidebarTest_12345'}}))
  await page.getByRole('navigation',{name:'主导航'}).getByRole('link',{name:'开奖数据'}).click()
  await expect(page.locator('.shared-sales-list article')).toHaveCount(1)
  await expect(person(page,'manager')).toHaveClass(/selected/)
  release()
  await expect(person(page,'2')).toHaveCount(0)
  await page.getByRole('navigation',{name:'主导航'}).getByRole('link',{name:'业务员',exact:true}).click()
  await expect(page.locator('.shared-sales-list article')).toHaveCount(1)
  expect((await data(await page.request.get('/api/auth/me'))).id).toBe(child.id)
})

test('source-shaped numeric directory supports selection and rejects a malformed refresh',async({page})=>{
  let malformed=false
  await page.route('**/api/salespersons',route=>route.fulfill({json:{code:'0',data:malformed?{}:[{id:1,name:'源协议业务员',status:'ENABLED',accountType:'NORMAL',shareRate:0,rebateEnabled:true}]}}))
  await login(page,'/sales?salesperson=1')
  await expect(person(page,'1')).toHaveClass(/selected/)
  await expect(page.locator('.shared-sales-list article')).toHaveCount(2)
  await expect(person(page,'manager')).toBeVisible()
  malformed=true
  await page.getByRole('banner').getByRole('button',{name:'刷新',exact:true}).click()
  await expect(page.locator('.shared-sidebar-error')).toContainText('响应格式无效')
  await expect(person(page,'1')).toHaveClass(/selected/)
  malformed=false
  await page.locator('.shared-sidebar-error').getByRole('button',{name:'重试'}).click()
  await expect(page.locator('.shared-sidebar-error')).toHaveCount(0)
  await expect(person(page,'1')).toHaveClass(/selected/)
})
