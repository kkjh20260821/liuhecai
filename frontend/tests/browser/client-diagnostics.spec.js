import { test, expect } from '@playwright/test'

test('logged-in API failures are uploaded as redacted client diagnostics', async ({ page }) => {
  const telemetry = []
  const upload = page.waitForRequest('**/api/diagnostics/client')
  await page.route('**/api/diagnostics/client', async route => {
    telemetry.push(JSON.parse(route.request().postData() || '{}'))
    await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ code: 0, message: 'ok', data: { accepted: 1, acceptedEventIds: telemetry.at(-1).events.map(e => `${e.traceId}|${e.outcome}|${Date.parse(e.at)}`), durableTraceIds: telemetry.at(-1).events.map(e => e.traceId) } }) })
  })
  await page.route('**/api/account/membership', async route => {
    await route.fulfill({ status: 503, contentType: 'application/json', body: JSON.stringify({ code: 'TEMPORARY', message: '隔离测试失败', data: null }) })
  })
  await page.goto('/subscription')
  await page.getByLabel('access', { exact: true }).fill('local-demo-gate')
  await page.getByRole('button', { name: '下一步', exact: true }).click()
  await page.getByLabel('账号', { exact: true }).fill('demo@example.test')
  await page.getByLabel('密码', { exact: true }).fill('ChangeMe_12345')
  await page.getByRole('button', { name: '登录', exact: true }).click()
  await expect(page).toHaveURL('/subscription')
  await page.evaluate(() => window.dispatchEvent(new Event('online')))
  await upload
  expect(telemetry.length).toBeGreaterThan(0)
  const event = telemetry.flatMap(batch => batch.events).find(row => row.outcome === 'HTTP_ERROR')
  expect(event).toBeTruthy()
  expect(event.route).toBe('/api/account/membership')
  expect(event).not.toHaveProperty('body')
  expect(event).not.toHaveProperty('accountId')
})
