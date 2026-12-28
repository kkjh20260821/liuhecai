import { test, expect } from '@playwright/test'
import path from 'node:path'
import { adminPaths } from './adminEntryPaths'
const { admin: ADMIN_ENTRY, ledger: LEDGER_ENTRY } = adminPaths()
const admin = ADMIN_ENTRY, ledger = LEDGER_ENTRY
const original = process.env.DEMO_ADMIN_PASSWORD || 'ChangeAdmin_12345'
const username = process.env.DEMO_ADMIN_LOGIN || 'admin@example.test'
const updated = 'Browser_Password_987'
async function open(page, root = admin, password = original) {
  await page.goto(root + '/login')
  if (root === ledger) await page.getByRole('button', { name: '管理员', exact: true }).click()
  await page.getByLabel('账号', { exact: true }).fill(username)
  await page.getByLabel('密码', { exact: true }).fill(password)
  await page.getByRole('button', { name: '进入系统' }).click()
  await expect(page.getByRole('button', { name: /修改登录密码/ }).filter({ visible: true })).toBeEnabled()
}
async function fill(page, old = original, next = updated) {
  await page.getByLabel('当前密码', { exact: true }).fill(old)
  await page.getByLabel('新密码', { exact: true }).fill(next)
  await page.getByLabel('确认新密码', { exact: true }).fill(next)
}
async function restore(request) {
  const changed = await request.post('/api/admin/auth/login', { data: { username, password: updated } })
  if (changed.status() === 200) {
    const response = await request.put('/api/admin/auth/password', { data: { currentPassword: updated, newPassword: original } })
    expect(response.status()).toBe(200)
  } else expect(changed.status()).toBe(403)
}
test.afterEach(async ({ request }) => { await restore(request) })

test('administrator password changes persist, revoke both sessions and clear the dialog on cancel', async ({ page, browser }) => {
  const second = await browser.newContext({ baseURL: 'http://127.0.0.1:5174' })
  try {
    await open(page)
    const other = await second.newPage(); await open(other)
    await page.getByRole('button', { name: /修改登录密码/ }).filter({ visible: true }).click()
    await expect(page.getByRole('dialog', { name: '修改登录密码' })).toBeVisible()
    await fill(page)
    await page.getByRole('button', { name: '取消', exact: true }).click()
    await page.getByRole('button', { name: /修改登录密码/ }).filter({ visible: true }).click()
    await expect(page.getByLabel('当前密码', { exact: true })).toHaveValue('')
    await fill(page, original, original)
    await page.getByRole('button', { name: '确认修改' }).click()
    await expect(page.getByRole('alert')).toContainText('不能与当前密码相同')
    await fill(page, original, '密'.repeat(25))
    await page.getByRole('button', { name: '确认修改' }).click()
    await expect(page.getByRole('alert')).toContainText('不能超过 72 字节')
    await fill(page, 'Wrong_Current_123')
    await page.getByRole('button', { name: '确认修改' }).click()
    await expect(page.getByRole('alert')).toContainText('当前密码不正确')
    await fill(page)
    await page.screenshot({ path: path.resolve('../docs/verification/local-admin-password-desktop.png'), fullPage: true })
    await page.getByRole('button', { name: '确认修改' }).click()
    await expect(page.getByRole('heading', { name: '密码修改成功' })).toBeVisible()
    for (const url of ['/api/admin/auth/me', '/api/admin/session', '/api/admin/plans', '/api/admin/feedback/overview', '/api/admin/announcement-inbox', '/api/admin/audit-logs']) expect((await second.request.get(url)).status()).toBe(401)
    expect((await page.request.get('/api/admin/auth/me')).status()).toBe(401)
    await page.getByRole('button', { name: '重新登录', exact: true }).click()
    await expect(page).toHaveURL(admin + '/login?passwordChanged=1')
    await expect(page.getByRole('status')).toContainText('使用新密码')
    expect((await second.request.post('/api/admin/auth/login', { data: { username, password: original } })).status()).toBe(403)
    await open(page, admin, updated)
    const events = await page.request.get('/api/admin/audit-logs?actionCode=ADMIN_PASSWORD_CHANGED')
    const data = (await events.json()).data
    expect(data.total).toBe(1); expect(data.items[0].targetType).toBe('ADMIN')
    expect(JSON.stringify(data)).not.toContain(updated)
    expect(JSON.stringify(data)).not.toContain('passwordHash')
  } finally { await second.close() }
})

test('mobile ledger administrator can change password while the guest keeps its separate readonly session', async ({ page, browser }) => {
  const guest = await browser.newContext({ baseURL: 'http://127.0.0.1:5174' })
  try {
    const view = await guest.newPage()
    await view.goto(ledger + '/login')
    await view.getByLabel('授权码', { exact: true }).fill(process.env.ACCOUNTING_DEMO_CODE || 'LOCAL-LEDGER-DEMO')
    await view.getByRole('button', { name: '进入系统' }).click()
    await expect(view.getByRole('button', { name: /修改登录密码/ })).toHaveCount(0)
    expect((await guest.request.put('/api/admin/auth/password', { data: { currentPassword: original, newPassword: updated } })).status()).toBe(401)
    await page.setViewportSize({ width: 390, height: 844 }); await open(page, ledger)
    await page.getByRole('button', { name: /修改登录密码/ }).filter({ visible: true }).click()
    await fill(page)
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true)
    const bounds = await page.getByRole('dialog').boundingBox(); expect(bounds.x).toBeGreaterThanOrEqual(0); expect(bounds.width).toBeLessThanOrEqual(390)
    await page.screenshot({ path: path.resolve('../docs/verification/local-admin-password-mobile.png'), fullPage: true })
    await page.getByRole('button', { name: '确认修改' }).click()
    await expect(page.getByRole('heading', { name: '密码修改成功' })).toBeVisible()
    expect((await guest.request.get('/api/accounting-access/public/session')).status()).toBe(200)
    await page.getByRole('button', { name: '重新登录', exact: true }).click()
    await expect(page).toHaveURL(ledger + '/login?passwordChanged=1')
    await open(page, ledger, updated)
  } finally { await guest.close() }
})

test('lost password response never reports success or retries automatically and new password recovers access', async ({ page }) => {
  await open(page)
  await page.getByRole('button', { name: /修改登录密码/ }).filter({ visible: true }).click()
  await fill(page)
  let release, started
  const held = new Promise(r => { started = r })
  let writes = 0
  await page.route('**/api/admin/auth/password', async route => {
    writes++; const result = await route.fetch(); expect(result.status()).toBe(200)
    started(); await new Promise(r => { release = r }); await route.abort('failed')
  }, { times: 1 })
  await page.getByRole('button', { name: '确认修改' }).click(); await held
  await expect(page.getByRole('button', { name: '关闭修改密码' })).toBeDisabled()
  await page.keyboard.press('Escape'); await expect(page.getByRole('dialog')).toBeVisible()
  release()
  await expect(page.getByRole('alert')).toContainText('暂时无法确认修改结果')
  await expect(page.getByRole('heading', { name: '密码修改成功' })).toHaveCount(0)
  expect(writes).toBe(1)
  await page.getByRole('button', { name: '前往登录核对' }).click()
  await open(page, admin, updated)
})
