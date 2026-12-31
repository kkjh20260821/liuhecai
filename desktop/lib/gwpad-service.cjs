const { parseNativeJson, normalizeMessages } = require('./wxauto-service.cjs')
const { normalizeServerUrl } = require('./settings.cjs')

const API = 'https://api.wechatpadpro.com/v1'
const SOCKET = 'wss://api.wechatpadpro.com/ws/sync'
const ID = /^[A-Za-z0-9_.:@+-]{1,256}$/
const MAX_BYTES = 4 * 1024 * 1024
const pendingStates = new Set(['waiting_scan', 'scanned', 'waiting_confirm', 'awaiting_confirm', 'preparing_pad_session'])
const endedStates = new Set(['expired', 'failed', 'cancelled', 'canceled', 'rejected', 'denied'])
const verificationStates = new Set(['awaiting_face', 'awaiting_slider', 'awaiting_verification', 'awaiting_open'])

function providerError(message) { return new Error(`GWPad：${message}`) }

async function responseJson(response) {
  if (!response.body) throw providerError('服务返回空响应')
  const reader = response.body.getReader()
  const chunks = []
  let size = 0
  try {
    while (true) {
      const { value, done } = await reader.read()
      if (done) return parseNativeJson(Buffer.concat(chunks, size).toString('utf8'))
      size += value.byteLength
      if (size > MAX_BYTES) throw providerError('服务响应过大')
      chunks.push(Buffer.from(value))
    }
  } finally { void reader.cancel().catch(() => {}); reader.releaseLock() }
}

function qrImage(value) {
  if (typeof value !== 'string' || value.length > 2 * 1024 * 1024) return ''
  const match = /^(?:data:image\/(png|jpe?g|webp);base64,)?([a-z0-9+/]+={0,2})$/i.exec(value)
  if (!match) return ''
  const bytes = Buffer.from(match[2], 'base64')
  let mime = ''
  if (bytes.subarray(0, 8).equals(Buffer.from('89504e470d0a1a0a', 'hex'))) mime = 'png'
  if (bytes.subarray(0, 3).equals(Buffer.from('ffd8ff', 'hex'))) mime = 'jpeg'
  if (bytes.toString('ascii', 0, 4) === 'RIFF' && bytes.toString('ascii', 8, 12) === 'WEBP') mime = 'webp'
  return mime ? `data:image/${mime};base64,${match[2]}` : ''
}

function socketMessages(event) {
  const payload = event.data
  const rows = payload?.messages ?? payload?.AddMsgs ?? payload?.Data?.AddMsgs ?? payload?.Data?.Data?.AddMsgs
  if (!Array.isArray(rows)) return []
  return normalizeMessages(rows.filter(row => row && typeof row === 'object').map(row => ({
    NewMsgId: row.new_msg_id ?? row.message_id ?? row.msg_id ?? row.id ?? row.NewMsgId ?? row.MsgId,
    FromUserName: row.sender_id ?? row.from ?? row.FromUserName,
    ToUserName: row.recipient_id ?? row.to ?? row.ToUserName,
    RoomId: row.group_id ?? row.room_id ?? row.roomId ?? row.chatroom_id ?? row.ChatRoomId,
    SenderWxid: row.sender_id ?? row.sender ?? row.SenderWxid,
    RoomName: row.group_name ?? row.room_name ?? row.roomName ?? row.GroupName,
    SenderName: row.sender_name ?? row.senderName ?? row.SenderName,
    Content: row.content ?? row.Content ?? row.push_content ?? row.PushContent,
    CreateTime: row.create_time ?? row.timestamp ?? row.CreateTime,
    MsgType: row.type ?? row.MsgType,
    MsgSeq: row.msg_seq ?? row.MsgSeq,
  })))
}

class GwpadService {
  constructor({ env = process.env, fetch = globalThis.fetch, createSocket = url => new WebSocket(url) } = {}) {
    this.token = env.DFH_GWPAD_ACCESS_TOKEN?.trim()
    this.accountId = env.DFH_GWPAD_ACCOUNT_ID?.trim()
    try { this.origin = normalizeServerUrl(env.DFH_GWPAD_BUSINESS_ORIGIN) } catch { this.origin = '' }
    this.fetch = fetch
    this.createSocket = createSocket
    this.connection = null
  }

  status() { return { state: this.connection ? 'running' : 'stopped', provider: 'gwpad', channel: 'ipad' } }

  async start({ accountId, origin }) {
    if (!/^[\x21-\x7e]{1,4096}$/.test(this.token || '')) throw providerError('尚未配置有效的节点 Access Token')
    if (!this.accountId || !this.origin) throw providerError('请配置项目账号 ID 和业务服务器地址')
    if (accountId !== this.accountId || origin !== this.origin) throw providerError('当前项目账号或服务器与节点配置不匹配')
    this.stop()
    this.connection = { controller: new AbortController(), uuid: '', deadline: 0, confirmed: false, wxid: '',
      socket: null, opening: null, qrRequest: null, messages: [], autoSync: false, retryAt: 0, nextStatusAt: 0 }
    return this.status()
  }

  active() {
    if (!this.connection) throw providerError('请先启动扫码连接')
    return this.connection
  }

  async request(connection, route, body, method = 'POST') {
    const signal = AbortSignal.any([connection.controller.signal, AbortSignal.timeout(12000)])
    let response, envelope
    try {
      response = await this.fetch(API + route, {
        method, redirect: 'error', signal, headers: { 'X-Cloud-Access-Token': this.token, Accept: 'application/json',
          ...(body === undefined ? {} : { 'Content-Type': 'application/json' }) },
        ...(body === undefined ? {} : { body: JSON.stringify(body) }),
      })
      if (response.ok) envelope = await responseJson(response)
      else void response.body?.cancel().catch(() => {})
      signal.throwIfAborted()
    } catch {
      throw providerError(connection.controller.signal.aborted ? '连接已停止' : '请求失败或响应无效，请检查服务网络')
    }
    if (response.status === 401 || response.status === 403) throw providerError('节点 Token 无效或未开通当前接口')
    if (response.status === 429) throw providerError('接口请求过于频繁，请稍后重新连接')
    if (!response.ok) throw providerError(`接口返回 HTTP ${response.status}`)
    if (!envelope || typeof envelope !== 'object' || Array.isArray(envelope)) throw providerError('服务响应格式无效')
    return envelope
  }

  async getQr() {
    const connection = this.active()
    if (connection.uuid) throw providerError('已有扫码请求，请停止后重新扫码')
    if (!connection.qrRequest) {
      connection.qrRequest = this.request(connection, '/Login/GetQR', { DeviceName: 'Dafuhao Desktop' }).then(result => {
        const { Uuid: uuid, QrBase64, ExpiredTime } = result.Data || {}
        if (result.Success !== true || typeof uuid !== 'string' || !ID.test(uuid)) throw providerError('取码失败，请确认节点权限和网络设置')
        const qrBase64 = qrImage(QrBase64)
        if (!qrBase64) throw providerError('服务未返回有效的二维码图片')
        connection.uuid = uuid
        connection.deadline = Date.now() + 5 * 60 * 1000
        return { success: true, uuid, qrBase64, expiredTime: typeof ExpiredTime === 'string' ? ExpiredTime.slice(0, 80) : '' }
      }).finally(() => { connection.qrRequest = null })
    }
    return connection.qrRequest
  }

  async onlineIdentity(connection) {
    const result = await this.request(connection, '/Login/GetLoginStatus', undefined, 'GET')
    if (result.Success !== true) throw providerError('无法确认微信在线状态')
    const { online, wxid, syncReady } = result.Data || {}
    return online === true && syncReady !== false && typeof wxid === 'string' && ID.test(wxid) ? wxid : ''
  }

  async checkQr(uuid) {
    const connection = this.active()
    if (!connection.uuid || uuid !== connection.uuid) throw providerError('二维码已更换，请重新扫描')
    if (Date.now() >= connection.deadline) throw providerError('扫码已超时，请重新获取二维码')
    if (!connection.confirmed) {
      const result = await this.request(connection, `/Login/CheckQR?uuid=${encodeURIComponent(uuid)}`, {})
      const data = result.Data || {}
      const status = data.status
      if (verificationStates.has(status) || data.requires_face_verification === true || data.requires_slider_verification === true) {
        throw providerError('微信要求额外验证，请在服务商工作台按提示完成')
      }
      if (endedStates.has(status)) throw providerError('二维码已失效或本次登录未完成，请重新扫码')
      if (pendingStates.has(status)) return { success: true, message: status === 'waiting_scan' ? '请用微信扫码' : '请在手机上确认' }
      if (result.Success !== true || status !== 'logged_in') throw providerError('服务未返回可识别的扫码状态')
      connection.confirmed = true
    }
    const wxid = await this.onlineIdentity(connection)
    if (!wxid) return { success: true, message: '已确认，正在等待微信会话就绪' }
    connection.wxid = wxid
    connection.nextStatusAt = Date.now() + 30000
    return { success: true, wxid, message: '微信已连接' }
  }

  async openMessages(connection) {
    const result = await this.request(connection, '/Runtime/WebSocketTicket', {})
    const ticket = result.Data?.ticket
    if (result.Success !== true || typeof ticket !== 'string' || ticket.length > 4096 || !ticket) throw providerError('无法获取实时消息连接票据')
    const url = new URL(SOCKET)
    url.searchParams.set('ticket', ticket)
    connection.controller.signal.throwIfAborted()
    let socket
    try { socket = this.createSocket(url.href) } catch { throw providerError('无法创建实时消息连接') }
    connection.socket = socket
    const socketEvents = new AbortController()
    socket.addEventListener('close', () => {
      socketEvents.abort()
      if (connection.socket === socket) { connection.socket = null; connection.retryAt = Date.now() + 3000 }
    }, { once: true })
    try {
      await new Promise((resolve, reject) => {
        const signal = AbortSignal.any([connection.controller.signal, AbortSignal.timeout(10000)])
        const fail = () => reject(providerError('实时消息连接失败，请重新连接'))
        signal.addEventListener('abort', fail, { once: true })
        socket.addEventListener('error', fail, { once: true, signal })
        socket.addEventListener('close', fail, { once: true, signal })
        socket.addEventListener('message', ({ data }) => {
          if (connection.controller.signal.aborted || connection.socket !== socket || typeof data !== 'string' || data.length > MAX_BYTES) return
          let event
          try { event = parseNativeJson(data)?.Data } catch { return }
          if (event?.type === 'connection_ready') { signal.removeEventListener('abort', fail); resolve(); return }
          if (event?.type !== 'sync_message') return
          const messages = socketMessages(event)
          if (messages.length) {
            // sync() transfers ownership to the manager, which retries failed batches.
            for (const message of messages) connection.messages.push(message)
            if (connection.messages.length >= 20000) {
              connection.failure=providerError('消息积压，已暂停实时连接，断线期间可能缺失消息')
              socket.close()
            }
          }
        }, { signal: socketEvents.signal })
      })
      connection.controller.signal.throwIfAborted()
      if (!connection.autoSync) {
        const started = await this.request(connection, '/Msg/StartAutoSync', {})
        if (started.Success !== true) throw providerError('服务尚未启用消息同步')
        connection.autoSync = true
      }
    } catch (error) {
      socket.close()
      if (connection.socket === socket) connection.socket = null
      throw error
    }
  }

  identity() {
    const connection = this.connection
    if (!connection || !connection.wxid) {
      const err = new Error('微信 ipad 节点未登录或尚未完成身份确认')
      err.code = 'WECHAT_OFFLINE'
      throw err
    }
    return connection.wxid
  }

  async sync(wxid, cursor) {
    const connection = this.active()
    if (!connection.wxid || wxid !== connection.wxid) throw providerError('请先完成当前微信扫码登录')
    if (Date.now() >= connection.nextStatusAt) {
      const onlineWxid = await this.onlineIdentity(connection)
      connection.controller.signal.throwIfAborted()
      if (onlineWxid !== wxid) {
        this.stop()
        throw providerError('微信已离线或节点身份已变化，请重新扫码')
      }
      connection.nextStatusAt = Date.now() + 30000
    }
    if (connection.failure) { const error=connection.failure; connection.failure=null; throw error }
    if (!connection.socket && !connection.messages.length && !connection.opening && Date.now() >= connection.retryAt) {
      connection.opening = this.openMessages(connection).finally(() => { connection.opening = null })
    }
    await connection.opening
    connection.controller.signal.throwIfAborted()
    if (connection.failure) { const error=connection.failure; connection.failure=null; throw error }
    const messages = connection.messages
    connection.messages = []
    return { success: true, wxid, cursor: cursor ?? 0, messages }
  }

  stop() {
    const connection = this.connection
    this.connection = null
    if (connection) {
      connection.controller.abort()
      connection.socket?.close()
      connection.messages = []
    }
    return this.status()
  }
}

module.exports = { GwpadService }
