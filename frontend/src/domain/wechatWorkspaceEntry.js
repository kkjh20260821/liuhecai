// Entry contract: index-DjsMS4mC.js Ao@58967 and route guard@94334.
// The local app has no multi-account-slot transport. Accept only explicit
// native context; never generate or recover a slot for the single-cookie API.
import { businessAccessRedirect } from './businessAccess'
export const WECHAT_WORKSPACE_PATH = '/wechat-auto-prototype'

export function workspaceAccessRedirect(account) {
  if (account?.trialExpired) return { path: '/rewards', query: { tab: 'rewards' } }
  return businessAccessRedirect({ path: WECHAT_WORKSPACE_PATH }, account)
}

export function workspaceMobileRedirect(to, from) {
  if (to.query.mobile === '1') return null
  let inherited = from.query.mobile === '1'
  const redirect = to.query.redirect
  if (!inherited && typeof redirect === 'string' && redirect.startsWith('/') && !redirect.startsWith('//')) {
    try { inherited = new URL(redirect, 'https://local.invalid').searchParams.get('mobile') === '1' } catch (_) {}
  }
  return inherited ? { path: to.path, query: { ...to.query, mobile: '1' }, hash: to.hash, replace: true } : null
}

export async function openWechatWorkspace(bridge) {
  if (!bridge?.embeddedAutomation || typeof bridge.openAutomationWorkspace !== 'function') {
    throw new Error('请更新 Windows 客户端后使用页面内工作台')
  }
  const accountSlot = bridge.automationContext?.accountSlot
  if (typeof accountSlot !== 'string' || accountSlot.trim() !== accountSlot || !/^[A-Za-z0-9_-]{1,32}$/.test(accountSlot)) {
    throw new Error('当前客户端未提供有效的账号上下文，请从客户端重新打开工作台。')
  }
  await bridge.openAutomationWorkspace({ accountSlot, embedded: true })
}
