const { app, BrowserWindow, Tray, Menu, ipcMain, session, shell, dialog } = require('electron')
const path = require('node:path')
const fs = require('node:fs')
const { pathToFileURL } = require('node:url')
const { createHash } = require('node:crypto')
const { spawn, execFile } = require('node:child_process')
const { promisify } = require('node:util')
const execFileAsync = promisify(execFile)
const { normalizeServerUrl, readSettings, writeSettings } = require('./lib/settings.cjs')
const { createRendererHandler } = require('./lib/renderer-protocol.cjs')
const { WxAutoService } = require('./lib/wxauto-service.cjs')
const { GwpadService } = require('./lib/gwpad-service.cjs')
const { WechatManager, idle } = require('./lib/wechat-manager.cjs')
const { PlainSource, CallbackSource, sourceConfig } = require('./lib/wechat-sources.cjs')
const { HookSource, detectWechatPath } = require('./lib/hook-source.cjs')
const { DecryptSource } = require('./lib/decrypt-source.cjs')
const defaults = require('./defaults.json')
const provider = process.env.DFH_WECHAT_PROVIDER?.trim().toLowerCase() || (process.env.DFH_DESKTOP_AUTO_SOURCE === '0' ? '' : 'decrypt')
const DEFAULT_INGEST_KEY = 'dfh-local-collection-key-change-before-production-2026'
const useCarProtocol = provider === 'car'
const collectionKey = process.env.DFH_WECHAT_INGEST_KEY?.trim() || DEFAULT_INGEST_KEY
const sourceEnv = { ...process.env, DFH_WECHAT_PROVIDER: provider, DFH_WECHAT_INGEST_KEY: collectionKey }
const {channel:wechatChannel, error:configurationError} = sourceConfig(sourceEnv)

function tasklistHasWechat(output) {
  return /(?:^|[",s])(?:WeChat|Weixin)\.exe(?:[",s]|$)/i.test(String(output || ''))
}
async function isWechatRunning() {
  try {
    const result = await execFileAsync('tasklist.exe', ['/FI', 'IMAGENAME eq WeChat.exe', '/FO', 'CSV', '/NH'], { windowsHide: true, timeout: 4000, encoding: 'utf8' })
    if (tasklistHasWechat(result.stdout)) return true
    const alternate = await execFileAsync('tasklist.exe', ['/FI', 'IMAGENAME eq Weixin.exe', '/FO', 'CSV', '/NH'], { windowsHide: true, timeout: 4000, encoding: 'utf8' })
    return tasklistHasWechat(alternate.stdout)
  } catch { return false }
}
async function ensureWechatProcess() {
  if (!['decrypt','hook'].includes(wechatChannel)) return { state: 'not-required' }
  let wechatPath
  try {
    wechatPath = detectWechatPath({ env: process.env })
  } catch {
    throw Object.assign(new Error('未检测到微信安装，请先安装 Windows 微信后重试'), { code: 'WECHAT_NOT_INSTALLED' })
  }
  if (await isWechatRunning()) return { state: 'running', path: wechatPath }
  try {
    const child = spawn(wechatPath, [], { cwd: path.dirname(wechatPath), detached: true, stdio: 'ignore', windowsHide: false })
    child.unref()
  } catch (error) {
    throw Object.assign(new Error(`微信已安装但启动失败：${error.message}`), { code: 'WECHAT_START_FAILED' })
  }
  throw Object.assign(new Error('已启动微信，请完成微信登录后再次点击“开始采集”'), { code: 'WECHAT_LOGIN_REQUIRED' })
}

// A separate profile also permits isolated verification without touching daily login data.
if (process.env.DFH_DESKTOP_USER_DATA) app.setPath('userData', path.resolve(process.env.DFH_DESKTOP_USER_DATA))
const setupFile = path.join(__dirname, 'pages/setup.html')
const setupUrl = pathToFileURL(setupFile).href
let mainWindow = null
let settingsWindow = null
let settings = { serverUrl: '', wechatDataDir: '' }
let businessSession = null
let manager = null
let tray = null
let quitting = false

// DecryptSource must never inherit the dev machine's Python-first behavior;
// its env carries the user-configured custom WeChat data directory when set.
function decryptSourceEnv(extra = {}) {
  const dir = String(extra.dataDir ?? settings.wechatDataDir ?? '').trim()
  return { ...process.env, ...(dir ? { DFH_WECHAT_DATA_DIR: dir } : {}) }
}

function isSetup(event) { return !!settingsWindow && event.sender === settingsWindow.webContents && event.senderFrame?.url === setupUrl }
function isMain(event) { return !!mainWindow && event.sender === mainWindow.webContents && event.senderFrame === mainWindow.webContents.mainFrame && new URL(event.senderFrame?.url || 'about:blank').origin === settings.serverUrl }
function protectWindow(window, origin) {
  window.webContents.setWindowOpenHandler(({ url }) => {
    if (/^https?:/.test(url)) shell.openExternal(url).catch(() => {})
    return { action: 'deny' }
  })
  window.webContents.on('will-navigate', (event, url) => {
    if (origin && new URL(url).origin === origin) return
    if (!origin && url === setupUrl) return
    event.preventDefault()
    if (/^https?:/.test(url)) shell.openExternal(url).catch(() => {})
  })
  window.webContents.on('will-attach-webview', event => event.preventDefault())
}

function showSettings() {
  if (settingsWindow && !settingsWindow.isDestroyed()) { settingsWindow.show(); settingsWindow.focus(); return }
  settingsWindow = new BrowserWindow({
    icon: path.join(__dirname, 'assets/app.ico'),
    width: 670, height: 630, minWidth: 560, minHeight: 580, title: '大富豪 · 服务器设置',
    show: false, autoHideMenuBar: true,
    webPreferences: { preload: path.join(__dirname, 'preload.cjs'), contextIsolation: true, nodeIntegration: false, sandbox: true }
  })
  protectWindow(settingsWindow, null)
  settingsWindow.once('ready-to-show', () => settingsWindow?.show())
  settingsWindow.on('closed', () => { settingsWindow = null })
  settingsWindow.loadFile(setupFile)
}

async function openBusinessWindow() {
  await stopWechat()
  const origin = settings.serverUrl
  const partition = `persist:dfh-${createHash('sha256').update(origin).digest('hex').slice(0, 20)}`
  const clientSession = session.fromPartition(partition)
  businessSession = clientSession
  const scheme = new URL(origin).protocol.slice(0, -1)
  if (clientSession.protocol.isProtocolHandled && await clientSession.protocol.isProtocolHandled(scheme)) {
    clientSession.protocol.unhandle(scheme)
  }
  clientSession.protocol.handle(scheme, createRendererHandler({
    origin, root: path.join(__dirname, 'renderer'),
    fetchRemote: request => clientSession.fetch(request, { bypassCustomProtocolHandlers: true })
  }))
  const allowClipboard = (contents, permission, details) => {
    if (!mainWindow || contents !== mainWindow.webContents || !details.isMainFrame ||
        !['clipboard-read', 'clipboard-sanitized-write'].includes(permission)) return false
    try { return new URL(details.requestingUrl || contents.getURL()).origin === origin }
    catch { return false }
  }
  clientSession.setPermissionRequestHandler((contents, permission, callback, details) => callback(allowClipboard(contents, permission, details)))
  clientSession.setPermissionCheckHandler((contents, permission, requestingOrigin, details) => {
    try { return new URL(requestingOrigin).origin === origin && allowClipboard(contents, permission, details) }
    catch { return false }
  })
  const previous = mainWindow
  const window = new BrowserWindow({
    icon: path.join(__dirname, 'assets/app.ico'),
    width: 1440, height: 940, minWidth: 1000, minHeight: 680, title: '大富豪',
    show: false, backgroundColor: '#f3f6fa',
    webPreferences: { partition, preload: path.join(__dirname, 'preload.cjs'), contextIsolation: true, nodeIntegration: false, sandbox: true }
  })
  mainWindow = window
  window.on('close', event => {
    if (!quitting && tray && mainWindow===window) { event.preventDefault(); window.hide() }
  })
  protectWindow(window, origin)
  window.once('ready-to-show', () => window.show())
  window.webContents.on('did-fail-load', (_event, code, message, _url, isMainFrame) => {
    if (!isMainFrame || code === -3) return
    const detail = message || '服务器地址无法访问'
    dialog.showMessageBox(window, {
      type: 'error', title: '页面打开失败',
      message: '暂时无法打开业务页面',
      detail: `${detail}\n请检查网络、服务器地址和 /health 接口。点击“确定”后返回服务器设置。`,
      buttons: ['确定']
    }).finally(() => {
      if (!window.isDestroyed()) window.destroy()
      if (!quitting) showSettings()
    })
  })
  window.webContents.on('did-start-navigation', ({ isMainFrame, isSameDocument }) => {
    if (isMainFrame && !isSameDocument) void stopWechat()
  })
  window.webContents.on('render-process-gone', () => { void stopWechat() })
  window.on('closed', () => { if (mainWindow === window) mainWindow = null })
  if (previous && !previous.isDestroyed()) previous.destroy()
  await window.loadURL(origin + '/')
  if (settingsWindow && !settingsWindow.isDestroyed()) settingsWindow.close()
}

async function logoutBusiness() {
  if (!mainWindow || mainWindow.isDestroyed() || !businessSession || !settings.serverUrl) return { ok: false, message: '业务窗口尚未打开' }
  try {
    await stopWechat()
    await businessSession.clearStorageData({ storages: ['cookies', 'localstorage', 'serviceworkers', 'cachestorage'] })
    await mainWindow.loadURL(settings.serverUrl + '/login?new=1')
    return { ok: true }
  } catch (error) {
    return { ok: false, message: error.message || '退出登录失败' }
  }
}

function getWxAutoService() {
  if (!wechatChannel) return null
  if (wechatChannel==='sqlite') return new PlainSource(process.env.DFH_WECHAT_DB,process.env.DFH_WECHAT_ACCOUNT)
  if (wechatChannel==='callback') return new CallbackSource(Number(process.env.DFH_WECHAT_PORT),process.env.DFH_WECHAT_CALLBACK_KEY,process.env.DFH_WECHAT_ACCOUNT)
  if (wechatChannel==='hook') return new HookSource({ env: process.env, resourcesPath: process.resourcesPath, userDataPath: app.getPath('userData'), log: message => console.log(message) })
  if (wechatChannel==='decrypt') return new DecryptSource({ env: decryptSourceEnv(), resourcesPath: process.resourcesPath, userDataPath: app.getPath('userData'), log: message => console.log(message) })
  return useCarProtocol
    ? new WxAutoService({ appPath: app.getAppPath(),
      resourcesPath: process.env.DFH_WXAUTO_RESOURCES_DIR || (app.isPackaged ? process.resourcesPath : path.resolve(__dirname, '..', 'analysis/3.0.76-wechat/app/resources')),
      userDataPath: app.getPath('userData') })
    : new GwpadService()
}
function wechatStatus() { return manager?.view ?? {...idle(wechatChannel),configurationError} }
async function stopWechat() {
  const old = manager
  manager=null
  await old?.stop()
}
function showMain() {
  if (!mainWindow) return showSettings()
  if (mainWindow.isMinimized()) mainWindow.restore()
  mainWindow.show(); mainWindow.focus()
}
function setupTray() {
  tray=new Tray(path.join(__dirname,'assets/app.ico'))
  tray.setToolTip('大富豪 · 微信自动采集')
  tray.on('double-click',showMain)
  tray.setContextMenu(Menu.buildFromTemplate([
    {label:'打开主界面',click:showMain},
    {label:'查看采集状态',click:()=>{showMain();mainWindow?.webContents.send('desktop:wechat:open')}},
    {label:'暂停采集',click:()=>manager?.pause(true)},
    {label:'恢复采集',click:()=>manager?.pause(false)},
    {type:'separator'}, {label:'退出客户端',click:()=>app.quit()}
  ]))
}

ipcMain.handle('desktop:info', event => {
  if (!isMain(event) && !isSetup(event)) throw new Error('无效页面')
  return { version: app.getVersion(), platform: process.platform, serverUrl: settings.serverUrl,
    wechatCollectionAvailable: Boolean(wechatChannel), wechatQrAdapterAvailable: ['ipad','car'].includes(wechatChannel),
    wechatCollectionChannel: wechatChannel, wechatLicenseRequired: useCarProtocol, wechatDataDir: settings.wechatDataDir }})
ipcMain.handle('desktop:settings:open', event => {
  if (!isMain(event)) throw new Error('无效页面')
  showSettings()
})
ipcMain.handle('desktop:auth:logout', async event => {
  if (!isMain(event)) throw new Error('无效页面')
  return logoutBusiness()
})
for (const action of ['status','start','stop','pause','resume']) {
  ipcMain.handle(`desktop:wechat:${action}`,async (event, payload)=>{
    if(!isMain(event)) throw Error('无效页面')
    if(action==='stop') await stopWechat()
    if(action==='pause'||action==='resume') manager?.pause(action==='pause')
    if(action==='start') {
      await stopWechat()
      await ensureWechatProcess()
      if(!isMain(event)) throw Error('窗口已切换')
      const source=getWxAutoService()
      const injected=typeof payload?.key==='string'?payload.key.trim().toLowerCase():''
      if(wechatChannel==='decrypt' && source && injected) {
        if(!/^[0-9a-f]{64}$/.test(injected)) throw Error('数据库密钥必须是 64 位十六进制字符')
        source.env={...source.env, DFH_WECHAT_DECRYPT_KEY: injected}
      }
      // If the user provided a one-shot custom data directory via the UI, merge it
      // into the source env for this run (overrides the persisted wechatDataDir).
      const injectedDir=typeof payload?.dataDir==='string'?payload.dataDir.trim():''
      if(wechatChannel==='decrypt' && source && injectedDir) {
        source.env={...source.env, DFH_WECHAT_DATA_DIR: injectedDir}
      }
      const current=new WechatManager({channel:wechatChannel,configurationError,source,origin:settings.serverUrl,
        boundOrigin:process.env.DFH_WECHAT_BUSINESS_ORIGIN,boundAccount:process.env.DFH_WECHAT_BUSINESS_ACCOUNT,
        userDataPath:app.getPath('userData'),key:collectionKey,
        fetch:businessSession.fetch.bind(businessSession),emit:view=>{
          if(manager===current && mainWindow && !mainWindow.isDestroyed()) mainWindow.webContents.send('desktop:wechat:event',view)
        }})
      manager=current
      try { await current.start() } catch(error) { if(manager===current) await stopWechat(); throw error }
    }
    return wechatStatus()
  })
}

// Persist a user-entered WeChat data directory so it survives restarts.
ipcMain.handle('desktop:wechat:saveDir', async (event, dir) => {
  if(!isMain(event)) throw Error('无效页面')
  const trimmed = typeof dir === 'string' ? dir.trim() : ''
  settings = await writeSettings(app.getPath('userData'), settings.serverUrl, trimmed)
  return { ok: true, wechatDataDir: settings.wechatDataDir }
})

ipcMain.handle('desktop:settings:get', event => {
  if (!isSetup(event)) throw new Error('无效页面')
  return settings
})
ipcMain.handle('desktop:settings:connect', async (event, value) => {
  if (!isSetup(event)) throw new Error('无效页面')
  try {
    const serverUrl = normalizeServerUrl(value)
    const response = await session.defaultSession.fetch(serverUrl + '/health', { signal: AbortSignal.timeout(8000), redirect: 'error' })
    if (!response.ok || !(response.headers.get('content-type') || '').includes('application/json')) {
      throw new Error('该地址未提供有效的业务服务 /health 接口，请核对服务器部署')
    }
    const health = await response.json()
    if (health?.data?.status !== 'ok' || health?.data?.service !== 'dafuhao-rebuild-api') {
      throw new Error('该地址不是当前项目的业务服务器，请核对 /health 响应')
    }
    settings = await writeSettings(app.getPath('userData'), serverUrl, settings.wechatDataDir)
    await openBusinessWindow()
    return { ok: true }
  } catch (error) {
    return { ok: false, message: error.name === 'TimeoutError' ? '连接超时，请检查网络和服务器地址' : error.message }
  }
})

const locked = app.requestSingleInstanceLock()
if (!locked) app.quit()
else {
  app.on('second-instance', () => {
    const window = settingsWindow || mainWindow
    if (window) { if (window.isMinimized()) window.restore(); window.show(); window.focus() }
  })
  app.whenReady().then(async () => {
    setupTray()
    settings = await readSettings(app.getPath('userData'), defaults.serverUrl)
    Menu.setApplicationMenu(Menu.buildFromTemplate([
      { label: '客户端', submenu: [
        { label: '服务器设置', click: showSettings },
        { id: 'desktop-logout', label: '退出登录', click: () => logoutBusiness() },
        { type: 'separator' }, { role: 'quit', label: '退出' }
      ] },
      { label: '编辑', submenu: [{ role: 'undo', label: '撤销' }, { role: 'redo', label: '重做' }, { type: 'separator' }, { role: 'cut', label: '剪切' }, { role: 'copy', label: '复制' }, { role: 'paste', label: '粘贴' }, { role: 'selectAll', label: '全选' }] },
      { label: '视图', submenu: [{ role: 'reload', label: '刷新' }, { role: 'resetZoom', label: '实际大小' }, { role: 'zoomIn', label: '放大' }, { role: 'zoomOut', label: '缩小' }, { role: 'togglefullscreen', label: '全屏' }, ...(!app.isPackaged ? [{ role: 'toggleDevTools', label: '开发工具' }] : [])] }
    ]))
    if (settings.serverUrl) await openBusinessWindow()
    else showSettings()
  }).catch(error => { dialog.showErrorBox('客户端启动失败', error.message); app.quit() })
}
app.on('before-quit', event => {
  if (quitting) return
  event.preventDefault(); quitting = true
  void stopWechat().finally(() => app.quit())
})
app.on('window-all-closed', () => { if (!quitting) app.quit() })
