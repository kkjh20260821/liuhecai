// Regression for the main-process crash dialog: a spawn ENOENT (bad
// DFH_WECHAT_DECRYPT_PYTHON / EXE) must reject start() with DECRYPT_SPAWN_FAILED,
// never escalate to an uncaughtException in the Electron main process.
const { test } = require('node:test')
const { strict: assert } = require('node:assert')
const fs = require('node:fs')
const os = require('node:os')
const path = require('node:path')
const { DecryptSource, bridgeCommand, pythonAvailable, isStorePythonAliasEvidence } = require('../lib/decrypt-source.cjs')

test('store-python alias probe result is treated as unavailable python', () => {
  // pythonAvailable must reject the Windows Store app-execution alias: a
  // stub that reports productid=... output (or exit 9009) even when its
  // simple probe happens to exit 0, otherwise packaged-exe-less machines
  // spawn the stub and surface a confusing DECRYPT_BRIDGE_EXIT code=9009.
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'dfh-storealias-'))
  const script = path.join(dir, 'bridge_server.py')
  fs.writeFileSync(script, '# placeholder\n')
  try {
    // isStorePythonAliasEvidence must catch all Store-alias fingerprints.
    assert.equal(isStorePythonAliasEvidence({ status: 9009, stdout: '', stderr: '' }), true,
      'exit 9009 must be treated as Store alias')
    assert.equal(isStorePythonAliasEvidence({ status: 0, stdout: 'dp/?productid=9NJ46SX7X90P', stderr: '' }), true,
      'productid in stdout must be treated as Store alias')
    assert.equal(isStorePythonAliasEvidence({ status: 0, stdout: '', stderr: 'Python was not found' }), true,
      '"Python was not found" in stderr must be treated as Store alias')
    assert.equal(isStorePythonAliasEvidence({ status: 0, stdout: '', stderr: '' }), false,
      'clean exit 0 must NOT be treated as Store alias')
    assert.equal(isStorePythonAliasEvidence({ status: 1, stdout: '', stderr: '' }), false,
      'exit 1 alone (e.g. missing Crypto) must NOT be treated as Store alias')
    // pythonAvailable with an inherently-broken command must return false (exit 9009-like behaviour).
    // Use a known nonexistent exe: on Windows it exits 9009 from cmd.exe context,
    // but spawnSync with a missing exe raises or returns a non-zero status ≥ 1.
    // The important contract: a true Store alias (exit 9009) must return false.
    assert.equal(pythonAvailable('dfh-no-python-executable-at-all'), false,
      'nonexistent python command must return false')
  } finally {
    fs.rmSync(dir, { recursive: true, force: true })
  }
})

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
