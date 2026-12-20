import { test, expect } from '@playwright/test'
import path from 'node:path'
import fs from 'node:fs'

const accessCode = 'local-demo-gate', username = 'demo@example.test', password = 'ChangeMe_12345'
const envelope = data => ({ code: 0, data })
const account = { id: 'stale-auth', login: 'stale@example.test', roles: ['BOSS'], permissions: [], trialExpired: false }
const output = filename => path.resolve('../docs/verification', filename)
const errors = new WeakMap()
test.beforeEach(({ page }) => { const found=[]; errors.set(page, found); page.on('pageerror', error => found.push(error.message)) })
test.afterEach(({ page }) => expect(errors.get(page)).toEqual([]))
async function open(page, query = '') { await page.goto('/login' + query); await expect(page.locator('.access-card')).toBeVisible(); await expect(page.getByRole('button', { name:'下一步', exact:true })).toBeEnabled() }
async function gate(page, mobile = false) { await page.getByLabel(mobile ? '入口验证内容' : 'access', {exact:true}).fill(accessCode); await page.getByRole('button', {name:'下一步',exact:true}).click(); await expect(page.getByLabel('账号',{exact:true})).toHaveValue(username) }
async function submit(page, value = password) { await page.getByLabel('密码',{exact:true}).fill(value); await page.getByRole('button',{name:'登录',exact:true}).click() }
async function json(response) { expect(response.ok(), await response.text()).toBeTruthy(); return (await response.json()).data }
async function signIn(request) { await json(await request.post('/api/auth/access',{data:{accessCode}})); return json(await request.post('/api/auth/login',{data:{username,password,remember:false}})) }
async function box(page, selector) { return page.locator(selector).evaluate(el => { const r=el.getBoundingClientRect(); return {x:r.x,y:r.y,width:r.width,height:r.height} }) }
function matches(actual, expected) { for(const [key,value] of Object.entries(expected)) expect(Math.abs(actual[key]-value),key).toBeLessThanOrEqual(1) }

test('desktop two-step login matches archived source geometry and posts disabled remember explicitly', async ({page}) => {
  await open(page, '?redirect=%2Fsales')
  const gateGeometry = { card: await box(page,'.access-card'), input: await box(page,'#access-code'), button: await box(page,'form>button[type=submit]') }
  matches(gateGeometry.card,{x:250,y:171,width:780,height:378}); matches(gateGeometry.input,{x:425,y:336,width:430,height:66}); matches(gateGeometry.button,{x:425,y:424,width:430,height:58})
  await page.screenshot({path:output('local-login-gate-source-1280-2026-11-26.png')})
  await gate(page)
  const loginGeometry = { card: await box(page,'.credentials-card'), input: await box(page,'#login-account'), password: await box(page,'#login-password'), button: await box(page,'form>button[type=submit]') }
  matches(loginGeometry.card,{x:360,y:3.5,width:560,height:527}); matches(loginGeometry.input,{x:420,y:171.5,width:440,height:58}); matches(loginGeometry.password,{x:420,y:251.5,width:440,height:58}); matches(loginGeometry.button,{x:420,y:331.5,width:440,height:58})
  await page.screenshot({path:output('local-login-account-source-1280-2026-11-26.png')})
  fs.writeFileSync(output('auth-entry-geometry-2026-11-26.json'),JSON.stringify({viewport:{width:1280,height:720},source:['49-login-gate.jpg','50-login-account.jpg'],gate:gateGeometry,account:loginGeometry},null,2))
  const sent=page.waitForRequest(request=>request.url().endsWith('/api/auth/login') && request.method()==='POST')
  await submit(page); expect((await sent).postDataJSON()).toEqual({username,password,remember:false})
  await expect(page).toHaveURL('/sales'); await expect(page.locator('.business-header')).toBeVisible()
  expect((await json(await page.request.get('/api/auth/me'))).login).toBe(username)
})

test('empty values and rejected credentials follow the source feedback branches and clear the password',async({page})=>{
  await open(page)
  await page.getByRole('button',{name:'下一步',exact:true}).click();await expect(page.getByRole('alert')).toHaveText('请输入验证内容')
  await page.getByLabel('access',{exact:true}).fill('incorrect-fixture-code');await page.getByRole('button',{name:'下一步',exact:true}).click()
  await expect(page.getByRole('alert')).toHaveText('入口口令错误')
  await gate(page)
  await page.getByRole('button',{name:'登录',exact:true}).click();await expect(page.getByRole('alert')).toHaveText('请输入密码')
  await submit(page,'wrong-password')
  const notice=page.getByRole('alertdialog',{name:'登录失败',exact:true});await expect(notice).toBeVisible();await expect(page.getByLabel('密码',{exact:true})).toHaveValue('')
  await page.screenshot({path:output('local-login-rejected-2026-11-26.png')});await notice.getByRole('button',{name:'确定',exact:true}).click()
  await submit(page);await expect(page).toHaveURL('/')
})

test('revalidation clears visible secrets and an expired entry returns to the gate',async({page})=>{
  await open(page);await gate(page)
  await page.getByLabel('密码',{exact:true}).fill(password);await page.getByRole('button',{name:'显示或隐藏密码',exact:true}).click();await expect(page.getByLabel('密码',{exact:true})).toHaveAttribute('type','text')
  await page.getByRole('button',{name:'重新验证',exact:true}).click();await expect(page.getByLabel('access',{exact:true})).toHaveValue('')
  await gate(page);await expect(page.getByLabel('密码',{exact:true})).toHaveValue('');await expect(page.getByLabel('密码',{exact:true})).toHaveAttribute('type','password')
  await json(await page.request.post('/api/auth/access/reset',{data:{}}));await submit(page)
  await expect(page.locator('.access-card')).toBeVisible();await expect(page.getByRole('alert')).toHaveText('入口验证已失效，请重新验证')
  await gate(page);await submit(page);await expect(page).toHaveURL('/')
})

test('mobile login preserves redirect and mobile mode through the authenticated shell',async({page})=>{
  await page.setViewportSize({width:390,height:844});await open(page,'?mobile=1&redirect=%2Fdevices')
  await expect(page.getByRole('heading',{name:'开始你的工作',exact:true})).toBeVisible();await expect(page.locator('html')).toHaveJSProperty('scrollWidth',390)
  await page.screenshot({path:output('local-login-mobile-gate-2026-11-26.png'),fullPage:true});await gate(page,true)
  await expect(page.getByRole('heading',{name:'登录业务账号',exact:true})).toBeVisible();await expect(page.locator('html')).toHaveJSProperty('scrollWidth',390)
  await page.screenshot({path:output('local-login-mobile-account-2026-11-26.png'),fullPage:true});await submit(page);await expect(page).toHaveURL('/devices?mobile=1')
})

test('corrupt successful responses and unavailable services never advance login',async({page})=>{
  await page.route('**/api/auth/me',route=>route.fulfill({json:envelope({account:{roles:['SUPER_ADMIN']}})}))
  await open(page);await expect(page.getByRole('alert')).toHaveText('登录身份响应不完整，请重新登录')
  await page.unroute('**/api/auth/me')
  await page.route('**/api/auth/access',route=>route.fulfill({json:envelope({accepted:true})}))
  await page.getByLabel('access',{exact:true}).fill(accessCode);await page.getByRole('button',{name:'下一步',exact:true}).click();await expect(page.getByRole('alert')).toHaveText('入口验证响应不完整，请重新验证')
  await page.unroute('**/api/auth/access');await gate(page)
  await page.route('**/api/auth/login',route=>route.fulfill({json:envelope({account:{id:'broken'}})}))
  await submit(page);await expect(page.getByRole('alert')).toHaveText('登录身份响应不完整，请重新登录');await expect(page).toHaveURL('/login')
  await page.unroute('**/api/auth/login');await page.route('**/api/auth/login',route=>route.fulfill({status:503,json:{code:'DOWN',message:'internal fixture detail'}}))
  await submit(page);await expect(page.getByRole('alert')).toHaveText('服务暂时不可用，请稍后重试');await expect(page.getByRole('button',{name:'登录',exact:true})).toBeEnabled()
  await page.unroute('**/api/auth/login');await page.route('**/api/auth/login',route=>route.abort('failed'))
  await submit(page);await expect(page.getByRole('alert')).toHaveText('网络连接异常，请检查网络后重试');await expect(page.getByRole('button',{name:'登录',exact:true})).toBeEnabled()
  await page.unroute('**/api/auth/login');await submit(page);await expect(page).toHaveURL('/')
})

test('timed-out requests release the form and discard late authentication',async({page})=>{
  await open(page);await gate(page);await page.clock.install()
  let release,seen;const held=new Promise(r=>release=r),started=new Promise(r=>seen=r)
  await page.route('**/api/auth/login',async route=>{seen();await held;try{await route.fulfill({json:envelope({account})})}catch{}})
  await submit(page);await started;await expect(page.getByRole('button',{name:'登录中...',exact:true})).toBeDisabled()
  await page.clock.fastForward(15010);await expect(page.getByRole('alert')).toHaveText('请求超时，请检查网络后重试');await expect(page.getByRole('button',{name:'登录',exact:true})).toBeEnabled()
  await page.evaluate(async()=>{const router=(await import('/src/router.js')).default;await router.push('/wechat-bind')})
  release();await expect(page).toHaveURL('/wechat-bind');await expect.poll(()=>page.evaluate(async()=>(await import('/src/state/account.js')).identity.account)).toBeNull()
})

test('leaving during restore, gate or login cancels the request before its deadline and retains no identity',async({page})=>{
  for (const phase of ['restore','gate','login']) {
    await test.step(phase,async()=>{
      let release,seen
      const held=new Promise(r=>release=r),started=new Promise(r=>seen=r)
      const endpoint='/api/auth/'+(phase==='restore'?'me':phase==='gate'?'access':'login')
      const response=phase==='gate'?{username,accepted:true}:{account}
      if(phase!=='restore'){await open(page,'?new=1');if(phase==='login')await gate(page)}
      await page.route('**'+endpoint,async route=>{seen();await held;try{await route.fulfill({json:envelope(response)})}catch{}})
      if(phase==='restore')await page.goto('/login')
      else if(phase==='gate'){await page.getByLabel('access',{exact:true}).fill(accessCode);await page.getByRole('button',{name:'下一步',exact:true}).click()}
      else await submit(page)
      await started
      const failed=page.waitForEvent('requestfailed',{predicate:request=>request.url().endsWith(endpoint)})
      await page.evaluate(async()=>{await (await import('/src/router.js')).default.push('/wechat-bind')})
      release();await failed;await expect(page).toHaveURL('/wechat-bind')
      expect(await page.evaluate(async()=>(await import('/src/state/account.js')).identity.account)).toBeNull()
      await page.unroute('**'+endpoint)
    })
  }
})

test('existing valid session restores only to an internal redirect without resubmitting credentials',async({page})=>{
  await signIn(page.request);let writes=0;page.on('request',request=>{if(request.url().includes('/api/auth/')&&request.method()==='POST')writes++})
  await page.goto('/login?redirect=%2Fdevices');await expect(page).toHaveURL('/devices');expect(writes).toBe(0)
  await page.goto('/login?redirect=https%3A%2F%2Fexample.invalid%2F');await expect(page).toHaveURL('/');expect(writes).toBe(0)
})
