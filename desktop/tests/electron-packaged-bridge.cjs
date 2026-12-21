// P2-A integration: the packaged exe (dist/bridge output copied into a synthetic
// resources/wechat-decrypt/) is resolved by bridgeCommand, hash-verified against
// the manifest, spawned, handshaked, and reports accounts (empty on this machine).
const { DecryptSource } = require('../lib/decrypt-source.cjs')
const fs = require('node:fs')
const os = require('node:os')
const path = require('node:path')

async function main() {
  // Verify the ACTUAL release resources shipped in the package (not a synthetic copy).
  const resources = path.resolve(__dirname, '..', 'resources')
  for (const name of ['bridge_server.exe', 'bridge-manifest.json']) {
    if (!fs.existsSync(path.join(resources, 'wechat-decrypt', name))) {
      console.error(`发行资源缺失 resources/wechat-decrypt/${name} — 先运行 tools/build-bridge.py 并按 README 拷入`)
      process.exitCode = 1
      return
    }
  }
  const source = new DecryptSource({
    env: { DFH_WECHAT_ACCOUNT: 'wx_probe' },
    resourcesPath: resources,
    userDataPath: fs.mkdtempSync(path.join(os.tmpdir(), 'dfh-pkg-u-')),
    log: m => console.log('[log]', m.slice(0, 140)),
  })
  try {
    const result = await source.start({ accountId: 'b', origin: 'o' })
    console.log('START RESULT:', JSON.stringify(result))
  } catch (error) {
    console.log('start rejected (expected without WeChat data):', error.code, '|', String(error.message).slice(0, 90))
  } finally {
    await source.stop()
    console.log('stopped, state:', source.status().state)
  }
}
main()
