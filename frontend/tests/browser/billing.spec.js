import { test, expect } from '@playwright/test'
import path from 'node:path'

const childPassword = 'BillingChild_123'

async function login(page, account = 'demo@example.test', password = 'ChangeMe_12345', url = '/rewards') {
  await page.goto(url)
  await page.getByLabel('access', { exact: true }).fill('local-demo-gate')
  await page.getByRole('button', { name: '下一步', exact: true }).click()
  await page.getByLabel('账号', { exact: true }).fill(account)
  await page.getByLabel('密码', { exact: true }).fill(password)
  await page.getByRole('button', { name: '登录', exact: true }).click()
  await expect(page).toHaveURL(url)
}

async function json(response) {
  expect(response.ok(), await response.text()).toBeTruthy()
  return (await response.json()).data
}

test('invited account renewal credits parent rewards and renders ledger', async ({ page, browser }) => {
  await login(page)
  await expect(page.getByLabel('登录账号', { exact: true })).toHaveValue(/^cc\d+@qq\.com$/)
  const childAccount = await page.getByLabel('登录账号', { exact: true }).inputValue()
  await page.getByLabel('代理名称', { exact: true }).fill('账务演示子账号')
  await page.getByLabel('登录密码', { exact: true }).fill(childPassword)
  await page.getByLabel('确认密码', { exact: true }).fill(childPassword)
  await page.getByLabel('下级返利比例（%）').fill('10')
  await page.getByRole('button', { name: '创建临时代理账户', exact: true }).click()
  await page.getByRole('dialog', { name: '确认邀请注册' }).getByRole('button', { name: '确认注册', exact: true }).click()
  await expect(page.getByRole('status')).toContainText('已创建')
  await json(await page.request.post('/api/account/wallet/demo-credit', { data: { amount: '20.00' }, headers: { 'Idempotency-Key': 'browser-owner-credit-01' } }))
  await page.locator(`[data-account]`).filter({ hasText: childAccount }).getByRole('button', { name: '钱包转账', exact: true }).click()
  const transferDialog = page.getByRole('dialog', { name: '给下级充值', exact: true })
  await transferDialog.getByLabel('充值金额').fill('10.00')
  await transferDialog.getByLabel('充值备注', { exact: false }).fill('浏览器转账')
  await transferDialog.getByRole('button', { name: '确认演示充值', exact: true }).click()
  await expect(page.locator('.toast-message')).toContainText('本地演示转账')

  const childContext = await browser.newContext({ baseURL: 'http://127.0.0.1:5174', viewport: { width: 390, height: 844 } })
  const childPage = await childContext.newPage()
  try {
    await login(childPage, childAccount, childPassword, '/subscription')
    await expect(childPage.getByText('本地演示工具', { exact: true })).toBeVisible()
    await childPage.getByText('本地演示工具', { exact: true }).click()
    const initial = await json(await childPage.request.get('/api/account/membership'))
    expect(initial.demoMode).toBe(true)
    expect(initial.plans).toHaveLength(1)

    await childPage.getByLabel('测试金额').fill('20.00')
    await childPage.getByRole('button', { name: '模拟入账', exact: true }).click()
    await expect(childPage.getByRole('status')).toContainText('本地演示钱包')
    await expect.poll(async () => (await json(await childPage.request.get('/api/account/membership'))).walletAmount).toBe('30.00')

    await childPage.getByRole('button', { name: '续费', exact: true }).click()
    const dialog = childPage.getByRole('dialog', { name: '确认演示续费' })
    await dialog.getByRole('button', { name: '确认续费', exact: true }).click()
    await expect(childPage.getByRole('status')).toContainText('本地演示续费已完成')
    const childMembership = await json(await childPage.request.get('/api/account/membership'))
    expect(childMembership.walletAmount).toBe('20.00')
    expect(childMembership.payments.map(row => row.type).sort()).toEqual(['DEMO_CREDIT', 'SUBSCRIPTION_PURCHASE', 'DOWNLINE_TRANSFER_IN'].sort())
    await childPage.screenshot({ path: path.resolve('../docs/verification/local-billing-subscription-mobile.png'), fullPage: true })

    await page.getByRole('button', { name: '奖励明细', exact: true }).click()
    await expect(page).toHaveURL('/rewards?tab=rewards')
    await expect(page.locator('.reward-ledger-row').filter({ hasText: '下级返利' })).toContainText('+1.00')
    await expect(page.locator('.reward-ledger-list')).toContainText('本地演示返利')
    await page.getByRole('button', { name: '查看 下级返利 流水详情', exact: true }).click()
    const detail = page.getByRole('dialog', { name: '流水详情', exact: true })
    await expect(detail).toContainText('变动前余额')
    await expect(detail).toContainText('10.00')
    await detail.getByRole('button', { name: '关闭', exact: true }).click()
    await page.screenshot({ path: path.resolve('../docs/verification/local-billing-rewards.png'), fullPage: true })
    const rewards = await json(await page.request.get('/api/invites/rewards-ledger?page=1'))
    expect(rewards.total).toBe(3)
    expect(rewards.rewardCount).toBe(1)
    const rebate = rewards.items.find(row => row.type === 'REBATE')
    expect(rebate.amount).toBe('1.00')
    expect(rebate.ownerId).toBe('demo-account')
    expect((await page.request.get(`/api/invites/rewards/${rebate.id}`)).status()).toBe(200)
    expect((await childPage.request.get(`/api/invites/rewards/${rebate.id}`)).status()).toBe(404)
    const invited = (await json(await page.request.get('/api/invites'))).items.find(row => row.login === childAccount)
    await json(await page.request.post(`/api/invites/${invited.id}/wallet-transfer`, { data: { amount: '1.00', remark: '触发钱包实时更新' }, headers: { 'Idempotency-Key': 'browser-live-wallet-01' } }))
    await expect(page.locator('.reward-ledger-row')).toHaveCount(4)

    await childPage.setViewportSize({ width: 390, height: 844 })
    await expect(childPage.locator('html')).toHaveJSProperty('scrollWidth', 390)
  } finally {
    await childContext.close()
  }
})
