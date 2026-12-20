const { test } = require('node:test')
const { strict: assert } = require('node:assert')
const fs = require('node:fs/promises')
const os = require('node:os')
const path = require('node:path')
const { WxAutoService, normalizeQr, normalizeMessages, readLicense, signRequest, httpJson, parseNativeJson, waitPort, BOT_SHA256 } = require('../lib/wxauto-service.cjs')
const { wechatAccount } = require('../lib/wechat-access.cjs')

test('wxauto adapter validates license cache without exposing its token', async () => {
  const dir = await fs.mkdtemp(path.join(os.tmpdir(), 'dfh-wx-'))
  try {
    assert.throws(() => readLicense(path.join(dir, 'missing.json')), error => error.code === 'WX_LICENSE_REQUIRED')
    await fs.writeFile(path.join(dir, 'bad.json'), JSON.stringify({ licenseToken: 'x', machineId: 'short' }))
    assert.throws(() => readLicense(path.join(dir, 'bad.json')), error => error.code === 'WX_LICENSE_INVALID')
    await fs.writeFile(path.join(dir, 'good.json'), JSON.stringify({ licenseToken: 'secret-token', machineId: 'machine-id-12345678' }))
    assert.deepEqual(readLicense(path.join(dir, 'good.json')), { token: 'secret-token', machineId: 'machine-id-12345678' })
  } finally { await fs.rm(dir, { recursive: true, force: true }) }
})

test('default device name reaches the native QR request and does not reject its spaces', async () => {
  const service = new WxAutoService()
  let called
  service.request = async (route, body) => { called = { route, body }; return { Success: true, Data: { Uuid: 'fixture' } } }
  assert.equal((await service.getQrCar()).uuid, 'fixture')
  assert.equal(called.route, '/api/Login/LoginGetQRCar')
  assert.equal(called.body.DeviceName, 'Dafuhao Desktop')
  await assert.rejects(service.getQrCar({ deviceName: 'bad\0name' }), { code: 'WX_INVALID_INPUT' })
})

test('HTTP JSON preserves 64-bit message IDs and nested protobuf text wrappers', () => {
  const value = parseNativeJson('{"Data":[{"NewMsgId":9223372036854775807,"FromUserName":{"string":"alice"},"ToUserName":{"string":"me"},"Content":{"string":"hello"}},{"NewMsgId":9223372036854775806,"Content":"second"}]}')
  assert.deepEqual(normalizeMessages(value).map(m => [m.id, m.content]), [['9223372036854775807', 'hello'], ['9223372036854775806', 'second']])
  assert.equal(normalizeMessages({ NewMsgId: Number.MAX_SAFE_INTEGER + 1, Content: 'rounded' }).length, 0)
})

test('sync supplies the JSON Wxid consumed by the original controller', async t => {
  const http = require('node:http'), crypto = require('node:crypto')
  let received
  const server = http.createServer(async (req, res) => {
    let raw = ''
    for await (const chunk of req) raw += chunk
    const body = JSON.parse(raw)
    received = { path: req.url, body, signature: req.headers['x-sig'], timestamp: req.headers['x-ts'] }
    res.setHeader('Content-Type', 'application/json')
    res.end(JSON.stringify(body.Wxid === 'wxid_fixture'
      ? { Success: true, Data: { MsgList: [{ NewMsgId: '9223372036854775807', Content: 'sync fixture' }] } }
      : { Success: false, Message: 'missing JSON Wxid' }))
  })
  await new Promise(resolve => server.listen(0, '127.0.0.1', resolve))
  t.after(() => { server.closeAllConnections(); server.close() })
  const service = new WxAutoService()
  service.state = 'running'
  service.port = server.address().port
  service.requestKey = 'request-fixture'
  const result = await service.sync('wxid_fixture')
  assert.equal(result.success, true)
  assert.equal(result.messages[0].id, '9223372036854775807')
  assert.deepEqual(received.body, { Wxid: 'wxid_fixture' })
  assert.equal(received.path, '/api/Msg/Sync?wxid=wxid_fixture')
  assert.equal(received.signature, crypto.createHmac('sha256', 'request-fixture')
    .update(`${received.timestamp}:POST:${received.path}`).digest('hex'))
  await assert.rejects(service.sync(''), { code: 'WX_INVALID_INPUT' })
})

test('HTTP deadline, oversized responses, interrupted bodies and stop cancellation settle promptly', async t => {
  const server = require('node:http').createServer((req, res) => {
    if (req.url === '/large') { res.end('x'.repeat(4 * 1024 * 1024 + 1)); return }
    if (req.url === '/broken') { res.writeHead(200); res.write('{'); setImmediate(() => res.destroy()); return }
    res.writeHead(200); res.write(' ')
  })
  await new Promise(resolve => server.listen(0, '127.0.0.1', resolve))
  t.after(() => { server.closeAllConnections(); server.close() })
  const port = server.address().port
  await assert.rejects(httpJson(port, '/large', {}, {}, 1000), { code: 'WX_RESPONSE_TOO_LARGE' })
  await assert.rejects(httpJson(port, '/broken', {}, {}, 1000), { code: 'WX_SERVICE_UNAVAILABLE' })
  await assert.rejects(httpJson(port, '/stall', {}, {}, 100), { code: 'WX_SERVICE_TIMEOUT' })
  const controller = new AbortController(), pending = httpJson(port, '/stall', {}, {}, 1000, controller.signal)
  controller.abort(); await assert.rejects(pending, { code: 'WX_CANCELLED' })
  await assert.rejects(waitPort(port, 1000, { child: { exitCode: 1, signalCode: null } }), { code: 'WX_SERVICE_EXITED' })
})

test('native permission gate checks business identity, expiry and restricted-admin module rights', () => {
  const account = { id: 'fixture', permissions: ['WECHAT_AUTOMATION'], roles: ['BOSS'], trialExpired: false }
  assert.equal(wechatAccount({ code: 0, data: { account } }), 'fixture')
  assert.throws(() => wechatAccount({ code: 'AUTH_REQUIRED', data: null }), /登录/)
  assert.throws(() => wechatAccount({ code: 0, data: { ...account, trialExpired: true } }), /到期/)
  assert.throws(() => wechatAccount({ code: 0, data: { ...account, permissions: [] } }), /权限/)
  assert.throws(() => wechatAccount({ code: 0, data: { ...account, roles: ['ADMIN'] } }), /业务员/)
})

test('a foreign listener is not adopted as a successful native start and remains untouched', async t => {
  const directory = await fs.mkdtemp(path.join(os.tmpdir(), 'dfh-native-port-'))
  const server = require('node:net').createServer(socket => socket.end())
  await new Promise(resolve => server.listen(0, '127.0.0.1', resolve))
  t.after(async () => { server.close(); await fs.rm(directory, { recursive: true, force: true }) })
  // Syntactic fixture only: native execution must never happen in this branch.
  const cache = path.join(directory, 'cache.json')
  await fs.writeFile(cache, JSON.stringify({ licenseToken: 'non-executable-test-fixture', machineId: 'machine-fixture-12345' }))
  const service = new WxAutoService({ resourcesPath: path.resolve(__dirname, '../../analysis/3.0.76-wechat/app/resources'), userDataPath: directory, env: { DFH_WXAUTO_LICENSE_CACHE: cache } })
  service.port = server.address().port
  const first = service.start(), second = service.start()
  assert.equal(first, second)
  await assert.rejects(first, { code: 'WX_PORT_IN_USE' })
  await service.stop()
  assert.equal(server.listening, true); assert.equal(service.bot, null); assert.equal(service.redis, null)
})

test('wxauto adapter signs the recovered local API contract and normalizes QR fields', () => {
  const headers = signRequest('secret', 'POST', '/api/Login/LoginGetQRCar')
  assert.match(headers['X-Sig'], /^[a-f0-9]{64}$/)
  assert.match(headers['X-Ts'], /^\d+$/)
  assert.deepEqual(normalizeQr({ Code: 0, Success: true, Message: 'ok', Data: { QrBase64: 'abc', Uuid: 'u-1', QrUrl: 'https://qr.test', ExpiredTime: '30' } }), { code: 0, success: true, message: 'ok', qrBase64: 'abc', uuid: 'u-1', wxid: '', qrUrl: 'https://qr.test', expiredTime: '30' })
  assert.equal(BOT_SHA256.length, 64)
  assert.deepEqual(normalizeMessages({ Data: { MsgList: [{ NewMsgId: 7, FromUserName: 'alice', ToUserName: 'me', MsgType: 1, Content: 'hello', CreateTime: 10 }] } }), [{ id: '7', fromWxid: 'alice', toWxid: 'me', content: 'hello', msgType: 1, createTime: 10, msgSeq: null }])
})

test('wxauto service reports an explicit missing-resource error before spawning', async () => {
  const service = new WxAutoService({ resourcesPath: path.join(os.tmpdir(), 'missing-wxauto'), userDataPath: os.tmpdir(), env: { PATH: '' } })
  await assert.rejects(service.start(), error => error.code === 'WX_SERVICE_MISSING')
  assert.equal(service.status().state, 'stopped')
})
