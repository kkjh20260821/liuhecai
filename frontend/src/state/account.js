import { reactive } from 'vue'

export const identity = reactive({ account: null })

export function clearLegacyRememberedLogin() {
  try {
    for (const key of ['dfh-login-name', 'dfh.remembered-username', 'dfh.remembered-login', 'dfh.remembered-login-key']) localStorage.removeItem(key)
  } catch (_) {}
}

export function setAccount(account) {
  identity.account = account || null
}

export function clearAccount(forget = false) {
  identity.account = null
  try {
    localStorage.removeItem('dfh-user')
    if (forget) clearLegacyRememberedLogin()
  } catch (_) {}
}

export function safeLoginRedirect(value) {
  if (typeof value !== 'string' || !value.startsWith('/') || value.startsWith('//') || value.includes('\\')) return '/'
  const path = value.split(/[?#]/, 1)[0]
  return path === '/login' ? '/' : value
}
