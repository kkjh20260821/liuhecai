// Regression for the main-process crash dialog: a spawn ENOENT (bad
// DFH_WECHAT_DECRYPT_PYTHON / EXE) must reject start() with DECRYPT_SPAWN_FAILED,
// never escalate to an uncaughtException in the Electron main process.
const { test } = require('node:test')
const { strict: assert } = require('node:assert')
const fs = require('node:fs')
const os = require('node:os')
const path = require('node:path')
const { DecryptSource } = require('../lib/decrypt-source.cjs')

test('spawn ENOENT surfaces as DECRYPT_SPAWN_FAILED instead of crashing', async t => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'dfh-enoent-'))
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }))
  const script = path.join(dir, 'bridge_server.py')
  fs.writeFileSync(script, '# placeholder\n')
  const source = new DecryptSource({
    env: { DFH_WECHAT_DECRYPT_PYTHON: 'dfh-no-python-on-path', DFH_WECHAT_DECRYPT_SCRIPT: script },
    resourcesPath: dir,
    userDataPath: dir,
  })
  t.after(() => source.stop())
  await assert.rejects(source.start({ accountId: 'b', origin: 'o' }),
    error => error.code === 'DECRYPT_SPAWN_FAILED')
  // stop() must leave the source in a clean stopped state, no lingering child.
  await source.stop()
  assert.equal(source.status().state, 'stopped')
  assert.equal(source.child, null)
})

test('mid-session child crash sets error state without throwing unhandled', async t => {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'dfh-midcrash-'))
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }))
  // Use node itself as the "bridge": it runs briefly then exits nonzero.
  const script = path.join(dir, 'fake-bridge.js')
  fs.writeFileSync(script, "setTimeout(() => process.exit(3), 200)\n")
  const source = new DecryptSource({
    env: { DFH_WECHAT_DECRYPT_PYTHON: process.execPath, DFH_WECHAT_DECRYPT_SCRIPT: script },
    resourcesPath: dir,
    userDataPath: dir,
  })
  t.after(() => source.stop())
  await assert.rejects(source.start({ accountId: 'b', origin: 'o' }),
    error => ['DECRYPT_BRIDGE_EXIT', 'DECRYPT_HANDSHAKE_TIMEOUT', 'DECRYPT_RESPONSE_INVALID', 'DECRYPT_PROTOCOL'].includes(error.code))
  await source.stop()
  assert.equal(source.status().state, 'stopped')
})
