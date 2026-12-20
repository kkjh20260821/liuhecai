import { test, expect } from '@playwright/test'

const pairingId = 'pair_browser_demo'
const token = 'one-time-browser-capability'
const details = {
  pairingId,
  state: 'PENDING',
  expiresAt: '2026-12-24T18:00:00+08:00',
  approvedAt: null,
  consumedAt: null,
  device: { id: 'device_browser_demo', label: '浏览器验收桌面', platform: 'WINDOWS', status: 'PENDING', lastSeenAt: null }
}

test('pairing hash is removed, confirmation is sent, and mobile layout stays within viewport', async ({ page }) => {
  const requests = []
  await page.route(`**/api/wechat-pairing/sessions/${pairingId}/details`, async route => {
    requests.push({ action: 'details', body: route.request().postDataJSON() })
    await route.fulfill({ json: { code: 0, data: details } })
  })
  await page.route(`**/api/wechat-pairing/sessions/${pairingId}/approve`, async route => {
    requests.push({ action: 'approve', body: route.request().postDataJSON() })
    await route.fulfill({ json: { code: 0, data: { ...details, state: 'APPROVED', approvedAt: '2026-11-26T17:00:00+08:00', device: { ...details.device, status: 'APPROVED' } } } })
  })

  await page.goto(`/wechat-bind?pairingId=${pairingId}#${token}`)
  await expect(page.getByRole('heading', { name: '确认 Windows 登录' })).toBeVisible()
  await expect(page.getByText('浏览器验收桌面')).toBeVisible()
  await expect(page).toHaveURL(new RegExp(`/wechat-bind\\?pairingId=${pairingId}$`))
  await expect.poll(() => page.evaluate(id => sessionStorage.getItem(`dfh-pairing-token:${id}`), pairingId)).toBe(token)
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)

  await page.getByRole('button', { name: '确认登录这台电脑' }).click()
  await expect(page.getByRole('heading', { name: '已确认登录' })).toBeVisible()
  await expect.poll(() => page.evaluate(id => sessionStorage.getItem(`dfh-pairing-token:${id}`), pairingId)).toBeNull()
  expect(requests).toEqual([
    { action: 'details', body: { token } },
    { action: 'approve', body: { token } }
  ])
})

test('pairing page without an id or capability does not make an API request', async ({ page }) => {
  await page.setViewportSize({ width: 1280, height: 720 })
  let requests = 0
  await page.route('**/api/wechat-pairing/**', async route => {
    requests++
    await route.fulfill({ status: 500, json: { message: 'unexpected pairing request' } })
  })
  await page.goto('/wechat-bind')
  await expect(page.getByText('DAFUHAO DEVICE AUTHORIZATION')).toBeVisible()
  await expect(page.getByRole('heading', { name: '确认 Windows 登录' })).toBeVisible()
  await expect(page.getByRole('heading', { name: '二维码已失效' })).toBeVisible()
  await expect(page.getByText('二维码内容不完整，请重新扫描。')).toBeVisible()
  await expect(page.getByText('此操作不会读取微信密码、历史聊天记录或通讯录。')).toBeVisible()
  const card = await page.locator('.bind-card').boundingBox()
  expect(card.width).toBe(430)
  expect(card.y).toBeGreaterThanOrEqual(90)
  expect(card.y).toBeLessThanOrEqual(130)
  expect(requests).toBe(0)
})
