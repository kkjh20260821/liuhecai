const fs = require('node:fs/promises')
const path = require('node:path')

function normalizeServerUrl(value) {
  if (typeof value !== 'string' || !value.trim()) throw new Error('请输入服务器地址')
  let url
  try { url = new URL(value.trim()) } catch { throw new Error('请输入完整地址，例如 https://example.com') }
  const loopback = ['localhost', '127.0.0.1', '[::1]'].includes(url.hostname)
  if (url.protocol !== 'https:' && !(url.protocol === 'http:' && loopback)) {
    throw new Error('服务器地址需要 HTTPS；本机调试可使用 http://127.0.0.1:端口')
  }
  if (url.username || url.password || url.pathname !== '/' || url.search || url.hash) {
    throw new Error('只填写服务器域名和端口，不要附带账号、路径、参数或 /api')
  }
  return url.origin
}

async function readSettings(directory, defaultUrl = '') {
  try {
    const stored = JSON.parse(await fs.readFile(path.join(directory, 'desktop-settings.json'), 'utf8'))
    return { serverUrl: normalizeServerUrl(stored.serverUrl), wechatDataDir: typeof stored.wechatDataDir === 'string' ? stored.wechatDataDir.trim() : '' }
  } catch (error) {
    if (error.code !== 'ENOENT') return { serverUrl: '', wechatDataDir: '', error: '服务器设置读取失败，请重新填写' }
    return { serverUrl: defaultUrl ? normalizeServerUrl(defaultUrl) : '', wechatDataDir: '' }
  }
}

async function writeSettings(directory, serverUrl, wechatDataDir = '') {
  const settings = { serverUrl: normalizeServerUrl(serverUrl), wechatDataDir: typeof wechatDataDir === 'string' ? wechatDataDir.trim() : '' }
  await fs.mkdir(directory, { recursive: true })
  const target = path.join(directory, 'desktop-settings.json')
  const temp = `${target}.${process.pid}.tmp`
  await fs.writeFile(temp, JSON.stringify(settings, null, 2) + '\n', 'utf8')
  await fs.rename(temp, target)
  return settings
}

module.exports = { normalizeServerUrl, readSettings, writeSettings }
