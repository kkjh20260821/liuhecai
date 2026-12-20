import { test, expect } from '@playwright/test'
import path from 'node:path'

const baseURL = 'http://127.0.0.1:5174'
const envelope = data => ({ code: 0, data })
async function data(response) { expect(response.ok(), await response.text()).toBeTruthy(); return (await response.json()).data }
async function signIn(request, username = 'demo@example.test', password = 'ChangeMe_12345') {
  await data(await request.post('/api/auth/access', { data: { accessCode: 'local-demo-gate' } }))
  await data(await request.post('/api/auth/login', { data: { username, password } }))
}
async function login(page, url = '/subscription') { await signIn(page.request); await page.goto(url); await expect(page.getByRole('heading', { name: url === '/devices' ? '登录设备' : '订阅管理', exact: true })).toBeVisible() }
async function child(request, name) {
  const draft = await data(await request.post('/api/invites/account-drafts', { data: {} }))
  return data(await request.post('/api/invites', { data: { draftId: draft.draftId, name, password: 'AccountView_12345', confirmPassword: 'AccountView_12345', planCode: 'TRIAL', rewardRate: 0 } }))
}
const membership = { planName: '专业版', status: 'PAID', expiresAt: '2026-11-29T18:51:00+08:00', remainingDays: 5, todayOrders: 251, rankingLimit: 1888, demoMode: false }
const payment = { id: 'fixture-payment', orderNo: 'RN-local-visual-20261124', planName: '专业版', amount: '1888.00', status: 'SUCCESS', completedAt: '2026-10-29T18:51:00+08:00' }

test('source-shaped read-only subscription overview and history fit desktop and mobile', async ({ page }) => {
  const errors = []; page.on('pageerror', error => errors.push(error.message))
  await page.route('**/api/account/membership', route => route.fulfill({ json: envelope(membership) }))
  await page.route('**/api/account/payments', route => route.fulfill({ json: envelope([payment]) }))
  let writes = 0; page.on('request', request => { if (/\/api\/account\//.test(request.url()) && request.method() !== 'GET') writes++ })
  await login(page)
  const headerGeometry = await page.evaluate(() => {
    const box = selector => {
      const rect = document.querySelector(selector).getBoundingClientRect()
      return { x: +rect.x.toFixed(1), y: +rect.y.toFixed(1), width: +rect.width.toFixed(1), height: +rect.height.toFixed(1), right: +rect.right.toFixed(1) }
    }
    return { viewportWidth: innerWidth, header: box('.business-header.topbar'), logo: box('.business-header .brand-logo'), firstNav: box('.business-header .main-nav a:first-child'), actions: box('.business-header .top-actions') }
  })
  expect(headerGeometry.header.height).toBe(56)
  expect(Math.abs(headerGeometry.logo.x - 20)).toBeLessThanOrEqual(1)
  expect(headerGeometry.logo.width).toBe(30)
  expect(Math.abs(headerGeometry.firstNav.x - 158)).toBeLessThanOrEqual(1)
  expect(headerGeometry.viewportWidth - headerGeometry.actions.right).toBe(20)
  await expect(page.locator('.subscription-primary')).toContainText('剩余 5 天')
  await expect(page.locator('.subscription-stat').first()).toContainText('1,888 条')
  await expect(page.locator('.subscription-expiry')).toContainText('11/29')
  await expect(page.locator('.subscription-history tbody')).toContainText('¥ 1,888.00')
  await expect(page.locator('.subscription-history tbody')).toContainText('2026年10月29日 18:51')
  await expect(page.locator('.billing-demo-tools')).toHaveCount(0)
  await expect(page.locator('.issue-strip')).toHaveCount(0)
  await page.screenshot({ path: path.resolve('../docs/verification/local-subscription-desktop.png'), fullPage: true })
  await page.setViewportSize({ width: 390, height: 844 })
  await expect(page.locator('html')).toHaveJSProperty('scrollWidth', 390)
  expect(await page.locator('.history-scroll').evaluate(element => element.scrollWidth > element.clientWidth)).toBe(true)
  await expect(page.getByRole('button', { name: '刷新数据', exact: true })).toBeVisible()
  await page.screenshot({ path: path.resolve('../docs/verification/local-subscription-mobile.png'), fullPage: true })
  expect(writes).toBe(0); expect(errors).toEqual([])
})

test('subscription desktop card geometry matches the 1579x901 source reference', async ({ page }) => {
  await page.setViewportSize({ width: 1579, height: 901 })
  await page.route('**/api/account/membership', route => route.fulfill({ json: envelope({ ...membership, remainingDays: 4 }) }))
  await page.route('**/api/account/payments', route => route.fulfill({ json: envelope([payment]) }))
  await login(page)
  await expect(page.locator('.subscription-overview')).toBeVisible()
  await expect(page.locator('.subscription-history tbody tr')).toHaveCount(1)
  const selectors = ['.account-center-heading', '.subscription-overview', '.subscription-primary', '.subscription-overview>.subscription-stat:not(.subscription-expiry)', '.subscription-expiry', '.subscription-history', '.subscription-history>header', '.subscription-history table', '.subscription-history tbody']
  const geometry = await page.evaluate(selectors => Object.fromEntries(selectors.map(selector => {
    const element = document.querySelector(selector)
    if (!element) return [selector, null]
    const rect = element.getBoundingClientRect()
    return [selector, { x: +rect.x.toFixed(1), y: +rect.y.toFixed(1), width: +rect.width.toFixed(1), height: +rect.height.toFixed(1) }]
  })), selectors)
  console.log('subscription-source-geometry=' + JSON.stringify(geometry))
  const source = {
    '.account-center-heading': { x: 209.5, y: 90, width: 1160, height: 70 },
    '.subscription-overview': { x: 209.5, y: 186, width: 1160, height: 185 },
    '.subscription-primary': { x: 209.5, y: 186, width: 641.5, height: 185 },
    '.subscription-overview>.subscription-stat:not(.subscription-expiry)': { x: 865, y: 186, width: 245.3, height: 185 },
    '.subscription-expiry': { x: 1124.2, y: 186, width: 245.3, height: 185 },
    '.subscription-history': { x: 209.5, y: 387, width: 1160, height: 183 },
    '.subscription-history>header': { x: 210.5, y: 388, width: 1158, height: 81 },
    '.subscription-history table': { x: 210.5, y: 469, width: 1158, height: 100 },
    '.subscription-history tbody': { x: 210.5, y: 511, width: 1158, height: 58 }
  }
  for (const [selector, dimensions] of Object.entries(source)) {
    for (const [dimension, expected] of Object.entries(dimensions)) {
      expect(Math.abs(geometry[selector][dimension] - expected), `${selector} ${dimension}`).toBeLessThanOrEqual(1)
    }
  }
  await page.screenshot({ path: path.resolve('../docs/verification/local-subscription-source-desktop-2026-11-26.png') })
})

test('subscription loads atomically, preserves the prior snapshot on failure, and retries all payment statuses', async ({ page }) => {
  let phase = 0
  await page.route('**/api/account/membership', route => route.fulfill({ json: envelope({ ...membership, planName: phase < 2 ? '先前套餐' : '刷新后的套餐' }) }))
  await page.route('**/api/account/payments', route => [0,2].includes(phase) ? route.fulfill({ status: 503, json: { code: 'UNAVAILABLE', message: '充值记录暂不可用' } }) : route.fulfill({ json: envelope(phase===4?[null]:['SUCCESS','PENDING','FAILED','CANCELLED','REFUNDED','UNKNOWN'].map((status,i) => ({ ...payment, id: String(i), orderNo: `status-${i}`, status, amount: status==='UNKNOWN'?null:'1888.00', completedAt: status==='PENDING'?null:payment.completedAt }))) }))
  await login(page)
  await expect(page.getByRole('alert')).toContainText('充值记录暂不可用')
  await expect(page.locator('.subscription-overview')).toHaveCount(0)
  await expect(page.getByText('暂无充值记录', { exact: true })).toHaveCount(0)
  phase=1; await page.getByRole('button', { name: '重试', exact: true }).click()
  await expect(page.locator('.subscription-primary')).toContainText('先前套餐')
  for (const label of ['支付成功','处理中','支付失败','已取消','已退款','待核对']) await expect(page.locator('.subscription-payment-status').filter({ hasText: label })).toHaveCount(1)
  await expect(page.locator('tbody tr').last().locator('td').nth(2)).toHaveText('—')
  phase=2; await page.getByRole('button', { name: '刷新数据', exact: true }).click()
  await expect(page.getByRole('alert')).toContainText('充值记录暂不可用')
  await expect(page.locator('.subscription-primary')).toContainText('先前套餐')
  await expect(page.locator('tbody tr')).toHaveCount(6)
  phase=3; await page.getByRole('button', { name: '重试', exact: true }).click()
  await expect(page.locator('.subscription-primary')).toContainText('刷新后的套餐')
  await expect(page.getByRole('alert')).toHaveCount(0)
  phase=4; await page.getByRole('button', { name: '刷新数据', exact: true }).click()
  await expect(page.getByRole('alert')).toContainText('格式不完整')
  await expect(page.locator('tbody tr')).toHaveCount(6)
})

test('real payment history is authenticated, account-scoped and excludes wallet topups', async ({ page, browser }) => {
  expect((await page.request.get('/api/account/payments')).status()).toBe(401)
  await signIn(page.request)
  const before = await data(await page.request.get('/api/account/payments'))
  await data(await page.request.post('/api/account/wallet/demo-credit', { data: { amount: '20.00' }, headers: { 'Idempotency-Key': 'account-read-credit-01' } }))
  expect(await data(await page.request.get('/api/account/payments'))).toEqual(before)
  const receipt = await data(await page.request.post('/api/account/subscriptions', { data: { planCode: 'DEMO_30D' }, headers: { 'Idempotency-Key': 'account-read-purchase-01' } }))
  const rows = await data(await page.request.get('/api/account/payments'))
  expect(rows).toHaveLength(before.length+1)
  expect(rows.find(row => row.id === receipt.subscription.id)).toMatchObject({ amount: '10.00', status: 'SUCCESS', simulated: true })
  const trialDays = (await data(await page.request.get('/api/invites'))).summary.trialDays
  const invited = await child(page.request, '订阅读取隔离')
  const context = await browser.newContext({ baseURL })
  try {
    await signIn(context.request, invited.login, 'AccountView_12345')
    expect(await data(await context.request.get('/api/account/payments'))).toEqual([])
    const own = await data(await context.request.get('/api/account/membership'))
    expect(own.status).toBe('TRIAL'); expect(own.todayOrders).toBe(0); expect(own.remainingDays).toBe(trialDays); expect(own.rankingLimit).toBeGreaterThan(0)
  } finally { await context.close() }
  await page.goto('/subscription')
  await expect(page.locator('.subscription-history')).toContainText('演示成功')
  await expect(page.locator('.subscription-history')).not.toContainText('模拟入账')
})

test('lost demo credit and purchase responses survive reload without duplicate money or subscriptions', async ({ page }) => {
  await login(page)
  await expect(page.locator('.billing-demo-tools')).toBeVisible()
  const initial = await data(await page.request.get('/api/account/membership'))
  const history = await data(await page.request.get('/api/account/payments'))
  const creditKeys=[], purchaseKeys=[]
  await page.route('**/api/account/wallet/demo-credit', async route => { creditKeys.push(route.request().headers()['idempotency-key']); if(creditKeys.length===1){expect((await route.fetch()).status()).toBe(200);return route.abort('failed')} return route.continue() })
  await page.getByText('本地演示工具', { exact: true }).click()
  await page.getByLabel('测试金额').fill('20.00')
  await page.getByRole('button', { name: '模拟入账', exact: true }).click()
  await expect(page.locator('.billing-demo-tools [role=alert]')).toContainText('结果尚未确认')
  await page.reload(); await page.getByText('本地演示工具', { exact: true }).click()
  await page.getByRole('button', { name: '重试待确认请求' }).click()
  await expect(page.locator('.login-session-message')).toContainText('本地演示钱包')
  expect(creditKeys).toHaveLength(2); expect(creditKeys[1]).toBe(creditKeys[0])
  expect((await data(await page.request.get('/api/account/membership'))).walletAmount).toBe((Number(initial.walletAmount)+20).toFixed(2))
  await page.route('**/api/account/subscriptions', async route => { purchaseKeys.push(route.request().headers()['idempotency-key']); if(purchaseKeys.length===1){expect((await route.fetch()).status()).toBe(200);return route.abort('failed')} return route.continue() })
  await page.getByRole('button', { name: '续费', exact: true }).click()
  await page.getByRole('dialog').getByRole('button', { name: '确认续费', exact: true }).click()
  await expect(page.getByRole('dialog').getByRole('alert')).toContainText('结果尚未确认')
  await page.reload(); await page.getByText('本地演示工具', { exact: true }).click()
  await page.getByRole('button', { name: '重试待确认请求' }).click()
  await page.getByRole('dialog').getByRole('button', { name: '重试确认续费', exact: true }).click()
  await expect(page.locator('.login-session-message')).toContainText('本地演示续费已完成')
  expect(purchaseKeys).toHaveLength(2); expect(purchaseKeys[1]).toBe(purchaseKeys[0])
  expect((await data(await page.request.get('/api/account/membership'))).walletAmount).toBe((Number(initial.walletAmount)+10).toFixed(2))
  expect(await data(await page.request.get('/api/account/payments'))).toHaveLength(history.length+1)
})

test('device confirmation cancels without writes, current session is protected and lost revoke response is read back', async ({ page, browser }) => {
  await signIn(page.request); const invited = await child(page.request, '设备管理隔离')
  await data(await page.request.post('/api/auth/logout', { data: {} }))
  await signIn(page.request, invited.login, 'AccountView_12345')
  const context = await browser.newContext({ baseURL, userAgent: 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 Version/17.0 Mobile Safari/604.1' })
  try {
    await signIn(context.request, invited.login, 'AccountView_12345')
    await page.goto('/devices'); await expect(page.locator('.devices-card')).toHaveCount(2)
    const geometry = await page.evaluate(() => Object.fromEntries(['.devices-summary','.devices-card','.devices-card:nth-of-type(2)'].map(selector => { const r=document.querySelector(selector).getBoundingClientRect(); return [selector,{x:+r.x.toFixed(1),y:+r.y.toFixed(1),width:+r.width.toFixed(1),height:+r.height.toFixed(1)}] })))
    for (const [selector, expected] of Object.entries({ '.devices-summary': {x:140,y:186,width:1160}, '.devices-card': {x:140,y:276,width:1160,height:100}, '.devices-card:nth-of-type(2)': {x:140,y:396,width:1160,height:100} })) {
      for (const [dimension, value] of Object.entries(expected)) expect(Math.abs(geometry[selector][dimension] - value), `${selector} ${dimension}`).toBeLessThanOrEqual(1)
    }
    const own = (await data(await page.request.get('/api/account/devices'))).find(row => row.current)
    expect((await page.request.delete(`/api/account/devices/${own.sessionId}`)).status()).toBe(422)
    await expect(page.locator('.devices-card[data-current=true] button')).toHaveCount(0)
    await page.screenshot({ path: path.resolve('../docs/verification/local-account-devices-desktop.png'), fullPage: true })
    await page.setViewportSize({ width: 390, height: 844 })
    await expect(page.locator('html')).toHaveJSProperty('scrollWidth', 390)
    await page.screenshot({ path: path.resolve('../docs/verification/local-account-devices-mobile.png'), fullPage: true })
    const target = page.locator('.devices-card[data-current=false]')
    let writes=0; page.on('request',request=>{if(request.method()==='DELETE'&&request.url().includes('/api/account/devices/'))writes++})
    await target.getByRole('button',{name:'移除设备',exact:true}).click()
    const dialog=page.getByRole('dialog',{name:'移除这台设备？'})
    await expect(dialog.getByRole('button',{name:'取消',exact:true})).toBeFocused()
    await page.screenshot({ path: path.resolve('../docs/verification/local-account-device-confirm.png'), fullPage: true })
    await dialog.press('Escape'); await expect(dialog).toHaveCount(0); expect(writes).toBe(0)
    await page.route('**/api/account/devices/*',async route=>{expect((await route.fetch()).status()).toBe(200);await route.abort('failed')},{times:1})
    await target.getByRole('button',{name:'移除设备',exact:true}).click();await dialog.getByRole('button',{name:'确认移除',exact:true}).click()
    await expect(page.locator('.devices-message')).toContainText('登录会话已移除')
    await expect(page.locator('.devices-card')).toHaveCount(1);expect(writes).toBe(1)
    expect((await context.request.get('/api/auth/me')).status()).toBe(401)
    expect((await page.request.get('/api/auth/me')).status()).toBe(200)
  } finally { await context.close() }
})

test('device result stays unconfirmed on malformed readback and retry verifies without another delete', async ({ page, browser }) => {
  await signIn(page.request);const invited=await child(page.request,'设备回读隔离')
  await data(await page.request.post('/api/auth/logout',{data:{}}));await signIn(page.request,invited.login,'AccountView_12345')
  const context=await browser.newContext({baseURL})
  try {
    await signIn(context.request,invited.login,'AccountView_12345');await page.goto('/devices');await expect(page.locator('.devices-card')).toHaveCount(2)
    let malformed=true,writes=0
    await page.route('**/api/account/devices',route=>malformed?route.fulfill({json:envelope({wrong:[]})}):route.continue())
    await page.route('**/api/account/devices/*',async route=>{writes++;expect((await route.fetch()).status()).toBe(200);return route.abort('failed')})
    await page.locator('.devices-card[data-current=false]').getByRole('button').click()
    const dialog=page.getByRole('dialog',{name:'移除这台设备？'})
    await dialog.getByRole('button',{name:'确认移除',exact:true}).click()
    await expect(dialog.getByRole('alert')).toContainText('结果尚未确认');await expect(page.locator('.devices-card')).toHaveCount(2)
    malformed=false;await dialog.getByRole('button',{name:'重新核对',exact:true}).click()
    await expect(page.locator('.devices-card')).toHaveCount(1);expect(writes).toBe(1)
  } finally {await context.close()}
})

test('leaving a pending account read discards the old owner snapshot after another account signs in', async ({ page }) => {
  await login(page)
  await expect(page.locator('.subscription-primary')).toBeVisible()
  const invited=await child(page.request,'账号页面竞态隔离')
  let release,seen
  const held=new Promise(resolve=>release=resolve),observed=new Promise(resolve=>seen=resolve)
  await page.route('**/api/account/membership',async route=>{const response=await route.fetch();seen();await held;try{await route.fulfill({response})}catch{}},{times:1})
  await page.getByRole('button',{name:'刷新数据',exact:true}).click();await observed
  await data(await page.request.post('/api/auth/logout',{data:{}}));await signIn(page.request,invited.login,'AccountView_12345')
  await page.getByRole('button',{name:'设置',exact:true}).click()
  await page.getByRole('menuitem',{name:/登录设备/}).click()
  await expect(page.locator('.devices-card')).toHaveCount(1)
  release()
  await page.getByRole('button',{name:'设置',exact:true}).click()
  await page.getByRole('menuitem',{name:/订阅管理/}).click()
  await expect(page.locator('.subscription-primary')).toContainText('试用中')
  await expect(page.locator('.subscription-history')).toContainText('暂无充值记录')
  await expect(page.locator('.subscription-history tbody tr')).toHaveCount(1)
  expect((await data(await page.request.get('/api/auth/me'))).id).toBe(invited.id)
})
