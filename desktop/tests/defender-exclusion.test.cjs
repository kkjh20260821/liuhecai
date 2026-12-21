const { test } = require('node:test')
const { strict: assert } = require('node:assert')
const fs = require('node:fs')
const os = require('node:os')
const path = require('node:path')
const { addDefenderExclusion } = require('../lib/defender-exclusion.cjs')

function tempDir(t) {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'dfh-defender-'))
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }))
  return dir
}

test('defender exclusion skips without the switch and on marker presence', t => {
  const dir = tempDir(t)
  let called = 0
  const execFile = () => { called++; return '' }
  assert.deepEqual(addDefenderExclusion(dir, { env: {}, execFile }), { skipped: 'switch-off' })
  assert.equal(called, 0)
  assert.deepEqual(addDefenderExclusion(dir, { env: { DFH_WECHAT_HOOK_DEFENDER_EXCLUSION: '1' }, platform: 'linux', execFile }), { skipped: 'non-windows' })
  assert.equal(called, 0)
  fs.writeFileSync(path.join(dir, '.defender_excluded'), 'x')
  assert.deepEqual(addDefenderExclusion(dir, { env: { DFH_WECHAT_HOOK_DEFENDER_EXCLUSION: '1' }, execFile }), { skipped: 'already-excluded' })
  assert.equal(called, 0)
})

test('defender exclusion writes the ps1, marks on success, cleans the script', t => {
  const dir = tempDir(t)
  let captured = null
  const execFile = (cmd, args) => { captured = { cmd, args: [...args] }; return '' }
  const result = addDefenderExclusion(dir, { env: { DFH_WECHAT_HOOK_DEFENDER_EXCLUSION: '1' }, execFile })
  assert.equal(result.excluded, true)
  assert.ok(fs.existsSync(path.join(dir, '.defender_excluded')), 'marker written on success')
  assert.ok(!fs.existsSync(path.join(dir, '_add_exclusion.ps1')), 'temp script cleaned')
  assert.equal(captured.cmd, 'powershell.exe')
  const command = captured.args[captured.args.indexOf('-Command') + 1]
  assert.ok(command.includes('-Verb RunAs'), 'elevated run')
  assert.ok(command.includes('-File'), 'script-file execution')
  // The script was deleted after run; verify its content via the marker write
  // and re-derive the command shape instead.
  assert.ok(command.includes(dir.replace(/'/g, "''").slice(0, 20)), 'target dir path in command')
})

test('defender exclusion failure is non-fatal and leaves no marker', t => {
  const dir = tempDir(t)
  const execFile = () => { throw new Error('UAC cancelled') }
  const result = addDefenderExclusion(dir, { env: { DFH_WECHAT_HOOK_DEFENDER_EXCLUSION: '1' }, execFile })
  assert.equal(result.excluded, false)
  assert.match(result.error, /UAC cancelled/)
  assert.ok(!fs.existsSync(path.join(dir, '.defender_excluded')), 'no marker on failure')
  assert.ok(!fs.existsSync(path.join(dir, '_add_exclusion.ps1')), 'script cleaned on failure')
})
