const { test } = require('node:test')
const { strict: assert } = require('node:assert')
const fs = require('node:fs')
const os = require('node:os')
const path = require('node:path')
const crypto = require('node:crypto')
const { mapDecryptMessage, parseSseFrame, bridgeCommand, adoptBridgeAccount, DecryptSource } = require('../lib/decrypt-source.cjs')

const wx = 'wx_self_account'
const TEXT = '\u6587\u672C' // 鏂囨湰
const IMAGE = '\u56FE\u7247' // 鍥剧墖

test('adoptBridgeAccount keeps the original account or follows a scan remap', () => {
  const selected = { id: 'aaa', label: 'wxid_old_1', wxid: 'wxid_old_1' }
  assert.equal(adoptBridgeAccount(selected, { account_id: 'aaa', wxid: 'wxid_old_1' }).id, 'aaa')
  const remapped = adoptBridgeAccount({ id: 'aaa', label: 'wxid_old_1' }, { account_id: 'bbb', wxid: 'wxid_2555555554812_3837' })
  assert.equal(remapped.id, 'bbb')
  assert.equal(remapped.label, 'wxid_2555555554812_3837')
})

test('parseSseFrame extracts id/event/data and rejects malformed ids', () => {
  const frame = parseSseFrame('id: 42\nevent: message\ndata: {"type":"' + TEXT + '","content":"hi"}\n')
  assert.equal(frame.id, 42)
  assert.equal(frame.event, 'message')
  assert.equal(frame.msg.content, 'hi')
  assert.equal(parseSseFrame(': hb\n'), null)
  assert.throws(() => parseSseFrame('id: 00\ndata: {}'), error => error.code === 'DECRYPT_STREAM_INVALID')
  assert.throws(() => parseSseFrame('data: not-json'), error => error.code === 'DECRYPT_STREAM_INVALID')
})

test('mapDecryptMessage keeps verified group text rows and fills the ingest contract', () => {
  const row = mapDecryptMessage({
    type: TEXT, username: '12345678@chatroom', chat_profile: '\u65E9\u76D8\u7FA4', content: 'wxid_sale01:\n\u6FB3 01/\u9F99 30',
    timestamp: 1700000000, msg_id: '9223372036854775807', is_self_message: false,
  }, wx)
  assert.equal(row.wx_account, wx)
  assert.equal(row.group_id, '12345678@chatroom')
  assert.equal(row.group_name, '\u65E9\u76D8\u7FA4')
  assert.equal(row.sender_id, 'wxid_sale01')
  assert.equal(row.content, '\u6FB3 01/\u9F99 30')
  assert.match(row.msg_id, /^[1-9]\d{0,19}$/)
})

test('mapDecryptMessage derives a numeric msg_id from timestamp+local_id', () => {
  const row = mapDecryptMessage({ type: TEXT, username: 'wxid_a', content: '\u9999\u6E2F 03/\u86C7 41', timestamp: 1700000123, local_id: 42 }, wx)
  assert.equal(row.msg_id, '170000012300000042')
  assert.equal(row.group_id, 'private:wxid_a')
  assert.equal(row.sender_id, 'wxid_a')
})

test('mapDecryptMessage filters non-text, xml, emoji, openim, self echo and short text', () => {
  const good = { type: TEXT, username: '123@chatroom', content: 'wxid_x:\nhi', timestamp: 1700000000 }
  assert.equal(mapDecryptMessage({ ...good, type: IMAGE }, wx), null)
  assert.equal(mapDecryptMessage({ ...good, content: '<msg><x/></msg>' }, wx), null)
  assert.equal(mapDecryptMessage({ ...good, content: '[\u5FAE\u7B11]' }, wx), null)
  assert.equal(mapDecryptMessage({ ...good, username: 'wxid@openim' }, wx), null)
  assert.equal(mapDecryptMessage({ ...good, is_self_message: true, username: 'wxid_a', content: '私聊' }, wx), null)
  const selfGroup = mapDecryptMessage({ ...good, is_self_message: true, content: 'wxid_x:\n各10' }, wx)
  assert.equal(selfGroup.content, '各10')
  assert.equal(mapDecryptMessage({ ...good, content: 'x' }, wx), null)
  assert.equal(mapDecryptMessage({ ...good, username: '' }, wx), null)
})

test('bridgeCommand resolves exe override, script default and missing component', t => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'dfh-bridge-'))
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }))
  const exe = path.join(dir, 'bridge.exe')
  fs.writeFileSync(exe, 'MZ')
  assert.deepEqual(bridgeCommand({ env: { DFH_WECHAT_DECRYPT_EXE: exe }, resourcesPath: dir, userDataPath: dir }), { cmd: exe, args: ['--port', '0'], cmdType: 'exe' })
  assert.throws(() => bridgeCommand({ env: { DFH_WECHAT_DECRYPT_EXE: path.join(dir, 'nope.exe') }, resourcesPath: dir, userDataPath: dir }), error => error.code === 'DECRYPT_BRIDGE_MISSING')
  assert.throws(() => bridgeCommand({ env: {}, resourcesPath: dir, userDataPath: dir }), error => error.code === 'DECRYPT_BRIDGE_MISSING')
})

test('bridgeCommand prefers a hash-verified packaged exe and rejects tampering', t => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'dfh-bridge-pkg-'))
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }))
  const pkgDir = path.join(dir, 'wechat-decrypt')
  fs.mkdirSync(pkgDir, { recursive: true })
  const exe = path.join(pkgDir, 'bridge_server.exe')
  fs.writeFileSync(exe, 'MZ bridge build')
  const manifest = { sha256: { 'bridge_server.exe': crypto.createHash('sha256').update(fs.readFileSync(exe)).digest('hex') } }
  fs.writeFileSync(path.join(pkgDir, 'bridge-manifest.json'), JSON.stringify(manifest))
  const packagedHash = crypto.createHash('sha256').update(fs.readFileSync(exe)).digest('hex')
  fs.writeFileSync(path.join(pkgDir, 'bridge-manifest.json'), JSON.stringify({ sha256: { 'bridge_server.exe': packagedHash } }))
  const resolved = bridgeCommand({ env: {}, resourcesPath: dir, userDataPath: dir })
  assert.equal(resolved.cmd, path.join(dir, 'wechat-decrypt-runtime', 'bridge_server.exe'))
  assert.equal(fs.readFileSync(resolved.cmd, 'utf8'), 'MZ bridge build')
  // Tampering with the packaged exe must fail before copying it to runtime.
  fs.writeFileSync(exe, 'tampered')
  assert.throws(() => bridgeCommand({ env: {}, resourcesPath: dir, userDataPath: dir }),
    error => error.code === 'DECRYPT_BRIDGE_INTEGRITY')
  // A malformed manifest is not fatal: the previously hash-verified runtime copy
  // in userData keeps working (reinstall/upgrade resilience path).
  fs.writeFileSync(path.join(pkgDir, 'bridge-manifest.json'), '{oops')
  const reused = bridgeCommand({ env: {}, resourcesPath: dir, userDataPath: dir })
  assert.equal(reused.cmd, path.join(dir, 'wechat-decrypt-runtime', 'bridge_server.exe'))
})

test('bridgeCommand prefers the packaged exe even when a local Python script exists', t => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'dfh-bridge-py-'))
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }))
  const scriptDir = path.join(dir, 'wechat-decrypt-bridge')
  fs.mkdirSync(scriptDir, { recursive: true })
  const script = path.join(scriptDir, 'bridge_server.py')
  fs.writeFileSync(script, 'print("ok")')
  const pkgDir = path.join(dir, 'wechat-decrypt')
  fs.mkdirSync(pkgDir, { recursive: true })
  const exe = path.join(pkgDir, 'bridge_server.exe')
  fs.writeFileSync(exe, 'MZ onefile')
  const hash = crypto.createHash('sha256').update(fs.readFileSync(exe)).digest('hex')
  fs.writeFileSync(path.join(pkgDir, 'bridge-manifest.json'), JSON.stringify({ sha256: { 'bridge_server.exe': hash } }))
  const resolved = bridgeCommand({ env: {}, resourcesPath: dir, userDataPath: dir })
  // Target machines have no Python, so the packaged exe must win over a local script.
  assert.equal(resolved.cmd, path.join(dir, 'wechat-decrypt-runtime', 'bridge_server.exe'))
  assert.deepEqual(resolved.args, ['--port', '0'])
  assert.equal(fs.readFileSync(resolved.cmd, 'utf8'), 'MZ onefile')
})

test('bridgeCommand finds packaged bridge under nested resources root', t => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'dfh-bridge-nested-'))
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }))
  const pkgDir = path.join(dir, 'resources', 'wechat-decrypt')
  fs.mkdirSync(pkgDir, { recursive: true })
  const exe = path.join(pkgDir, 'bridge_server.exe')
  fs.writeFileSync(exe, 'MZ nested bridge')
  const hash = crypto.createHash('sha256').update(fs.readFileSync(exe)).digest('hex')
  fs.writeFileSync(path.join(pkgDir, 'bridge-manifest.json'), JSON.stringify({ sha256: { 'bridge_server.exe': hash } }))
  const result = bridgeCommand({ env: {}, resourcesPath: dir, userDataPath: dir })
  assert.equal(result.cmd, path.join(dir, 'wechat-decrypt-runtime', 'bridge_server.exe'))
})
test('DecryptSource SSE buffer accumulates frames across chunks and advances the cursor', () => {
  const source = new DecryptSource({ env: {}, resourcesPath: os.tmpdir(), userDataPath: os.tmpdir() })
  source.wxid = wx
  source.state = 'monitoring'
  // One frame split in the middle of its data line, plus a complete second frame.
  const frame1 = 'id: 1\nevent: message\ndata: {"type":"' + TEXT + '","username":"123@chatroom","content":"wxid_s:\\n\u4E0B 01"}\n\n'
  const frame2 = 'id: 2\nevent: message\ndata: {"type":"' + TEXT + '","username":"123@chatroom","content":"wxid_s:\\n\u4E0B 02"}\n\n'
  source.feedSse(frame1.slice(0, 40))
  assert.equal(source.pending.length, 0) // frame not complete yet
  source.feedSse(frame1.slice(40) + frame2.slice(0, 30))
  source.feedSse(frame2.slice(30))
  assert.equal(source.pending.length, 2)
  assert.equal(source.sseCursor, 2)
  assert.equal(source.pending[0].content, '\u4E0B 01')
  // Duplicate ids are dropped.
  source.feedSse('id: 2\nevent: message\ndata: {"type":"' + TEXT + '","username":"123@chatroom","content":"dup"}\n\n')
  assert.equal(source.pending.length, 2)
})

test('DecryptSource sync drains rows and exposes the SSE cursor to the queue', async () => {
  const source = new DecryptSource({ env: {}, resourcesPath: os.tmpdir(), userDataPath: os.tmpdir() })
  source.wxid = wx
  source.state = 'monitoring'
  source.sseCursor = 9
  source.pending.push({ wx_account: wx, group_id: 'g', sender_id: 's', msg_id: '1', msg_type: 1, msg_time: 1, content: 'x', group_name: '' })
  const batch = await source.sync(wx, 3)
  assert.equal(batch.cursor, 9)
  assert.equal(batch.messages.length, 1)
  // status() contract stays intact after runtime field writes.
  assert.equal(source.status().state, 'monitoring')
  await assert.rejects(source.sync('other', 0), error => error.code === 'WECHAT_OFFLINE')
})
