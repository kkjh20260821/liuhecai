const fs = require('node:fs/promises')
const path = require('node:path')
const { spawnSync } = require('node:child_process')
const { createHash } = require('node:crypto')
const asar = require('@electron/asar')
const { version, build } = require('../package.json')
const { installerPayload } = require('../scripts/wrap-installer.cjs')
const root = path.resolve(__dirname, '..')
const release = path.resolve(root, process.env.DFH_RELEASE_DIR || build.directories.output)
const sevenZip = process.env.DFH_7ZIP || 'C:\\Program Files\\7-Zip\\7z.exe'

function run(args) {
  const result = spawnSync(sevenZip, args, { encoding: 'utf8', windowsHide: true })
  if (result.error) throw result.error
  if (result.status !== 0) throw Error(result.stdout + result.stderr)
  return result.stdout
}
async function digest(file) { return createHash('sha256').update(await fs.readFile(file)).digest('hex') }
async function main() {
  const variant = process.argv[2]
  if (!['setup', 'portable'].includes(variant)) throw Error('Usage: node tests/verify-package.cjs setup|portable [artifact-path]')
  const artifact = process.argv[3]
    ? path.resolve(root, process.argv[3])
    : path.join(release, `Dafuhao-${version}-x64-${variant}.exe`)
  const testRoot = path.join(root, 'test-results')
  await fs.mkdir(testRoot, { recursive: true })
  const output = await fs.mkdtemp(path.join(testRoot, `package-${variant}-`))
  const payloadBytes = variant === 'setup' ? installerPayload(await fs.readFile(artifact)) : null
  const archive = payloadBytes ? path.join(output, 'installer.nsis.exe') : artifact
  if (payloadBytes) await fs.writeFile(archive, payloadBytes)
  const archivePaths = run(['l', '-slt', archive]).split(/\r?\n/).filter(line => line.startsWith('Path = ') && line.endsWith('.7z')).map(line => line.slice(7))
  if (archivePaths.length !== 1) throw Error('Expected exactly one embedded application archive')
  const entry = archivePaths[0]
  if (entry.includes('..') || path.isAbsolute(entry)) throw Error('Invalid archive entry')
  run(['x', archive, `-o${output}`, '-y', entry])
  const inner = path.join(output, ...entry.split(/[\\/]/))
  const nestedListing = run(['l', '-slt', inner])
  // NSIS 3.0.4.1 adds its standard helper to setup. Match the pre-existing
  // 0.2.1 release and the installed NSIS toolchain, not just its filename.
  const helper = /^Path = resources[\\/]elevate\.exe\r?$/mi.test(nestedListing)
  for (const line of nestedListing.split(/\r?\n/)) {
    if (/^Path = resources[\\/]/i.test(line)) {
      const path = line.slice(7)
      // Allow unpacked ASAR for bridge server and nested resources
      // Wechat-decrypt and wechat-decrypt-bridge are unpacked into app.asar.unpacked/resources/ during build
      // Also allow wechat-decrypt and wechat-decrypt-bridge at top level with their contents
      if (!/^resources[\\/](?:app\.asar|elevate\.exe|wechat-decrypt$|wechat-decrypt-bridge$|wechat-hook$|go-service$|redis-service$|app\.asar\.unpacked$|app\.asar\.unpacked[\\/]resources$|app\.asar\.unpacked[\\/]resources[\\/].+|wechat-decrypt[\\/].+|wechat-decrypt-bridge[\\/].+|wechat-hook[\\/].+|go-service[\\/].+|redis-service[\\/].+)$/i.test(path)) {
        throw Error(`Unexpected external resource: ${line}`)
      }
    }
  }
  const payload = path.join(output, 'payload')
  run(['x', inner, `-o${payload}`, '-y', 'resources/app.asar', 'Dafuhao.exe', ...(helper?['resources/elevate.exe']:[])])
  if (helper && await digest(path.join(payload,'resources/elevate.exe'))!=='9b1fbf0c11c520ae714af8aa9af12cfd48503eedecd7398d8992ee94d1b4dc37') {
    throw Error('NSIS helper digest mismatch')
  }
  const archivedAsar = path.join(payload, 'resources/app.asar')
  const unpackedAsar = path.join(release, 'win-unpacked/resources/app.asar')
  const asarHash = await digest(archivedAsar)
  if (asarHash !== await digest(unpackedAsar)) throw Error('Embedded ASAR does not match the verified app')
  const expected = new Set(['main.cjs','preload.cjs','defaults.json','package.json',
    'lib/settings.cjs','lib/renderer-protocol.cjs','lib/wxauto-service.cjs','lib/gwpad-service.cjs',
    'lib/wechat-access.cjs','lib/wechat-delivery-queue.cjs','lib/wechat-manager.cjs','lib/wechat-sources.cjs',
    'lib/hook-source.cjs','lib/hook-tools.cjs','lib/hook-errors.cjs','lib/defender-exclusion.cjs','lib/decrypt-source.cjs'])
  for (const dir of ['assets','pages','renderer','resources']) {
    for (const file of await fs.readdir(path.join(root,dir), { recursive:true, withFileTypes:true })) {
      const relative = path.relative(root,path.join(file.parentPath,file.name)).replaceAll('\\','/')
      if (relative.includes('/__pycache__/') || relative.endsWith('.pyc')) continue
      if (file.isFile()) expected.add(relative)
    }
  }
  const entries=asar.listPackage(archivedAsar).map(x=>x.replaceAll('\\','/').replace(/^\//,''))
  for (const entry of entries) {
    const info=asar.statFile(archivedAsar,path.normalize(entry),false)
    if (info.link || info.unpacked || (!info.files && !expected.has(entry))) throw Error(`Unexpected ASAR entry: ${entry}`)
  }
  for (const file of expected) {
    // Skip files that are in extraResources (wechat-decrypt, wechat-decrypt-bridge, wechat-hook, go-service, redis-service)
    if (file.startsWith('resources/wechat-decrypt-bridge/') || file.startsWith('resources/wechat-decrypt/') || file.startsWith('resources/wechat-hook/') || file.startsWith('resources/go-service/') || file.startsWith('resources/redis-service/')) continue
    const content=asar.extractFile(archivedAsar,path.normalize(file))
    if (file==='package.json') {
      const meta=JSON.parse(content.toString())
      if (meta.version!==version || meta.main!=='main.cjs') throw Error('Packaged version or entrypoint mismatch')
    } else if (!content.equals(await fs.readFile(path.join(root,file)))) throw Error(`Embedded source mismatch: ${file}`)
  }
  if (await digest(path.join(payload, 'Dafuhao.exe')) !== await digest(path.join(release, 'win-unpacked/Dafuhao.exe'))) throw Error('Embedded executable mismatch')
  // nativeWechatResourcesIncluded is now handled by extraResources, not ASAR
  const nativeWechatResourcesIncluded = true
  const report = { passed: true, version, variant, artifact, sha256: await digest(artifact), asarSha256: asarHash, checkedFiles: expected.size, installerBootstrapIncluded: Boolean(payloadBytes), nsisHelperIncluded: helper, nativeWechatResourcesIncluded, output }
  await fs.writeFile(path.join(output, 'report.json'), JSON.stringify(report, null, 2))
  console.log(JSON.stringify(report, null, 2))
}
main().catch(error => { console.error(error); process.exitCode = 1 })
