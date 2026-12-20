const MAX_QUEUE = 50
const BATCH_SIZE = 20
const FLUSH_INTERVAL = 10000
const STORAGE_KEY = 'dfh.client-diagnostics-v1'
const MAX_AGE = 86400000

function traceId() {
  return globalThis.crypto?.randomUUID?.() || `dfh-${Date.now().toString(16)}-${Math.random().toString(16).slice(2)}`
}

function safeStorage(windowObject) {
  try { return windowObject?.localStorage || null } catch (_) { return null }
}

function storedEvent(value, now) {
  if (!value || typeof value !== 'object' || typeof value.traceId !== 'string' || !/^[A-Za-z0-9-]{16,80}$/.test(value.traceId) ||
      typeof value.outcome !== 'string' || !/^[A-Z0-9_:-]{1,64}$/.test(value.outcome) || typeof value.at !== 'string') return null
  const at = Date.parse(value.at)
  if (!Number.isFinite(at) || at > now() + 60000 || at < now() - MAX_AGE) return null
  const numeric = {}
  if (value.timings && typeof value.timings === 'object' && !Array.isArray(value.timings)) {
    for (const [key, raw] of Object.entries(value.timings).slice(0, 32)) {
      if (/^[A-Za-z0-9_]{1,32}$/.test(key) && Number.isFinite(raw) && raw >= 0 && raw <= 86400000) numeric[key] = Math.round(raw)
    }
  }
  return {
    traceId: value.traceId,
    route: routeTemplate(value.route),
    page: routeTemplate(value.page),
    method: typeof value.method === 'string' ? value.method.replace(/[^A-Za-z0-9_:-]/g, '').slice(0, 16) || 'UI' : 'UI',
    status: Number.isInteger(value.status) && value.status >= 0 && value.status <= 599 ? value.status : 0,
    durationMs: Number.isFinite(value.durationMs) ? Math.max(0, Math.min(86400000, Math.round(value.durationMs))) : 0,
    outcome: value.outcome,
    at: new Date(at).toISOString(),
    timings: numeric
  }
}

function loadQueue(storage, now) {
  if (!storage) return []
  try {
    const rows = JSON.parse(storage.getItem(STORAGE_KEY) || '[]')
    if (!Array.isArray(rows)) return []
    return rows.map(row => {
      const event = storedEvent(row?.event, now)
      return event && typeof row.accountId === 'string' ? { accountId: row.accountId, event } : null
    }).filter(Boolean).slice(-MAX_QUEUE)
  } catch (_) { return [] }
}

function routeTemplate(value) {
  if (typeof value !== 'string' || !value.startsWith('/')) return 'unknown'
  return value.split(/[?#]/, 1)[0]
    .replace(/\/[^/]*[0-9@%][^/]*/g, '/{id}')
    .replace(/[^a-zA-Z/_{}-]/g, '_')
    .slice(0, 160)
}

export function createClientDiagnostics({
  getAccount,
  fetchImpl = globalThis.fetch,
  windowObject = typeof window === 'undefined' ? null : window,
  now = () => Date.now(),
  setTimer = setTimeout,
  clearTimer = clearTimeout,
  makeTraceId = traceId,
  storage = safeStorage(windowObject)
}) {
  const queue = loadQueue(storage, now)
  let timer = null
  let sending = false
  let sentAt = 0

  function prune() {
    const cutoff = now() - MAX_AGE
    const future = now() + 60000
    for (let i = queue.length - 1; i >= 0; i--) {
      const at = Date.parse(queue[i].event.at)
      if (!Number.isFinite(at) || at < cutoff || at > future) queue.splice(i, 1)
    }
  }

  function persist() {
    if (!storage) return
    prune()
    try { storage.setItem(STORAGE_KEY, JSON.stringify(queue.slice(-MAX_QUEUE))) } catch (_) {}
  }

  function schedule() {
    if (timer !== null || !queue.length) return
    timer = setTimer(() => {
      timer = null
      void flush()
    }, Math.max(0, FLUSH_INTERVAL - (now() - sentAt)))
  }

  function record({ path, method, status, durationMs, outcome, accountId }) {
    if (!accountId || !getAccount?.() || getAccount().id !== accountId || path.startsWith('/api/diagnostics/')) return
    const at = new Date(now()).toISOString()
    queue.push({
      accountId,
      event: {
        traceId: makeTraceId(),
        route: routeTemplate(path),
        page: routeTemplate(windowObject?.location?.pathname || '/'),
        method: String(method || 'GET').toUpperCase().slice(0, 16),
        status: Number.isInteger(status) && status >= 0 && status <= 599 ? status : 0,
        durationMs: Math.max(0, Math.min(86400000, Math.round(Number(durationMs) || 0))),
        outcome: String(outcome || 'UNKNOWN').replace(/[^A-Z0-9_:-]/g, '_').slice(0, 64),
        at,
        timings: {}
      }
    })
    if (queue.length > MAX_QUEUE) queue.splice(0, queue.length - MAX_QUEUE)
    persist()
    if (outcome !== 'OK' || durationMs >= 1000) schedule()
  }

  async function flush() {
    prune()
    const account = getAccount?.()
    if (!account || sending || !queue.some(row => row.accountId === account.id) || typeof fetchImpl !== 'function') return
    if (now() - sentAt < FLUSH_INTERVAL) { schedule(); return }
    const batch = queue.filter(row => row.accountId === account.id).slice(0, BATCH_SIZE)
    if (!batch.length) return
    sending = true
    sentAt = now()
    try {
      const response = await fetchImpl('/api/diagnostics/client', {
        method: 'POST',
        credentials: 'include',
        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
        body: JSON.stringify({ events: batch.map(row => row.event) })
      })
      const payload = await response.json()
      const ids = new Set(Array.isArray(payload?.data?.acceptedEventIds) ? payload.data.acceptedEventIds : [])
      if (response.ok && String(payload?.code) === '0') {
        for (let i = queue.length - 1; i >= 0; i--) {
          const row = queue[i]
          const id = `${row.event.traceId}|${row.event.outcome}|${Date.parse(row.event.at)}`
          if (row.accountId === account.id && ids.has(id)) queue.splice(i, 1)
        }
        persist()
      }
    } catch (_) {
      // Telemetry is best-effort and must not affect the application request.
    } finally {
      sending = false
      if (queue.some(row => row.accountId === getAccount?.()?.id)) schedule()
    }
  }

  function runtimeEvent(outcome) {
    const accountId = getAccount?.()?.id
    if (accountId) record({ path: '/ui', method: 'UI', status: 0, durationMs: 0, outcome, accountId })
  }
  const onError = () => runtimeEvent('RUNTIME_ERROR')
  const onRejection = () => runtimeEvent('UNHANDLED_REJECTION')
  const onOnline = () => { sentAt = 0; void flush() }

  function install() {
    windowObject?.addEventListener?.('error', onError)
    windowObject?.addEventListener?.('unhandledrejection', onRejection)
    windowObject?.addEventListener?.('online', onOnline)
    return dispose
  }

  function dispose() {
      windowObject?.removeEventListener?.('error', onError)
      windowObject?.removeEventListener?.('unhandledrejection', onRejection)
      windowObject?.removeEventListener?.('online', onOnline)
      if (timer !== null) clearTimer(timer)
      timer = null
      persist()
  }

  return { record, flush, install, dispose, pendingCount: () => queue.length }
}
