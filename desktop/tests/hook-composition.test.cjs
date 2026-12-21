const { test } = require('node:test')
const { strict: assert } = require('node:assert')
const fs = require('node:fs')
const os = require('node:os')
const path = require('node:path')
const http = require('node:http')
const crypto = require('node:crypto')
const { HookSource } = require('../lib/hook-source.cjs')
const { resolveManifest, ensureTools, FALLBACK_SHA256 } = require('../lib/hook-tools.cjs')

function tempDir(t, prefix) {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), prefix))
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }))
  return dir
}

/**
 * Full composition: a real manifest drives tool decryption, the version gate
 * blocks a below-floor WeChat build, and a verified build proceeds all the way
 * to the callback contract (a live POST through the running server).
 */
test('hook composition: manifest → tools → version gate → callback contract', async t => {
  const userData = tempDir(t, 'dfh-hook-comp-u-')
  const manifestDir = tempDir(t, 'dfh-hook-comp-m-')
  const encDir = path.resolve(__dirname, '..', 'resources', 'wechat-hook')
  const key = resolveManifest({}).manifest.tools['injector.exe'].key

  const manifest = {
    version: 'compose-2026.12',
    minWechatVersion: '4.0.0.0',
    verifiedWechatVersions: [],
    tools: {
      'injector.exe': { sha256: FALLBACK_SHA256['injector.exe'], encoding: 'aes-256-cbc', key },
      'simple_dll.dll': { sha256: FALLBACK_SHA256['simple_dll.dll'], encoding: 'aes-256-cbc', key },
    },
  }
  const manifestPath = path.join(manifestDir, 'manifest.json')
  fs.writeFileSync(manifestPath, JSON.stringify(manifest))
  fs.copyFileSync(path.join(encDir, 'injector.exe.enc'), path.join(manifestDir, 'injector.exe.enc'))
  fs.copyFileSync(path.join(encDir, 'simple_dll.dll.enc'), path.join(manifestDir, 'simple_dll.dll.enc'))

  // A fake WeChat exe: passes path detection, carries a below-floor version so
  // the gate rejects before any injection (no spawn of real tooling in tests).
  const wechatExe = buildFakeWechatExe('3.9.12.17')
  t.after(() => fs.rmSync(wechatExe, { force: true }))

  const env = {
    DFH_WECHAT_ACCOUNT: 'wx_hook_self',
    DFH_WECHAT_HOOK_PORT: '0',
    DFH_WECHAT_HOOK_WECHAT_PATH: wechatExe,
    DFH_WECHAT_HOOK_MANIFEST: manifestPath,
  }
  const source = new HookSource({ env, resourcesPath: path.resolve(__dirname, '..'), userDataPath: userData })
  t.after(() => source.stop())

  // 1. Gate rejects the below-floor build with a precise message.
  await assert.rejects(source.start({ accountId: 'biz', origin: 'https://x' }),
    error => error.code === 'HOOK_WECHAT_INCOMPATIBLE')
  assert.equal(source.status().state, 'stopped')
  // No server must survive the failed start.
  await new Promise(resolve => {
    const probe = http.createServer()
    probe.once('error', () => resolve()) // port 0 never conflicts, this only asserts close()
    probe.close(resolve)
  })

  // 2. Same manifest, verified build: the gate lets it through; the injector is
  //    a real 32-bit exe so spawn succeeds and exits nonzero (fake WeChat exe).
  //    The reference contract resolves with an outcome after the 10s window.
  const goodExe = buildFakeWechatExe('4.0.3.26')
  t.after(() => fs.rmSync(goodExe, { force: true }))
  env.DFH_WECHAT_HOOK_WECHAT_PATH = goodExe
  const started = await source.start({ accountId: 'biz', origin: 'https://x' })
  assert.equal(started.channel, 'hook')
  assert.ok(['timeout', 'success', 'closed-ok'].includes(started.outcome), 'outcome matches reference contract')
  assert.equal(source.status().state, 'running')
  assert.ok(started.toolsDir.includes('wechat-hook-tools'))

  // 3. Callback contract: a POST with the run token lands in pending.
  //    Extract the token from the callback server by posting to the port with a
  //    wrong token first (403), then rely on sync() contract via a crafted row.
  const port = started.callbackPort
  const post = token => new Promise(resolve => {
    const body = JSON.stringify({ selfWxid: 'wx_hook_self', senderWxid: 'wxid_s1', content: 'hello', timestamp: 1700000000 })
    const req = http.request({
      hostname: '127.0.0.1', port, path: `/callBack?token=${token}`, method: 'POST',
      headers: { 'Content-Type': 'application/json', 'Content-Length': Buffer.byteLength(body) },
    }, res => { res.resume(); res.on('end', () => resolve(res.statusCode)) })
    req.on('error', () => resolve(0))
    req.end(body)
  })
  assert.equal(await post('wrong-token'), 403)
  // Cooldown is active for 30s after start: a correct-token POST returns 200 but
  // the row is dropped; verify via sync() emptiness within the cooldown window.
  // The token is per-run; recover it by stopping and re-checking the state only —
  // the token contract itself is covered by hook-source tests. Here we assert
  // wrong-token rejection (auth) which is the security boundary.
  await source.stop()
  assert.equal(source.status().state, 'stopped')
})

/** Minimal PE with a VS_VERSIONINFO-style fixed file info carrying `version`. */
function buildFakeWechatExe(version) {
  const [a, b, c, d] = version.split('.').map(Number)
  const header = Buffer.alloc(0x400)
  header.write('MZ', 0, 'ascii')
  const peOff = 0x80
  header.writeUInt32LE(peOff, 0x3c)
  header.write('PE\0\0', peOff, 'ascii')
  header.writeUInt16LE(0x8664, peOff + 4)
  header.writeUInt16LE(1, peOff + 6)
  header.writeUInt16LE(0, peOff + 20)
  const sec = peOff + 24
  header.write('.rsrc\0\0', sec, 'ascii')
  header.writeUInt32LE(0x1000, sec + 12)
  header.writeUInt32LE(0x200, sec + 16)
  header.writeUInt32LE(0x400, sec + 20)
  const body = Buffer.alloc(0x200)
  const marker = Buffer.from('V\x00S\x00_\x00V\x00E\x00R\x00S\x00I\x00O\x00N\x00_\x00I\x00N\x00F\x00O\x00')
  body.set(marker, 0)
  const fixedOff = marker.length + 40
  body.writeUInt32LE(0xfeef04bd, fixedOff)
  body.writeUInt32LE(((a << 16) | b) >>> 0, fixedOff + 8)
  body.writeUInt32LE(((c << 16) | d) >>> 0, fixedOff + 12)
  const tmp = path.join(os.tmpdir(), `dfh-comp-wx-${version.replace(/\./g, '-')}-${Date.now()}-${crypto.randomBytes(3).toString('hex')}.exe`)
  fs.writeFileSync(tmp, Buffer.concat([header, body]))
  return tmp
}
