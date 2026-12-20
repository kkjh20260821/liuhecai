const { test } = require('node:test')
const assert = require('node:assert/strict')
const { GwpadService } = require('../lib/gwpad-service.cjs')

const owner = { accountId: 'account-fixture', origin: 'http://127.0.0.1:8896' }
const env = { DFH_GWPAD_ACCESS_TOKEN: 'test-node-token', DFH_GWPAD_ACCOUNT_ID: owner.accountId, DFH_GWPAD_BUSINESS_ORIGIN: owner.origin }
const png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='

class FixtureSocket extends EventTarget {
  receive(raw) { this.dispatchEvent(new MessageEvent('message', { data: raw })) }
  close() { this.closed = true; this.dispatchEvent(new Event('close')) }
}

function fixture() {
  const calls = [], sockets = []
  let scanStatus = 'waiting_scan', online = true
  const service = new GwpadService({ env,
    async fetch(url, options) {
      const parsed = new URL(url)
      assert.equal(parsed.origin, 'https://api.wechatpadpro.com')
      assert.equal(options.headers['X-Cloud-Access-Token'], env.DFH_GWPAD_ACCESS_TOKEN)
      assert.equal(options.redirect, 'error')
      calls.push([options.method, parsed.pathname + parsed.search])
      let data
      switch (parsed.pathname) {
        case '/v1/Login/GetQR':
          assert.deepEqual(JSON.parse(options.body), { DeviceName: 'Dafuhao Desktop' })
          data = { Uuid: 'qr-fixture', QrBase64: png }
          break
        case '/v1/Login/CheckQR': data = { status: scanStatus }; break
        case '/v1/Login/GetLoginStatus': data = { online, syncReady: online, wxid: 'wxid_fixture' }; break
        case '/v1/Runtime/WebSocketTicket': data = { ticket: 'single-use fixture' }; break
        case '/v1/Msg/StartAutoSync': data = {}; break
        default: assert.fail('Unexpected GWPad route')
      }
      return Response.json({ Success: true, Data: data })
    },
    createSocket(url) {
      const parsed = new URL(url)
      assert.equal(parsed.origin, 'wss://api.wechatpadpro.com')
      assert.equal(parsed.pathname, '/ws/sync')
      assert.deepEqual([...parsed.searchParams], [['ticket', 'single-use fixture']])
      const socket = new FixtureSocket()
      sockets.push(socket)
      setImmediate(() => socket.receive('{"Data":{"type":"connection_ready"}}'))
      return socket
    },
  })
  return { service, calls, sockets, scanned: value => { scanStatus = value }, online: value => { online = value } }
}

test('GWPad node is scoped to the configured business account and server', async () => {
  const { service, calls } = fixture()
  await assert.rejects(service.start({ ...owner, accountId: 'other' }), /不匹配/)
  await assert.rejects(service.start({ ...owner, origin: 'https://other.example' }), /不匹配/)
  await assert.rejects(new GwpadService({ env: {} }).start(owner), /Access Token/)
  await assert.rejects(service.getQr(), /请先启动/)
  assert.equal(calls.length, 0)
})

test('GWPad checks the same QR, verifies online identity, and receives real-time event fixtures', async t => {
  const { service, calls, sockets, scanned, online } = fixture()
  t.after(() => service.stop())
  await service.start(owner)
  const qr = await service.getQr()
  assert.equal(qr.qrBase64, `data:image/png;base64,${png}`)
  await assert.rejects(service.checkQr('old-qr'), /二维码已更换/)
  assert.equal((await service.checkQr(qr.uuid)).wxid, undefined)
  await assert.rejects(service.sync('wxid_fixture'), /请先完成/)
  scanned('waiting_confirm')
  assert.equal((await service.checkQr(qr.uuid)).wxid, undefined)
  scanned('logged_in')
  online(false)
  assert.equal((await service.checkQr(qr.uuid)).wxid, undefined)
  online(true)
  assert.equal((await service.checkQr(qr.uuid)).wxid, 'wxid_fixture')
  await assert.rejects(service.sync('wxid_other'), /当前微信/)
  assert.deepEqual((await service.sync('wxid_fixture')).messages, [])
  sockets[0].receive('{"Data":{"type":"sync_message","data":{"messages":[{"new_msg_id":9223372036854775807,"sender_id":"sender-fixture","recipient_id":"wxid_fixture","content":"fixture","type":1}]}}}')
  const pulled = await service.sync('wxid_fixture')
  assert.equal(pulled.messages[0].id, '9223372036854775807')
  assert.equal(pulled.messages[0].content, 'fixture')
  assert.equal(pulled.messages[0].fromWxid, 'sender-fixture')
  assert.deepEqual((await service.sync('wxid_fixture')).messages, [])
  assert.deepEqual(calls.slice(-2), [['POST', '/v1/Runtime/WebSocketTicket'], ['POST', '/v1/Msg/StartAutoSync']])
  assert.equal(service.stop().state, 'stopped')
  assert.equal(sockets[0].closed, true)
  await assert.rejects(service.sync('wxid_fixture'), /请先启动/)
})

test('GWPad expired and verification-required results do not become logins', async t => {
  const { service, calls, scanned } = fixture()
  t.after(() => service.stop())
  await service.start(owner)
  const { uuid } = await service.getQr()
  scanned('awaiting_face')
  await assert.rejects(service.checkQr(uuid), /额外验证/)
  scanned('expired')
  await assert.rejects(service.checkQr(uuid), /失效/)
  assert.equal(calls.some(([, route]) => route.includes('GetLoginStatus')), false)
})
