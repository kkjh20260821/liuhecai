const keyFor = accountId => `dfh:sales-preferences:v1:${encodeURIComponent(accountId)}`

export function readSalesPreference(accountId, name) {
  if (!accountId) return true
  try {
    const value = JSON.parse(localStorage.getItem(keyFor(accountId)) || '{}')
    return value && typeof value === 'object' && !Array.isArray(value) ? value[name] !== false : true
  } catch { return true }
}

export function writeSalesPreference(accountId, name, value) {
  if (!accountId) return
  try {
    const previous = JSON.parse(localStorage.getItem(keyFor(accountId)) || '{}')
    localStorage.setItem(keyFor(accountId), JSON.stringify({ ...(previous && typeof previous === 'object' && !Array.isArray(previous) ? previous : {}), [name]: value === true }))
  } catch { /* Unavailable storage must not prevent intake or preference changes in this page. */ }
}
