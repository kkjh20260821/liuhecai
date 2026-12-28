import { createRouter, createWebHistory } from 'vue-router'
import { api, onMembershipExpiry } from './api'
import { clearAccount, identity, setAccount } from './state/account'
import { membershipAccessRedirect } from './domain/membershipAccess'
import { businessAccessRedirect } from './domain/businessAccess'
import { WECHAT_WORKSPACE_PATH, openWechatWorkspace, workspaceMobileRedirect } from './domain/wechatWorkspaceEntry'
import { showWorkspaceEntryNotice } from './state/wechatWorkspaceEntry'
import { ADMIN_PATH, LEDGER_PATH } from './domain/adminPaths'

// Keep the initial business shell light. Route views (especially the admin
// workbench and its editors) are loaded only when the corresponding route is
// opened instead of being included in every user's first-page bundle.
const LoginView = () => import('./views/LoginView.vue')
const AppShell = () => import('./views/AppShell.vue')
const DashboardView = () => import('./views/DashboardView.vue')
const SalesView = () => import('./views/SalesView.vue')
const SalesFormView = () => import('./views/SalesFormView.vue')
const BetDetailsView = () => import('./views/BetDetailsView.vue')
const IssuesView = () => import('./views/IssuesView.vue')
const DownloadView = () => import('./views/DownloadView.vue')
const FeedbackView = () => import('./views/FeedbackView.vue')
const AccountView = () => import('./views/AccountView.vue')
const RewardsView = () => import('./views/RewardsView.vue')
const TutorialsView = () => import('./views/TutorialsView.vue')
const WechatBindView = () => import('./views/WechatBindView.vue')
const WechatQrView = () => import('./views/WechatQrView.vue')
const WechatInboxView = () => import('./views/WechatInboxView.vue')
const AdminLoginView = () => import('./views/AdminLoginView.vue')
const AdminView = () => import('./views/AdminView.vue')
const TrialExpiredView = () => import('./views/TrialExpiredView.vue')

const routes = [
  { path: '/login', component: LoginView, meta: { public: true } },
  { path: '/wechat-bind', component: WechatBindView, meta: { public: true } },
  { path: '/trial-expired', component: TrialExpiredView },
  { path: '/', component: AppShell, children: [{ path: '', component: DashboardView }] },
  { path: '/sales', component: AppShell, children: [{ path: '', component: SalesView }] },
  { path: '/sales/add', component: AppShell, children: [{ path: '', component: SalesFormView }] },
  { path: '/sales/manager-replenishment/edit', component: AppShell, children: [{ path: '', component: SalesFormView, props: { manager: true } }] },
  { path: '/bet-details', component: AppShell, children: [{ path: '', component: BetDetailsView }] },
  { path: '/issues', component: AppShell, children: [{ path: '', component: IssuesView }] },
  { path: '/download', component: DownloadView },
  { path: '/feedback', component: AppShell, children: [{ path: '', component: FeedbackView }] },
  { path: '/subscription', component: AppShell, children: [{ path: '', component: AccountView, props: { page: 'subscription' } }] },
  { path: '/devices', component: AppShell, children: [{ path: '', component: AccountView, props: { page: 'devices' } }] },
  { path: '/tutorials', component: AppShell, children: [{ path: '', component: TutorialsView }] },
  { path: '/rewards', component: AppShell, children: [{ path: '', component: RewardsView }] },
  { path: '/wechat-qr', component: AppShell, children: [{ path: '', component: WechatQrView }], meta: { requiredPermission: 'WECHAT_AUTOMATION' } },
  { path: '/wechat-inbox', component: AppShell, children: [{ path: '', component: WechatInboxView }], meta: { requiredPermission: 'WECHAT_AUTOMATION' } },
  { path: WECHAT_WORKSPACE_PATH, name: 'wechat-auto-prototype', component: AppShell, meta: { requiredPermission: 'WECHAT_AUTOMATION' } },
  { path: `${ADMIN_PATH}/login`, component: AdminLoginView, props: { mode: 'admin' }, meta: { public: true } },
  { path: ADMIN_PATH, component: AdminView, props: { mode: 'admin' } },
  { path: `${LEDGER_PATH}/login`, component: AdminLoginView, props: { mode: 'ledger' }, meta: { public: true } },
  { path: LEDGER_PATH, component: AdminView, props: { mode: 'ledger' } },
  { path: `${LEDGER_PATH}/view`, component: AdminView, props: { mode: 'accounting' } },
  { path: '/banks/add', redirect: '/rewards' },
  { path: '/zodiac-config/:pathMatch(.*)*', redirect: '/' },
  { path: '/admin/:pathMatch(.*)*', redirect: '/' },
  { path: '/:pathMatch(.*)*', redirect: '/' }
]
const router = createRouter({ history: createWebHistory(), routes, scrollBehavior: () => ({ top: 0 }) })
let navigationGeneration = 0
router.beforeEach(async (to, from) => {
  const navigation = ++navigationGeneration
  const workspaceEntry = to.path === WECHAT_WORKSPACE_PATH
  if (workspaceEntry) {
    const mobile = workspaceMobileRedirect(to, from)
    if (mobile) return mobile
    if (!window.dafuhaoDesktop) return { path: '/', query: to.query.mobile === '1' ? { mobile: '1' } : {} }
  }
  if (from.query.mobile === '1' && to.query.mobile === undefined) return { path: to.path, query: { ...to.query, mobile: '1' }, hash: to.hash, replace: true }
  if (to.meta.public) return true
  if ([ADMIN_PATH, LEDGER_PATH, `${LEDGER_PATH}/view`].includes(to.path.replace(/\/$/, ''))) {
    try { await api.get(to.path.endsWith('/view')?'/api/accounting-access/public/session':'/api/admin/session');return true }
    catch (_) {return to.path.replace(/\/$/, '') === ADMIN_PATH ?`${ADMIN_PATH}/login`:`${LEDGER_PATH}/login`}
  }
  try { const data = await api.get('/api/auth/me'); if (navigation !== navigationGeneration) return false; setAccount(data.account);
    const membershipRedirect = membershipAccessRedirect(to, data.account)
    if (membershipRedirect) return membershipRedirect
    const accessRedirect = businessAccessRedirect(to, data.account)
    if (accessRedirect) return accessRedirect
    if (workspaceEntry) {
      try { await openWechatWorkspace(window.dafuhaoDesktop) }
      catch (error) { showWorkspaceEntryNotice(error instanceof Error ? error.message : '工作台打开失败') }
      // Existing local routes are mostly unnamed. During an async initial
      // navigation Vue Router can expose an empty `matched` array, so retain
      // a non-root origin by path as well; only a true initial workspace entry
      // should fall back to the home page.
      const browserOrigin = window.location.pathname || '/'
      const hasExistingOrigin = from.matched.length > 0 || (from.path !== '/' && from.fullPath !== '/') || (browserOrigin !== '/' && browserOrigin !== WECHAT_WORKSPACE_PATH)
      return hasExistingOrigin ? false : { path: '/' }
    }
    return true }
  catch (error) {
    if (navigation !== navigationGeneration) return false
    if (error.payload?.code === 'AUTH_CONTEXT_CHANGED') return false
    if (error.payload?.code === 'ADMIN_DOMAIN_FORBIDDEN') {
      if (from.path !== '/login') showWorkspaceEntryNotice('账户密码错误', '登录失败')
      throw error
    }
    if (error.status !== 401) {
      const origin = identity.account
      if (from.path !== '/login' || !from.matched.length) showWorkspaceEntryNotice('暂时无法确认登录状态，请检查网络或稍后重试', '页面打开失败', {
        label: '重试打开', run: () => identity.account === origin && router.currentRoute.value.fullPath === from.fullPath ? router.push(to.fullPath).catch(() => {}) : undefined
      })
      throw error
    }
    const browserMobile = new URL(window.location.href, window.location.origin).searchParams.get('mobile') === '1'
    const mobileContext = to.query.mobile === '1' || from.query.mobile === '1' || browserMobile
    const redirect = mobileContext && to.query.mobile !== '1'
      ? router.resolve({ path: to.path, query: { ...to.query, mobile: '1' }, hash: to.hash }).fullPath
      : to.fullPath
    clearAccount(); return { path: '/login', query: { redirect, ...(mobileContext ? { mobile: '1' } : {}) } }
  }
})
let expiryCheck = null
onMembershipExpiry(({ accountId }) => {
  const origin = identity.account
  const isBusinessRoute = () => !router.currentRoute.value.meta.public && ![ADMIN_PATH, LEDGER_PATH, `${LEDGER_PATH}/view`].includes(router.currentRoute.value.path.replace(/\/$/, ''))
  if (expiryCheck || !accountId || accountId !== origin?.id || !isBusinessRoute()) return
  // The local code can also describe an expired invited account. Confirm the
  // signed-in identity before redirecting, and discard results after switching.
  expiryCheck = api.get('/api/auth/me').then(async ({ account }) => {
    if (identity.account !== origin || account.id !== accountId || !isBusinessRoute()) return
    setAccount(account)
    const redirect = membershipAccessRedirect(router.currentRoute.value, account)
    if (redirect) await router.replace(redirect)
  }).catch(() => {}).finally(() => { expiryCheck = null })
})
export default router
