import { ADMIN_PATH } from './adminPaths'
export const BUSINESS_MODULE_ROUTES = [
  ['BUSINESS_DATA_CENTER', '/'], ['BUSINESS_SALESPERSONS', '/sales'],
  ['BUSINESS_ORDER_REVIEW', '/bet-details'], ['BUSINESS_ISSUES', '/issues'],
  ['BUSINESS_INVITES', '/rewards'], ['BUSINESS_ACCOUNT', '/subscription'], ['BUSINESS_DOWNLOAD', '/download']
]
const moduleByPath = Object.fromEntries(BUSINESS_MODULE_ROUTES.map(([permission, path]) => [path, permission]))
Object.assign(moduleByPath, {
  '/sales/add': 'BUSINESS_SALESPERSONS', '/sales/manager-replenishment/edit': 'BUSINESS_SALESPERSONS',
  '/wechat-auto-prototype': 'BUSINESS_SALESPERSONS', '/wechat-qr': 'BUSINESS_SALESPERSONS', '/wechat-inbox': 'BUSINESS_SALESPERSONS', '/devices': 'BUSINESS_ACCOUNT', '/tutorials': 'BUSINESS_ACCOUNT'
})
const normalizedPath = path => path.replace(/\/+$/, '') || '/'
export function restrictedAdministrator(account) { return account?.roles?.includes('ADMIN') && !account.roles.includes('SUPER_ADMIN') }
export function hasBusinessModule(account, permission) { return !restrictedAdministrator(account) || account.permissions?.includes(permission) === true }
export function businessAccessFailure(path, account) {
  path = normalizedPath(path)
  const feature = { '/bet-details': 'ORDER_REVIEW', '/wechat-auto-prototype': 'WECHAT_AUTOMATION', '/wechat-qr': 'WECHAT_AUTOMATION', '/wechat-inbox': 'WECHAT_AUTOMATION' }[path]
  if (feature && !account?.permissions?.includes(feature)) return { kind: 'feature', required: feature }
  if (path === '/issues' && !account?.roles?.some(role => ['SUPER_ADMIN', 'BOSS'].includes(role))) return { kind: 'role', required: 'SUPER_ADMIN,BOSS' }
  const permission = moduleByPath[path]
  if (permission && !hasBusinessModule(account, permission)) return { kind: 'module', required: permission }
  return null
}
export function canAccessBusiness(path, account) { return !businessAccessFailure(path, account) }
export function firstBusinessPath(account) {
  return BUSINESS_MODULE_ROUTES.find(([, path]) => canAccessBusiness(path, account))?.[1] || ADMIN_PATH
}
export function businessAccessRedirect(to, account) {
  const failure = businessAccessFailure(to.path, account)
  if (!failure) return null
  // The published fallback checks module flags only. Also check the candidate's
  // feature/role gates to avoid home <-> details/issues loops with inconsistent grants.
  const query = { ...(failure.kind !== 'module' ? { forbidden: failure.required } : {}), ...(to.query?.mobile === '1' ? { mobile: '1' } : {}) }
  return { path: firstBusinessPath(account), ...(Object.keys(query).length ? { query } : {}), replace: true }
}
