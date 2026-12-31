const fs = require('node:fs')
const path = require('node:path')
const http = require('node:http')
const crypto = require('node:crypto')
const { spawn } = require('node:child_process')
const net = require('node:net')
const { setTimeout: delay } = require('node:timers/promises')

const BOT_SHA256 = 'c11a4fafcf3c683f414e7aef30a0c593d036ef045784e3b2976cb69ce49d0beb'
const LICENSE_FILE = 'wxauto-go-license.json'
const DEFAULT_PORT = 8062
const UUID = /^[A-Za-z0-9_.:-]{1,256}$/

function safeError(code, message) {
  const error = new Error(message)
  error.code = code
  return error
}

function readLicense(file, { optional = false } = {}) {
  if (optional && !fs.existsSync(file)) return null
  if (!fs.existsSync(file)) throw safeError('WX_LICENSE_REQUIRED', '未找到微信协议授权缓存，请配置有效的 wxauto-go-license.json')
  let data
  try {
    if (fs.statSync(file).size > 256 * 1024) throw new Error('oversize')
    data = JSON.parse(fs.readFileSync(file, 'utf8').replace(/^\uFEFF/, ''))
  } catch { throw safeError('WX_LICENSE_INVALID', '微信协议授权缓存格式无效') }
  if (!data || typeof data !== 'object' || typeof data.licenseToken !== 'string' || !data.licenseToken.trim() ||
      data.licenseToken.length > 128 * 1024 || /[\r\n\0]/.test(data.licenseToken) ||
      typeof data.machineId !== 'string' || data.machineId.length < 16 || data.machineId.length > 1024 || /[\r\n\0]/.test(data.machineId)) {
    throw safeError('WX_LICENSE_INVALID', '微信协议授权缓存缺少必要字段')
  }
  return { token: data.licenseToken, machineId: data.machineId }
}

function portOpen(port) {
  return new Promise((resolve, reject) => {
    const socket = new net.Socket()
    const done = result => { socket.destroy(); resolve(result) }
    socket.setTimeout(300)
    socket.once('connect', () => done(true))
    socket.once('error', () => done(false))
    socket.once('timeout', () => done(false))
    socket.connect(port, '127.0.0.1')
  })
}

async function waitPort(port, timeoutMs = 8000, { child, signal, failure = () => null } = {}) {
  const deadline = Date.now() + timeoutMs
  while (Date.now() < deadline) {
    signal?.throwIfAborted()
    if (failure()) throw failure()
    if (child && (child.exitCode !== null || child.signalCode !== null)) throw safeError('WX_SERVICE_EXITED', '微信协议子进程已退出，请检查授权和组件')
    if (await portOpen(port)) {
      signal?.throwIfAborted()
      if (failure()) throw failure()
      return true
    }
    await delay(100, undefined, { signal })
  }
  throw safeError('WX_SERVICE_TIMEOUT', '微信协议服务启动超时')
}

function parseNativeJson(raw) {
  return JSON.parse(raw, (key, value, context) => {
    if (/^(new_?msg_?id|msg_?id|client_?msg_?id|message_?id|id)$/i.test(key) && typeof value === 'number' && !Number.isSafeInteger(value)) {
      if (!context?.source || !/^-?\d+$/.test(context.source)) throw new Error('Message ID precision unavailable')
      return context.source
    }
    return value
  })
}

function httpJson(port, requestPath, body, headers, timeoutMs = 15000, signal) {
  return new Promise((resolve, reject) => {
    let response, settled = false, timer
    const finish = (error, value) => {
      if (settled) return
      settled = true; clearTimeout(timer); signal?.removeEventListener('abort', abort)
      if (error) { reject(error); response?.destroy(); request.destroy() } else resolve(value)
    }
    const abort = () => finish(safeError('WX_CANCELLED', '微信协议操作已停止'))
    const payload = body == null ? '' : JSON.stringify(body)
    const request = http.request({ hostname: '127.0.0.1', port, path: requestPath, method: 'POST',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'Content-Length': Buffer.byteLength(payload), ...headers } }, incoming => {
      response = incoming
      const chunks = []; let bytes = 0
      incoming.on('error', () => finish(safeError('WX_SERVICE_UNAVAILABLE', '微信协议响应中断')))
      incoming.on('aborted', () => finish(safeError('WX_SERVICE_UNAVAILABLE', '微信协议响应中断')))
      incoming.on('data', chunk => {
        bytes += chunk.length
        if (bytes > 4 * 1024 * 1024) finish(safeError('WX_RESPONSE_TOO_LARGE', '微信协议响应超过大小限制'))
        else chunks.push(chunk)
      })
      incoming.on('end', () => {
        if (settled) return
        if (incoming.statusCode < 200 || incoming.statusCode >= 300) return finish(safeError('WX_SERVICE_HTTP', `微信协议服务返回 HTTP ${incoming.statusCode}`))
        let parsed = null
        try { parsed = parseNativeJson(Buffer.concat(chunks).toString('utf8')) } catch { return finish(safeError('WX_BAD_RESPONSE', '微信协议服务返回了无效 JSON')) }
        finish(null, parsed)
      })
    })
    timer = setTimeout(() => finish(safeError('WX_SERVICE_TIMEOUT', '微信协议请求超时')), timeoutMs)
    request.once('error', () => finish(safeError('WX_SERVICE_UNAVAILABLE', '微信协议服务不可用')))
    signal?.addEventListener('abort', abort, { once: true })
    if (signal?.aborted) { abort(); return }
    if (payload) request.write(payload)
    request.end()
  })
}

function signRequest(key, method, requestPath) {
  const timestamp = Math.floor(Date.now() / 1000).toString()
  const signature = crypto.createHmac('sha256', key).update(`${timestamp}:${method}:${requestPath}`).digest('hex')
  return { 'X-Sig': signature, 'X-Ts': timestamp }
}

function unwrapResponse(value) {
  if (!value || typeof value !== 'object' || Array.isArray(value)) return value
  if (value.data && typeof value.data === 'object' && !Array.isArray(value.data)) return value.data
  if (value.Data && typeof value.Data === 'object' && !Array.isArray(value.Data)) return value.Data
  return value
}

function normalizeQr(value) {
  const row = unwrapResponse(value) || {}
  const pick = (...keys) => keys.map(key => row[key]).find(item => typeof item === 'string' && item.length <= 2 * 1024 * 1024) || ''
  return { code: value?.code ?? value?.Code ?? null, success: value?.success ?? value?.Success ?? null,
    message: typeof value?.message === 'string' ? value.message.slice(0, 500) : typeof value?.Message === 'string' ? value.Message.slice(0, 500) : '',
    qrBase64: pick('QrBase64', 'qrBase64', 'qr_base64'), uuid: pick('Uuid', 'uuid'), wxid: pick('Wxid', 'wxid'), qrUrl: pick('QrUrl', 'qrUrl', 'qr_url'),
    expiredTime: pick('ExpiredTime', 'expiredTime', 'expired_time') }
}

function field(row, names) {
  for (const name of names) {
    const key = Object.keys(row || {}).find(candidate => candidate.toLowerCase() === name.toLowerCase())
    if (key && row[key] !== null && row[key] !== undefined) return row[key]
  }
  return null
}

function normalizeMessages(value) {
  const messages = [], seen = new Set()
  const text = value => typeof value === 'string' ? value : typeof value?.string === 'string' ? value.string : typeof value?.String === 'string' ? value.String : ''
  function visit(node, depth = 0) {
    if (depth > 5 || node == null) return
    if (Array.isArray(node)) { for (const item of node) visit(item, depth + 1); return }
    if (typeof node !== 'object') return
    const content = text(field(node, ['Content', 'content', 'PushContent', 'pushContent']))
    const fromWxid = text(field(node, ['FromUserName', 'fromUserName', 'SenderWxid', 'senderWxid']))
    const toWxid = text(field(node, ['ToUserName', 'toUserName', 'ReceiverWxid', 'receiverWxid']))
    const roomId = text(field(node, ['RoomId', 'roomId', 'ChatRoomId', 'chatRoomId', 'StrTalker', 'strTalker', 'Talker', 'talker']))
    const explicitSenderId = text(field(node, ['ActualUserName', 'actualUserName', 'SenderWxid', 'senderWxid', 'MemberWxid', 'memberWxid']))
    const groupId = [roomId, fromWxid].find(value => /@chatroom$/i.test(value)) || ''
    const senderId = explicitSenderId || (groupId && fromWxid !== groupId ? fromWxid : '')
    const groupName = text(field(node, ['RoomName', 'roomName', 'ChatRoomName', 'chatRoomName', 'GroupName', 'groupName']))
    const senderName = text(field(node, ['ActualNickName', 'actualNickName', 'SenderName', 'senderName', 'MemberName', 'memberName']))
    const msgId = field(node, ['NewMsgId', 'newMsgId', 'MsgId', 'msgId', 'ClientMsgId', 'clientMsgId'])
    if ((content || fromWxid || toWxid) && (typeof msgId === 'string' || Number.isSafeInteger(msgId)) && String(msgId).length > 0) {
      const id = String(msgId)
      const key = JSON.stringify([groupId, fromWxid, toWxid, id])
      if (!seen.has(key)) {
        seen.add(key)
        const normalized = { id, fromWxid: typeof fromWxid === 'string' ? fromWxid.slice(0, 256) : '', toWxid: typeof toWxid === 'string' ? toWxid.slice(0, 256) : '',
          content: typeof content === 'string' ? content : '', msgType: field(node, ['MsgType', 'msgType']), createTime: field(node, ['CreateTime', 'createTime']), msgSeq: field(node, ['MsgSeq', 'msgSeq']) }
        if (groupId) normalized.groupId = groupId.slice(0, 256)
        if (senderId) normalized.senderId = senderId.slice(0, 256)
        if (groupName) normalized.groupName = groupName.slice(0, 128)
        if (senderName) normalized.senderName = senderName.slice(0, 128)
        messages.push(normalized)
      }
    }
    for (const child of Object.values(node)) visit(child, depth + 1)
  }
  visit(value)
  return messages
}

class WxAutoService {
  constructor({ appPath, resourcesPath, userDataPath, env = process.env } = {}) {
    this.appPath = appPath || process.cwd()
    this.resourcesPath = resourcesPath || this.appPath
    this.userDataPath = userDataPath || process.cwd()
    this.env = env
    this.bot = null
    this.redis = null
    this.requestKey = ''
    this.port = DEFAULT_PORT
    this.state = 'stopped'
    this.lastError = ''
    this.starting = null
    this.stopping = null
    this.controller = new AbortController()
    // wxid confirmed at login; set by checkQr once the QR scan completes
    this._wxid = ''
  }

  serviceDir() {
    if (this.env.DFH_WXAUTO_SERVICE_DIR) return path.resolve(this.env.DFH_WXAUTO_SERVICE_DIR)
    return path.join(this.resourcesPath, 'go-service')
  }

  licensePath() { return this.env.DFH_WXAUTO_LICENSE_CACHE || path.join(this.env.APPDATA || this.userDataPath, 'lhc-user-frontend', LICENSE_FILE) }

  /** Fetch the vendor-issued license uploaded by an administrator, then cache it locally. */
  async fetchLicenseFromServer({ accountId, origin, fetch = globalThis.fetch, token, deviceHeaders = {} }) {
    if (!origin) throw safeError('WX_LICENSE_SERVER', '尚未配置业务服务器，无法获取微信协议授权')
    const machineId = readLicense(this.licensePath(), { optional: true })?.machineId
      || crypto.randomUUID().replace(/-/g, '')
    const response = await fetch(origin + '/api/wechat/wxauto-license', {
      method: 'POST', redirect: 'error', signal: AbortSignal.any([this.controller.signal, AbortSignal.timeout(9000)]),
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', ...(token ? { Authorization: `Bearer ${token}` } : {}), ...deviceHeaders },
      body: JSON.stringify({ machineId }),
    })
    const body = await response.json().catch(() => null)
    if (response.status === 404 || body?.code === 'WXAUTO_LICENSE_MISSING') {
      throw safeError('WX_LICENSE_REQUIRED', '服务端尚未配置本机微信协议授权，请联系管理员上传 wxauto license')
    }
    if (!response.ok || ![0, '0'].includes(body?.code)) {
      throw safeError('WX_LICENSE_SERVER', body?.message || `授权获取失败 HTTP ${response.status}`)
    }
    const data = body.data || {}
    if (typeof data.licenseToken !== 'string' || !data.licenseToken || typeof data.machineId !== 'string') {
      throw safeError('WX_LICENSE_SERVER', '授权响应格式无效')
    }
    const cachePath = this.licensePath()
    fs.mkdirSync(path.dirname(cachePath), { recursive: true })
    fs.writeFileSync(cachePath, JSON.stringify({
      licenseToken: data.licenseToken, machineId: data.machineId,
      expiresAt: data.expiresAt || '', graceUntil: data.graceUntil || '', keyId: data.keyId || '',
      updatedAt: new Date().toISOString(),
    }), { mode: 0o600 })
    return { token: data.licenseToken, machineId: data.machineId }
  }

  status() { return { state: this.state, port: this.state === 'running' ? this.port : null, lastError: this.lastError, qrAdapterAvailable: true, loginVerified: false, channel: 'car' } }

  /**
   * WechatManager source contract: return the confirmed wxid.
   * Throws WECHAT_OFFLINE (like PlainSource/DecryptSource) when not logged in.
   */
  identity() {
    if (this.state !== 'running' || !this._wxid) {
      throw safeError('WECHAT_OFFLINE', '微信协议服务未启动或尚未完成登录')
    }
    return this._wxid
  }

  /** ipad channel alias for getQrCar (WechatManager calls source.getQr() for ipad). */
  async getQr() {
    return this.getQrCar({ loginType: 'car' })
  }

  start() {
    if (this.starting) return this.starting
    if (this.state === 'running') return Promise.resolve(this.status())
    this.starting = this.startInternal().finally(() => { this.starting = null })
    return this.starting
  }

  async startInternal() {
    if (this.stopping) await this.stopping
    const controller = this.controller = new AbortController()
    const dir = this.serviceDir(), binary = path.join(dir, 'chatbot_server.exe'), contract = path.join(dir, 'conf', 'client-network-contract.json')
    if (!fs.existsSync(binary) || !fs.existsSync(contract)) throw safeError('WX_SERVICE_MISSING', 'EXE 中未包含微信协议服务资源')
    let manifest
    try { manifest = JSON.parse(fs.readFileSync(contract, 'utf8')) } catch { throw safeError('WX_SERVICE_INTEGRITY', '微信协议服务配置无效') }
    if (manifest?.version !== 2 || manifest?.network_contract !== 'app-egress-wechat-direct-v2' || manifest?.binaries?.['chatbot_server.exe'] !== BOT_SHA256) throw safeError('WX_SERVICE_INTEGRITY', '微信协议服务版本不匹配')
    if (crypto.createHash('sha256').update(fs.readFileSync(binary)).digest('hex') !== BOT_SHA256) throw safeError('WX_SERVICE_INTEGRITY', '微信协议服务完整性校验失败')
    const license = readLicense(this.licensePath())
    if (await portOpen(this.port) || await portOpen(6379)) throw safeError('WX_PORT_IN_USE', '微信协议服务端口已被占用，请先停止原客户端中的采集服务')
    controller.signal.throwIfAborted()
    this.state = 'starting'; this.lastError = ''; this.requestKey = crypto.randomBytes(32).toString('hex')
    const bootKey = crypto.randomBytes(32).toString('hex'), launchTimestamp = Math.floor(Date.now() / 1000).toString()
    const launch = `${crypto.createHmac('sha256', bootKey).update(launchTimestamp).digest('hex')}:${launchTimestamp}`
    const runtimeEnv = Object.fromEntries(Object.entries(this.env).filter(([key]) => !/^(?:(?:https?|all)_proxy|DFH_WECHAT_.*|DFH_GWPAD_.*)$/i.test(key)))
    const workDir = path.join(this.userDataPath, 'wxauto-runtime')
    fs.mkdirSync(workDir, { recursive: true })
    fs.cpSync(dir, workDir, { recursive: true })
    Object.assign(runtimeEnv, { WX_BRIDGE_BOOT_KEY: bootKey, WX_BRIDGE_REQUEST_KEY: this.requestKey, WX_LICENSE_MACHINE_ID: license.machineId, WX_DISABLE_PARENT_WATCHDOG: '1', PATH: `${path.join(workDir, 'lib')};${this.env.PATH || ''}` })
    let childFailure = null
    const manage = child => {
      child.once('error', () => { childFailure = safeError('WX_SERVICE_SPAWN', '微信协议组件启动失败'); controller.abort(childFailure) })
      child.once('exit', () => {
        if (!controller.signal.aborted) {
          childFailure = safeError('WX_SERVICE_EXITED', '微信协议组件已退出，请检查授权和组件')
          this.lastError = childFailure.message
          void this.stop().finally(() => { if (this.controller === controller) this.state = 'error' })
        }
      })
      return child
    }
    try {
      const redis = path.join(this.resourcesPath, 'redis-service', 'win', 'redis-server.exe')
      if (!fs.existsSync(redis)) throw safeError('WX_SERVICE_MISSING', 'EXE 中缺少 Redis 组件')
      this.redis = manage(spawn(redis, ['--port', '6379', '--bind', '127.0.0.1', '--daemonize', 'no', '--save', '', '--appendonly', 'no', '--maxmemory', '128mb', '--maxmemory-policy', 'allkeys-lru', '--databases', '3', '--loglevel', 'warning', '--protected-mode', 'yes'], { cwd: workDir, env: runtimeEnv, stdio: 'ignore', windowsHide: true }))
      await waitPort(6379, 8000, { child: this.redis, signal: controller.signal, failure: () => childFailure })
      controller.signal.throwIfAborted()
      this.bot = manage(spawn(path.join(workDir, 'chatbot_server.exe'), ['--launch-token', launch, '--license-token', license.token], { cwd: workDir, env: runtimeEnv, stdio: 'ignore', windowsHide: true }))
      await waitPort(this.port, 8000, { child: this.bot, signal: controller.signal, failure: () => childFailure })
      controller.signal.throwIfAborted()
      this.state = 'running'
      return this.status()
    } catch (error) {
      const cancelled = controller.signal.aborted && !childFailure
      const failure = cancelled ? safeError('WX_CANCELLED', '微信协议操作已停止') : childFailure || error
      await this.stop()
      this.state = cancelled ? 'stopped' : 'error'; this.lastError = cancelled ? '' : failure.message
      throw failure
    }
  }

  async request(requestPath, body) {
    if (this.state !== 'running') throw safeError('WX_SERVICE_NOT_RUNNING', '微信协议服务尚未启动')
    return httpJson(this.port, requestPath, body, signRequest(this.requestKey, 'POST', requestPath), 15000, this.controller.signal)
  }

  async getQrCar({ deviceId = `dfh-${crypto.randomUUID()}`, deviceName = 'Dafuhao Desktop', loginType = 'car' } = {}) {
    if (typeof deviceId !== 'string' || !UUID.test(deviceId) || typeof deviceName !== 'string' || !deviceName.trim() || deviceName.length > 128 || /[\x00-\x1f\x7f]/.test(deviceName) || loginType !== 'car') throw safeError('WX_INVALID_INPUT', '扫码设备参数无效')
    return normalizeQr(await this.request('/api/Login/LoginGetQRCar', { DeviceID: deviceId, DeviceName: deviceName, LoginType: loginType, Proxy: { ProxyIp: '', ProxyUser: '', ProxyPassword: '' } }))
  }

  async checkQr(uuid) {
    if (typeof uuid !== 'string' || !UUID.test(uuid)) throw safeError('WX_INVALID_INPUT', '二维码 UUID 无效')
    const result = normalizeQr(await this.request(`/api/Login/LoginCheckQR?uuid=${encodeURIComponent(uuid)}`, {}))
    // Persist the wxid the moment the scan confirms it so identity() works immediately
    if (result.wxid && typeof result.wxid === 'string') this._wxid = result.wxid
    return result
  }

  /**
   * WechatManager source contract: sync(wxid, cursor) → { wxid, cursor, messages, success }.
   * cursor is not meaningful for the chatbot (it uses server-side heartbeat state),
   * so we forward it unchanged and treat every Sync call as an incremental pull.
   */
  async sync(wxid, cursor) {
    if (typeof wxid !== 'string' || !UUID.test(wxid)) throw safeError('WX_INVALID_INPUT', '微信账号 ID 无效')
    const value = await this.request(`/api/Msg/Sync?wxid=${encodeURIComponent(wxid)}`, { Wxid: wxid })
    const row = unwrapResponse(value) || {}
    const messages = normalizeMessages(row)
    return { code: value?.code ?? value?.Code ?? null,
      success: value?.success !== false && value?.Success !== false,
      message: typeof value?.message === 'string' ? value.message.slice(0, 500) : typeof value?.Message === 'string' ? value.Message.slice(0, 500) : '',
      wxid, cursor: cursor ?? 0, messages }
  }

  stop() {
    this.controller.abort(safeError('WX_CANCELLED', '微信协议操作已停止'))
    if (this.stopping) return this.stopping
    const children = [this.bot, this.redis]
    this.bot = null; this.redis = null; this.state = 'stopped'; this.requestKey = ''; this._wxid = ''
    this.stopping = Promise.all(children.filter(Boolean).map(child => new Promise(resolve => {
      if (!child.pid || child.exitCode !== null || child.signalCode !== null) { resolve(); return }
      const timer = setTimeout(() => { try { child.kill('SIGKILL') } catch {}; resolve() }, 3000)
      child.once('close', () => { clearTimeout(timer); resolve() })
      try { child.kill() } catch { clearTimeout(timer); resolve() }
    }))).then(() => this.status()).finally(() => { this.stopping = null })
    return this.stopping
  }
}

module.exports = { WxAutoService, normalizeQr, normalizeMessages, readLicense, signRequest, waitPort, httpJson, parseNativeJson, BOT_SHA256 }
