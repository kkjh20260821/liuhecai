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

function safeError(code, message) { return Object.assign(new Error(message), { code }) }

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
    try { return spawnSync(cmd, ['-c', 'import sys; sys.exit(0)'], { windowsHide: true, timeout: 3000 }).status === 0 }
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
  const runtimeExe = copyRuntimeFile(packaged.packagedExe, path.join(userDataPath, 'wechat-decrypt-runtime', 'bridge_server.exe'))
  if (createHash('sha256').update(fs.readFileSync(runtimeExe)).digest('hex').toLowerCase() !== expected.toLowerCase()) {
    throw safeError('DECRYPT_BRIDGE_INTEGRITY', '桥组件完整性校验失败，请重新获取 bridge_server.exe')
  }
  return runtimeExe
}

function bridgeCommand({ env, resourcesPath, userDataPath, log = () => {} }) {
  const exe = env.DFH_WECHAT_DECRYPT_EXE?.trim()
  if (exe) {
    if (!fs.existsSync(exe)) throw safeError('DECRYPT_BRIDGE_MISSING', 'DFH_WECHAT_DECRYPT_EXE 指向的桥组件不存在')
    return { cmd: exe, args: ['--port', '0'] }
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
      // Override path is gone — warn in log but don't hard-fail; fall through.
      // If a script was also forced we cannot fall through, so throw a clear error.
      if (env.DFH_WECHAT_DECRYPT_SCRIPT?.trim()) {
        throw safeError('DECRYPT_BRIDGE_MISSING',
          `DFH_WECHAT_DECRYPT_PYTHON 指定的 Python 不存在：${pythonOverride}`)
      }
      // Otherwise silently ignore the stale override and auto-detect below.
    }
  }

  const script = resolveScript(env, resourceRoots, resourcesPath)
  if (scriptForced && python !== 'python') {
    if (!fs.existsSync(script)) throw safeError('DECRYPT_BRIDGE_MISSING', `未找到解密桥组件（${script}）`)
    return { cmd: python, args: [script, '--port', '0'], scriptDir: path.dirname(script) }
  }
  // Nuitka onefile can stall on handshake under Windows Defender. Prefer a
  // local Python interpreter with pycryptodome when the script is available.
  // Try 'python3' as well when the default 'python' command is absent.
  const availPython = python === 'python' && !pythonAvailable('python') && pythonAvailable('python3') ? 'python3' : python
  if (fs.existsSync(script) && pythonAvailable(availPython)) {
    const runtimeScript = copyRuntimeFile(script, path.join(userDataPath, 'wechat-decrypt-runtime', 'bridge_server.py'))
    return { cmd: availPython, args: [runtimeScript, '--port', '0'], scriptDir: path.dirname(runtimeScript) }
  }
  try {
    const runtimeExe = resolvePackagedExe({ env, resourcesPath, userDataPath, resourceRoots })
    if (runtimeExe) return { cmd: runtimeExe, args: ['--port', '0'] }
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
    return { cmd: runtimeExe, args: ['--port', '0'] }
  }
  log(`[bridge] 在所有候选路径都没找到 exe`)
  if (!fs.existsSync(script)) {
    throw safeError('DECRYPT_BRIDGE_MISSING',
      `未找到解密桥组件。已搜索：${exeCandidates.join('；')}${script ? `；脚本：${script}` : ''}。请重新安装客户端（发行包缺少 bridge_server.exe）`)
  }
  // Extract the script from the asar archive (or plain filesystem) to a real path
  // before spawning Python. Python cannot open files inside an asar archive because
  // asar is only transparent to Electron's patched fs, not to the OS or Python.
  const runtimeScript = copyRuntimeFile(script, path.join(userDataPath, 'wechat-decrypt-runtime', 'bridge_server.py'))
  // Never hand an unreachable interpreter to spawn(): 'python' missing from PATH
  // would surface as ENOENT deep in the child process instead of this clear error.
  const launchPython = resolveAvailablePython(python)
  return { cmd: launchPython, args: [runtimeScript, '--port', '0'], scriptDir: path.dirname(runtimeScript) }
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
  constructor({ env = process.env, resourcesPath, userDataPath, log = () => {} } = {}) {
    this.env = env
    this.resourcesPath = resourcesPath || process.cwd()
    this.userDataPath = userDataPath || process.cwd()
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
        if (/No module named.{0,30}Crypto/i.test(tail)) hint = '：缺少 pycryptodome，请运行 pip install pycryptodome'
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
      const timeoutMs = urlPath === '/start' ? 180_000 : 10_000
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
    const { cmd, args, scriptDir } = bridgeCommand({ env: this.env, resourcesPath: this.resourcesPath, userDataPath: this.userDataPath, log: this.log })
    this.token = randomBytes(32).toString('hex')
    this.dataDir = path.join(this.userDataPath, 'wechat-decrypt-data')
    fs.mkdirSync(this.dataDir, { recursive: true })
    this.log(`📂 启动桥: ${cmd} ${args.join(' ')}`)
    this.stderrTail = ''
    const child = this.child = spawn(cmd, args, {
      cwd: scriptDir, stdio: ['pipe', 'pipe', 'pipe'], windowsHide: true,
      env: { ...this.env, DFH_BRIDGE_TOKEN: this.token, DFH_BRIDGE_DATA_DIR: this.dataDir, PYTHONIOENCODING: 'utf-8' },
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
      }
    })
    child.once('exit', code => {
      this.log(`[bridge] 进程退出 code=${code}`)
      if (this.controller.signal.aborted) return
      this.state = 'error'; this.lastError = '监听组件已退出'
      this.abortStream()
    })
    try {
      await this.handshake(child)
      const health = await this.request('/health')
      if (!health?.ok || health?.protocol !== 2) throw safeError('DECRYPT_PROTOCOL', '监听组件协议版本不匹配，请更新组件')
      // WeChat 4.x creates db_storage asynchronously after first login; retry a
      // few times so the user does not need to wait and try again manually.
      let accounts
      for (let attempt = 0; attempt < 5; attempt++) {
        if (attempt > 0) {
          this.log(`[bridge] 账号目录为空，${attempt * 3} 秒后重试（${attempt}/4）`)
          await new Promise(resolve => setTimeout(resolve, 3000))
          if (this.controller.signal.aborted) throw safeError('DECRYPT_CANCELLED', '解密监听已停止')
        }
        accounts = await this.request('/accounts')
        if (accounts?.ok && Array.isArray(accounts.accounts) && accounts.accounts.length) break
      }
      if (!accounts?.ok || !Array.isArray(accounts.accounts) || !accounts.accounts.length) {
        throw safeError('DECRYPT_NO_ACCOUNT', '未找到微信聊天数据目录，请先登录微信并等待微信完成初始化后重试')
      }
      const wanted = this.env.DFH_WECHAT_ACCOUNT?.trim()
      const ranked = [...accounts.accounts].sort((a, b) => (Number(b.lastActive) || 0) - (Number(a.lastActive) || 0))
      const selected = wanted
        ? ranked.find(row => row.label === wanted || row.id === wanted || row.wxid === wanted)
        : ranked.find(row => accountPattern.test(row.wxid || row.label || '')) || ranked[0]
      if (!selected) throw safeError('DECRYPT_ACCOUNT_MISSING', '账号列表中没有可用的微信账号，请先登录微信')
      this.accountId = selected.id
      this.wxid = typeof selected.wxid === 'string' && accountPattern.test(selected.wxid) ? selected.wxid : selected.label
       const started = await this.request('/start', { method: 'POST', body: { accountId: selected.id } })
       if (!started?.ok) {
         const reason = String(started?.error || '')
          const errorCode = String(started?.error_code || 'DECRYPT_START_FAILED')
          this.lastErrorCode = errorCode
          this.errorDetails = started?.diagnostics || null
          this.lastError = reason
          if (errorCode === 'WECHAT_PROCESS_NOT_FOUND') throw safeError('DECRYPT_LOGIN_REQUIRED', '未发现微信进程，请先启动并登录微信后重试')
          if (errorCode === 'WECHAT_MODULE_UNAVAILABLE') throw safeError('DECRYPT_PERMISSION_REQUIRED', '微信进程已发现，但无法读取 Weixin.dll；请让客户端与微信使用相同权限，必要时同时以管理员身份启动')
          if (errorCode === 'KEY_SCAN_INCOMPLETE') throw safeError('DECRYPT_SCAN_INCOMPLETE', '只完成了微信模块扫描，未完整扫描私有内存；当前结果不能判断密钥是否驻留。详见“查看本机诊断”')
          if (errorCode === 'KEY_CACHE_NOT_FOUND') throw safeError('DECRYPT_KEY_CACHE_NOT_FOUND', '已扫描微信模块和限定的私有内存范围，但未命中明文或异或掩码密钥缓存；这不等同于数据库密钥不存在')
          if (errorCode === 'KEY_FORMAT_INVALID') throw safeError('DECRYPT_KEY_FORMAT', 'DFH_WECHAT_DECRYPT_KEY 格式错误：需要 64 位十六进制字符')
          if (errorCode === 'DATABASE_NOT_FOUND') throw safeError('DECRYPT_DATABASE_NOT_FOUND', '已发现微信账号目录，但没有可校验的加密数据库')
         throw safeError('DECRYPT_START_FAILED', reason || '启动监听失败')
       }
      this.state = 'starting'; this.phase = 'starting'
      const deadline = Date.now() + MONITOR_DEADLINE_MS
      while (Date.now() < deadline) {
        if (this.controller.signal.aborted) throw safeError('DECRYPT_CANCELLED', '解密监听已停止')
        const status = await this.request('/status')
        this.phase = typeof status?.phase === 'string' ? status.phase : this.phase
        if (status?.account_id && status.account_id !== selected.id) {
          adoptBridgeAccount(selected, status)
          this.accountId = selected.id
          this.wxid = selected.wxid || selected.label || this.wxid
        }
        if (status?.error) throw safeError(status.error_code || 'DECRYPT_STATE_ERROR', status.error)
        if (status?.monitoring === true && status?.starting === false) {
          adoptBridgeAccount(selected, status)
          this.accountId = selected.id
          if (typeof status.wxid === 'string' && accountPattern.test(status.wxid)) this.wxid = status.wxid
          else if (selected.label) this.wxid = selected.label
          this.state = 'monitoring'
          this.startReject = null
          this.connectStream()
          return { channel: 'decrypt', account: selected.label, wxid: this.wxid, port: this.port }
        }
        await new Promise(resolve => setTimeout(resolve, 500))
      }
      throw safeError('DECRYPT_START_TIMEOUT', '启动等待超时，请检查微信登录状态')
    } catch (error) {
      // Any startup failure must not leak the child process or the SSE request.
      await this.stop()
      throw error
    }
  }

  connectStream() {
    if (this.controller.signal.aborted || this.sseRequest) return
    const req = http.get({
      hostname: '127.0.0.1', port: this.port, path: '/stream',
      headers: { 'X-Wechat-Control-Token': this.token, ...(this.sseCursor ? { 'Last-Event-ID': String(this.sseCursor) } : {}) },
      timeout: 0,
    }, res => {
      if (res.statusCode !== 200) { res.destroy(); return this.scheduleStreamRetry() }
      res.setEncoding('utf8')
      res.on('data', chunk => this.feedSse(chunk))
      res.on('end', () => { this.sseRequest = null; this.scheduleStreamRetry() })
      res.on('error', () => { this.sseRequest = null; this.scheduleStreamRetry() })
    })
    req.on('error', () => { this.sseRequest = null; this.scheduleStreamRetry() })
    this.sseRequest = req
  }

  scheduleStreamRetry() {
    if (this.controller.signal.aborted || this.reconnecting || this.state !== 'monitoring') return
    this.reconnecting = true
    this.retryTimer = setTimeout(() => {
      this.reconnecting = false
      this.retryTimer = null
      this.connectStream()
    }, 2000)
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
    this.controller.abort()
    clearTimeout(this.retryTimer)
    this.retryTimer = null
    this.abortStream()
    this.state = 'stopped'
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

module.exports = { DecryptSource, mapDecryptMessage, mapRecallMessage, parseSseFrame, bridgeCommand, adoptBridgeAccount, MONITOR_DEADLINE_MS }
