const { createHash, createHmac, randomBytes, timingSafeEqual } = require('node:crypto')
const { spawn, spawnSync } = require('node:child_process')
const fs = require('node:fs')
const path = require('node:path')
const http = require('node:http')
const { accountPattern } = require('./wechat-sources.cjs')

// ===== Channel B: local WeChat database decrypt bridge source =====
// Spawns the bundled bridge (Python or packaged exe), performs the WXDL1
// challenge/ready handshake, polls /status until monitoring, consumes /stream SSE
// and maps events onto WechatManager rows. Cursor = SSE event sequence.

const HANDSHAKE_TIMEOUT_MS = 20_000
const MONITOR_DEADLINE_MS = 240_000
const STATUS_POLL_MS = 250          // 统一 250ms（原来 400–800ms）
const CACHE_FILE = 'wechat-decrypt-startup-cache.json'  // 持久化 cachedAccountId

function safeError(code, message) { return Object.assign(new Error(message), { code }) }

// Windows "python.exe" may be the Microsoft Store app-execution alias: a stub
// in %LOCALAPPDATA%\Microsoft\WindowsApps that prints a Store product link
// (dp/?productid=9NJ46SX7X90P) and exits 9009 ("command not found") whenever
// real Python is absent. Probing python must reject that stub: a plain
// spawnSync exit status alone is not evidence of an interpreter.
function isStorePythonAliasEvidence({ status, stdout = '', stderr = '' } = {}) {
  const text = `${stdout}\n${stderr}`
  if (status === 9009) return true
  return /productid=/i.test(text) || /Microsoft Store/i.test(text) ||
    /Python was not found/i.test(text) || /可以从 Microsoft Store 安装/i.test(text)
}

function adoptBridgeAccount(selected, status) {
  if (!status || typeof status !== 'object') return selected
  const accountId = typeof status.account_id === 'string' ? status.account_id : ''
  const wxid = typeof status.wxid === 'string' && accountPattern.test(status.wxid) ? status.wxid : ''
  if (!accountId || accountId === selected.id) {
    if (wxid) selected.wxid = selected.label = wxid
    return selected
  }
  selected.id = accountId
  if (wxid) selected.wxid = selected.label = wxid
  return selected
}

function pythonAvailable(python) {
  try {
    const result = spawnSync(python, ['-c', 'import Crypto,ctypes,sys; sys.exit(0)'], { windowsHide: true, timeout: 8000, encoding: 'utf8' })
    // The Microsoft Store alias can report exit 0 for a simple spawnSync probe
    // yet fail (9009) when really spawned with script args, so also screen its
    // Store-link output; without this check Python-less machines fall through
    // to the script fallback and surface the confusing DECRYPT_BRIDGE_EXIT 9009.
    if (isStorePythonAliasEvidence(result)) return false
    return result.status === 0
  } catch {
    return false
  }
}

// Return the first reachable Python command. When the preferred command is the
// default 'python' and it is not in PATH, try 'python3' before giving up.
// A missing pycryptodome is intentionally allowed through so the bridge process
// itself can emit the "pip install pycryptodome" hint on stderr.
// NOTE: this is only called when no bridge_server.exe was found; in a normal
// packaged installation the exe path is taken first and Python is never needed.
function resolveAvailablePython(preferred) {
  const reachable = cmd => {
    try {
      const probe = spawnSync(cmd, ['-c', 'import sys; sys.exit(0)'], { windowsHide: true, timeout: 3000, encoding: 'utf8' })
      return !isStorePythonAliasEvidence(probe) && probe.status === 0
    }
    catch { return false }
  }
  if (preferred !== 'python' || reachable('python')) return preferred
  if (reachable('python3')) return 'python3'
  throw safeError('DECRYPT_BRIDGE_MISSING',
    '解密桥组件（bridge_server.exe）未随安装包一并发现，且本机也未安装 Python 3。请重新安装最新客户端，或手动安装 Python 3 并运行 pip install pycryptodome 后重试')
}

function copyRuntimeFile(src, dest) {
  fs.mkdirSync(path.dirname(dest), { recursive: true })
  const data = fs.readFileSync(src)
  if (!fs.existsSync(dest) || !fs.readFileSync(dest).equals(data)) fs.writeFileSync(dest, data)
  return dest
}

// 持久化 cachedAccountId：进程重启后仍可走 cacheOnly 快路径
function loadStartupCache(userDataPath) {
  try {
    const raw = fs.readFileSync(path.join(userDataPath, CACHE_FILE), 'utf8')
    const obj = JSON.parse(raw)
    return typeof obj?.accountId === 'string' ? obj.accountId : ''
  } catch { return '' }
}
function saveStartupCache(userDataPath, accountId) {
  try {
    fs.writeFileSync(path.join(userDataPath, CACHE_FILE), JSON.stringify({ accountId }), 'utf8')
  } catch { /* 写失败不影响主流程 */ }
}
function clearStartupCache(userDataPath) {
  try { fs.unlinkSync(path.join(userDataPath, CACHE_FILE)) } catch { /* 不存在忽略 */ }
}

function resolveScript(env, resourceRoots, resourcesPath) {
  const override = env.DFH_WECHAT_DECRYPT_SCRIPT?.trim()
  if (override) return override
  const found = resourceRoots.map(root => path.join(root, 'wechat-decrypt-bridge', 'bridge_server.py')).find(file => fs.existsSync(file))
  return found || path.join(resourcesPath, 'wechat-decrypt-bridge', 'bridge_server.py')
}

function resolvePackagedExe({ env, resourcesPath, userDataPath, resourceRoots }) {
  const packaged = resourceRoots.map(root => ({
    packagedExe: path.join(root, 'wechat-decrypt', 'bridge_server.exe'),
    manifest: path.join(root, 'wechat-decrypt', 'bridge-manifest.json'),
  })).find(row => fs.existsSync(row.packagedExe) && fs.existsSync(row.manifest))
  if (!packaged) {
    // Reuse a previously hash-verified runtime copy in userData: reinstalls or
    // upgrades that lose the resources layout keep working from this copy.
    const legacyRuntime = path.join(userDataPath, 'wechat-decrypt-runtime', 'bridge_server.exe')
    if (fs.existsSync(legacyRuntime)) return legacyRuntime
    return null
  }
  const expected = JSON.parse(fs.readFileSync(packaged.manifest, 'utf8'))?.sha256?.['bridge_server.exe']
  if (!expected) throw safeError('DECRYPT_BRIDGE_INTEGRITY', '解密桥完整性清单缺少 bridge_server.exe 校验值')
  const packagedHash = createHash('sha256').update(fs.readFileSync(packaged.packagedExe)).digest('hex')
  if (packagedHash.toLowerCase() !== expected.toLowerCase()) {
    throw safeError('DECRYPT_BRIDGE_INTEGRITY', '发行包中的解密桥完整性校验失败，请重新安装客户端')
  }
  const runtimeExe = path.join(userDataPath, 'wechat-decrypt-runtime', 'bridge_server.exe')
  // 跳过重复复制：runtime copy 已存在且哈希匹配时直接复用，省掉一次整文件读写
  let runtimeHash = ''
  try { runtimeHash = createHash('sha256').update(fs.readFileSync(runtimeExe)).digest('hex') } catch { /* 不存在，继续复制 */ }
  if (runtimeHash.toLowerCase() !== expected.toLowerCase()) {
    copyRuntimeFile(packaged.packagedExe, runtimeExe)
    const afterHash = createHash('sha256').update(fs.readFileSync(runtimeExe)).digest('hex')
    if (afterHash.toLowerCase() !== expected.toLowerCase()) {
      throw safeError('DECRYPT_BRIDGE_INTEGRITY', '桥组件完整性校验失败，请重新获取 bridge_server.exe')
    }
  }
  return runtimeExe
}

function bridgeCommand({ env, resourcesPath, userDataPath, log = () => {} }) {
  const exe = env.DFH_WECHAT_DECRYPT_EXE?.trim()
  if (exe) {
    if (!fs.existsSync(exe)) throw safeError('DECRYPT_BRIDGE_MISSING', 'DFH_WECHAT_DECRYPT_EXE 指向的桥组件不存在')
    return { cmd: exe, args: ['--port', '0'], cmdType: 'exe' }
  }
  // Search roots cover both layouts: extraResources places bridge files at
  // {resourcesPath}/wechat-decrypt*; older builds shipped them inside app.asar
  // under resources/, where Electron's patched fs still resolves them so
  // copyRuntimeFile can extract them to userData before spawning.
  const asarRoot = path.join(resourcesPath, 'app.asar')
  const resourceRoots = [
    resourcesPath,
    path.join(resourcesPath, 'resources'),
    path.join(resourcesPath, 'app.asar', 'resources'),
    asarRoot,
  ]
  const pythonOverride = env.DFH_WECHAT_DECRYPT_PYTHON?.trim()
  const scriptForced = Boolean(env.DFH_WECHAT_DECRYPT_SCRIPT?.trim() || pythonOverride)

  // Validate the override path before using it; a stale env var pointing to a
  // removed Python installation should fall through to the packaged exe rather
  // than immediately reporting ENOENT to the user.
  let python = 'python'
  if (pythonOverride) {
    if (fs.existsSync(pythonOverride)) {
      python = pythonOverride
    } else {
      // Override path is gone or was never valid.
      // When a script is also forced, let the spawn proceed with the given
      // path so the child's ENOENT surfaces as DECRYPT_SPAWN_FAILED (which is
      // the right caller-visible error for a user-supplied path that doesn't
      // exist); otherwise silently fall through to auto-detect below.
      if (env.DFH_WECHAT_DECRYPT_SCRIPT?.trim()) {
        python = pythonOverride  // let spawn fail with ENOENT → DECRYPT_SPAWN_FAILED
      }
      // No script forced: ignore the stale override and fall through to auto-detect.
    }
  }

  const script = resolveScript(env, resourceRoots, resourcesPath)
  // Developer escape hatch only: DFH_WECHAT_DECRYPT_SCRIPT / DFH_WECHAT_DECRYPT_PYTHON
  // forces the Python script path regardless of packaged exe presence.
  if (scriptForced && python !== 'python') {
    if (!fs.existsSync(script)) throw safeError('DECRYPT_BRIDGE_MISSING', `未找到解密桥组件（${script}）`)
    return { cmd: python, args: [script, '--port', '0'], scriptDir: path.dirname(script), cmdType: 'python' }
  }
  // Normal path first: the packaged exe. Target machines have no Python, so
  // auto-preferring a local interpreter only works on dev boxes and produces
  // different behavior per machine. Python stays a last-resort fallback below.
  try {
    const runtimeExe = resolvePackagedExe({ env, resourcesPath, userDataPath, resourceRoots })
    if (runtimeExe) return { cmd: runtimeExe, args: ['--port', '0'], cmdType: 'exe' }
  } catch (error) {
    if (error.code === 'DECRYPT_BRIDGE_INTEGRITY') throw error
    // Other unexpected errors (JSON parse, permissions, etc.) are logged and
    // we fall through to the direct-exe and Python fallbacks.
    log(`[bridge] resolvePackagedExe 意外错误（已跳过）: ${error.message}`)
  }
  const exeCandidates = resourceRoots.map(root => path.join(root, 'wechat-decrypt', 'bridge_server.exe'))
  log(`[bridge] 资源根目录: ${resourcesPath}; exe 候选: ${exeCandidates.join(' | ')}`)
  const exeFound = exeCandidates.find(file => fs.existsSync(file))
  if (exeFound) {
    log(`[bridge] 在 ${exeFound} 找到 exe`)
    // The exe exists but has no readable manifest next to it; run it directly
    // from userData after copying so Defender sees a stable path.
    const runtimeExe = copyRuntimeFile(exeFound, path.join(userDataPath, 'wechat-decrypt-runtime', 'bridge_server.exe'))
    return { cmd: runtimeExe, args: ['--port', '0'], cmdType: 'exe' }
  }
  log(`[bridge] 在所有候选路径都没找到 exe`)
  // Last resort for dev machines: local Python + bundled script. Production
  // installs always bundle the exe and never reach this branch.
  if (fs.existsSync(script)) {
    const availPython = python === 'python' && !pythonAvailable('python') && pythonAvailable('python3') ? 'python3' : python
    if (pythonAvailable(availPython)) {
      const runtimeScript = copyRuntimeFile(script, path.join(userDataPath, 'wechat-decrypt-runtime', 'bridge_server.py'))
      return { cmd: availPython, args: [runtimeScript, '--port', '0'], scriptDir: path.dirname(runtimeScript), cmdType: 'python' }
    }
  }
  throw safeError('DECRYPT_BRIDGE_MISSING',
    `未找到解密桥组件。已搜索：${exeCandidates.join('；')}${script ? `；脚本：${script}` : ''}。请重新安装客户端（发行包缺少 bridge_server.exe）`)
}

/** Parse one SSE frame block into {id,event,data}. */
function parseSseFrame(block) {
  let id = null, event = '', data = ''
  for (const line of block.split('\n')) {
    if (line.startsWith('id: ')) {
      const value = line.slice(4)
      if (!/^[1-9][0-9]{0,15}$/.test(value)) throw safeError('DECRYPT_STREAM_INVALID', '消息连接序号无效')
      id = Number(value)
    } else if (line.startsWith('event: ')) event = line.slice(7).trim()
    else if (line.startsWith('data: ')) data += line.slice(6)
  }
  if (!data) return null
  let msg
  try { msg = JSON.parse(data) } catch { throw safeError('DECRYPT_STREAM_INVALID', '消息连接响应无效') }
  return { id, event, msg }
}

/** Map a bridge SSE message to a WechatManager row. Returns null for non-text/invalid. */
function mapDecryptMessage(msg, wxid) {
  if (!msg || typeof msg !== 'object') return null
  if (!['文本', '引用'].includes(msg.type) || typeof msg.content !== 'string') return null
  const content = msg.content.trim()
  if (!content || content.length < 2) return null
  if (/(<\?xml|<msg[ >])/i.test(content)) return null
  if (/^\[\w+\]$/.test(content)) return null
  if (/[\x00-\x08\x0e-\x1f]/.test(content)) return null
  if (/^@\S+\s*$/.test(content) && !/\d/.test(content)) return null
  const username = typeof msg.username === 'string' ? msg.username : ''
  if (!username || username.includes('@openim')) return null
  const isGroup = username.endsWith('@chatroom')
  const group_id = isGroup ? username : 'private:' + username
  let sender_id = typeof msg.sender_id === 'string' ? msg.sender_id.trim() : ''
  let body = content
  if (username === wxid) return null
  if (msg.is_self_message === true && !isGroup) return null
  if (isGroup) {
    const match = /^([^:\r\n@][^:\r\n]{0,127}):\r?\n([\s\S]+)$/.exec(content)
    if (match && accountPattern.test(match[1].trim())) { sender_id = match[1].trim(); body = match[2].trim() }
    // Do NOT fall back to username (group_id): that would cause sender_id===group_id
    // and the message would be silently dropped below. Keep whatever sender_id the
    // bridge provided, or leave it empty to fail the accountPattern check explicitly.
  } else {
    sender_id = sender_id || username
  }
  if (!sender_id || !accountPattern.test(sender_id) || sender_id === group_id) return null
  const msg_time = Number.isInteger(msg.timestamp) && msg.timestamp > 1e9 ? msg.timestamp : Math.floor(Date.now() / 1000)
  const numeric = typeof msg.msg_id === 'string' && /^[1-9]\d{0,19}$/.test(msg.msg_id) ? msg.msg_id : ''
  const msg_id = numeric || String(msg_time) + String((msg.local_id ?? 0) % 10000000000).padStart(8, '0')
  return {
    wx_account: wxid,
    group_id,
    group_name: typeof msg.chat_profile === 'string' ? msg.chat_profile.trim().slice(0, 128) : '',
    sender_id,
    sender_name: typeof msg.sender_profile === 'string' ? msg.sender_profile.slice(0, 128) : '',
    msg_id,
    msg_type: 1,
    msg_time,
    content: body.slice(0, 20000),
  }
}

/** Map a recall event to a display row the workbench can act on. */
function mapRecallMessage(msg, wxid) {
  const username = typeof msg.username === 'string' ? msg.username : ''
  if (!username || !accountPattern.test(wxid)) return null
  const isGroup = username.endsWith('@chatroom')
  const group_id = isGroup ? username : 'private:' + username
  const target = typeof msg.target_server_id === 'string' ? msg.target_server_id : ''
  const msg_time = Number.isInteger(msg.timestamp) && msg.timestamp > 1e9 ? msg.timestamp : Math.floor(Date.now() / 1000)
  const numeric = typeof msg.msg_id === 'string' && /^[1-9]\d{0,19}$/.test(msg.msg_id) ? msg.msg_id : ''
  const msg_id = numeric || String(msg_time) + String((msg.local_id ?? 0) % 10000000000).padStart(8, '0')
  return {
    wx_account: wxid,
    group_id,
    group_name: typeof msg.chat_profile === 'string' ? msg.chat_profile.trim().slice(0, 128) : '',
    // normalize() requires a valid sender_id; for group recalls use the account
    // itself — the workbench matches the room by group and reviews the payload.
    sender_id: wxid,
    sender_name: '',
    msg_id,
    msg_type: 10000,
    msg_time,
    // The server joins a recall to the withdrawn message on this id and revokes
    // its orders in the same ingest transaction; an unresolvable target is
    // rejected by the server instead of being silently treated as a notice.
    recallTarget: target,
    content: target ? `[撤回] 目标消息 ${target}` : '[撤回] 检测到消息撤回',
  }
}
class DecryptSource {
  constructor({ env = process.env, resourcesPath, userDataPath, bridgeLogPath, log = () => {} } = {}) {
    this.env = env
    this.resourcesPath = resourcesPath || process.cwd()
    this.userDataPath = userDataPath || process.cwd()
    // bridge 详细日志优先写调用方指定的安装目录路径，缺省回退 userData
    this.bridgeLogPath = bridgeLogPath || path.join(this.userDataPath, 'bridge-debug.log')
    this.log = log
    this.child = null
    this.port = 0
    this.token = ''
    this.wxid = ''
    this.accountId = ''
    // `state` is the runtime status; `status()` is the source contract method.
    this.state = 'idle'
    this.phase = 'idle'
    this.lastError = ''
    this.lastErrorCode = ''
    this.errorDetails = null
    this.pending = []
    this.sseBuffer = ''
    this.sseCursor = 0
    this.sseRequest = null
    this.controller = new AbortController()
    this.reconnecting = false
    this.retryTimer = null
    this.startReject = null
    this.cmdType = 'unknown'
    // 3.0.83: Local binding view state
    this._bindingViewListeners = []
    this._lastBindingView = null
    this._lastSubmitSkipReason = null
    // Track last successfully started accountId so reconnects can use cacheOnly.
    // Persisted to disk so cacheOnly survives process restarts.
    this._cachedAccountId = loadStartupCache(this.userDataPath)
    this._usedCacheOnly = false
    // listAccounts reuse: a bridge process started for account enumeration that
    // was kept alive and can be taken over by the next start() call directly.
    this._listAccountsChild = null
    this._listAccountsPort = 0
    this._listAccountsToken = ''
    this._listAccountsDataDir = ''
    // Auto-reconnect is delegated to the WechatManager layer: this callback is
    // invoked when the bridge dies or the health probe fails, so the manager
    // can restart the source through its own start()/publish() path and keep
    // the renderer view in sync ("reconnecting" → "connecting" → "syncing").
    this.onUnavailable = null
    this._healthCheckTimer = null
    // SSE retry backoff counter
    this._sseRetryCount = 0
  }

  /** Source status contract; mirrors the other channels' {state, channel, wxid}. */
  status() {
    return { state: this.state, channel: 'decrypt', wxid: this.wxid, phase: this.phase,
      error: this.lastError, errorCode: this.lastErrorCode, diagnostics: this.errorDetails }
  }

  identity() {
    if (this.state !== 'monitoring' || !accountPattern.test(this.wxid)) {
      throw Object.assign(new Error('微信离线或身份未确认'), { code: 'WECHAT_OFFLINE' })
    }
    return this.wxid
  }

  highWater() { return this.sseCursor }

  readyFor() { return this.state === 'monitoring' }

  /**
   * 全自动：枚举本机微信账号列表，不启动监听。
   * 临时启动 bridge、握手后调用 /accounts，然后立即停止 bridge。
   * 返回 accounts 数组，或抛出错误。
   */
  async listAccounts() {
    if (this.child) {
      // bridge 已运行（monitoring 状态），直接查询
      try {
        const result = await this.request('/accounts')
        if (result?.ok && Array.isArray(result.accounts)) return result.accounts
      } catch { /* fall through */ }
      return []
    }
    // If a previous listAccounts left a live bridge process, reuse it
    if (this._listAccountsChild && this._listAccountsChild.exitCode === null && this._listAccountsChild.signalCode === null) {
      try {
        const tmpPort = this.port; const tmpToken = this.token
        this.port = this._listAccountsPort; this.token = this._listAccountsToken
        const result = await this.request('/accounts')
        this.port = tmpPort; this.token = tmpToken
        if (result?.ok && Array.isArray(result.accounts)) return result.accounts
      } catch { /* fall through */ }
    }
    // Kill any stale process from before
    this._killListAccountsChild()
    // 临时启动 bridge 仅做账号枚举；不 kill，留给 start() 复用
    const { cmd, args, scriptDir } = bridgeCommand({ env: this.env, resourcesPath: this.resourcesPath, userDataPath: this.userDataPath, log: this.log })
    const tempToken = randomBytes(32).toString('hex')
    const dataDir = path.join(this.userDataPath, 'wechat-decrypt-data')
    fs.mkdirSync(dataDir, { recursive: true })
    this.stderrTail = ''
    const child = spawn(cmd, args, {
      cwd: scriptDir, stdio: ['pipe', 'pipe', 'pipe'], windowsHide: true,
      env: { ...this.env, DFH_BRIDGE_TOKEN: tempToken, DFH_BRIDGE_DATA_DIR: dataDir, PYTHONIOENCODING: 'utf-8', DFH_BRIDGE_LOG_FILE: this.bridgeLogPath },
    })
    child.stderr.on('data', chunk => { this.stderrTail = (this.stderrTail + chunk.toString('utf8')).slice(-400) })
    child.on('error', () => {})
    // Temporarily assign to this.child so handshake() / request() can use this.port / this.token
    const prevPort = this.port; const prevToken = this.token
    this.child = child; this.token = tempToken
    try {
      await this.handshake(child)
      const health = await this.request('/health')
      if (!health?.ok) {
        try { child.kill() } catch {}
        this.child = null; this.port = prevPort; this.token = prevToken
        return []
      }
      const accounts = await this.request('/accounts')
      const result = Array.isArray(accounts?.accounts) ? accounts.accounts : []
      // Pre-warm _cachedAccountId from the most-recently-active account so that
      // start() can attempt cacheOnly=true even on the first run after a restart.
      // This is only a hint: start() already falls back to a full scan on CACHE_UNAVAILABLE.
      if (result.length && !this._cachedAccountId) {
        const sorted = [...result].sort((a, b) => (Number(b.lastActive) || 0) - (Number(a.lastActive) || 0))
        if (sorted[0]?.id) this._cachedAccountId = sorted[0].id
      }
      // Stash the bridge for start() to reuse instead of respawning
      this._listAccountsChild = child
      this._listAccountsPort = this.port
      this._listAccountsToken = this.token
      this._listAccountsDataDir = dataDir
      // Restore: start() will take over from _listAccountsChild when needed
      this.child = null; this.port = prevPort; this.token = prevToken
      return result
    } catch (err) {
      try { child.kill() } catch {}
      this.child = null; this.port = prevPort; this.token = prevToken
      this._listAccountsChild = null; this._listAccountsPort = 0; this._listAccountsToken = ''
      throw err
    }
  }

  _killListAccountsChild() {
    const c = this._listAccountsChild
    this._listAccountsChild = null; this._listAccountsPort = 0; this._listAccountsToken = ''; this._listAccountsDataDir = ''
    if (c) { try { c.kill() } catch {} }
  }

  /** 3.0.83: Get current binding view state. */
  getBindingViewState() {
    return {
      wxid: this.wxid,
      account: this._lastBindingView || null,
      submitSkipReason: this._lastSubmitSkipReason || null,
    }
  }

  async loadRooms() {
    if (this.state !== 'monitoring') return []
    try {
      const body = await this.request('/rooms')
      const rooms = Array.isArray(body?.rooms) ? body.rooms : []
      this._roomsCache = rooms.filter(row => row && typeof row.group_id === 'string' && row.group_id.endsWith('@chatroom') && typeof row.group_name === 'string' && row.group_name.trim())
      return this._roomsCache
    } catch {
      return this._roomsCache || []
    }
  }

  /** stdin/stdout WXDL1 challenge: prove the child holds the control token. */
  handshake(child) {
    return new Promise((resolve, reject) => {
      const challenge = randomBytes(16).toString('hex')
      let buffer = ''
      const timer = setTimeout(() => {
        try { child.kill('SIGKILL') } catch { /* already gone */ }
        fail(safeError('DECRYPT_HANDSHAKE_TIMEOUT', '监听组件握手超时。打包桥可能被安全软件拦截，请安装 Python 3 和 pycryptodome 后重试'))
      }, HANDSHAKE_TIMEOUT_MS)
      const fail = error => { cleanup(); reject(error) }
      const cleanup = () => { clearTimeout(timer); child.stdout.off('data', ondata); child.off('exit', onexit) }
      const ondata = chunk => {
        buffer += chunk.toString('utf8')
        let index
        while ((index = buffer.indexOf('\n')) >= 0) {
          const line = buffer.slice(0, index).trim(); buffer = buffer.slice(index + 1)
          const portMatch = /^PORT=(\d+)$/.exec(line)
          if (portMatch) { this.port = Number(portMatch[1]); continue }
          if (line.startsWith('WXDL1-READY ')) {
            clearTimeout(timer)
            const expected = Buffer.from(createHmac('sha256', this.token).update(challenge).digest('hex'))
            const provided = Buffer.from(line.slice(11).trim())
            if (provided.length !== expected.length || !timingSafeEqual(provided, expected)) {
              return fail(safeError('DECRYPT_HANDSHAKE_INVALID', '监听组件身份校验失败'))
            }
            child.stdout.off('data', ondata)
            child.stdout.on('data', leftover => {
              for (const extra of leftover.toString('utf8').split('\n')) {
                const text = extra.trim()
                if (text) this.log('[bridge] ' + text.slice(0, 300))
              }
            })
            child.off('exit', onexit)
            return resolve()
          }
          if (line) this.log('[bridge] ' + line.slice(0, 300))
        }
      }
      const onexit = code => {
        const tail = this.stderrTail || ''
        let hint = ''
        if (code === 9009 && /productid=|Microsoft Store/i.test(tail)) {
          hint = '：本机 python 命令是微软商店占位程序，未真正安装 Python。请安装 Python 3（python.org，勾选 Add to PATH）并 pip install pycryptodome，或重新安装最新客户端'
        } else if (code === 9009 && this.cmdType === 'exe') {
          hint = '：Windows 未找到或拒绝运行监听组件（exit 9009）。请重新安装客户端；若仍失败，请在安全软件中允许该客户端目录下的 bridge_server.exe，或以管理员身份运行'
        } else if (/No module named.{0,30}Crypto/i.test(tail)) hint = '：缺少 pycryptodome，请运行 pip install pycryptodome'
        else if (/No module named/i.test(tail)) hint = '：Python 依赖缺失，请安装 pycryptodome（pip install pycryptodome）'
        else if (tail.trim()) hint = '：' + tail.split('\n').filter(Boolean).pop()?.slice(0, 120)
        fail(safeError('DECRYPT_BRIDGE_EXIT', `监听组件意外退出 code=${code}${hint}`))
      }
    this.startReject = fail
      child.stdout.on('data', ondata)
      child.once('exit', onexit)
      try {
        child.stdin.write(`WXDL1-CLIENT ${challenge}\n`)
      } catch (error) {
        return fail(safeError('DECRYPT_BRIDGE_EXIT', `监听组件标准输入已关闭：${error.message}`))
      }
      child.stdin.once('error', () => fail(safeError('DECRYPT_BRIDGE_EXIT', '监听组件标准输入错误')))
    })
  }

  request(urlPath, { method = 'GET', body } = {}) {
    return new Promise((resolve, reject) => {
      const payload = body === undefined ? '' : JSON.stringify(body)
      const timeoutMs = (urlPath === '/start' || urlPath === '/accounts') ? 30_000 : 10_000  // bridge returns immediately now
      const req = http.request({
        hostname: '127.0.0.1', port: this.port, path: urlPath, method,
        headers: { 'X-Wechat-Control-Token': this.token, ...(payload ? { 'Content-Type': 'application/json', 'Content-Length': Buffer.byteLength(payload) } : {}) },
        timeout: timeoutMs,
      }, res => {
        let data = ''
        res.on('data', chunk => { data += chunk })
        res.on('end', () => {
          try { resolve(JSON.parse(data)) } catch { reject(safeError('DECRYPT_RESPONSE_INVALID', '监听组件响应无效')) }
        })
      })
      req.on('timeout', () => { req.destroy(); reject(safeError('DECRYPT_TIMEOUT', '监听组件请求超时')) })
      req.on('error', reject)
      if (payload) req.write(payload)
      req.end()
    })
  }

  async start({ accountId, origin }) {
    if (this.child) throw safeError('DECRYPT_ALREADY_RUNNING', '解密监听已在运行')
    // stop() aborts the previous controller; a new run needs a fresh signal.
    this.controller = new AbortController()

    // Check if listAccounts() left a live bridge process we can reuse
    let reusingListChild = false
    if (this._listAccountsChild && this._listAccountsChild.exitCode === null && this._listAccountsChild.signalCode === null) {
      this.log('[bridge] 复用 listAccounts 保留的 bridge 进程')
      this.child = this._listAccountsChild
      this.port = this._listAccountsPort
      this.token = this._listAccountsToken
      this.dataDir = this._listAccountsDataDir
      this._listAccountsChild = null; this._listAccountsPort = 0; this._listAccountsToken = ''; this._listAccountsDataDir = ''
      // Re-attach exit/error handlers for the reused child
      this.child.on('error', error => {
        this.log('[bridge] spawn error: ' + error.message)
        if (this.startReject) {
          const reject = this.startReject; this.startReject = null
          reject(safeError('DECRYPT_SPAWN_FAILED', `监听组件启动失败：${error.message}`))
        } else if (!this.controller.signal.aborted) {
          this.state = 'error'; this.lastError = `监听组件启动失败：${error.message}`
          this.abortStream(); this._notifyUnavailable()
        }
      })
      this.child.once('exit', code => {
        this.log(`[bridge] 进程退出 code=${code}`)
        if (this.controller.signal.aborted) return
        this.state = 'error'; this.lastError = '监听组件已退出'
        this.abortStream(); this._notifyUnavailable()
      })
      reusingListChild = true
    }

    if (!reusingListChild) {
      const { cmd, args, scriptDir, cmdType } = bridgeCommand({ env: this.env, resourcesPath: this.resourcesPath, userDataPath: this.userDataPath, log: this.log })
      this.cmdType = cmdType || 'unknown'
      this.token = randomBytes(32).toString('hex')
      this.dataDir = path.join(this.userDataPath, 'wechat-decrypt-data')
      fs.mkdirSync(this.dataDir, { recursive: true })
      this.log(`📂 启动桥: ${cmd} ${args.join(' ')}`)
      this.stderrTail = ''
      const child = this.child = spawn(cmd, args, {
        cwd: scriptDir, stdio: ['pipe', 'pipe', 'pipe'], windowsHide: true,
        env: { ...this.env, DFH_BRIDGE_TOKEN: this.token, DFH_BRIDGE_DATA_DIR: this.dataDir, PYTHONIOENCODING: 'utf-8', DFH_BRIDGE_LOG_FILE: this.bridgeLogPath },
      })
      child.stderr.on('data', chunk => {
        const text = chunk.toString('utf8').trim()
        this.stderrTail = (this.stderrTail + '\n' + text).slice(-400)
        this.log('[bridge:err] ' + text.slice(0, 300))
      })
      // spawn errors (ENOENT, EACCES, launch permission) surface only through the
      // child's 'error' event; an unhandled one crashes the whole main process.
      child.on('error', error => {
        this.log('[bridge] spawn error: ' + error.message)
        if (this.startReject) {
          const reject = this.startReject
          this.startReject = null
          reject(safeError('DECRYPT_SPAWN_FAILED', `监听组件启动失败：${error.message}（检查 DFH_WECHAT_DECRYPT_PYTHON / DFH_WECHAT_DECRYPT_EXE）`))
        } else if (!this.controller.signal.aborted) {
          this.state = 'error'
          this.lastError = `监听组件启动失败：${error.message}`
          this.abortStream()
          this._notifyUnavailable()
        }
      })
      child.once('exit', code => {
        this.log(`[bridge] 进程退出 code=${code}`)
        if (this.controller.signal.aborted) return
        this.state = 'error'; this.lastError = '监听组件已退出'
        this.abortStream()
        this._notifyUnavailable()
      })
    }
    const child = this.child
    try {
      await this.handshake(child)
      const health = await this.request('/health')
      if (!health?.ok || health?.protocol !== 2) throw safeError('DECRYPT_PROTOCOL', '监听组件协议版本不匹配，请更新组件')
      // 移除 5×3s 重试循环：bridge 侧已处理异步目录建立，直接查一次即可。
      // 若 bridge 返回空列表，让用户明确操作（登录微信后重试），不在此静默等待。
      const accounts = await this.request('/accounts')
      if (!accounts?.ok || !Array.isArray(accounts.accounts) || !accounts.accounts.length) {
        throw safeError('DECRYPT_NO_ACCOUNT', '未找到微信聊天数据目录，请先登录微信并等待微信完成初始化后重试')
      }
      const wanted = this.env.DFH_WECHAT_ACCOUNT?.trim() || ''
      const ranked = [...accounts.accounts].sort((a, b) => (Number(b.lastActive) || 0) - (Number(a.lastActive) || 0))
      const selected = wanted
        ? ranked.find(row => row.label === wanted || row.id === wanted || row.wxid === wanted)
        : ranked.find(row => accountPattern.test(row.wxid || row.label || '')) || ranked[0]
      if (!selected) throw safeError('DECRYPT_ACCOUNT_MISSING', '账号列表中没有可用的微信账号，请先登录微信')
      this.accountId = selected.id
      this.wxid = typeof selected.wxid === 'string' && accountPattern.test(selected.wxid) ? selected.wxid : selected.label

      // --- cacheOnly fast path (mirrors dafuhaovip reconnect_cache pattern) ---
      // If the last successful start used this accountId, try cacheOnly=true first.
      // Bridge will skip memory scanning and use persisted key_cache.json.
      // Also attempt cacheOnly when the bridge was kept alive from listAccounts():
      // it has already scanned accounts so key_cache.json may already be populated.
      const tryCache = this._cachedAccountId === selected.id || reusingListChild
      this._usedCacheOnly = tryCache
      this.log(`[bridge] POST /start cacheOnly=${tryCache}`)

      // /start is now non-blocking: bridge returns immediately, we poll /status
      const startBody = { accountId: selected.id, ...(tryCache ? { cacheOnly: true } : {}) }
      let started = await this.request('/start', { method: 'POST', body: startBody })

      if (!started?.ok && started?.error_code === 'CACHE_UNAVAILABLE' && tryCache) {
        this.log('[bridge] 密钥缓存失效，回退到全量扫描')
        this._usedCacheOnly = false
        this._cachedAccountId = ''
        clearStartupCache(this.userDataPath)
        started = await this.request('/start', { method: 'POST', body: { accountId: selected.id } })
      }
      if (!started?.ok) this._throwStartError(started)

      // Poll /status until monitoring=true; 统一 250ms 间隔（原 400–800ms 自适应）
      this.state = 'starting'; this.phase = 'starting'
      const deadline = Date.now() + MONITOR_DEADLINE_MS
      const pollMs = STATUS_POLL_MS
      while (Date.now() < deadline) {
        if (this.controller.signal.aborted) throw safeError('DECRYPT_CANCELLED', '解密监听已停止')
        const status = await this.request('/status')
        const livePhase = typeof status?.phase === 'string' ? status.phase : this.phase
        if (livePhase !== this.phase) this.phase = livePhase
        if (status?.account_id && status.account_id !== selected.id) {
          adoptBridgeAccount(selected, status)
          this.accountId = selected.id
          this.wxid = selected.wxid || selected.label || this.wxid
        }
        if (status?.error) {
          if (this._usedCacheOnly && status.error_code === 'CACHE_UNAVAILABLE') {
            this.log('[bridge] 密钥缓存在 /status 中失效，回退到全量扫描')
            this._usedCacheOnly = false
            this._cachedAccountId = ''
            clearStartupCache(this.userDataPath)
            await this.request('/stop', { method: 'POST' })
            started = await this.request('/start', { method: 'POST', body: { accountId: selected.id } })
            if (!started?.ok) this._throwStartError(started)
            continue
          }
          if (this._usedCacheOnly) this._cachedAccountId = ''
          throw safeError(status.error_code || 'DECRYPT_STATE_ERROR', status.error)
        }
        if (status?.monitoring === true && status?.starting === false) {
          adoptBridgeAccount(selected, status)
          this.accountId = selected.id
          if (typeof status.wxid === 'string' && accountPattern.test(status.wxid)) this.wxid = status.wxid
          else if (selected.label) this.wxid = selected.label
          this.state = 'monitoring'
          this.startReject = null
          this._cachedAccountId = selected.id
          saveStartupCache(this.userDataPath, selected.id)  // 持久化，重启后仍走 cacheOnly
          this._lastSubmitSkipReason = typeof status?.submit_skip_reason === 'string' ? status.submit_skip_reason : null
          this._lastBindingView = status?.account || null
          this.connectStream()
          this._startHealthCheck()
          return { channel: 'decrypt', account: selected.label, wxid: this.wxid, port: this.port }
        }
        await new Promise(resolve => setTimeout(resolve, pollMs))
      }
      throw safeError('DECRYPT_START_TIMEOUT', '启动等待超时，请检查微信登录状态')
    } catch (error) {
      // Any startup failure must not leak the child process or the SSE request.
      await this.stop()
      throw error
    }
  }

  _throwStartError(resp) {
    const reason = String(resp?.error || '')
    const errorCode = String(resp?.error_code || 'DECRYPT_START_FAILED')
    this.lastErrorCode = errorCode
    this.errorDetails = resp?.diagnostics || null
    this.lastError = reason
    if (errorCode === 'WECHAT_PROCESS_NOT_FOUND') throw safeError('DECRYPT_LOGIN_REQUIRED', '\u672a\u53d1\u73b0\u5fae\u4fe1\u8fdb\u7a0b\uff0c\u8bf7\u5148\u542f\u52a8\u5e76\u767b\u5f55\u5fae\u4fe1\u540e\u91cd\u8bd5')
    if (errorCode === 'WECHAT_MODULE_UNAVAILABLE') throw safeError('DECRYPT_PERMISSION_REQUIRED', '\u5fae\u4fe1\u8fdb\u7a0b\u5df2\u53d1\u73b0\uff0c\u4f46\u65e0\u6cd5\u8bfb\u53d6 Weixin.dll\uff1b\u8bf7\u8ba9\u5ba2\u6237\u7aef\u4e0e\u5fae\u4fe1\u4f7f\u7528\u76f8\u540c\u6743\u9650\uff0c\u5fc5\u8981\u65f6\u540c\u65f6\u4ee5\u7ba1\u7406\u5458\u8eab\u4efd\u542f\u52a8')
    if (errorCode === 'CACHE_UNAVAILABLE') throw safeError('DECRYPT_CACHE_UNAVAILABLE', '\u5bc6\u94a5\u7f13\u5b58\u5df2\u5931\u6548\uff0c\u8bf7\u91cd\u65b0\u542f\u52a8\u76d1\u542c')
    if (errorCode === 'KEY_SCAN_INCOMPLETE') throw safeError('DECRYPT_SCAN_INCOMPLETE', '\u53ea\u5b8c\u6210\u4e86\u5fae\u4fe1\u6a21\u5757\u626b\u63cf\uff0c\u672a\u5b8c\u6574\u626b\u63cf\u79c1\u6709\u5185\u5b58\uff1b\u5f53\u524d\u7ed3\u679c\u4e0d\u80fd\u5224\u65ad\u5bc6\u94a5\u662f\u5426\u9a7b\u7559\u3002\u8be6\u89c1\u201c\u67e5\u770b\u672c\u673a\u8bca\u65ad\u201d')
    if (errorCode === 'KEY_CACHE_NOT_FOUND') throw safeError('DECRYPT_KEY_CACHE_NOT_FOUND', '\u5df2\u626b\u63cf\u5fae\u4fe1\u6a21\u5757\u548c\u9650\u5b9a\u7684\u79c1\u6709\u5185\u5b58\u8303\u56f4\uff0c\u4f46\u672a\u547d\u4e2d\u5bc6\u94a5\u7f13\u5b58')
    if (errorCode === 'KEY_FORMAT_INVALID') throw safeError('DECRYPT_KEY_FORMAT', 'DFH_WECHAT_DECRYPT_KEY \u683c\u5f0f\u9519\u8bef\uff1a\u9700\u8981 64 \u4f4d\u5341\u516d\u8fdb\u5236\u5b57\u7b26')
    if (errorCode === 'DATABASE_NOT_FOUND') throw safeError('DECRYPT_DATABASE_NOT_FOUND', '\u5df2\u53d1\u73b0\u5fae\u4fe1\u8d26\u53f7\u76ee\u5f55\uff0c\u4f46\u6ca1\u6709\u53ef\u6821\u9a8c\u7684\u52a0\u5bc6\u6570\u636e\u5e93')
    if (errorCode === 'START_IN_PROGRESS') throw safeError('DECRYPT_START_IN_PROGRESS', '\u542f\u52a8\u5df2\u5728\u8fdb\u884c\u4e2d\uff0c\u8bf7\u8f6e\u8be2 /status')
    throw safeError('DECRYPT_START_FAILED', reason || '\u542f\u52a8\u76d1\u542c\u5931\u8d25')
  }

  connectStream() {
    if (this.controller.signal.aborted || this.sseRequest) return
    const req = http.get({
      hostname: '127.0.0.1', port: this.port, path: '/stream',
      headers: { 'X-Wechat-Control-Token': this.token, ...(this.sseCursor ? { 'Last-Event-ID': String(this.sseCursor) } : {}) },
      timeout: 0,
    }, res => {
      if (res.statusCode !== 200) { res.destroy(); return this.scheduleStreamRetry() }
      // Stream (re)connected cleanly: reset the SSE backoff ladder.
      this._sseRetryCount = 0
      res.setEncoding('utf8')
      res.on('data', chunk => this.feedSse(chunk))
      res.on('end', () => { this.sseRequest = null; this.scheduleStreamRetry() })
      res.on('error', () => { this.sseRequest = null; this.scheduleStreamRetry() })
    })
    req.on('error', () => { this.sseRequest = null; this.scheduleStreamRetry() })
    this.sseRequest = req
  }

  // Exponential backoff ladder for SSE reconnects; resets on a clean 200 stream.
  static get SSE_RETRY_DELAYS() { return [1000, 2000, 4000, 8000, 15000, 30000] }

  scheduleStreamRetry() {
    if (this.controller.signal.aborted || this.reconnecting || this.state !== 'monitoring') return
    // Bridge process gone: SSE retries are pointless — hand over to auto-reconnect.
    if (!this.child || this.child.exitCode !== null || this.child.signalCode !== null) {
      return this._notifyUnavailable()
    }
    const delays = DecryptSource.SSE_RETRY_DELAYS
    const delay = delays[Math.min(this._sseRetryCount || 0, delays.length - 1)]
    this._sseRetryCount = (this._sseRetryCount || 0) + 1
    this.reconnecting = true
    this.retryTimer = setTimeout(() => {
      this.reconnecting = false
      this.retryTimer = null
      this.connectStream()
    }, delay)
  }

  /**
   * Periodic bridge health probe (mirrors dafuhaovip _startHealthCheck):
   * every 15 s request /status; on consecutive failures mark the source error
   * and schedule an automatic cacheOnly restart.
   */
  _startHealthCheck() {
    this._stopHealthCheck()
    let misses = 0
    this._healthCheckTimer = setInterval(async () => {
      if (this.controller.signal.aborted || this.state !== 'monitoring') return this._stopHealthCheck()
      if (!this.child || this.child.exitCode !== null || this.child.signalCode !== null) {
        this.state = 'error'; this.lastError = '监听组件已退出'
        this.abortStream(); this._stopHealthCheck(); return this._notifyUnavailable()
      }
      try {
        const status = await this.request('/status')
        misses = 0
        if (status?.error) {
          this.state = 'error'; this.lastError = status.error
          this.abortStream(); this._stopHealthCheck(); return this._notifyUnavailable()
        }
      } catch {
        misses += 1
        if (misses >= 3) {
          this.state = 'error'; this.lastError = '监听组件健康检查连续失败'
          this.abortStream(); this._stopHealthCheck(); this._notifyUnavailable()
        }
      }
    }, 15000)
    if (this._healthCheckTimer.unref) this._healthCheckTimer.unref()
  }

  _stopHealthCheck() {
    if (this._healthCheckTimer) { clearInterval(this._healthCheckTimer); this._healthCheckTimer = null }
  }

  /**
   * Automatic reconnect (mirrors dafuhaovip connection.arm/retry):
   * Notify the owner (WechatManager) that the bridge is gone or unhealthy.
   * The manager layer is responsible for scheduling the actual reconnect so
   * the UI view (phase/service/error) stays in sync via publish().
   */
  _notifyUnavailable() {
    if (this.controller.signal.aborted) return
    if (typeof this.onUnavailable === 'function') {
      try { this.onUnavailable() } catch { /* manager must not throw here */ }
    }
  }

  feedSse(chunk) {
    this.sseBuffer += chunk
    const parts = this.sseBuffer.split('\n\n')
    this.sseBuffer = parts.pop() || ''
    for (const block of parts) {
      const trimmed = block.trim()
      if (!trimmed || trimmed === ': hb') continue
      let frame
      try { frame = parseSseFrame(block) } catch (error) { this.log('⚠️ ' + error.message); continue }
      if (!frame) continue
      if (frame.id !== null) {
        if (frame.id <= this.sseCursor) continue
        this.sseCursor = frame.id
      }
      // 3.0.83: Handle local-binding-view-changed events
      if (frame.event === 'local-binding-view-changed' && frame.msg) {
        this._handleLocalBindingViewChanged(frame.msg)
        continue
      }
      if (frame.event === 'image_update' || frame.msg?.type === '图片') continue
      if (frame.msg?.type === 'recall') {
        // Withdrawal event: forward as a display-only row (msg_type 10000 so
        // ingest flags it for manual review rather than parsing it as a bet).
        const username = typeof frame.msg.username === 'string' ? frame.msg.username : ''
        if (username && this.wxid) {
          const recallRow = mapRecallMessage(frame.msg, this.wxid)
          if (recallRow) this.pending.push(recallRow)
        }
        continue
      }
      const row = mapDecryptMessage(frame.msg, this.wxid)
      if (row) this.pending.push(row)
    }
  }

  abortStream() {
    try { this.sseRequest?.destroy() } catch { /* already gone */ }
    this.sseRequest = null
  }

  /** 3.0.83: Read local binding view (wxid → account mapping). */
  async readLocalBindingView() {
    if (this.state !== 'monitoring') return null
    try {
      const body = await this.request('/local-binding-view')
      if (body?.ok && typeof body?.wxid === 'string' && typeof body?.account === 'object') {
        return {
          wxid: body.wxid,
          account: body.account,
          submitSkipReason: body.submit_skip_reason || null,
          isSupported: body.is_supported === true,
        }
      }
      return null
    } catch {
      return null
    }
  }

  /** 3.0.83: Register listener for binding view changes. Returns unsubscribe. */
  onLocalBindingViewChanged(listener) {
    if (typeof listener !== 'function') return () => {}
    const eventHandler = (data) => {
      try {
        const msg = JSON.parse(data)
        if (msg?.type === 'local_binding_view_changed' && msg?.view) {
          const view = msg.view
          listener({
            wxid: typeof view.wxid === 'string' ? view.wxid : '',
            account: typeof view.account === 'object' ? view.account : null,
            submitSkipReason: view.submit_skip_reason || null,
            isSupported: view.is_supported === true,
          })
        }
      } catch {
        // Ignore malformed events
      }
    }
    // Register as SSE event handler on this channel
    if (!this._bindingViewListeners) this._bindingViewListeners = []
    this._bindingViewListeners.push(eventHandler)
    return () => {
      const idx = this._bindingViewListeners.indexOf(eventHandler)
      if (idx >= 0) this._bindingViewListeners.splice(idx, 1)
    }
  }

  /** 3.0.83: Handle local-binding-view-changed SSE event. */
  _handleLocalBindingViewChanged(data) {
    if (!this._bindingViewListeners) return
    for (const handler of this._bindingViewListeners) {
      try { handler(data) } catch { /* continue on error */ }
    }
  }

  /** Pull buffered rows; cursor is the highest SSE sequence consumed. */
  async sync(wxid, cursor) {
    if (this.state !== 'monitoring' || this.wxid !== wxid) throw Object.assign(new Error('微信离线或身份未确认'), { code: 'WECHAT_OFFLINE' })
    if (!this.sseRequest) this.connectStream()
    const rows = this.pending.splice(0, 1000)
    const nextCursor = Math.max(Number(cursor) || 0, this.sseCursor)
    return { wxid, cursor: nextCursor, messages: rows }
  }

  async stop() {
    this.startReject = null
    // 只有密钥缓存被 bridge 明确判定无效时才清缓存（CACHE_UNAVAILABLE 已在 /start
    // 与 /status 分支就地处理）。进程崩溃、扫描超时等临时故障不清：key_cache.json
    // 里的密钥仍然有效，清掉会导致下次启动永远走全量扫描。
    this.controller.abort()
    clearTimeout(this.retryTimer); this.retryTimer = null
    this._stopHealthCheck()
    this._killListAccountsChild()
    this.abortStream()
    this.state = 'stopped'
    if (this._bindingViewListeners) {
      this._bindingViewListeners = []
    }
    const child = this.child
    this.child = null
    if (child && this.port && child.exitCode === null && child.signalCode === null) {
      this.request('/stop', { method: 'POST' }).catch(() => {})
    }
    if (child) {
      await new Promise(resolve => {
        let settled = false
        const settle = () => { if (!settled) { settled = true; clearTimeout(timer); resolve() } }
        const timer = setTimeout(() => {
          try { child.kill('SIGKILL') } catch { /* gone */ }
          settle()
        }, 3000)
        child.once('exit', () => settle())
        try { child.kill('SIGTERM') } catch { settle() }
      })
    }
    this.port = 0
    this.token = ''
    this.pending = []
    return { state: 'stopped' }
  }
}

module.exports = { DecryptSource, mapDecryptMessage, mapRecallMessage, parseSseFrame, bridgeCommand, adoptBridgeAccount, pythonAvailable, isStorePythonAliasEvidence, MONITOR_DEADLINE_MS, loadStartupCache, saveStartupCache, clearStartupCache }
