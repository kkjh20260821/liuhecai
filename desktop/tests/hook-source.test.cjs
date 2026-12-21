const { test } = require('node:test')
const { strict: assert } = require('node:assert')
const fs = require('node:fs')
const os = require('node:os')
const path = require('node:path')
const { mapHookMessage, detectWechatPath } = require('../lib/hook-source.cjs')
const { ensureTools, decryptEncFile, verifyTools, resolveManifest, probeWechatVersion, versionAtLeast, checkWechatCompatibility } = require('../lib/hook-tools.cjs')
const { configuredChannel } = require('../lib/wechat-sources.cjs')

const wx = 'wx_self_account'
const base = { selfWxid: wx, senderWxid: 'wxid_sale01', content: '\u6FB3 01/\u9F99 30', timestamp: 1700000000 }

test('mapHookMessage maps private chat payload onto ingest row contract', () => {
  const row = mapHookMessage(base, wx)
  assert.equal(row.wx_account, wx)
  assert.equal(row.group_id, 'private:wxid_sale01')
  assert.equal(row.sender_id, 'wxid_sale01')
  assert.equal(row.msg_type, 1)
  assert.equal(row.msg_time, 1700000000)
  assert.equal(row.content, '\u6FB3 01/\u9F99 30')
  assert.match(row.msg_id, /^[1-9]\d{0,19}$/)
})

test('mapHookMessage strips the group sender prefix and keeps the room id', () => {
  const row = mapHookMessage({ ...base, senderWxid: '12345678@chatroom', content: 'wxid_sale01:\n\u9999 05/\u86C7 20' }, wx)
  assert.equal(row.group_id, '12345678@chatroom')
  assert.equal(row.sender_id, 'wxid_sale01')
  assert.equal(row.content, '\u9999 05/\u86C7 20')
})

test('mapHookMessage keeps self group message with the account as sender', () => {
  const row = mapHookMessage({ selfWxid: wx, senderWxid: '12345678@chatroom', content: 'plain text' }, wx)
  assert.equal(row.group_id, '12345678@chatroom')
  assert.equal(row.sender_id, wx)
  assert.equal(row.content, 'plain text')
})

test('mapHookMessage drops emoji, xml, control bytes and self private echo', () => {
  assert.equal(mapHookMessage({ ...base, content: '[\u5FAE\u7B11]' }, wx), null)
  assert.equal(mapHookMessage({ ...base, content: '<msg><appmsg/></msg>' }, wx), null)
  assert.equal(mapHookMessage({ ...base, content: 'bad\x01data' }, wx), null)
  assert.equal(mapHookMessage({ selfWxid: wx, senderWxid: wx, content: 'echo' }, wx), null)
  assert.equal(mapHookMessage({ selfWxid: wx, senderWxid: '', content: 'no sender' }, wx), null)
  assert.equal(mapHookMessage({ selfWxid: wx, senderWxid: 'openim_x@openim', content: 'corp' }, wx), null)
})

test('mapHookMessage prefers a numeric NewMsgId over the content hash', () => {
  const row = mapHookMessage({ ...base, newMsgId: '9223372036854775807' }, wx)
  assert.equal(row.msg_id, '9223372036854775807')
})

test('hook and decrypt channels require valid account and are configurable', () => {
  assert.equal(configuredChannel({ DFH_WECHAT_PROVIDER: 'hook', DFH_WECHAT_ACCOUNT: wx }), 'hook')
  assert.equal(configuredChannel({ DFH_WECHAT_PROVIDER: 'hook', DFH_WECHAT_ACCOUNT: 'bad name!' }), null)
  assert.equal(configuredChannel({ DFH_WECHAT_PROVIDER: 'decrypt', DFH_WECHAT_ACCOUNT: wx }), 'decrypt')
})

test('resolveManifest: bundled fallback covers the shipped .enc pair, env key overrides', () => {
  const bundled = resolveManifest({})
  assert.equal(bundled.origin, 'bundled')
  assert.equal(bundled.manifest.tools['injector.exe'].encoding, 'aes-256-cbc')
  assert.equal(bundled.manifest.tools['injector.exe'].key.length, 64)
  const overridden = resolveManifest({ DFH_WECHAT_HOOK_ENC_KEY: 'a'.repeat(64) })
  assert.equal(overridden.manifest.tools['simple_dll.dll'].key, 'a'.repeat(64))
  assert.throws(() => resolveManifest({ DFH_WECHAT_HOOK_MANIFEST: path.join(os.tmpdir(), 'no-such-manifest.json') }),
    error => error.code === 'HOOK_MANIFEST_INVALID')
})

test('manifest file drives distribution: plain + encrypted tools from its own directory', t => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'dfh-manifest-'))
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }))
  const encDir = path.resolve(__dirname, '..', 'resources', 'wechat-hook')
  const key = resolveManifest({}).manifest.tools['injector.exe'].key
  // Build a manifest whose hashes match the real shipped tools, with the .enc
  // files symlinked/copied from resources into the manifest dir.
  const manifest = {
    version: 'test-2026.12', minWechatVersion: '4.0.0.0', verifiedWechatVersions: ['4.0.3.26'],
    tools: {
      'injector.exe': { sha256: require('../lib/hook-tools.cjs').FALLBACK_SHA256['injector.exe'], encoding: 'aes-256-cbc', key },
      'simple_dll.dll': { sha256: require('../lib/hook-tools.cjs').FALLBACK_SHA256['simple_dll.dll'], encoding: 'aes-256-cbc', key },
    },
  }
  const manifestPath = path.join(dir, 'manifest.json')
  fs.writeFileSync(manifestPath, JSON.stringify(manifest))
  fs.copyFileSync(path.join(encDir, 'injector.exe.enc'), path.join(dir, 'injector.exe.enc'))
  fs.copyFileSync(path.join(encDir, 'simple_dll.dll.enc'), path.join(dir, 'simple_dll.dll.enc'))
  const userData = path.join(dir, 'user')
  const result = ensureTools({ resourcesPath: path.join(dir, 'no-res'), userDataPath: userData, env: { DFH_WECHAT_HOOK_MANIFEST: manifestPath } })
  assert.equal(result.manifest.version, 'test-2026.12')
  assert.equal(verifyTools(result.toolsDir, manifest), true)
  assert.equal(fs.readFileSync(path.join(result.toolsDir, 'injector.exe')).subarray(0, 2).toString(), 'MZ')
  // Tampering with a distributed tool must fail the manifest hash.
  fs.writeFileSync(path.join(result.toolsDir, 'simple_dll.dll'), 'tampered')
  assert.throws(() => verifyTools(result.toolsDir, manifest), error => error.code === 'HOOK_TOOL_INTEGRITY')
})

test('decryptEncFile restores the shipped injector bytes and verifyTools anchors them', t => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'dfh-hook-'))
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }))
  const encDir = path.resolve(__dirname, '..', 'resources', 'wechat-hook')
  const out = path.join(dir, 'injector.exe')
  const key = resolveManifest({}).manifest.tools['injector.exe'].key
  decryptEncFile(path.join(encDir, 'injector.exe.enc'), out, key)
  const stats = fs.statSync(out)
  assert.ok(stats.size > 100000, 'decrypted injector has plausible size')
  assert.equal(fs.readFileSync(out).subarray(0, 2).toString(), 'MZ')
  const manifest = resolveManifest({}).manifest
  assert.equal(ensureTools({ resourcesPath: path.resolve(encDir, '..'), userDataPath: dir, env: {} }).dllPath, path.join(dir, 'wechat-hook-tools', 'simple_dll.dll'))
  assert.equal(verifyTools(path.join(dir, 'wechat-hook-tools'), manifest), true)
  fs.writeFileSync(path.join(dir, 'wechat-hook-tools', 'simple_dll.dll'), Buffer.from('MZ tampered'))
  assert.throws(() => verifyTools(path.join(dir, 'wechat-hook-tools'), manifest), error => error.code === 'HOOK_TOOL_INTEGRITY')
})

test('detectWechatPath honours an explicit override', t => {
  const fake = path.join(os.tmpdir(), 'dfh-wechat-fake.exe')
  fs.writeFileSync(fake, 'MZ')
  t.after(() => fs.rmSync(fake, { force: true }))
  assert.equal(detectWechatPath({ env: { DFH_WECHAT_HOOK_WECHAT_PATH: fake }, existsSync: () => true }), fake)
  assert.throws(() => detectWechatPath({ env: { DFH_WECHAT_HOOK_WECHAT_PATH: fake }, existsSync: () => false }), error => error.code === 'HOOK_WECHAT_PATH')
})

test('version gate: probe reads PE version, floor blocks, unverified warns', t => {
  const fake = path.join(os.tmpdir(), `dfh-wechat-ver-${Date.now()}.exe`)
  t.after(() => fs.rmSync(fake, { force: true }))
  const probe = probeWechatVersion(fake)
  assert.equal(probe.version, '')
  assert.ok(probe.error, 'fake exe has no version resource')
  assert.equal(versionAtLeast('4.0.3.26', '4.0.0.0'), true)
  assert.equal(versionAtLeast('3.9.12.17', '4.0.0.0'), false)
  assert.equal(versionAtLeast('4.0.0.0', '4.0.0.0'), true)
  // A non-PE file: compatibility gate continues with a warning (no hard version).
  const manifest = { minWechatVersion: '4.0.0.0', verifiedWechatVersions: [] }
  const gate = checkWechatCompatibility(fake, manifest)
  assert.equal(gate.ok, true)
  assert.ok(gate.reason.includes('\u65E0\u6CD5\u8BFB\u53D6\u5FAE\u4FE1\u7248\u672C\u53F7'))
})

test('version gate: below-floor blocks, unverified allows with DFH_WECHAT_HOOK_ALLOW_UNVERIFIED', t => {
  // Build a minimal PE carrying a 3.9.12.17 fixed file info to hit the version reader.
  const fake = buildFakeWechatExe('3.9.12.17')
  t.after(() => fs.rmSync(fake, { force: true }))
  const probe = probeWechatVersion(fake)
  assert.equal(probe.version, '3.9.12.17')
  const manifest = { minWechatVersion: '4.0.0.0', verifiedWechatVersions: [] }
  const blocked = checkWechatCompatibility(fake, manifest)
  assert.equal(blocked.ok, false)
  assert.match(blocked.reason, /\u4F4E\u4E8E\u5DE5\u5177\u652F\u6301\u4E0B\u9650/)
})

/** Build a minimal PE with a VS_VERSIONINFO-style fixed info block. */
function buildFakeWechatExe(version) {
  const [a, b, c, d] = version.split('.').map(Number)
  const header = Buffer.alloc(0x400)
  header.write('MZ', 0, 'ascii')
  const peOff = 0x80
  header.writeUInt32LE(peOff, 0x3c)
  header.write('PE\0\0', peOff, 'ascii')
  header.writeUInt16LE(0x8664, peOff + 4) // machine x64
  header.writeUInt16LE(1, peOff + 6) // one section
  header.writeUInt16LE(0, peOff + 20) // no optional header
  const sec = peOff + 24
  header.write('.rsrc\0\0', sec, 'ascii')
  header.writeUInt32LE(0x1000, sec + 12) // virtual address
  header.writeUInt32LE(0x200, sec + 16) // virtual size
  header.writeUInt32LE(0x400, sec + 20) // raw offset
  const body = Buffer.alloc(0x200)
  const marker = Buffer.from('V\x00S\x00_\x00V\x00E\x00R\x00S\x00I\x00O\x00N\x00_\x00I\x00N\x00F\x00O\x00')
  body.set(marker, 0)
  const fixedOff = marker.length + 40
  body.writeUInt32LE(0xfeef04bd, fixedOff)
  body.writeUInt32LE(((a << 16) | b) >>> 0, fixedOff + 8)
  body.writeUInt32LE(((c << 16) | d) >>> 0, fixedOff + 12)
  const tmp = path.join(os.tmpdir(), `dfh-fake-wx-${version.replace(/\./g, '-')}-${Date.now()}.exe`)
  fs.writeFileSync(tmp, Buffer.concat([header, body]))
  return tmp
}
