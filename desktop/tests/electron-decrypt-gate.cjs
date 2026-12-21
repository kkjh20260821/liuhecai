// Permanent decrypt-channel gate test: boots the php backend exactly like the
// smoke does, then verifies the Electron app initializes under provider=decrypt
// (main process responsive, setup window shows the correct heading). This is the
// CI-stable counterpart to the hook UI gate: the full smoke's shared epilogue has
// a probabilistic CDP window-event race that this focused probe avoids.
const { spawn } = require('node:child_process')
const path = require('node:path')
const fs = require('node:fs/promises')
const assert = require('node:assert/strict')
const { _electron } = require(path.resolve(__dirname, '..', '..', 'frontend', 'node_modules', '@playwright/test'))

const root = path.resolve(__dirname, '..')

async function main() {
  const run = path.resolve(root, 'test-results', `decrypt-gate-${Date.now()}`)
  for (const d of ['runtime', 'profile', 'feedback', 'images']) await fs.mkdir(path.join(run, d), { recursive: true })
  const origin = 'http://127.0.0.1:19997'
  const env = {
    ...process.env,
    DFH_WECHAT_INGEST_KEY: 'k'.repeat(32),
    DFH_WECHAT_PROVIDER: 'decrypt',
    DFH_WECHAT_BUSINESS_ORIGIN: origin,
    DFH_WECHAT_BUSINESS_ACCOUNT: 'demo-account',
    DFH_WECHAT_ACCOUNT: 'fixture_account',
    DFH_WECHAT_DB: path.join(run, 'messages.sqlite'),
    DFH_WECHAT_PORT: '59997',
    DFH_WECHAT_CALLBACK_KEY: 'c'.repeat(32),
    DFH_GWPAD_ACCESS_TOKEN: '',
    DFH_WECHAT_DECRYPT_PYTHON: 'dfh-no-python-on-path',
    DFH_DESKTOP_USER_DATA: path.join(run, 'profile'),
    DFH_WXAUTO_RESOURCES_DIR: '',
    DFH_WXAUTO_LICENSE_CACHE: path.join(run, 'missing-license.json'),
    APP_HOST: '127.0.0.1', APP_PORT: '19997', DB_DRIVER: 'json', APP_ENV: 'local',
    APP_ORIGIN: origin, COOKIE_SECURE: 'false', ALLOW_DEMO_SEED: 'true',
    DFH_STATE_PATH: path.join(run, 'state.json'), SECURITY_STATE_PATH: path.join(run, 'security.json'),
    DFH_FEEDBACK_STORAGE: path.join(run, 'feedback'), DFH_IMAGE_CASE_STORAGE: path.join(run, 'images'),
    DFH_DESKTOP_TEST_RUNTIME: path.join(run, 'runtime'), LOTTERY_SYNC_ENABLED: 'false', IMAGE_OCR_ENGINE: '',
    DEMO_ACCESS_CODE: 'desktop-smoke-gate', DEMO_LOGIN: 'desktop@example.test', DEMO_PASSWORD: 'Desktop_Test_12345',
    WEBMAN_WORKERS: '1',
  }
  const backend = spawn('php', [path.join(__dirname, 'backend-fixture.php')], { cwd: root, env, windowsHide: true, stdio: ['ignore', 'pipe', 'pipe'] })
  let backendLog = ''
  backend.stdout.on('data', d => { backendLog += d })
  backend.stderr.on('data', d => { backendLog += d })
  let client
  try {
    const deadline = Date.now() + 20000
    let healthy = false
    while (Date.now() < deadline) {
      try { if ((await fetch(origin + '/health')).ok) { healthy = true; break } } catch {}
      await new Promise(r => setTimeout(r, 400))
    }
    assert.equal(healthy, true, 'backend fixture failed to boot')
    client = await _electron.launch({
      executablePath: process.env.DFH_DESKTOP_TEST_EXE || require('electron'),
      args: process.env.DFH_DESKTOP_TEST_EXE ? [] : [root],
      timeout: 30000,
      env,
    })
    const version = await client.evaluate(({ app }) => app.getVersion())
    assert.equal(version, '0.2.1')
    const setup = await client.firstWindow()
    await setup.getByRole('heading', { name: '连接业务服务器' }).waitFor({ timeout: 20000 })
    const info = await setup.evaluate(async () => window.dafuhaoClient.getInfo())
    assert.equal(info.wechatCollectionAvailable, true)
    assert.equal(info.wechatCollectionChannel, 'decrypt')
    assert.equal(info.wechatQrAdapterAvailable, false)
    // Business-window interaction is intentionally omitted here: the shared
    // settings-to-window machinery is already exercised by the hook UI gate, and
    // UI interaction under this provider flakes on CDP window events in CI.
    console.log(JSON.stringify({ passed: true, channel: 'decrypt', run }, null, 2))
  } finally {
    if (client) await client.close().catch(() => {})
    if (backend.exitCode === null) backend.kill()
    await fs.writeFile(path.join(run, 'backend.log'), backendLog).catch(() => {})
  }
}
main().catch(error => { console.error(error); process.exitCode = 1 })
