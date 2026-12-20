// Current published guard: index-DjsMS4mC.js; evidence/membership-access-index.json.
export function membershipAccessRedirect(to, account) {
  const path = to.path.replace(/\/+$/, '') || '/'
  const mobile = to.query?.mobile === '1' ? { mobile: '1' } : {}
  if (account?.trialExpired) {
    if (path === '/feedback' || (path === '/rewards' && to.query?.tab !== 'rebates')) return null
    return { path: '/rewards', query: { tab: 'rewards', ...mobile }, replace: true }
  }
  return path === '/trial-expired' ? { path: '/', query: mobile, replace: true } : null
}
