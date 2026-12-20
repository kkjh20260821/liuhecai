import { test, expect } from '@playwright/test'
import path from 'node:path'

test.beforeEach(async ({ page }) => {
  // This suite never uses the host clipboard; permission, text and timing are controlled here.
  await page.addInitScript(() => {
    window.testClipboard = { text: 'existing baseline', deny: false, hold: false, reads: 0, pending: false }
    Object.defineProperty(navigator, 'clipboard', { configurable: true, value: {
      readText: async () => {
        const mock = window.testClipboard; mock.reads++
        if (mock.deny) throw new DOMException('denied', 'NotAllowedError')
        if (mock.hold) return new Promise(resolve => { mock.pending = true; mock.release = value => { mock.pending = false; mock.hold = false; resolve(value) } })
        return mock.text
      }
    } })
    const key = 'dfh:sales-preferences:v1:demo-account'
    if (!localStorage.getItem(key)) localStorage.setItem(key, JSON.stringify({ clipboard: false, autoRegion: true, autoRefresh: true }))
  })
})
async function login(page) {
  await page.goto('/sales')
  await page.getByLabel('access', { exact: true }).fill('local-demo-gate')
  await page.getByRole('button', { name: '下一步', exact: true }).click()
  await page.getByLabel('账号', { exact: true }).fill('demo@example.test')
  await page.getByLabel('密码', { exact: true }).fill('ChangeMe_12345')
  await page.getByRole('button', { name: '登录', exact: true }).click()
  await expect(page).toHaveURL('/sales')
  await expect(page.locator('.params strong').first()).not.toHaveText('—')
  await expect(page.locator('.intake-empty,.order-list [data-order-id]').first()).toBeVisible()
}

test('global recording pause disables direct and quick intake controls', async ({ page }) => {
  await page.route('**/api/system/recording-status', route => route.fulfill({
    status: 200,
    contentType: 'application/json',
    body: JSON.stringify({ code: 0, message: 'ok', data: { blocked: true, blockedUntil: null, message: '系统正在清理业务数据，所有业务员暂停录单', remainingSeconds: 90 } })
  }))
  await login(page)
  await expect(page.getByRole('status').filter({ hasText: '系统正在清理业务数据' })).toBeVisible()
  await expect(page.getByRole('button', { name: '下注', exact: true })).toBeDisabled()
  await expect(page.getByRole('button', { name: '暂时禁录', exact: true })).toBeDisabled()
  await expect(monitor(page)).toBeDisabled()
  await expect(page.locator('.intake-empty,.order-list [data-order-id]').first()).toBeVisible()
})

const monitor = page => page.getByRole('checkbox', { name: '自动剪贴板', exact: true })
const row = (page, id) => page.locator(`[data-order-id="${id}"]`)
async function manual(page, number) {
  const issue = (await (await page.request.get('/api/current-issue?lotteryCode=MACAU')).json()).data.current
  const response = await page.request.post('/api/bets/tema', { data: { requestId: crypto.randomUUID(), salespersonId: 'manager', lotteryCode: 'MACAU', issueNumber: issue, items: [{ number, amount: '7.5' }] } })
  expect(response.status()).toBe(201)
  return (await response.json()).data.order
}
function trackQueue(page) {
  const requests = []
  page.on('request', req => { if (req.url().endsWith('/api/bets/quick/tasks') && req.method() === 'POST') requests.push(req.postDataJSON()) })
  return requests
}

test('clipboard baseline, new text and duplicates use the real queue; preference survives reload', async ({ page }) => {
  const requests = trackQueue(page)
  await login(page); await monitor(page).check()
  await expect(monitor(page)).toBeChecked()
  await expect(page.locator('#sales-number-entry')).toBeHidden()
  await expect.poll(() => page.evaluate(() => testClipboard.reads)).toBeGreaterThanOrEqual(3)
  expect(requests).toHaveLength(0)
  await page.evaluate(() => { testClipboard.text = '特码 03 各17.25' })
  await expect.poll(() => requests.length).toBe(1)
  await expect.poll(async () => (await (await page.request.get(`/api/bets/quick/tasks/${requests[0].taskId}`)).json()).data.status).toBe('SUCCESS')
  await expect(page.locator('.order-list tbody')).toContainText('特码 03 各17.25')
  await page.waitForTimeout(1200); expect(requests).toHaveLength(1)
  await monitor(page).uncheck(); await page.reload(); await expect(monitor(page)).not.toBeChecked()
  await expect(page.locator('#sales-number-entry')).toBeVisible()
  await page.evaluate(() => localStorage.removeItem('dfh:sales-preferences:v1:demo-account'))
  await page.addInitScript(() => localStorage.removeItem('dfh:sales-preferences:v1:demo-account'))
  await page.reload(); await expect(monitor(page)).toBeChecked()
  await expect.poll(() => page.evaluate(() => testClipboard.reads)).toBeGreaterThanOrEqual(3)
  expect(requests).toHaveLength(1)
})

for (const action of ['stop', 'person', 'account', 'unmount']) {
  test(`pending automatic preview cannot enqueue after ${action}`, async ({ page }) => {
    const requests = trackQueue(page)
    await login(page); await monitor(page).check()
    let release, received = false
    const gate = new Promise(resolve => { release = resolve })
    await page.route('**/api/bets/quick/preview', async route => {
      const response = await route.fetch(); received = true
      await gate; await route.fulfill({ response })
    })
    await page.evaluate(() => { testClipboard.text = '特码 04 各18.5' })
    await expect.poll(() => received).toBe(true)
    if (action === 'stop') await monitor(page).uncheck()
    if (action === 'person') await page.locator('[data-person-id="1"] .salesperson-select').click()
    if (action === 'account') await page.evaluate(async () => {
      const { identity, setAccount } = await import('/src/state/account.js')
      setAccount({ ...identity.account, id: 'isolated-other-account' })
    })
    if (action === 'unmount') {
      await page.getByRole('navigation', { name: '主导航' }).getByRole('link', { name: '开奖数据' }).click()
      await expect(page).toHaveURL('/issues')
      await expect(page.locator('#quick-stat')).toHaveCount(0)
    }
    release(); await page.waitForTimeout(1100)
    expect(requests).toHaveLength(0)
    if (action === 'account') { await expect(monitor(page)).not.toBeChecked(); await expect(page.getByLabel('原文录入', { exact: true })).toHaveValue('') }
  })
}

test('pending clipboard read is dropped on reassignment; denial can recover without a submission', async ({ page }) => {
  const requests = trackQueue(page)
  await login(page)
  await page.evaluate(() => { testClipboard.deny = true })
  await monitor(page).click()
  await expect(page.locator('.clipboard-status')).toContainText('权限')
  await expect(monitor(page)).not.toBeChecked()
  await page.evaluate(() => { testClipboard.deny = false })
  await monitor(page).check()
  await page.evaluate(() => { testClipboard.hold = true })
  await expect.poll(() => page.evaluate(() => testClipboard.pending)).toBe(true)
  await page.locator('[data-person-id="1"] .salesperson-select').click()
  await page.evaluate(() => { testClipboard.text = '特码 05 各19'; testClipboard.release(testClipboard.text) })
  await expect(page.locator('.clipboard-status')).toContainText('归属已切换')
  await page.waitForTimeout(1100)
  expect(requests).toHaveLength(0)
  await expect(page.getByLabel('原文录入', { exact: true })).toHaveValue('')
})

test('automatic order refresh respects drafts, focus, toggle, errors and selected rows', async ({ page }) => {
  const errors = []; page.on('pageerror', error => errors.push(error.message))
  await login(page)
  const first = await manual(page, 41)
  await expect(row(page, first.id)).toBeVisible({ timeout: 7000 })
  await row(page, first.id).getByRole('checkbox').check()
  await page.getByLabel('快选金额', { exact: true }).fill('12')
  await page.locator('.params b').click()
  const second = await manual(page, 42)
  await page.waitForTimeout(2300); await expect(row(page, second.id)).toHaveCount(0)
  await page.getByLabel('快选金额', { exact: true }).fill(''); await page.locator('.params b').click()
  await expect(row(page, second.id)).toBeVisible({ timeout: 7000 })
  await expect(row(page, first.id).getByRole('checkbox')).toBeChecked()
  await page.getByLabel('原文录入', { exact: true }).fill('未提交的草稿')
  const third = await manual(page, 43)
  await page.waitForTimeout(2300); await expect(row(page, third.id)).toHaveCount(0)
  await page.getByRole('button', { name: '清空', exact: true }).click()
  await expect(row(page, third.id)).toBeVisible({ timeout: 7000 })
  await page.getByLabel('原文录入', { exact: true }).focus()
  const fourth = await manual(page, 44)
  await page.waitForTimeout(2300); await expect(row(page, fourth.id)).toHaveCount(0)
  await page.locator('.params b').click()
  await expect(row(page, fourth.id)).toBeVisible({ timeout: 7000 })
  await page.route('**/api/bets/tema?*', route => route.fulfill({ status: 503, contentType: 'application/json', body: JSON.stringify({ message: 'isolated refresh failure' }) }))
  // A real new order changes the signature; unchanged signatures deliberately avoid full reads now.
  await manual(page, 49)
  await expect(page.locator('.order-error')).toContainText('isolated refresh failure', { timeout: 7000 })
  await expect(row(page, first.id)).toBeVisible(); await expect(row(page, first.id).getByRole('checkbox')).toBeChecked()
  await page.unroute('**/api/bets/tema?*')
  await page.getByRole('switch', { name: '自动刷新单据' }).uncheck()
  const fifth = await manual(page, 45)
  await page.waitForTimeout(2300); await expect(row(page, fifth.id)).toHaveCount(0)
  await page.getByRole('switch', { name: '自动刷新单据' }).check()
  await expect(row(page, fifth.id)).toBeVisible({ timeout: 7000 })
  expect(errors).toEqual([])
})

test('a draft started during an automatic refresh keeps the old snapshot until editing ends', async ({ page }) => {
  await login(page)
  const first = await manual(page, 46)
  await expect(row(page, first.id)).toBeVisible({ timeout: 7000 })
  await page.getByRole('switch', { name: '自动刷新单据' }).uncheck()
  const next = await manual(page, 47)
  let release, received = false
  const gate = new Promise(resolve => { release = resolve })
  await page.route('**/api/bets/tema?*', async route => {
    const response = await route.fetch(); received = true
    await gate; await route.fulfill({ response })
  }, { times: 1 })
  await page.getByRole('switch', { name: '自动刷新单据' }).check()
  await expect.poll(() => received).toBe(true)
  await page.getByLabel('原文录入', { exact: true }).fill('正在编辑')
  release(); await page.waitForTimeout(2300)
  await expect(row(page, next.id)).toHaveCount(0); await expect(row(page, first.id)).toBeVisible()
  await page.getByRole('button', { name: '清空', exact: true }).click()
  await expect(row(page, next.id)).toBeVisible({ timeout: 7000 })
})

test('old account responses cannot restore the prior order list', async ({ page }) => {
  await login(page)
  const first = await manual(page, 48)
  await expect(row(page, first.id)).toBeVisible({ timeout: 7000 })
  let release, received = false, old = true
  const gate = new Promise(resolve => { release = resolve })
  await page.route('**/api/bets/tema?*', async route => {
    const response = await route.fetch(), body = await response.json()
    if (old) { old = false; received = true; await gate; return route.fulfill({ response }) }
    body.data = { ...body.data, items: [], total: 0, page: 1, hasMore: false, viewRevision: 'other-account', summary: { amount: '0.00', rebate: null, win: null, settlement: null } }
    return route.fulfill({ response, json: body })
  })
  await manual(page, 49)
  await expect.poll(() => received).toBe(true)
  // The identity transition is simulated; this specifically verifies UI response ownership.
  await page.evaluate(async () => {
    const { identity, setAccount } = await import('/src/state/account.js')
    setAccount({ ...identity.account, id: 'isolated-new-reader' })
  })
  await expect(page.locator('.intake-empty')).toBeVisible()
  release(); await page.waitForTimeout(1100)
  await expect(row(page, first.id)).toHaveCount(0)
  await expect(page.locator('.intake-empty')).toBeVisible()
})

test('pasting an image saves the original while reporting that OCR is unavailable', async ({ page }) => {
  const requests = trackQueue(page), uploads = []
  page.on('request', req => { if (/ocr|upload|recogniz/i.test(req.url()) && req.method() === 'POST') uploads.push(req.url()) })
  await login(page)
  const png = Array.from(Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+j2ioAAAAASUVORK5CYII=', 'base64'))
  await page.getByLabel('原文录入', { exact: true }).evaluate((el, bytes) => {
    const clipboardData = new DataTransfer()
    clipboardData.items.add(new File([new Uint8Array(bytes)], 'synthetic.png', { type: 'image/png' }))
    el.dispatchEvent(new ClipboardEvent('paste', { clipboardData, bubbles: true, cancelable: true }))
  }, png)
  const dialog = page.getByRole('dialog', { name: '图片识别' })
  await expect(dialog).toBeVisible()
  await expect(dialog).toContainText('未配置 OCR')
  await expect(dialog.locator('img')).toHaveAttribute('src', /\/api\/bets\/quick\/image-cases\/img_[^/]+\/image/)
  expect(requests).toHaveLength(0); expect(uploads).toHaveLength(0)
})

test('desktop work area scrolls internally; mobile remains in normal flow with all controls accessible', async ({ page }) => {
  const errors = []; page.on('pageerror', error => errors.push(error.message))
  await login(page)
  await page.setViewportSize({ width: 1580, height: 900 })
  const pickerLayout = await page.locator('.number-entry-layout.with-conditions').boundingBox()
  const pickerCard = await page.locator('.number-entry-layout.with-conditions > .picker-card').nth(0).boundingBox()
  const conditionsCard = await page.locator('.number-entry-layout.with-conditions > .picker-card').nth(1).boundingBox()
  expect(pickerLayout).not.toBeNull(); expect(pickerCard).not.toBeNull(); expect(conditionsCard).not.toBeNull()
  const availableWidth = pickerLayout.width - 6
  expect(pickerCard.width / availableWidth).toBeGreaterThan(0.34)
  expect(pickerCard.width / availableWidth).toBeLessThan(0.36)
  expect(conditionsCard.width / availableWidth).toBeGreaterThan(0.64)
  expect(conditionsCard.width / availableWidth).toBeLessThan(0.66)
  await page.setViewportSize({ width: 1440, height: 1000 })
  await expect(page.locator('#sales-number-entry')).toBeVisible()
  await page.getByRole('button', { name: '⌃ 收起选号区', exact: true }).click()
  await expect(page.getByLabel('原文录入', { exact: true })).toBeVisible()
  await expect(page.locator('.order-overview')).toBeVisible()
  await expect(page.locator('.quick-task-list')).toHaveCount(0)
  await page.screenshot({ path: path.resolve('../docs/verification/local-workbench-desktop.png') })
  await page.locator('[data-person-id="8"] .salesperson-select').click()
  await expect(page.locator('.intake-empty')).toContainText('当期暂无统计单据')
  await expect(page.locator('.shared-sidebar-notice')).toHaveCount(0)
  await page.screenshot({ path: path.resolve('../docs/verification/local-workbench-desktop-empty.png') })
  expect(await page.evaluate(() => document.documentElement.scrollHeight)).toBeLessThanOrEqual(1000)
  await page.getByRole('button', { name: '⌄ 展开选号区', exact: true }).click()
  await page.locator('.sales-results-scroll').evaluate(el => { el.scrollTop = el.scrollHeight })
  expect(await page.locator('.sales-results-scroll').evaluate(el => el.scrollTop)).toBeGreaterThan(0)
  expect(await page.evaluate(() => window.scrollY)).toBe(0)
  await page.setViewportSize({ width: 800, height: 650 })
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(800)
  expect(await page.evaluate(() => document.documentElement.scrollHeight)).toBeLessThanOrEqual(650)
  await page.setViewportSize({ width: 1440, height: 1000 })
  await page.getByRole('button', { name: '⌃ 收起选号区', exact: true }).click()
  await page.setViewportSize({ width: 390, height: 844 })
  await page.evaluate(() => window.scrollTo(0, 0))
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(390)
  await expect(page.locator('.quick-entry-heading')).toBeVisible()
  await page.screenshot({ path: path.resolve('../docs/verification/local-workbench-mobile.png') })
  await page.locator('.quick-actions').scrollIntoViewIfNeeded()
  await expect(monitor(page)).toBeVisible()
  await page.screenshot({ path: path.resolve('../docs/verification/local-workbench-mobile-actions.png') })
  await page.getByRole('button', { name: '⌄ 展开选号区', exact: true }).click()
  await page.getByRole('button', { name: '连码', exact: true }).click()
  await page.getByLabel('单注金额', { exact: true }).fill('2')
  expect(errors).toEqual([])
})

test('desktop sales panels keep the source 1579x901 workbench bounds', async ({ page }) => {
  await page.setViewportSize({ width: 1579, height: 901 })
  await login(page)
  // Geometry includes the first condition button. Login and order reads can
  // finish before the separate condition catalogue request has rendered.
  await expect(page.locator('.quick-conditions .condition-group button')).toHaveCount(100)
  const selectors = ['.params', '.sales-results-scroll', '.number-entry-layout.with-conditions', '.number-entry-layout.with-conditions > .picker-card:first-child', '.number-entry-layout.with-conditions > .picker-card:nth-child(2)', '.number-entry-layout .card-heading', '.number-amount-columns>div:first-child', '.quick-conditions', '.quick-conditions .condition-group', '.quick-conditions .condition-group button', '.order-toolbar', '.quick-entry', '.intake-orders']
  const geometry = await page.evaluate(selectors => Object.fromEntries(selectors.map(selector => {
    const element = document.querySelector(selector)
    if (!element) return [selector, null]
    const rect = element.getBoundingClientRect()
    return [selector, { x: +rect.x.toFixed(1), y: +rect.y.toFixed(1), width: +rect.width.toFixed(1), height: +rect.height.toFixed(1) }]
  })), selectors)
  const source = {
    '.params': { x: 262, y: 166, width: 1305, height: 55 },
    '.sales-results-scroll': { x: 262, y: 227, width: 1305, height: 666 },
    '.number-entry-layout.with-conditions': { x: 262, y: 227, width: 1290, height: 357 },
    '.number-entry-layout.with-conditions > .picker-card:first-child': { x: 269, y: 234, width: 440, height: 343 },
    '.number-entry-layout.with-conditions > .picker-card:nth-child(2)': { x: 717, y: 234, width: 828, height: 343 },
    '.number-entry-layout .card-heading': { x: 276, y: 241, width: 426, height: 36 },
    '.number-amount-columns>div:first-child': { x: 276, y: 282, width: 81.2, height: 288 },
    '.quick-conditions': { x: 717, y: 234, width: 828, height: 343 },
    '.quick-conditions .condition-group': { x: 724, y: 282, width: 814, height: 240 },
    '.quick-conditions .condition-group button': { x: 724, y: 282, width: 43, height: 30 },
    '.order-toolbar': { x: 262, y: 588, width: 1290, height: 36 },
    '.quick-entry': { x: 262, y: 628, width: 1290 },
    '.intake-orders': { x: 262, width: 1290 }
  }
  for (const [selector, dimensions] of Object.entries(source)) {
    for (const [dimension, expected] of Object.entries(dimensions)) {
      expect(Math.abs(geometry[selector][dimension] - expected), `${selector} ${dimension}`).toBeLessThanOrEqual(1)
    }
  }
  const quickGrid = await page.locator('.quick-conditions .condition-group').evaluate(element => {
    const buttons = [...element.querySelectorAll('button')]
    return { count: buttons.length, rows: new Set(buttons.map(button => Math.round(button.getBoundingClientRect().y))).size, clientHeight: element.clientHeight, scrollHeight: element.scrollHeight }
  })
  expect(quickGrid.count).toBe(100)
  expect(quickGrid.rows).toBe(7)
  expect(quickGrid.scrollHeight).toBeLessThanOrEqual(quickGrid.clientHeight + 1)
  await page.screenshot({ path: path.resolve('../docs/verification/local-workbench-source-desktop-2026-11-26.png') })
})
