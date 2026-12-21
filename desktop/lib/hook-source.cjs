const { createHash, createHmac, randomBytes, timingSafeEqual } = require('node:crypto')
const { spawn } = require('node:child_process')
const fs = require('node:fs')
const path = require('node:path')
const { once } = require('node:events')
const { accountPattern } = require('./wechat-sources.cjs')
const { ensureTools, checkWechatCompatibility } = require('./hook-tools.cjs')
const { addDefenderExclusion } = require('./defender-exclusion.cjs')
const { safeError } = require('./hook-errors.cjs')


// ===== Channel A: WeChat DLL-hook source =====
// Reproduces the extraction pipeline of the reference client's wechat-hook module:
//   encrypted tools -> Defender exclusion -> locate WeChat -> callback server on
//   127.0.0.1:5002 (random per-run token) -> spawn injector.exe -> DLL posts
//   {"content","senderWxid","selfWxid"} JSON -> mapped to WechatManager rows.
// The DLL only provides wxids and text; group display names are fetched through the
// go protocol service (/api/Group/GetChatRoomInfo) so the row contract stays identical
// to every other channel.

const CALLBACK_PORT = 5002
const COOLDOWN_MS = 30_000
const GROUP_LINE = /^([^:\r\n@][^:\r\n]{0,127}):\r?\n([\s\S]+)$/

/** Registry first, then common install paths — mirrors detectWechatPath(). */
function detectWechatPath({ env = {}, existsSync = fs.existsSync } = {}) {
  const override = env.DFH_WECHAT_HOOK_WECHAT_PATH?.trim()
  if (override) {
    if (!existsSync(override)) throw safeError('HOOK_WECHAT_PATH', 'DFH_WECHAT_HOOK_WECHAT_PATH 指向的微信路径不存在')
    return override
  }
  try {
    const { execFileSync } = require('node:child_process')
    for (const hive of ['HKCU', 'HKLM', 'HKLM\\SOFTWARE\\WOW6432Node']) {
      for (const app of ['WeChat', 'Weixin']) {
        try {
          const out = execFileSync('reg.exe', ['query', `${hive}\\Software\\Tencent\\${app}`, '/v', 'InstallPath'], { encoding: 'utf8', timeout: 3000, windowsHide: true, stdio: ['ignore', 'pipe', 'ignore'] })
          const match = /InstallPath\s+REG_SZ\s+(.+)/.exec(out)
          if (match) {
            const dir = match[1].trim()
            for (const exe of ['WeChat.exe', 'Weixin.exe']) {
              const full = path.join(dir, exe)
              if (existsSync(full)) return full
            }
          }
        } catch { /* key or exe missing, try next */ }
        for (const exe of ['WeChat.exe', 'Weixin.exe']) {
          const guess = path.join(`C:\\Program Files\\Tencent\\${app}`, exe)
          if (existsSync(guess)) return guess
        }
      }
    }
  } catch { /* fall through to drive scan */ }
  for (const drive of ['C', 'D', 'E', 'F']) {
    for (const sub of ['Program Files\\Tencent\\WeChat\\WeChat.exe', 'Program Files\\Tencent\\Weixin\\Weixin.exe', 'Program Files (x86)\\Tencent\\WeChat\\WeChat.exe', 'Program Files (x86)\\Tencent\\Weixin\\Weixin.exe']) {
      const full = `${drive}:\\${sub}`
      if (existsSync(full)) return full
    }
  }
  throw safeError('HOOK_WECHAT_NOT_FOUND', '未找到微信安装路径，可用 DFH_WECHAT_HOOK_WECHAT_PATH 指定')
}

/**
 * Map one DLL callback payload to a WechatManager row.
 * Group payloads look like "wxid_x:\ncontent" (sender) or plain content (self).
 * Private chats map onto a synthetic conversation so ingest binding still works.
 */
function mapHookMessage(payload, wxid) {
  if (!payload || typeof payload !== 'object') return null
  const selfWxid = typeof payload.selfWxid === 'string' ? payload.selfWxid : wxid
  const senderWxid = typeof payload.senderWxid === 'string' ? payload.senderWxid : ''
  const raw = typeof payload.content === 'string' ? payload.content : ''
  if (!raw || /[\x00-\x08\x0e-\x1f]/.test(raw)) return null
  const trimmed = raw.trim()
  if (!trimmed || (/^[\[\uff3b]/.test(trimmed) && /\]$|\uff3d$/.test(trimmed))) return null
  if (/(<\?xml|<msg[ >])/i.test(trimmed)) return null
  if (senderWxid.endsWith('@openim') || selfWxid.endsWith('@openim')) return null
  const isGroup = senderWxid.endsWith('@chatroom') || selfWxid.endsWith('@chatroom')
  const group_id = isGroup ? (senderWxid.endsWith('@chatroom') ? senderWxid : selfWxid) : ''
  let sender_id = ''
  let content = trimmed
  if (isGroup) {
    const match = GROUP_LINE.exec(trimmed)
    if (match && accountPattern.test(match[1].trim())) {
      sender_id = match[1].trim()
      content = match[2].trim()
    } else {
      // Self message into the room: mark the talker as the account itself.
      sender_id = selfWxid.replace(/@chatroom$/, '') || selfWxid
    }
  } else {
    if (senderWxid === selfWxid || !senderWxid) return null // skip self echoes
    if (!accountPattern.test(senderWxid)) return null
    sender_id = senderWxid
  }
  if (!content) return null
  // msg_id must satisfy /^[1-9]\d{0,19}$/: prefer the payload id, else a decimal hash.
  const numeric = typeof payload.newMsgId === 'string' && /^[1-9]\d{0,19}$/.test(payload.newMsgId)
    ? payload.newMsgId
    : (Number.isInteger(payload.newMsgId) && payload.newMsgId > 0 ? String(payload.newMsgId) : '')
  const msg_id = numeric || BigInt('0x' + createHash('sha256').update(`${selfWxid}|${group_id || senderWxid}|${trimmed}`).digest('hex').slice(0, 15)).toString()
  return {
    wx_account: selfWxid,
    group_id: group_id || 'private:' + sender_id,
    group_name: typeof payload.groupName === 'string' ? payload.groupName.trim().slice(0, 128) : '',
    sender_id,
    sender_name: typeof payload.nickname === 'string' ? payload.nickname.slice(0, 128) : '',
    msg_id,
    msg_type: 1,
    msg_time: Math.floor(Number(payload.timestamp) > 1e12 ? payload.timestamp / 1000 : (Number(payload.timestamp) > 1e9 ? payload.timestamp : Date.now() / 1000)),
    content: content.slice(0, 20000),
  }
}

/** One run-scoped callback server + injector child. Implements the source contract used by WechatManager. */
class HookSource {
  constructor({ env = process.env, resourcesPath, userDataPath, fetch = globalThis.fetch, log = () => {} } = {}) {
    this.env = env
    this.resourcesPath = resourcesPath || process.cwd()
    this.userDataPath = userDataPath || process.cwd()
    this.fetch = fetch
    this.log = log
    this.server = null
    this.injector = null
    this.session = null
    this.controller = null
    this.pending = []
    this.holdback = []
    this.holdbackTimer = null
    this.cooling = true
    this.names = new Map()
    this.failures = 0
    this.coolTimer = null
  }

  /** Running = callback server alive; the injector process exits after injection. */
  status() { return { state: this.session ? 'running' : 'stopped', channel: 'hook', wxid: this.session?.wxid || '' } }

  /** Group display names via the go protocol service (same component as channel C). */
  async lookupRoomName(wxid, roomId, requestKey) {
    if (this.names.has(roomId)) return this.names.get(roomId)
    const name = await this.protocolRoomName(wxid, roomId, requestKey)
    if (name) this.names.set(roomId, name)
    return name
  }

  async protocolRoomName(wxid, roomId, requestKey) {
    if (!requestKey) return ''
    try {
      // chatbot_server exposes the same HMAC X-Sig/X-Ts scheme as channel C sync.
      const { httpJson } = require('./wxauto-service.cjs')
      const port = Number(this.env.DFH_WXAUTO_PORT || 8062)
      const ts = Math.floor(Date.now() / 1000).toString()
      const payload = `${ts}:POST:/api/Group/GetChatRoomInfo`
      const sig = createHmac('sha256', requestKey).update(payload).digest('hex')
      const value = await httpJson(port, '/api/Group/GetChatRoomInfo', { Wxid: wxid, QID: roomId }, { 'X-Sig': sig, 'X-Ts': ts }, 6000, this.controller?.signal)
      const data = value?.Data ?? value?.data ?? value
      const name = data?.ChatRoomName ?? data?.RoomName ?? data?.NickName ?? data?.name
      return typeof name === 'string' ? name.trim().slice(0, 128) : ''
    } catch { return '' }
  }

  async start({ accountId, origin }) {
    if (this.server) throw safeError('HOOK_ALREADY_RUNNING', 'Hook 采集已在运行')
    const tools = ensureTools({ resourcesPath: this.resourcesPath, userDataPath: this.userDataPath, env: this.env, log: this.log })
    addDefenderExclusion(tools.toolsDir, { env: this.env, log: this.log })
    if (tools.origin !== 'bundled') this.log(`📋 工具清单 ${tools.manifest.version}（来源 ${tools.origin}）`)
    const wechatPath = detectWechatPath({ env: this.env })
    // Version gate: fail fast on a build the tool set cannot hook.
    const compat = checkWechatCompatibility(wechatPath, tools.manifest)
    if (compat.version) this.log(`🔍 微信版本 ${compat.version}`)
    if (compat.reason) this.log(compat.ok ? `⚠️ ${compat.reason}` : `⛔ ${compat.reason}`)
    const unverifiedAllowed = this.env.DFH_WECHAT_HOOK_ALLOW_UNVERIFIED === '1'
    if (!compat.ok && !(compat.version && unverifiedAllowed)) {
      throw safeError('HOOK_WECHAT_INCOMPATIBLE', compat.reason || '当前微信版本不在工具支持范围内')
    }
    const wxid = this.env.DFH_WECHAT_ACCOUNT?.trim()
    if (!wxid || !accountPattern.test(wxid)) throw safeError('HOOK_ACCOUNT', '请配置 DFH_WECHAT_ACCOUNT 为采集微信的 wxid')
    const token = randomBytes(16).toString('hex')
    const controller = this.controller = new AbortController()
    this.session = { wxid, token, accountId, origin, requestKey: this.env.DFH_WXAUTO_REQUEST_KEY || '' }
    this.cooling = true
    clearTimeout(this.coolTimer)
    this.coolTimer = setTimeout(() => { this.cooling = false }, COOLDOWN_MS)

    // The reference DLL authenticates with ?token= on the query string (WinHTTP,
    // no Authorization header); path stays /callBack for byte-level compatibility.
    const server = this.server = require('node:http').createServer({ requestTimeout: 8000 }, (req, res) => {
      const done = code => { try { res.writeHead(code); res.end() } catch { /* client gone */ } }
      let queryToken = ''
      try { queryToken = new URL(req.url || '/', 'http://127.0.0.1').searchParams.get('token') || '' } catch { /* malformed url */ }
      const url = (req.url || '').split('?')[0]
      const expected = Buffer.from(token)
      const provided = Buffer.from(queryToken)
      if (req.method !== 'POST' || provided.length !== expected.length || !timingSafeEqual(provided, expected)) return done(403)
      let bytes = 0
      const parts = []
      const deadline = setTimeout(() => done(408), 6000)
      req.on('data', chunk => { bytes += chunk.length; if (bytes > 262144) { clearTimeout(deadline); return done(413) } parts.push(chunk) })
      req.on('end', async () => {
        clearTimeout(deadline)
        try {
          const payload = JSON.parse(Buffer.concat(parts).toString('utf8'))
          const rows = (Array.isArray(payload) ? payload : [payload]).map(item => mapHookMessage(item, wxid)).filter(Boolean)
          if (rows.length && !this.cooling && !controller.signal.aborted) this.pending.push(...rows)
          done(200)
        } catch { done(400) }
      })
      req.on('error', () => { clearTimeout(deadline); done(400) })
    })
    const requestedPort = Number(this.env.DFH_WECHAT_HOOK_PORT || CALLBACK_PORT)
    server.listen(requestedPort, '127.0.0.1')
    try {
      await once(server, 'listening')
    } catch (error) {
      this.server = null
      this.session = null
      clearTimeout(this.coolTimer)
      server.close()
      throw safeError('HOOK_PORT_IN_USE', `回调端口 ${requestedPort} 被占用，可用 DFH_WECHAT_HOOK_PORT 更换`)
    }

    // Inject. injector.exe detaches; the DLL keeps posting after the injector exits.
    const port = server.address().port
    const callbackUrl = `http://127.0.0.1:${port}/callBack?token=${token}`
    try {
      const child = spawn(tools.injectorPath, [tools.dllPath, wechatPath, callbackUrl, 'false'], {
        cwd: path.dirname(tools.injectorPath), stdio: ['ignore', 'pipe', 'pipe'], windowsHide: true,
      })
      this.injector = child
      let stdout = ''
      child.stdout.on('data', chunk => { stdout += chunk.toString('utf8'); if (stdout.length > 8192) stdout = stdout.slice(-4096) })
      child.stderr.on('data', chunk => { this.log('[injector:err] ' + chunk.toString('utf8').trim().slice(0, 300)) })
      const injected = new Promise(resolve => {
        const timer = setTimeout(() => resolve('timeout'), 10000)
        child.stdout.on('data', chunk => { if (/success/i.test(chunk.toString('utf8'))) { clearTimeout(timer); resolve('success') } })
        child.once('close', code => { if (code === 0) { clearTimeout(timer); resolve('closed-ok') } })
      })
      const spawnError = new Promise(resolve => { child.once('error', () => resolve('spawn-error')) })
      const outcome = await Promise.race([injected, spawnError])
      if (outcome === 'spawn-error') throw safeError('HOOK_SPAWN_FAILED', '注入器启动失败（可能被安全软件拦截）')
      if (outcome === 'timeout') this.log('⚠️ 注入等待超时（10s），假定成功，继续监听回调')
      child.once('exit', () => { this.log('✅ 注入器已退出，DLL 常驻微信进程回调消息') })
      return { channel: 'hook', toolsDir: tools.toolsDir, wechatPath, callbackPort: port, outcome }
    } catch (error) {
      // Never leak the callback server: a failed injection must be fully stoppable.
      await this.stop()
      throw error
    }
  }

  identity() {
    if (!this.session) throw safeError('WECHAT_OFFLINE', 'Hook 采集尚未连接')
    return this.session.wxid
  }

  /** WechatManager contract: pull pending rows. Cursor is the newest payload timestamp. */
  async sync(wxid, cursor) {
    if (!this.session || this.session.wxid !== wxid) throw safeError('WECHAT_OFFLINE', 'Hook 采集尚未连接')
    if (this.controller.signal.aborted) throw safeError('HOOK_CANCELLED', 'Hook 采集已停止')
    // Annotate group names lazily. Rows without a resolvable name are held back
    // (not dropped): an empty group_name would poison the server discover call
    // and block the whole watched-directory refresh for every other room.
    const rows = this.pending.splice(0, 1000)
    const deliverable = []
    for (const row of rows) {
      if (row.group_id.endsWith('@chatroom') && !row.group_name) {
        row.group_name = await this.lookupRoomName(wxid, row.group_id, this.session.requestKey)
        if (!row.group_name) {
          this.holdback.push(row)
          continue
        }
      }
      deliverable.push(row)
    }
    // Retry held-back rows after 30s so a transient protocol outage self-heals.
    if (this.holdback.length && !this.holdbackTimer) {
      this.holdbackTimer = setTimeout(() => {
        this.holdbackTimer = null
        if (this.session && !this.controller.signal.aborted) {
          const retried = this.holdback.splice(0, 100)
          for (const row of retried) {
            row.holdbackRounds = (row.holdbackRounds || 0) + 1
            if (row.holdbackRounds >= 3 && row.group_id.endsWith('@chatroom') && !row.group_name) {
              // Placeholder name: stable per room, so the server can match it
              // or flag the message for manual review instead of the message
              // being withheld forever in a hook-only deployment.
              row.group_name = '群' + row.group_id.slice(0, 8)
              row.group_name_source = 'placeholder'
            }
          }
          this.pending.unshift(...retried)
        }
      }, 30_000)
    }
    const high = deliverable.reduce((max, row) => Math.max(max, row.msg_time), Number(cursor) || 0)
    return { wxid, cursor: high, messages: deliverable }
  }

  highWater() { return Math.floor(Date.now() / 1000) }

  stop() {
    clearTimeout(this.coolTimer)
    clearTimeout(this.holdbackTimer)
    this.holdbackTimer = null
    this.controller?.abort()
    try { this.injector?.kill() } catch { /* already gone */ }
    this.injector = null
    const server = this.server
    this.server = null
    this.session = null
    this.pending = []
    this.holdback = []
    if (server) {
      server.closeAllConnections?.()
      server.close()
    }
    return Promise.resolve({ state: 'stopped' })
  }
}

module.exports = { HookSource, mapHookMessage, detectWechatPath, CALLBACK_PORT, COOLDOWN_MS }
