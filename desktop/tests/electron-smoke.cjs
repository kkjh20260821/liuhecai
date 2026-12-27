const path = require('node:path')
const fs = require('node:fs/promises')
const net = require('node:net')
const assert = require('node:assert/strict')
const { spawn } = require('node:child_process')
const { _electron: electron, expect } = require('../../frontend/node_modules/@playwright/test')

const root = path.resolve(__dirname, '..')
const provider = process.env.DFH_DESKTOP_TEST_PROVIDER || ''
const fixtureKey = require('node:crypto').randomBytes(32).toString('hex')
const cloud = provider === 'gwpad'
const callback = provider === 'callback'
const local = callback || provider === 'sqlite'
if (!['','callback','sqlite','car','gwpad'].includes(provider)) throw Error('Unsupported release provider')
async function freePort() {
  const server = net.createServer()
  await new Promise(resolve => server.listen(0, '127.0.0.1', resolve))
  const port = server.address().port
  await new Promise(resolve => server.close(resolve))
  return port
}
async function main() {
  if (/portable\.exe$/i.test(process.env.DFH_DESKTOP_TEST_EXE || '')) {
    throw Error('NSIS 免安装启动器不转发 Electron 调试输出。请用 verify-package.cjs portable 校验包，再对 release/win-unpacked/Dafuhao.exe 运行 smoke。')
  }
  const recovery = process.env.DFH_TEST_RECOVERY === '1'
  if (recovery && !local) throw Error('Recovery tests require sqlite or callback fixtures')
  const run = path.join(root, 'test-results', `smoke-${Date.now()}`)
  await fs.mkdir(path.join(run, 'runtime/logs'), { recursive: true })
  const origin = `http://127.0.0.1:${await freePort()}`
  const stateFile = path.join(run, 'state.json')
  const env = { ...process.env, DFH_WECHAT_INGEST_KEY: fixtureKey,
    APP_HOST: '127.0.0.1', APP_PORT: new URL(origin).port, DB_DRIVER: 'json',
    APP_ENV: 'local', APP_ORIGIN: origin, COOKIE_SECURE: 'false', ALLOW_DEMO_SEED: 'true',
    DFH_STATE_PATH: stateFile, SECURITY_STATE_PATH: path.join(run, 'security.json'),
    DFH_FEEDBACK_STORAGE: path.join(run, 'feedback'), DFH_IMAGE_CASE_STORAGE: path.join(run, 'images'),
    DFH_DESKTOP_TEST_RUNTIME: path.join(run, 'runtime'), LOTTERY_SYNC_ENABLED: 'false', IMAGE_OCR_ENGINE: '',
    DEMO_ACCESS_CODE: 'desktop-smoke-gate', DEMO_LOGIN: 'desktop@example.test', DEMO_PASSWORD: 'Desktop_Test_12345',
    WEBMAN_WORKERS: '1'
  }
  const callbackPort=callback ? await freePort() : 0
  const callbackKey=require('node:crypto').randomBytes(32).toString('hex')
  const sourceFile=path.join(run,'messages.sqlite')
  if(local) {
    const seed=JSON.parse(await fs.readFile(path.join(root,'../backend/database/seeds/issues.json'),'utf8'))
    const market=seed.markets.MACAU
    Object.assign(market.items.find(x=>x.issueNumber===market.current),{openAt:new Date(Date.now()-3600000).toISOString(),drawAt:new Date(Date.now()+3600000).toISOString()})
    env.DFH_ISSUE_CATALOG_PATH=path.join(run,'issues.json')
    await fs.writeFile(env.DFH_ISSUE_CATALOG_PATH,JSON.stringify(seed))
    const db=new (require('node:sqlite').DatabaseSync)(sourceFile)
    db.exec(`CREATE TABLE wx_identity(wx_account TEXT PRIMARY KEY,online INTEGER,heartbeat INTEGER);
      INSERT INTO wx_identity VALUES('fixture_account',1,unixepoch());
      CREATE TABLE wx_messages(seq INTEGER PRIMARY KEY,wx_account TEXT,group_id TEXT,group_name TEXT,sender_id TEXT,sender_name TEXT,msg_id TEXT,msg_time INTEGER,msg_type INTEGER,content TEXT,recall_target TEXT)`)
    db.close()
  }
  const backend = spawn('php', [path.join(__dirname, 'backend-fixture.php')], { cwd: root, env, windowsHide: true, stdio: ['ignore', 'pipe', 'pipe'] })
  let backendLog = ''
  backend.stdout.on('data', value => { backendLog += value })
  backend.stderr.on('data', value => { backendLog += value })
  let client
  const report = { origin, run, checks: [], pageErrors: [] }
  const check = name => report.checks.push(name)
  try {
    await expect.poll(async () => { try { return (await fetch(origin + '/health')).ok } catch { return false } }, { timeout: 20000 }).toBe(true)
    const profile = path.join(run, 'profile')
    const executable = process.env.DFH_DESKTOP_TEST_EXE || require('electron')
    report.executable = path.resolve(executable)
    report.protocolEvidence = 'simulated responses only; real WeChat login and collection unverified'
    const launch = () => electron.launch({ executablePath: executable, args: process.env.DFH_DESKTOP_TEST_EXE ? [] : [root], timeout: 30000, env: { ...process.env, DFH_WECHAT_INGEST_KEY: fixtureKey, DFH_WECHAT_PROVIDER: provider, DFH_WECHAT_BUSINESS_ORIGIN:origin, DFH_WECHAT_BUSINESS_ACCOUNT:'demo-account', DFH_WECHAT_ACCOUNT:'fixture_account', DFH_WECHAT_DB:sourceFile, DFH_WECHAT_PORT:String(callbackPort), DFH_WECHAT_CALLBACK_KEY:callbackKey, DFH_GWPAD_ACCESS_TOKEN: '', DFH_DESKTOP_AUTO_SOURCE:'0', DFH_DESKTOP_USER_DATA: profile, DFH_WXAUTO_RESOURCES_DIR: '', DFH_WXAUTO_LICENSE_CACHE: path.join(run, 'missing-license.json'),
 } })
    client = await launch()
    report.applicationVersion = await client.evaluate(({ app }) => app.getVersion())
    const setup = await client.firstWindow()
    await expect(setup.getByRole('heading', { name: '连接业务服务器' })).toBeVisible()
    await setup.screenshot({ path: path.join(run, 'setup.png') })
    check('首次启动显示服务器设置')
    await setup.getByLabel('服务器地址').fill(origin)
    const opened = client.waitForEvent('window')
    await setup.getByRole('button', { name: '连接并打开' }).click()
    const page = await opened
    page.on('pageerror', error => report.pageErrors.push(error.message))
    await expect(page.getByLabel('access', { exact: true })).toBeVisible({ timeout: 20000 })
    // The existing sales view auto-starts its clipboard monitor. Keep test reads
    // entirely inside the fixture while testing Chromium permissions separately.
    const isolateClipboard = () => {
      Object.defineProperty(navigator.clipboard, 'readText', { configurable: true, value: async () => '' })
    }
    await page.addInitScript(isolateClipboard)
    await page.evaluate(isolateClipboard)
    check('打包 Vue 从本地渲染，真实 API 未登录返回登录页')
    assert.equal(new URL(page.url()).origin, origin)
    const native = await page.evaluate(async () => ({ info: await window.dafuhaoClient.getInfo(), requireType: typeof window.require, processType: typeof window.process, automation: typeof window.dafuhaoDesktop }))
    assert.equal(native.info.wechatCollectionAvailable, Boolean(provider))
    assert.equal(native.info.wechatQrAdapterAvailable, Boolean(provider) && !local)
    assert.equal(native.info.wechatCollectionChannel, local ? provider : cloud ? 'ipad' : provider === 'car' ? 'car' : null)
    assert.equal(native.info.wechatLicenseRequired, provider === 'car')
    assert.equal(native.requireType, 'undefined')
    assert.equal(native.processType, 'undefined')
    assert.equal(native.automation, 'undefined')
    assert.equal(await page.evaluate(() => typeof window.dafuhaoClient.wechat.start), 'function')
    const qrStart = await page.evaluate(async () => {
      try { await window.dafuhaoClient.wechat.start(); return { ok: true } }
      catch (error) { return { ok: false, message: String(error?.message || error) } }
    })
    assert.equal(qrStart.ok, false)
    assert.match(qrStart.message, /登录/)
    assert.equal(await page.evaluate(() => 'screenStart' in window.dafuhaoClient.wechat),false)
    check('预加载接口有效，渲染页无 Node 权限且未伪造微信采集桥')
    check('未登录不能通过原生扫码接口绕过本机项目认证')
    await page.getByLabel('access', { exact: true }).fill('desktop-smoke-gate')
    await page.getByRole('button', { name: '下一步', exact: true }).click()
    await expect(page.getByLabel('账号', { exact: true })).toHaveValue('desktop@example.test')
    await page.getByLabel('密码', { exact: true }).fill('Desktop_Test_12345')
    await page.getByRole('button', { name: '登录', exact: true }).click()
    await expect(page.locator('.business-header')).toBeVisible({ timeout: 20000 })
    const identity = await page.evaluate(async () => { const response = await fetch('/api/auth/me'); return { status: response.status, data: (await response.json()).data } })
    assert.equal(identity.status, 200)
    assert.equal(identity.data.account?.login || identity.data.login, 'desktop@example.test')
    check('真实 webman 两步登录及 HttpOnly Cookie 回读')
    const openInbox = () => page.getByRole('navigation', { name: '主导航' }).getByRole('link', { name: '收件审核' }).click()
    await openInbox()
    await expect(page.getByRole('heading', { name: '微信收件箱', exact: true })).toBeVisible()
    const scan = page.getByRole('button', { name: '扫码连接', exact: true })
    const closeToTray = async () => {
      await client.evaluate(({ BrowserWindow }) => BrowserWindow.getAllWindows()[0].close())
      await expect.poll(()=>client.evaluate(({BrowserWindow})=>BrowserWindow.getAllWindows()[0].isVisible())).toBe(false)
    }
    const restore = () => client.evaluate(({BrowserWindow})=>BrowserWindow.getAllWindows()[0].show())
    if (!provider) {
      await expect(page.getByRole('region', { name: '微信同步状态' })).toContainText('未配置消息源')
      await closeToTray(); await restore(); check('关闭隐藏至托盘，窗口可恢复')
      await expect(scan).toHaveCount(0)
      await page.goto(origin + '/wechat-qr')
      await expect(page.getByText('当前未启用扫码通道，请使用微信收件箱')).toBeVisible()
      await expect(page.getByRole('button', { name: '获取微信二维码' })).toHaveCount(0)
      await expect(page.getByText('GWPad Cloud · iPad 通道')).toHaveCount(0)
      await assert.rejects(page.evaluate(() => window.dafuhaoClient.wechat.start()), /未配置消息源/)
      check('默认进入微信收件箱；没有协议路由时不伪造二维码或回退 GWPad')
    } else if(local) {
      report.protocolEvidence=`Synthetic ${provider} source. Real Electron, webman and isolated order worker.`
      const rooms=Array.from({length:10},(_,i)=>`test${i}@chatroom`)
      const names=Array.from('一二三四五六七八九十',n=>'示例业务员'+n)
      await page.evaluate(async names=>{
        for(const name of names.slice(8)) {
          const result=await fetch('/api/salespersons',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({name,shareRate:'0'})})
          if(!result.ok) throw Error(await result.text())
        }
      },names)
      if(!callback) {
        const db=new (require('node:sqlite').DatabaseSync)(sourceFile)
        db.prepare("INSERT INTO wx_messages VALUES(NULL,'fixture_account',?,?,'member','','101',unixepoch()-3600,1,'旧消息',NULL)").run(rooms[0],names[0])
        db.close()
      }
      await page.getByRole('button',{name:'开始采集',exact:true}).click()
      const sendEvents=async messages=>{
        const body={wx_account:'fixture_account',online:1,heartbeat:Math.floor(Date.now()/1000),messages}
        const result=await fetch(`http://127.0.0.1:${callbackPort}/wechat/events`,{method:'POST',headers:{Authorization:`Bearer ${callbackKey}`,'Content-Type':'application/json'},body:JSON.stringify(body)})
        return result.status
      }
      if(callback) await expect.poll(()=>sendEvents([]).catch(()=>0)).toBe(204)
      await expect(page.getByRole('region',{name:'微信同步状态'})).toContainText('正在采集',{timeout:10000})
      const sendBatch=async (id,sender)=>{
        const messages=[...rooms,'other@chatroom','manager@chatroom'].map((group_id,i)=>({wx_account:'fixture_account',group_id,group_name:names[i]|| (i===10?'其他群':'管理员/补货'),sender_id:sender,msg_id:id,msg_time:Math.floor(Date.now()/1000),msg_type:1,content:'特码 01 各0.1'}))
        if(callback) assert.equal(await sendEvents(messages),204)
        else {
          const db=new (require('node:sqlite').DatabaseSync)(sourceFile)
          db.exec('BEGIN; UPDATE wx_identity SET heartbeat=unixepoch()')
          const write=db.prepare("INSERT INTO wx_messages VALUES(NULL,'fixture_account',?,?,?,'',?,unixepoch(),1,'特码 01 各0.1',NULL)")
          for(const m of messages) write.run(m.group_id,m.group_name,sender,id)
          db.exec('COMMIT');db.close()
        }
      }
      const records=()=>page.evaluate(async()=> (await (await fetch('/api/wechat/inbox?wx_account=fixture_account')).json()).data.items)
      await sendBatch('201','member')
      await expect.poll(async()=> (await records()).length,{timeout:25000}).toBe(10)
      assert((await records()).every(r=>r.status==='PENDING' && r.msg_id==='201'))
      await page.getByRole('button',{name:'刷新匹配'}).click()
      await expect(page.locator('.watch-table tbody tr')).toHaveCount(10)
      await expect(page.locator('.watch-table .match[data-match=matched]')).toHaveCount(10)
      check('仅建立业务员，自动发现十群，保留新首条，过滤历史、主账号和无关群')
      for(const name of names) {
        const toggle=page.getByRole('switch',{name:name+' 整群自动录单',exact:true})
        const market=page.getByRole('combobox',{name:name+' 彩种归属',exact:true})
        await expect(toggle).toBeDisabled()
        await market.selectOption('MACAU')
        await expect(market).toHaveValue('MACAU')
        await expect(toggle).toBeEnabled()
        await toggle.click()
        await expect(toggle).toHaveAttribute('aria-checked','true')
      }
      await closeToTray()
      await new Promise(resolve=>setTimeout(resolve,1750))
      await sendBatch('9223372036854775807','another_member')
      await expect.poll(async()=> (await records()).filter(r=>r.status==='RECORDED').length,{timeout:60000}).toBe(10)
      const items=await records(), state=JSON.parse(await fs.readFile(stateFile,'utf8')), orders=state.orders
      assert.equal(orders.length,10);assert.equal(new Set(items.map(r=>r.group_id)).size,10)
      assert(items.every(r=>state.salespersons.some(p=>p.id===r.salespersonId && p.name===r.group_name)))
      assert(items.filter(r=>r.status==='RECORDED').every(r=>r.orderIds.length===1 && orders.some(o=>o.id===r.orderIds[0] && o.quickTaskId===r.taskId)))
      await restore();await expect(page.locator('.receipt-list li')).toHaveCount(20,{timeout:12000})
      await expect(page.getByRole('region',{name:'微信同步状态'})).toContainText('今日收件 20 · 自动录单 10 · 失败 0 · 待补推 0',{timeout:15000})
      await page.locator('.watch-table .person-link').first().click()
      await expect(page.locator('.receipt-list li')).toHaveCount(2)
      await page.getByRole('button',{name:'显示全部',exact:true}).click()
      await expect(page.locator('.receipt-list li')).toHaveCount(20)
      await page.locator('.watch-scroll').evaluate(el=>el.scrollTop=0)
      await page.screenshot({path:path.join(run,`${provider}-inbox.png`)})
      const recall={wx_account:'fixture_account',group_id:rooms[0],group_name:names[0],sender_id:'another_member',
        msg_id:'18446744073709551615',msg_type:10000,msg_time:Math.floor(Date.now()/1000),content:'[撤回]',recallTarget:'9223372036854775807'}
      const sendRecall=async()=>{
        if(callback) return assert.equal(await sendEvents([recall]),204)
        const db=new (require('node:sqlite').DatabaseSync)(sourceFile)
        try {
          db.exec('UPDATE wx_identity SET heartbeat=unixepoch()')
          db.prepare("INSERT INTO wx_messages VALUES(NULL,?,?,?,?,'',?,?,?,?,?)").run(recall.wx_account,recall.group_id,recall.group_name,recall.sender_id,recall.msg_id,recall.msg_time,recall.msg_type,recall.content,recall.recallTarget)
        } finally { db.close() }
      }
      await sendRecall()
      await expect.poll(async()=> (await records()).filter(r=>r.status==='RECALLED').length,{timeout:15000}).toBe(2)
      await sendRecall()
      await expect.poll(async()=> (await records()).find(r=>r.msg_id===recall.msg_id)?.duplicates,{timeout:15000}).toBe(1)
      const after=await records(), finalState=JSON.parse(await fs.readFile(stateFile,'utf8'))
      assert.equal(after.length,21)
      assert.equal(after.filter(r=>r.status==='RECORDED' && r.group_id!==rooms[0]).length,9)
      const original=items.find(r=>r.group_id===rooms[0] && r.msg_id===recall.recallTarget)
      const revoked=finalState.orders.filter(o=>o.deletedReason==='RECALLED')
      assert.equal(revoked.length,1)
      assert.equal(revoked[0].id,original.orderIds[0])
      assert.equal(revoked[0].status,'DELETED')
      await expect(page.getByRole('region',{name:'微信同步状态'})).toContainText('待补推 0 · 待核对 0')
      check('撤回只影响指定群中的原单，重投命中同一回执，其余九群保留')
      await page.getByRole('button',{name:'停止采集',exact:true}).click()
      check(`托盘后台采集十个 ${provider} 测试群，同一消息编号在不同群分别关联十笔订单，界面已刷新`)
    } else {
      await scan.click()
      await expect(page.getByRole('heading', { name: '扫码连接微信' })).toBeVisible()
      const startButton = page.getByRole('button', { name: cloud ? '获取微信二维码' : '启动车载扫码' })
      const qrImage = page.getByAltText(cloud ? '微信登录二维码' : '微信车载登录二维码')
      await expect(page.getByRole('alert')).toContainText(cloud ? '尚未配置有效的节点 Access Token' : process.env.DFH_DESKTOP_TEST_EXE ? '未包含微信协议服务资源' : '未找到微信协议授权缓存', { timeout: 15000 })
      await expect(startButton).toBeEnabled()
      await expect(qrImage).toHaveCount(0)
      await page.screenshot({ path: path.join(run, 'wechat-qr-unlicensed.png') })
      check('真实扫码页面在缺少授权时显示错误并可重试，不生成二维码')

      // Protocol fixture only: exercise the actual Vue page, native IPC permission
      // gate and controller lifecycle. No license, WeChat login or real messages.
      await client.evaluate(({ app }, cloud) => {
        const load = process.getBuiltinModule('module').createRequire(app.getAppPath() + '/package.json')
        if (cloud) {
          const prototype = load('./lib/gwpad-service.cjs').GwpadService.prototype
          global.qrFixture = { checks: 0, syncs: 0, stops: 0, original: Object.fromEntries(['start', 'request', 'stop'].map(key => [key, prototype[key]])) }
          prototype.start = function (owner) {
            this.accountId = owner.accountId
            this.origin = owner.origin
            this.token = 'isolated-smoke-token'
            this.createSocket = () => {
              const socket = new EventTarget()
              const emit = Data => socket.dispatchEvent(new MessageEvent('message', { data: JSON.stringify({ Data }) }))
              const timer = setInterval(() => emit({ type: 'sync_message', data: { messages: [{
                new_msg_id: String(++global.qrFixture.syncs), content: '受控测试消息', sender_id: 'fixture_sender', recipient_id: 'fixture_account',
                group_id: 'fixture@chatroom', group_name: '示例业务员一', type: 1, create_time: Math.floor(Date.now() / 1000),
              }] } }), 1250)
              socket.close = () => { clearInterval(timer); socket.dispatchEvent(new Event('close')) }
              setImmediate(() => emit({ type: 'connection_ready' }))
              return socket
            }
            return global.qrFixture.original.start.call(this, owner)
          }
          prototype.request = async function (_connection, route) {
            let Data
            if (route === '/Login/GetQR') Data = { Uuid: 'fixture-uuid', QrBase64: 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=' }
            else if (route === '/Login/CheckQR?uuid=fixture-uuid') Data = { status: ++global.qrFixture.checks < 2 ? 'waiting_scan' : 'logged_in' }
            else if (route === '/Login/GetLoginStatus') Data = { wxid: 'fixture_account', online: true, syncReady: true }
            else if (route === '/Runtime/WebSocketTicket') Data = { ticket: 'fixture-ticket' }
            else if (route === '/Msg/StartAutoSync') Data = {}
            else throw Error('Unexpected GWPad fixture call')
            return { Success: true, Data }
          }
          prototype.stop = function () { global.qrFixture.stops++; return global.qrFixture.original.stop.call(this) }
          return
        }
        const { WxAutoService } = load('./lib/wxauto-service.cjs')
        const prototype = WxAutoService.prototype
        global.qrFixture = { checks: 0, syncs: 0, stops: 0, original: Object.fromEntries(['start', 'request', 'stop'].map(key => [key, prototype[key]])) }
        prototype.start = async function () { this.state = 'running'; return this.status() }
        prototype.request = async function (route, body) {
          if (route.includes('LoginGetQRCar')) {
            if (body.DeviceName !== 'Dafuhao Desktop') throw Error('Invalid fixture device name')
            return { Success: true, Data: { Uuid: 'fixture-uuid', QrBase64: 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=' } }
          }
          if (route.includes('LoginCheckQR')) {
            if (!route.endsWith('uuid=fixture-uuid')) throw Error('Lost original QR UUID')
            return { Success: true, Data: ++global.qrFixture.checks < 2 ? {} : { Wxid: 'fixture_account' } }
          }
          if (route.includes('/Msg/Sync')) return { Success: true, Data: [{
            NewMsgId: String(++global.qrFixture.syncs), Content: '受控测试消息', FromUserName: 'fixture_sender', ToUserName: 'fixture_account',
            RoomId: 'fixture@chatroom', RoomName: '示例业务员一', MsgType: 1, CreateTime: Math.floor(Date.now() / 1000),
          }] }
          throw Error('Unexpected protocol fixture call')
        }
        prototype.stop = function () { global.qrFixture.stops++; return global.qrFixture.original.stop.call(this) }
      }, cloud)
      await startButton.click()
      await expect(qrImage).toBeVisible()
      await expect.poll(async () => parseInt((await page.locator('.sync-count').innerText()).match(/\d+/)?.[0] || '0', 10), { timeout: 15000 }).toBeGreaterThanOrEqual(2)
      await expect(page.getByText(/收件箱已确认 [1-9]\d* 条群消息/)).toBeVisible()
      await page.locator('.wechat-qr-header').getByRole('link', { name: '微信收件箱' }).click()
      const receipts = page.locator('.receipt-list li')
      await expect(receipts.first()).toContainText('业务员 示例业务员一')
      await closeToTray()
      const beforeHidden = await page.evaluate(async()=> (await window.dafuhaoClient.wechat.status()).delivered)
      await expect.poll(()=>page.evaluate(async()=> (await window.dafuhaoClient.wechat.status()).delivered),{timeout:12000}).toBeGreaterThan(beforeHidden)
      await restore(); check('窗口隐藏后仍收到新回执')
      const count = await receipts.count()
      await expect.poll(() => receipts.count(), { timeout: 12000 }).toBeGreaterThan(count)
      await receipts.first().getByRole('button').click()
      await expect(page.getByText('按群名精确匹配', { exact: true })).toBeVisible()
      await expect(page.locator('.watch-table .match[data-match=matched]')).toHaveCount(1)
      await page.getByRole('link', { name: '查看扫码同步' }).click()
      await page.getByRole('button', { name: '停止同步' }).click()
      await expect(page.locator('.sync-count')).toContainText('0 条')
      await expect(qrImage).toHaveCount(0)
      const stoppedFixture = await client.evaluate(() => ({ checks: global.qrFixture.checks, syncs: global.qrFixture.syncs, stops: global.qrFixture.stops }))
      assert(stoppedFixture.checks >= 2 && stoppedFixture.syncs >= 2 && stoppedFixture.stops >= 1)
      await client.evaluate(({ app }, cloud) => {
        const load = process.getBuiltinModule('module').createRequire(app.getAppPath() + '/package.json')
        const Service = cloud ? load('./lib/gwpad-service.cjs').GwpadService : load('./lib/wxauto-service.cjs').WxAutoService
        Object.assign(Service.prototype, global.qrFixture.original)
        delete global.qrFixture
      }, cloud)
      check('模拟消息在收件箱实时出现并按群名匹配，返回收件箱后继续同步，手动停止后清空会话')
    }
    await page.goto(origin + '/sales')
    await expect(page.locator('.business-header')).toBeVisible()
    await page.reload()
    await expect(page.locator('.business-header')).toBeVisible()
    assert.equal(new URL(page.url()).pathname, '/sales')
    check('Vue history 深层路由与刷新保留登录')
    await client.evaluate(({ Menu }) => Menu.getApplicationMenu().getMenuItemById('desktop-logout').click())
    await expect(page.getByLabel('access', { exact: true })).toBeVisible({ timeout: 20000 })
    assert.equal(new URL(page.url()).pathname, '/login')
    check('客户端菜单退出登录后清理当前服务器会话并回到登录页')
    await page.getByLabel('access', { exact: true }).fill('desktop-smoke-gate')
    await page.getByRole('button', { name: '下一步', exact: true }).click()
    await expect(page.getByLabel('账号', { exact: true })).toHaveValue('desktop@example.test')
    await page.getByLabel('密码', { exact: true }).fill('Desktop_Test_12345')
    await page.getByRole('button', { name: '登录', exact: true }).click()
    await expect(page.locator('.business-header')).toBeVisible({ timeout: 20000 })
    check('退出登录后可重新完成本机项目账号登录')
    const missing = await page.evaluate(async () => (await fetch('/assets/no-such-file.js')).status)
    assert.equal(missing, 404)
    check('不存在的构建资产返回 404')
    const stream = await page.evaluate(async () => {
      const controller = new AbortController()
      const timer = setTimeout(() => controller.abort(), 8000)
      try {
        const response = await fetch('/api/current-issue/events', { signal: controller.signal, headers: { Accept: 'text/event-stream' } })
        const reader = response.body.getReader()
        const { value } = await reader.read()
        const text = new TextDecoder().decode(value)
        await reader.cancel()
        return { status: response.status, type: response.headers.get('content-type'), text }
      } finally { clearTimeout(timer); controller.abort() }
    })
    assert.equal(stream.status, 200)
    assert.match(stream.type, /text\/event-stream/)
    assert.match(stream.text, /event: ready/)
    check('真实业务 SSE 首帧即时透传')
    const permission = await page.evaluate(async () => ({
      clipboard: (await navigator.permissions.query({ name: 'clipboard-read' })).state,
      location: (await navigator.permissions.query({ name: 'geolocation' })).state
    }))
    assert.equal(permission.clipboard, 'granted')
    assert.equal(permission.location, 'denied')
    check('可信业务主页面可使用原有剪贴板功能，地理位置保持拒绝；未读取剪贴板内容')
    await page.screenshot({ path: path.join(run, 'business.png') })
    const preferences = await client.evaluate(({ BrowserWindow }) => BrowserWindow.getAllWindows().map(window => window.webContents.getLastWebPreferences()))
    assert(preferences.every(value => value.contextIsolation === true && value.nodeIntegration === false && value.sandbox === true))
    check('实际 BrowserWindow 启用隔离及沙箱')
    await client.close(); client = null
    client = await launch()
    const reopened = await client.firstWindow()
    await expect(reopened.getByLabel('access', { exact: true })).toBeVisible({ timeout: 20000 })
    assert.equal(new URL(reopened.url()).origin, origin)
    check('完整关闭后服务器地址保持，沿用现有临时会话的重新登录行为')
    if (recovery) {
      reopened.on('pageerror', error => report.pageErrors.push(error.message))
      await reopened.addInitScript(isolateClipboard)
      await reopened.evaluate(isolateClipboard)
      report.recovery = await require('./inbox-recovery.cjs')({
        client, page: reopened, expect, check, callback, callbackKey, callbackPort, sourceFile, stateFile, run
      })
    }
    assert.deepEqual(report.pageErrors, [])
    report.passed = true
    console.log(JSON.stringify(report, null, 2))
  } finally {
    if (client) await client.close().catch(() => {})
    if (backend.exitCode === null) backend.kill()
    await fs.writeFile(path.join(run, 'backend.log'), backendLog)
    await fs.writeFile(path.join(run, 'report.json'), JSON.stringify(report, null, 2))
  }
}
main().catch(error => { console.error(error); process.exitCode = 1 })
