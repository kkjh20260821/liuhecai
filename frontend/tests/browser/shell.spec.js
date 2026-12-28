import { test, expect } from '@playwright/test'
import path from 'node:path'
import fs from 'node:fs/promises'

async function login(page, url = '/tutorials') {
  await page.goto(url)
  await page.getByLabel(url.includes('mobile=1') ? '入口验证内容' : 'access', { exact: true }).fill('local-demo-gate')
  await page.getByRole('button', { name: '下一步', exact: true }).click()
  await page.getByLabel('账号', { exact: true }).fill('demo@example.test')
  await page.getByLabel('密码', { exact: true }).fill('ChangeMe_12345')
  await page.getByRole('button', { name: '登录', exact: true }).click()
  await expect(page).toHaveURL(url)
}
async function openWallet(page) {
  await page.getByRole('button', { name: '设置', exact: true }).click()
  await page.getByRole('menuitem', { name: '充值 给直属下级钱包充值', exact: true }).click()
  const dialog = page.getByRole('dialog', { name: '给下级充值', exact: true })
  await expect(dialog.getByRole('status').filter({ hasText: '正在读取' })).toHaveCount(0)
  return dialog
}
async function data(response) { expect(response.ok(), await response.text()).toBeTruthy(); return (await response.json()).data }

test('shared header matches source geometry at desktop, medium, narrow and phone widths', async ({page})=>{
  const source=JSON.parse(await fs.readFile(path.resolve('../docs/evidence/shell-layout-source-20261127.json'),'utf8'))
  await page.route('**/api/auth/me',async route=>{
    const response=await route.fetch(),body=await response.json()
    if(body.data)(body.data.account||body.data).displayName=source.sourceDisplayName
    await route.fulfill({response,json:body})
  })
  await login(page)
  const selectors={bar:'.business-header',row:'.business-header-row',brand:'.brand',logo:'.brand-logo',title:'.brand-title',nav:'.main-nav',link:'.main-nav a',actions:'.top-actions',avatar:'.account-avatar',name:'.user-initial',settings:'.settings-anchor>.shell-action',refresh:'.top-actions>.shell-action:not(:last-child)',logout:'.top-actions>.shell-action:last-child'}
  for(const reference of source.pages){
    await page.setViewportSize({width:reference.viewport.width,height:reference.viewport.height})
    await page.evaluate(()=>document.fonts.ready)
    let actual
    await expect.poll(async()=>{
      actual=await page.evaluate(map=>Object.fromEntries(Object.entries(map).map(([key,selector])=>[key,[...document.querySelectorAll(selector)].map(n=>{const r=n.getBoundingClientRect();return{x:r.x,y:r.y,width:r.width,height:r.height}})])),selectors)
      return Math.max(...Object.entries(reference.boxes).flatMap(([key,boxes])=>actual[key].length!==boxes.length?[Infinity]:boxes.flatMap((box,i)=>['x','y','width','height'].map(field=>Math.abs(actual[key][i][field]-box[field])))))
    },{message:`${reference.viewport.name}: wait for responsive transitions to settle`}).toBeLessThanOrEqual(1)
    for(const [key,boxes] of Object.entries(reference.boxes)){
      expect(actual[key],`${reference.viewport.name} ${key} count`).toHaveLength(boxes.length)
      for(let i=0;i<boxes.length;i++)for(const field of ['x','y','width','height'])expect(Math.abs(actual[key][i][field]-boxes[i][field]),`${reference.viewport.name} ${key}[${i}] ${field}`).toBeLessThanOrEqual(1)
    }
    expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBe(true)
    await page.getByRole('button',{name:'设置',exact:true}).click()
    const menu=page.getByRole('menu',{name:'账户设置',exact:true}),bounds=await menu.boundingBox()
    expect(bounds.x).toBeGreaterThanOrEqual(10);expect(bounds.x+bounds.width).toBeLessThanOrEqual(reference.viewport.width-10)
    expect(bounds.y+bounds.height).toBeLessThanOrEqual(reference.viewport.height-10)
    for(const item of await menu.getByRole('menuitem').all()){
      const r=await item.boundingBox()
      expect(await page.evaluate(({x,y})=>document.elementFromPoint(x,y)?.closest('[role="menuitem"]')!==null,{x:r.x+r.width/2,y:r.y+r.height/2})).toBe(true)
    }
    await menu.getByRole('menuitem').first().press('Escape')
    await expect(menu).toHaveCount(0)
  }
})

test('settings matches observed six entries, closes predictably and keeps mobile navigation', async ({ page }) => {
  await login(page, '/tutorials?mobile=1')
  await page.setViewportSize({ width: 390, height: 844 })
  await expect(page.locator('.main-nav a.selected')).toHaveText('数据中心')
  const mobileShell = await page.locator('.business-header').boundingBox()
  expect(Math.round(mobileShell.height)).toBeGreaterThanOrEqual(90)
  expect(Math.round(mobileShell.height)).toBeLessThanOrEqual(93)
  await expect(page.locator('.user-initial')).toBeVisible()
  const settings = page.getByRole('button', { name: '设置', exact: true })
  await settings.press('ArrowDown')
  const menu = page.getByRole('menu', { name: '账户设置', exact: true })
  await expect(menu.getByRole('menuitem')).toHaveText([
    '充值给直属下级钱包充值', '修改密码更新账户登录密码', '入口口令设置本账号的专属入口', '订阅管理套餐状态与充值记录',
    '登录设备管理有效登录会话', '邀请奖励邀请、返利与奖励明细', '教程中心快速熟悉业务流程'
  ])
  await expect(menu.getByRole('menuitem').first()).toBeFocused()
  await menu.getByRole('menuitem').first().press('End')
  await expect(menu.getByRole('menuitem').last()).toBeFocused()
  await menu.getByRole('menuitem').last().press('Escape')
  await expect(menu).toHaveCount(0); await expect(settings).toBeFocused()
  await settings.click()
  await page.screenshot({ path: path.resolve('../docs/verification/local-settings-desktop.png') })
  await page.locator('.route-content').click({ position: { x: 10, y: 10 } })
  await expect(settings).toHaveAttribute('aria-expanded', 'false')
  await settings.click()
  await menu.getByRole('menuitem', { name: /^修改密码/ }).click()
  await page.getByRole('dialog', { name: '修改密码', exact: true }).getByRole('button', { name: '取消', exact: true }).click()
  await expect(settings).toBeFocused()
  await settings.click()
  await menu.getByRole('menuitem', { name: /^登录设备/ }).click()
  await expect(page).toHaveURL('/devices?mobile=1')
  await page.setViewportSize({ width: 390, height: 844 })
  await page.getByRole('button', { name: '设置', exact: true }).click()
  const mobileMenu = page.getByRole('menu', { name: '账户设置', exact: true })
  await expect(mobileMenu).toBeVisible()
  const bounds = await mobileMenu.boundingBox()
  expect(bounds.x).toBeGreaterThanOrEqual(0); expect(bounds.x + bounds.width).toBeLessThanOrEqual(390)
  expect(bounds.y + bounds.height).toBeLessThanOrEqual(844)
  await expect(page.locator('html')).toHaveJSProperty('scrollWidth', 390)
  await page.screenshot({ path: path.resolve('../docs/verification/local-settings-mobile.png') })
  const rewardItem = mobileMenu.getByRole('menuitem', { name: /^邀请奖励/ })
  const rewardBounds = await rewardItem.boundingBox()
  expect(await page.evaluate(({ x, y }) => document.elementFromPoint(x, y)?.closest('[role="menuitem"]')?.textContent, { x: rewardBounds.x + rewardBounds.width - 30, y: rewardBounds.y + rewardBounds.height / 2 })).toContain('邀请奖励')
  await mobileMenu.getByRole('menuitem').last().press('Escape')
})

test('wallet lists all eligible direct accounts, validates money and never writes on cancel', async ({ page }) => {
  await login(page)
  let writes = 0
  page.on('request', request => { if (request.method() === 'POST' && request.url().includes('/wallet-transfer')) writes++ })
  const dialog = await openWallet(page)
  const select = dialog.getByLabel('选择直属下级', { exact: true })
  await expect(select.locator('option')).toHaveCount(13)
  await select.selectOption('shell-child-12')
  await expect(select).toHaveValue('shell-child-12')
  await expect(select).not.toContainText('界面测试下级 13')
  await expect(select).not.toContainText('界面测试下级 14')
  await expect(select).not.toContainText('界面测试下级 15')
  const amount = dialog.getByLabel('充值金额', { exact: false }), submit = dialog.getByRole('button', { name: '确认演示充值', exact: true })
  await dialog.getByRole('button', { name: '+100', exact: true }).click()
  await dialog.getByRole('button', { name: '+100', exact: true }).click()
  await expect(amount).toHaveValue('100'); await expect(submit).toBeEnabled()
  await amount.fill('1.001'); await expect(submit).toBeDisabled()
  await amount.fill('0'); await expect(submit).toBeDisabled()
  await dialog.getByRole('button', { name: '+2000', exact: true }).click()
  await expect(dialog).toContainText('可用余额不足'); await expect(submit).toBeDisabled()
  await dialog.getByRole('button', { name: '全部余额', exact: true }).click()
  await expect(amount).toHaveValue('500.00')
  await page.screenshot({ path: path.resolve('../docs/verification/local-downline-wallet-desktop.png') })
  await page.setViewportSize({ width: 390, height: 844 })
  await expect(page.locator('html')).toHaveJSProperty('scrollWidth', 390)
  const footer = await dialog.locator('footer').boundingBox()
  expect(footer.y + footer.height).toBeLessThanOrEqual(844)
  const mobileBounds = await dialog.boundingBox()
  expect(mobileBounds.x).toBeGreaterThanOrEqual(0); expect(mobileBounds.x + mobileBounds.width).toBeLessThanOrEqual(390)
  await expect(submit).toBeInViewport()
  await page.screenshot({ path: path.resolve('../docs/verification/local-downline-wallet-mobile.png') })
  await submit.press('Tab')
  await expect(dialog.getByRole('button', { name: '关闭充值', exact: true })).toBeFocused()
  await dialog.press('Escape')
  await expect(dialog).toHaveCount(0); expect(writes).toBe(0)
  await expect(page.getByRole('button', { name: '设置', exact: true })).toBeFocused()
  const forbidden = await page.request.post('/api/invites/shell-child-15/wallet-transfer', { data: { amount: '1.00' }, headers: { 'Idempotency-Key': 'shell-nondirect-001' } })
  expect(forbidden.status()).toBe(404)
})

test('empty organization and disabled demo do not enable transfer', async ({ page }) => {
  await login(page)
  await page.route('**/api/invites/wallet-recipients', async route => {
    const response = await route.fetch(), body = await response.json()
    body.data.items = []; body.data.total = 0; body.data.directCount = 0
    await route.fulfill({ response, json: body })
  })
  await page.route('**/api/account/membership', async route => {
    const response = await route.fetch(), body = await response.json(); body.data.demoMode = false
    await route.fulfill({ response, json: body })
  })
  const dialog = await openWallet(page)
  await expect(dialog.getByLabel('选择直属下级', { exact: true })).toBeDisabled()
  await expect(dialog).toContainText('当前没有可充值的直属下级')
  await expect(dialog).toContainText('当前未启用演示钱包')
  await dialog.getByLabel('充值金额', { exact: false }).fill('1')
  await expect(dialog.getByRole('button', { name: '确认演示充值', exact: true })).toBeDisabled()
  await dialog.getByRole('button', { name: '取消', exact: true }).click()
  await page.unroute('**/api/invites/wallet-recipients')
  const disabledDialog = await openWallet(page)
  await disabledDialog.getByLabel('选择直属下级', { exact: true }).selectOption('shell-child-12')
  await disabledDialog.getByLabel('充值金额', { exact: false }).fill('1')
  await expect(disabledDialog.getByRole('button', { name: '确认演示充值', exact: true })).toBeDisabled()
})

test('explicit insufficient balance rejection unlocks the form without a pending receipt', async ({ page }) => {
  await login(page)
  await page.route('**/api/account/membership', async route => {
    const response = await route.fetch(), body = await response.json(); body.data.walletAmount = '1000.00'
    await route.fulfill({ response, json: body })
  })
  const dialog = await openWallet(page)
  await dialog.getByLabel('选择直属下级', { exact: true }).selectOption('shell-child-12')
  await dialog.getByLabel('充值金额', { exact: false }).fill('1000.00')
  await dialog.getByRole('button', { name: '确认演示充值', exact: true }).click()
  await expect(dialog.getByRole('alert')).toContainText('钱包余额不足')
  await expect(dialog.getByLabel('充值金额', { exact: false })).toBeEnabled()
  expect(await page.evaluate(() => sessionStorage.getItem('dfh.pending-downline-transfer.demo-account'))).toBeNull()
  await dialog.getByRole('button', { name: '取消', exact: true }).click()
  const result = await data(await page.request.get('/api/account/membership'))
  expect(result.walletAmount).toBe('500.00'); expect(result.payments).toHaveLength(0)
})

test('response lost after commit survives close and reload and replays only one debit', async ({ page }) => {
  await login(page)
  const keys = [], payloads = []
  await page.route('**/api/invites/*/wallet-transfer', async route => {
    keys.push(route.request().headers()['idempotency-key']); payloads.push(route.request().postDataJSON())
    const response = await route.fetch()
    expect(response.ok()).toBeTruthy()
    if (keys.length === 1) await route.abort('failed')
    else await route.fulfill({ response })
  })
  let dialog = await openWallet(page)
  await dialog.getByLabel('选择直属下级', { exact: true }).selectOption('shell-child-12')
  await dialog.getByRole('button', { name: '全部余额', exact: true }).click()
  await dialog.getByLabel('充值备注', { exact: false }).fill('丢响应重试验证')
  await dialog.getByRole('button', { name: '确认演示充值', exact: true }).click()
  await expect(dialog.getByRole('alert')).toContainText('充值结果尚未确认')
  await expect(dialog.getByLabel('充值金额', { exact: false })).toBeDisabled()
  const committed = await data(await page.request.get('/api/account/membership'))
  expect(committed.walletAmount).toBe('0.00')
  expect(committed.payments.filter(row => row.type === 'DOWNLINE_TRANSFER_OUT')).toHaveLength(1)
  await dialog.getByRole('button', { name: '暂时关闭', exact: true }).click()
  await page.reload()
  dialog = await openWallet(page)
  await expect(dialog).toContainText('有一笔充值等待确认')
  await expect(dialog.getByLabel('充值金额', { exact: false })).toHaveValue('500.00')
  await dialog.getByRole('button', { name: '重试确认', exact: true }).click()
  await expect(dialog).toHaveCount(0)
  await expect(page.locator('.toast-message')).toContainText('本地演示转账 ¥500.00')
  expect(keys).toHaveLength(2); expect(keys[0]).toBe(keys[1]); expect(payloads[0]).toEqual(payloads[1])
  const result = await data(await page.request.get('/api/account/membership'))
  expect(result.walletAmount).toBe('0.00')
  const debits = result.payments.filter(row => row.type === 'DOWNLINE_TRANSFER_OUT')
  expect(debits).toHaveLength(1); expect(debits[0].amount).toBe('500.00')
  expect(await page.evaluate(() => sessionStorage.getItem('dfh.pending-downline-transfer.demo-account'))).toBeNull()
})
