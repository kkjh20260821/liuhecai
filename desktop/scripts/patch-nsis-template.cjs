#!/usr/bin/env node
// Patches app-builder-lib's installer.nsh to retry and log failures while
// writing Uninstall*.exe after extraction, including a Win32 access probe.
//
// Run automatically via postinstall.  Safe to run multiple times (idempotent).

'use strict'
const fs = require('fs')
const path = require('path')

const root = path.resolve(__dirname, '..')

const SENTINEL = 'DFH-PATCH:uninstaller-write-diagnostics-v4'
const PREVIOUS_SENTINEL = '  ; DFH-PATCH:'
const ORIGINAL = '  File "/oname=${UNINSTALL_FILENAME}" "${UNINSTALLER_OUT_FILE}"\n!macroend'
const INJECT_START = '; DFH-INJECTED-INSTALLER-HOOK-BEGIN'
const INJECT_END = '; DFH-INJECTED-INSTALLER-HOOK-END'
const NEW = `  ; ${SENTINEL} Retry NSIS' uninstaller write and log each failure.
  !ifndef DFH_CUSTOM_INCLUDE_PRESENT
    !error "DFH custom installer include was not loaded"
  !endif
  !insertmacro DFH_LOG "uninstaller-write:start outdir=$OUTDIR instdir=$INSTDIR"
  Push $R5
  Push $R6
  SetOutPath "$INSTDIR"
  SetOverwrite try
  StrCpy $R6 0
  dfh_uninstall_write_loop:
    ClearErrors
    SetOutPath "$INSTDIR"
    File "/oname=\${UNINSTALL_FILENAME}" "\${UNINSTALLER_OUT_FILE}"
    IfErrors 0 dfh_uninstall_write_ok
    IntOp $R6 $R6 + 1
    !insertmacro DFH_LOG "uninstaller-write:retry attempt=$R6"
    !insertmacro DFH_UNINSTALL_FILE_PROBE "write-retry" "$R6"
    \${if} $R6 > 60
      Goto dfh_uninstall_write_give_up
    \${endif}
    Sleep 500
    Goto dfh_uninstall_write_loop
  dfh_uninstall_write_ok:
    ClearErrors
    !insertmacro DFH_LOG "uninstaller-write:result=success attempts=$R6"
    Goto dfh_uninstall_write_done
  dfh_uninstall_write_give_up:
    !insertmacro DFH_LOG "uninstaller-write:retries-exhausted attempts=$R6"
    !insertmacro DFH_UNINSTALL_FILE_PROBE "write-exhausted" "$R6"
    SetOutPath "$INSTDIR"
    SetOverwrite on
    ClearErrors
    File "/oname=\${UNINSTALL_FILENAME}" "\${UNINSTALLER_OUT_FILE}"
    IfErrors dfh_uninstall_write_fallback_failed 0
    !insertmacro DFH_LOG "uninstaller-write:fallback=success"
    Goto dfh_uninstall_write_done
  dfh_uninstall_write_fallback_failed:
    !insertmacro DFH_LOG "uninstaller-write:fallback=failed-or-ignored"
    !insertmacro DFH_UNINSTALL_FILE_PROBE "fallback-result" "$R6"
  dfh_uninstall_write_done:
  SetOverwrite on
  Pop $R6
  Pop $R5
!macroend`


function patchInstallerTemplate(src) {
  const staleStart = src.indexOf(INJECT_START)
  const staleEnd = src.indexOf(INJECT_END)
  if (staleStart >= 0 && staleEnd >= staleStart) {
    src = src.slice(0, staleStart) + src.slice(staleEnd + INJECT_END.length)
  }
  let changed = staleStart >= 0 && staleEnd >= staleStart
  for (const declaration of ['  Var /GLOBAL uninstallerFileName\n', '  Var /GLOBAL installationDir\n']) {
    if (src.includes(declaration)) {
      src = src.replace(declaration, '')
      changed = true
    }
  }
  if (!src.includes(SENTINEL)) {
    const previous = src.indexOf(PREVIOUS_SENTINEL)
    if (previous >= 0) {
      const end = src.indexOf('!macroend', previous)
      if (end < 0) throw Error('patch-nsis-template: previous patch has no macro end')
      src = src.slice(0, previous) + NEW + src.slice(end + '!macroend'.length)
      changed = true
    } else {
      if (!src.includes(ORIGINAL)) throw Error('patch-nsis-template: anchor text not found — installer.nsh may have changed')
      src = src.replace(ORIGINAL, NEW)
      changed = true
    }
  }
  return { source: src, changed }
}

function patchCommonTemplate(src) {
  const start = src.indexOf(INJECT_START)
  const end = src.indexOf(INJECT_END)
  if (start < 0 || end < start) return { source: src, changed: false }
  return { source: src.slice(0, start) + src.slice(end + INJECT_END.length), changed: true }
}

module.exports = { patchInstallerTemplate, patchCommonTemplate }

function findBuilderTemplates() {
  const paths = [path.join(root, 'node_modules/app-builder-lib/templates/nsis')]
  const pnpm = path.join(root, 'node_modules/.pnpm')
  if (fs.existsSync(pnpm)) {
    for (const entry of fs.readdirSync(pnpm)) {
      if (entry.startsWith('app-builder-lib@')) {
        paths.push(path.join(pnpm, entry, 'node_modules/app-builder-lib/templates/nsis'))
      }
    }
  }
  return [...new Set(paths.filter(dir => fs.existsSync(path.join(dir, 'include/installer.nsh')) && fs.existsSync(path.join(dir, 'common.nsh'))).map(file => fs.realpathSync(file)))]
}

if (require.main === module) {
  const templateDirs = findBuilderTemplates()
  if (templateDirs.length === 0) {
    console.error('patch-nsis-template: app-builder-lib installer.nsh template not found')
    process.exit(1)
  }
  try {
    for (const templateDir of templateDirs) {
      for (const [name, transform] of [
        [path.join('include', 'installer.nsh'), text => patchInstallerTemplate(text)],
        ['common.nsh', text => patchCommonTemplate(text)],
      ]) {
        const target = path.join(templateDir, name)
        const result = transform(fs.readFileSync(target, 'utf8'))
        if (result.changed) fs.writeFileSync(target, result.source, 'utf8')
        console.log(`patch-nsis-template: ${result.changed ? 'updated' : 'verified'} ${target}`)
      }
    }
  } catch (error) {
    console.error(error.message)
    process.exit(1)
  }
}
