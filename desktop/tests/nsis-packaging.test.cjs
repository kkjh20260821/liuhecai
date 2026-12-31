const { test } = require('node:test')
const assert = require('node:assert/strict')
const fs = require('node:fs')
const path = require('node:path')

const root = path.resolve(__dirname, '..')
const pkg = require('../package.json')
const verifyScript = fs.readFileSync(path.join(root, 'scripts/verify-nsis-build.cjs'), 'utf8')

test('release build patches and verifies the NSIS diagnostics', () => {
  assert.equal(pkg.build.nsis.include, 'scripts/installer-kill-running.nsh')
  assert.match(pkg.scripts.dist, /patch-nsis-template\.cjs/)
  assert.match(pkg.scripts.dist, /verify-nsis-build\.cjs/)
  assert.match(verifyScript, /builder-debug\.yml/)
  assert.match(verifyScript, /DFH_CUSTOM_INCLUDE_PRESENT/)
  assert.match(verifyScript, /uninstaller-write:retry/)
})
