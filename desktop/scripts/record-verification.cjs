const fs = require('node:fs/promises')
const path = require('node:path')
const { createHash } = require('node:crypto')
const { version, build } = require('../package.json')
const root = path.resolve(__dirname, '..')
const release = path.resolve(root, build.directories.output)
const json = async file => JSON.parse(await fs.readFile(file, 'utf8'))
const hashes = data => Object.fromEntries(['sha256', 'sha512'].map(algorithm => [algorithm, createHash(algorithm).update(data).digest('hex')]))

async function main() {
  const options = Object.fromEntries(Array.from({ length: (process.argv.length - 2) / 2 }, (_, i) => [process.argv[i * 2 + 2], process.argv[i * 2 + 3]]))
  for (const key of ['--smoke', '--setup', '--portable']) if (!options[key]) throw Error(`Required ${key} report.json`)
  const smokePath = path.resolve(options['--smoke']), smoke = await json(smokePath)
  const executable = path.join(release, 'win-unpacked/Dafuhao.exe')
  if (!smoke.passed || smoke.applicationVersion !== version || path.resolve(smoke.executable) !== executable || smoke.pageErrors.length) throw Error('A passing packaged application smoke of this version is required')
  const manifest = await json(path.join(release, 'manifest.json'))
  const artifacts = [], packageReports = []
  for (const variant of ['setup', 'portable']) {
    const reportPath = path.resolve(options[`--${variant}`]), report = await json(reportPath)
    const file = path.join(release, `Dafuhao-${version}-x64-${variant}.exe`), data = await fs.readFile(file)
    const digest = hashes(data)
    if (!report.passed || report.version !== version || report.artifact !== file || report.sha256 !== digest.sha256 || report.nativeResourcesIncluded !== false) throw Error('Package verification does not match current artifacts')
    if (manifest[`windows/${variant}`]?.sha512 !== digest.sha512) throw Error('Release manifest hash mismatch')
    artifacts.push({ kind: `windows/${variant}`, path: file, size: data.length, ...digest })
    packageReports.push({ reportPath, ...report })
  }
  if (packageReports[0].asarSha256 !== packageReports[1].asarSha256) throw Error('Artifact payloads disagree')
  const evidence = {
    generatedAt: new Date().toISOString(), version,
    vueToExe: { status: 'verified within recorded tests', artifacts, testedExecutable: executable, smokeReport: smokePath,
      checks: smoke.checks, pageErrors: smoke.pageErrors, packageReports },
    wechatLocal: { supportedOptInProviders: ['sqlite', 'callback'], realSourceVerified: false },
    wechatQr: { status: 'disabled by default', selectedMode: null, collectionAvailable: false,
      protocolEvidence: smoke.protocolEvidence, supportedOptInProviders: ['car', 'gwpad'],
      remaining: ['Authorized real message source', 'Real group message delivery and identity mapping'] },
    limitations: ['Windows code signing not configured', 'Runtime tests use isolated local webman; deployed HTTPS not supplied',
      'Simulated protocol UI tests do not establish real WeChat login or collection', 'Portable wrapper payload verified; wrapper login UI not automated']
  }
  await fs.writeFile(path.join(release, 'verification.json'), JSON.stringify(evidence, null, 2) + '\n')
  console.log(JSON.stringify({ version, artifactHashesVerified: true, packagedSmokeChecks: smoke.checks.length, actualWechatFlowComplete: false }, null, 2))
}
main().catch(error => { console.error(error); process.exitCode = 1 })
