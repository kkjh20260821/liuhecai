import { test, expect } from '@playwright/test'
import path from 'node:path'
import { readFileSync } from 'node:fs'
import { adminPaths } from './adminEntryPaths'
const { admin: ADMIN_ENTRY, ledger: LEDGER_ENTRY } = adminPaths()

const adminPath = ADMIN_ENTRY
const screenshotRoot = path.resolve('../docs/verification')
const png = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aX1sAAAAASUVORK5CYII=', 'base64')

test('user feedback empty and compose layouts retain measured source geometry at four widths', async ({ page }) => {
  test.setTimeout(60000)
  const reference = JSON.parse(readFileSync(path.resolve('../docs/evidence/feedback-layout-source-20261128.json'), 'utf8'))
  const selectors = {
    hero: '.fc-hero', title: '.fc-hero h1', actions: '.fc-hero-actions',
    stat: '.fc-stats>button', statValue: '.fc-stats strong', filters: '.fc-filters',
    tabs: '.fc-tabs', searchInput: '.fc-search input', layout: '.fc-layout',
    listHeader: '.fc-list-panel>header', listEmpty: '.fc-list-empty',
    workspace: '.fc-workspace', empty: '.fc-detail-empty', tip: '.fc-guide',
    create: '.fc-create', createHeader: '.fc-create>header', category: '.fc-categories button',
    input: '.fc-create .fc-field input', textarea: '.fc-create .fc-field textarea',
    upload: '.fc-create .fc-upload', submit: '.fc-create footer', createNote: '.fc-create .fc-recipient'
  }
  const errors = []
  page.on('pageerror', error => errors.push(error.message))
  // Only project GET responses; leave the isolated fixture's real tickets intact.
  await page.route(/\/api\/feedback(?:\/overview)?(?:\?[^#]*)?$/, async route => {
    const request = route.request(), pathname = new URL(request.url()).pathname
    if (request.method() !== 'GET' || !['/api/feedback', '/api/feedback/overview'].includes(pathname)) return route.continue()
    const response = await route.fetch(), body = await response.json()
    if (pathname.endsWith('/overview')) {
      body.data.archived = 0
      body.data.unread = 0
      body.data.counts = { open: 0, processing: 0, confirm: 0, closed: 0, adminClosed: 0 }
    } else {
      body.data.items = []
      body.data.total = 0
    }
    await route.fulfill({ response, json: body })
  })
  await loginUser(page)
  for (const viewport of [
    { name: 'desktop', width: 1440, height: 1000 },
    { name: 'medium', width: 980, height: 1000 },
    { name: 'narrow', width: 690, height: 1000 },
    { name: 'mobile', width: 390, height: 844 }
  ]) {
    await page.setViewportSize({ width: viewport.width, height: viewport.height })
    await page.goto('/feedback')
    await expect(page.locator('.fc-hero-actions>small')).toHaveText('实时更新')
    await expect(page.locator('.fc-list-empty h3')).toHaveText('还没有反馈')
    await expect(page.locator('.fc-hero-actions .fc-button').first()).toBeEnabled()
    await page.evaluate(() => document.fonts.ready)
    for (const state of ['empty', 'create']) {
      if (state === 'create') await page.getByRole('button', { name: /发布反馈/ }).click()
      const expected = reference.pages.find(item => item.viewport.name === viewport.name && item.state === state)
      const measure = () => page.evaluate(map => ({
        overflow: document.documentElement.scrollWidth > innerWidth,
        boxes: Object.fromEntries(Object.entries(map).map(([key, selector]) => [key,
          [...document.querySelectorAll(selector)].map(node => {
            const rect = node.getBoundingClientRect()
            return { x: rect.x + scrollX, y: rect.y + scrollY, width: rect.width, height: rect.height }
          })
        ]))
      }), selectors)
      // A transient reconnect notice can appear after the initial ready text.
      // Poll the full geometry until the real stream and rendering have settled.
      await expect.poll(async () => {
        const measured = await measure(), differences = []
        if (measured.overflow) differences.push('page overflow')
        for (const key of Object.keys(selectors)) {
          if (measured.boxes[key].length !== expected.boxes[key].length) {
            differences.push(`${key} count`)
            continue
          }
          measured.boxes[key].forEach((box, index) => {
            const source = expected.boxes[key][index]
            for (const dimension of ['x', 'y', 'width', 'height']) {
              // Hidden elements have no meaningful document position after auto-scroll.
              if (['x', 'y'].includes(dimension) && box.width === 0 && box.height === 0 && source.width === 0 && source.height === 0) continue
              if (Math.abs(box[dimension] - source[dimension]) > 1) differences.push(`${key}[${index}].${dimension}: ${box[dimension]} vs ${source[dimension]}`)
            }
          })
        }
        return differences
      }, { timeout: 15000, message: `${viewport.name}/${state} source geometry` }).toEqual([])
      if (['desktop', 'mobile'].includes(viewport.name)) await page.screenshot({
        path: path.join(screenshotRoot, `feedback-layout-final-${viewport.name}-${state}-20261128.png`),
        fullPage: true, animations: 'disabled'
      })
    }
  }
  expect(errors).toEqual([])
})

async function loginUser(page) {
  await page.goto('/feedback')
  await page.getByLabel('access', { exact: true }).fill(process.env.DEMO_ACCESS_CODE || 'local-demo-gate')
  await page.getByRole('button', { name: '下一步', exact: true }).click()
  await page.getByLabel('账号', { exact: true }).fill(process.env.DEMO_LOGIN || 'demo@example.test')
  await page.getByLabel('密码', { exact: true }).fill(process.env.DEMO_PASSWORD || 'ChangeMe_12345')
  await page.getByRole('button', { name: '登录', exact: true }).click()
  await expect(page).toHaveURL('/feedback')
  await expect(page.locator('.fc-stats strong').first()).not.toHaveText('—')
}

async function loginAdmin(page) {
  await page.goto(`${adminPath}/login`)
  await page.getByLabel('账号', { exact: true }).fill(process.env.DEMO_ADMIN_LOGIN || 'admin@example.test')
  await page.getByLabel('密码', { exact: true }).fill(process.env.DEMO_ADMIN_PASSWORD || 'ChangeAdmin_12345')
  await page.getByRole('button', { name: '进入系统', exact: true }).click()
  await page.getByRole('button', { name: '意见反馈', exact: true }).click()
  await expect(page.locator('.fc-stats strong').first()).not.toHaveText('—')
}

async function createTicket(page, title) {
  await page.getByRole('button', { name: /发布反馈/ }).click()
  await page.getByLabel('标题', { exact: true }).fill(title)
  await page.getByLabel('详细描述', { exact: true }).fill('浏览器实测：截图及工单处理需要完整回读。')
  await page.getByLabel('补充截图', { exact: true }).setInputFiles({ name: 'browser-proof.png', mimeType: 'image/png', buffer: png })
  const response = page.waitForResponse(r => r.url().endsWith('/api/feedback') && r.request().method() === 'POST')
  await page.getByRole('button', { name: '发送反馈', exact: true }).click()
  const result = await response
  expect(result.status()).toBe(201)
  const detail = (await result.json()).data
  await expect(page.locator('.fc-detail-header h2')).toHaveText(title)
  return detail.thread.id
}

async function searchTicket(page, title) {
  await page.getByRole('searchbox').fill(title)
  await page.locator('.fc-center').getByRole('button', { name: '搜索', exact: true }).click()
  await expect(page.locator('.fc-ticket')).toHaveCount(1)
  await page.locator('.fc-ticket').click()
  await expect(page.locator('.fc-detail-header h2')).toHaveText(title)
}

async function confirm(page, buttonName) {
  await page.getByRole('button', { name: buttonName, exact: true }).click()
  await page.getByRole('dialog').getByRole('button', { name: '确认', exact: true }).click()
}

test('private feedback lifecycle, attachments, conflict recovery and archival remain coherent', async ({ page, browser }) => {
  const errors = []
  page.on('pageerror', e => errors.push(e.message))
  const adminContext = await browser.newContext({ baseURL: 'http://127.0.0.1:5174', locale: 'zh-CN', timezoneId: 'Asia/Shanghai' })
  const admin = await adminContext.newPage()
  admin.on('pageerror', e => errors.push(e.message))
  try {
    await loginUser(page)
    await expect(page.locator('.issue-strip')).toHaveCount(0)
    const title = `browser-feedback-${Date.now()}`
    const id = await createTicket(page, title)
    await page.getByRole('button', { name: '查看截图 browser-proof.png', exact: true }).click()
    await expect(page.getByRole('dialog', { name: '截图预览' }).getByRole('img')).toBeVisible()
    await page.getByRole('button', { name: '关闭预览' }).click()
    await page.getByLabel('回复内容').fill('保留这段未提交的用户补充。')

    await loginAdmin(admin)
    await searchTicket(admin, title)
    await confirm(admin, '开始处理')
    await expect(admin.locator('.fc-detail-header .fc-status')).toHaveText('处理中')
    await admin.getByLabel('回复内容').fill('处理已完成，请核对页面。')
    await admin.getByLabel('标记已处理，等待用户确认').check()
    await admin.getByRole('button', { name: '发送回复', exact: true }).click()
    await expect(admin.locator('.fc-detail-header .fc-status')).toHaveText('待我确认')

    const conflict = page.waitForResponse(r => r.url().endsWith(`/${id}/replies`) && r.request().method() === 'POST')
    await page.getByRole('button', { name: '发送回复', exact: true }).click()
    expect((await conflict).status()).toBe(409)
    await expect(page.getByRole('alert')).toContainText('输入内容已保留')
    await expect(page.getByLabel('回复内容')).toHaveValue('保留这段未提交的用户补充。')
    await page.getByLabel('回复内容').fill('已核对，页面正常。')
    await confirm(page, '确认解决')
    await expect(page.locator('.fc-detail-header .fc-status')).toHaveText('已解决')
    await page.screenshot({ path: path.join(screenshotRoot, 'local-feedback-user-desktop.png'), fullPage: true })

    await admin.locator('.fc-center').getByRole('button', { name: '刷新', exact: true }).click()
    await expect(admin.locator('.fc-detail-header .fc-status')).toHaveText('已解决')
    await admin.getByLabel(`选择反馈：${title}`, { exact: true }).check()
    await confirm(admin, '归档')
    await expect(admin.locator('.fc-ticket')).toHaveCount(0)
    await page.reload()
    await searchTicket(page, title)
    await expect(page.locator('.fc-detail-header .fc-status')).toHaveText('已解决')
    await confirm(page, '重新打开')
    await expect(page.locator('.fc-detail-header .fc-status')).toHaveText('处理中')
    await admin.locator('.fc-center').getByRole('button', { name: '刷新', exact: true }).click()
    await searchTicket(admin, title)
    await admin.getByRole('button', { name: '关闭工单', exact: true }).click()
    await admin.getByLabel('关闭原因', { exact: true }).fill('浏览器流程验证完成。')
    await admin.getByRole('dialog').getByRole('button', { name: '确认', exact: true }).click()
    await expect(admin.locator('.fc-detail-header .fc-status')).toHaveText('已关闭')
    await admin.screenshot({ path: path.join(screenshotRoot, 'local-feedback-admin-desktop.png'), fullPage: true })

    await page.locator('.fc-center').getByRole('button', { name: '刷新', exact: true }).click()
    await expect(page.locator('.fc-detail-header .fc-status')).toHaveText('已关闭')
    await expect(page.getByLabel('回复内容')).toHaveCount(0)
    await page.setViewportSize({ width: 390, height: 844 })
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true)
    await page.evaluate(() => window.scrollTo({ top: 0, behavior: 'instant' }))
    await page.screenshot({ path: path.join(screenshotRoot, 'local-feedback-user-mobile.png'), fullPage: true })
    const result = await page.request.get(`/api/feedback/${id}`)
    const authoritative = (await result.json()).data
    expect(authoritative.thread.status).toBe('ADMIN_CLOSED')
    expect(authoritative.messages.some(m => m.kind === 'RESOLVE')).toBe(true)
    expect(authoritative.messages.some(m => m.kind === 'REOPEN')).toBe(true)
    expect(authoritative.messages.filter(m => m.body === '保留这段未提交的用户补充。')).toHaveLength(0)
    expect(errors).toEqual([])
  } finally { await adminContext.close() }
})

test('create view stays usable on narrow screens and failed submission preserves content', async ({ page }) => {
  await loginUser(page)
  await page.setViewportSize({ width: 390, height: 844 })
  await page.getByRole('button', { name: /发布反馈/ }).click()
  await page.getByLabel('标题', { exact: true }).fill('暂存的反馈标题')
  await page.getByLabel('详细描述', { exact: true }).fill('临时失败时，这段输入必须保留。')
  await page.route('**/api/feedback', route => route.request().method() === 'POST'
    ? route.fulfill({ status: 503, contentType: 'application/json', body: JSON.stringify({ code: 'TEST_UNAVAILABLE', message: '测试暂时不可用', data: null }) })
    : route.continue())
  await page.getByRole('button', { name: '发送反馈', exact: true }).click()
  await expect(page.getByRole('alert')).toContainText('测试暂时不可用')
  await expect(page.getByLabel('标题', { exact: true })).toHaveValue('暂存的反馈标题')
  await expect(page.getByLabel('详细描述', { exact: true })).toHaveValue('临时失败时，这段输入必须保留。')
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true)
  await page.evaluate(() => window.scrollTo({ top: 0, behavior: 'instant' }))
  await page.screenshot({ path: path.join(screenshotRoot, 'local-feedback-create-mobile.png'), fullPage: true })
})

test('feedback intake matches the observed categories, text limits and screenshot budget', async ({ page }) => {
  await loginUser(page)
  await page.getByRole('button', { name: /发布反馈/ }).click()

  const categoryGroup = page.getByRole('group', { name: '反馈类型' })
  const problem = categoryGroup.getByRole('button', { name: /问题反馈.*异常或使用问题/ })
  const suggestion = categoryGroup.getByRole('button', { name: /功能建议.*分享你的好想法/ })
  const other = categoryGroup.getByRole('button', { name: /其他问题.*其他需要帮助的事/ })
  await expect(problem).toHaveAttribute('aria-pressed', 'true')
  await expect(suggestion).toHaveAttribute('aria-pressed', 'false')
  await expect(other).toHaveAttribute('aria-pressed', 'false')
  await suggestion.click()
  await expect(suggestion).toHaveAttribute('aria-pressed', 'true')
  await expect(problem).toHaveAttribute('aria-pressed', 'false')

  await expect(page.getByLabel('标题', { exact: true })).toHaveAttribute('maxlength', '60')
  await expect(page.getByLabel('详细描述', { exact: true })).toHaveAttribute('maxlength', '1200')
  const uploads = page.getByLabel('补充截图', { exact: true })
  await expect(uploads).toHaveAttribute('accept', 'image/png,image/jpeg,image/webp')
  await expect(uploads).toHaveAttribute('multiple', '')
  await uploads.setInputFiles([
    { name: 'proof-1.png', mimeType: 'image/png', buffer: png },
    { name: 'proof-2.png', mimeType: 'image/png', buffer: png },
    { name: 'proof-3.png', mimeType: 'image/png', buffer: png }
  ])
  await expect(page.locator('.fc-draft-images figure')).toHaveCount(3)
  await expect(uploads).toBeDisabled()
  await page.getByRole('button', { name: '移除截图 proof-2.png', exact: true }).click()
  await expect(page.locator('.fc-draft-images figure')).toHaveCount(2)
  await expect(uploads).toBeEnabled()
  await expect(page.getByLabel('详细描述', { exact: true })).toHaveValue('')
})

test('a lost successful reply response can be retried after refresh without a duplicate message', async ({ page }) => {
  await loginUser(page)
  const title = `browser-feedback-retry-${Date.now()}`
  const id = await createTicket(page, title)
  const body = '网络响应丢失后只保存一条回复。'
  await page.getByLabel('回复内容').fill(body)
  const sent = []
  let loseResponse = true
  await page.route(`**/api/feedback/${id}/replies`, async route => {
    sent.push(route.request().postDataJSON())
    if (loseResponse) {
      loseResponse = false
      const response = await route.fetch()
      expect(response.status()).toBe(201)
      await route.abort('failed')
    } else await route.continue()
  })
  await page.getByRole('button', { name: '发送回复', exact: true }).click()
  await expect(page.getByRole('alert')).toBeVisible()
  await expect(page.getByLabel('回复内容')).toHaveValue(body)
  await page.locator('.fc-center').getByRole('button', { name: '刷新', exact: true }).click()
  await expect(page.locator('.fc-conversation')).toContainText(body)
  await expect(page.getByLabel('回复内容')).toHaveValue(body)
  const result = page.waitForResponse(r => r.url().endsWith(`/${id}/replies`) && r.request().method() === 'POST')
  await page.getByRole('button', { name: '发送回复', exact: true }).click()
  expect((await result).status()).toBe(201)
  await expect(page.getByLabel('回复内容')).toHaveValue('')
  expect(sent).toHaveLength(2)
  expect(sent[1]).toEqual(sent[0])
  const persisted = (await (await page.request.get(`/api/feedback/${id}`)).json()).data
  expect(persisted.messages.filter(message => message.body === body)).toHaveLength(1)
})

test('SSE reconnects after failure, delivers live changes, protects drafts and expires with its session', async ({ page, browser }) => {
  const adminContext = await browser.newContext({ baseURL: 'http://127.0.0.1:5174', locale: 'zh-CN', timezoneId: 'Asia/Shanghai' })
  const admin = await adminContext.newPage()
  let attempts = 0, jsonPolls = 0
  const streamResponses = []
  page.on('response', response => {
    if (response.url().endsWith('/api/feedback/events') && response.status() === 200) streamResponses.push(response.headers()['content-type'])
  })
  await page.route('**/api/feedback/events', route => {
    if (!route.request().headers().accept?.includes('text/event-stream')) jsonPolls++
    attempts++
    return attempts === 1 ? route.fulfill({ status: 503, body: 'temporary outage' }) : route.continue()
  })
  try {
    expect((await page.request.get('/api/feedback/events', { headers: { Accept: 'text/event-stream' } })).status()).toBe(401)
    await loginUser(page)
    await expect(page.locator('.fc-hero-actions small')).toContainText('实时更新', { timeout: 10000 })
    await expect.poll(() => attempts, { timeout: 10000 }).toBeGreaterThanOrEqual(2)
    const title = `browser-feedback-live-${Date.now()}`
    await createTicket(page, title)
    await loginAdmin(admin)
    await searchTicket(admin, title)
    await confirm(admin, '开始处理')
    // No manual refresh: this is the authoritative state delivered through a live notification.
    await expect(page.locator('.fc-detail-header .fc-status')).toHaveText('处理中', { timeout: 7000 })
    await page.getByLabel('回复内容').fill('推送到达时保留草稿')
    await admin.getByLabel('回复内容').fill('推送处理结果')
    await admin.getByLabel('标记已处理，等待用户确认').check()
    await admin.getByRole('button', { name: '发送回复', exact: true }).click()
    await expect(page.getByRole('status').filter({ hasText: '有新的处理记录' })).toBeVisible({ timeout: 7000 })
    await expect(page.getByLabel('回复内容')).toHaveValue('推送到达时保留草稿')
    expect(streamResponses).toContain('text/event-stream')
    expect(jsonPolls).toBe(0)
    await page.request.post('/api/auth/logout')
    await expect(page).toHaveURL(/\/login$/, { timeout: 7000 })
    expect((await page.request.get('/api/feedback/events', { headers: { Accept: 'text/event-stream' } })).status()).toBe(401)
  } finally { await adminContext.close() }
})
