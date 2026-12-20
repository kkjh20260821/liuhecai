export function safeDomainRedirect(value) {
  if (typeof value !== 'string') return null
  try {
    const target = new URL(value)
    return target.protocol === 'https:' && !target.username && !target.password ? target.href : null
  } catch { return null }
}
