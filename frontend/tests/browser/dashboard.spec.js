import { test, expect } from '@playwright/test'
import path from 'node:path'

const consoleErrors = new WeakMap()
test.beforeEach(({ page }) => {
  const errors = []; consoleErrors.set(page, errors)
  page.on('pageerror', error => errors.push(error.message))
})
test.afterEach(({ page }) => expect(consoleErrors.get(page)).toEqual([]))

async function login(page) {
  await page.goto('/')
  await page.getByLabel('access', { exact: true }).fill('local-demo-gate')
  await page.getByRole('button', { name: '下一步', exact: true }).click()
  await page.getByLabel('账号', { exact: true }).fill('demo@example.test')
  await page.getByLabel('密码', { exact: true }).fill('ChangeMe_12345')
  await page.getByRole('button', { name: '登录', exact: true }).click()
  await expect(page).toHaveURL('/')
  await expect(page.locator('.dc-number-columns tbody tr')).toHaveCount(49)
  await page.getByRole('switch', { name: '自动', exact: true }).uncheck()
}
const dataRow = (page, selection) => page.locator(`.dc-main .dc-table tbody tr[data-selection="${selection}"]`)
const sourceDialog = page => page.getByRole('dialog', { name: '投注来源列表', exact: true })
async function group(page, name) {
  await page.getByRole('button', { name: `查看${name}汇总`, exact: true }).click()
  await expect(page.locator('.dc-toolbar>b')).toHaveText(`${name}投注明细`)
  await expect(page.locator('.dc-loading')).toHaveCount(0)
}
async function data(response) { expect(response.ok(), await response.text()).toBeTruthy(); return (await response.json()).data }
const summaryGroups=snapshot=>snapshot.groups.map(group=>({...group,localReplenishmentAmount:group.replenishmentAmount,replenishmentAmount:null}))

test('desktop data-center spacing matches the source proportions and mobile gutters reset', async ({ page }) => {
  await login(page)
  const issue=(await data(await page.request.get('/api/current-issue?lotteryCode=MACAU'))).current
  const summary=await data(await page.request.get(`/api/data-center/summary?lotteryCode=MACAU&issueNumber=${issue}&allSalespeople=true`))
  expect(summary).toHaveLength(8)
  expect(summary[0]).toMatchObject({code:'TEMA',name:'特码',recordedAmount:expect.any(String),grossAmount:null,replenishmentAmount:null,netAmount:null,playerWinlose:null})
  const canonical=await data(await page.request.get(`/api/data-center/snapshot?lotteryCode=MACAU&issueNumber=${issue}&allSalespeople=true`))
  expect(summary).toEqual(summaryGroups(canonical))
  expect((await page.request.get('/api/data-center/summary?lotteryCode=MACAU&issueNumber=1900001&allSalespeople=true')).status()).toBe(409)
  expect((await page.request.get('/api/data-center/summary?lotteryCode=MACAU&salespersonId=nonexistent-person&allSalespeople=true')).status()).toBe(404)
  const hongkong=await data(await page.request.get('/api/data-center/summary?lotteryCode=HONG_KONG&allSalespeople=true'))
  const hkCanonical=await data(await page.request.get('/api/data-center/snapshot?lotteryCode=HONGKONG&allSalespeople=true'))
  expect(hongkong).toEqual(summaryGroups(hkCanonical))
  const manager=await data(await page.request.get(`/api/data-center/summary?lotteryCode=MACAU&issueNumber=${issue}&allSalespeople=false`))
  const explicitManager=await data(await page.request.get(`/api/data-center/summary?lotteryCode=MACAU&issueNumber=${issue}&salespersonId=manager&allSalespeople=false`))
  expect(manager).toEqual(explicitManager)
  expect((await page.request.get(`/api/data-center/summary?lotteryCode=MACAU&allSalespeople=unknown`)).status()).toBe(422)
  const details=await data(await page.request.get(`/api/data-center/play-details?lotteryCode=MACAU&issueNumber=${issue}&playCode=TEMA&allSalespeople=true`))
  expect(details).toMatchObject({code:'TEMA',layout:'NUMBER'})
  expect(details.rows).toHaveLength(49)
  const numbers=await data(await page.request.get(`/api/data-center/tema-numbers?lotteryCode=MACAU&issueNumber=${issue}&allSalespeople=true`))
  expect(numbers).toHaveLength(49)
  expect(numbers[0]).toHaveProperty('remainingPayout',null)
  const directTema=await data(await page.request.get(`/api/data-center/tema-bet-records?lotteryCode=MACAU&issueNumber=${issue}&number=1&page=1&pageSize=10&allSalespeople=true`))
  const genericTema=await data(await page.request.get(`/api/data-center/play-bet-records?lotteryCode=MACAU&issueNumber=${issue}&playCode=TE_MA&selection=1&page=1&pageSize=10&allSalespeople=true`))
  expect(directTema).toMatchObject({page:1,pageSize:10,total:genericTema.total,hasMore:genericTema.hasMore})
  expect(directTema.items).toEqual(genericTema.items)
  await page.setViewportSize({ width: 1564, height: 901 })
  const desktop = await page.evaluate(() => ({
    contentLeft: document.querySelector('.dc-layout').getBoundingClientRect().left,
    summaryWidth: document.querySelector('.dc-board').getBoundingClientRect().width,
    gutter: getComputedStyle(document.querySelector('.data-center-view')).marginLeft
  }))
  expect(desktop.contentLeft).toBe(34)
  expect(desktop.summaryWidth).toBe(306)
  expect(desktop.gutter).toBe('12px')
  const zodiacColumns = await page.locator('.dc-zodiac-grid').evaluate(element => getComputedStyle(element).gridTemplateColumns.trim().split(/\s+/).length)
  expect(zodiacColumns).toBe(12)
  await expect(page.locator('.dc-window')).toHaveAttribute('data-known', 'false')
  await expect(page.locator('.dc-window')).toContainText('时段未知')
  await page.setViewportSize({ width: 390, height: 844 })
  await expect(page.locator('html')).toHaveJSProperty('scrollWidth', 390)
  await expect(page.locator('.data-center-view')).toHaveCSS('margin-left', '0px')
})

test('source desktop dashboard viewport preserves its four-column work area and side summary', async ({page}) => {
  await login(page)
  await page.setViewportSize({width:1265,height:1314})
  const layout=await page.evaluate(()=>{
    const rect=selector=>{const r=document.querySelector(selector).getBoundingClientRect();return{x:r.x,y:r.y,width:r.width,height:r.height,right:r.right,bottom:r.bottom}}
    return {layout:rect('.dc-layout'),main:rect('.dc-main'),board:rect('.dc-board'),columns:[...document.querySelectorAll('.dc-number-columns>.dc-table-scroll')].map(e=>{const r=e.getBoundingClientRect();return{x:r.x,right:r.right,width:r.width}}),viewport:{width:innerWidth,height:innerHeight}}
  })
  expect(layout.viewport).toEqual({width:1265,height:1314})
  expect(layout.columns).toHaveLength(4)
  expect(layout.main.right).toBeLessThanOrEqual(layout.board.x)
  expect(layout.board.right).toBeLessThanOrEqual(1265)
  for(const column of layout.columns){expect(column.width).toBeGreaterThan(150);expect(column.x).toBeGreaterThanOrEqual(layout.main.x)}
  expect(await page.locator('.dc-zodiac-grid').evaluate(element => getComputedStyle(element).gridTemplateColumns.trim().split(/\s+/).length)).toBe(12)
  await expect(page.locator('.dc-window')).toContainText('时段未知')
  await page.screenshot({path:path.resolve('../docs/verification/local-dashboard-source-desktop-1265-2026-11-26.png'),fullPage:true})
})

test('verified display-window response controls the countdown and rejects stale issue data', async ({ page }) => {
  await page.clock.install({ time: new Date('2026-11-24T10:00:00.000Z') })
  await login(page)
  const issue = (await data(await page.request.get('/api/current-issue?lotteryCode=MACAU'))).current
  let variant = 'stale'
  await page.route('**/api/data-center/display-window?*', route => route.fulfill({ json: { code: 0, data: {
    lotteryCode: variant === 'wrong-market' ? 'HONGKONG' : 'MACAU', issueNumber: variant === 'stale' ? '1999001' : issue, issueStatus: 'OPEN', available: true,
    displayAt: variant === 'invalid-date' ? 'not-a-date' : '2026-11-24T09:00:00.000Z',
    endsAt: variant === 'reverse-window' ? '2026-11-24T08:59:00.000Z' : '2026-11-24T10:02:00.000Z'
  } } }))
  await page.locator('.dc-refresh').getByRole('button', { name: '刷新', exact: true }).click()
  await expect(page.locator('.dc-window')).toHaveAttribute('data-known', 'false')
  for (const rejected of ['wrong-market', 'invalid-date', 'reverse-window']) {
    variant = rejected
    await page.locator('.dc-refresh').getByRole('button', { name: '刷新', exact: true }).click()
    await expect(page.locator('.dc-window')).toHaveAttribute('data-known', 'false')
  }
  variant = 'valid'
  await page.locator('.dc-refresh').getByRole('button', { name: '刷新', exact: true }).click()
  await expect(page.locator('.dc-window')).toHaveAttribute('data-known', 'true')
  await expect(page.locator('.dc-window')).toHaveText(/距开奖：00:01:\d{2}/)
  await page.screenshot({ path: path.resolve('../docs/verification/local-dashboard-window-countdown-2026-11-26.png') })
  const countdownSeconds = async () => {
    const text = await page.locator('.dc-window').innerText()
    const [, hours, minutes, seconds] = text.match(/(\d{2}):(\d{2}):(\d{2})$/)
    return Number(hours) * 3600 + Number(minutes) * 60 + Number(seconds)
  }
  const before = await countdownSeconds()
  await page.clock.fastForward(10000)
  await expect.poll(countdownSeconds).toBeLessThan(before - 5)
})

test('display-window telemetry failure does not delay or erase the data-center snapshot', async ({ page }) => {
  await page.route('**/api/data-center/display-window?*', route => route.abort('failed'))
  await login(page)
  await expect(page.locator('.dc-number-columns tbody tr')).toHaveCount(49)
  await expect(page.locator('.dc-window')).toHaveAttribute('data-known', 'false')
  await expect(page.locator('.dc-window')).toContainText('时段未知')
})

test('49 numbers, amount/count ordering, historical odds and complete paged sources', async ({ page }) => {
  expect((await page.request.get('/api/data-center/snapshot')).status()).toBe(401)
  expect((await page.request.get('/api/data-center/display-window?lotteryCode=MACAU')).status()).toBe(401)
  await login(page)
  const windowResponse = await page.request.get('/api/data-center/display-window?lotteryCode=MACAU')
  expect(windowResponse.ok()).toBeTruthy()
  const displayWindow = (await windowResponse.json()).data
  expect(displayWindow.lotteryCode).toBe('MACAU')
  expect(displayWindow.available).toBe(false)
  expect(displayWindow.displayAt).toBeNull()
  expect(displayWindow.endsAt).toBeNull()
  expect(displayWindow.message).toContain('保持未知')
  const hongKongWindowResponse = await page.request.get('/api/data-center/display-window?lotteryCode=HONGKONG')
  expect(hongKongWindowResponse.ok()).toBeTruthy()
  const hongKongWindow = (await hongKongWindowResponse.json()).data
  expect(hongKongWindow.lotteryCode).toBe('HONGKONG')
  expect(hongKongWindow.available).toBe(false)
  expect(hongKongWindow.displayAt).toBeNull()
  const rows = page.locator('.dc-number-columns tbody tr')
  await expect(rows.first()).toHaveAttribute('data-selection', '2')
  await expect(dataRow(page, '1').locator('td').nth(1)).toHaveText('48.00')
  await expect(dataRow(page, '1').getByRole('button')).toHaveText('13.00')
  await expect(dataRow(page, '1').locator('td').nth(3)).toHaveText('—')
  await page.getByRole('button', { name: '次数', exact: true }).click()
  await expect(rows.first()).toHaveAttribute('data-selection', '1')
  await expect(dataRow(page, '1').locator('td').nth(4)).toHaveText('13')
  await page.getByRole('button', { name: '金额', exact: true }).click()
  await page.screenshot({ path: path.resolve('../docs/verification/local-dashboard-desktop.png'), fullPage: true })
  const trigger = page.getByRole('button', { name: '查看 1 来源', exact: true })
  await trigger.click()
  const dialog = sourceDialog(page)
  await expect(dialog.locator('tbody tr')).toHaveCount(10)
  await expect(dialog).toContainText('第 1 / 2 页，共 13 条')
  await expect(dialog.locator('tbody')).toContainText('01@60.00')
  await expect(dialog.locator('tbody')).toContainText('01@47.00')
  await expect(dialog.locator('tbody tr').first().locator('td').nth(5)).toHaveText('—')
  await page.screenshot({ path: path.resolve('../docs/verification/local-dashboard-sources-desktop.png') })
  await dialog.getByRole('button', { name: '下一页', exact: true }).click()
  await expect(dialog.locator('tbody tr')).toHaveCount(3)
  await expect(dialog.locator('.dc-source-pagination')).toContainText('第 2 / 2 页')
  await expect(dialog.getByRole('button', { name: '下一页', exact: true })).toBeDisabled()
  await dialog.getByRole('button', { name: '上一页', exact: true }).click()
  await expect(dialog.locator('tbody tr')).toHaveCount(10)
  await dialog.getByRole('button', { name: '下一页', exact: true }).focus(); await page.keyboard.press('Tab')
  await expect(dialog.getByRole('button', { name: '关闭来源列表', exact: true })).toBeFocused()
  await dialog.press('Escape')
  await expect(dialog).toHaveCount(0); await expect(trigger).toBeFocused()
})

test('keyboard salesperson filtering, all eight groups and 50-plus combination expansion', async ({ page }) => {
  await login(page)
  const staff = page.getByRole('combobox', { name: '搜索业务员' })
  await staff.fill('来源验证')
  await staff.press('ArrowDown'); await staff.press('Enter')
  await expect(dataRow(page, '1').getByRole('button')).toHaveText('1.00')
  await expect(dataRow(page, '1').locator('td').nth(1)).toHaveText('60.00')
  await expect(dataRow(page, '2').locator('td').nth(2)).toHaveText('0.00')
  await page.getByRole('button', { name: '清除业务员筛选' }).click()
  await expect(dataRow(page, '1').getByRole('button')).toHaveText('13.00')
  await group(page, '平码')
  await expect(page.locator('.dc-table tbody tr')).toHaveCount(49)
  await expect(dataRow(page, '49').getByRole('button')).toHaveText('0.30')
  await group(page, '平特尾')
  await expect(page.locator('.dc-table tbody tr')).toHaveCount(10)
  await expect(dataRow(page, '0尾').getByRole('button')).toHaveText('2.00')
  await group(page, '平特肖')
  await expect(page.locator('.dc-table tbody tr')).toHaveCount(12)
  await expect(dataRow(page, '马').getByRole('button')).toHaveText('3.00')
  await group(page, '连码')
  const three = page.locator('.dc-combination-group').filter({ has: page.locator('header>b', { hasText: '三中三' }) })
  const two = page.locator('.dc-combination-group').filter({ has: page.locator('header>b', { hasText: '二全中' }) })
  await expect(three.locator('tbody tr')).toHaveCount(50)
  await expect(three.locator('header')).toContainText('55 组 · 55.00 元')
  await three.getByRole('button', { name: '加载更多（50/55）', exact: true }).click()
  await expect(three.locator('tbody tr')).toHaveCount(55)
  await expect(three.getByRole('button', { name: /加载更多/ })).toHaveCount(0)
  await expect(two.locator('tbody tr')).toHaveCount(1)
  await page.evaluate(() => window.scrollTo(0, 0))
  await expect(page.locator('.dc-filter')).toBeInViewport()
  await page.screenshot({ path: path.resolve('../docs/verification/local-dashboard-combinations.png'), fullPage: true })
  for (const [name, amount] of [['不中','4.00'],['生肖连','5.00'],['尾数连','6.00']]) {
    await group(page, name)
    await expect(page.locator('.dc-table tbody tr')).toHaveCount(1)
    await expect(page.locator('.dc-table tbody button')).toHaveText(amount)
    await page.locator('.dc-table tbody button').click()
    await expect(sourceDialog(page).locator('tbody tr')).toHaveCount(1)
    await expect(sourceDialog(page).locator('tbody tr').first().locator('td').nth(4)).toHaveText(amount)
    await sourceDialog(page).getByRole('button', { name: '关闭来源列表', exact: true }).click()
  }
})

test('a later scope wins over an older refresh and network failures can retry', async ({ page }) => {
  await login(page)
  let releaseOld, oldStarted
  const release = new Promise(resolve => { releaseOld = resolve })
  const started = new Promise(resolve => { oldStarted = resolve })
  let delayed = false, oldRequest
  await page.route('**/api/data-center/snapshot?*', async route => {
    if (!delayed) { delayed = true; oldRequest = route.request(); const response = await route.fetch(); oldStarted(); await release; try { await route.fulfill({ response }) } catch {} }
    else await route.continue()
  })
  await page.locator('.dc-refresh').getByRole('button', { name: '刷新', exact: true }).click()
  await started
  const oldCanceled = page.waitForEvent('requestfailed', request => request === oldRequest)
  await group(page, '平码')
  releaseOld(); await oldCanceled
  expect(oldRequest.failure()).toBeTruthy()
  await expect(page.locator('.dc-toolbar>b')).toHaveText('平码投注明细')
  await expect(dataRow(page, '49').getByRole('button')).toHaveText('0.30')
  await page.unroute('**/api/data-center/snapshot?*')
  await page.route('**/api/data-center/snapshot?*', route => route.abort('failed'), { times: 1 })
  await page.locator('.dc-refresh').getByRole('button', { name: '刷新', exact: true }).click()
  await expect(page.locator('.data-center-view').getByRole('alert')).toBeVisible()
  await expect(page.locator('.dc-table')).toHaveCount(0)
  await page.getByRole('button', { name: '重新加载', exact: true }).click()
  await expect(dataRow(page, '49').getByRole('button')).toHaveText('0.30')
})

test('number selection validates and deduplicates, then confirms one idempotent local replenishment log', async ({ page }) => {
  await login(page)
  const writes = []
  page.on('request', request => { if (request.method() === 'POST') writes.push(request.url()) })
  await page.getByRole('button', { name: /^吃个数/ }).click()
  const dialog = page.getByRole('dialog', { name: '吃个数', exact: true })
  await dialog.getByPlaceholder('请输入保留金额').fill('5')
  await dialog.getByPlaceholder('例如：01 02 49').fill('00 50')
  await dialog.getByRole('button', { name: '加入号码', exact: true }).click()
  await expect(dialog.getByRole('alert')).toContainText('超出 01–49')
  await expect(dialog.getByRole('checkbox', { checked: true })).toHaveCount(0)
  await dialog.getByPlaceholder('例如：01 02 49').fill('01 1 02 49')
  await dialog.getByRole('button', { name: '加入号码', exact: true }).click()
  await expect(dialog.getByRole('checkbox', { checked: true })).toHaveCount(3)
  await page.setViewportSize({ width: 390, height: 844 })
  await expect(page.locator('html')).toHaveJSProperty('scrollWidth', 390)
  await expect(dialog.getByRole('button', { name: '生成补货方案', exact: true })).toBeInViewport()
  await page.screenshot({ path: path.resolve('../docs/verification/local-dashboard-picker-mobile.png') })
  await dialog.getByRole('button', { name: '生成补货方案', exact: true }).click()
  const preview = page.getByRole('dialog', { name: '核对补货方案' })
  await expect(preview).toBeVisible()
  await expect(preview).toContainText('本地试算 · 吃个数')
  await expect(preview).toContainText('不扣钱包、不下注、不结算')
  await expect(preview.locator('.dc-plan-rows>div')).toHaveCount(3)
  await expect(preview).toContainText('23.00')
  await expect(page.locator('html')).toHaveJSProperty('scrollWidth', 390)
  await expect(preview.getByRole('button', { name: '确认记录本地补货', exact: true })).toBeInViewport()
  await preview.getByRole('button', { name: '确认记录本地补货', exact: true }).click()
  await expect(page.getByRole('status').filter({ hasText: '本地补货操作已记录' })).toBeVisible()
  await expect.poll(() => writes.length).toBe(1)
  const records = await data(await page.request.get('/api/data-center/tema-replenishment-records?lotteryCode=MACAU&issueNumber=2026327'))
  expect(Array.isArray(records)).toBe(true)
  expect(records).toHaveLength(1)
  expect(records[0].numbers).toBe('1,2')
  expect(records[0].totalAmount).toBe('23.00')
  expect(records[0].affectsWallet).toBe(false)
  const current = await data(await page.request.get('/api/data-center/snapshot?lotteryCode=MACAU&issueNumber=2026327&playCode=TEMA'))
  expect(current.rows[0].replenishmentAmount).toBe('8.00')
  expect(current.rows[1].replenishmentAmount).toBe('15.00')
  expect(current.groups[0].replenishmentAmount).toBe('23.00')
})

test('mobile content has internal table scrolling and reachable source footer', async ({ page }) => {
  await login(page)
  await page.setViewportSize({ width: 390, height: 844 })
  await expect(page.locator('html')).toHaveJSProperty('scrollWidth', 390)
  await expect(page.locator('.dc-window')).toBeVisible()
  await expect(page.locator('.dc-window')).toContainText('时段未知')
  await expect(page.locator('.dc-refresh')).toBeVisible()
  await page.screenshot({ path: path.resolve('../docs/verification/local-dashboard-mobile.png') })
  await page.getByRole('button', { name: '查看 1 来源', exact: true }).click()
  const dialog = sourceDialog(page)
  await expect(dialog.locator('tbody tr')).toHaveCount(10)
  await dialog.getByRole('button', { name: '下一页', exact: true }).scrollIntoViewIfNeeded()
  const bounds = await dialog.boundingBox(), footer = await dialog.locator('.dc-source-pagination').boundingBox()
  expect(bounds.x).toBeGreaterThanOrEqual(0); expect(bounds.x+bounds.width).toBeLessThanOrEqual(390)
  expect(footer.y+footer.height).toBeLessThanOrEqual(844)
  await expect(dialog.getByRole('button', { name: '下一页', exact: true })).toBeInViewport()
  expect(await dialog.locator('.dc-source-scroll').evaluate(el => el.scrollWidth > el.clientWidth)).toBe(true)
  await expect(page.locator('html')).toHaveJSProperty('scrollWidth', 390)
  await page.screenshot({ path: path.resolve('../docs/verification/local-dashboard-sources-mobile.png') })
  await dialog.getByRole('button', { name: '下一页', exact: true }).click()
  await expect(dialog.locator('tbody tr')).toHaveCount(3)
})

test('malformed replenishment history is an error instead of a fabricated empty state', async ({ page }) => {
  await login(page)
  let malformed = false, hit = 0
  await page.route('**/api/data-center/tema-replenishment-records*', route => {
    hit++
    const data = malformed ? { malformed: [] } : [{ id: 'preserved-record', issueNumber: '2026327', items: [{ number: 1, amount: '1.00' }], totalAmount: '1.00', createdAt: '2026-11-27T10:00:00+08:00', operationType: 'AVERAGE', numberCount: 1 }]
    return route.fulfill({ json: { code: '0', data, message: '' } })
  })
  const first = page.waitForResponse(r => r.url().includes('/api/data-center/tema-replenishment-records'))
  await page.locator('.dc-refresh').getByRole('button', { name: '刷新', exact: true }).click()
  await first
  await expect.poll(() => hit).toBeGreaterThan(0)
  await expect(page.locator('.dc-replenishment-record')).toHaveCount(1)
  malformed = true
  const second = page.waitForResponse(r => r.url().includes('/api/data-center/tema-replenishment-records'))
  await page.locator('.dc-refresh').getByRole('button', { name: '刷新', exact: true }).click()
  await second
  await expect(page.locator('.dc-eating-records .dc-error')).toContainText('补货记录响应格式无效')
  await expect(page.locator('.dc-replenishment-record')).toHaveCount(1)
  await expect(page.locator('.dc-eating-records .dc-empty')).toHaveCount(0)
})

test('order removal rejects an old source revision and refreshes the exact amount', async ({ page }) => {
  await login(page)
  const issue = await data(await page.request.get('/api/current-issue?lotteryCode=MACAU'))
  const created = await data(await page.request.post('/api/bets/tema', { data: { requestId: crypto.randomUUID(), salespersonId: 'manager', lotteryCode: 'MACAU', issueNumber: issue.current, items: [{ number: 1, amount: '7.00' }] } }))
  await page.locator('.dc-refresh').getByRole('button', { name: '刷新', exact: true }).click()
  await expect(dataRow(page, '1').getByRole('button')).toHaveText('20.00')
  await page.getByRole('button', { name: '查看 1 来源', exact: true }).click()
  const dialog = sourceDialog(page)
  await expect(dialog).toContainText('第 1 / 2 页，共 14 条')
  const params = new URLSearchParams({ requestId: crypto.randomUUID(), expectedRevision: created.order.revision || 0 })
  await data(await page.request.delete(`/api/bets/tema/${created.order.id}?${params}`))
  await dialog.getByRole('button', { name: '下一页', exact: true }).click()
  await expect(dialog.getByRole('alert')).toContainText('数据中心内容已变化')
  await expect(dialog.locator('tbody tr')).toHaveCount(0)
  await dialog.getByRole('button', { name: '关闭并刷新', exact: true }).click()
  await expect(dialog).toHaveCount(0)
  await expect(dataRow(page, '1').getByRole('button')).toHaveText('13.00')
})

