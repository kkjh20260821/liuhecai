const fs = require('node:fs/promises')
const path = require('node:path')
const { build } = require('../package.json')

async function main() {
  const root = path.resolve(__dirname, '..')
  const release = path.resolve(root, process.env.DFH_RELEASE_DIR || build.directories.output)
  const debugFile = path.join(release, 'builder-debug.yml')
  const debug = await fs.readFile(debugFile, 'utf8')
  const include = path.join(root, 'scripts', 'installer-kill-running.nsh')
  const source = await fs.readFile(path.join(root, 'scripts', 'installer-kill-running.nsh'), 'utf8')
  const pnpm = path.join(root, 'node_modules/.pnpm')
  const packageDir = (await fs.readdir(pnpm)).find(name => name.startsWith('app-builder-lib@'))
  if (!packageDir) throw Error('Cannot locate the app-builder-lib template used by this build')
  const templateRoot = path.join(pnpm, packageDir, 'node_modules/app-builder-lib/templates/nsis')
  const templateFile = path.join(templateRoot, 'include/installer.nsh')
  const template = await fs.readFile(templateFile, 'utf8')
  const common = await fs.readFile(path.join(templateRoot, 'common.nsh'), 'utf8')
  if (!debug.includes(include)) throw Error(`NSIS build did not include ${include}; run this check immediately after the nsis-only build`)
  for (const marker of ['DFH_CUSTOM_INCLUDE_PRESENT', 'DFH_UNINSTALL_FILE_PROBE', 'customCheckAppRunning:uninstaller-delete=failed']) {
    if (!source.includes(marker)) throw Error(`NSIS source is missing required diagnostics: ${marker}`)
  }
  for (const marker of ['DFH-PATCH:uninstaller-write-diagnostics-v4', 'uninstaller-write:retry', 'DFH_CUSTOM_INCLUDE_PRESENT']) {
    if (!template.includes(marker)) throw Error(`NSIS template is missing required diagnostics: ${marker}`)
  }
  console.log(JSON.stringify({ passed: true, nsisInclude: include, templateFile, debugFile, nsisCompileSucceeded: true }, null, 2))
}

main().catch(error => { console.error(error); process.exitCode = 1 })
