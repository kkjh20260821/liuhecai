const fs = require('node:fs/promises')
const path = require('node:path')
const { createHash } = require('node:crypto')
const { version, build } = require('../package.json')

async function main() {
  const release = path.resolve(__dirname, '..', process.env.DFH_RELEASE_DIR || build.directories.output)
  const manifest = {}
  const sums = []
  for (const [variant, suffix] of [['setup', 'setup.exe'], ['portable', 'portable.exe']]) {
    const file = `Dafuhao-${version}-x64-${suffix}`
    const data = await fs.readFile(path.join(release, file))
    manifest[`windows/${variant}`] = { file, version, sha512: createHash('sha512').update(data).digest('hex') }
    sums.push(`${createHash('sha256').update(data).digest('hex')}  ${file}`)
  }
  await fs.writeFile(path.join(release, 'manifest.json'), JSON.stringify(manifest, null, 2) + '\n')
  await fs.writeFile(path.join(release, 'SHA256SUMS.txt'), sums.join('\n') + '\n')
  console.log('Created client-downloads manifest.json and SHA256SUMS.txt')
}
main().catch(error => { console.error(error); process.exitCode = 1 })
