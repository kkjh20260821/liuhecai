const object = value => value !== null && typeof value === 'object' && !Array.isArray(value)
const nonempty = value => typeof value === 'string' && value.trim().length > 0

export function normalizeAuthMe(path, data) {
  if (path !== '/api/auth/me' || !object(data) || Object.hasOwn(data, 'account')) return data
  if (Object.hasOwn(data, 'id') || Object.hasOwn(data, 'username') || Object.hasOwn(data, 'login')) return { account: data }
  return data
}

export function accessUsername(payload) {
  if (!object(payload) || !nonempty(payload.username) || payload.accepted === false) throw new Error('入口验证响应不完整，请重新验证')
  return payload.username.trim()
}

export function authenticatedAccount(payload) {
  const account = payload?.account
  if (!object(account) || !((nonempty(account.id)) || (Number.isSafeInteger(account.id) && account.id >= 0)) ||
      !nonempty(account.login || account.username) || !Array.isArray(account.roles) || account.roles.length === 0 || !account.roles.every(nonempty) ||
      !Array.isArray(account.permissions) || !account.permissions.every(nonempty) || typeof account.trialExpired !== 'boolean' ||
      (account.login && account.username && account.login !== account.username)) throw new Error('登录身份响应不完整，请重新登录')
  return account
}

export function authEntryRequest(run, timeoutMs = 15000) {
  const controller = new AbortController()
  let rejectPending, settled = false
  const interruption = new Promise((_, reject) => { rejectPending = reject })
  const interrupt = (message, timeout = false) => {
    if (settled) return
    const error = new Error(message)
    error.cancelled = !timeout; error.timeout = timeout
    rejectPending(error)
    controller.abort()
  }
  const timer = setTimeout(() => interrupt('请求超时，请检查网络后重试', true), timeoutMs)
  const promise = Promise.race([Promise.resolve().then(() => {
    if (controller.signal.aborted) throw new Error('请求已取消')
    return run(controller.signal)
  }), interruption]).finally(() => { settled = true; clearTimeout(timer) })
  return { promise, cancel: () => interrupt('请求已取消') }
}
