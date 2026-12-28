import { test, expect } from '@playwright/test'
import { adminPaths } from './adminEntryPaths'
const { admin: ADMIN_ENTRY, ledger: LEDGER_ENTRY } = adminPaths()

async function login(page) {
  await page.goto('/bet-details')
  await expect(page).toHaveURL(/\/login\?redirect=/)
  await expect(page.getByLabel('access', { exact: true })).toBeVisible()
  await page.getByLabel('access', { exact: true }).fill('local-demo-gate')
  await page.getByRole('button', { name: '下一步', exact: true }).click()
  await page.getByLabel('账号', { exact: true }).fill('demo@example.test')
  await page.getByLabel('密码', { exact: true }).fill('ChangeMe_12345')
  await page.getByRole('button', { name: '登录', exact: true }).click()
  await expect(page).toHaveURL('/bet-details')
}

const routes = [
  ['/', '汇总看板'],
  ['/sales', '业务员列表'],
  ['/sales/add', '添加业务员'],
  ['/sales/manager-replenishment/edit', '管理员补货配置'],
  ['/bet-details', '统计明细'],
  ['/issues', '澳门开奖记录'],
  ['/download', '把大富豪装进电脑', false],
  ['/feedback', '意见反馈'],
  ['/subscription', '订阅管理'],
  ['/devices', '登录设备'],
  ['/rewards', '邀请奖励'],
  ['/tutorials', '教程中心'],
  ['/wechat-bind', '二维码已失效', false],
  [`${ADMIN_ENTRY}/login`, '平台管理入口', false],
  [`${LEDGER_ENTRY}/login`, '财务查账入口', false],
]
const shellBrands = Object.fromEntries(routes.filter(([, , hasShell = true]) => hasShell).map(([path]) => [path, ({ '/': '数据中心', '/sales': '大富豪', '/sales/add': '大富豪', '/sales/manager-replenishment/edit': '大富豪' })[path] || ({ '/bet-details': '统计明细', '/issues': '开奖数据', '/feedback': '意见反馈', '/subscription': '订阅管理', '/devices': '登录设备', '/rewards': '邀请奖励', '/tutorials': '教程中心' })[path] || '大富豪']))
const shellSelection = {
  '/': '数据中心', '/sales': '业务员', '/sales/add': '业务员',
  '/sales/manager-replenishment/edit': '业务员', '/bet-details': '统计明细', '/issues': '开奖数据',
  '/feedback': '意见反馈', '/subscription': '数据中心', '/devices': '数据中心', '/rewards': null, '/tutorials': '数据中心',
}

test('all primary business routes mount after the same authenticated shell', async ({ page }) => {
  const errors = []
  page.on('pageerror', error => errors.push(error.message))
  await login(page)
  for (const [path, expected, hasShell = true] of routes) {
    await page.goto(path)
    const escapedPath = path === '/' ? '\\/' : path.replace('/', '\\/')
    await expect(page).toHaveURL(new RegExp(`${escapedPath}(?:\\?.*)?$`))
    await expect(page.locator('body')).toContainText(expected)
    if (hasShell) {
      await expect(page.getByRole('button', { name: '退出', exact: true })).toBeVisible()
      await expect(page.locator('.brand-title')).toHaveText(shellBrands[path])
      const selected = page.locator('.main-nav a.selected')
      if (shellSelection[path]) await expect(selected).toHaveText(shellSelection[path])
      else await expect(selected).toHaveCount(0)
    }
  }
  expect(errors).toEqual([])
})

test('workspace, admin, ledger and catch-all routes keep their intentional guards', async ({ page }) => {
  await login(page)

  await page.goto('/wechat-auto-prototype')
  await expect(page).toHaveURL('/')
  await expect(page.locator('body')).toContainText('汇总看板')

  await page.goto('/trial-expired')
  await expect(page).toHaveURL('/')

  await page.goto(ADMIN_ENTRY)
  await expect(page).toHaveURL(`${ADMIN_ENTRY}/login`)
  await expect(page.locator('body')).toContainText('平台管理入口')

  await page.goto('/dfh-ledger-4f87c2a91b6d/view')
  await expect(page).toHaveURL(`${LEDGER_ENTRY}/login`)
  await expect(page.locator('body')).toContainText('财务查账入口')

  await page.goto('/banks/add')
  await expect(page).toHaveURL('/rewards')
  await expect(page.locator('body')).toContainText('邀请奖励')

  await page.goto('/zodiac-config/legacy/path')
  await expect(page).toHaveURL('/')
  await page.goto('/admin/legacy/path')
  await expect(page).toHaveURL('/')
  await page.goto('/route-that-does-not-exist')
  await expect(page).toHaveURL('/')
})

test('primary routes mount at 390px without page-level horizontal overflow', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 })
  await login(page)

  for (const [path, expected] of routes) {
    await page.goto(path)
    await expect(page.locator('body')).toContainText(expected)
    const dimensions = await page.evaluate(() => ({
      viewport: document.documentElement.clientWidth,
      document: document.documentElement.scrollWidth,
      body: document.body.scrollWidth,
    }))
    expect(dimensions.document, `${path} document width ${dimensions.document}`).toBeLessThanOrEqual(dimensions.viewport)
    expect(dimensions.body, `${path} body width ${dimensions.body}`).toBeLessThanOrEqual(dimensions.viewport)
  }
})
