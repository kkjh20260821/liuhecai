const { contextBridge, ipcRenderer } = require('electron')
const invokeWechat = (method, ...args) => ipcRenderer.invoke(`desktop:wechat:${method}`, ...args).catch(error => {
  throw new Error(String(error?.message || '微信连接失败').replace(/^Error invoking remote method '[^']+': (?:Error: )?/, ''))
})

if (process.isMainFrame) {
  contextBridge.exposeInMainWorld('dafuhaoClient', {
    getInfo: () => ipcRenderer.invoke('desktop:info'),
    openServerSettings: () => ipcRenderer.invoke('desktop:settings:open'),
    logout: () => ipcRenderer.invoke('desktop:auth:logout'),
    wechat: Object.freeze({
      status: () => invokeWechat('status'),
      start: payload => invokeWechat('start', payload),
      pause: () => invokeWechat('pause'),
      resume: () => invokeWechat('resume'),
      onOpen: callback => { ipcRenderer.on('desktop:wechat:open', () => callback()) },
      onEvent: callback => {
        if (typeof callback !== 'function') return () => {}
        const handler = (_event, value) => callback(value)
        ipcRenderer.on('desktop:wechat:event', handler)
        return () => ipcRenderer.removeListener('desktop:wechat:event', handler)
      },
      stop: () => invokeWechat('stop'),
      saveDir: dir => ipcRenderer.invoke('desktop:wechat:saveDir', dir).catch(error => {
        throw new Error(String(error?.message || '保存失败').replace(/^Error invoking remote method '[^']+': (?:Error: )?/, ''))
      }),
      // 枚举本机微信账号列表（供全自动多账号选择弹框使用）
      listAccounts: () => invokeWechat('listAccounts'),
      // 全自动（方案3 本机监听）辅助接口
      detectWechatPath: () => invokeWechat('detectPath'),
      checkHookTools: () => invokeWechat('checkHookTools'),
      onHookLog: callback => {
        if (typeof callback !== 'function') return () => {}
        const handler = (_event, value) => callback(value)
        ipcRenderer.on('desktop:wechat:hook-log', handler)
        return () => ipcRenderer.removeListener('desktop:wechat:hook-log', handler)
      },
      // 3.0.83: Binding view APIs
      readLocalBindingView: () => invokeWechat('readLocalBindingView'),
      onLocalBindingViewChanged: callback => {
        if (typeof callback !== 'function') return () => {}
        const handler = (_event, view) => callback(view)
        ipcRenderer.on('desktop:wechat:local-binding-view-changed', handler)
        return () => ipcRenderer.removeListener('desktop:wechat:local-binding-view-changed', handler)
      }
    })
  })
  contextBridge.exposeInMainWorld('dafuhaoSetup', {
    getSettings: () => ipcRenderer.invoke('desktop:settings:get'),
    connect: serverUrl => ipcRenderer.invoke('desktop:settings:connect', serverUrl)
  })
}
