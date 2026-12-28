import { test, expect } from '@playwright/test'
import path from 'node:path'

const evidenceDir = path.resolve('../docs/verification')

async function login(page, path = '/sales/add') {
  await page.goto('/login')
  await page.getByLabel('access', { exact: true }).fill('local-demo-gate')
  await page.getByRole('button', { name: '下一步', exact: true }).click()
  await page.getByLabel('账号', { exact: true }).fill('demo@example.test')
  await page.getByLabel('密码', { exact: true }).fill('ChangeMe_12345')
  await page.getByRole('button', { name: '登录', exact: true }).click()
  await expect(page).toHaveURL('/')
  await page.goto(path)
  await expect(page.getByRole('heading', { name: /添加业务员|修改业务员|管理员补货配置/ })).toBeVisible()
  await expect(page.locator('.config-table tbody tr')).toHaveCount(29)
}

test('new salesperson form persists all 41 variants and fixed direct scope', async ({ page }) => {
  await login(page)
  await expect(page.getByLabel('管理范围')).toHaveValue('DIRECT')
  await page.getByLabel('姓名 *').fill('网页表单验收')
  await page.getByLabel('特码赔率A').fill('52')
  await page.getByLabel('特码允许').uncheck()
  await expect(page.locator('.config-table input[aria-label$="赔率A"]')).toHaveCount(29)
  await expect(page.locator('.config-table input[aria-label$="赔率B"]')).toHaveCount(12)
  await page.getByRole('button', { name: '创建业务员' }).click()
  await expect(page).toHaveURL('/sales')
  const response = await page.request.get('/api/salespersons')
  const payload = await response.json()
  const person = payload.data.find(row => row.name === '网页表单验收')
  expect(person).toBeTruthy()
  const tema = person.playConfigs.filter(row => row.playCode === 'TE_MA')
  expect(tema).toHaveLength(1)
  expect(tema[0].odds).toBe(52)
  expect(tema[0].allowed).toBe(false)
})

test('salesperson exclusions persist and apply to quick previews', async ({ page }) => {
  await login(page)
  const name = `排除验证${Date.now()}`
  await page.getByLabel('姓名 *').fill(name)
  await page.getByLabel('特码允许',{exact:true}).check()
  await page.getByLabel('平码允许',{exact:true}).check()
  await page.getByLabel('特码赔率A',{exact:true}).fill('47')
  await page.getByLabel('平码赔率A',{exact:true}).fill('7')
  await page.getByLabel('启用规则 1',{exact:true}).check()
  await expect(page.getByLabel('规则 1 局部排除')).toHaveValue('数,肖,号,组,尾')
  await expect(page.getByLabel('规则 1 整条跳过')).toBeDisabled()
  await page.getByRole('button',{name:'添加规则',exact:true}).click()
  await page.getByLabel('规则 2 原文').fill('特码')
  await page.getByLabel('规则 2 替换为').fill('平码')
  await page.getByLabel('规则 2 整条跳过').fill('各数，澳门')
  await page.getByRole('button',{name:'创建业务员'}).click()
  await expect(page).toHaveURL('/sales')
  const people = (await (await page.request.get('/api/salespersons')).json()).data
  const salespersonId = String(people.find(p=>p.name===name).id)
  await page.goto(`/sales/add?edit=${encodeURIComponent(salespersonId)}`)
  await expect(page.getByLabel('启用规则 1',{exact:true})).toBeChecked()
  await expect(page.getByLabel('规则 2 整条跳过')).toHaveValue('各数，澳门')
  for(const [rawText,playCode,effectiveNormalizedText] of [
    ['特码 01各10 02各数20','TE_MA','特码 01各数10 02各数20'],
    ['特码 01各10','PING_MA','平码 01各数10']
  ]){
    const response=await page.request.post('/api/bets/quick/preview',{data:{salespersonId,rawText,fallbackLotteryCode:'MACAU'}})
    const body=await response.json()
    expect(response.status(),JSON.stringify(body)).toBe(200)
    expect(body.data).toMatchObject({playCode,effectiveNormalizedText})
  }
})

test('mobile form keeps tables locally scrollable without page overflow', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 })
  await login(page, '/sales/add?mobile=1')
  await expect(page.locator('html')).toHaveJSProperty('scrollWidth', 390)
  const table = page.locator('.config-table-wrap').first()
  const metrics = await table.evaluate(element => ({ width: element.clientWidth, scroll: element.scrollWidth }))
  expect(metrics.scroll).toBeGreaterThan(metrics.width)
  await page.getByRole('button', { name: '创建业务员' }).scrollIntoViewIfNeeded()
  await expect(page.getByRole('button', { name: '创建业务员' })).toBeInViewport()
})

test('a delayed template response cannot overwrite the next route or save while pending', async ({ page }) => {
  await login(page)
  let release
  let held = false
  await page.route('**/api/salespersons/template/current', async route => {
    if (!held && route.request().method() === 'GET') {
      held = true
      await new Promise(resolve => { release = resolve })
      await route.fulfill({ json: { code: '0', message: 'delayed fixture', data: [{ playCode: 'TE_MA', variantCode: 'A', allowed: true, odds: 999, rebateRate: 0 }] } })
      return
    }
    await route.continue()
  })
  await page.getByRole('button', { name: '应用模板' }).click()
  await expect.poll(() => held).toBe(true)
  await expect(page.getByRole('button', { name: '创建业务员' })).toBeDisabled()
  await page.goto('/sales/add?mobile=1')
  await expect(page.getByLabel('特码赔率A')).not.toHaveValue('999')
  release()
  await page.waitForTimeout(100)
  await expect(page).toHaveURL(/\/sales\/add\?mobile=1$/)
  await expect(page.getByLabel('特码赔率A')).not.toHaveValue('999')
})

test('desktop and mobile form evidence captures source-shaped card geometry', async ({ page }) => {
  await login(page)
  const desktop = await page.locator('.sales-form-layout>.form-page').boundingBox()
  const geometry = await page.evaluate(() => Object.fromEntries(['.sales-form-heading h2','.account-type','.page-description','.sales-form-grid','.remark-field','.preprocess-section','.play-settings'].map(selector => {
    const rect = document.querySelector(selector)?.getBoundingClientRect()
    return [selector, rect ? { x: rect.x, y: rect.y, width: rect.width, height: rect.height } : null]
  })))
  expect(geometry['.sales-form-heading h2'].y).toBeGreaterThanOrEqual(160)
  expect(geometry['.sales-form-heading h2'].y).toBeLessThanOrEqual(168)
  expect(geometry['.account-type'].y).toBeGreaterThanOrEqual(211)
  expect(geometry['.account-type'].y).toBeLessThanOrEqual(219)
  expect(geometry['.page-description'].y).toBeGreaterThanOrEqual(263)
  expect(geometry['.page-description'].y).toBeLessThanOrEqual(271)
  expect(geometry['.sales-form-grid'].y).toBeGreaterThanOrEqual(341)
  expect(geometry['.sales-form-grid'].y).toBeLessThanOrEqual(349)
  expect(desktop?.x).toBeGreaterThanOrEqual(270)
  expect(desktop?.width).toBeGreaterThan(940)
  await page.screenshot({ path: path.join(evidenceDir, 'local-sales-form-desktop-top-2026-11-27.png'), fullPage: false })
  await page.locator('.sales-form-layout>.form-page').evaluate(element => { element.scrollTop = 920 })
  await page.screenshot({ path: path.join(evidenceDir, 'local-sales-form-desktop-rules-2026-11-27.png'), fullPage: false })

  await page.setViewportSize({ width: 390, height: 844 })
  await page.goto('/sales/add?mobile=1')
  await expect(page.getByRole('heading', { name: '添加业务员', exact: true })).toBeVisible()
  const mobile = await page.locator('.sales-form-layout>.form-page').boundingBox()
  expect(mobile?.width).toBeLessThanOrEqual(390)
  await page.screenshot({ path: path.join(evidenceDir, 'local-sales-form-mobile-top-2026-11-27.png'), fullPage: false })
  const mobileTable = page.locator('.config-table-wrap').first()
  await mobileTable.scrollIntoViewIfNeeded()
  await mobileTable.evaluate(element => { element.scrollLeft = element.scrollWidth })
  expect(await mobileTable.evaluate(element => element.scrollLeft)).toBeGreaterThan(0)
  await page.screenshot({ path: path.join(evidenceDir, 'local-sales-form-mobile-table-2026-11-27.png'), fullPage: false })
})
