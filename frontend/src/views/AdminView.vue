<script setup>
import { createRequestId } from '../domain/requestId'
import { computed, defineAsyncComponent, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { api } from '../api'
import AccountingAccessView from '../components/AccountingAccessView.vue'
import FeedbackCenter from '../components/FeedbackCenter.vue'
const AdminInvites = defineAsyncComponent(() => import('../components/AdminInvites.vue'))
import AnnouncementAdmin from '../components/AnnouncementAdmin.vue'
import AnnouncementHost from '../components/AnnouncementHost.vue'
import AdminAudit from '../components/AdminAudit.vue'
import AdminPasswordDialog from '../components/AdminPasswordDialog.vue'
const AdminOrderTraceView = defineAsyncComponent(() => import('../components/AdminOrderTraceView.vue'))
const AdminDailyTaskActivity = defineAsyncComponent(() => import('../components/AdminDailyTaskActivity.vue'))
const AdminCurrentDocuments = defineAsyncComponent(() => import('../components/AdminCurrentDocuments.vue'))
const AdminMembers = defineAsyncComponent(() => import('../components/AdminMembers.vue'))
const AdminPlans = defineAsyncComponent(() => import('../components/AdminPlans.vue'))
const AdminZodiac = defineAsyncComponent(() => import('../components/AdminZodiac.vue'))
const AdminRoles = defineAsyncComponent(() => import('../components/AdminRoles.vue'))
const AdminParserRules = defineAsyncComponent(() => import('../components/AdminParserRules.vue'))
const AdminRegressionCases = defineAsyncComponent(() => import('../components/AdminRegressionCases.vue'))
const AdminSecurityConfig = defineAsyncComponent(() => import('../components/AdminSecurityConfig.vue'))
const AdminResourceMonitor = defineAsyncComponent(() => import('../components/AdminResourceMonitor.vue'))
const AdminLotterySources = defineAsyncComponent(() => import('../components/AdminLotterySources.vue'))
const AdminLotteryManual = defineAsyncComponent(() => import('../components/AdminLotteryManual.vue'))

const props = defineProps({ mode: { type: String, default: 'admin' } })
const router = useRouter()
const active = ref('overview')
const loading = ref(false)
const error = ref('')
const notice = ref('')
const overview = ref(null)
const runtimeStatus = ref(null)
const orderStatistics = ref(null)
const statsLottery = ref('ALL')
const orderTraceOpen = ref(false)
const orderDailyOpen = ref(false)
const orderHistoryOpen = ref(false)
const issueOverview = ref(null)
const moduleSnapshot = ref(null)
const auditPanel = ref(null)
const members = ref({ items: [], total: 0, page: 1, pageSize: 20 })
const payments = ref({ items: [], total: 0, page: 1, pageSize: 20, grossAmount: '0.00', debitAmount: '0.00', netAmount: '0.00' })
const memberKeyword = ref('')
const paymentKeyword = ref('')
const paymentOrderNo = ref('')
const paymentMemberKeyword = ref('')
const paymentParentKeyword = ref('')
const paymentPayerKeyword = ref('')
const paymentPlanCode = ref('')
const paymentStatus = ref('')
const paymentType = ref('')
const paymentChannel = ref('')
const selectedMember = ref(null)
const amount = ref('')
const remark = ref('')
const busyAction = ref(false)
const walletConfirmation = ref(null)
const scopes = ref([])
const ledgerSession = ref(null)
const grantsPanel = ref(null)
const feedbackPanel = ref(null)
const announcementPanel = ref(null)
const accountPanel = ref(null), invitesBusy = ref(false)
const memberPanel = ref(null)
const memberBusy = ref(false)
const plansPanel = ref(null)
const plansBusy = ref(false)
const zodiacPanel = ref(null), zodiacBusy = ref(false)
const rolesPanel = ref(null), rolesBusy = ref(false)
const parserPanel = ref(null), parserBusy = ref(false)
const regressionPanel = ref(null), regressionBusy = ref(false)
const securityPanel = ref(null), securityBusy = ref(false)
const resourcePanel = ref(null)
const lotterySourcesPanel = ref(null), lotterySourcesBusy = ref(false)
const lotteryManualPanel = ref(null), lotteryManualBusy = ref(false)
const adminSession = ref(null)
const passwordOpen = ref(false), passwordAccount = ref(''), passwordRevoked = ref(false)
const sessionKey = computed(() => `${props.mode}:${adminSession.value?.id || adminSession.value?.username || ''}`)
const navigationBlocked = computed(() => passwordOpen.value || memberBusy.value || plansBusy.value || zodiacBusy.value || rolesBusy.value || invitesBusy.value || parserBusy.value || regressionBusy.value || securityBusy.value || lotterySourcesBusy.value || lotteryManualBusy.value || busyAction.value || !!walletConfirmation.value)
const paymentDates = ref({ startDate: '', endDate: '', minAmount: '', maxAmount: '', sortBy: 'createdAt', sortDirection: 'desc' })
let loadSequence = 0
let adminIssueStream = null
const modules = [
  ['overview', '数据总览'], ['data-center', '数据中心'], ['order-statistics', '订单统计'], ['members', '会员管理'],
  ['announcements', '公告管理'], ['feedback', '意见反馈'], ['invites', '邀请代理'], ['plans', '套餐管理'],
  ['payments', '资金汇总'], ['issues', '开奖管理'], ['wechat-config', '微信配置'], ['security-config', '安全配置'],
  ['data-management', '数据管理'], ['parser-rules', '规则配置'], ['regression-cases', '回归案例'], ['zodiac', '生肖配置'],
  ['roles', '角色管理'], ['system-config', '系统配置'], ['audit', '操作审计']
]
const headings = computed(() => ({ ...Object.fromEntries(modules), payments: financeOnly.value ? '充值汇总' : '资金汇总', 'accounting-access': '临时查账授权' }))
const financialModules = new Set(['overview', 'members', 'payments'])
const financeOnly = computed(() => props.mode !== 'admin')
const readonly = computed(() => props.mode === 'accounting')
const canWriteLedger = computed(() => !readonly.value && adminSession.value?.roles?.includes('SUPER_ADMIN'))
const readApiBase = computed(() => readonly.value ? '/api/accounting-access/public' : '/api/admin')
const scopeMap = { overview: 'OVERVIEW', members: 'MEMBERS', payments: 'PAYMENTS' }
const adminPermissions = { overview: 'ADMIN_OVERVIEW', 'data-center': 'ADMIN_DATA_CENTER', members: 'ADMIN_MEMBERS', invites: 'ADMIN_INVITES', plans: 'ADMIN_PLANS', payments: 'ADMIN_PAYMENTS', issues: 'ADMIN_ISSUES', audit: 'ADMIN_AUDIT' }
const moduleIcons = { overview: '⌂', 'data-center': '▦', 'order-statistics': '率', members: '◎', announcements: '告', feedback: '信', invites: '＋', plans: '◇', payments: '¥', issues: '◉', 'wechat-config': '微', 'security-config': '盾', 'data-management': '▤', 'parser-rules': '析', 'regression-cases': '例', zodiac: '龙', roles: '♙', 'system-config': '⚙', audit: '≡' }
function canOpenAdminModule(key) {
  if (readonly.value) return true
  if (!adminSession.value) return false
  if (adminSession.value.roles?.includes('SUPER_ADMIN') || key === 'feedback') return true
  return !!adminPermissions[key] && adminSession.value.permissions?.includes(adminPermissions[key])
}
const visibleModules = computed(() => {
  const items = modules.filter(([key]) => (!financeOnly.value || financialModules.has(key)) && (!readonly.value || scopes.value.includes(scopeMap[key])) && canOpenAdminModule(key))
    .map(([key, title]) => [key, key === 'payments' && financeOnly.value ? '充值汇总' : title])
  if (props.mode === 'ledger' && canWriteLedger.value) items.push(['accounting-access', '临时查账授权'])
  return items
})
const pageCount = computed(() => Math.max(1, Math.ceil((payments.value.total || 0) / (payments.value.pageSize || 20))))
const memberPageCount = computed(() => Math.max(1, Math.ceil(members.value.total / members.value.pageSize)))

function queryString(values) {
  const params = new URLSearchParams()
  for (const [key, value] of Object.entries(values)) if (String(value ?? '').trim() !== '') params.set(key, value)
  return params.toString()
}

async function load() {
  if (memberBusy.value || plansBusy.value || zodiacBusy.value || rolesBusy.value || invitesBusy.value || parserBusy.value || regressionBusy.value || securityBusy.value || lotterySourcesBusy.value || lotteryManualBusy.value) return
  const sequence = ++loadSequence
  let module = active.value
  loading.value = true
  error.value = ''
  try {
    if (readonly.value) {
      const session = await api.get('/api/accounting-access/public/session')
      if (sequence !== loadSequence) return
      ledgerSession.value = session
      scopes.value = session.scopes
      if (!visibleModules.value.some(([key]) => key === active.value)) active.value = visibleModules.value[0]?.[0] || ''
      module = active.value
    }
    if (module === 'accounting-access') await grantsPanel.value?.refresh()
    if (module === 'feedback') await feedbackPanel.value?.refresh()
    if (module === 'invites') await accountPanel.value?.refresh()
    if (module === 'announcements') await announcementPanel.value?.refresh()
    if (module === 'plans') await plansPanel.value?.refresh()
    if (module === 'zodiac') await zodiacPanel.value?.refresh()
    if (module === 'roles') await rolesPanel.value?.refresh()
    if (module === 'parser-rules') await parserPanel.value?.refresh()
    if (module === 'regression-cases') await regressionPanel.value?.refresh()
    if (module === 'security-config') await securityPanel.value?.refresh()
    if (module === 'overview') {
      const result = await api.get(`${readApiBase.value}/dashboard`)
      if (sequence === loadSequence) overview.value = result
    }
    if (module === 'data-management') {
      await resourcePanel.value?.refresh()
    }
    if (module === 'order-statistics') {
      const result = await api.get(`/api/admin/order-statistics?lotteryCode=${encodeURIComponent(statsLottery.value)}`)
      if (sequence === loadSequence) orderStatistics.value = result
    }
    if (module === 'issues') { await lotteryManualPanel.value?.refresh?.(); return }
    if (module === 'audit') await auditPanel.value?.refresh()
    if (['data-center', 'wechat-config'].includes(module)) {
      const result = await api.get(`/api/admin/module-snapshot?module=${encodeURIComponent(module)}`)
      if (sequence === loadSequence) moduleSnapshot.value = result
    }
    if (module === 'members') {
      if (props.mode === 'admin') await memberPanel.value?.refresh()
      else {
        const q = queryString({ keyword: memberKeyword.value, page: members.value.page, pageSize: 20 })
        const result = await api.get(`${readApiBase.value}/${readonly.value ? 'members' : 'finance-members'}?${q}`)
        if (sequence === loadSequence) members.value = result
      }
    }
    if (module === 'payments') {
      const q = queryString({ keyword: paymentKeyword.value, orderNo: paymentOrderNo.value, memberKeyword: paymentMemberKeyword.value, parentKeyword: paymentParentKeyword.value, payerKeyword: paymentPayerKeyword.value, planCode: paymentPlanCode.value, status: paymentStatus.value, transactionType: paymentType.value, channel: paymentChannel.value, page: payments.value.page, pageSize: 20, ...paymentDates.value })
      const result = await api.get(`${readApiBase.value}/payments?${q}`)
      if (sequence === loadSequence) payments.value = result
    }
  } catch (e) {
    if (sequence === loadSequence) {
      error.value = e.message
      overview.value = null
      runtimeStatus.value = null
      orderStatistics.value = null
      issueOverview.value = null
      moduleSnapshot.value = null
      members.value = { items: [], total: 0, page: 1, pageSize: 20 }
      payments.value = { items: [], total: 0, page: 1, pageSize: 20, grossAmount: '0.00', debitAmount: '0.00', netAmount: '0.00' }
      if (e.status === 401) sessionExpired()
    }
  } finally { if (sequence === loadSequence) loading.value = false }
}

async function chooseModule(key) {
  if (navigationBlocked.value) return
  if (active.value === 'issues' && active.value !== key && (lotterySourcesPanel.value?.canLeave?.() === false || lotteryManualPanel.value?.canLeave?.() === false)) return
  if (active.value === 'plans' && active.value !== key && plansPanel.value?.canLeave?.() === false) return
  if (active.value === 'zodiac' && active.value !== key && zodiacPanel.value?.canLeave?.() === false) return
  if (active.value === 'invites' && active.value !== key && accountPanel.value?.canLeave?.() === false) return
  if (active.value === 'roles' && active.value !== key && rolesPanel.value?.canLeave?.() === false) return
  if (active.value === 'parser-rules' && active.value !== key && parserPanel.value?.canLeave?.() === false) return
  if (active.value === 'regression-cases' && active.value !== key && regressionPanel.value?.canLeave?.() === false) return
  if (active.value === 'security-config' && active.value !== key && securityPanel.value?.canLeave?.() === false) return
  if (!visibleModules.value.some(([visible]) => visible === key)) return
  active.value = key
  orderTraceOpen.value = false
  orderDailyOpen.value = false
  orderHistoryOpen.value = false
  selectedMember.value = null
  notice.value = ''
  await nextTick()
  await load()
}

function sessionExpired() {
  ++loadSequence
  scopes.value = []; ledgerSession.value = null; adminSession.value = null
  memberBusy.value = false
  plansBusy.value = false
  rolesBusy.value = false; invitesBusy.value = false; parserBusy.value = false; regressionBusy.value = false; securityBusy.value = false; lotterySourcesBusy.value = false; lotteryManualBusy.value = false
  router.replace(`${props.mode === 'admin' ? '/dfh-control-75d3957c717019e8' : '/dfh-ledger-4f87c2a91b6d'}/login?expired=1`)
}
function openPassword() {
  if (readonly.value || navigationBlocked.value || !adminSession.value) return
  if (active.value === 'plans' && plansPanel.value?.canLeave?.() === false) return
  if (active.value === 'zodiac' && zodiacPanel.value?.canLeave?.() === false) return
  if (active.value === 'invites' && accountPanel.value?.canLeave?.() === false) return
  if (active.value === 'roles' && rolesPanel.value?.canLeave?.() === false) return
  if (active.value === 'parser-rules' && parserPanel.value?.canLeave?.() === false) return
  if (active.value === 'regression-cases' && regressionPanel.value?.canLeave?.() === false) return
  if (active.value === 'security-config' && securityPanel.value?.canLeave?.() === false) return
  passwordAccount.value = adminSession.value.username || adminSession.value.login || ''
  passwordOpen.value = true
}
function passwordChanged() {
  ++loadSequence
  passwordRevoked.value = true; active.value = ''; adminSession.value = null
  overview.value = null; members.value = { items: [], total: 0, page: 1, pageSize: 20 }
  payments.value = { items: [], total: 0, page: 1, pageSize: 20 }; selectedMember.value = null
  runtimeStatus.value = null; orderStatistics.value = null; issueOverview.value = null; moduleSnapshot.value = null
  ledgerSession.value = null; scopes.value = []; walletConfirmation.value = null
}
function passwordLogin(changed) {
  router.replace(`${props.mode === 'admin' ? '/dfh-control-75d3957c717019e8' : '/dfh-ledger-4f87c2a91b6d'}/login${changed ? '?passwordChanged=1' : ''}`)
}

function prepareWallet(action) {
  if (!selectedMember.value || !canWriteLedger.value || busyAction.value) return
  error.value = ''
  if (!/^(?:0|[1-9]\d{0,9})(?:\.\d{1,2})?$/.test(amount.value) || Number(amount.value) <= 0 || Number(amount.value) > 1e9) {
    error.value = '请输入 0.01 至 1,000,000,000.00 的金额，最多两位小数'
    return
  }
  walletConfirmation.value = { member: { ...selectedMember.value }, action, amount: amount.value, remark: remark.value, key: createRequestId(), attempted: false }
}

async function mutateWallet() {
  if (!walletConfirmation.value || !canWriteLedger.value || busyAction.value) return
  const intent = walletConfirmation.value
  intent.attempted = true
  busyAction.value = true
  error.value = ''
  notice.value = ''
  try {
    const result = await api.post(`/api/admin/members/${encodeURIComponent(intent.member.id)}/wallet/${intent.action}`, { amount: intent.amount, remark: intent.remark }, { headers: { 'Idempotency-Key': intent.key } })
    selectedMember.value = result.member
    walletConfirmation.value = null
    amount.value = ''
    remark.value = ''
    notice.value = `${intent.action === 'recharge' ? '上分' : '下分'}已入账 · 流水号 ${result.payment.orderNo}`
    await load()
  } catch (e) {
    error.value = e.message
    if (e.status && e.status < 500) intent.attempted = false
  }
  finally { busyAction.value = false }
}

async function logout() {
  if (navigationBlocked.value) return
  if (active.value === 'plans' && plansPanel.value?.canLeave?.() === false) return
  if (active.value === 'zodiac' && zodiacPanel.value?.canLeave?.() === false) return
  if (active.value === 'invites' && accountPanel.value?.canLeave?.() === false) return
  if (active.value === 'roles' && rolesPanel.value?.canLeave?.() === false) return
  if (active.value === 'parser-rules' && parserPanel.value?.canLeave?.() === false) return
  if (active.value === 'regression-cases' && regressionPanel.value?.canLeave?.() === false) return
  if (active.value === 'security-config' && securityPanel.value?.canLeave?.() === false) return
  try {
    if (readonly.value) await api.post('/api/accounting-access/public/logout', {})
    else await api.post('/api/admin/auth/logout', {})
  } catch (_) { /* An expired session is already logged out. */ }
  router.replace('/login')
}

function money(value) { return `¥${Number(value || 0).toLocaleString('zh-CN', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}` }
function statusLabel(value) { return ({ ACTIVE: '正常', SUSPENDED: '停用', RECHARGE: '上分', DEBIT: '下分', POSTED: '已入账', PENDING: '待处理', FAILED: '失败', REFUNDED: '已退款' })[value] || value || '—' }

function search() {
  members.value.page = 1
  payments.value.page = 1
  load()
}
async function initialize() {
  const sequence = ++loadSequence
  adminIssueStream?.close();adminIssueStream=null
  const guestMode = readonly.value
  selectedMember.value = null
  walletConfirmation.value = null
  overview.value = null
  runtimeStatus.value = null
  orderStatistics.value = null
  issueOverview.value = null
  moduleSnapshot.value = null
  scopes.value = []
  ledgerSession.value = null
  adminSession.value = null
  memberBusy.value = false
  plansBusy.value = false
  rolesBusy.value = false; invitesBusy.value = false
  try {
    const session = await api.get(guestMode ? '/api/accounting-access/public/session' : props.mode === 'admin' ? '/api/admin/auth/me' : '/api/admin/session')
    if (sequence !== loadSequence) return
    adminSession.value = guestMode ? null : (session.account || session)
    scopes.value = guestMode ? session.scopes : ['OVERVIEW', 'MEMBERS', 'PAYMENTS']
    ledgerSession.value = guestMode ? session : null
    if(props.mode==='admin'&&canOpenAdminModule('data-center')){
      adminIssueStream=new EventSource('/api/admin/data-center/current-issue/events')
      adminIssueStream.addEventListener('draw-changed',()=>{if(['issues','data-center'].includes(active.value))load()})
      adminIssueStream.addEventListener('auth-expired',sessionExpired)
    }
    active.value = visibleModules.value[0]?.[0] || ''
    if (active.value) { await nextTick(); await load() }
    else error.value = '当前会话没有可读取的模块'
  } catch (e) { if (sequence === loadSequence) { error.value = e.message; if (e.status === 401) sessionExpired() } }
}
watch(() => props.mode, initialize)
onMounted(initialize)
onBeforeUnmount(()=>{adminIssueStream?.close();adminIssueStream=null})
</script>

<template>
  <main class="admin-shell" :class="{ 'platform-shell': mode === 'admin' }">
    <aside class="admin-sidebar">
      <div v-if="mode === 'admin'" class="admin-logo"><img src="/logo-icon.png" alt=""><div><b>大富豪</b><small>平台管理后台</small></div></div>
      <template v-else><div class="admin-logo"><span class="brand-mark">6</span><b>财务工作台</b></div><small class="admin-mode">{{ readonly ? '授权码只读会话' : '管理员工作台' }}</small></template>
      <nav class="admin-navigation" aria-label="后台模块">
      <button v-for="item in visibleModules" :key="item[0]" :disabled="navigationBlocked" :class="{ active: active === item[0] }" @click="chooseModule(item[0])"><i v-if="mode === 'admin'" aria-hidden="true">{{ moduleIcons[item[0]] }}</i>{{ item[1] }}</button>
      </nav>
      <div v-if="mode === 'admin' && adminSession" class="admin-identity"><b>{{ adminSession.username }}</b><small>{{ adminSession.roles?.includes('SUPER_ADMIN') ? '超级管理员' : '管理员' }}</small></div>
      <button v-if="!readonly && adminSession" class="admin-change-password" :disabled="navigationBlocked" @click="openPassword">◇ 修改登录密码</button>
      <button class="admin-logout" :disabled="navigationBlocked" @click="logout">退出</button>
    </aside>

    <section v-if="!passwordRevoked" class="admin-content">
      <header class="admin-header">
        <div><small>{{ readonly ? '授权账本' : '后台管理中心' }}</small><h1>{{ headings[active] }}</h1></div>
        <span v-if="readonly" class="readonly-badge">只读</span>
        <button v-if="!readonly && adminSession" class="button button-light mobile-password" :disabled="navigationBlocked" @click="openPassword">修改登录密码</button>
        <button class="button button-light" :disabled="loading || navigationBlocked" @click="load">{{ loading ? '读取中' : '刷新' }}</button>
      </header>
      <section v-if="readonly" class="admin-notice panel">当前为授权码查账模式，所有写操作均不可用。<template v-if="ledgerSession"> 账本：{{ ledgerSession.ownerDisplayName || ledgerSession.ownerUsername }} · 有效至 {{ new Date(ledgerSession.expiresAt).toLocaleString('zh-CN', { hour12: false }) }}</template></section>
      <div v-if="error" class="form-error admin-feedback" role="alert">{{ error }}</div>
      <div v-if="notice" class="admin-success admin-feedback" role="status">{{ notice }}</div>

      <AccountingAccessView v-if="active === 'accounting-access' && mode === 'ledger'" ref="grantsPanel" />
      <FeedbackCenter v-else-if="active === 'feedback' && mode === 'admin'" ref="feedbackPanel" mode="admin" />
      <AdminInvites v-else-if="active === 'invites' && mode === 'admin'" ref="accountPanel" :session-key="sessionKey" @session-expired="sessionExpired" @busy-change="invitesBusy = $event" />
      <AnnouncementAdmin v-else-if="active === 'announcements' && mode === 'admin'" ref="announcementPanel" />
      <AdminMembers v-else-if="active === 'members' && mode === 'admin'" ref="memberPanel" :session-key="sessionKey" @session-expired="sessionExpired" @busy-change="memberBusy = $event" />
      <AdminPlans v-else-if="active === 'plans' && mode === 'admin'" ref="plansPanel" :session-key="sessionKey" @session-expired="sessionExpired" @busy-change="plansBusy = $event" />
      <AdminZodiac v-else-if="active === 'zodiac' && mode === 'admin'" ref="zodiacPanel" :session-key="sessionKey" @session-expired="sessionExpired" @busy-change="zodiacBusy = $event" />
      <AdminRoles v-else-if="active === 'roles' && mode === 'admin'" ref="rolesPanel" :session-key="sessionKey" @session-expired="sessionExpired" @busy-change="rolesBusy = $event" />
      <AdminParserRules v-else-if="active === 'parser-rules' && mode === 'admin'" ref="parserPanel" :session-key="sessionKey" @session-expired="sessionExpired" @busy-change="parserBusy = $event" @open-zodiac="chooseModule('zodiac')" />
      <AdminSecurityConfig v-else-if="active === 'security-config' && mode === 'admin'" ref="securityPanel" :session-key="sessionKey" @session-expired="sessionExpired" @busy-change="securityBusy = $event" />
      <AdminResourceMonitor v-else-if="active === 'data-management' && mode === 'admin'" ref="resourcePanel" :session-key="sessionKey" @session-expired="sessionExpired" />
      <AdminRegressionCases v-else-if="active === 'regression-cases' && mode === 'admin'" ref="regressionPanel" :session-key="sessionKey" @session-expired="sessionExpired" @busy-change="regressionBusy = $event" />
      <template v-else-if="active === 'overview'">
        <section class="admin-grid">
          <article class="admin-metric panel"><small>会员总数</small><strong>{{ overview?.memberCount ?? '—' }}</strong><span>当前账本会员</span></article>
          <article class="admin-metric panel"><small>资金流水</small><strong>{{ overview?.paymentCount ?? '—' }}</strong><span>已记录的上分与下分</span></article>
          <article class="admin-metric panel"><small>上分总额</small><strong>{{ overview ? money(overview.grossAmount) : '—' }}</strong><span>已入账</span></article>
          <article class="admin-metric panel"><small>净额</small><strong>{{ overview ? money(overview.netAmount) : '—' }}</strong><span>上分减下分</span></article>
        </section>
        <section class="admin-workspace panel"><h2>账户概况</h2><p>指标由当前账本的会员与已入账资金流水汇总。</p></section>
      </template>

      <template v-else-if="active === 'members'">
        <section class="admin-toolbar panel">
          <label>搜索会员<input v-model="memberKeyword" placeholder="账号、名称或上级" @keyup.enter="search"></label>
          <button class="button button-primary" :disabled="loading" @click="search">查询</button>
          <span class="admin-result-count">共 {{ members.total }} 位会员</span>
        </section>
        <section class="admin-table panel">
          <div class="admin-table-scroll"><table>
            <thead><tr><th>会员</th><th>上级</th><th>套餐</th><th>状态</th><th>钱包余额</th><th>到期时间</th><th v-if="canWriteLedger">操作</th></tr></thead>
            <tbody>
              <tr v-for="member in members.items" :key="member.id" :class="{ 'selected-row': selectedMember?.id === member.id }">
                <td><b>{{ member.displayName }}</b><small>{{ member.login }}</small></td><td>{{ member.parentName || '—' }}</td><td>{{ member.planName || '—' }}</td>
                <td><span class="status-pill">{{ statusLabel(member.status) }}</span></td><td>{{ money(member.balance) }}</td><td>{{ member.expiresAt || '—' }}</td>
                <td v-if="canWriteLedger"><button class="text-button" :disabled="!!walletConfirmation" @click="selectedMember = member; amount = ''; remark = ''">钱包操作</button></td>
              </tr>
              <tr v-if="!members.items.length"><td colspan="7" class="empty-cell">{{ loading ? '正在读取' : '暂无会员记录' }}</td></tr>
            </tbody>
          </table></div>
          <footer class="admin-pagination"><span>第 {{ members.page }} / {{ memberPageCount }} 页，共 {{ members.total }} 条</span><div><button class="button" :disabled="members.page <= 1 || loading" @click="members.page--; load()">上一页</button><button class="button" :disabled="members.page >= memberPageCount || loading" @click="members.page++; load()">下一页</button></div></footer>
        </section>
        <section v-if="selectedMember && canWriteLedger" class="wallet-panel panel">
          <header><div><b>{{ selectedMember.displayName }}</b><small>{{ selectedMember.login }} · 余额 {{ money(selectedMember.balance) }}</small></div><button class="text-button" :disabled="!!walletConfirmation" @click="selectedMember = null">关闭</button></header>
          <form v-if="!walletConfirmation" @submit.prevent="prepareWallet('recharge')">
            <label>金额<input v-model="amount" required inputmode="decimal" placeholder="0.00" /></label>
            <label class="wallet-remark">备注<input v-model="remark" maxlength="200" placeholder="可选" /></label>
            <button class="button button-primary" :disabled="!canWriteLedger || busyAction">上分</button>
            <button class="button button-danger" :disabled="!canWriteLedger || busyAction" type="button" @click="prepareWallet('debit')">下分</button>
          </form>
          <div v-else class="wallet-confirmation" role="group" aria-label="确认钱包操作">
            <p>确认向 {{ walletConfirmation.member.login }} {{ walletConfirmation.action === 'recharge' ? '上分' : '下分' }} <b>{{ money(walletConfirmation.amount) }}</b>？</p>
            <p v-if="walletConfirmation.remark">备注：{{ walletConfirmation.remark }}</p>
            <p v-if="walletConfirmation.attempted && !busyAction">暂未确认入账结果。重试会使用同一请求编号。</p>
            <button class="button" :disabled="busyAction || walletConfirmation.attempted" @click="walletConfirmation = null">取消</button>
            <button class="button button-primary" :disabled="busyAction" @click="mutateWallet">{{ busyAction ? '提交中…' : walletConfirmation.attempted ? '重试确认' : '确认入账' }}</button>
          </div>
        </section>
      </template>

      <template v-else-if="active === 'payments'">
        <section class="admin-grid admin-payment-totals">
          <article class="admin-metric panel"><small>上分总额</small><strong>{{ money(payments.grossAmount) }}</strong></article>
          <article class="admin-metric panel"><small>下分总额</small><strong>{{ money(payments.debitAmount) }}</strong></article>
          <article class="admin-metric panel"><small>净额</small><strong>{{ money(payments.netAmount) }}</strong></article>
          <article class="admin-metric panel"><small>匹配流水</small><strong>{{ payments.total }}</strong></article>
        </section>
        <section class="admin-toolbar panel">
          <label>关键词<input v-model="paymentKeyword" placeholder="流水号、会员或备注" @keyup.enter="search"></label>
          <label>流水号<input v-model="paymentOrderNo" placeholder="精确或部分流水号" @keyup.enter="search"></label>
          <label>会员<input v-model="paymentMemberKeyword" placeholder="会员账号或姓名" @keyup.enter="search"></label>
          <label>上级<input v-model="paymentParentKeyword" placeholder="上级名称" @keyup.enter="search"></label>
          <label>付款人<input v-model="paymentPayerKeyword" placeholder="操作人" @keyup.enter="search"></label>
          <label>套餐<input v-model="paymentPlanCode" placeholder="套餐编码" @keyup.enter="search"></label>
          <label>类型<select v-model="paymentType"><option value="">全部类型</option><option value="RECHARGE">上分</option><option value="DEBIT">下分</option></select></label>
          <label>渠道<select v-model="paymentChannel"><option value="">全部渠道</option><option value="REWARD_WALLET">奖励钱包</option><option value="MANUAL">人工</option><option value="WECHAT">微信</option><option value="ALIPAY">支付宝</option><option value="BANK">银行</option></select></label>
          <label>状态<select v-model="paymentStatus"><option value="">全部状态</option><option value="POSTED">已入账</option><option value="PENDING">待处理</option><option value="FAILED">失败</option><option value="REFUNDED">已退款</option></select></label>
          <label>开始日期<input v-model="paymentDates.startDate" type="date"></label>
          <label>结束日期<input v-model="paymentDates.endDate" type="date"></label>
          <label>最小金额<input v-model="paymentDates.minAmount" inputmode="decimal" placeholder="不限"></label>
          <label>最大金额<input v-model="paymentDates.maxAmount" inputmode="decimal" placeholder="不限"></label>
          <label>排序<select v-model="paymentDates.sortBy"><option value="createdAt">交易时间</option><option value="amount">金额</option><option value="orderNo">流水号</option></select></label>
          <label>顺序<select v-model="paymentDates.sortDirection"><option value="desc">降序</option><option value="asc">升序</option></select></label>
          <button class="button button-primary" :disabled="loading" @click="search">查询</button>
        </section>
        <section class="admin-table panel">
          <div class="admin-table-scroll"><table>
            <thead><tr><th>时间</th><th>流水号</th><th>会员</th><th>类型</th><th>渠道</th><th>状态</th><th>金额</th><th>操作人 / 备注</th></tr></thead>
            <tbody>
              <tr v-for="row in payments.items" :key="row.id"><td>{{ row.createdAt }}</td><td>{{ row.orderNo || row.id }}</td><td><b>{{ row.memberName }}</b><small>{{ row.memberLogin }}</small></td><td>{{ statusLabel(row.transactionType) }}</td><td>{{ row.channel || '—' }}</td><td><span class="status-pill">{{ statusLabel(row.status) }}</span></td><td>{{ money(row.amount) }}</td><td>{{ row.payerName || '—' }}<small>{{ row.remark || '' }}</small></td></tr>
              <tr v-if="!payments.items.length"><td colspan="8" class="empty-cell">{{ loading ? '正在读取' : '暂无资金流水' }}</td></tr>
            </tbody>
          </table></div>
          <footer class="admin-pagination"><span>第 {{ payments.page }} / {{ pageCount }} 页，共 {{ payments.total }} 条</span><div><button class="button" :disabled="payments.page <= 1 || loading" @click="payments.page--; load()">上一页</button><button class="button" :disabled="payments.page >= pageCount || loading" @click="payments.page++; load()">下一页</button></div></footer>
        </section>
      </template>

      <template v-else-if="active === 'order-statistics'">
        <AdminOrderTraceView v-if="orderTraceOpen" @back="orderTraceOpen = false" />
        <AdminDailyTaskActivity v-else-if="orderDailyOpen" @back="orderDailyOpen = false" />
        <AdminCurrentDocuments v-else-if="!orderHistoryOpen" @history="orderHistoryOpen=true" @daily="orderDailyOpen=true" @trace="orderTraceOpen=true" />
        <template v-else>
          <section class="admin-toolbar panel stats-toolbar"><button class="button" @click="orderHistoryOpen=false">返回当期解析质量 →</button><label>彩种<select v-model="statsLottery" @change="load"><option value="ALL">全部彩种</option><option value="MACAU">澳门</option><option value="HONG_KONG">香港</option></select></label><button class="button" type="button" @click="orderDailyOpen = true">每日统计 →</button><button class="button" type="button" @click="orderTraceOpen = true">单据来源查询 →</button><span class="admin-result-count">仅展示本地已保存订单 · 最近三期</span></section>
          <template v-if="orderStatistics">
          <section class="admin-grid runtime-summary"><article class="admin-metric panel"><small>有效订单</small><strong>{{ orderStatistics.summary.orderCount }}</strong><span>{{ orderStatistics.summary.issueCount }} 个期号</span></article><article class="admin-metric panel"><small>已知金额</small><strong>{{ orderStatistics.summary.amount == null ? '—' : money(orderStatistics.summary.amount) }}</strong><span>{{ orderStatistics.summary.knownAmountOrderCount }} 条有金额</span></article><article class="admin-metric panel"><small>异常订单</small><strong>{{ orderStatistics.statusStats.ERROR || 0 }}</strong><span>状态为 ERROR</span></article><article class="admin-metric panel"><small>结算状态</small><strong>不推算</strong><span>结算字段缺失保持未知</span></article></section>
          <section class="admin-table panel"><header class="runtime-header"><div><h2>最近三期</h2><p>{{ orderStatistics.notes?.[0] }}</p></div><span class="status-pill">本地只读</span></header><div class="admin-table-scroll"><table><thead><tr><th>期号</th><th>彩种</th><th>订单数</th><th>成功录入</th><th>错误单</th><th>已结算</th><th>金额</th></tr></thead><tbody><tr v-for="row in orderStatistics.issues" :key="row.issueNumber"><td><b>{{ row.issueNumber }}</b></td><td>{{ row.lotteryCodes.join(' / ') || '—' }}</td><td>{{ row.orders }}</td><td>{{ row.recorded }}</td><td>{{ row.errors }}</td><td>{{ row.settled }}</td><td>{{ row.amount == null ? '—' : money(row.amount) }}</td></tr><tr v-if="!orderStatistics.issues.length"><td colspan="7" class="empty-cell">当前范围没有可统计订单</td></tr></tbody></table></div></section>
          <section class="admin-grid stats-lists"><article class="admin-workspace panel"><h2>玩法分布</h2><p v-for="(count, key) in orderStatistics.playStats" :key="key"><b>{{ key }}</b><span>{{ count }} 单</span></p><p v-if="!Object.keys(orderStatistics.playStats).length">暂无玩法数据</p></article><article class="admin-workspace panel"><h2>来源分布</h2><p v-for="(count, key) in orderStatistics.sourceStats" :key="key"><b>{{ key }}</b><span>{{ count }} 单</span></p><p v-if="!Object.keys(orderStatistics.sourceStats).length">暂无来源数据</p></article></section>
          <p class="admin-notice panel">{{ orderStatistics.notes?.[1] }} <span v-if="orderStatistics.summary.unknownAmountCount">当前有 {{ orderStatistics.summary.unknownAmountCount }} 条金额未取得。</span></p>
          </template>
          <p v-else class="admin-workspace panel">{{ loading ? '正在读取订单统计…' : '暂无订单统计' }}</p>
        </template>
      </template>

      <template v-else-if="active === 'issues'">
        <AdminLotterySources ref="lotterySourcesPanel" embedded :session-key="sessionKey" @session-expired="sessionExpired" @busy-change="lotterySourcesBusy = $event" />
        <AdminLotteryManual ref="lotteryManualPanel" :session-key="sessionKey" @session-expired="sessionExpired" @busy-change="lotteryManualBusy = $event" @open-source="code => lotterySourcesPanel?.open(code)" />
      </template>

      <template v-else-if="active === 'system-config'">
        <section class="admin-grid runtime-summary"><article class="admin-metric panel"><small>订单自动清理</small><strong>已停用</strong><span>当前部署不自动删除历史订单</span></article><article class="admin-metric panel"><small>微信记录清理</small><strong>已停用</strong><span>保留记录供人工核对</span></article><article class="admin-metric panel"><small>历史统计清理</small><strong>已停用</strong><span>不会按页面访问自动清除</span></article></section>
        <section class="admin-workspace panel system-config-note"><h2>系统配置</h2><p>订单、微信工作台记录及历史统计暂不自动删除。清理规则将在后续由管理员统一配置。</p><span class="status-pill">当前没有可编辑规则</span></section>
      </template>

      <AdminAudit v-else-if="active === 'audit'" ref="auditPanel" :session-key="sessionKey" @session-expired="sessionExpired" />

      <template v-else-if="moduleSnapshot && moduleSnapshot.module === active">
        <section class="admin-notice panel">{{ moduleSnapshot.notes?.[0] }} {{ moduleSnapshot.notes?.[1] }}</section>
        <section class="admin-grid runtime-summary">
          <article v-for="item in moduleSnapshot.summary" :key="item.key" class="admin-metric panel"><small>{{ item.label }}</small><strong>{{ item.value ?? '—' }}</strong><span>{{ item.note }}</span></article>
        </section>
        <section v-if="moduleSnapshot.rows?.length || active === 'wechat-config'" class="admin-table panel">
          <header class="runtime-header"><div><h2>{{ moduleSnapshot.title }} · 本地记录</h2><p>当前视图为只读状态快照，不执行配置或状态变更。</p></div><span class="status-pill">只读</span></header>
          <div class="admin-table-scroll"><table><thead><tr><th>编号</th><th>名称 / 账号</th><th>状态</th><th v-if="active === 'data-center'">订单数</th><th v-if="active === 'data-center'">数据范围</th><th v-if="active === 'wechat-config'">最近活跃</th><th v-if="active === 'roles'">角色</th></tr></thead><tbody>
            <tr v-for="row in moduleSnapshot.rows" :key="row.id"><td>{{ row.id }}</td><td>{{ row.name }}<small v-if="row.login">{{ row.login }}</small></td><td>{{ row.status || (row.enabled ? '启用' : '停用') }}</td><td v-if="active === 'data-center'">{{ row.orderCount }}</td><td v-if="active === 'data-center'">{{ row.scope }}</td><td v-if="active === 'wechat-config'">{{ row.lastSeen || '—' }}</td><td v-if="active === 'roles'">{{ row.role || '—' }}</td></tr>
            <tr v-if="!moduleSnapshot.rows?.length"><td :colspan="active === 'wechat-config' ? 4 : 3" class="empty-cell">当前没有本地设备记录</td></tr>
          </tbody></table></div>
        </section>
        <section v-else class="admin-workspace panel"><h2>{{ moduleSnapshot.title }}</h2><p>当前没有可展示的本地记录。</p></section>
      </template>



      <template v-else>
        <section class="admin-workspace panel">
          <h2>{{ headings[active] }}</h2>
          <p v-if="active === 'system-config'">订单、微信工作台记录及历史统计暂不自动删除。清理规则将在后续由管理员统一配置。</p>
          <p v-else-if="active === 'data-management'">运行资源监控包含 webman Worker、数据库和队列指标；未接入的数据保留不可用状态。</p>
          <p v-else>此模块已按发布资源梳理页面结构，但对应的服务端权限和非空交互尚未取得可验证样例。</p>
          <span class="status-pill">待接入</span>
        </section>
      </template>
    </section>
    <AnnouncementHost v-if="!readonly && !passwordRevoked" admin />
    <AdminPasswordDialog v-if="passwordOpen" :account="passwordAccount" @close="passwordOpen = false" @revoked="passwordChanged" @login="passwordLogin" @expired="sessionExpired" />
  </main>
</template>

<style scoped>
.admin-change-password{color:#b6d5ee;background:#152b40;border:1px solid #2a465f;border-radius:8px;margin:0 6px 8px;padding:10px 14px;font-size:12px;flex:none}.mobile-password{display:none}@media(max-width:760px){.admin-change-password{display:none}.mobile-password{display:block}}
.admin-navigation{display:contents}
.platform-shell{display:block;background:#f3f6fa;color:#243147;overflow-x:hidden}
.platform-shell .admin-sidebar{position:fixed;inset:0 auto 0 0;width:238px;min-height:0;padding:24px 15px;background:#0d1928;z-index:20;gap:0;display:flex}
.platform-shell .admin-logo{flex:none;gap:12px;padding:0 10px 26px;border-bottom:1px solid #ffffff12;font-size:13px}
.platform-shell .admin-logo img{width:41px;height:41px;border-radius:11px}
.platform-shell .admin-logo b{color:#fff}.platform-shell .admin-logo small{display:block;margin-top:3px;color:#7389a2;font-size:11px;font-weight:400}
.platform-shell .admin-navigation{display:grid;align-content:start;flex:1;min-height:0;gap:7px;margin-top:18px;padding:8px 4px 8px 0;overflow:hidden auto;overscroll-behavior:contain;scrollbar-width:thin;scrollbar-color:#36516d transparent}
.platform-shell .admin-navigation button{display:flex;flex:none;align-items:center;gap:13px;height:46px;padding:0 15px;border-radius:10px;background:transparent;color:#8fa3ba;text-align:left;font-size:14px}
.platform-shell .admin-navigation i{font-style:normal;width:20px;text-align:center;color:#66809b}
.platform-shell .admin-navigation button.active{background:linear-gradient(100deg,#176fdf,#1a93dc);box-shadow:0 10px 24px #1474da30;color:white}
.platform-shell .admin-navigation button.active i{color:white}
.platform-shell .admin-identity{flex:none;padding:18px 10px 10px;border-top:1px solid #ffffff12;font-size:13px}
.platform-shell .admin-identity small{display:block;color:#7389a2;margin-top:5px;font-size:10px}
.platform-shell .admin-logout{margin:0 6px 2px;border:1px solid #2a465f;padding:10px 14px;font-size:12px}
.platform-shell .admin-content{margin-left:238px;padding:30px 34px 60px;width:auto;max-width:none}
.platform-shell .admin-header{min-height:67px;padding-bottom:18px;margin-bottom:25px;border-bottom:1px solid #dce5ed}
.platform-shell .admin-header small{display:block;color:#7d91a9;letter-spacing:2px;font-size:10px;line-height:1.2}
.platform-shell .admin-header h1{color:#122036;font-size:27px;line-height:1.25;margin:5px 0 0}
.platform-shell .admin-header>.button{height:40px;font-size:12px}
@media(max-width:1280px){.platform-shell .admin-sidebar{width:218px}.platform-shell .admin-content{margin-left:218px;padding:26px 24px 52px}}
@media(max-width:760px){.platform-shell .admin-sidebar{position:static;width:100%;padding:13px 14px 9px}.platform-shell .admin-logo{padding:0 4px 12px}.platform-shell .admin-logo img{width:35px;height:35px}.platform-shell .admin-navigation{display:flex;flex:none;overflow:auto hidden;gap:7px;margin-top:8px;padding:4px 0 9px}.platform-shell .admin-navigation button{white-space:nowrap;height:39px;padding:0 13px}.platform-shell .admin-identity,.platform-shell .admin-logout{display:none}.platform-shell .admin-content{margin:0;padding:20px 14px 40px}.platform-shell .admin-header{align-items:flex-start;flex-direction:column;gap:12px}.platform-shell .admin-header h1{font-size:23px}.platform-shell .admin-header>.button{margin-left:0}}
.admin-content{min-width:0}
.wallet-confirmation{padding:12px;background:#f4f8fd;border:1px solid #dce5ef;border-radius:8px}
.wallet-confirmation .button{margin-right:8px}
.admin-feedback{margin:0 0 14px}.admin-success{padding:9px 12px;border-radius:7px;background:#e9f8f1;color:#18724e}.admin-toolbar{display:flex;align-items:end;gap:12px;flex-wrap:wrap;padding:12px 14px;margin-bottom:14px}.admin-toolbar label,.wallet-panel label{display:flex;flex-direction:column;gap:5px;color:#667589;font-size:12px}.admin-toolbar input,.admin-toolbar select,.wallet-panel input{height:35px;min-width:230px;border:1px solid #dce5ef;border-radius:6px;padding:0 9px;background:white}.admin-result-count{margin-left:auto;color:#748294;padding:8px 0}.admin-table{overflow:hidden}.admin-table-scroll{overflow:auto}.admin-table table{width:100%;border-collapse:collapse;min-width:820px}.admin-table th,.admin-table td{padding:11px 12px;text-align:left;border-bottom:1px solid #edf1f5;white-space:nowrap}.admin-table th{font-size:12px;background:#f7f9fc;color:#718094;font-weight:600}.admin-table td{color:#495b6e}.admin-table td small,.wallet-panel header small{display:block;margin-top:3px;color:#8a97a5;font-size:11px}.selected-row{background:#f2f8ff}.wallet-panel{margin-top:14px;padding:14px}.wallet-panel header{display:flex;justify-content:space-between;align-items:center;margin-bottom:12px}.wallet-panel form{display:flex;align-items:end;gap:9px;flex-wrap:wrap}.wallet-panel input{min-width:150px}.wallet-remark{flex:1}.admin-payment-totals{margin-top:0}.admin-payment-totals .admin-metric strong{font-size:21px}.admin-pagination{display:flex;align-items:center;justify-content:space-between;padding:11px 14px;color:#718094}.admin-pagination>div{display:flex;gap:7px}.admin-workspace .status-pill{margin-top:5px}@media(max-width:760px){.admin-toolbar label{flex:1;min-width:145px}.admin-toolbar input,.admin-toolbar select{min-width:0;width:100%}.admin-result-count{margin-left:0}.wallet-panel form>*{width:100%}.wallet-panel input{width:100%}.admin-pagination{align-items:flex-start;gap:10px;flex-direction:column}}
 .runtime-header{display:flex;justify-content:space-between;align-items:flex-start;padding:16px 18px;border-bottom:1px solid #edf1f5}.runtime-header h2{margin:0 0 5px;font-size:17px}.runtime-header p{margin:0;color:#748294;font-size:12px}.runtime-telemetry{padding:14px 18px;background:#f8fafc;color:#748294;font-size:12px}.runtime-telemetry h3{margin:0 0 5px;color:#42556b;font-size:13px}.runtime-telemetry p{margin:0 0 8px}.runtime-summary .admin-metric strong{font-size:20px}
.stats-lists{margin-top:14px}.stats-lists article{min-height:120px}.stats-lists p{display:flex;justify-content:space-between;margin:8px 0;color:#63758a}.stats-toolbar{align-items:center}.stats-toolbar select{min-width:160px}.admin-notice{padding:12px 16px;color:#718094;font-size:12px}
</style>
