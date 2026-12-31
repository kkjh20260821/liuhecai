const { test } = require('node:test')
const assert = require('node:assert/strict')
const { patchInstallerTemplate, patchCommonTemplate } = require('../scripts/patch-nsis-template.cjs')

const original = [
  '!macro installApplicationFiles',
  '  File "/oname=${UNINSTALL_FILENAME}" "${UNINSTALLER_OUT_FILE}"',
  '!macroend',
].join('\n')

const previousPatch = [
  '!macro installApplicationFiles',
  '  ; DFH-PATCH: Windows Defender legacy retry',
  '  SetOverwrite try',
  '  File "/oname=${UNINSTALL_FILENAME}" "${UNINSTALLER_OUT_FILE}"',
  '!macroend',
].join('\n')

test('NSIS template patch logs write retries and Win32 probe results', () => {
  const result = patchInstallerTemplate(original)
  assert.equal(result.changed, true)
  assert.match(result.source, /uninstaller-write:retry attempt=\$R6/)
  assert.match(result.source, /DFH_UNINSTALL_FILE_PROBE "write-retry" "\$R6"/)
  assert.match(result.source, /uninstaller-write:retries-exhausted/)
  assert.match(result.source, /fallback=failed-or-ignored/)
  assert.match(result.source, /DFH_CUSTOM_INCLUDE_PRESENT/)
  assert.match(result.source, /!error "DFH custom installer include was not loaded"/)
  assert.doesNotMatch(result.source, /Var \/GLOBAL (?:uninstallerFileName|installationDir)/)
  assert.equal((result.source.match(/File "\/oname=/g) || []).length, 2)
})

test('NSIS template patch upgrades the previous retry block and remains idempotent', () => {
  const upgraded = patchInstallerTemplate(previousPatch)
  assert.equal(upgraded.changed, true)
  assert.match(upgraded.source, /DFH-PATCH:uninstaller-write-diagnostics-v3/)
  assert.doesNotMatch(upgraded.source, /DFH-PATCH: Windows Defender legacy retry/)
  const repeated = patchInstallerTemplate(upgraded.source)
  assert.equal(repeated.changed, false)
  assert.equal(repeated.source, upgraded.source)
})

test('NSIS template patch rejects an unknown app-builder layout', () => {
  assert.throws(() => patchInstallerTemplate('!macro installApplicationFiles\n!macroend'), /anchor text not found/)
})

test('common NSIS template removes a duplicate custom hook include', () => {
  const duplicate = '!include "D:\\app\\scripts\\installer-kill-running.nsh"'
  const source = `; DFH-INJECTED-INSTALLER-HOOK-BEGIN\n${duplicate}\n; DFH-INJECTED-INSTALLER-HOOK-END\n!include "x64.nsh"\n`
  const result = patchCommonTemplate(source)
  assert.equal(result.changed, true)
  assert.doesNotMatch(result.source, /installer-kill-running/)
  assert.match(result.source, /!include "x64\.nsh"/)
  const repeated = patchCommonTemplate(result.source)
  assert.equal(repeated.changed, false)
})
