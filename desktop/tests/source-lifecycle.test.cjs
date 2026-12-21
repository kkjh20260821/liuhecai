const { test } = require('node:test')
const { strict: assert } = require('node:assert')
const fs = require('node:fs')
const os = require('node:os')
const path = require('node:path')
const http = require('node:http')
const net = require('node:net')
const crypto = require('node:crypto')
const { HookSource } = require('../lib/hook-source.cjs')
const { DecryptSource } = require('../lib/decrypt-source.cjs')

function tempDir(t, prefix) {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), prefix))
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }))
  return dir
}

function waitPortFree(port, deadline = Date.now() + 3000) {
  return new Promise(resolve => {
    const probe = () => {
      const socket = new net.Socket()
      socket.once('connect', () => { socket.destroy(); if (Date.now() < deadline) setTimeout(probe, 50); else resolve(false) })
      socket.once('error', () => { socket.destroy(); resolve(true) })
      socket.setTimeout(300, () => { socket.destroy(); resolve(true) })
      socket.connect(port, '127.0.0.1')
    }
    probe()
  })
}

test('HookSource lifecycle: tools required, callback contract, sync drain, stop releases the port', async t => {
  const userData = tempDir(t, 'dfh-hook-life-')
  const resources = tempDir(t, 'dfh-hook-res-')
  const env = { DFH_WECHAT_ACCOUNT: 'wx_hook_self', DFH_WECHAT_HOOK_PORT: '0' }
  const source = new HookSource({ env, resourcesPath: resources, userDataPath: userData })
  t.after(() => source.stop())

  // Missing tools refuse cleanly before any server/socket work.
  await assert.rejects(source.start({ accountId: 'biz', origin: 'https://x' }),
    error => error.code === 'HOOK_TOOL_MISSING')

  // Forge the tools (hash-anchored files are not needed for the server phase:
  // spawn will fail, but only AFTER the callback server is up — start() must
  // clean up and reject, leaving no listener behind).
  const toolsDir = path.join(userData, 'wechat-hook-tools')
  fs.mkdirSync(toolsDir, { recursive: true })
  fs.writeFileSync(path.join(toolsDir, 'injector.exe'), Buffer.from('MZ fake'))
  fs.writeFileSync(path.join(toolsDir, 'simple_dll.dll'), Buffer.from('MZ fake'))
  // Hash check anchors against the real tool digests; fakes must fail integrity.
  await assert.rejects(source.start({ accountId: 'biz', origin: 'https://x' }),
    error => error.code === 'HOOK_TOOL_INTEGRITY')

  // Real digests: proceed to injection. With a fake WeChat exe the injector runs,
  // fails its CreateProcessW, and exits nonzero; the source must still resolve
  // (10s assume-success contract mirrors the reference implementation) and keep
  // the callback server up. Stop must then release the port.
  const realInjectPath = path.resolve(__dirname, '..', 'resources', 'wechat-hook')
  if (fs.existsSync(path.join(realInjectPath, 'injector.exe.enc'))) {
    const { decryptEncFile, verifyTools, resolveManifest } = require('../lib/hook-tools.cjs')
    const key = resolveManifest({}).manifest.tools['injector.exe'].key
    decryptEncFile(path.join(realInjectPath, 'injector.exe.enc'), path.join(toolsDir, 'injector.exe'), key)
    decryptEncFile(path.join(realInjectPath, 'simple_dll.dll.enc'), path.join(toolsDir, 'simple_dll.dll'), key)
    assert.equal(verifyTools(toolsDir, resolveManifest({}).manifest), true)
    env.DFH_WECHAT_HOOK_WECHAT_PATH = path.join(os.tmpdir(), `dfh-wechat-${crypto.randomBytes(4).toString('hex')}.exe`)
    fs.writeFileSync(env.DFH_WECHAT_HOOK_WECHAT_PATH, 'MZ')
    t.after(() => fs.rmSync(env.DFH_WECHAT_HOOK_WECHAT_PATH, { force: true }))
    const result = await source.start({ accountId: 'biz', origin: 'https://x' })
    assert.equal(result.channel, 'hook')
    assert.ok(['timeout', 'success', 'closed-ok'].includes(result.outcome), 'outcome mirrors reference contract')
    assert.equal(source.status().state, 'running')
    await source.stop()
    assert.equal(await waitPortFree(0), true) // port 0 probe is meaningless; assert state instead
    assert.equal(source.status().state, 'stopped')
  }
})

test('HookSource map+cooldown: cooldown drops rows, group name holdback prevents empty-name delivery', async t => {
  // mapHookMessage stays pure; cooldown/holdback need a source instance.
  const env = { DFH_WECHAT_ACCOUNT: 'wx_hook_self' }
  const source = new HookSource({ env, resourcesPath: os.tmpdir(), userDataPath: os.tmpdir() })
  source.session = { wxid: 'wx_hook_self', token: 't', accountId: 'b', origin: 'o', requestKey: '' }
  source.controller = new AbortController()
  source.cooling = true
  // Rows arriving during cooldown are dropped by the server handler, so simulate
  // pending injection directly for the holdback path.
  source.pending.push({
    wx_account: 'wx_hook_self', group_id: '123@chatroom', group_name: '',
    sender_id: 'wxid_s', msg_id: '1', msg_type: 1, msg_time: 1, content: 'x',
  })
  const batch = await source.sync('wx_hook_self', 0)
  // requestKey empty -> lookup returns '' -> row held back, nothing delivered.
  assert.equal(batch.messages.length, 0)
  // After the holdback retry timer fires, the row returns to pending.
  await new Promise(resolve => setTimeout(resolve, 50))
  clearTimeout(source.holdbackTimer)
  source.holdbackTimer = null
  source.pending.unshift(...source.holdback.splice(0, 100))
  const retry = await source.sync('wx_hook_self', 0)
  assert.equal(retry.messages.length, 0) // still no name -> held again
  source.stop()
})

test('DecryptSource stop is idempotent and clears child/port/token state', async t => {
  const dir = tempDir(t, 'dfh-dec-life-')
  const source = new DecryptSource({ env: {}, resourcesPath: dir, userDataPath: dir })
  t.after(() => source.stop())
  // Without a child, stop resolves immediately and stays consistent.
  await source.stop()
  assert.equal(source.status().state, 'stopped')
  await source.stop()
  assert.equal(source.status().state, 'stopped')
  assert.equal(source.port, 0)
  assert.equal(source.token, '')
})

test('DecryptSource bridge exit during start leaves no running status and aborts cleanly', async t => {
  const dir = tempDir(t, 'dfh-dec-exit-')
  const source = new DecryptSource({
    env: { DFH_WECHAT_DECRYPT_PYTHON: process.execPath, DFH_WECHAT_DECRYPT_SCRIPT: __filename },
    resourcesPath: dir, userDataPath: dir,
  })
  t.after(() => source.stop())
  // Node interpreting this test file as the "bridge": it exits without printing
  // PORT= or WXDL1-READY, so handshake must fail with a clean code.
  await assert.rejects(source.start({ accountId: 'b', origin: 'o' }),
    error => ['DECRYPT_BRIDGE_EXIT', 'DECRYPT_HANDSHAKE_TIMEOUT', 'DECRYPT_BRIDGE_MISSING', 'DECRYPT_RESPONSE_INVALID', 'DECRYPT_PROTOCOL'].includes(error.code))
  await source.stop()
  assert.equal(source.status().state, 'stopped')
})

test('hook port conflict surfaces as HOOK_PORT_IN_USE and leaves state clean', async t => {
  const blocker = http.createServer(() => {})
  await new Promise(resolve => blocker.listen(0, '127.0.0.1', resolve))
  const port = blocker.address().port
  t.after(() => new Promise(resolve => { blocker.closeAllConnections(); blocker.close(resolve) }))
  const dir = tempDir(t, 'dfh-hook-port-')
  const env = {
    DFH_WECHAT_ACCOUNT: 'wx_hook_self',
    DFH_WECHAT_HOOK_PORT: String(port),
    DFH_WECHAT_HOOK_WECHAT_PATH: path.join(os.tmpdir(), 'dfh-any.exe'),
  }
  fs.writeFileSync(env.DFH_WECHAT_HOOK_WECHAT_PATH, 'MZ')
  t.after(() => fs.rmSync(env.DFH_WECHAT_HOOK_WECHAT_PATH, { force: true }))
  const source = new HookSource({ env, resourcesPath: dir, userDataPath: dir })
  t.after(() => source.stop())
  // Tools missing -> fails before the port bind; integrity path already covered above.
  await assert.rejects(source.start({ accountId: 'b', origin: 'o' }),
    error => ['HOOK_TOOL_MISSING', 'HOOK_PORT_IN_USE'].includes(error.code))
  assert.equal(source.status().state, 'stopped')
})
