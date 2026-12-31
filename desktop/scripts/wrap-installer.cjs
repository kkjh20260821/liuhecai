const fs = require('node:fs/promises')
const path = require('node:path')
const { spawnSync } = require('node:child_process')
const { createHash } = require('node:crypto')
const { version, build } = require('../package.json')

const marker = Buffer.from('DFH_NSIS_BOOT_V1', 'ascii')
const trailerLength = 56

function installerPayload(data) {
  if (!data.subarray(-marker.length).equals(marker)) return null
  if (data.length < trailerLength) throw Error('Truncated installer bootstrap')
  const trailer = data.subarray(-trailerLength)
  const length = Number(trailer.readBigUInt64LE())
  if (!Number.isSafeInteger(length) || length <= 0 || length > data.length - trailerLength) {
    throw Error('Invalid installer payload length')
  }
  const payload = data.subarray(data.length - trailerLength - length, data.length - trailerLength)
  if (!createHash('sha256').update(payload).digest().equals(trailer.subarray(8, 40))) {
    throw Error('Installer payload checksum mismatch')
  }
  return payload
}

async function main() {
  const root = path.resolve(__dirname, '..')
  const release = path.resolve(root, process.env.DFH_RELEASE_DIR || build.directories.output)
  const defaultName = `Dafuhao-${version}-x64-setup.exe`
  const sourceArtifact = process.env.DFH_INSTALLER_SOURCE
    ? path.resolve(root, process.env.DFH_INSTALLER_SOURCE)
    : path.join(release, defaultName)
  const outputName = process.argv[2] || defaultName
  if (!process.env.DFH_INSTALLER_OUTPUT && path.basename(outputName) !== outputName) {
    throw Error('Output must be a filename inside the release directory')
  }
  const artifact = process.env.DFH_INSTALLER_OUTPUT
    ? path.resolve(root, process.env.DFH_INSTALLER_OUTPUT)
    : path.join(release, outputName)
  const data = await fs.readFile(sourceArtifact)
  const original = installerPayload(data) || data
  const compiler = path.join(process.env.WINDIR || 'C:\\Windows', 'Microsoft.NET', 'Framework64', 'v4.0.30319', 'csc.exe')
  await fs.access(compiler)
  const staging = await fs.mkdtemp(path.join(release, '.installer-bootstrap-'))
  try {
    const source = path.join(staging, 'InstallerBootstrap.cs')
    const launcher = path.join(staging, 'bootstrap.exe')
    const assemblyVersion = version.split('-')[0].split('.').concat('0').slice(0, 4).join('.')
    const code = (await fs.readFile(path.join(__dirname, 'installer-bootstrap.cs'), 'utf8')).replace('__VERSION__', assemblyVersion)
    await fs.writeFile(source, code)
    const result = spawnSync(compiler, [
      '/nologo', '/target:winexe', '/platform:x64', '/optimize+', '/codepage:65001',
      '/reference:System.Windows.Forms.dll', `/win32icon:${path.join(root, 'assets', 'app.ico')}`,
      `/out:${launcher}`, source,
    ], { encoding: 'utf8', windowsHide: true })
    if (result.error) throw result.error
    if (result.status !== 0) throw Error(result.stdout + result.stderr)
    const trailer = Buffer.alloc(trailerLength)
    trailer.writeBigUInt64LE(BigInt(original.length))
    createHash('sha256').update(original).digest().copy(trailer, 8)
    marker.copy(trailer, 40)
    await fs.appendFile(launcher, original)
    await fs.appendFile(launcher, trailer)
    installerPayload(await fs.readFile(launcher))
    const { buildBlockMap } = require('app-builder-lib/out/targets/blockmap/blockmap')
    const blockmap = path.join(staging, `${path.basename(artifact)}.blockmap`)
    await buildBlockMap(launcher, 'gzip', blockmap)
    await fs.rename(launcher, artifact)
    await fs.rename(blockmap, `${artifact}.blockmap`)
    console.log(`Added verified temporary-directory bootstrap to ${artifact}`)
  } finally {
    await fs.rm(staging, { recursive: true, force: true })
  }
}

module.exports = { installerPayload }
if (require.main === module) main().catch(error => { console.error(error); process.exitCode = 1 })
