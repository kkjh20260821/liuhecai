import { test, expect } from '@playwright/test'

const entry = '/wechat-auto-prototype'
const errors = new WeakMap()
test.beforeEach(({ page }) => { const found = []; errors.set(page, found); page.on('pageerror', error => found.push(error.message)) })
test.afterEach(({ page }) => expect(errors.get(page)).toEqual([]))

async function mockApi(page) {
  const state = {
    account: { id: 'workspace-test', username: 'entry@example.test', roles: ['BOSS'], permissions: ['WECHAT_AUTOMATION'], trialExpired: false },
    authFailure: null, requests: []
  }
  await page.route('**/api/**', async route => {
    const path = new URL(route.request().url()).pathname
    state.requests.push({ path, method: route.request().method() })
    if (path === '/api/auth/me') {
      if (state.authFailure) return route.fulfill({ status: state.authFailure.status, json: { code: state.authFailure.code, message: '身份读取失败' } })
      return route.fulfill({ json: { code: 0, data: { account: state.account } } })
    }
    if (path.endsWith('/events')) return route.fulfill({ status: 503, json: { message: 'No event stream in entry test' } })
    const payload = path === '/api/current-issue'
      ? { lotteryCode: 'MACAU', current: '2026327', previous: '2026326', businessDate: '2026-11-23', numbers: [], special: null }
      : path === '/api/data-center/snapshot'
        ? { code: 'TEMA', name: '特码', layout: 'NUMBER', rows: [], groups: [], notes: [], issueNumber: '2026327', amountBasis: 'RECORDED' }
        : { items: [], rows: [], releases: [], total: 0, page: 1, pageSize: 10, summary: {} }
    await route.fulfill({ json: { code: 0, data: payload } })
  })
  return state
}

async function nativeBridge(page, options = {}) {
  await page.addInitScript(settings => {
    window.__workspaceOpenCalls = []
    window.__workspaceFailure = settings.failure || null
    window.__workspaceRejectString = false
    const bridge = {
      embeddedAutomation: settings.embedded !== false,
      automationContext: settings.withoutSlot ? {} : { accountSlot: settings.slot || 'native_slot_7' }
    }
    if (settings.withoutMethod !== true) bridge.openAutomationWorkspace = async payload => {
      window.__workspaceOpenCalls.push(payload)
      if (window.__workspaceFailure) {
        if (window.__workspaceRejectString) throw window.__workspaceFailure
        throw new Error(window.__workspaceFailure)
      }
      return { opened: true }
    }
    window.dafuhaoDesktop = bridge
  }, options)
}

async function navigate(page, target = entry) {
  return page.evaluate(async target => {
    const router = (await import('/src/router.js')).default
    try { await router.push(target); return null } catch (error) { return error.message }
  }, target)
}
const notice = (page, title = '全自动工作台') => page.getByRole('alertdialog', { name: title })
async function noPairing(page, state) {
  await expect(page.getByRole('heading', { name: '二维码已失效' })).toHaveCount(0)
  expect(state.requests.filter(request => request.path.startsWith('/api/wechat-pairing/'))).toEqual([])
}
async function calls(page) { return page.evaluate(() => window.__workspaceOpenCalls || []) }

test('web inbox saves a group market for an older desktop before enabling auto-submit', async ({ page }) => {
  const state = await mockApi(page)
  state.account.permissions.push('AUTO_PROCESS','BUSINESS_SALESPERSONS')
  let group = { salespersonId:'1', group_id:'g@chatroom', group_name:'演示群', matchStatus:'matched', mode:'enabled', generation:'v0', lotteryCode:null, autoSubmit:false }
  const writes = []
  let rejectOnce = true
  await page.route('**/api/wechat/**', async route => {
    const req=route.request(), url=new URL(req.url())
    const ok=data=>route.fulfill({json:{code:0,data}})
    if(url.pathname.endsWith('/bindings'))return ok({wechatAccounts:['wx_demo'],salespersons:[{id:'1',name:'演示群'}],items:[]})
    if(url.pathname.endsWith('/inbox'))return ok({items:[],nextCursor:null})
    if(url.pathname.endsWith('/groups')){
      if(req.method()==='PUT'){
        const patch=req.postDataJSON()
        if(rejectOnce){rejectOnce=false;return route.fulfill({status:409,json:{code:'WECHAT_BINDING_CHANGED',message:'请刷新匹配'}})}
        writes.push(patch)
        group={...group,...patch,generation:'v'+writes.length,autoSubmit:patch.autoSubmit??false}
      }
      return ok({items:[group],today:{}})
    }
    return route.fallback()
  })
  await page.goto('/wechat-inbox')
  await page.getByRole('combobox',{name:'管理微信账号'}).selectOption('wx_demo')
  const market=page.getByRole('combobox',{name:'演示群 彩种归属'})
  const toggle=page.getByRole('switch',{name:'演示群 整群自动录单'})
  await expect(market).toHaveValue('MACAU')
  await expect(toggle).toBeEnabled()
  await market.selectOption('MACAU')
  await expect(page.locator('.inbox-error')).toContainText('请刷新匹配')
  await expect(market).toHaveValue('MACAU')
  await expect(toggle).toBeEnabled()
  for(const code of ['MACAU','HONGKONG','MIXED']){
    await market.selectOption(code)
    await expect(market).toHaveValue(code)
    await expect(toggle).toHaveAttribute('aria-checked','false')
    await toggle.click()
    await expect(toggle).toHaveAttribute('aria-checked','true')
  }
  expect(writes.map(w=>w.lotteryCode??w.autoSubmit)).toEqual(['MACAU',true,'HONGKONG',true,'MIXED',true])
  writes.forEach((w,i)=>expect(w).toMatchObject({wx_account:'wx_demo',group_id:'g@chatroom',salespersonId:'1',generation:'v'+i}))
})

test('ordinary browser entry returns home without mounting or submitting pairing', async ({ page }) => {
  const state = await mockApi(page)
  await page.goto(`${entry}?pairingId=must-not-be-used#not-a-pairing-token`)
  await expect(page).toHaveURL('/')
  await expect(page.locator('.data-center-view')).toBeVisible()
  await expect(page.getByRole('alertdialog')).toHaveCount(0)
  expect(await page.evaluate(() => sessionStorage.getItem('dfh-pairing-token:must-not-be-used'))).toBeNull()
  await noPairing(page, state)
})

test('anonymous browser redirects through home, while a desktop entry preserves its login destination', async ({ page }) => {
  const state = await mockApi(page)
  state.authFailure = { status: 401, code: 'AUTH_REQUIRED' }
  await page.goto(entry)
  await expect.poll(() => new URL(page.url()).pathname).toBe('/login')
  expect(new URL(page.url()).searchParams.get('redirect')).toBe('/')
  await expect(page.getByLabel('access', { exact: true })).toBeVisible()
  await nativeBridge(page)
  await page.goto(`${entry}?mobile=1`)
  await expect.poll(() => new URL(page.url()).searchParams.get('redirect')).toBe(`${entry}?mobile=1`)
  expect(new URL(page.url()).pathname).toBe('/login')
  expect(new URL(page.url()).searchParams.get('mobile')).toBe('1')
  expect(await calls(page)).toEqual([])
  await noPairing(page, state)
})

test('trial, automation permission and restricted admin permissions precede native opening', async ({ page }) => {
  const state = await mockApi(page)
  await nativeBridge(page)
  state.account.permissions = []
  await page.goto(entry)
  await expect(page).toHaveURL('/?forbidden=WECHAT_AUTOMATION')
  expect(await calls(page)).toEqual([])

  state.account.trialExpired = true
  await navigate(page)
  await expect(page).toHaveURL('/rewards?tab=rewards')
  expect(await calls(page)).toEqual([])

  state.account.trialExpired = false
  state.account.roles = ['ADMIN', 'BOSS']
  state.account.permissions = ['WECHAT_AUTOMATION', 'BUSINESS_DOWNLOAD']
  await navigate(page)
  await expect(page).toHaveURL('/download')
  expect(await calls(page)).toEqual([])
  await noPairing(page, state)
})

test('explicit native slot is forwarded and existing routes stay put; initial entry returns home', async ({ page }) => {
  const state = await mockApi(page)
  await nativeBridge(page, { slot: 'desktop_slot_A' })
  await page.goto('/download')
  await expect(page).toHaveURL('/download')
  await navigate(page)
  await expect(page).toHaveURL('/download')
  expect(await calls(page)).toEqual([{ accountSlot: 'desktop_slot_A', embedded: true }])
  await expect(page.getByRole('alertdialog')).toHaveCount(0)
  await page.goto(entry)
  await expect(page).toHaveURL('/')
  expect(await calls(page)).toEqual([{ accountSlot: 'desktop_slot_A', embedded: true }])
  await noPairing(page, state)
})

test('unsupported native capability shows a focused modal and keeps the origin', async ({ page }) => {
  const state = await mockApi(page)
  await nativeBridge(page, { embedded: false })
  await page.goto('/download')
  const trigger = page.locator('a').first()
  await trigger.focus()
  await navigate(page)
  await expect(page).toHaveURL('/download')
  await expect(notice(page)).toContainText('请更新 Windows 客户端后使用页面内工作台')
  const confirm = notice(page).getByRole('button', { name: '确定' })
  await expect(confirm).toBeFocused()
  await page.keyboard.press('Shift+Tab'); await expect(confirm).toBeFocused()
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
  await page.keyboard.press('Escape')
  await expect(notice(page)).toHaveCount(0)
  await expect(trigger).toBeFocused()
  await page.evaluate(() => { window.dafuhaoDesktop.embeddedAutomation = true; delete window.dafuhaoDesktop.openAutomationWorkspace })
  await navigate(page)
  await expect(notice(page)).toContainText('请更新 Windows 客户端后使用页面内工作台')
  await notice(page).getByRole('button', { name: '确定' }).click()
  expect(await calls(page)).toEqual([])
  await noPairing(page, state)
})

test('missing or malformed native context never falls back to a browser storage slot', async ({ page }) => {
  const state = await mockApi(page)
  await nativeBridge(page, { withoutSlot: true })
  await page.goto('/download')
  await expect(page).toHaveURL('/download')
  await page.evaluate(() => {
    sessionStorage.setItem('dfh.active-account-slot', 'unverified_browser_slot')
    localStorage.setItem('dfh.remembered-active-slot', 'unverified_recovery_slot')
  })
  for (const slot of [null, 'invalid slot', 'x'.repeat(33)]) {
    await page.evaluate(slot => { window.dafuhaoDesktop.automationContext = { accountSlot: slot } }, slot)
    await navigate(page)
    await expect(notice(page)).toContainText('当前客户端未提供有效的账号上下文')
    await notice(page).getByRole('button', { name: '确定' }).click()
  }
  expect(await calls(page)).toEqual([])
  await expect(page).toHaveURL('/download')
  await noPairing(page, state)
})

test('native failures show source feedback and cancel navigation without entering pairing', async ({ page }) => {
  const state = await mockApi(page)
  await nativeBridge(page, { failure: '本机工作台启动失败' })
  await page.goto('/download')
  await expect(page).toHaveURL('/download')
  await navigate(page)
  await expect(notice(page)).toContainText('本机工作台启动失败')
  await expect(page).toHaveURL('/download')
  await notice(page).getByRole('button', { name: '确定' }).click()
  await page.evaluate(() => { window.__workspaceRejectString = true })
  await navigate(page)
  await expect(notice(page)).toContainText('工作台打开失败')
  await notice(page).getByRole('button', { name: '确定' }).click()
  await page.goto(entry)
  await expect(page).toHaveURL('/')
  await expect(notice(page)).toContainText('本机工作台启动失败')
  await noPairing(page, state)
})

test('authentication context changes cancel, other auth failures retain source error semantics', async ({ page }) => {
  const state = await mockApi(page)
  await nativeBridge(page)
  await page.goto('/download?mobile=1')
  await expect(page).toHaveURL('/download?mobile=1')
  state.authFailure = { status: 409, code: 'AUTH_CONTEXT_CHANGED' }
  await navigate(page)
  await expect(page).toHaveURL('/download?mobile=1')
  await expect(page.getByRole('alertdialog')).toHaveCount(0)

  state.authFailure = { status: 503, code: 'TEMPORARY_FAILURE' }
  expect(await navigate(page)).toBe('身份读取失败')
  await expect(notice(page, '页面打开失败')).toContainText('暂时无法确认登录状态')
  await notice(page, '页面打开失败').getByRole('button', { name: '确定' }).click()
  await expect(page).toHaveURL('/download?mobile=1')

  state.authFailure = { status: 403, code: 'ADMIN_DOMAIN_FORBIDDEN' }
  expect(await navigate(page)).toBe('身份读取失败')
  await expect(notice(page, '登录失败')).toContainText('账户密码错误')
  await notice(page, '登录失败').getByRole('button', { name: '确定' }).click()

  state.authFailure = { status: 401, code: 'AUTH_REQUIRED' }
  await navigate(page)
  await expect.poll(() => new URL(page.url()).pathname).toBe('/login')
  expect(new URL(page.url()).searchParams.get('redirect')).toBe(`${entry}?mobile=1`)
  expect(await calls(page)).toEqual([])
  await noPairing(page, state)
})
