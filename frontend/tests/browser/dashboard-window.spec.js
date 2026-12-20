import { test, expect } from '@playwright/test'

async function login(page) {
  await page.goto('/')
  await page.getByLabel('access', { exact: true }).fill('local-demo-gate')
  await page.getByRole('button', { name: '下一步', exact: true }).click()
  await page.getByLabel('账号', { exact: true }).fill('demo@example.test')
  await page.getByLabel('密码', { exact: true }).fill('ChangeMe_12345')
  await page.getByRole('button', { name: '登录', exact: true }).click()
  await expect(page).toHaveURL('/')
}

test('catalog window API data drives the real data-center countdown', async ({page}) => {
  await page.clock.install({ time: new Date('2026-11-24T10:00:00.000Z') })
  await login(page)
  const response = await page.request.get('/api/data-center/display-window?lotteryCode=MACAU')
  expect(response.ok()).toBeTruthy()
  const window = (await response.json()).data
  expect(window).toMatchObject({
    lotteryCode: 'MACAU',
    issueStatus: 'OPEN',
    available: true,
    displayAt: '2026-11-24T09:00:00+00:00',
    endsAt: '2026-11-24T10:02:00+00:00',
  })
  await expect(page.locator('.dc-window')).toHaveAttribute('data-known', 'true')
  await expect(page.locator('.dc-window')).toHaveText(/距开奖：00:01:\d{2}/)
  const secondsLeft = async () => {
    const text = await page.locator('.dc-window').innerText()
    const [, hours, minutes, seconds] = text.match(/(\d{2}):(\d{2}):(\d{2})$/)
    return Number(hours)*3600+Number(minutes)*60+Number(seconds)
  }
  const before = await secondsLeft()
  expect(before).toBeGreaterThan(0)
  expect(before).toBeLessThanOrEqual(120)
  await page.screenshot({ path: '../docs/verification/local-dashboard-window-api-e2e-2026-11-26.png' })
  await page.clock.fastForward(10000)
  await expect.poll(secondsLeft).toBeLessThan(before-5)
})
