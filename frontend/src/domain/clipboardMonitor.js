/** Browser clipboard lifecycle, with every async read bound to its original intake context. */
export function createClipboardMonitor({ readText, context, ready, accept, state }) {
  let epoch = 0, enabled = false, reading = false, previous = ''
  const snapshot = () => JSON.stringify(context())
  const current = token => enabled && epoch === token
  function stop(message = '已停用剪贴板监控') {
    epoch++; enabled = false
    state({ enabled, message })
  }
  async function start() {
    const token = ++epoch, origin = snapshot()
    enabled = false; state({ enabled, message: '正在连接剪贴板…', connecting: true })
    try {
      const text = String(await readText()).trim()
      if (epoch !== token) return false
      if (snapshot() !== origin) { stop('接收归属已切换，请重新开启监听'); return false }
      previous = text; enabled = true
      state({ enabled, message: '已启用剪贴板监控' })
      return true
    } catch (error) {
      if (epoch === token) state({ enabled: false, message: error?.code === 'CLIPBOARD_UNAVAILABLE' ? '当前浏览器不支持读取剪贴板' : '请允许剪贴板读取权限' })
      return false
    }
  }
  async function poll() {
    if (!enabled || reading || !ready()) return
    const token = epoch, origin = snapshot()
    reading = true
    try {
      const text = String(await readText()).trim()
      if (!current(token) || !ready()) return
      if (snapshot() !== origin) {
        previous = text; state({ enabled, message: '接收归属已切换，本次读取已忽略，请核对原文后录入' }); return
      }
      if (!text || text === previous) return
      previous = text
      state({ enabled, message: '检测到剪贴板内容，正在加入队列…' })
      await accept(text, () => current(token) && snapshot() === origin)
      if (current(token) && snapshot() === origin) state({ enabled, message: '已启用剪贴板监控' })
    } catch { /* Browser focus/permission can temporarily prevent reads; no retry submission is made. */ }
    finally { reading = false }
  }
  return { start, stop, poll, get enabled() { return enabled } }
}
