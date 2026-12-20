import { streamRetryDelay } from './streamRetry.js'
// The source UI consumes event names and IDs, then rereads authorized JSON views.
export function connectFeedbackStream(url, { onChange, onState, onAuthError, changeEvent = 'feedback-changed', random = Math.random }) {
  let stopped = false, terminal = false, controller, retryTimer, watchdog, retry = 1000
  function stop() {
    stopped = true
    clearTimeout(retryTimer); clearTimeout(watchdog); controller?.abort()
    window.removeEventListener('online', online)
  }
  function expired(status = 401) {
    terminal = true
    clearTimeout(retryTimer)
    controller?.abort()
    const error = new Error('登录已失效，请重新登录'); error.status = status
    onAuthError(error)
  }
  function touch() { clearTimeout(watchdog); watchdog = setTimeout(() => controller?.abort(), 65000) }
  function schedule(base) {
    if (stopped || terminal || controller) return
    clearTimeout(retryTimer)
    retryTimer = setTimeout(connect, streamRetryDelay(base, random))
  }
  async function connect() {
    if (stopped || terminal || controller) return
    retryTimer = null
    controller = new AbortController()
    let reader
    try {
      touch()
      const response = await fetch(url, { credentials: 'include', cache: 'no-store', headers: { Accept: 'text/event-stream' }, signal: controller.signal })
      if (response.status === 401 || response.status === 403) { expired(response.status); return }
      if (!response.ok || !response.headers.get('content-type')?.includes('text/event-stream') || !response.body) throw new Error('事件连接不可用')
      reader = response.body.getReader()
      const decoder = new TextDecoder()
      let buffer = '', event = '', id = '', lastId = null
      while (!stopped && !terminal) {
        const { value, done } = await reader.read()
        if (done) break
        touch()
        buffer += decoder.decode(value, { stream: true })
        let end
        while ((end = buffer.indexOf('\n')) !== -1) {
          const line = buffer.slice(0, end).replace(/\r$/, ''); buffer = buffer.slice(end + 1)
          if (line.length > 8192) throw new Error('事件行过长')
          if (!line) {
            if (event === 'auth-expired') { expired(); return }
            if (event === 'ready' || event === changeEvent) {
              retry = 1000; onState('connected')
              if (!id || id !== lastId) { lastId = id; onChange() }
            }
            event = ''; id = ''
          } else if (line.startsWith('event:')) event = line.slice(6).trim()
          else if (line.startsWith('id:')) id = line.slice(3).trim()
        }
        if (buffer.length > 8192) throw new Error('事件行过长')
      }
    } catch (_) {
      // The same bounded retry handles network loss, invalid responses and stalled reads.
    } finally {
      clearTimeout(watchdog)
      await reader?.cancel().catch(() => {})
      reader?.releaseLock()
      controller?.abort()
      controller = undefined
      if (!stopped && !terminal) {
        onState('reconnecting')
        schedule(retry); retry = Math.min(retry * 2, 30000)
      }
    }
  }
  function online() {
    schedule(1000)
  }
  window.addEventListener('online', online)
  onState('connecting'); connect()
  return stop
}
