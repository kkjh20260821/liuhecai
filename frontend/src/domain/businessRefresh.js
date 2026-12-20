export const BUSINESS_REFRESH_EVENT = 'dafuhao:wechat-business-changed'
export const BUSINESS_REFRESH_CHANNEL = 'dafuhao-wechat-business-changed'

export function createBusinessRefreshBridge(target, {createChannel, storage, now = Date.now, random = Math.random} = {}) {
  let channel
  function getChannel() {
    if (channel !== undefined) return channel
    try { channel = createChannel ? createChannel(BUSINESS_REFRESH_CHANNEL) : null } catch { channel = null }
    return channel
  }
  return {
    publish() {
      if (!target) return
      try { target.dispatchEvent(new Event(BUSINESS_REFRESH_EVENT)) } catch { /* A notification cannot invalidate a saved operation. */ }
      const bus = getChannel()
      if (bus) { try { bus.postMessage('refresh') } catch { /* Periodic signature checks remain active. */ } }
      else { try { storage?.setItem(BUSINESS_REFRESH_EVENT, `${now()}:${random()}`) } catch { /* Storage is optional. */ } }
    },
    subscribe(changed) {
      if (!target) return () => {}
      target.addEventListener(BUSINESS_REFRESH_EVENT, changed)
      const bus = getChannel(), onStorage = event => { if (event.key === BUSINESS_REFRESH_EVENT) changed() }
      if (bus) bus.addEventListener('message', changed)
      else target.addEventListener('storage', onStorage)
      let stopped = false
      return () => {
        if (stopped) return
        stopped = true; target.removeEventListener(BUSINESS_REFRESH_EVENT, changed)
        if (bus) bus.removeEventListener('message', changed)
        else target.removeEventListener('storage', onStorage)
      }
    }
  }
}

let bridge
function browserBridge() {
  if (typeof window === 'undefined') return
  return bridge ??= createBusinessRefreshBridge(window, {
    createChannel: name => typeof BroadcastChannel === 'undefined' ? null : new BroadcastChannel(name),
    storage: {setItem: (key, value) => window.localStorage.setItem(key, value)}
  })
}
export const publishBusinessRefresh = () => browserBridge()?.publish()
export const subscribeBusinessRefresh = changed => browserBridge()?.subscribe(changed) ?? (() => {})

export function isBusinessMutation(path, method) {
  if (!['POST', 'PUT', 'PATCH', 'DELETE'].includes(method)) return false
  const pathname = path.split('?')[0]
  if (/^\/api\/salespersons(?:\/[^/]+)?$/.test(pathname)) return true
  if (method === 'POST' && ['/api/bets/tema', '/api/bets/manual', '/api/bets/manual/combination', '/api/bets/tema/batch-delete'].includes(pathname)) return true
  return (method === 'DELETE' && /^\/api\/bets\/tema\/[^/]+(?:\/items\/[^/]+)?$/.test(pathname))
    || (method === 'PUT' && /^\/api\/bets\/tema\/[^/]+\/save-modification$/.test(pathname))
    || (method === 'POST' && /^\/api\/bets\/quick\/[^/]+\/insert-after$/.test(pathname))
}
