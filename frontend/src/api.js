import { identity } from './state/account'
import { decodeApiResponse } from './domain/apiResponse'
import { normalizeAuthMe } from './domain/authEntry'
import { createClientDiagnostics } from './domain/clientDiagnostics'
import { isBusinessMutation, publishBusinessRefresh } from './domain/businessRefresh'
const API_BASE = import.meta.env.VITE_API_BASE || ''
let membershipExpiryHandler = null
const diagnostics = createClientDiagnostics({ getAccount: () => identity.account })
export function onMembershipExpiry(handler) { membershipExpiryHandler = handler }
export function installClientDiagnostics() { return diagnostics.install() }
async function request(path, options = {}) {
  const accountId = identity.account?.id
  const method = (options.method || 'GET').toUpperCase()
  const started = globalThis.performance?.now?.() ?? Date.now()
  let status = 0
  const duration = () => Math.max(0, Math.round((globalThis.performance?.now?.() ?? Date.now()) - started))
  const headers = { Accept: 'application/json', ...(options.body ? { 'Content-Type': 'application/json' } : {}), ...(options.headers || {}) }
  try {
    const response = await fetch(`${API_BASE}${path}`, { credentials: 'include', ...options, headers })
    status = response.status
    const raw = await response.text()
    try {
      const data = normalizeAuthMe(path, decodeApiResponse(raw, response.status, response.ok))
      diagnostics.record({ path, method, status, durationMs: duration(), outcome: 'OK', accountId })
      if (accountId === identity.account?.id && isBusinessMutation(path, method)) publishBusinessRefresh()
      return data
    } catch (error) {
      if (['TRIAL_EXPIRED', 'MEMBERSHIP_EXPIRED'].includes(error.payload?.code)) membershipExpiryHandler?.({ accountId })
      diagnostics.record({ path, method, status, durationMs: duration(), outcome: response.ok ? (error.payload ? 'BUSINESS_ERROR' : 'INVALID_RESPONSE') : 'HTTP_ERROR', accountId })
      throw error
    }
  } catch (error) {
    if (!status) diagnostics.record({ path, method, status: 0, durationMs: duration(), outcome: options.signal?.aborted ? 'ABORTED' : 'NETWORK_ERROR', accountId })
    throw error
  }
}
export const api = {
  get: (path, options) => request(path, { method: 'GET', ...options }),
  post: (path, data, options = {}) => request(path, { method: 'POST', body: JSON.stringify(data ?? {}), ...options }),
  put: (path, data, options = {}) => request(path, { method: 'PUT', body: JSON.stringify(data ?? {}), ...options }),
  patch: (path, data, options = {}) => request(path, { method: 'PATCH', body: JSON.stringify(data ?? {}), ...options }),
  delete: (path, options = {}) => request(path, { method: 'DELETE', ...options }),
  request
}
